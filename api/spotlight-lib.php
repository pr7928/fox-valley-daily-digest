<?php
/**
 * Shared helpers for Nominate a Business on /spotlight/.
 * Nominations are stored privately (status "new") for the editor to review.
 * Nothing is published from a nomination, and no email is sent.
 */
declare(strict_types=1);

require_once __DIR__ . '/poll-lib.php';
require_once __DIR__ . '/submit-lib.php';
require_once __DIR__ . '/connect-lib.php'; // connect_flyer_reencode (auto-rotate, EXIF/GPS strip), connect_flyer_text_flags, webp helper
require_once __DIR__ . '/neighbors-video-lib.php'; // nbv_mp4_info / nbv_webm_info: container duration in plain PHP (no ffmpeg on the host)

const SPL_NAME_MAX = 120;
const SPL_WHY_MIN = 20;
const SPL_WHY_MAX = 600;
const SPL_URL_MAX = 300;
const SPL_PERSON_MAX = 80;
const SPL_EMAIL_MAX = 254;
const SPL_PER_DAY = 3;
const SPL_BURST_MAX = 5;
const SPL_BURST_WINDOW = 3600;
const SPL_TOWNS = [
    'batavia' => 'Batavia',
    'geneva' => 'Geneva',
    'st-charles' => 'St. Charles',
];
const SPL_STATUSES = ['new', 'reviewed', 'queued', 'declined', 'archived'];
const SPL_PHOTO_MAX_BYTES = PHOTO_MAX_BYTES;           // 10 MB, same as Reader Photos
const SPL_PHOTO_MIN_EDGE = 400;                       // long edge, pixels
const SPL_VIDEO_MAX_BYTES = 62914560;                 // 60 MB raw upload (PHP here allows 2 GB; the cap is ours, to save disk)
const SPL_VIDEO_MAX_SECONDS = 30.0;                   // hard cap; even 1 s over is refused and the file is deleted
const SPL_VIDEO_TOLERANCE_SECONDS = 0.05;             // container rounding only (e.g. a 30.00 s clip stored as 30.04 s)
const SPL_VIDEO_GRACE_SECONDS = SPL_VIDEO_TOLERANCE_SECONDS; // alias; there is no 1-second grace
const SPL_VIDEO_MIN_SECONDS = 0.5;
const SPL_VIDEO_OUT_MAX_BYTES = 12 * 1024 * 1024;     // web copy of a 30 s 720p clip is far smaller
const SPL_CAPTION_MAX = 140;
const SPL_MEDIA_PUBLIC_MAX = 18;
const SPL_MEDIA_PENDING_VIDEO_MAX = 30;               // held or flagged videos waiting on the box; protects disk
const SPL_MEDIA_STATUSES = ['held', 'published', 'flagged', 'rejected', 'expired'];
const SPL_THANKS = 'Thank you! We saved your nomination for the editor to review. We can’t promise a spot, but every nomination is read.';

function spl_init_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS spotlight_nominations (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        business_name VARCHAR(120) NOT NULL,
        town VARCHAR(32) NOT NULL,
        why TEXT NOT NULL,
        website VARCHAR(300) NULL,
        nominator_name VARCHAR(80) NULL,
        nominator_email VARCHAR(254) NULL,
        ip_hash CHAR(64) NOT NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'new',
        note VARCHAR(240) NULL,
        is_test TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_spl_status (status, created_at),
        KEY idx_spl_ip (ip_hash, created_at),
        KEY idx_spl_test (is_test)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    spl_media_init_schema($pdo);
}

function spl_clean(string $v, int $max, bool $multiline = false): string {
    $v = strip_tags($v);
    $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $v) ?? '';
    if ($multiline) {
        $v = preg_replace("/[ \t]+/u", ' ', $v) ?? '';
        $v = preg_replace("/\r\n?/", "\n", $v) ?? '';
        $v = preg_replace("/\n{3,}/", "\n\n", $v) ?? '';
        $v = trim($v);
    } else {
        $v = trim(preg_replace('/\s+/u', ' ', $v) ?? '');
    }
    if (mb_strlen($v) > $max) {
        $v = mb_substr($v, 0, $max);
    }
    return $v;
}

function spl_is_test(string ...$vals): bool {
    foreach ($vals as $v) {
        $lower = mb_strtolower(ltrim($v));
        if ($lower === 'test' || str_starts_with($lower, 'test:') || str_starts_with($lower, 'test :') || str_starts_with($lower, '[test]')) {
            return true;
        }
    }
    return false;
}

/** Accepts http(s) URLs only; returns '' when blank or unusable. Never a blocked host. */
function spl_clean_url(string $raw): string {
    $raw = trim($raw);
    if ($raw === '') {
        return '';
    }
    if (!preg_match('~^https?://~i', $raw)) {
        $raw = 'https://' . $raw;
    }
    if (mb_strlen($raw) > SPL_URL_MAX || !filter_var($raw, FILTER_VALIDATE_URL)) {
        return '';
    }
    $host = strtolower((string)parse_url($raw, PHP_URL_HOST));
    foreach (SUBMIT_BAD_HOSTS as $bad) {
        if ($host === $bad || str_ends_with($host, '.' . $bad)) {
            return '';
        }
    }
    return $raw;
}

function spl_rate_ok(PDO $pdo, string $ipHash, int $perDay): bool {
    $st = $pdo->prepare("SELECT COUNT(*) FROM spotlight_nominations WHERE ip_hash = ? AND created_at > (NOW() - INTERVAL 1 DAY)");
    $st->execute([$ipHash]);
    return (int)$st->fetchColumn() < $perDay;
}

function spl_admin_row(array $r): array {
    return [
        'id' => (int)$r['id'],
        'business_name' => (string)$r['business_name'],
        'town' => (string)$r['town'],
        'town_label' => SPL_TOWNS[(string)$r['town']] ?? (string)$r['town'],
        'why' => (string)$r['why'],
        'website' => (string)($r['website'] ?? ''),
        'nominator_name' => (string)($r['nominator_name'] ?? ''),
        'nominator_email' => (string)($r['nominator_email'] ?? ''),
        'status' => (string)$r['status'],
        'note' => (string)($r['note'] ?? ''),
        'is_test' => (int)($r['is_test'] ?? 0) === 1,
        'created_at' => (string)$r['created_at'],
        'ip_tag' => substr((string)($r['ip_hash'] ?? ''), 0, 8),
    ];
}

/* ---------------- optional photo / short video vignette ----------------
 * Same safety model as the Let's Connect flyer and Reader Photos:
 *  - the real type comes from magic bytes (never the browser's Content-Type);
 *  - photos are auto-rotated, stripped of all EXIF/GPS and re-encoded here (originals are never kept);
 *  - videos are stored as received, PRIVATE (outside public_html), and the box (spotlight_media.py) probes, screens,
 *    transcodes to H.264 MP4 with all metadata stripped, and hands a web copy + poster back;
 *  - nothing is public until the box check passes (status held -> published). Flagged media stays private.
 */

function spl_media_init_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS spotlight_media (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        nomination_id INT UNSIGNED NOT NULL,
        kind VARCHAR(8) NOT NULL,
        status VARCHAR(12) NOT NULL DEFAULT 'held',
        reason VARCHAR(200) NULL,
        caption VARCHAR(160) NULL,
        meta TEXT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_splm_nom (nomination_id),
        KEY idx_splm_status (status, kind, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function spl_media_private_dir(): string {
    $doc = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    $candidates = [];
    if ($doc !== '') {
        $candidates[] = dirname($doc) . '/fvdd-spotlight-media';
    }
    $candidates[] = __DIR__ . '/../private-uploads/spotlight-media';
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
    throw new RuntimeException('no writable spotlight media store');
}

function spl_media_public_dir(): string {
    $dir = connect_site_base() . '/images/spotlight-media';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    $ht = $dir . '/.htaccess';
    if (!is_file($ht) || strpos((string)@file_get_contents($ht), 'FVDD-SPLM-V1') === false) {
        @file_put_contents($ht, "# FVDD-SPLM-V1\nOptions -Indexes -ExecCGI\nRemoveHandler .php .phtml .php3 .php4 .php5 .php7 .php8 .phar\nRemoveType .php .phtml .phar\n"
            . "AddType video/mp4 .mp4\n"
            . "<IfModule mod_expires.c>\nExpiresActive On\nExpiresDefault \"access plus 1 hour\"\n</IfModule>\n"
            . "<IfModule mod_headers.c>\nHeader set Cache-Control \"public, max-age=3600\"\nHeader set X-Content-Type-Options \"nosniff\"\n</IfModule>\n");
    }
    if (!is_file($dir . '/index.html')) {
        @file_put_contents($dir . '/index.html', '');
    }
    if (!is_dir($dir) || !is_writable($dir)) {
        throw new RuntimeException('no writable public spotlight media dir');
    }
    return $dir;
}

function spl_media_json_path(): string {
    return connect_site_base() . '/data/spotlight-media.json';
}

/** Words the box read off a video/photo or heard in it, plus the reader's own text: vulgar, spam, political, competitor. */
function spl_text_flags(string $text, string $where): array {
    $flags = connect_flyer_text_flags($text);
    $out = [];
    foreach ($flags as $f) {
        $out[] = str_replace(' on flyer', ' ' . $where, $f);
    }
    if (spl_family_friendly_hit($text)) {
        $out[] = 'not family-friendly wording ' . $where;
    }
    return array_values(array_unique($out));
}

/**
 * Stricter family-friendly word check for reader media (fails closed: a hit only holds the media for a person to look at).
 * Looks at the text as written, with look-alike characters swapped (f*ck, sh1t, @ss), and with spaces/dots between letters removed (f u c k).
 */
function spl_family_friendly_hit(string $text): bool {
    // Long, unmistakable stems: matched anywhere inside a word.
    static $stems = ['fuck', 'fuk', 'shit', 'cunt', 'nigg', 'fagg', 'bitch', 'whore', 'slut', 'porn', 'blowjob', 'handjob', 'dildo', 'cumshot',
        'penis', 'vagina', 'orgasm', 'masturbat', 'erotic', 'horny', 'asshole', 'dickhead', 'pussy', 'titties', 'jizz', 'bukkake', 'hentai',
        'nude', 'naked', 'striptease', 'stripper', 'anal sex', 'sexting', 'sexual', 'bastard', 'retard', 'wanker', 'twat', 'bollocks',
        'motherfu', 'bullshit', 'dumbass', 'jackass', 'smartass', 'badass', 'goddamn', 'onlyfans', 'xxx', 'escort'];
    // Short words that sit inside innocent ones (class, cocktail, Essex): whole words only.
    static $words = ['ass', 'arse', 'sex', 'sexy', 'damn', 'dammit', 'crap', 'piss', 'pissed', 'hell', 'cock', 'dick', 'prick', 'tits', 'tit', 'boob',
        'boobs', 'cum', 'fag', 'rape', 'raped', 'rapist', 'nazi', 'wtf', 'stfu', 'milf', 'nsfw', 'kinky', 'fetish', 'thong', 'topless',
        'lingerie', 'booty', 'hooker', 'pimp', 'fck', 'fcuk', 'sht', 'btch', 'phuck', 'biatch', 'marijuana', 'cocaine', 'heroin', 'hookup', 'sext'];
    $lower = mb_strtolower($text);
    $leet = strtr($lower, ['@' => 'a', '$' => 's', '0' => 'o', '1' => 'i', '!' => 'i', '3' => 'e', '4' => 'a', '5' => 's', '7' => 't', '+' => 't', '¡' => 'i']);
    $variants = [$lower, $leet];
    foreach ([$lower, $leet] as $v) {
        // f*ck, f.u.c.k, f u c k, f-u-c-k: squeeze separators that sit between single letters
        $v2 = preg_replace('/(?<!\p{L})(\p{L})[\*\#\.\-_\s]+(?=\p{L}(?!\p{L}))/u', '$1', $v) ?? $v;
        $variants[] = $v2;
        $variants[] = preg_replace('/[\*\#]/u', '', $v) ?? $v;
    }
    foreach ($variants as $v) {
        $flat = ' ' . (preg_replace('/\s+/u', ' ', $v) ?? $v) . ' ';
        foreach ($stems as $st) {
            if (str_contains($flat, $st)) {
                return true;
            }
        }
        foreach ($words as $w) {
            if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($w, '/') . '(?![\p{L}\p{N}])/u', $flat)) {
                return true;
            }
        }
    }
    return false;
}

/** First name only for a public credit; letters, spaces, hyphens, apostrophes. */
function spl_public_first_name(string $name): string {
    $name = trim($name);
    if ($name === '' || !preg_match('/^[\p{L}][\p{L}\'’\-]{0,23}/u', $name, $m)) {
        return '';
    }
    return $m[0];
}

function spl_incoming_file(string $field): ?array {
    $f = $_FILES[$field] ?? null;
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
function spl_video_sniff(string $path): ?string {
    $fh = @fopen($path, 'rb');
    if (!$fh) {
        return null;
    }
    $head = (string)fread($fh, 128);
    fclose($fh);
    if (substr($head, 4, 4) === 'ftyp') {
        $brand = substr($head, 8, 4);
        if (in_array($brand, ['heic', 'heix', 'hevc', 'hevx', 'heim', 'heis', 'mif1', 'msf1', 'avif', 'avis', 'crx '], true)) {
            return null; // still images that share the container
        }
        return $brand === 'qt  ' ? 'mov' : 'mp4';
    }
    if (strncmp($head, "\x1A\x45\xDF\xA3", 4) === 0 && strpos($head, 'webm') !== false) {
        return 'webm';
    }
    return null;
}

function spl_video_finfo_ok(string $path, string $type): bool {
    if (!function_exists('finfo_open')) {
        return true;
    }
    $fi = finfo_open(FILEINFO_MIME_TYPE);
    $mime = (string)finfo_file($fi, $path);
    finfo_close($fi);
    $allowed = [
        'mp4' => ['video/mp4', 'video/x-m4v', 'video/quicktime', 'video/3gpp', 'video/3gpp2'],
        'mov' => ['video/quicktime', 'video/mp4'],
        'webm' => ['video/webm'],
    ];
    return in_array($mime, $allowed[$type] ?? [], true);
}

/** Duration in seconds from the MP4/MOV movie header, or null when it cannot be read cheaply (fragmented files, WebM). */
function spl_mp4_duration(string $path): ?float {
    $size = (int)@filesize($path);
    $fh = @fopen($path, 'rb');
    if (!$fh || $size < 16) {
        return null;
    }
    $walk = static function (int $start, int $end, ?string $want) use ($fh): ?array {
        $pos = $start;
        for ($i = 0; $i < 4000 && $pos + 8 <= $end; $i++) {
            fseek($fh, $pos);
            $h = (string)fread($fh, 16);
            if (strlen($h) < 8) {
                return null;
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
                return null;
            }
            if ($type === $want) {
                return [$pos + $hdr, $pos + $len];
            }
            $pos += $len;
        }
        return null;
    };
    try {
        $moov = $walk(0, $size, 'moov');
        if (!$moov) {
            return null;
        }
        $mvhd = $walk($moov[0], $moov[1], 'mvhd');
        if (!$mvhd) {
            return null;
        }
        fseek($fh, $mvhd[0]);
        $b = (string)fread($fh, 32);
        if (strlen($b) < 20) {
            return null;
        }
        $ver = ord($b[0]);
        if ($ver === 1) {
            $scale = (int)unpack('N', substr($b, 20, 4))[1];
            $dur = (float)unpack('J', substr($b, 24, 8))[1];
        } else {
            $scale = (int)unpack('N', substr($b, 12, 4))[1];
            $dur = (float)unpack('N', substr($b, 16, 4))[1];
        }
        if ($scale <= 0 || $dur <= 0) {
            return null;
        }
        return $dur / $scale;
    } finally {
        fclose($fh);
    }
}

/**
 * Validate an uploaded photo. Returns ['full', 'thumb', 'dims'] (re-encoded temp files).
 * Throws RuntimeException: photo too large | photo type not allowed | photo too small | photo unreadable.
 */
function spl_photo_prepare(string $tmp, int $size): array {
    if ($size <= 0 || $size > SPL_PHOTO_MAX_BYTES) {
        throw new RuntimeException('photo too large');
    }
    $type = photo_sniff_type($tmp);
    if ($type === null || !photo_finfo_ok($tmp, $type)) {
        throw new RuntimeException('photo type not allowed');
    }
    $full = $tmp . '.spl.jpg';
    $thumb = $tmp . '.spl-thumb.jpg';
    try {
        $d = connect_flyer_reencode($tmp, $type, $full, $thumb);
    } catch (Throwable $e) {
        @unlink($full);
        @unlink($thumb);
        throw new RuntimeException($type === 'heic' ? 'photo heic unsupported' : 'photo unreadable');
    }
    if ($d[0] < SPL_PHOTO_MIN_EDGE && $d[1] < SPL_PHOTO_MIN_EDGE) {
        @unlink($full);
        @unlink($thumb);
        throw new RuntimeException('photo too small');
    }
    return ['full' => $full, 'thumb' => $thumb, 'dims' => $d];
}

/**
 * Validate an uploaded video without decoding it. Returns ['ext', 'raw', 'seconds'].
 * Throws RuntimeException: video too large | video type not allowed | video too long | video unreadable length | video too short.
 * Duration is read from the container header (MP4/MOV moov, WebM Info). Over 30.05 s, or unreadable, is refused
 * and the temporary upload is left for PHP to delete at the end of the request (it is never stored).
 */
function spl_video_prepare(string $tmp, int $size): array {
    if ($size <= 0 || $size > SPL_VIDEO_MAX_BYTES) {
        throw new RuntimeException('video too large');
    }
    $type = spl_video_sniff($tmp);
    if ($type === null || !spl_video_finfo_ok($tmp, $type)) {
        throw new RuntimeException('video type not allowed');
    }
    $info = $type === 'webm' ? nbv_webm_info($tmp) : nbv_mp4_info($tmp);
    $secs = $info['seconds'] ?? null;
    if ($secs === null || $secs <= 0) {
        throw new RuntimeException('video unreadable length');
    }
    if ($secs < SPL_VIDEO_MIN_SECONDS) {
        throw new RuntimeException('video too short');
    }
    if ($secs > SPL_VIDEO_MAX_SECONDS + SPL_VIDEO_TOLERANCE_SECONDS) {
        throw new RuntimeException('video too long');
    }
    return ['ext' => $type, 'raw' => $tmp, 'seconds' => $secs];
}

function spl_media_discard(array $prep): void {
    foreach (['full', 'thumb'] as $k) {
        if (!empty($prep[$k])) {
            @unlink($prep[$k]);
        }
    }
}

function spl_video_backlog(PDO $pdo): int {
    return (int)$pdo->query("SELECT COUNT(*) FROM spotlight_media WHERE kind = 'video' AND status IN ('held','flagged')")->fetchColumn();
}

/** Save a validated photo (private) and queue it for the box check. status: held, or flagged when the reader's own text tripped a filter. */
function spl_photo_store(PDO $pdo, int $nominationId, array $prep, string $caption, string $status, string $reason): int {
    $pdo->prepare('INSERT INTO spotlight_media (nomination_id, kind, status, reason, caption, meta) VALUES (?,?,?,?,?,?)')
        ->execute([$nominationId, 'photo', $status, $reason !== '' ? $reason : null, $caption !== '' ? $caption : null, json_encode(['w' => $prep['dims'][0], 'h' => $prep['dims'][1], 'tw' => $prep['dims'][2], 'th' => $prep['dims'][3]])]);
    $mid = (int)$pdo->lastInsertId();
    try {
        $dir = spl_media_private_dir();
        connect_flyer_move($prep['full'], "$dir/$mid.jpg");
        connect_flyer_move($prep['thumb'], "$dir/$mid-thumb.jpg");
    } catch (Throwable $e) {
        $pdo->prepare('DELETE FROM spotlight_media WHERE id = ?')->execute([$mid]);
        throw $e;
    }
    return $mid;
}

function spl_video_store(PDO $pdo, int $nominationId, array $prep, string $caption, string $status, string $reason): int {
    $meta = ['ext' => $prep['ext']];
    if ($prep['seconds'] !== null) {
        $meta['claimed_seconds'] = round((float)$prep['seconds'], 1);
    }
    $pdo->prepare('INSERT INTO spotlight_media (nomination_id, kind, status, reason, caption, meta) VALUES (?,?,?,?,?,?)')
        ->execute([$nominationId, 'video', $status, $reason !== '' ? $reason : null, $caption !== '' ? $caption : null, json_encode($meta)]);
    $mid = (int)$pdo->lastInsertId();
    try {
        $dir = spl_media_private_dir();
        connect_flyer_move($prep['raw'], "$dir/$mid.raw." . $prep['ext'], true);
    } catch (Throwable $e) {
        $pdo->prepare('DELETE FROM spotlight_media WHERE id = ?')->execute([$mid]);
        throw $e;
    }
    return $mid;
}

function spl_media_row(PDO $pdo, int $id): ?array {
    $st = $pdo->prepare('SELECT m.*, n.business_name, n.town, n.nominator_name, n.is_test FROM spotlight_media m JOIN spotlight_nominations n ON n.id = m.nomination_id WHERE m.id = ?');
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}

function spl_media_meta(array $row): array {
    $m = json_decode((string)($row['meta'] ?? ''), true);
    return is_array($m) ? $m : [];
}

function spl_media_private_files(int $id): array {
    $dir = spl_media_private_dir();
    return array_merge(
        ["$dir/$id.jpg", "$dir/$id-thumb.jpg", "$dir/$id.mp4", "$dir/$id.poster.jpg"],
        glob("$dir/$id.raw.*") ?: [],
        glob("$dir/$id.part.*") ?: []
    );
}

function spl_media_unpublish_files(int $id): void {
    try {
        foreach (glob(spl_media_public_dir() . '/' . $id . '-*') ?: [] as $p) {
            if (basename($p) !== 'index.html') {
                @unlink($p);
            }
        }
    } catch (Throwable $e) {
        // continue
    }
}

function spl_media_delete_files(int $id): int {
    spl_media_unpublish_files($id);
    $n = 0;
    try {
        foreach (spl_media_private_files($id) as $p) {
            if (is_file($p) && @unlink($p)) {
                $n++;
            }
        }
    } catch (Throwable $e) {
        // continue
    }
    return $n;
}

/** Copy the screened files into /images/spotlight-media/. True when public copies exist. */
function spl_media_publish(PDO $pdo, int $id): bool {
    $row = spl_media_row($pdo, $id);
    if (!$row) {
        return false;
    }
    $dir = spl_media_private_dir();
    $meta = spl_media_meta($row);
    $pub = spl_media_public_dir();
    if ($row['kind'] === 'photo') {
        $full = "$dir/$id.jpg";
        if (!is_file($full)) {
            return false;
        }
        $thumb = is_file("$dir/$id-thumb.jpg") ? "$dir/$id-thumb.jpg" : $full;
        spl_media_unpublish_files($id);
        $tag = substr((string)sha1_file($full), 0, 8);
        @copy($full, "$pub/$id-$tag.jpg");
        @copy($thumb, "$pub/$id-$tag-thumb.jpg");
        @chmod("$pub/$id-$tag.jpg", 0644);
        @chmod("$pub/$id-$tag-thumb.jpg", 0644);
        if (!is_file("$pub/$id-$tag.jpg") || !is_file("$pub/$id-$tag-thumb.jpg")) {
            return false;
        }
        $meta['src'] = "/images/spotlight-media/$id-$tag.jpg";
        $meta['thumb'] = "/images/spotlight-media/$id-$tag-thumb.jpg";
    } else {
        $mp4 = "$dir/$id.mp4";
        $poster = "$dir/$id.poster.jpg";
        if (!is_file($mp4) || !is_file($poster)) {
            return false;
        }
        spl_media_unpublish_files($id);
        $tag = substr((string)sha1_file($mp4), 0, 8);
        @copy($mp4, "$pub/$id-$tag.mp4");
        @copy($poster, "$pub/$id-$tag-poster.jpg");
        @chmod("$pub/$id-$tag.mp4", 0644);
        @chmod("$pub/$id-$tag-poster.jpg", 0644);
        if (!is_file("$pub/$id-$tag.mp4") || !is_file("$pub/$id-$tag-poster.jpg")) {
            return false;
        }
        $meta['src'] = "/images/spotlight-media/$id-$tag.mp4";
        $meta['poster'] = "/images/spotlight-media/$id-$tag-poster.jpg";
        foreach (glob("$dir/$id.raw.*") ?: [] as $raw) { // the original is no longer needed once the clean web copy is live
            @unlink($raw);
        }
    }
    $pdo->prepare("UPDATE spotlight_media SET status = 'published', reason = NULL, meta = ? WHERE id = ?")
        ->execute([json_encode($meta), $id]);
    return true;
}

function spl_media_alt(array $row, array $meta): string {
    $cap = trim((string)($row['caption'] ?? ''));
    $biz = (string)$row['business_name'];
    $kind = $row['kind'] === 'video' ? 'Video' : 'Photo';
    return $cap !== '' ? $cap : ($kind . ' shared by a reader: ' . $biz);
}

function spl_media_public_row(array $r): array {
    $meta = spl_media_meta($r);
    $town = (string)$r['town'];
    $item = [
        'id' => (int)$r['id'],
        'kind' => (string)$r['kind'],
        'business' => (string)$r['business_name'],
        'town' => $town,
        'town_label' => SPL_TOWNS[$town] ?? $town,
        'caption' => (string)($r['caption'] ?? ''),
        'alt' => spl_media_alt($r, $meta),
        'credit' => spl_public_first_name((string)($r['nominator_name'] ?? '')),
        'w' => (int)($meta['w'] ?? 0),
        'h' => (int)($meta['h'] ?? 0),
        'src' => (string)($meta['src'] ?? ''),
    ];
    if ($r['kind'] === 'video') {
        $item['poster'] = (string)($meta['poster'] ?? '');
        $item['duration'] = (int)round((float)($meta['duration'] ?? 0));
    } else {
        $item['thumb'] = (string)($meta['thumb'] ?? '');
        $item['w'] = (int)($meta['tw'] ?? $item['w']);
        $item['h'] = (int)($meta['th'] ?? $item['h']);
    }
    return $item;
}

/** Rewrite /data/spotlight-media.json (public items only: no emails, no IP tags). Returns the count. */
function spl_media_write_json(PDO $pdo): int {
    $st = $pdo->query("SELECT m.*, n.business_name, n.town, n.nominator_name, n.is_test
        FROM spotlight_media m JOIN spotlight_nominations n ON n.id = m.nomination_id
        WHERE m.status = 'published' ORDER BY m.created_at DESC, m.id DESC LIMIT " . (int)SPL_MEDIA_PUBLIC_MAX);
    $rows = array_map('spl_media_public_row', $st ? $st->fetchAll(PDO::FETCH_ASSOC) : []);
    $payload = json_encode(['updated' => poll_now()->format(DATE_ATOM), 'items' => $rows], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
    $path = spl_media_json_path();
    if (!is_dir(dirname($path))) {
        @mkdir(dirname($path), 0755, true);
    }
    $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (file_put_contents($tmp, (string)$payload, LOCK_EX) === false || !rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('could not write spotlight-media.json');
    }
    @chmod($path, 0644);
    return count($rows);
}

function spl_media_admin_row(array $r): array {
    $meta = spl_media_meta($r);
    return [
        'id' => (int)$r['id'],
        'nomination_id' => (int)$r['nomination_id'],
        'kind' => (string)$r['kind'],
        'status' => (string)$r['status'],
        'reason' => (string)($r['reason'] ?? ''),
        'caption' => (string)($r['caption'] ?? ''),
        'business_name' => (string)($r['business_name'] ?? ''),
        'town_label' => SPL_TOWNS[(string)($r['town'] ?? '')] ?? (string)($r['town'] ?? ''),
        'is_test' => (int)($r['is_test'] ?? 0) === 1,
        'created_at' => (string)$r['created_at'],
        'duration' => isset($meta['duration']) ? (float)$meta['duration'] : null,
        'has_web_copy' => $r['kind'] === 'photo' ? true : (is_file(spl_media_private_dir() . '/' . $r['id'] . '.mp4')),
    ];
}

/** Letters and digits only, lowercased, for matching a nomination to a featured business. */
function spl_name_key(string $s): string {
    $s = mb_strtolower($s);
    return (string)(preg_replace('/[^\p{L}\p{N}]+/u', '', $s) ?? $s);
}

/**
 * Relative paths (no leading slash) of files this featured spotlight may have on the web host:
 * its permalink, house art, optional licensed photo, and every associated reader photo/video/poster.
 * $row is a spotlight_media admin row (may be omitted).
 */
function spl_expire_page_paths(string $id): array {
    if (!preg_match('/^[a-z0-9-]+$/', $id) || $id === 'index') {
        return [];
    }
    $out = ['spotlight/' . $id . '/index.html'];
    foreach (['svg', 'jpg', 'jpeg', 'png', 'webp'] as $ext) {
        $out[] = 'images/spotlight/art-' . $id . '.' . $ext;
        $out[] = 'images/spotlight/' . $id . '.' . $ext;
    }
    return $out;
}

function spl_expire_list_existing(array $relPaths): array {
    $base = rtrim(connect_site_base(), '/');
    $found = [];
    foreach ($relPaths as $rel) {
        $rel = ltrim(str_replace('\\', '/', $rel), '/');
        if ($rel === '' || str_contains($rel, '..') || str_starts_with($rel, '/')) {
            continue;
        }
        $full = $base . '/' . $rel;
        if (is_file($full)) {
            $found[] = $rel;
        }
    }
    return $found;
}

function spl_expire_media_file_names(int $id): array {
    $out = [];
    try {
        foreach (glob(spl_media_public_dir() . '/' . $id . '-*') ?: [] as $p) {
            if (is_file($p) && basename($p) !== 'index.html') {
                $out[] = 'images/spotlight-media/' . basename($p);
            }
        }
        foreach (spl_media_private_files($id) as $p) {
            if (is_file($p)) {
                $out[] = 'fvdd-spotlight-media/' . basename($p);
            }
        }
    } catch (Throwable $e) {
        // continue
    }
    return $out;
}
