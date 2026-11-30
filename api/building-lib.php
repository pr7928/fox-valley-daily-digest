<?php
/**
 * What's Being Built? map: reader photo / progress-update helpers.
 * EVERY submission is held for review (field photos can show people, private
 * property, or license plates). Nothing auto-publishes and no email is sent.
 * Photos are re-encoded (EXIF/GPS stripped) into a private store outside
 * public_html; only approved photos are copied to /images/building/.
 */
declare(strict_types=1);
require_once __DIR__ . '/submit-lib.php';
require_once __DIR__ . '/photo-lib.php';

const BLD_NOTE_MAX = 500;
const BLD_NAME_MAX = 60;
const BLD_PHOTO_MAX_BYTES = 10485760; // 10 MB
const BLD_PHOTO_MIN_EDGE = 400;

function building_init_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS building_updates (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        project_id VARCHAR(64) NOT NULL,
        note VARCHAR(500) NOT NULL DEFAULT '',
        display_name VARCHAR(60) NOT NULL,
        email VARCHAR(254) NOT NULL,
        ip_hash CHAR(64) NOT NULL,
        photo_ref CHAR(16) NULL,
        file_sha CHAR(64) NULL,
        width INT UNSIGNED NOT NULL DEFAULT 0,
        height INT UNSIGNED NOT NULL DEFAULT 0,
        status VARCHAR(16) NOT NULL DEFAULT 'held',
        hold_reason VARCHAR(255) NULL,
        is_test TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        reviewed_at DATETIME NULL,
        KEY idx_bld_status (status, created_at),
        KEY idx_bld_project (project_id, status),
        KEY idx_bld_ip (ip_hash, created_at),
        KEY idx_bld_sha (file_sha)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function building_db(): PDO {
    $pdo = poll_db();
    building_init_schema($pdo);
    return $pdo;
}

function building_docroot(): string {
    $doc = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    return $doc !== '' ? $doc : dirname(__DIR__);
}

/** Project ids and names come from the published map data (built on the box). */
function building_projects(): array {
    static $map = null;
    if ($map !== null) {
        return $map;
    }
    $map = [];
    $path = building_docroot() . '/data/building-projects.json';
    $raw = is_readable($path) ? (string)file_get_contents($path) : '';
    $data = json_decode($raw, true);
    foreach ((array)($data['projects'] ?? []) as $p) {
        if (isset($p['id'], $p['name']) && is_string($p['id'])) {
            $map[$p['id']] = ['name' => (string)$p['name'], 'city' => (string)($p['city'] ?? '')];
        }
    }
    return $map;
}

function building_private_dir(): string {
    $doc = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    $candidates = [];
    if ($doc !== '') {
        $candidates[] = dirname($doc) . '/fvdd-building-photos';
    }
    $candidates[] = __DIR__ . '/../private-uploads/building-photos';
    foreach ($candidates as $dir) {
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        if (is_dir($dir) && is_writable($dir)) {
            $ht = $dir . '/.htaccess';
            if (!is_file($ht)) {
                @file_put_contents($ht, "Require all denied\nDeny from all\nOptions -Indexes -ExecCGI\n<IfModule mod_php.c>\nphp_flag engine off\n</IfModule>\nRemoveHandler .php .phtml .php3 .php4 .php5 .php7 .php8 .phar\nRemoveType .php .phtml .phar\n");
            }
            if (!is_file($dir . '/index.html')) {
                @file_put_contents($dir . '/index.html', '');
            }
            return $dir;
        }
    }
    throw new RuntimeException('no writable building photo store');
}

function building_public_dir(): string {
    $dir = building_docroot() . '/images/building';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    $ht = $dir . '/.htaccess';
    if (!is_file($ht)) {
        @file_put_contents($ht, "Options -Indexes -ExecCGI\n<IfModule mod_php.c>\nphp_flag engine off\n</IfModule>\nRemoveHandler .php .phtml .php3 .php4 .php5 .php7 .php8 .phar\nRemoveType .php .phtml .phar\n");
    }
    if (!is_file($dir . '/index.html')) {
        @file_put_contents($dir . '/index.html', '');
    }
    if (!is_dir($dir) || !is_writable($dir)) {
        throw new RuntimeException('no writable public building photo dir');
    }
    return $dir;
}

function building_private_paths(string $ref): array {
    $dir = building_private_dir();
    return [$dir . '/' . $ref . '-1600.jpg', $dir . '/' . $ref . '-thumb.jpg'];
}

/** Reasons that need a closer look. Everything is held anyway; these just guide the reviewer. */
function building_flags(array $p): array {
    $why = [];
    $text = $p['note'] . ' ' . $p['name'];
    $lower = ' ' . mb_strtolower($text) . ' ';
    foreach (SUBMIT_BANNED as $w) {
        if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($w, '/') . '(?![\p{L}\p{N}])/u', $lower)) {
            $why[] = 'banned word';
            break;
        }
    }
    if (submit_url_count($text) > 0) {
        $why[] = 'link in text';
    }
    if (preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $text) || preg_match('/(?:\+?1[\s.\-]?)?(?:\(?\d{3}\)?[\s.\-]*)\d{3}[\s.\-]?\d{4}\b/', $text)) {
        $why[] = 'contact info in public text';
    }
    if (mb_strlen($p['note']) > 12 && submit_caps_ratio($p['note']) > 0.6) {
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
    if (preg_match('~tricitiescentral~i', $text)) {
        $why[] = 'competitor content';
    }
    if (preg_match('/\b(license plate|plate number|his name is|her name is|lives at)\b/i', $text)) {
        $why[] = 'possible personal details';
    }
    if (!empty($p['has_photo'])) {
        $why[] = 'photo: check for faces, plates, private yards';
    }
    return array_values(array_unique($why));
}

function building_public_row(array $r, array $projects): ?array {
    $pid = (string)$r['project_id'];
    if (!isset($projects[$pid])) {
        return null;
    }
    $photo = null;
    if (!empty($r['photo_ref'])) {
        $ref = (string)$r['photo_ref'];
        $pub = building_docroot() . '/images/building';
        $full = is_file("$pub/$ref.webp") ? "/images/building/$ref.webp" : (is_file("$pub/$ref.jpg") ? "/images/building/$ref.jpg" : '');
        $thumb = is_file("$pub/$ref-thumb.webp") ? "/images/building/$ref-thumb.webp" : (is_file("$pub/$ref-thumb.jpg") ? "/images/building/$ref-thumb.jpg" : $full);
        if ($full !== '') {
            $photo = ['src' => $full, 'thumb' => $thumb, 'w' => (int)$r['width'], 'h' => (int)$r['height']];
        }
    }
    return [
        'id' => (int)$r['id'],
        'project_id' => $pid,
        'note' => (string)$r['note'],
        'name' => (string)$r['display_name'],
        'photo' => $photo,
        'date' => substr((string)($r['reviewed_at'] ?: $r['created_at']), 0, 10),
        'submitted' => substr((string)$r['created_at'], 0, 10),
    ];
}

function building_live_rows(PDO $pdo): array {
    $projects = building_projects();
    $rows = [];
    $stmt = $pdo->query("SELECT * FROM building_updates WHERE status = 'published' ORDER BY created_at DESC LIMIT 600");
    foreach ($stmt->fetchAll() as $r) {
        $pub = building_public_row($r, $projects);
        if ($pub !== null) {
            $rows[] = $pub;
        }
    }
    return $rows;
}

function building_write_json(PDO $pdo): int {
    $now = poll_now();
    $rows = building_live_rows($pdo);
    $payload = json_encode(['updated' => $now->format(DATE_ATOM), 'items' => $rows], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
    $path = building_docroot() . '/data/building-updates.json';
    if (!is_dir(dirname($path))) {
        @mkdir(dirname($path), 0755, true);
    }
    $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (file_put_contents($tmp, (string)$payload, LOCK_EX) === false || !rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('could not write building-updates.json');
    }
    @chmod($path, 0644);
    return count($rows);
}

/** Copy an approved photo from the private store to the public folder as WebP (JPEG fallback). */
function building_publish_photo(string $ref): void {
    [$web, $thumb] = building_private_paths($ref);
    if (!is_file($web)) {
        return;
    }
    $pub = building_public_dir();
    foreach ([[$web, "$pub/$ref"], [is_file($thumb) ? $thumb : $web, "$pub/$ref-thumb"]] as [$src, $base]) {
        if (!building_write_webp($src, $base . '.webp')) {
            @copy($src, $base . '.jpg');
            @chmod($base . '.jpg', 0644);
        } else {
            @chmod($base . '.webp', 0644);
        }
    }
}

function building_write_webp(string $jpeg, string $webp): bool {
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

function building_unpublish_photo(string $ref): void {
    if (!preg_match('/^[a-f0-9]{16}$/', $ref)) {
        return;
    }
    $pub = building_docroot() . '/images/building';
    foreach (glob($pub . '/' . $ref . '*') ?: [] as $p) {
        @unlink($p);
    }
}

function building_delete_photo(string $ref): int {
    if (!preg_match('/^[a-f0-9]{16}$/', $ref)) {
        return 0;
    }
    $n = 0;
    building_unpublish_photo($ref);
    try {
        foreach (building_private_paths($ref) as $p) {
            if (is_file($p) && @unlink($p)) {
                $n++;
            }
        }
    } catch (Throwable $e) {
        // continue
    }
    return $n;
}
