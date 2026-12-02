<?php
/**
 * Local Deals Wall helpers (/deals/).
 * Submissions run through the family-friendly text guard (deals-guard.php) when they
 * arrive: a clean deal is stored as "approved" and shows on the wall while its dates are
 * current; a deal that fails is stored as "declined" (kept for audit). Logos are held in a
 * private directory outside public_html and are published (logo_state "ok") only after the
 * image check in the daily backstop (deals_queue.py backstop).
 * No email is sent. No prices are stored or shown.
 */
declare(strict_types=1);
require_once __DIR__ . '/poll-lib.php';
require_once __DIR__ . '/submit-lib.php';
require_once __DIR__ . '/deals-guard.php';

const DEAL_MAX_LOGO = 2097152; // 2 MB
const DEAL_HEADLINE_MAX = 80;
const DEAL_DETAILS_MAX = 800;
const DEAL_MAX_DAYS = 30;
const DEAL_CODE_MAX = 16;

const DEAL_TOWNS = [
    'batavia' => 'Batavia',
    'geneva' => 'Geneva',
    'st-charles' => 'St. Charles',
];

const DEAL_CATEGORIES = [
    'food' => 'Food & Drink',
    'retail' => 'Retail',
    'services' => 'Services',
    'family' => 'Family & Fun',
];

const DEAL_STATUSES = ['new', 'approved', 'declined', 'expired', 'archived'];

function deals_init_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS deals (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        business_name VARCHAR(160) NOT NULL,
        business_key VARCHAR(180) NOT NULL,
        website VARCHAR(400) NULL,
        town VARCHAR(32) NOT NULL,
        street_address VARCHAR(200) NULL,
        contact_name VARCHAR(120) NOT NULL,
        contact_title VARCHAR(120) NULL,
        email VARCHAR(254) NOT NULL,
        phone VARCHAR(40) NOT NULL,
        category VARCHAR(32) NOT NULL,
        offer_headline VARCHAR(160) NOT NULL,
        offer_details TEXT NULL,
        start_date DATE NOT NULL,
        end_date DATE NOT NULL,
        redemption_code VARCHAR(32) NOT NULL,
        logo_ref CHAR(16) NULL,
        logo_name VARCHAR(160) NULL,
        logo_type VARCHAR(20) NULL,
        logo_bytes INT UNSIGNED NULL,
        featured TINYINT(1) NOT NULL DEFAULT 0,
        views INT UNSIGNED NOT NULL DEFAULT 0,
        taps INT UNSIGNED NOT NULL DEFAULT 0,
        flag VARCHAR(250) NULL,
        ip_hash CHAR(64) NOT NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'new',
        status_at DATETIME NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_deal_status (status, start_date, end_date),
        KEY idx_deal_ip (ip_hash, created_at),
        KEY idx_deal_key (business_key, created_at),
        KEY idx_deal_featured (featured, status, end_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // logo_state: held (private, not yet checked), ok (public), rejected (file deleted).
    $has = $pdo->query("SHOW COLUMNS FROM deals LIKE 'logo_state'")->fetch();
    if (!$has) {
        $pdo->exec("ALTER TABLE deals ADD COLUMN logo_state VARCHAR(12) NOT NULL DEFAULT 'held'");
        // Logos on deals the editor already approved were reviewed by hand.
        $pdo->exec("UPDATE deals SET logo_state = 'ok' WHERE logo_ref IS NOT NULL AND status IN ('approved','expired')");
    }

    $pdo->exec("CREATE TABLE IF NOT EXISTS deal_events (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        deal_id INT UNSIGNED NOT NULL,
        day DATE NOT NULL,
        event VARCHAR(16) NOT NULL,
        ip_hash CHAR(64) NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_deal_day_event_ip (deal_id, day, event, ip_hash),
        KEY idx_deal_event_day (deal_id, event, day)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function deals_today(): DateTimeImmutable {
    return new DateTimeImmutable('now', new DateTimeZone(POLL_TZ));
}

function deals_expire_due(PDO $pdo): int {
    $today = deals_today()->format('Y-m-d');
    $stmt = $pdo->prepare("UPDATE deals SET status = 'expired', status_at = NOW(), featured = 0
        WHERE status = 'approved' AND end_date < ?");
    $stmt->execute([$today]);
    return $stmt->rowCount();
}

/** Private storage for unapproved (and approved) logos, outside the web root when possible. */
function deals_logo_dir(): string {
    $doc = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    $candidates = [];
    if ($doc !== '') {
        $candidates[] = dirname($doc) . '/fvdd-deal-logos';
    }
    $candidates[] = '/tmp/fvdd-deal-logos';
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
    throw new RuntimeException('no writable deal logo store');
}

function deals_logo_path(string $ref, string $type): string {
    $ext = ['png' => 'png', 'jpg' => 'jpg', 'jpeg' => 'jpg', 'webp' => 'webp', 'svg' => 'svg'][$type] ?? 'bin';
    return deals_logo_dir() . '/' . $ref . '.' . $ext;
}

function deals_normalize_url(string $raw, int $max = 400): ?string {
    $url = trim($raw);
    if ($url === '') {
        return '';
    }
    if (!preg_match('~^https?://~i', $url)) {
        $url = 'https://' . $url;
    }
    if (strlen($url) > $max) {
        return null;
    }
    $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
    $host = (string)parse_url($url, PHP_URL_HOST);
    if (!filter_var($url, FILTER_VALIDATE_URL) || !in_array($scheme, ['http', 'https'], true) || !str_contains($host, '.')) {
        return null;
    }
    return $url;
}

function deals_sniff_logo(string $path, string $origName): ?string {
    $fh = fopen($path, 'rb');
    if ($fh === false) {
        return null;
    }
    $head = fread($fh, 256) ?: '';
    fclose($fh);
    if (strncmp($head, "\x89PNG\r\n\x1a\n", 8) === 0) {
        return 'png';
    }
    if (strncmp($head, "\xFF\xD8\xFF", 3) === 0) {
        return 'jpg';
    }
    if (strlen($head) >= 12 && strncmp($head, 'RIFF', 4) === 0 && substr($head, 8, 4) === 'WEBP') {
        return 'webp';
    }
    $start = ltrim($head);
    if (preg_match('/^(?:<\?xml\b[\s\S]{0,200})?<svg\b/i', $start)) {
        return 'svg';
    }
    return null;
}

function deals_sanitize_svg(string $svg): ?string {
    if (strlen($svg) > DEAL_MAX_LOGO) {
        return null;
    }
    if (preg_match('/<!ENTITY|<!DOCTYPE|<\?php|<script|javascript:|on[a-zA-Z]+\s*=|<foreignObject|<iframe|<embed|<object|<textarea|<video|<audio|<base\b|<meta\b|<link\b|<use\b/i', $svg)) {
        return null;
    }
    if (preg_match('/(?:xlink:)?href\s*=\s*["\']\s*(?:https?:|data:|javascript:)/i', $svg)) {
        return null;
    }
    if (!preg_match('/<svg\b/i', $svg)) {
        return null;
    }
    return $svg;
}

/**
 * Validate and store an optional logo. Returns [ref, type, bytes, origName] or null if none.
 * Throws RuntimeException with a public message on a bad file.
 */
function deals_store_logo(?array $file): ?array {
    if ($file === null) {
        return null;
    }
    $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err === UPLOAD_ERR_NO_FILE || ($err === UPLOAD_ERR_OK && (int)($file['size'] ?? 0) === 0 && ($file['tmp_name'] ?? '') === '')) {
        return null;
    }
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE || (int)($file['size'] ?? 0) > DEAL_MAX_LOGO) {
        throw new RuntimeException('Please keep the logo under 2 MB, as a PNG, JPG, SVG, or WebP file.');
    }
    if ($err !== UPLOAD_ERR_OK || !is_uploaded_file((string)($file['tmp_name'] ?? ''))) {
        throw new RuntimeException('The logo could not be uploaded. Please try a PNG, JPG, SVG, or WebP file.');
    }
    $tmp = (string)$file['tmp_name'];
    $size = (int)$file['size'];
    if ($size <= 0 || $size > DEAL_MAX_LOGO) {
        throw new RuntimeException('Please keep the logo under 2 MB, as a PNG, JPG, SVG, or WebP file.');
    }
    $orig = submit_clean((string)($file['name'] ?? 'logo'), 160) ?: 'logo';
    $type = deals_sniff_logo($tmp, $orig);
    if ($type === null) {
        throw new RuntimeException('That logo does not look like a PNG, JPG, SVG, or WebP file.');
    }
    $ref = bin2hex(random_bytes(8));
    $dest = deals_logo_path($ref, $type);
    if ($type === 'svg') {
        $raw = file_get_contents($tmp);
        if ($raw === false) {
            throw new RuntimeException('The logo could not be read. Please try again.');
        }
        $clean = deals_sanitize_svg($raw);
        if ($clean === null) {
            throw new RuntimeException('That SVG logo could not be accepted. Please upload a PNG, JPG, or WebP instead.');
        }
        if (file_put_contents($dest, $clean) === false) {
            throw new RuntimeException('The logo could not be saved just now. Please try again shortly.');
        }
        @chmod($dest, 0640);
        return [$ref, $type, strlen($clean), $orig];
    }
    if (!@move_uploaded_file($tmp, $dest)) {
        if (!@copy($tmp, $dest)) {
            throw new RuntimeException('The logo could not be saved just now. Please try again shortly.');
        }
    }
    @chmod($dest, 0640);
    return [$ref, $type, $size, $orig];
}

function deals_delete_logo(?string $ref, ?string $type): void {
    if (!$ref || !$type) {
        return;
    }
    $path = deals_logo_path($ref, $type);
    if (is_file($path)) {
        @unlink($path);
    }
}

function deals_make_code(): string {
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $out = '';
    for ($i = 0; $i < 6; $i++) {
        $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    }
    return $out;
}

function deals_normalize_code(string $raw): ?string {
    $code = strtoupper(trim($raw));
    $code = preg_replace('/\s+/', '', $code) ?? '';
    if ($code === '') {
        return '';
    }
    if (!preg_match('/^[A-Z0-9][A-Z0-9\-]{2,' . (DEAL_CODE_MAX - 1) . '}$/', $code)) {
        return null;
    }
    return $code;
}

function deals_screen(array $p): array {
    $reasons = [];
    $blob = trim(($p['business_name'] ?? '') . ' ' . ($p['offer_headline'] ?? '') . ' ' . ($p['offer_details'] ?? '') . ' ' . ($p['contact_name'] ?? ''));
    if (submit_caps_ratio($blob) >= 0.7 && mb_strlen($blob) >= 20) {
        $reasons[] = 'mostly capital letters';
    }
    $urlCount = submit_url_count($blob);
    if ($urlCount >= 3) {
        $reasons[] = 'too many links in the offer';
    }
    if (preg_match('/\b(viagra|cialis|crypto\s*invest|seo\s*backlink|guest\s*post|casino|porn|xxx)\b/i', $blob)) {
        $reasons[] = 'spam keywords';
    }
    $email = strtolower((string)($p['email'] ?? ''));
    if (preg_match('/@(mailinator|guerrillamail|tempmail|10minutemail|trashmail)\./i', $email)) {
        $reasons[] = 'disposable email';
    }
    return $reasons;
}

function deals_is_current(array $r, ?DateTimeImmutable $today = null): bool {
    $today = $today ?? deals_today();
    $day = $today->format('Y-m-d');
    $status = (string)($r['status'] ?? '');
    $start = (string)($r['start_date'] ?? '');
    $end = (string)($r['end_date'] ?? '');
    return $status === 'approved' && $start !== '' && $end !== '' && $start <= $day && $end >= $day;
}

function deals_is_new_this_week(array $r, ?DateTimeImmutable $today = null): bool {
    $today = $today ?? deals_today();
    $dow = (int)$today->format('N');
    $monday = $today->modify('-' . ($dow - 1) . ' days')->format('Y-m-d');
    $weekAgo = $today->modify('-6 days')->format('Y-m-d');
    $start = (string)($r['start_date'] ?? '');
    $approved = substr((string)($r['status_at'] ?? $r['created_at'] ?? ''), 0, 10);
    if ($start !== '' && $start >= $monday) {
        return true;
    }
    return $approved !== '' && $approved >= $weekAgo;
}

/** A logo is public only after it passed the image check. */
function deals_logo_public(array $r): bool {
    return !empty($r['logo_ref']) && (string)($r['logo_state'] ?? 'held') === 'ok';
}

function deals_public_row(array $r, ?DateTimeImmutable $today = null): array {
    $today = $today ?? deals_today();
    $id = (int)$r['id'];
    $featured = !empty($r['featured']);
    return [
        'id' => $id,
        'business_name' => (string)$r['business_name'],
        'website' => (string)($r['website'] ?? ''),
        'town' => (string)$r['town'],
        'town_label' => DEAL_TOWNS[$r['town']] ?? (string)$r['town'],
        'category' => (string)$r['category'],
        'category_label' => DEAL_CATEGORIES[$r['category']] ?? (string)$r['category'],
        'offer_headline' => (string)$r['offer_headline'],
        'offer_details' => (string)($r['offer_details'] ?? ''),
        'start_date' => (string)$r['start_date'],
        'end_date' => (string)$r['end_date'],
        'redemption_code' => (string)$r['redemption_code'],
        'has_logo' => deals_logo_public($r),
        'logo_url' => deals_logo_public($r) ? ('/api/deals.php?action=logo&id=' . $id) : '',
        'featured' => $featured,
        'new_this_week' => deals_is_new_this_week($r, $today),
    ];
}

function deals_admin_row(array $r): array {
    return [
        'id' => (int)$r['id'],
        'business_name' => (string)$r['business_name'],
        'website' => (string)($r['website'] ?? ''),
        'town' => (string)$r['town'],
        'town_label' => DEAL_TOWNS[$r['town']] ?? (string)$r['town'],
        'street_address' => (string)($r['street_address'] ?? ''),
        'contact_name' => (string)$r['contact_name'],
        'contact_title' => (string)($r['contact_title'] ?? ''),
        'email' => (string)$r['email'],
        'phone' => (string)$r['phone'],
        'category' => (string)$r['category'],
        'category_label' => DEAL_CATEGORIES[$r['category']] ?? (string)$r['category'],
        'offer_headline' => (string)$r['offer_headline'],
        'offer_details' => (string)($r['offer_details'] ?? ''),
        'start_date' => (string)$r['start_date'],
        'end_date' => (string)$r['end_date'],
        'redemption_code' => (string)$r['redemption_code'],
        'logo_ref' => (string)($r['logo_ref'] ?? ''),
        'logo_name' => (string)($r['logo_name'] ?? ''),
        'logo_type' => (string)($r['logo_type'] ?? ''),
        'logo_bytes' => (int)($r['logo_bytes'] ?? 0),
        'logo_state' => (string)($r['logo_state'] ?? 'held'),
        'has_logo' => !empty($r['logo_ref']),
        'featured' => !empty($r['featured']),
        'views' => (int)($r['views'] ?? 0),
        'taps' => (int)($r['taps'] ?? 0),
        'flag' => (string)($r['flag'] ?? ''),
        'ip_hash' => (string)$r['ip_hash'],
        'status' => (string)$r['status'],
        'status_at' => (string)($r['status_at'] ?? ''),
        'created_at' => (string)$r['created_at'],
        'new_this_week' => deals_is_new_this_week($r),
        'current' => deals_is_current($r),
    ];
}

function deals_is_test_row(array $r): bool {
    foreach (['business_name', 'contact_name', 'offer_headline', 'offer_details'] as $k) {
        $v = trim((string)($r[$k] ?? ''));
        if ($v !== '' && (stripos($v, 'TEST:') === 0 || stripos($v, '[test]') === 0)) {
            return true;
        }
    }
    return false;
}

function deals_live_rows(PDO $pdo): array {
    deals_expire_due($pdo);
    $today = deals_today();
    $day = $today->format('Y-m-d');
    $stmt = $pdo->prepare("SELECT * FROM deals
        WHERE status = 'approved' AND start_date <= ? AND end_date >= ?
        ORDER BY featured DESC, start_date DESC, id DESC");
    $stmt->execute([$day, $day]);
    $rows = $stmt->fetchAll();
    $rows = array_values(array_filter($rows, static function ($r) {
        return !deals_is_test_row($r);
    }));
    usort($rows, static function ($a, $b) use ($today) {
        $fa = !empty($a['featured']) ? 0 : 1;
        $fb = !empty($b['featured']) ? 0 : 1;
        if ($fa !== $fb) {
            return $fa <=> $fb;
        }
        $na = deals_is_new_this_week($a, $today) ? 0 : 1;
        $nb = deals_is_new_this_week($b, $today) ? 0 : 1;
        if ($na !== $nb) {
            return $na <=> $nb;
        }
        $end = strcmp((string)$a['end_date'], (string)$b['end_date']);
        if ($end !== 0) {
            return $end;
        }
        return ((int)$b['id']) <=> ((int)$a['id']);
    });
    return array_map(static fn($r) => deals_public_row($r, $today), $rows);
}

function deals_serve_logo(array $row): void {
    if (empty($row['logo_ref'])) {
        poll_json(['ok' => false, 'error' => 'no logo'], 404);
    }
    $path = deals_logo_path((string)$row['logo_ref'], (string)$row['logo_type']);
    if (!is_file($path) || !is_readable($path)) {
        poll_json(['ok' => false, 'error' => 'logo file missing'], 404);
    }
    $types = [
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'webp' => 'image/webp',
        'svg' => 'image/svg+xml',
    ];
    $mime = $types[$row['logo_type']] ?? 'application/octet-stream';
    $name = (string)($row['logo_name'] ?: ('logo.' . $row['logo_type']));
    $name = preg_replace('/[^\w.\-]+/', '_', $name) ?: 'logo';
    header('Content-Type: ' . $mime);
    header('Content-Disposition: inline; filename="' . $name . '"');
    header('Content-Length: ' . (string)filesize($path));
    header('Cache-Control: public, max-age=86400');
    header('X-Content-Type-Options: nosniff');
    readfile($path);
    exit;
}

/**
 * Record a privacy-safe view or tap: one hashed IP per deal per day per event.
 * Returns true when this request counted as a new unique event.
 */
function deals_track(PDO $pdo, int $id, string $event, string $ipHash): bool {
    if (!in_array($event, ['view', 'tap'], true) || $id <= 0) {
        return false;
    }
    $today = deals_today()->format('Y-m-d');
    $ins = $pdo->prepare('INSERT IGNORE INTO deal_events (deal_id, day, event, ip_hash) VALUES (?, ?, ?, ?)');
    $ins->execute([$id, $today, $event, $ipHash]);
    if ($ins->rowCount() < 1) {
        return false;
    }
    $col = $event === 'tap' ? 'taps' : 'views';
    $upd = $pdo->prepare("UPDATE deals SET {$col} = {$col} + 1 WHERE id = ? AND status IN ('approved','expired')");
    $upd->execute([$id]);
    return $upd->rowCount() > 0;
}
