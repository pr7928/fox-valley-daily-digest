<?php
/**
 * Shout-Out video uploads (Community Board).
 *
 * Paul's rules: 30 seconds or shorter, 1080p or smaller, nothing longer ever reaches the site, and the
 * server disk is precious. So:
 *   1. The upload is checked HERE, before anything is stored, by reading the container header
 *      (MP4/MOV "moov", WebM "Info/Tracks") in plain PHP. No ffmpeg is needed on the web host.
 *      Length over 30.0 s (plus a 0.05 s container-rounding tolerance), a picture larger than 1080p,
 *      an unreadable length, or a file over 60 MB is refused and the temporary upload is deleted.
 *   2. An accepted clip is stored PRIVATE (outside public_html). Nothing is public until the box has
 *      re-measured the real decoded length, screened frames, on-screen text and audio, and sent back a small
 *      H.264/AAC copy (<= 720p). The original is then deleted.
 *   3. Any error, timeout or doubt leaves the video held (never public).
 */
declare(strict_types=1);

const NBV_MAX_SECONDS = 30.0;
const NBV_TOLERANCE_SECONDS = 0.05;      // container rounding only (e.g. a 30.0 s clip stored as 30.04 s)
const NBV_MIN_SECONDS = 0.5;
const NBV_MAX_BYTES = 62914560;          // 60 MB raw upload
const NBV_OUT_MAX_BYTES = 12582912;      // 12 MB: the box's web copy of a 30 s clip is far smaller
const NBV_MAX_LONG_EDGE = 1920;          // 1080p: 1920 x 1080 (either orientation)
const NBV_MAX_SHORT_EDGE = 1088;         // 1080 plus the 8 px some encoders pad to a macroblock multiple
const NBV_PENDING_MAX = 8;               // videos waiting on the box; protects disk
const NBV_PER_DAY = 3;                   // video uploads per visitor per day

const NBV_MSG_LONG = 'Videos must be 30 seconds or shorter. Please trim it and try again.';
const NBV_MSG_BIG = 'Videos must be 1080p or smaller. Please choose a lower-resolution clip and try again.';
const NBV_MSG_TYPE = 'That file does not look like a video. Please send an MP4, MOV, or WebM file.';
const NBV_MSG_SIZE = 'That video is larger than 60 MB. Please trim it or record at a lower resolution and try again.';
const NBV_MSG_UNREADABLE = 'We couldn’t read that video’s length. Please save it as a standard MP4 and try again.';

function nbv_incoming(): ?array {
    $f = $_FILES['video'] ?? null;
    if (!is_array($f) || is_array($f['error'] ?? null)) {
        return null;
    }
    $err = (int)($f['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    return ['tmp_name' => (string)($f['tmp_name'] ?? ''), 'size' => (int)($f['size'] ?? 0), 'error' => $err];
}

/** mp4 | mov | webm from magic bytes, or null. */
function nbv_sniff(string $path): ?string {
    $fh = @fopen($path, 'rb');
    if (!$fh) {
        return null;
    }
    $head = (string)fread($fh, 4096);
    fclose($fh);
    if (substr($head, 4, 4) === 'ftyp') {
        $brand = substr($head, 8, 4);
        if (in_array($brand, ['heic', 'heix', 'hevc', 'hevx', 'heim', 'heis', 'mif1', 'msf1', 'avif', 'avis', 'crx '], true)) {
            return null;
        }
        return $brand === 'qt  ' ? 'mov' : 'mp4';
    }
    if (strncmp($head, "\x1A\x45\xDF\xA3", 4) === 0 && strpos($head, 'webm') !== false) {
        return 'webm';
    }
    return null;
}

function nbv_finfo_ok(string $path, string $type): bool {
    if (!function_exists('finfo_open')) {
        return true;
    }
    $fi = finfo_open(FILEINFO_MIME_TYPE);
    $mime = (string)finfo_file($fi, $path);
    finfo_close($fi);
    $allowed = [
        'mp4' => ['video/mp4', 'video/x-m4v', 'video/quicktime', 'video/3gpp', 'video/3gpp2'],
        'mov' => ['video/quicktime', 'video/mp4'],
        'webm' => ['video/webm', 'video/x-matroska'],
    ];
    return in_array($mime, $allowed[$type] ?? [], true);
}

/** Child boxes of an MP4 container range: list of [type, bodyStart, bodyEnd]. */
function nbv_boxes($fh, int $start, int $end, int $limit = 3000): array {
    $out = [];
    $pos = $start;
    for ($i = 0; $i < $limit && $pos + 8 <= $end; $i++) {
        fseek($fh, $pos);
        $h = (string)fread($fh, 16);
        if (strlen($h) < 8) {
            break;
        }
        $len = (int)unpack('N', substr($h, 0, 4))[1];
        $type = substr($h, 4, 4);
        $hdr = 8;
        if ($len === 1 && strlen($h) >= 16) {
            $len = (int)unpack('J', substr($h, 8, 8))[1];
            $hdr = 16;
        } elseif ($len === 0) {
            $len = $end - $pos;
        }
        if ($len < $hdr) {
            break;
        }
        if ($pos + $len > $end) {
            $len = $end - $pos; // truncated last box: still read what is there
        }
        $out[] = [$type, $pos + $hdr, $pos + $len];
        $pos += $len;
    }
    return $out;
}

function nbv_find($boxes, string $type): ?array {
    foreach ($boxes as $b) {
        if ($b[0] === $type) {
            return $b;
        }
    }
    return null;
}

function nbv_read($fh, int $at, int $n): string {
    fseek($fh, $at);
    return (string)fread($fh, $n);
}

/** Header facts from an MP4/MOV: ['seconds' => float|null, 'w' => int, 'h' => int, 'video' => bool]. */
function nbv_mp4_info(string $path): array {
    $size = (int)@filesize($path);
    $fh = @fopen($path, 'rb');
    $res = ['seconds' => null, 'w' => 0, 'h' => 0, 'video' => false];
    if (!$fh || $size < 16) {
        return $res;
    }
    try {
        $moov = nbv_find(nbv_boxes($fh, 0, $size), 'moov');
        if (!$moov) {
            return $res;
        }
        $kids = nbv_boxes($fh, $moov[1], $moov[2]);
        $secs = [];
        $mvhd = nbv_find($kids, 'mvhd');
        $movieScale = 0;
        if ($mvhd) {
            $b = nbv_read($fh, $mvhd[1], 32);
            if (strlen($b) >= 20) {
                if (ord($b[0]) === 1 && strlen($b) >= 32) {
                    $movieScale = (int)unpack('N', substr($b, 20, 4))[1];
                    $dur = (float)unpack('J', substr($b, 24, 8))[1];
                } else {
                    $movieScale = (int)unpack('N', substr($b, 12, 4))[1];
                    $dur = (float)unpack('N', substr($b, 16, 4))[1];
                }
                if ($movieScale > 0 && $dur > 0) {
                    $secs[] = $dur / $movieScale;
                }
            }
        }
        $mvex = nbv_find($kids, 'mvex');
        if ($mvex && $movieScale > 0) {
            $mehd = nbv_find(nbv_boxes($fh, $mvex[1], $mvex[2], 50), 'mehd');
            if ($mehd) {
                $b = nbv_read($fh, $mehd[1], 12);
                if (strlen($b) >= 8) {
                    $d = ord($b[0]) === 1 && strlen($b) >= 12 ? (float)unpack('J', nbv_read($fh, $mehd[1] + 4, 8))[1] : (float)unpack('N', substr($b, 4, 4))[1];
                    if ($d > 0) {
                        $secs[] = $d / $movieScale;
                    }
                }
            }
        }
        foreach ($kids as $k) {
            if ($k[0] !== 'trak') {
                continue;
            }
            $tk = nbv_boxes($fh, $k[1], $k[2], 100);
            $tkhd = nbv_find($tk, 'tkhd');
            $mdia = nbv_find($tk, 'mdia');
            if (!$mdia) {
                continue;
            }
            $md = nbv_boxes($fh, $mdia[1], $mdia[2], 100);
            $mdhd = nbv_find($md, 'mdhd');
            if ($mdhd) {
                $b = nbv_read($fh, $mdhd[1], 32);
                if (strlen($b) >= 20) {
                    if (ord($b[0]) === 1 && strlen($b) >= 32) {
                        $sc = (int)unpack('N', substr($b, 20, 4))[1];
                        $d = (float)unpack('J', substr($b, 24, 8))[1];
                    } else {
                        $sc = (int)unpack('N', substr($b, 12, 4))[1];
                        $d = (float)unpack('N', substr($b, 16, 4))[1];
                    }
                    if ($sc > 0 && $d > 0) {
                        $secs[] = $d / $sc;
                    }
                }
            }
            $hdlr = nbv_find($md, 'hdlr');
            $isVideo = false;
            if ($hdlr) {
                $b = nbv_read($fh, $hdlr[1], 12);
                $isVideo = strlen($b) >= 12 && substr($b, 8, 4) === 'vide';
            }
            if ($isVideo && $tkhd) {
                $res['video'] = true;
                $b = nbv_read($fh, $tkhd[1], 96);
                $off = ord($b[0] ?? "\0") === 1 ? 88 : 76;
                if (strlen($b) >= $off + 8) {
                    $w = (int)round((int)unpack('N', substr($b, $off, 4))[1] / 65536);
                    $h = (int)round((int)unpack('N', substr($b, $off + 4, 4))[1] / 65536);
                    if ($w * $h > $res['w'] * $res['h']) {
                        $res['w'] = $w;
                        $res['h'] = $h;
                    }
                }
            }
        }
        $res['seconds'] = $secs ? max($secs) : null;
        return $res;
    } finally {
        fclose($fh);
    }
}

/** EBML element header at $pos: [id(int), size(int|null for unknown), headerLen] or null. */
function nbv_ebml_head($fh, int $pos): ?array {
    fseek($fh, $pos);
    $b = (string)fread($fh, 12);
    if ($b === '') {
        return null;
    }
    $first = ord($b[0]);
    $idLen = 1;
    while ($idLen <= 4 && !($first & (0x80 >> ($idLen - 1)))) {
        $idLen++;
    }
    if ($idLen > 4 || strlen($b) < $idLen + 1) {
        return null;
    }
    $id = 0;
    for ($i = 0; $i < $idLen; $i++) {
        $id = ($id << 8) | ord($b[$i]);
    }
    $s0 = ord($b[$idLen]);
    $sLen = 1;
    while ($sLen <= 8 && !($s0 & (0x80 >> ($sLen - 1)))) {
        $sLen++;
    }
    if ($sLen > 8 || strlen($b) < $idLen + $sLen) {
        return null;
    }
    $size = $s0 & ((0x80 >> ($sLen - 1)) - 1);
    $allOnes = $size === ((0x80 >> ($sLen - 1)) - 1);
    for ($i = 1; $i < $sLen; $i++) {
        $byte = ord($b[$idLen + $i]);
        $size = ($size << 8) | $byte;
        if ($byte !== 0xFF) {
            $allOnes = false;
        }
    }
    return [$id, $allOnes ? null : $size, $idLen + $sLen];
}

/** Header facts from a WebM (Matroska) file; same shape as nbv_mp4_info(). */
function nbv_webm_info(string $path): array {
    $size = (int)@filesize($path);
    $fh = @fopen($path, 'rb');
    $res = ['seconds' => null, 'w' => 0, 'h' => 0, 'video' => false];
    if (!$fh) {
        return $res;
    }
    $scale = 1000000;
    $dur = null;
    $walk = function (int $start, int $end, int $depth) use (&$walk, $fh, &$scale, &$dur, &$res): void {
        $pos = $start;
        for ($i = 0; $i < 2000 && $pos < $end; $i++) {
            $h = nbv_ebml_head($fh, $pos);
            if (!$h) {
                return;
            }
            [$id, $sz, $hl] = $h;
            $body = $pos + $hl;
            $stop = $sz === null ? $end : min($end, $body + $sz);
            if ($id === 0x18538067 || $id === 0x1549A966 || $id === 0x1654AE6B || $id === 0xAE || $id === 0xE0) { // Segment, Info, Tracks, TrackEntry, Video
                $walk($body, $stop, $depth + 1);
            } elseif ($id === 0x2AD7B1 && $sz !== null && $sz <= 8) {
                $v = 0;
                foreach (str_split(nbv_read($fh, $body, $sz)) as $c) {
                    $v = ($v << 8) | ord($c);
                }
                $scale = $v;
            } elseif ($id === 0x4489 && ($sz === 4 || $sz === 8)) {
                $raw = nbv_read($fh, $body, $sz);
                $dur = $sz === 4 ? (float)unpack('G', $raw)[1] : (float)unpack('E', $raw)[1];
            } elseif (($id === 0xB0 || $id === 0xBA) && $sz !== null && $sz <= 4) {
                $v = 0;
                foreach (str_split(nbv_read($fh, $body, $sz)) as $c) {
                    $v = ($v << 8) | ord($c);
                }
                $res['video'] = true;
                $res[$id === 0xB0 ? 'w' : 'h'] = max($res[$id === 0xB0 ? 'w' : 'h'], $v);
            } elseif ($id === 0x1F43B675) { // Cluster: the headers we need come before it
                return;
            }
            if ($sz === null) {
                return;
            }
            $pos = $body + $sz;
        }
    };
    try {
        $walk(0, $size, 0);
    } finally {
        fclose($fh);
    }
    if ($dur !== null && $dur > 0 && $scale > 0) {
        $res['seconds'] = $dur * $scale / 1e9;
    }
    return $res;
}

/** Duration from ffprobe when the host happens to have it (extra belt; never required). */
function nbv_ffprobe_seconds(string $path): ?float {
    if (!function_exists('exec') || in_array('exec', array_map('trim', explode(',', (string)ini_get('disable_functions'))), true)) {
        return null;
    }
    $bin = null;
    foreach (['/usr/bin/ffprobe', '/usr/local/bin/ffprobe'] as $p) {
        if (is_executable($p)) {
            $bin = $p;
            break;
        }
    }
    if ($bin === null) {
        return null;
    }
    $out = [];
    $rc = 1;
    @exec(escapeshellarg($bin) . ' -v error -show_entries format=duration -of csv=p=0 ' . escapeshellarg($path) . ' 2>/dev/null', $out, $rc);
    return ($rc === 0 && isset($out[0]) && is_numeric($out[0])) ? (float)$out[0] : null;
}

/**
 * Validate an uploaded video file. Returns ['type', 'seconds', 'w', 'h', 'bytes'].
 * Throws RuntimeException with the visitor-facing message (the caller deletes the temp file).
 */
function nbv_validate(string $tmp, int $size): array {
    if ($size <= 0 || $size > NBV_MAX_BYTES) {
        throw new RuntimeException(NBV_MSG_SIZE);
    }
    $type = nbv_sniff($tmp);
    if ($type === null || !nbv_finfo_ok($tmp, $type)) {
        throw new RuntimeException(NBV_MSG_TYPE);
    }
    $info = $type === 'webm' ? nbv_webm_info($tmp) : nbv_mp4_info($tmp);
    if (empty($info['video'])) {
        throw new RuntimeException(NBV_MSG_TYPE);
    }
    $secs = $info['seconds'];
    $ff = nbv_ffprobe_seconds($tmp);
    if ($ff !== null && ($secs === null || $ff > $secs)) {
        $secs = $ff;
    }
    if ($secs === null || $secs <= 0) {
        throw new RuntimeException(NBV_MSG_UNREADABLE); // fail closed: a length we cannot read is not accepted
    }
    if ($secs > NBV_MAX_SECONDS + NBV_TOLERANCE_SECONDS) {
        throw new RuntimeException(NBV_MSG_LONG);
    }
    if ($secs < NBV_MIN_SECONDS) {
        throw new RuntimeException(NBV_MSG_TYPE);
    }
    $w = (int)$info['w'];
    $h = (int)$info['h'];
    if ($w <= 0 || $h <= 0) {
        throw new RuntimeException(NBV_MSG_UNREADABLE);
    }
    if (max($w, $h) > NBV_MAX_LONG_EDGE || min($w, $h) > NBV_MAX_SHORT_EDGE) {
        throw new RuntimeException(NBV_MSG_BIG);
    }
    return ['type' => $type, 'seconds' => round($secs, 2), 'w' => $w, 'h' => $h, 'bytes' => $size];
}

function nbv_private_dir(): string {
    $doc = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    $candidates = [];
    if ($doc !== '') {
        $candidates[] = dirname($doc) . '/fvdd-neighbors-videos';
    }
    $candidates[] = __DIR__ . '/../private-uploads/neighbors-videos';
    foreach ($candidates as $dir) {
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        if (is_dir($dir) && is_writable($dir)) {
            if (!is_file($dir . '/.htaccess')) {
                @file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\nOptions -Indexes -ExecCGI\nRemoveHandler .php .phtml .php3 .php4 .php5 .php7 .php8 .phar\n");
            }
            if (!is_file($dir . '/index.html')) {
                @file_put_contents($dir . '/index.html', '');
            }
            return $dir;
        }
    }
    throw new RuntimeException('no writable neighbors video store');
}

function nbv_public_dir(): string {
    $dir = nb_site_base() . '/images/neighbors/video';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    if (!is_file($dir . '/.htaccess')) {
        @file_put_contents($dir . '/.htaccess', "Options -Indexes -ExecCGI\nRemoveHandler .php .phtml .php3 .php4 .php5 .php7 .php8 .phar\nRemoveType .php .phtml .phar\n");
    }
    if (!is_file($dir . '/index.html')) {
        @file_put_contents($dir . '/index.html', '');
    }
    if (!is_dir($dir) || !is_writable($dir)) {
        throw new RuntimeException('no writable public video dir');
    }
    return $dir;
}

/** Move the validated upload into the private store as ID.raw.EXT. */
function nbv_store_raw(int $id, string $tmp, string $type): void {
    $dest = nbv_private_dir() . '/' . $id . '.raw.' . $type;
    if (!@move_uploaded_file($tmp, $dest)) {
        if (!@rename($tmp, $dest)) {
            throw new RuntimeException('could not store video');
        }
    }
    @chmod($dest, 0640);
}

function nbv_private_files(int $id): array {
    $dir = nbv_private_dir();
    return array_merge(["$dir/$id.mp4", "$dir/$id.poster.jpg"], glob("$dir/$id.raw.*") ?: [], glob("$dir/$id.part.*") ?: []);
}

/** Take a video off the public site. The small web copy goes back to the private store (one copy on disk, not two). */
function nbv_unpublish(int $id, bool $keep = true): void {
    try {
        $pub = nbv_public_dir();
        $priv = nbv_private_dir();
        foreach (["$pub/$id.mp4" => "$priv/$id.mp4", "$pub/$id-poster.jpg" => "$priv/$id.poster.jpg"] as $from => $to) {
            if (!is_file($from)) {
                continue;
            }
            if ($keep && !is_file($to)) {
                @rename($from, $to);
            }
            if (is_file($from)) {
                @unlink($from);
            }
        }
    } catch (Throwable $e) {
        // continue
    }
}

/** Delete every stored copy (raw, web copy, poster, public files). Returns how many private files were removed. */
function nbv_delete_files(int $id): int {
    nbv_unpublish($id, false);
    $n = 0;
    try {
        foreach (nbv_private_files($id) as $p) {
            if (is_file($p) && @unlink($p)) {
                $n++;
            }
        }
    } catch (Throwable $e) {
        // continue
    }
    return $n;
}

function nbv_pending(PDO $pdo): int {
    return (int)$pdo->query("SELECT COUNT(*) FROM neighbors_posts WHERE video_status IN ('held','flagged')")->fetchColumn();
}

/** Copy the box's web copy and poster into the public folder. Returns the public meta, or null if the files are missing. */
function nbv_publish(int $id, array $meta): ?array {
    $dir = nbv_private_dir();
    $mp4 = "$dir/$id.mp4";
    $poster = "$dir/$id.poster.jpg";
    if (!is_file($mp4) || !is_file($poster)) {
        return null;
    }
    $pub = nbv_public_dir();
    $tmpV = "$pub/$id.mp4.tmp";
    $tmpP = "$pub/$id-poster.jpg.tmp";
    if (!@copy($mp4, $tmpV) || !@copy($poster, $tmpP)) {
        @unlink($tmpV);
        @unlink($tmpP);
        return null;
    }
    @chmod($tmpV, 0644);
    @chmod($tmpP, 0644);
    if (!@rename($tmpP, "$pub/$id-poster.jpg") || !@rename($tmpV, "$pub/$id.mp4")) {
        @unlink($tmpV);
        @unlink($tmpP);
        return null;
    }
    @unlink($mp4);    // the public copy is the only copy while it is live
    @unlink($poster);
    $out = [
        'src' => "/images/neighbors/video/$id.mp4",
        'poster' => "/images/neighbors/video/$id-poster.jpg",
        'w' => (int)($meta['out_w'] ?? $meta['w'] ?? 0),
        'h' => (int)($meta['out_h'] ?? $meta['h'] ?? 0),
        'duration' => round((float)($meta['out_seconds'] ?? $meta['seconds'] ?? 0), 1),
        'bytes' => (int)filesize("$pub/$id.mp4"),
    ];
    if (!empty($meta['alt'])) {
        $out['alt'] = mb_substr(trim(strip_tags((string)$meta['alt'])), 0, 160);
    }
    return $out;
}
