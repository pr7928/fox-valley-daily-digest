<?php
/**
 * Neighborhood Correspondents (/correspondents/), GB-60.
 * Uses the poll database and config (outside public_html). Sends no email, ever.
 *
 * Flow:
 *   1. A reader volunteers (always held as 'pending'; adults 18+ only).
 *   2. The editor approves with correspondents_queue.py, which issues a one-time
 *      access code (only its SHA-256 hash is stored) and prints it. The code is
 *      passed along by hand; nothing is emailed.
 *   3. The correspondent pastes the code into the dispatch form. Every dispatch
 *      (and its optional photo) is held until the editor approves it.
 *   4. Each publish/hold rewrites /data/correspondents.json (public fields only).
 *
 * Kid Correspondents (ages 8-17): a parent or guardian signs the child up and
 * consents. We store only the child's FIRST name, grade, school/neighborhood and
 * town, plus the parent's name, relationship and email (private). The child never
 * enters contact details. The access code goes to the PARENT. Bylines read
 * "Emma, 4th Grade, Heartland Elementary"; no last names, ever. Kid dispatches
 * (and photos) are always held for an editing pass.
 */
declare(strict_types=1);
require_once __DIR__ . '/submit-lib.php';
require_once __DIR__ . '/photo-lib.php';

const CR_TOWNS = ['batavia' => 'Batavia', 'geneva' => 'Geneva', 'st-charles' => 'St. Charles'];
const CR_BEATS = ['neighborhood' => 'Neighborhood/Subdivision', 'school' => 'School'];
const CR_FREQ = ['weekly' => 'Weekly', 'biweekly' => 'Every Other Week'];
const CR_BIO_MAX = 300;
const CR_WHY_MAX = 600;
const CR_TEXT_MIN_WORDS = 50;
const CR_KID_MIN_WORDS = 25;
const CR_KID_AGE_MIN = 8;
const CR_KID_AGE_MAX = 17;
const CR_KID_BIO_MAX = 200;
const CR_GRADES = ['2' => '2nd Grade', '3' => '3rd Grade', '4' => '4th Grade', '5' => '5th Grade', '6' => '6th Grade',
    '7' => '7th Grade', '8' => '8th Grade', '9' => '9th Grade', '10' => '10th Grade', '11' => '11th Grade', '12' => '12th Grade'];
const CR_RELATIONSHIPS = ['parent' => 'Parent', 'guardian' => 'Legal Guardian', 'grandparent' => 'Grandparent (Guardian)', 'other' => 'Other Guardian'];
const CR_TEXT_MAX_WORDS = 200;
const CR_TEXT_MAX_CHARS = 1600;
const CR_CAPTION_MAX = 160;
const CR_PHOTO_MAX_BYTES = 8388608;
const CR_PHOTO_MIN_EDGE = 400;
const CR_CODE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
const CR_POLITICS = ['democrat', 'republican', 'gop', 'maga', 'liberal', 'conservative', 'trump', 'biden', 'harris', 'pritzker',
    'vote for', 'vote against', 'candidate', 'campaign', 'referendum', 'election', 'ballot', 'partisan', 'left-wing', 'right-wing'];
const CR_ATTACK = ['idiot', 'stupid', 'moron', 'loser', 'disgusting', 'hate', 'liar', 'scum', 'trash', 'pathetic', 'incompetent'];

function cr_init_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS corr_volunteers (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        byline VARCHAR(60) NOT NULL,
        email VARCHAR(254) NOT NULL,
        town VARCHAR(16) NOT NULL,
        beat_type VARCHAR(16) NOT NULL,
        beat_name VARCHAR(100) NOT NULL,
        bio VARCHAR(320) NOT NULL,
        why VARCHAR(620) NOT NULL,
        frequency VARCHAR(12) NOT NULL,
        adult TINYINT(1) NOT NULL DEFAULT 0,
        consent TINYINT(1) NOT NULL DEFAULT 0,
        ip_hash CHAR(64) NOT NULL,
        status VARCHAR(12) NOT NULL DEFAULT 'pending',
        flags VARCHAR(255) NULL,
        code_hash CHAR(64) NULL,
        code_issued_at DATETIME NULL,
        approved_at DATETIME NULL,
        retired_at DATETIME NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_crv_status (status, approved_at),
        KEY idx_crv_code (code_hash),
        KEY idx_crv_ip (ip_hash, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS corr_dispatches (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        volunteer_id INT UNSIGNED NOT NULL,
        headline VARCHAR(120) NULL,
        body TEXT NOT NULL,
        caption VARCHAR(170) NULL,
        photo TEXT NULL,
        photo_status VARCHAR(12) NOT NULL DEFAULT 'none',
        ip_hash CHAR(64) NOT NULL,
        status VARCHAR(12) NOT NULL DEFAULT 'held',
        flags VARCHAR(255) NULL,
        edited TINYINT(1) NOT NULL DEFAULT 0,
        published_at DATETIME NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_crd_status (status, published_at),
        KEY idx_crd_vol (volunteer_id, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // Kid Correspondents columns (added Dec. 1, 2026). Minimal data: no age, no child contact info.
    $have = array_map('strtolower', $pdo->query('SHOW COLUMNS FROM corr_volunteers')->fetchAll(PDO::FETCH_COLUMN));
    $add = [
        'is_kid' => 'ADD COLUMN is_kid TINYINT(1) NOT NULL DEFAULT 0',
        'grade' => 'ADD COLUMN grade VARCHAR(4) NULL',
        'parent_name' => 'ADD COLUMN parent_name VARCHAR(80) NULL',
        'relationship' => 'ADD COLUMN relationship VARCHAR(16) NULL',
    ];
    $missing = array_values(array_diff_key($add, array_flip($have)));
    if ($missing) {
        $pdo->exec('ALTER TABLE corr_volunteers ' . implode(', ', $missing));
    }
}

function cr_grade_label(?string $g): string {
    return CR_GRADES[(string)$g] ?? '';
}

/** A kid's byline name: the first word only, never a last name. */
function cr_first_name(string $s): string {
    $s = trim(cr_strip_contacts($s));
    $s = preg_replace('/^\s*(test:|\[test\])\s*/i', '', $s, 1, $hadTest) ?? $s;
    $first = preg_split('/[\s,.]+/u', trim($s), 2, PREG_SPLIT_NO_EMPTY)[0] ?? '';
    return ($hadTest ? 'TEST: ' : '') . mb_substr($first, 0, 20);
}

function cr_is_test(string $s): bool {
    return (bool)preg_match('/^\s*(test:|\[test\])/i', $s);
}

function cr_has_contact(string $s): bool {
    return (bool)(preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $s)
        || preg_match('/(?:\+?1[\s.\-]?)?(?:\(?\d{3}\)?[\s.\-]*)\d{3}[\s.\-]?\d{4}\b/', $s));
}

function cr_strip_contacts(string $s): string {
    $s = preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '', $s) ?? $s;
    $s = preg_replace('/(?:\+?1[\s.\-]?)?(?:\(?\d{3}\)?[\s.\-]*)\d{3}[\s.\-]?\d{4}\b/', '', $s) ?? $s;
    $s = preg_replace('/[ \t]+/u', ' ', $s) ?? $s;
    return trim($s, " \t\n\r\0\x0B,;/|-");
}

/** Plain text that keeps paragraph breaks (max 2 newlines in a row). */
function cr_clean_text(string $v, int $max): string {
    $v = strip_tags(str_replace(["\r\n", "\r"], "\n", $v));
    $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $v) ?? '';
    $v = preg_replace('/[ \t]+/u', ' ', $v) ?? $v;
    $v = preg_replace('/ *\n */u', "\n", $v) ?? $v;
    $v = preg_replace('/\n{3,}/u', "\n\n", $v) ?? $v;
    $v = trim($v);
    return mb_strlen($v) > $max ? mb_substr($v, 0, $max) : $v;
}

function cr_word_count(string $s): int {
    $s = preg_replace('/^\s*(test:|\[test\])\s*/i', '', $s) ?? $s;
    return count(preg_split('/\s+/u', trim($s), -1, PREG_SPLIT_NO_EMPTY) ?: []);
}

/** New access code like FVDD-7KQ2-M9XA (40 bits of randomness). */
function cr_new_code(): string {
    $a = CR_CODE_ALPHABET;
    $out = '';
    for ($i = 0; $i < 8; $i++) {
        $out .= $a[random_int(0, strlen($a) - 1)];
    }
    return 'FVDD-' . substr($out, 0, 4) . '-' . substr($out, 4, 4);
}

function cr_normalize_code(string $raw): string {
    $c = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $raw) ?? '');
    if (str_starts_with($c, 'FVDD')) {
        $c = substr($c, 4);
    }
    return $c;
}

function cr_code_hash(string $raw): string {
    return hash('sha256', 'fvdd-corr|' . cr_normalize_code($raw));
}

/** Reasons to flag for the editor (everything is held regardless). */
function cr_screen(string $text, bool $hadContact): array {
    $why = [];
    $lower = ' ' . mb_strtolower($text) . ' ';
    foreach (SUBMIT_BANNED as $w) {
        if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($w, '/') . '(?![\p{L}\p{N}])/u', $lower)) {
            $why[] = 'banned word';
            break;
        }
    }
    foreach (CR_POLITICS as $w) {
        if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($w, '/') . '(?![\p{L}\p{N}])/u', $lower)) {
            $why[] = 'possible politics';
            break;
        }
    }
    foreach (CR_ATTACK as $w) {
        if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($w, '/') . '(?![\p{L}\p{N}])/u', $lower)) {
            $why[] = 'possible personal attack';
            break;
        }
    }
    if ($hadContact) {
        $why[] = 'contact info removed';
    }
    if (submit_url_count($text) > 0) {
        $why[] = 'link in text';
    }
    foreach (SUBMIT_BAD_HOSTS as $h) {
        if (stripos($text, $h) !== false) {
            $why[] = 'blocked link';
            break;
        }
    }
    $noTest = preg_replace('/^\s*(test:|\[test\])\s*/i', '', $text) ?? $text;
    if (submit_caps_ratio($noTest) > 0.6) {
        $why[] = 'all caps';
    }
    if (preg_match('/(.)\1{5,}|[!?$]{4,}/u', $text)) {
        $why[] = 'repeated characters';
    }
    $letters = preg_replace('/[^\p{L}]/u', '', $text) ?? '';
    $latin = preg_replace('/[^\p{Latin}]/u', '', $letters) ?? '';
    if (mb_strlen($letters) > 20 && mb_strlen($latin) / max(1, mb_strlen($letters)) < 0.7) {
        $why[] = 'mostly non-Latin text';
    }
    if (preg_match('~tricitiescentral~i', $text)) {
        $why[] = 'competitor content';
    }
    if (preg_match('/\b(student|kid|child|son|daughter)s?\b.{0,40}\b(address|lives on|phone|schedule|bus stop)\b/iu', $text)) {
        $why[] = 'check minor privacy';
    }
    return array_values(array_unique($why));
}

/* ---------------- public rows + JSON feed ---------------- */

function cr_beat_label(array $v): string {
    return trim((string)$v['beat_name']);
}

function cr_public_dispatch(array $r): array {
    $photo = null;
    if (($r['photo_status'] ?? '') === 'published' && !empty($r['photo'])) {
        $ph = json_decode((string)$r['photo'], true);
        if (is_array($ph) && preg_match('~^/images/correspondents/\d+(?:-thumb)?\.(?:webp|jpg)$~', (string)($ph['src'] ?? ''))) {
            $thumb = (string)($ph['thumb'] ?? $ph['src']);
            $photo = [
                'src' => (string)$ph['src'],
                'thumb' => preg_match('~^/images/correspondents/~', $thumb) ? $thumb : (string)$ph['src'],
                'w' => (int)($ph['w'] ?? 0), 'h' => (int)($ph['h'] ?? 0),
                'caption' => cr_strip_contacts((string)($r['caption'] ?? '')),
            ];
        }
    }
    $when = (string)($r['published_at'] ?: $r['created_at']);
    $kid = !empty($r['is_kid']);
    return [
        'id' => (int)$r['id'],
        'headline' => cr_strip_contacts((string)($r['headline'] ?? '')),
        'text' => cr_strip_contacts((string)$r['body']),
        'name' => $kid ? cr_first_name((string)$r['byline']) : cr_strip_contacts((string)$r['byline']),
        'kid' => $kid,
        'grade' => $kid ? cr_grade_label($r['grade'] ?? null) : '',
        'beat' => cr_strip_contacts((string)$r['beat_name']),
        'beat_type' => (string)$r['beat_type'],
        'town' => (string)$r['town'],
        'correspondent_id' => (int)$r['volunteer_id'],
        'date' => substr($when, 0, 10),
        'published_at' => str_replace(' ', 'T', $when),
        'photo' => $photo,
    ];
}

function cr_public_correspondent(array $r): array {
    $kid = !empty($r['is_kid']);
    return [
        'id' => (int)$r['id'],
        'name' => $kid ? cr_first_name((string)$r['byline']) : cr_strip_contacts((string)$r['byline']),
        'kid' => $kid,
        'grade' => $kid ? cr_grade_label($r['grade'] ?? null) : '',
        'beat' => cr_strip_contacts((string)$r['beat_name']),
        'beat_type' => (string)$r['beat_type'],
        'town' => (string)$r['town'],
        'bio' => cr_strip_contacts((string)$r['bio']),
        'frequency' => (string)$r['frequency'],
        'since' => substr((string)($r['approved_at'] ?? ''), 0, 10),
    ];
}

function cr_live(PDO $pdo): array {
    $d = $pdo->query("SELECT d.*, v.byline, v.beat_name, v.beat_type, v.town, v.is_kid, v.grade FROM corr_dispatches d
        JOIN corr_volunteers v ON v.id = d.volunteer_id
        WHERE d.status = 'published' ORDER BY COALESCE(d.published_at, d.created_at) DESC, d.id DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
    $v = $pdo->query("SELECT * FROM corr_volunteers WHERE status = 'approved' ORDER BY approved_at ASC, id ASC LIMIT 300")->fetchAll(PDO::FETCH_ASSOC);
    return [
        'dispatches' => array_map('cr_public_dispatch', $d),
        'correspondents' => array_map('cr_public_correspondent', $v),
    ];
}

function cr_site_base(): string {
    $doc = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    return $doc !== '' ? $doc : dirname(__DIR__);
}

function cr_write_json(PDO $pdo): array {
    $live = cr_live($pdo);
    $payload = json_encode(['updated' => poll_now()->format(DATE_ATOM)] + $live,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
    $path = cr_site_base() . '/data/correspondents.json';
    if (!is_dir(dirname($path))) {
        @mkdir(dirname($path), 0755, true);
    }
    $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (file_put_contents($tmp, (string)$payload, LOCK_EX) === false || !rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('could not write correspondents.json');
    }
    @chmod($path, 0644);
    return ['dispatches' => count($live['dispatches']), 'correspondents' => count($live['correspondents'])];
}

/* ---------------- photos (re-encoded, EXIF stripped; private until approved) ---------------- */

function cr_private_dir(): string {
    $doc = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    $candidates = [];
    if ($doc !== '') {
        $candidates[] = dirname($doc) . '/fvdd-correspondents-photos';
    }
    $candidates[] = __DIR__ . '/../private-uploads/correspondents-photos';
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
    throw new RuntimeException('no writable correspondents photo store');
}

function cr_public_dir(): string {
    $dir = cr_site_base() . '/images/correspondents';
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
        throw new RuntimeException('no writable public photo dir');
    }
    return $dir;
}

/** Returns [tmpWeb, tmpThumb, w, h]; throws RuntimeException with a short code. */
function cr_reencode_upload(string $tmpPath, int $size): array {
    if ($size <= 0 || $size > CR_PHOTO_MAX_BYTES) {
        throw new RuntimeException('photo too large');
    }
    $type = photo_sniff_type($tmpPath);
    if ($type === null || !photo_finfo_ok($tmpPath, $type)) {
        throw new RuntimeException('photo type not allowed');
    }
    if ($type === 'heic' && !photo_heic_supported()) {
        throw new RuntimeException('heic unsupported');
    }
    $tmpWeb = $tmpPath . '.web.jpg';
    $tmpThumb = $tmpPath . '.thumb.jpg';
    $dims = photo_reencode($tmpPath, $type, $tmpWeb, $tmpThumb);
    $w = (int)($dims[0] ?? 0);
    $h = (int)($dims[1] ?? 0);
    if ($w < CR_PHOTO_MIN_EDGE && $h < CR_PHOTO_MIN_EDGE) {
        @unlink($tmpWeb);
        @unlink($tmpThumb);
        throw new RuntimeException('photo too small');
    }
    return [$tmpWeb, $tmpThumb, $w, $h];
}

function cr_store_private(int $id, string $tmpWeb, string $tmpThumb): void {
    $dir = cr_private_dir();
    foreach ([[$tmpWeb, "$dir/$id.jpg"], [$tmpThumb, "$dir/$id-thumb.jpg"]] as [$from, $to]) {
        if (!@rename($from, $to)) {
            if (!@copy($from, $to)) {
                throw new RuntimeException('could not store photo');
            }
            @unlink($from);
        }
        @chmod($to, 0640);
    }
}

function cr_write_webp(string $jpeg, string $webp): bool {
    if (class_exists('Imagick')) {
        try {
            $im = new Imagick($jpeg);
            $im->setImageFormat('webp');
            $im->setImageCompressionQuality(80);
            $im->stripImage();
            $ok = $im->writeImage($webp);
            $im->clear();
            return $ok && is_file($webp);
        } catch (Throwable $e) {
            // fall through to GD
        }
    }
    if (function_exists('imagecreatefromjpeg') && function_exists('imagewebp')) {
        $im = @imagecreatefromjpeg($jpeg);
        if (!$im) {
            return false;
        }
        $ok = @imagewebp($im, $webp, 80);
        imagedestroy($im);
        return $ok && is_file($webp);
    }
    return false;
}

function cr_publish_photo(int $id, array $meta): ?array {
    $priv = cr_private_dir();
    $pub = cr_public_dir();
    $src = "$priv/$id.jpg";
    if (!is_file($src)) {
        return null;
    }
    $th = is_file("$priv/$id-thumb.jpg") ? "$priv/$id-thumb.jpg" : $src;
    $out = ['w' => (int)($meta['w'] ?? 0), 'h' => (int)($meta['h'] ?? 0)];
    foreach ([['src', $src, "$id"], ['thumb', $th, "$id-thumb"]] as [$k, $from, $name]) {
        if (cr_write_webp($from, "$pub/$name.webp")) {
            $out[$k] = "/images/correspondents/$name.webp";
            @chmod("$pub/$name.webp", 0644);
        } else {
            @copy($from, "$pub/$name.jpg");
            @chmod("$pub/$name.jpg", 0644);
            $out[$k] = "/images/correspondents/$name.jpg";
        }
    }
    return $out;
}

function cr_unpublish_photo(int $id): void {
    try {
        foreach (glob(cr_public_dir() . '/' . $id . '{.,-thumb.}*', GLOB_BRACE) ?: [] as $p) {
            @unlink($p);
        }
    } catch (Throwable $e) {
        // continue
    }
}

function cr_delete_photo(int $id): void {
    cr_unpublish_photo($id);
    try {
        foreach (glob(cr_private_dir() . '/' . $id . '{.,-thumb.}*', GLOB_BRACE) ?: [] as $p) {
            @unlink($p);
        }
    } catch (Throwable $e) {
        // continue
    }
}

function cr_incoming_photo(): ?array {
    $f = $_FILES['photo'] ?? null;
    if (!is_array($f) || is_array($f['error'] ?? null)) {
        return null;
    }
    $err = (int)($f['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    return ['tmp_name' => (string)($f['tmp_name'] ?? ''), 'size' => (int)($f['size'] ?? 0), 'error' => $err];
}
