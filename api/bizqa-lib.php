<?php
/**
 * Shared helpers for "Meet a Local Business Owner" (Q&A features on /get-to-know/).
 *
 * Live on /get-to-know/ as of Dec 7, 2026 (Paul, pt1005u). Every row is HELD; nothing is auto-posted.
 * BIZQA_PREVIEW_ONLY is false. BIZQA_WEBHOOK_ENABLED, BIZQA_NTFY_ENABLED and BIZQA_FEED_ENABLED are on.
 * The public feed is /data/bizqa.json (published features only). Webhook event: bizqa.submitted (never for TEST rows).
 * Photos stay UNCHECKED until reviewed by eye (nudenet is not installed on the box).
 *
 * Two ways in: kind=owner (the owner answers the standard questions) and kind=nominate (a reader nominates a business; it is
 * only a lead for Paul, never published, nothing is sent to the business).
 * Statuses: held (every new row; PRIVATE), published (Paul approved; the only public status), rejected, closed (a nomination Paul handled).
 * Never public: email, phone, nominator details, IP hash, the owner's private notes. Never auto-posted.
 */
declare(strict_types=1);

require_once __DIR__ . '/profiles-lib.php';   // volunteer-lib, newsletters-lib, neighbors-lib, legal-consent + gtk_* text helpers
require_once __DIR__ . '/neighbors-video-lib.php';

const BIZQA_PREVIEW_ONLY = false;         // live as of Dec 7, 2026 (pt1005u); submissions stay held
const BIZQA_WEBHOOK_ENABLED = true;       // wake the reader-submissions routine (event bizqa.submitted) once per finished row; never for TEST
const BIZQA_NTFY_ENABLED = true;          // push Paul a notification on a new owner submission (not TEST)
const BIZQA_FEED_ENABLED = true;          // write /data/bizqa.json on approve (published features only)
const BIZQA_TOWNS = ['batavia' => 'Batavia', 'geneva' => 'Geneva', 'st-charles' => 'St. Charles'];
const BIZQA_STATUSES = ['held', 'published', 'rejected', 'closed'];
const BIZQA_NAME_MAX = 80;
const BIZQA_PERSON_MAX = 60;
const BIZQA_TYPE_MAX = 60;
const BIZQA_ADDR_MAX = 160;
const BIZQA_ANSWER_MAX = 600;
const BIZQA_ANSWER_MIN = 20;
const BIZQA_WHY_MAX = 500;
const BIZQA_PER_DAY = 3;
const BIZQA_BURST_MAX = 6;
const BIZQA_BURST_WINDOW = 3600;
const BIZQA_PHOTO_MIN_EDGE = 400;
const BIZQA_VIDEO_MAX_BYTES = 62914560;   // 60 MB raw upload; larger files should be sent as a YouTube link
const BIZQA_VIDEO_MAX_SECONDS = 200.0;    // "about 3 minutes" plus a little slack
const BIZQA_VIDEO_PENDING_MAX = 6;        // uploaded videos waiting for Paul to move them to YouTube (protects disk)
const BIZQA_THANKS_OWNER = "Thank you! Your answers were received. Every Q&A is read by a person before it goes up, so it won't appear right away. If we have a question, we'll write to the email you gave. It is never shown on the site.";
const BIZQA_THANKS_NOMINATE = "Thank you for the nomination! We read every one. We'll reach out to the business ourselves, and nothing is posted unless the owner says yes.";
const BIZQA_QUESTIONS = [
    'q_start'     => ['How did you get started?', true],
    'q_different' => ['What makes your business different?', true],
    'q_day'       => ['What is a typical day like?', true],
    'q_town'      => ['What is your favorite thing about this town?', true],
    'q_spot'      => ['What is a favorite local spot besides your own?', false],
    'q_advice'    => ['What advice would you give someone starting a business?', false],
    'q_coming'    => ['Is anything coming up that customers should know about?', false],
];

function bizqa_init_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS bizqa_features (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        kind VARCHAR(10) NOT NULL DEFAULT 'owner',
        status VARCHAR(12) NOT NULL DEFAULT 'held',
        business_name VARCHAR(80) NOT NULL DEFAULT '',
        business_type VARCHAR(60) NOT NULL DEFAULT '',
        owner_name VARCHAR(60) NOT NULL DEFAULT '',
        town VARCHAR(16) NOT NULL DEFAULT 'batavia',
        address VARCHAR(160) NULL,
        website VARCHAR(300) NULL,
        answers MEDIUMTEXT NULL,
        why TEXT NULL,
        contact_email VARCHAR(120) NULL,
        contact_phone VARCHAR(30) NULL,
        nominator_name VARCHAR(60) NULL,
        photo_status VARCHAR(10) NOT NULL DEFAULT 'none',
        photo_meta TEXT NULL,
        video_status VARCHAR(10) NOT NULL DEFAULT 'none',
        video_url VARCHAR(200) NULL,
        video_meta TEXT NULL,
        flags VARCHAR(400) NULL,
        hold_reason VARCHAR(200) NULL,
        verify_note VARCHAR(240) NULL,
        ip_hash CHAR(64) NULL,
        is_test TINYINT(1) NOT NULL DEFAULT 0,
        is_preview TINYINT(1) NOT NULL DEFAULT 0,
        consented_at DATETIME NULL,
        webhook_fired_at DATETIME NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        published_at DATETIME NULL,
        KEY idx_status (status), KEY idx_ip (ip_hash, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/** The key only the private preview page carries (derived from the pipeline token; never the token itself). */
function bizqa_preview_key(): string {
    $t = (string)(poll_config()['pipeline_token'] ?? '');
    return $t === '' ? '' : substr(hash_hmac('sha256', 'bizqa-preview-v1', $t), 0, 32);
}

function bizqa_preview_key_ok(string $given): bool {
    $k = bizqa_preview_key();
    return $k !== '' && hash_equals($k, $given);
}

/** YouTube video id from a watch, youtu.be, shorts or embed link; null when it is not one. */
function bizqa_youtube_id(string $url): ?string {
    $url = trim($url);
    if (!preg_match('~^https?://(?:www\.|m\.)?(?:youtube\.com|youtu\.be|youtube-nocookie\.com)/~i', $url)) return null;
    if (preg_match('~[?&]v=([A-Za-z0-9_-]{11})(?:[&#]|$)~', $url, $m)) return $m[1];
    if (preg_match('~^https?://youtu\.be/([A-Za-z0-9_-]{11})(?:[?&#/]|$)~i', $url, $m)) return $m[1];
    if (preg_match('~youtube(?:-nocookie)?\.com/(?:shorts|embed|live)/([A-Za-z0-9_-]{11})(?:[?&#/]|$)~i', $url, $m)) return $m[1];
    return null;
}

function bizqa_phone(string $raw): ?string {
    $raw = trim($raw);
    if ($raw === '') return null;
    $d = preg_replace('/\D+/', '', $raw) ?? '';
    if (strlen($d) === 11 && $d[0] === '1') $d = substr($d, 1);
    return strlen($d) === 10 ? $d : null;
}

function bizqa_private_dir(): string {
    $doc = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    $cands = [];
    if ($doc !== '') $cands[] = dirname($doc) . '/fvdd-bizqa-media';
    $cands[] = __DIR__ . '/../private-uploads/bizqa-media';
    foreach ($cands as $dir) {
        if (!is_dir($dir)) @mkdir($dir, 0750, true);
        if (is_dir($dir) && is_writable($dir)) {
            if (!is_file($dir . '/.htaccess')) {
                @file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\nOptions -Indexes -ExecCGI\nRemoveHandler .php .phtml .php3 .php4 .php5 .php7 .php8 .phar\n");
            }
            if (!is_file($dir . '/index.html')) @file_put_contents($dir . '/index.html', '');
            return $dir;
        }
    }
    throw new RuntimeException('no writable bizqa media store');
}

function bizqa_public_dir(): string {
    $dir = nb_site_base() . '/images/bizqa';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    if (!is_file($dir . '/.htaccess')) {
        @file_put_contents($dir . '/.htaccess', "Options -Indexes -ExecCGI\nRemoveHandler .php .phtml .php3 .php4 .php5 .php7 .php8 .phar\nRemoveType .php .phtml .phar\n");
    }
    if (!is_file($dir . '/index.html')) @file_put_contents($dir . '/index.html', '');
    if (!is_dir($dir) || !is_writable($dir)) throw new RuntimeException('no writable public bizqa dir');
    return $dir;
}

/** Validate an uploaded owner video (up to ~3 min, 60 MB, 1080p). Returns ['type','seconds','w','h','bytes']; throws with a visitor message. */
function bizqa_video_validate(string $tmp, int $size): array {
    if ($size <= 0 || $size > BIZQA_VIDEO_MAX_BYTES) throw new RuntimeException('That video is larger than 60 MB. Please send a YouTube link instead, or trim the video.');
    $type = nbv_sniff($tmp);
    if ($type === null || !nbv_finfo_ok($tmp, $type)) throw new RuntimeException(NBV_MSG_TYPE);
    $info = $type === 'webm' ? nbv_webm_info($tmp) : nbv_mp4_info($tmp);
    if (empty($info['video'])) throw new RuntimeException(NBV_MSG_TYPE);
    $secs = $info['seconds'];
    $ff = nbv_ffprobe_seconds($tmp);
    if ($ff !== null && ($secs === null || $ff > $secs)) $secs = $ff;
    if ($secs === null || $secs <= 0) throw new RuntimeException(NBV_MSG_UNREADABLE);
    if ($secs > BIZQA_VIDEO_MAX_SECONDS) throw new RuntimeException('Videos can be up to about 3 minutes. Please trim it, or send a YouTube link instead.');
    if ($secs < NBV_MIN_SECONDS) throw new RuntimeException(NBV_MSG_TYPE);
    $w = (int)$info['w']; $h = (int)$info['h'];
    if ($w <= 0 || $h <= 0) throw new RuntimeException(NBV_MSG_UNREADABLE);
    if (max($w, $h) > NBV_MAX_LONG_EDGE || min($w, $h) > NBV_MAX_SHORT_EDGE) throw new RuntimeException(NBV_MSG_BIG);
    return ['type' => $type, 'seconds' => round($secs, 1), 'w' => $w, 'h' => $h, 'bytes' => $size];
}

/** Check the optional photo and video BEFORE anything is stored. Throws RuntimeException(message, httpCode) after deleting temp files. */
function bizqa_intake_media(bool $wantVideoUpload): array {
    $photo = null; $video = null;
    $pin = nb_incoming_photo();
    $vin = nbv_incoming();
    $discard = static function () use (&$photo, &$vin): void {
        if ($photo) { @unlink($photo[0]); @unlink($photo[1]); }
        if ($vin && $vin['tmp_name'] !== '' && is_file($vin['tmp_name'])) @unlink($vin['tmp_name']);
    };
    if ($pin) {
        $pe = (int)$pin['error'];
        if ($pe === UPLOAD_ERR_INI_SIZE || $pe === UPLOAD_ERR_FORM_SIZE || $pin['size'] > NB_PHOTO_MAX_BYTES) { $discard(); throw new RuntimeException('That photo is too large. Please send one under 8 MB, or leave the photo out.', 413); }
        if ($pe !== UPLOAD_ERR_OK || !is_uploaded_file($pin['tmp_name'])) { $discard(); throw new RuntimeException('The photo could not be uploaded. Please try again, or leave the photo out.', 400); }
        try {
            $photo = nb_reencode_upload($pin['tmp_name'], $pin['size'], NB_PHOTO_MAX_BYTES, BIZQA_PHOTO_MIN_EDGE);
        } catch (Throwable $ex) {
            $m = $ex->getMessage(); $discard();
            if ($m === 'photo too small') throw new RuntimeException('That photo is too small. Please use one at least ' . BIZQA_PHOTO_MIN_EDGE . ' pixels on the long edge.', 400);
            if ($m === 'photo too large') throw new RuntimeException('That photo is too large. Please send one under 8 MB, or leave the photo out.', 413);
            if ($m === 'photo type not allowed') throw new RuntimeException('That file does not look like a photo. Please send a JPEG, PNG, WebP, or HEIC image.', 415);
            if ($m === 'heic unsupported') throw new RuntimeException('We could not read that HEIC photo. Please send a JPEG or PNG.', 415);
            throw new RuntimeException('We couldn’t read that image. Please try a different JPEG, PNG, or WebP.', 400);
        }
    }
    if ($vin) {
        if (!$wantVideoUpload) { $discard(); throw new RuntimeException('Please send either a YouTube link or a video file, not both.', 400); }
        $ve = (int)$vin['error'];
        if ($ve === UPLOAD_ERR_INI_SIZE || $ve === UPLOAD_ERR_FORM_SIZE || $vin['size'] > BIZQA_VIDEO_MAX_BYTES) { $discard(); throw new RuntimeException('That video is larger than 60 MB. Please send a YouTube link instead, or trim the video.', 413); }
        if ($ve !== UPLOAD_ERR_OK || !is_uploaded_file($vin['tmp_name'])) { $discard(); throw new RuntimeException('The video could not be uploaded. Please try again, or send a YouTube link.', 400); }
        try { $info = bizqa_video_validate($vin['tmp_name'], $vin['size']); }
        catch (Throwable $ex) { $discard(); throw new RuntimeException($ex->getMessage(), 415); }
        $video = ['tmp' => $vin['tmp_name'], 'info' => $info];
    }
    return ['photo' => $photo, 'video' => $video];
}

function bizqa_media_discard(array $media): void {
    if (!empty($media['photo'])) { @unlink($media['photo'][0]); @unlink($media['photo'][1]); }
    if (!empty($media['video']['tmp']) && is_file($media['video']['tmp'])) @unlink($media['video']['tmp']);
}

/** Move checked media into the PRIVATE store. Returns [photo_status, photo_meta|null, video_status, video_meta|null]. */
function bizqa_media_store(int $id, array $media): array {
    $ps = 'none'; $pm = null; $vs = 'none'; $vm = null;
    if (!empty($media['photo'])) {
        [$tw, $tt, $w, $h] = $media['photo'];
        $dir = bizqa_private_dir(); $ok = true;
        foreach ([[$tw, "$dir/p$id.jpg"], [$tt, "$dir/p$id-thumb.jpg"]] as [$from, $to]) {
            if (!@rename($from, $to) && !@copy($from, $to)) $ok = false;
            @unlink($from); @chmod($to, 0640);
        }
        if ($ok) { $ps = 'held'; $pm = json_encode(['w' => $w, 'h' => $h]); }
    }
    if (!empty($media['video'])) {
        $i = $media['video']['info'];
        $dest = bizqa_private_dir() . "/v$id.raw." . $i['type'];
        if (@move_uploaded_file($media['video']['tmp'], $dest) || @rename($media['video']['tmp'], $dest)) {
            @chmod($dest, 0640);
            $vs = 'raw';
            $vm = json_encode(['type' => $i['type'], 'seconds' => $i['seconds'], 'w' => $i['w'], 'h' => $i['h'], 'bytes' => $i['bytes']]);
        } else { @unlink($media['video']['tmp']); }
    }
    return [$ps, $pm, $vs, $vm];
}

function bizqa_private_files(int $id): array {
    $dir = bizqa_private_dir();
    return array_merge(["$dir/p$id.jpg", "$dir/p$id-thumb.jpg"], glob("$dir/v$id.raw.*") ?: []);
}

function bizqa_public_files(int $id): array {
    $dir = bizqa_public_dir();
    return array_merge(glob("$dir/b$id.*") ?: [], glob("$dir/b$id-thumb.*") ?: []);
}

function bizqa_media_delete(int $id, bool $photo = true, bool $video = true): int {
    $n = 0;
    try {
        foreach (array_merge(bizqa_private_files($id), bizqa_public_files($id)) as $p) {
            $isVideo = (bool)preg_match('~/v\d+\.~', $p);
            if (($isVideo && !$video) || (!$isVideo && !$photo)) continue;
            if (is_file($p) && @unlink($p)) $n++;
        }
    } catch (Throwable $e) { /* continue */ }
    return $n;
}

/** Copy the approved photo to the public folder (webp when possible). Returns meta or null. */
function bizqa_publish_photo(int $id, array $row, string $alt): ?array {
    $priv = bizqa_private_dir(); $pub = bizqa_public_dir();
    if (!in_array((string)$row['photo_status'], ['held', 'ok', 'published'], true) || !is_file("$priv/p$id.jpg")) return null;
    $pm = json_decode((string)($row['photo_meta'] ?? ''), true) ?: [];
    $meta = ['w' => (int)($pm['w'] ?? 0), 'h' => (int)($pm['h'] ?? 0), 'alt' => mb_substr($alt, 0, 160)];
    $th = is_file("$priv/p$id-thumb.jpg") ? "$priv/p$id-thumb.jpg" : "$priv/p$id.jpg";
    foreach ([['src', "$priv/p$id.jpg", "b$id"], ['thumb', $th, "b$id-thumb"]] as [$k, $from, $name]) {
        if (nb_write_webp($from, "$pub/$name.webp")) { $meta[$k] = "/images/bizqa/$name.webp"; @chmod("$pub/$name.webp", 0644); }
        else { @copy($from, "$pub/$name.jpg"); @chmod("$pub/$name.jpg", 0644); $meta[$k] = "/images/bizqa/$name.jpg"; }
    }
    return $meta;
}

/** Reasons a reviewer should look twice. */
function bizqa_flags(array $texts): array {
    $out = gtk_flags($texts);
    $all = implode("\n", array_filter($texts, static fn($t) => (string)$t !== ''));
    if (preg_match('/(?<!\d)(?:\+?1[\s.-]?)?\(?\d{3}\)?[\s.-]\d{3}[\s.-]\d{4}(?!\d)/', $all)) $out[] = 'contains a phone number';
    if (preg_match('/\b(?:vote for|elect|election|republican|democrat|trump|biden|harris|maga)\b/i', $all)) $out[] = 'possibly political';
    return array_values(array_unique($out));
}

function bizqa_public_row(array $r): array {
    $pm = json_decode((string)($r['photo_meta'] ?? ''), true) ?: [];
    $ans = json_decode((string)($r['answers'] ?? ''), true) ?: [];
    $qa = [];
    foreach (BIZQA_QUESTIONS as $key => [$label]) {
        $a = trim((string)($ans[$key] ?? ''));
        if ($a !== '') $qa[] = ['q' => $label, 'a' => $a];
    }
    $out = [
        'id' => 'bq' . (int)$r['id'], 'num' => (int)$r['id'], 'business' => (string)$r['business_name'], 'type' => (string)$r['business_type'],
        'owner' => (string)$r['owner_name'], 'town' => (string)$r['town'], 'address' => (string)($r['address'] ?? ''),
        'website' => (string)($r['website'] ?? ''), 'qa' => $qa, 'published' => substr((string)($r['published_at'] ?? ''), 0, 10),
        'photo' => !empty($pm['src']) ? ['src' => $pm['src'], 'thumb' => $pm['thumb'] ?? $pm['src'], 'w' => $pm['w'] ?? 0, 'h' => $pm['h'] ?? 0, 'alt' => $pm['alt'] ?? ''] : null,
        'video' => null,
    ];
    if ((string)$r['video_status'] === 'link' || (string)$r['video_status'] === 'posted') {
        $yt = bizqa_youtube_id((string)($r['video_url'] ?? ''));
        if ($yt) $out['video'] = ['youtube' => $yt];
    }
    return $out;
}

function bizqa_admin_row(array $r): array {
    $ans = json_decode((string)($r['answers'] ?? ''), true) ?: [];
    return [
        'num' => (int)$r['id'], 'kind' => (string)$r['kind'], 'status' => (string)$r['status'], 'business' => (string)$r['business_name'],
        'type' => (string)$r['business_type'], 'owner' => (string)$r['owner_name'], 'town' => (string)$r['town'],
        'address' => (string)($r['address'] ?? ''), 'website' => (string)($r['website'] ?? ''), 'answers' => $ans, 'why' => (string)($r['why'] ?? ''),
        'contact_email' => (string)($r['contact_email'] ?? ''), 'contact_phone' => (string)($r['contact_phone'] ?? ''),
        'nominator_name' => (string)($r['nominator_name'] ?? ''), 'photo_status' => (string)$r['photo_status'], 'video_status' => (string)$r['video_status'],
        'video_url' => (string)($r['video_url'] ?? ''), 'video_meta' => json_decode((string)($r['video_meta'] ?? ''), true) ?: null,
        'flags' => (string)($r['flags'] ?? ''), 'hold_reason' => (string)($r['hold_reason'] ?? ''), 'verify_note' => (string)($r['verify_note'] ?? ''),
        'ip8' => substr((string)($r['ip_hash'] ?? ''), 0, 8), 'is_test' => (int)$r['is_test'], 'is_preview' => (int)$r['is_preview'], 'created_at' => (string)$r['created_at'], 'published_at' => (string)($r['published_at'] ?? ''),
    ];
}

function bizqa_live_rows(PDO $pdo): array {
    $st = $pdo->query("SELECT * FROM bizqa_features WHERE kind = 'owner' AND status = 'published' AND is_test = 0 ORDER BY published_at DESC, id DESC LIMIT 200");
    return $st ? ($st->fetchAll(PDO::FETCH_ASSOC) ?: []) : [];
}

function bizqa_json_path(): string {
    return nb_site_base() . '/data/bizqa.json';
}

/** Public feed (only when not previewing). Atomic write. Returns the number of live features, or -1 when disabled. */
function bizqa_write_json(PDO $pdo): int {
    if (BIZQA_PREVIEW_ONLY || !BIZQA_FEED_ENABLED) return -1;
    $items = array_map('bizqa_public_row', bizqa_live_rows($pdo));
    $path = bizqa_json_path(); $tmp = $path . '.tmp' . bin2hex(random_bytes(3));
    if (@file_put_contents($tmp, json_encode(['items' => $items], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n") === false || !@rename($tmp, $path)) { @unlink($tmp); throw new RuntimeException('could not write bizqa.json'); }
    @chmod($path, 0644);
    return count($items);
}

/** Fire-and-forget wake (event bizqa.submitted), once per finished owner row, never for TEST or preview rows, and only when enabled. */
function bizqa_queue_webhook(PDO $pdo, int $id): void {
    if (!BIZQA_WEBHOOK_ENABLED || BIZQA_PREVIEW_ONLY) return;
    try {
        aal_webhook_boot();
        $st = $pdo->prepare('SELECT is_test, is_preview, status, kind FROM bizqa_features WHERE id = ?');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row || (int)$row['is_test'] === 1 || (int)$row['is_preview'] === 1) return;
        $claim = $pdo->prepare('UPDATE bizqa_features SET webhook_fired_at = ? WHERE id = ? AND webhook_fired_at IS NULL');
        $claim->execute([poll_now()->format('Y-m-d H:i:s'), $id]);
        if ($claim->rowCount() < 1) return;
        $GLOBALS['aal_pending_webhooks'] = (array)($GLOBALS['aal_pending_webhooks'] ?? []);
        $GLOBALS['aal_pending_webhooks'][] = ['event' => 'bizqa.submitted', 'id' => $id, 'kind' => (string)$row['kind'], 'status' => (string)$row['status']];
    } catch (Throwable $e) {
        error_log('bizqa webhook queue failed');
    }
}

function bizqa_rate_ok(PDO $pdo, string $ipHash): bool {
    $st = $pdo->prepare("SELECT COUNT(*) FROM bizqa_features WHERE ip_hash = ? AND created_at >= (NOW() - INTERVAL 1 DAY)");
    $st->execute([$ipHash]);
    return (int)$st->fetchColumn() < BIZQA_PER_DAY;
}
