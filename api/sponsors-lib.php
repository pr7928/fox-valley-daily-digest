<?php
/**
 * Become a Sponsor inquiry helpers.
 * Inquiries are stored in MySQL as status "new". Logos are held in a private
 * directory outside public_html until an inquiry is approved. No email is sent.
 */
declare(strict_types=1);
require_once __DIR__ . '/poll-lib.php';
require_once __DIR__ . '/submit-lib.php';

const SPONSOR_MAX_LOGO = 2097152; // 2 MB
const SPONSOR_MSG_MAX = 120;
const SPONSOR_NOTES_MAX = 1500;

const SPONSOR_INDUSTRIES = [
    'dining' => 'Dining & Restaurants',
    'retail' => 'Retail & Shopping',
    'health' => 'Health & Wellness',
    'home-services' => 'Home & Professional Services',
    'real-estate' => 'Real Estate',
    'financial' => 'Financial & Insurance',
    'automotive' => 'Automotive',
    'arts' => 'Arts, Entertainment & Recreation',
    'education' => 'Education & Childcare',
    'nonprofit' => 'Nonprofit & Community',
    'other' => 'Other',
];

const SPONSOR_TOWNS = [
    'batavia' => 'Batavia',
    'geneva' => 'Geneva',
    'st-charles' => 'St. Charles',
    'multiple' => 'More Than One Town',
    'other' => 'Other',
];

const SPONSOR_CONTACT_METHODS = [
    'email' => 'Email',
    'phone' => 'Phone',
    'either' => 'Either',
];

const SPONSOR_BEST_TIMES = [
    'morning' => 'Morning',
    'afternoon' => 'Afternoon',
    'evening' => 'Evening',
    'anytime' => 'Anytime',
];

const SPONSOR_PLACEMENTS = [
    'homepage' => 'Homepage Sponsor Strip',
    'newsletter' => 'Our Newsletters',
    'midweek' => 'Midweek Bites Newsletter',
    'sections' => 'Specific Section Page(s)',
    'event' => 'Event/Seasonal Sponsorship',
    'sidebar-square' => 'Sidebar Ad (Square)',
    'sidebar-tall' => 'Sidebar Ad (Tall)',
    'visit' => 'Visitors Page',
    'home-bottom' => 'Homepage Bottom Banner',
    'connect' => 'Let’s Connect Page Banner',
    'deals' => 'Local Deals Page Banner',
    'attractions' => 'Attractions Page Banner',
    'contractors' => 'Local Contractors Directory Sponsor',
    'shop-local' => 'Shop Local Directory Sponsor',
    'restaurants' => 'Restaurant Directory Sponsor',
    'new-in-town' => 'New Businesses Page Banner',
    'sports' => 'School Sports Presenting Sponsor',
    'public-safety' => 'Public Safety Page Banner',
];

const SPONSOR_SECTIONS = [
    'impacts' => 'Impacts to Daily Life',
    'city-business' => 'City Business',
    'city-events' => 'City Events',
    'trending-news' => 'Trending News',
    'local-business' => 'Local Business Happenings',
    'schools' => 'School Happenings',
    'parks' => 'Park District Happenings',
    'library' => 'Library Happenings',
    'forest-preserve' => 'Forest Preserve Happenings',
    'attractions' => 'Attractions',
    'kane-county' => 'Kane County Happenings',
    'new-illinois-laws' => 'New Illinois Laws',
];

const SPONSOR_DURATIONS = [
    '1-month' => '1 Month',
    '3-months' => '3 Months',
    '6-months' => '6 Months',
    '12-months' => '12 Months',
    'not-sure' => 'Not Sure',
];

const SPONSOR_BUDGETS = [
    'under-250' => 'Under $250',
    '250-500' => '$250–$500',
    '500-1000' => '$500–$1,000',
    '1000-plus' => '$1,000+',
    'not-sure' => 'Not Sure',
];

const SPONSOR_GOALS = [
    'awareness' => 'Awareness',
    'foot-traffic' => 'Foot Traffic',
    'event' => 'Event Promotion',
    'hiring' => 'Hiring',
    'other' => 'Other',
];

const SPONSOR_HEARD = [
    'website' => 'The Website',
    'newsletter' => 'Our Newsletters',
    'word-of-mouth' => 'Word of Mouth',
    'sponsor' => 'A Current Sponsor',
    'other' => 'Other',
];

const SPONSOR_STATUSES = ['new', 'contacted', 'approved', 'declined', 'archived'];

function sponsor_init_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS sponsor_inquiries (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        business_name VARCHAR(160) NOT NULL,
        business_key VARCHAR(180) NOT NULL,
        website VARCHAR(400) NOT NULL,
        industry VARCHAR(64) NOT NULL,
        town VARCHAR(32) NOT NULL,
        street_address VARCHAR(200) NULL,
        years_in_business VARCHAR(20) NULL,
        contact_name VARCHAR(120) NOT NULL,
        contact_title VARCHAR(120) NULL,
        email VARCHAR(254) NOT NULL,
        phone VARCHAR(40) NOT NULL,
        preferred_contact VARCHAR(16) NOT NULL,
        best_time VARCHAR(16) NOT NULL,
        placements VARCHAR(200) NOT NULL,
        sections VARCHAR(400) NULL,
        start_date DATE NULL,
        duration VARCHAR(20) NOT NULL,
        budget VARCHAR(20) NOT NULL,
        message VARCHAR(160) NULL,
        destination_url VARCHAR(400) NOT NULL,
        logo_ref CHAR(16) NULL,
        logo_name VARCHAR(160) NULL,
        logo_type VARCHAR(20) NULL,
        logo_bytes INT UNSIGNED NULL,
        goals VARCHAR(200) NULL,
        heard_about VARCHAR(32) NULL,
        notes TEXT NULL,
        flag VARCHAR(250) NULL,
        ip_hash CHAR(64) NOT NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'new',
        status_at DATETIME NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_spn_status (status, created_at),
        KEY idx_spn_ip (ip_hash, created_at),
        KEY idx_spn_key (business_key, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/** Private storage for unapproved logos, outside the web root when possible. */
function sponsor_logo_dir(): string {
    $doc = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    $candidates = [];
    if ($doc !== '') {
        $candidates[] = dirname($doc) . '/fvdd-sponsor-logos';
    }
    $candidates[] = '/tmp/fvdd-sponsor-logos';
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
    throw new RuntimeException('no writable sponsor logo store');
}

function sponsor_logo_path(string $ref, string $type): string {
    $ext = ['png' => 'png', 'jpg' => 'jpg', 'jpeg' => 'jpg', 'webp' => 'webp', 'svg' => 'svg'][$type] ?? 'bin';
    return sponsor_logo_dir() . '/' . $ref . '.' . $ext;
}

function sponsor_csv_list(string $raw, array $allowed): array {
    $out = [];
    foreach (preg_split('/\s*,\s*/', $raw) as $part) {
        $part = strtolower(trim($part));
        if ($part !== '' && isset($allowed[$part]) && !in_array($part, $out, true)) {
            $out[] = $part;
        }
    }
    return $out;
}

function sponsor_normalize_url(string $raw, int $max = 400): ?string {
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

function sponsor_sniff_logo(string $path, string $origName): ?string {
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
    $ext = strtolower((string)pathinfo($origName, PATHINFO_EXTENSION));
    if (in_array($ext, ['png', 'jpg', 'jpeg', 'webp', 'svg'], true)) {
        // Don't trust the extension alone when magic bytes didn't match.
        return null;
    }
    return null;
}

function sponsor_sanitize_svg(string $svg): ?string {
    if (strlen($svg) > SPONSOR_MAX_LOGO) {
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
function sponsor_store_logo(?array $file): ?array {
    if ($file === null) {
        return null;
    }
    $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err === UPLOAD_ERR_NO_FILE || ($err === UPLOAD_ERR_OK && (int)($file['size'] ?? 0) === 0 && ($file['tmp_name'] ?? '') === '')) {
        return null;
    }
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE || (int)($file['size'] ?? 0) > SPONSOR_MAX_LOGO) {
        throw new RuntimeException('Please keep the logo under 2 MB, as a PNG, JPG, SVG, or WebP file.');
    }
    if ($err !== UPLOAD_ERR_OK || !is_uploaded_file((string)($file['tmp_name'] ?? ''))) {
        throw new RuntimeException('The logo could not be uploaded. Please try a PNG, JPG, SVG, or WebP file.');
    }
    $tmp = (string)$file['tmp_name'];
    $size = (int)$file['size'];
    if ($size <= 0 || $size > SPONSOR_MAX_LOGO) {
        throw new RuntimeException('Please keep the logo under 2 MB, as a PNG, JPG, SVG, or WebP file.');
    }
    $orig = submit_clean((string)($file['name'] ?? 'logo'), 160) ?: 'logo';
    $type = sponsor_sniff_logo($tmp, $orig);
    if ($type === null) {
        throw new RuntimeException('That logo does not look like a PNG, JPG, SVG, or WebP file.');
    }
    $ref = bin2hex(random_bytes(8));
    $dest = sponsor_logo_path($ref, $type);
    if ($type === 'svg') {
        $raw = file_get_contents($tmp);
        if ($raw === false) {
            throw new RuntimeException('The logo could not be read. Please try again.');
        }
        $clean = sponsor_sanitize_svg($raw);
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

function sponsor_delete_logo(?string $ref, ?string $type): void {
    if (!$ref || !$type) {
        return;
    }
    $path = sponsor_logo_path($ref, $type);
    if (is_file($path)) {
        @unlink($path);
    }
}

function sponsor_screen(array $p): array {
    $reasons = [];
    $blob = trim(($p['business_name'] ?? '') . ' ' . ($p['message'] ?? '') . ' ' . ($p['notes'] ?? '') . ' ' . ($p['contact_name'] ?? ''));
    if (submit_caps_ratio($blob) >= 0.7 && mb_strlen($blob) >= 20) {
        $reasons[] = 'mostly capital letters';
    }
    $urlCount = submit_url_count($blob);
    if ($urlCount >= 3) {
        $reasons[] = 'too many links in the notes';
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

function sponsor_admin_row(array $r): array {
    return [
        'id' => (int)$r['id'],
        'business_name' => (string)$r['business_name'],
        'website' => (string)$r['website'],
        'industry' => (string)$r['industry'],
        'industry_label' => SPONSOR_INDUSTRIES[$r['industry']] ?? (string)$r['industry'],
        'town' => (string)$r['town'],
        'town_label' => SPONSOR_TOWNS[$r['town']] ?? (string)$r['town'],
        'street_address' => (string)($r['street_address'] ?? ''),
        'years_in_business' => (string)($r['years_in_business'] ?? ''),
        'contact_name' => (string)$r['contact_name'],
        'contact_title' => (string)($r['contact_title'] ?? ''),
        'email' => (string)$r['email'],
        'phone' => (string)$r['phone'],
        'preferred_contact' => (string)$r['preferred_contact'],
        'best_time' => (string)$r['best_time'],
        'placements' => (string)$r['placements'],
        'sections' => (string)($r['sections'] ?? ''),
        'start_date' => (string)($r['start_date'] ?? ''),
        'duration' => (string)$r['duration'],
        'duration_label' => SPONSOR_DURATIONS[$r['duration']] ?? (string)$r['duration'],
        'budget' => (string)$r['budget'],
        'budget_label' => SPONSOR_BUDGETS[$r['budget']] ?? (string)$r['budget'],
        'message' => (string)($r['message'] ?? ''),
        'destination_url' => (string)$r['destination_url'],
        'logo_ref' => (string)($r['logo_ref'] ?? ''),
        'logo_name' => (string)($r['logo_name'] ?? ''),
        'logo_type' => (string)($r['logo_type'] ?? ''),
        'logo_bytes' => (int)($r['logo_bytes'] ?? 0),
        'has_logo' => !empty($r['logo_ref']),
        'goals' => (string)($r['goals'] ?? ''),
        'heard_about' => (string)($r['heard_about'] ?? ''),
        'notes' => (string)($r['notes'] ?? ''),
        'flag' => (string)($r['flag'] ?? ''),
        'ip_hash' => (string)$r['ip_hash'],
        'status' => (string)$r['status'],
        'status_at' => (string)($r['status_at'] ?? ''),
        'created_at' => (string)$r['created_at'],
    ];
}

function sponsor_is_test_row(array $r): bool {
    foreach (['business_name', 'contact_name', 'message', 'notes'] as $k) {
        $v = trim((string)($r[$k] ?? ''));
        if ($v !== '' && (stripos($v, 'TEST:') === 0 || stripos($v, '[test]') === 0)) {
            return true;
        }
    }
    return false;
}
