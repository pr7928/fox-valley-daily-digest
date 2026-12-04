<?php
/**
 * Shared helpers for Let's Connect get-together listings.
 * Uses the poll database and config (outside public_html). Sends no email.
 */
declare(strict_types=1);
require_once __DIR__ . '/submit-lib.php';
require_once __DIR__ . '/photo-lib.php'; // photo_sniff_type, photo_finfo_ok, photo_heic_supported, PHOTO_MAX_*

const CONNECT_CATEGORIES = [
    'walking-running' => 'Walking & running',
    'biking' => 'Biking',
    'book-club' => 'Book club',
    'games-trivia' => 'Games & trivia',
    'coffee' => 'Coffee & conversation',
    'volunteering' => 'Volunteering',
    'arts-crafts' => 'Arts & crafts',
    'music' => 'Music',
    'outdoors' => 'Outdoors & nature',
    'food' => 'Food & dining',
    'parents-kids' => 'Parents & kids',
    'seniors' => 'Seniors',
    'fitness' => 'Fitness',
    'other' => 'Other',
];
const CONNECT_CITIES = [
    'batavia' => 'Batavia',
    'geneva' => 'Geneva',
    'st-charles' => 'St. Charles',
    'all' => 'All three towns',
];
const CONNECT_WHEN = [
    'datetime' => 'A specific date & time',
    'recurring' => 'Recurring',
    'flexible' => 'Flexible',
];
const CONNECT_SIZES = [
    '2-4' => '2–4 people',
    '5-10' => '5–10 people',
    '10-plus' => '10 or more',
    'any' => 'Any size',
];
const CONNECT_DESC_MAX = 400;
const CONNECT_OPEN_DAYS = 90;
const CONNECT_DAILY_AUTOPUBLISH = 25;
const CONNECT_FLYER_MAX_BYTES = PHOTO_MAX_BYTES; // 10 MB, same as Reader Photos
const CONNECT_FLYER_MIN_EDGE = 300;              // long edge; flyers are not held to the 600 px photo rule
const CONNECT_FLYER_WEB_EDGE = 2000;             // full-size copy (flyer text must stay readable)
const CONNECT_FLYER_THUMB_EDGE = 960;            // card copy
const CONNECT_FLYER_STATES = ['none', 'held', 'cleared', 'published', 'flagged', 'rejected'];
const CN_TERMS_EFFECTIVE = '2026-12-03';
const CN_TERMS_AGREE_ERROR = 'Please confirm you have read and agree to the Let’s Connect Terms, and that you understand Fox Valley Daily Digest does not control who meets up and is not responsible for any meetup or its outcome.';

function connect_init_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS connect_posts (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(140) NOT NULL,
        title_key VARCHAR(140) NOT NULL,
        category VARCHAR(40) NOT NULL,
        city VARCHAR(16) NOT NULL,
        place VARCHAR(200) NOT NULL,
        when_kind VARCHAR(16) NOT NULL,
        starts_at DATETIME NULL,
        when_note VARCHAR(200) NULL,
        group_size VARCHAR(40) NOT NULL,
        description VARCHAR(420) NOT NULL,
        organizer VARCHAR(80) NOT NULL,
        join_link VARCHAR(400) NULL,
        email VARCHAR(254) NOT NULL,
        ip_hash CHAR(64) NOT NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'held',
        hold_reason VARCHAR(255) NULL,
        report_count INT UNSIGNED NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_cn_status (status, when_kind, starts_at),
        KEY idx_cn_title (title_key),
        KEY idx_cn_ip (ip_hash, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    static $migrated = false;
    if ($migrated) {
        return;
    }
    $migrated = true;
    // Optional flyer. none = no flyer; held = private, waiting for the automatic check;
    // cleared = checked and clean but the listing is not live; published = public copies exist;
    // flagged = needs Paul (never public); rejected = deleted.
    try {
        foreach ([
            'flyer_status' => "VARCHAR(12) NOT NULL DEFAULT 'none'",
            'flyer_kind' => 'VARCHAR(8) NULL DEFAULT NULL',
            'flyer_meta' => 'TEXT NULL',
            'flyer_reason' => 'VARCHAR(200) NULL DEFAULT NULL',
        ] as $col => $def) {
            $has = $pdo->query("SHOW COLUMNS FROM connect_posts LIKE '" . $col . "'")->fetch();
            if (!$has) {
                $pdo->exec("ALTER TABLE connect_posts ADD COLUMN {$col} {$def}");
            }
        }
    } catch (Throwable $e) {
        error_log('connect flyer schema migration skipped');
    }
    try {
        $have = [];
        foreach ($pdo->query('SHOW COLUMNS FROM connect_posts')->fetchAll() as $col) {
            $have[] = $col['Field'];
        }
        if (!in_array('cn_terms_agreed_at', $have, true)) {
            $pdo->exec("ALTER TABLE connect_posts ADD COLUMN cn_terms_agreed_at DATETIME NULL");
        }
        if (!in_array('cn_terms_version', $have, true)) {
            $pdo->exec("ALTER TABLE connect_posts ADD COLUMN cn_terms_version VARCHAR(10) NULL");
        }
    } catch (Throwable $e) {
        error_log('connect terms columns: ' . get_class($e));
    }
}


function connect_terms_accepted(): bool {
    $raw = $_POST['cn_terms_agree'] ?? $_POST['cnTermsAgree'] ?? '';
    if (is_array($raw)) {
        $raw = reset($raw);
    }
    $v = strtolower(trim((string)$raw));
    return in_array($v, ['1', 'yes', 'on', 'true', 'agreed'], true);
}

function connect_terms_stamp(): array {
    return [
        'agreed_at' => poll_now()->format('Y-m-d H:i:s'),
        'version' => CN_TERMS_EFFECTIVE,
    ];
}

/** Record the Let's Connect Terms acknowledgment on the row and in legal_agreements. Never throws. */
function connect_record_terms(PDO $pdo, int $id, string $ipHash): void {
    try {
        require_once __DIR__ . '/legal-consent.php';
        $st = connect_terms_stamp();
        $pdo->prepare("UPDATE connect_posts SET cn_terms_agreed_at = ?, cn_terms_version = ? WHERE id = ?")
            ->execute([$st['agreed_at'], $st['version'], $id]);
        legal_consent_ensure($pdo);
        $pdo->prepare('INSERT INTO legal_agreements (source, record_id, agreed_at, legal_effective, ip_hash) VALUES (?,?,?,?,?)')
            ->execute(['connect_terms', (string)$id, $st['agreed_at'], $st['version'], $ipHash]);
    } catch (Throwable $e) {
        error_log('connect terms record failed: ' . get_class($e));
    }
}

/** True if the text looks like it contains an email or phone number. */
function connect_has_contact(string $s): bool {
    if (preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $s)) {
        return true;
    }
    if (preg_match('/(?:\+?1[\s.\-]?)?(?:\(?\d{3}\)?[\s.\-]*)\d{3}[\s.\-]?\d{4}\b/', $s)) {
        return true;
    }
    return false;
}

/** Strip emails and phone numbers from public-facing text. */
function connect_strip_contacts(string $s): string {
    $s = preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '', $s) ?? $s;
    $s = preg_replace('/(?:\+?1[\s.\-]?)?(?:\(?\d{3}\)?[\s.\-]*)\d{3}[\s.\-]?\d{4}\b/', '', $s) ?? $s;
    $s = preg_replace('/\s+/u', ' ', $s) ?? $s;
    return trim($s, " \t\n\r\0\x0B,;/|-");
}

/**
 * Returns reasons to hold (empty list = clean, auto-publish).
 * Reuses the submit form's banned-word, caps, link, and flood heuristics.
 */
function connect_screen(PDO $pdo, array $p, DateTimeImmutable $now): array {
    $why = [];
    $text = $p['title'] . ' ' . $p['description'] . ' ' . $p['place'] . ' ' . $p['organizer'] . ' ' . ($p['when_note'] ?? '');
    $lower = ' ' . mb_strtolower($text) . ' ';
    foreach (SUBMIT_BANNED as $w) {
        if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($w, '/') . '(?![\p{L}\p{N}])/u', $lower)) {
            $why[] = 'banned word';
            break;
        }
    }
    if (submit_url_count($p['title'] . ' ' . $p['organizer']) > 0) {
        $why[] = 'link in title/name';
    }
    if (submit_url_count($p['description'] . ' ' . $p['place'] . ' ' . ($p['when_note'] ?? '')) > 1) {
        $why[] = 'too many links in text';
    }
    $titleNoTest = preg_replace('/^\s*(test:|\[test\])\s*/i', '', $p['title']) ?? $p['title'];
    if (submit_caps_ratio($titleNoTest) > 0.7 || submit_caps_ratio($p['description']) > 0.6) {
        $why[] = 'all caps';
    }
    if (preg_match('/(.)\1{5,}|[!?$]{3,}/u', $text)) {
        $why[] = 'repeated characters';
    }
    $letters = preg_replace('/[^\p{L}]/u', '', $text) ?? '';
    $latin = preg_replace('/[^\p{Latin}]/u', '', $letters) ?? '';
    if (mb_strlen($letters) > 20 && mb_strlen($latin) / max(1, mb_strlen($letters)) < 0.7) {
        $why[] = 'mostly non-Latin text';
    }
    if (($p['join_link'] ?? '') !== '') {
        $host = strtolower((string)parse_url($p['join_link'], PHP_URL_HOST));
        foreach (SUBMIT_BAD_HOSTS as $bad) {
            if ($host === $bad || str_ends_with($host, '.' . $bad)) {
                $why[] = 'link host not allowed';
                break;
            }
        }
    }
    if (preg_match('~tricitiescentral~i', $text)) {
        $why[] = 'competitor content';
    }
    if (!empty($p['had_contact'])) {
        $why[] = 'contact info in public text';
    }
    if ($p['when_kind'] === 'datetime' && $p['starts_at'] instanceof DateTimeImmutable) {
        if ($p['starts_at'] < $now->modify('-1 hour')) {
            $why[] = 'date in the past';
        } elseif ($p['starts_at'] > $now->modify('+400 days')) {
            $why[] = 'date too far ahead';
        }
    }
    $dup = $pdo->prepare("SELECT id FROM connect_posts WHERE title_key = ? AND status IN ('published','held') AND created_at >= (NOW() - INTERVAL 60 DAY) LIMIT 1");
    $dup->execute([$p['title_key']]);
    if ($dup->fetchColumn()) {
        $why[] = 'duplicate title';
    }
    $flood = (int)$pdo->query("SELECT COUNT(*) FROM connect_posts WHERE status = 'published' AND created_at >= (NOW() - INTERVAL 1 DAY)")->fetchColumn();
    if ($flood >= CONNECT_DAILY_AUTOPUBLISH) {
        $why[] = 'daily auto-publish limit';
    }
    return array_values(array_unique($why));
}

/** Public fields only: never email, never raw contact details. */
function connect_public_row(array $r): array {
    $starts = $r['starts_at'] ? str_replace(' ', 'T', (string)$r['starts_at']) : '';
    $row = [
        'id' => (int)$r['id'],
        'title' => connect_strip_contacts((string)$r['title']),
        'category' => (string)$r['category'],
        'city' => (string)$r['city'],
        'place' => connect_strip_contacts((string)($r['place'] ?? '')),
        'when_kind' => (string)$r['when_kind'],
        'starts' => $starts,
        'when_note' => connect_strip_contacts((string)($r['when_note'] ?? '')),
        'group_size' => (string)$r['group_size'],
        'description' => connect_strip_contacts((string)$r['description']),
        'organizer' => connect_strip_contacts((string)$r['organizer']),
        'join_link' => (string)($r['join_link'] ?? ''),
        'posted' => substr((string)$r['created_at'], 0, 10),
    ];
    // Only a flyer that passed screening and whose listing is live is ever exposed.
    if (($r['flyer_status'] ?? 'none') === 'published') {
        $m = json_decode((string)($r['flyer_meta'] ?? ''), true);
        if (is_array($m) && !empty($m['src']) && !empty($m['thumb'])) {
            $row['flyer'] = ['src' => (string)$m['src'], 'thumb' => (string)$m['thumb'], 'w' => (int)($m['tw'] ?? 0), 'h' => (int)($m['th'] ?? 0)];
        }
    }
    return $row;
}

/** Published, not expired rows (public fields only). Dated items drop off at the end of their day. */
function connect_live_rows(PDO $pdo, DateTimeImmutable $now): array {
    $today = $now->format('Y-m-d') . ' 00:00:00';
    $openCut = $now->modify('-' . CONNECT_OPEN_DAYS . ' days')->format('Y-m-d H:i:s');
    $stmt = $pdo->prepare("SELECT * FROM connect_posts WHERE status = 'published'
        AND (
            (when_kind = 'datetime' AND starts_at IS NOT NULL AND starts_at >= ?)
            OR (when_kind IN ('recurring','flexible') AND created_at >= ?)
        )
        ORDER BY CASE when_kind WHEN 'datetime' THEN 0 ELSE 1 END,
                 starts_at ASC, created_at DESC
        LIMIT 400");
    $stmt->execute([$today, $openCut]);
    return array_map('connect_public_row', $stmt->fetchAll());
}

function connect_json_path(): string {
    $doc = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    $base = $doc !== '' ? $doc : dirname(__DIR__);
    return $base . '/data/connect.json';
}

/** Rewrite /data/connect.json atomically. Returns the row count. */
function connect_write_json(PDO $pdo): int {
    $now = poll_now();
    $rows = connect_live_rows($pdo, $now);
    $payload = json_encode(['updated' => $now->format(DATE_ATOM), 'items' => $rows], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
    $path = connect_json_path();
    if (!is_dir(dirname($path))) {
        @mkdir(dirname($path), 0755, true);
    }
    $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (file_put_contents($tmp, (string)$payload, LOCK_EX) === false || !rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('could not write connect.json');
    }
    @chmod($path, 0644);
    return count($rows);
}

/* ---------------- optional flyer / graphic ----------------
 * Same pipeline as Reader Photos: real type from magic bytes, auto-rotate, all metadata (EXIF/GPS)
 * stripped, re-encoded copies only, stored OUTSIDE public_html until a box-side check clears them.
 * Differences: flyers keep their natural shape (no crop), a larger full-size copy (2000 px) so small
 * print stays readable, a 300 px minimum instead of 600, and PDFs (page 1 is rendered on the box).
 */

function connect_site_base(): string {
    $doc = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    return $doc !== '' ? $doc : dirname(__DIR__);
}

function connect_flyer_private_dir(): string {
    $doc = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    $candidates = [];
    if ($doc !== '') {
        $candidates[] = dirname($doc) . '/fvdd-connect-flyers';
    }
    $candidates[] = __DIR__ . '/../private-uploads/connect-flyers';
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
    throw new RuntimeException('no writable flyer store');
}

function connect_flyer_public_dir(): string {
    $dir = connect_site_base() . '/images/connect-flyers';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    // Short cache life (1 hour, not the 7-day default) so a flyer that comes down stops being served quickly.
    $ht = $dir . '/.htaccess';
    if (!is_file($ht) || strpos((string)@file_get_contents($ht), 'FVDD-FLYER-V2') === false) {
        @file_put_contents($ht, "# FVDD-FLYER-V2\nOptions -Indexes -ExecCGI\nRemoveHandler .php .phtml .php3 .php4 .php5 .php7 .php8 .phar\nRemoveType .php .phtml .phar\n"
            . "<IfModule mod_expires.c>\nExpiresActive On\nExpiresDefault \"access plus 1 hour\"\n</IfModule>\n"
            . "<IfModule mod_headers.c>\nHeader set Cache-Control \"public, max-age=3600\"\n</IfModule>\n");
    }
    if (!is_file($dir . '/index.html')) {
        @file_put_contents($dir . '/index.html', '');
    }
    if (!is_dir($dir) || !is_writable($dir)) {
        throw new RuntimeException('no writable public flyer dir');
    }
    return $dir;
}

/** jpeg, png, webp, heic, or pdf (from magic bytes, never the browser's Content-Type); null if anything else. */
function connect_flyer_sniff(string $path): ?string {
    $fh = @fopen($path, 'rb');
    if (!$fh) {
        return null;
    }
    $head = (string)fread($fh, 1024);
    fclose($fh);
    if (strpos($head, '%PDF-') !== false && strpos($head, '%PDF-') < 1024) {
        return 'pdf';
    }
    return photo_sniff_type($path);
}

function connect_flyer_finfo_ok(string $path, string $type): bool {
    if ($type !== 'pdf') {
        return photo_finfo_ok($path, $type);
    }
    if (!function_exists('finfo_open')) {
        return true;
    }
    $fi = finfo_open(FILEINFO_MIME_TYPE);
    $mime = (string)finfo_file($fi, $path);
    finfo_close($fi);
    return in_array($mime, ['application/pdf', 'application/x-pdf'], true);
}

/** Decode, auto-orient, strip metadata, write full + card JPEGs. Returns [w, h, thumbW, thumbH]. */
function connect_flyer_reencode(string $src, string $type, string $fullOut, string $thumbOut): array {
    if (class_exists('Imagick')) {
        try {
            return connect_flyer_reencode_imagick($src, $fullOut, $thumbOut);
        } catch (Throwable $e) {
            if ($type === 'heic') {
                throw new RuntimeException('heic unsupported');
            }
        }
    }
    if ($type === 'heic') {
        throw new RuntimeException('heic unsupported');
    }
    return connect_flyer_reencode_gd($src, $type, $fullOut, $thumbOut);
}

function connect_flyer_reencode_imagick(string $src, string $fullOut, string $thumbOut): array {
    $probe = new Imagick();
    $probe->pingImage($src);
    if ($probe->getImageWidth() * $probe->getImageHeight() > PHOTO_MAX_PIXELS) {
        throw new RuntimeException('too many pixels');
    }
    $probe->clear();
    $im = new Imagick();
    $im->readImage($src . '[0]');
    $im = $im->getImage();
    switch ($im->getImageOrientation()) {
        case Imagick::ORIENTATION_TOPRIGHT: $im->flopImage(); break;
        case Imagick::ORIENTATION_BOTTOMRIGHT: $im->rotateImage('#000', 180); break;
        case Imagick::ORIENTATION_BOTTOMLEFT: $im->flipImage(); break;
        case Imagick::ORIENTATION_LEFTTOP: $im->flopImage(); $im->rotateImage('#000', -90); break;
        case Imagick::ORIENTATION_RIGHTTOP: $im->rotateImage('#000', 90); break;
        case Imagick::ORIENTATION_RIGHTBOTTOM: $im->flopImage(); $im->rotateImage('#000', 90); break;
        case Imagick::ORIENTATION_LEFTBOTTOM: $im->rotateImage('#000', -90); break;
    }
    $im->setImageOrientation(Imagick::ORIENTATION_TOPLEFT);
    try {
        $im->transformImageColorspace(Imagick::COLORSPACE_SRGB);
    } catch (Throwable $e) {
        // keep going
    }
    if ($im->getImageAlphaChannel()) {
        $bg = new Imagick();
        $bg->newImage($im->getImageWidth(), $im->getImageHeight(), new ImagickPixel('#ffffff'));
        $bg->compositeImage($im, Imagick::COMPOSITE_OVER, 0, 0);
        $im = $bg;
    }
    $im->stripImage();
    $dims = [];
    foreach ([[CONNECT_FLYER_WEB_EDGE, $fullOut, 86], [CONNECT_FLYER_THUMB_EDGE, $thumbOut, 82]] as [$edge, $path, $q]) {
        $c = clone $im;
        if ($c->getImageWidth() > $edge || $c->getImageHeight() > $edge) {
            $c->resizeImage($edge, $edge, Imagick::FILTER_LANCZOS, 1, true);
        }
        $c->setImageFormat('jpeg');
        $c->setImageCompressionQuality($q);
        $c->setInterlaceScheme(Imagick::INTERLACE_PLANE);
        $c->stripImage();
        if (!$c->writeImage($path)) {
            throw new RuntimeException('write failed');
        }
        $dims[] = $c->getImageWidth();
        $dims[] = $c->getImageHeight();
        $c->clear();
    }
    $im->clear();
    return $dims;
}

function connect_flyer_reencode_gd(string $src, string $type, string $fullOut, string $thumbOut): array {
    $info = @getimagesize($src);
    if (!$info || $info[0] * $info[1] > PHOTO_MAX_PIXELS) {
        throw new RuntimeException('bad image');
    }
    $img = match ($type) {
        'jpeg' => @imagecreatefromjpeg($src),
        'png' => @imagecreatefrompng($src),
        'webp' => @imagecreatefromwebp($src),
        default => false,
    };
    if (!$img) {
        throw new RuntimeException('decode failed');
    }
    if ($type === 'jpeg' && function_exists('exif_read_data')) {
        $exif = @exif_read_data($src);
        $o = (int)($exif['Orientation'] ?? 1);
        if (in_array($o, [3, 6, 8], true)) {
            $img = imagerotate($img, $o === 3 ? 180 : ($o === 6 ? -90 : 90), 0);
        }
    }
    $w = imagesx($img);
    $h = imagesy($img);
    $dims = [];
    foreach ([[CONNECT_FLYER_WEB_EDGE, $fullOut, 86], [CONNECT_FLYER_THUMB_EDGE, $thumbOut, 82]] as [$edge, $path, $q]) {
        $scale = min(1, $edge / max($w, $h));
        $nw = max(1, (int)round($w * $scale));
        $nh = max(1, (int)round($h * $scale));
        $dst = imagecreatetruecolor($nw, $nh);
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
        imagecopyresampled($dst, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
        imageinterlace($dst, true);
        if (!imagejpeg($dst, $path, $q)) {
            throw new RuntimeException('write failed');
        }
        imagedestroy($dst);
        $dims[] = $nw;
        $dims[] = $nh;
    }
    imagedestroy($img);
    return $dims;
}

/** The uploaded file field, or null when none was chosen. */
function connect_incoming_flyer(): ?array {
    $f = $_FILES['flyer'] ?? null;
    if (!is_array($f) || is_array($f['error'] ?? null)) {
        return null;
    }
    $err = (int)($f['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    return ['tmp_name' => (string)($f['tmp_name'] ?? ''), 'size' => (int)($f['size'] ?? 0), 'error' => $err];
}

/**
 * Validate one upload. Returns ['kind' => 'image', 'full', 'thumb', 'dims'] for an image we could re-encode here,
 * or ['kind' => 'pdf'|'heic', 'raw'] for a file the box converts (PDF page 1; HEIC when this server cannot read it).
 * Throws RuntimeException with a short code: flyer too large | flyer type not allowed | flyer too small | flyer unreadable.
 */
function connect_flyer_prepare(string $tmp, int $size): array {
    if ($size <= 0 || $size > CONNECT_FLYER_MAX_BYTES) {
        throw new RuntimeException('flyer too large');
    }
    $type = connect_flyer_sniff($tmp);
    if ($type === null || !connect_flyer_finfo_ok($tmp, $type)) {
        throw new RuntimeException('flyer type not allowed');
    }
    if ($type === 'pdf') {
        return ['kind' => 'pdf', 'raw' => $tmp];
    }
    if ($type === 'heic' && !photo_heic_supported()) {
        return ['kind' => 'heic', 'raw' => $tmp];
    }
    $full = $tmp . '.flyer.jpg';
    $thumb = $tmp . '.flyer-thumb.jpg';
    try {
        $d = connect_flyer_reencode($tmp, $type, $full, $thumb);
    } catch (Throwable $e) {
        @unlink($full);
        @unlink($thumb);
        if ($type === 'heic') {
            return ['kind' => 'heic', 'raw' => $tmp];
        }
        throw new RuntimeException('flyer unreadable');
    }
    if ($d[0] < CONNECT_FLYER_MIN_EDGE && $d[1] < CONNECT_FLYER_MIN_EDGE) {
        @unlink($full);
        @unlink($thumb);
        throw new RuntimeException('flyer too small');
    }
    return ['kind' => 'image', 'full' => $full, 'thumb' => $thumb, 'dims' => $d];
}

function connect_flyer_move(string $from, string $to, bool $uploaded = false): void {
    if ($uploaded && is_uploaded_file($from) && @move_uploaded_file($from, $to)) {
        @chmod($to, 0640);
        return;
    }
    if (!@rename($from, $to)) {
        if (!@copy($from, $to)) {
            throw new RuntimeException('could not store flyer');
        }
        @unlink($from);
    }
    @chmod($to, 0640);
}

/** Save a prepared flyer privately and mark it held (waiting for the box check). */
function connect_flyer_store(PDO $pdo, int $id, array $prep): void {
    $dir = connect_flyer_private_dir();
    $meta = ['kind' => $prep['kind']];
    if ($prep['kind'] === 'image') {
        connect_flyer_move($prep['full'], "$dir/$id.jpg");
        connect_flyer_move($prep['thumb'], "$dir/$id-thumb.jpg");
        [$meta['w'], $meta['h'], $meta['tw'], $meta['th']] = $prep['dims'];
    } else {
        $ext = $prep['kind'] === 'pdf' ? 'pdf' : 'heic';
        connect_flyer_move($prep['raw'], "$dir/$id.$ext", true);
    }
    $pdo->prepare("UPDATE connect_posts SET flyer_status = 'held', flyer_kind = ?, flyer_meta = ?, flyer_reason = NULL WHERE id = ?")
        ->execute([$prep['kind'], json_encode($meta), $id]);
}

function connect_flyer_discard(array $prep): void {
    foreach (['full', 'thumb'] as $k) {
        if (!empty($prep[$k])) {
            @unlink($prep[$k]);
        }
    }
}

/** Box-rendered image (PDF page 1, or a converted HEIC) replaces the raw file. */
function connect_flyer_attach_image(PDO $pdo, int $id, string $bytes): array {
    if ($bytes === '' || strlen($bytes) > 25 * 1024 * 1024) {
        throw new RuntimeException('bad image');
    }
    $tmp = tempnam(sys_get_temp_dir(), 'cnfl');
    file_put_contents($tmp, $bytes);
    try {
        $type = photo_sniff_type($tmp);
        if ($type === null || $type === 'heic') {
            throw new RuntimeException('bad image');
        }
        $full = $tmp . '.f.jpg';
        $thumb = $tmp . '.t.jpg';
        $d = connect_flyer_reencode($tmp, $type, $full, $thumb);
        $dir = connect_flyer_private_dir();
        connect_flyer_move($full, "$dir/$id.jpg");
        connect_flyer_move($thumb, "$dir/$id-thumb.jpg");
        foreach (['pdf', 'heic'] as $ext) {
            @unlink("$dir/$id.$ext");
        }
        $meta = ['kind' => 'image', 'w' => $d[0], 'h' => $d[1], 'tw' => $d[2], 'th' => $d[3]];
        $pdo->prepare("UPDATE connect_posts SET flyer_kind = 'image', flyer_meta = ? WHERE id = ?")->execute([json_encode($meta), $id]);
        return $meta;
    } finally {
        @unlink($tmp);
        @unlink($tmp . '.f.jpg');
        @unlink($tmp . '.t.jpg');
    }
}

function connect_write_webp(string $jpeg, string $webp): bool {
    if (class_exists('Imagick')) {
        try {
            $im = new Imagick($jpeg);
            $im->setImageFormat('webp');
            $im->setImageCompressionQuality(82);
            $im->stripImage();
            $ok = $im->writeImage($webp);
            $im->clear();
            if ($ok && is_file($webp)) {
                return true;
            }
        } catch (Throwable $e) {
            // fall through to GD
        }
    }
    if (function_exists('imagecreatefromjpeg') && function_exists('imagewebp')) {
        $im = @imagecreatefromjpeg($jpeg);
        if (!$im) {
            return false;
        }
        $ok = @imagewebp($im, $webp, 82);
        imagedestroy($im);
        return $ok && is_file($webp);
    }
    return false;
}

function connect_flyer_unpublish_files(int $id): void {
    try {
        foreach (glob(connect_flyer_public_dir() . '/' . $id . '-*') ?: [] as $p) {
            if (basename($p) !== 'index.html') {
                @unlink($p);
            }
        }
    } catch (Throwable $e) {
        // continue
    }
}

function connect_flyer_delete_files(int $id): int {
    connect_flyer_unpublish_files($id);
    $n = 0;
    try {
        $dir = connect_flyer_private_dir();
        foreach (["$dir/$id.jpg", "$dir/$id-thumb.jpg", "$dir/$id.pdf", "$dir/$id.heic"] as $p) {
            if (is_file($p) && @unlink($p)) {
                $n++;
            }
        }
    } catch (Throwable $e) {
        // continue
    }
    return $n;
}

/** Copy the screened flyer to /images/connect-flyers/. Returns true when public copies exist. */
function connect_flyer_publish(PDO $pdo, int $id): bool {
    $dir = connect_flyer_private_dir();
    $full = "$dir/$id.jpg";
    if (!is_file($full)) {
        return false;
    }
    $thumb = is_file("$dir/$id-thumb.jpg") ? "$dir/$id-thumb.jpg" : $full;
    $st = $pdo->prepare('SELECT flyer_meta FROM connect_posts WHERE id = ?');
    $st->execute([$id]);
    $meta = json_decode((string)$st->fetchColumn(), true);
    if (!is_array($meta)) {
        $meta = [];
    }
    $pub = connect_flyer_public_dir();
    connect_flyer_unpublish_files($id);
    $tag = substr((string)sha1_file($full), 0, 8);
    foreach ([['src', $full, "$id-$tag"], ['thumb', $thumb, "$id-$tag-thumb"]] as [$k, $from, $name]) {
        if (connect_write_webp($from, "$pub/$name.webp")) {
            $meta[$k] = "/images/connect-flyers/$name.webp";
            @chmod("$pub/$name.webp", 0644);
        } else {
            @copy($from, "$pub/$name.jpg");
            @chmod("$pub/$name.jpg", 0644);
            $meta[$k] = "/images/connect-flyers/$name.jpg";
        }
    }
    $pdo->prepare("UPDATE connect_posts SET flyer_status = 'published', flyer_meta = ?, flyer_reason = NULL WHERE id = ?")
        ->execute([json_encode($meta), $id]);
    return true;
}

/**
 * Reasons to hold a flyer from the text the box read off it (OCR): vulgar or spam words (the same list the forms use),
 * political content, or anything pointing at the competitor. Phone numbers, emails, links and prices are fine on a flyer.
 */
const CONNECT_FLYER_POLITICAL = [
    'vote for', 'vote no on', 'vote yes on', 're-elect', 'reelect', 'elect ', 'election', 'for congress', 'for senate', 'for governor',
    'for mayor', 'for state rep', 'for county board', 'for sheriff', 'candidate', 'paid for by', 'political', 'democrat', 'republican',
    'gop', 'maga', 'trump', 'biden', 'obama', 'impeach', 'abortion', 'pro-life', 'pro-choice', 'gun control',
];
function connect_flyer_text_flags(string $ocr): array {
    $why = [];
    $lower = ' ' . mb_strtolower(preg_replace('/\s+/u', ' ', $ocr) ?? $ocr) . ' ';
    foreach (SUBMIT_BANNED as $w) {
        if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($w, '/') . '(?![\p{L}\p{N}])/u', $lower)) {
            $why[] = 'not family-friendly or spam wording on flyer';
            break;
        }
    }
    foreach (CONNECT_FLYER_POLITICAL as $w) {
        if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($w, '/') . (substr($w, -1) === ' ' ? '' : '(?![\p{L}\p{N}])') . '/u', $lower)) {
            $why[] = 'possible political content on flyer';
            break;
        }
    }
    if (preg_match('~tri-?cities\s*central~i', $ocr)) {
        $why[] = 'competitor content on flyer';
    }
    return $why;
}

/** Keep public flyer files in step with the listing: only a live listing may have public copies. */
function connect_flyer_sync(PDO $pdo, int $id, string $postStatus): void {
    $st = $pdo->prepare('SELECT flyer_status FROM connect_posts WHERE id = ?');
    $st->execute([$id]);
    $fs = (string)$st->fetchColumn();
    if ($postStatus === 'published') {
        if ($fs === 'cleared') {
            connect_flyer_publish($pdo, $id);
        }
        return;
    }
    if ($postStatus === 'removed') {
        if ($fs !== 'none' && $fs !== 'rejected') {
            connect_flyer_delete_files($id);
            $pdo->prepare("UPDATE connect_posts SET flyer_status = 'rejected', flyer_reason = 'listing removed' WHERE id = ?")->execute([$id]);
        }
        return;
    }
    if ($fs === 'published') {
        connect_flyer_unpublish_files($id);
        $pdo->prepare("UPDATE connect_posts SET flyer_status = 'cleared' WHERE id = ?")->execute([$id]);
    }
}

/** Delete flyer files for listings that are long gone, so nothing lingers on the server. */
function connect_flyer_gc(PDO $pdo, DateTimeImmutable $now): int {
    $cut = $now->modify('-7 days')->format('Y-m-d H:i:s');
    $openCut = $now->modify('-' . (CONNECT_OPEN_DAYS + 7) . ' days')->format('Y-m-d H:i:s');
    $st = $pdo->prepare("SELECT id FROM connect_posts WHERE flyer_status IN ('held','cleared','published','flagged') AND (
        status = 'removed'
        OR (when_kind = 'datetime' AND starts_at IS NOT NULL AND starts_at < ?)
        OR (when_kind IN ('recurring','flexible') AND created_at < ?))");
    $st->execute([$cut, $openCut]);
    $n = 0;
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
        connect_flyer_delete_files((int)$id);
        $pdo->prepare("UPDATE connect_posts SET flyer_status = 'rejected', flyer_reason = 'listing ended' WHERE id = ?")->execute([(int)$id]);
        $n++;
    }
    return $n;
}
