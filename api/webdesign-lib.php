<?php
/**
 * Website Design Services inquiries (/web-design/): shared helpers.
 *
 * A small-business owner fills in a contact form (Website Design on /web-design/, or Photo and Video,
 * Website Health Check Report or Monthly Website Watch, or Logo Design on /paid-services/); the inquiry is stored
 * PRIVATELY in the MySQL table webdesign_inquiries, with a service field of web-design, photo-video,
 * website-care or logo-design (never written to any web-readable file or JSON feed). Logo Design may include
 * optional inspiration images stored privately (not publicly listable) plus optional example links and notes.
 * Nothing is posted anywhere and
 * NO email is sent. The box reads the inbox with fox-valley-digest/webdesign_queue.py (list/show/set), and a
 * fire-and-forget "webdesign.submitted" webhook (same plumbing as fsbo.submitted) wakes the fast-handling routine.
 *
 * FAIL CLOSED (family-friendly rule): every text field is screened on the server. A flagged or unscreenable
 * submission is rejected with a friendly message and nothing is stored. TEST inquiries (name, business or message
 * starting "TEST:" or "[test]") are stored with is_test = 1 and never wake anything.
 */
declare(strict_types=1);
require_once __DIR__ . '/submit-lib.php';
require_once __DIR__ . '/photo-lib.php';
require_once __DIR__ . '/realestate-lib.php';
require_once __DIR__ . '/deals-guard.php';
require_once __DIR__ . '/legal-consent.php';

const WD_TOWNS = [
    'batavia' => 'Batavia',
    'geneva' => 'Geneva',
    'st-charles' => 'St. Charles',
    'other' => 'Somewhere Else Nearby',
];
const WD_NEEDS = [
    'new-site' => 'A New Website',
    'refresh-site' => 'A Refresh Of My Current Website',
    'google-listing' => 'Google Business Listing',
    'social' => 'Social Media Setup',
    'updates' => 'Ongoing Updates',
    'not-sure' => 'Not Sure Yet, I Would Like Advice',
];
const WD_BUDGETS = [
    'under-500' => 'Under $500',
    '500-1000' => '$500 to $1,000',
    '1000-2500' => '$1,000 to $2,500',
    '2500-5000' => '$2,500 to $5,000',
    'over-5000' => 'More Than $5,000',
    'not-sure' => 'Not Sure Yet',
];
const WD_CONTACT_METHODS = [
    'email' => 'Email',
    'phone' => 'Phone Call',
    'text' => 'Text Message',
    'any' => 'Any Of These',
];
const WD_SERVICES = [
    'web-design' => 'Website Design',
    'photo-video' => 'Photo and Video Services',
    'website-care' => 'Website Health Check or Monthly Watch',
    'logo-design' => 'Logo Design',
];
const WD_LOGO_NEEDS = [
    'new-logo' => 'A New Logo',
    'refresh-logo' => 'A Refresh Of My Current Logo',
    'stationery' => 'Business Cards And Letterhead',
    'not-sure' => 'Not Sure Yet, I Would Like Advice',
];
const WD_CARE_NEEDS = [
    'health-report' => 'Website Health Check Report',
    'monthly-watch' => 'Monthly Website Watch',
    'not-sure' => 'Not Sure Yet, I Would Like Advice',
];
const WD_PHOTO_NEEDS = [
    'business-photos' => 'Business Photography',
    'promo-video' => 'Short Promo Videos',
    'social-clips' => 'Social Clips',
    'event-coverage' => 'Event Coverage',
    'not-sure' => 'Not Sure Yet, I Would Like Advice',
];
const WD_STATUSES = ['new', 'contacted', 'meeting', 'done', 'declined'];
const WD_TOKEN_MIN_AGE = 5;        // seconds a real person needs to fill in the form
const WD_TOKEN_MAX_AGE = 7200;
const WD_DAILY_CAP = 40;           // flood guard: stop storing after this many in 24 hours
const WD_MESSAGE_MAX = 1500;

function wd_init_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS webdesign_inquiries (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(80) NOT NULL,
        business VARCHAR(100) NOT NULL,
        email VARCHAR(254) NOT NULL,
        phone VARCHAR(20) NULL,
        town VARCHAR(16) NOT NULL,
        has_site VARCHAR(3) NOT NULL DEFAULT 'no',
        site_url VARCHAR(200) NULL,
        needs VARCHAR(160) NOT NULL,
        budget VARCHAR(12) NULL,
        contact_method VARCHAR(8) NOT NULL DEFAULT 'email',
        best_time VARCHAR(120) NULL,
        message TEXT NULL,
        status VARCHAR(10) NOT NULL DEFAULT 'new',
        is_test TINYINT(1) NOT NULL DEFAULT 0,
        webhook_fired_at DATETIME NULL DEFAULT NULL,
        ip_hash CHAR(64) NOT NULL,
        created_at DATETIME NOT NULL,
        service VARCHAR(24) NOT NULL DEFAULT 'web-design',
        KEY idx_wd_status (status, created_at),
        KEY idx_wd_email (email, created_at),
        KEY idx_wd_service (service, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    wd_ensure_service_column($pdo);
    wd_ensure_inspo_columns($pdo);
}

function wd_ensure_service_column(PDO $pdo): void {
    $found = false;
    foreach ($pdo->query('SHOW COLUMNS FROM webdesign_inquiries') as $row) {
        if (strtolower((string)($row['Field'] ?? '')) === 'service') {
            $found = true;
            break;
        }
    }
    if (!$found) {
        $pdo->exec("ALTER TABLE webdesign_inquiries ADD COLUMN service VARCHAR(24) NOT NULL DEFAULT 'web-design'");
    }
}

function wd_ensure_inspo_columns(PDO $pdo): void {
    $have = [];
    foreach ($pdo->query('SHOW COLUMNS FROM webdesign_inquiries') as $row) {
        $have[strtolower((string)($row['Field'] ?? ''))] = true;
    }
    if (empty($have['inspo_links'])) {
        $pdo->exec('ALTER TABLE webdesign_inquiries ADD COLUMN inspo_links TEXT NULL');
    }
    if (empty($have['inspo_notes'])) {
        $pdo->exec('ALTER TABLE webdesign_inquiries ADD COLUMN inspo_notes TEXT NULL');
    }
    if (empty($have['inspo_files'])) {
        $pdo->exec('ALTER TABLE webdesign_inquiries ADD COLUMN inspo_files TEXT NULL');
    }
}

const WD_INSPO_MAX_BYTES = 5242880;     // 5 MB per image
const WD_INSPO_MAX_FILES = 3;
const WD_INSPO_POST_MAX = 18874368;     // ~18 MB for 3 files plus the rest of the form
const WD_INSPO_MAX_EDGE = 2500;
const WD_INSPO_MAX_PIXELS = 40000000;
const WD_INSPO_LINKS_MAX = 8;

const WD_INSPO_HTACCESS = "Require all denied\nDeny from all\nOptions -Indexes -ExecCGI\n<IfModule mod_php.c>\nphp_flag engine off\n</IfModule>\nRemoveHandler .php .phtml .php3 .php4 .php5 .php7 .php8 .phar\nRemoveType .php .phtml .phar\n";

/** Private store for logo inspiration images. Outside the web root when possible; deny-all if not. */
function wd_inspo_dir(): string {
    $doc = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    $candidates = [];
    if ($doc !== '') {
        $candidates[] = dirname($doc) . '/fvdd-webdesign-inspo';
    }
    $candidates[] = __DIR__ . '/../private-uploads/webdesign-inspo';
    foreach ($candidates as $dir) {
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        if (is_dir($dir) && is_writable($dir)) {
            $ht = $dir . '/.htaccess';
            if (!is_file($ht)) {
                @file_put_contents($ht, WD_INSPO_HTACCESS);
            }
            if (!is_file($dir . '/index.html')) {
                @file_put_contents($dir . '/index.html', '');
            }
            return $dir;
        }
    }
    throw new RuntimeException('no writable logo inspiration store');
}

function wd_inspo_path(string $ref, string $type): string {
    $ext = ['jpeg' => 'jpg', 'jpg' => 'jpg', 'png' => 'png', 'webp' => 'webp'][$type] ?? 'bin';
    return wd_inspo_dir() . '/' . $ref . '.' . $ext;
}

function wd_normalize_inspo_url(string $raw): ?string {
    $raw = trim($raw);
    if ($raw === '') {
        return '';
    }
    if (preg_match('/\s/', $raw) || strlen($raw) > 400) {
        return null;
    }
    if (!preg_match('~^https?://~i', $raw)) {
        $raw = 'https://' . $raw;
    }
    $p = parse_url($raw);
    if (!is_array($p) || empty($p['host']) || isset($p['user']) || isset($p['pass'])) {
        return null;
    }
    $host = strtolower((string)$p['host']);
    if (!preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,24}$/', $host)) {
        return null;
    }
    $scheme = strtolower((string)($p['scheme'] ?? 'https'));
    if ($scheme !== 'http' && $scheme !== 'https') {
        return null;
    }
    $path = (string)($p['path'] ?? '');
    $query = isset($p['query']) ? ('?' . $p['query']) : '';
    $out = $scheme . '://' . $host . (isset($p['port']) ? ':' . (int)$p['port'] : '') . $path . $query;
    return strlen($out) <= 400 ? $out : null;
}

/** @return array{ok:bool, error?:string, urls:array<int,string>} */
function wd_parse_inspo_links(string $raw): array {
    $raw = trim($raw);
    if ($raw === '') {
        return ['ok' => true, 'urls' => []];
    }
    if (mb_strlen($raw) > 2000) {
        return ['ok' => false, 'error' => 'Please shorten the list of example links.', 'urls' => []];
    }
    $parts = preg_split('/[\s,;]+/', $raw) ?: [];
    $urls = [];
    foreach ($parts as $part) {
        $part = trim($part, " \t\n\r\"'<>");
        if ($part === '') {
            continue;
        }
        $n = wd_normalize_inspo_url($part);
        if ($n === null || $n === '') {
            return ['ok' => false, 'error' => 'Please enter a valid web address for each example, like https://example.com.', 'urls' => []];
        }
        $host = strtolower((string)parse_url($n, PHP_URL_HOST));
        foreach (SUBMIT_BAD_HOSTS as $bad) {
            if ($host === $bad || str_ends_with($host, '.' . $bad)) {
                return ['ok' => false, 'error' => 'Please use a regular website address, not a shortened or blocked link.', 'urls' => []];
            }
        }
        if (!in_array($n, $urls, true)) {
            $urls[] = $n;
        }
        if (count($urls) > WD_INSPO_LINKS_MAX) {
            return ['ok' => false, 'error' => 'Please share up to 8 example links.', 'urls' => []];
        }
    }
    return ['ok' => true, 'urls' => $urls];
}

function wd_inspo_incoming_files(): array {
    if (empty($_FILES['inspo_images'])) {
        return [];
    }
    $f = $_FILES['inspo_images'];
    $list = [];
    if (!is_array($f['name'])) {
        $list[] = $f;
    } else {
        foreach ($f['name'] as $i => $name) {
            $list[] = [
                'name' => $f['name'][$i],
                'type' => $f['type'][$i],
                'tmp_name' => $f['tmp_name'][$i],
                'error' => $f['error'][$i],
                'size' => $f['size'][$i],
            ];
        }
    }
    $out = [];
    foreach ($list as $item) {
        $err = (int)($item['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_NO_FILE || ((string)($item['name'] ?? '') === '' && (int)($item['size'] ?? 0) === 0)) {
            continue;
        }
        $out[] = $item;
    }
    return $out;
}

/** @return array{ok:bool, error?:string, files:array<int,array<string,mixed>>} */
function wd_inspo_store_uploads(): array {
    $incoming = wd_inspo_incoming_files();
    if (count($incoming) > WD_INSPO_MAX_FILES) {
        return ['ok' => false, 'error' => 'Please upload up to 3 inspiration images.', 'files' => []];
    }
    $stored = [];
    try {
        foreach ($incoming as $item) {
            $one = wd_inspo_store_one($item);
            if (!$one['ok']) {
                wd_delete_inspo_list($stored);
                return ['ok' => false, 'error' => $one['error'], 'files' => []];
            }
            $stored[] = $one['file'];
        }
    } catch (Throwable $e) {
        wd_delete_inspo_list($stored);
        error_log('webdesign inspo store: ' . get_class($e));
        return ['ok' => false, 'error' => 'Those inspiration images could not be saved. Please try JPG, PNG or WebP files under 5 MB.', 'files' => []];
    }
    return ['ok' => true, 'files' => $stored];
}

/** @param array<string,mixed> $item @return array{ok:bool, error?:string, file?:array<string,mixed>} */
function wd_inspo_store_one(array $item): array {
    $err = (int)($item['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE || (int)($item['size'] ?? 0) > WD_INSPO_MAX_BYTES) {
        return ['ok' => false, 'error' => 'Each inspiration image needs to be 5 MB or smaller.'];
    }
    if ($err !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'error' => 'One of the inspiration images could not be uploaded. Please try again.'];
    }
    $tmp = (string)($item['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        return ['ok' => false, 'error' => 'One of the inspiration images could not be uploaded. Please try again.'];
    }
    $type = photo_sniff_type($tmp);
    if (!in_array($type, ['jpeg', 'png', 'webp'], true) || !photo_finfo_ok($tmp, $type)) {
        return ['ok' => false, 'error' => 'Please use JPG, PNG or WebP images only.'];
    }
    $orig = submit_clean(basename((string)($item['name'] ?? 'logo')), 80);
    $orig = preg_replace('/[^\w.\- ()]/', '', $orig) ?? 'logo';
    $orig = trim($orig, '.- ') ?: ('logo.' . ($type === 'jpeg' ? 'jpg' : $type));
    $ref = bin2hex(random_bytes(16));
    $dest = wd_inspo_path($ref, $type);
    try {
        $wh = wd_inspo_reencode($tmp, $type, $dest);
    } catch (Throwable $e) {
        if (is_file($dest)) {
            @unlink($dest);
        }
        error_log('webdesign inspo reencode: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'One of the inspiration images could not be read. Please try a different JPG, PNG or WebP file.'];
    }
    @chmod($dest, 0640);
    return ['ok' => true, 'file' => [
        'ref' => $ref,
        'type' => $type,
        'orig' => $orig,
        'bytes' => (int)@filesize($dest),
        'width' => $wh[0],
        'height' => $wh[1],
    ]];
}

/** Decode, strip metadata, keep format (PNG/WebP stay transparent). Returns [width, height]. */
function wd_inspo_reencode(string $src, string $type, string $dest): array {
    $info = @getimagesize($src);
    if (!$info || $info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > WD_INSPO_MAX_PIXELS) {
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
    $scale = min(1, WD_INSPO_MAX_EDGE / max($w, $h));
    $nw = max(1, (int)round($w * $scale));
    $nh = max(1, (int)round($h * $scale));
    $dst = imagecreatetruecolor($nw, $nh);
    if ($type === 'png' || $type === 'webp') {
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        $transparent = imagecolorallocatealpha($dst, 0, 0, 0, 127);
        imagefilledrectangle($dst, 0, 0, $nw, $nh, $transparent);
    } else {
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
    }
    imagecopyresampled($dst, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
    $ok = match ($type) {
        'jpeg' => imagejpeg($dst, $dest, 88),
        'png' => imagepng($dst, $dest, 6),
        'webp' => function_exists('imagewebp') ? imagewebp($dst, $dest, 86) : false,
        default => false,
    };
    imagedestroy($dst);
    imagedestroy($img);
    if (!$ok || !is_file($dest)) {
        throw new RuntimeException('write failed');
    }
    return [$nw, $nh];
}

function wd_delete_inspo_list(array $files): void {
    foreach ($files as $f) {
        if (!is_array($f)) {
            continue;
        }
        $ref = (string)($f['ref'] ?? '');
        $type = (string)($f['type'] ?? '');
        if ($ref === '' || !preg_match('/^[0-9a-f]{32}$/', $ref)) {
            continue;
        }
        $path = wd_inspo_path($ref, $type);
        if (is_file($path)) {
            @unlink($path);
        }
    }
}

function wd_delete_inspo_files(?string $json): void {
    if ($json === null || $json === '') {
        return;
    }
    $files = json_decode($json, true);
    if (is_array($files)) {
        wd_delete_inspo_list($files);
    }
}

function wd_inspo_files_public(array $r): array {
    $raw = $r['inspo_files'] ?? '';
    if (is_array($raw)) {
        $files = $raw;
    } else {
        $files = json_decode((string)$raw, true);
    }
    if (!is_array($files)) {
        return [];
    }
    $out = [];
    foreach ($files as $f) {
        if (!is_array($f)) {
            continue;
        }
        $out[] = [
            'ref' => (string)($f['ref'] ?? ''),
            'type' => (string)($f['type'] ?? ''),
            'orig' => (string)($f['orig'] ?? ''),
            'bytes' => (int)($f['bytes'] ?? 0),
            'width' => (int)($f['width'] ?? 0),
            'height' => (int)($f['height'] ?? 0),
        ];
    }
    return $out;
}


function wd_needs_map(): array {
    return WD_NEEDS + WD_PHOTO_NEEDS + WD_CARE_NEEDS + WD_LOGO_NEEDS;
}

function wd_db(): PDO {
    $pdo = poll_db();
    wd_init_schema($pdo);
    return $pdo;
}

function wd_ts(?DateTimeImmutable $d = null): string {
    return ($d ?? poll_now())->format('Y-m-d H:i:s');
}

/** Multi-line text: strips tags and control characters, keeps paragraph breaks. */
function wd_clean_multiline(string $v, int $max): string {
    $v = strip_tags($v);
    $v = str_replace("\r", '', $v);
    $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $v) ?? '';
    $v = preg_replace('/[ \t]+/u', ' ', $v) ?? $v;
    $v = preg_replace("/ *\n */u", "\n", $v) ?? $v;
    $v = preg_replace("/\n{3,}/", "\n\n", $v) ?? $v;
    $v = trim($v);
    return mb_strlen($v) > $max ? mb_substr($v, 0, $max) : $v;
}

// ---------------------------------------------------------------- bot protection (signed, not too fresh, not stale)
function wd_form_token(): string {
    $t = (string)time();
    return $t . '.' . substr(poll_hmac($t, 'webdesign-form-token'), 0, 24);
}

/** Returns an error string, or '' when the token is valid. */
function wd_check_token(string $token): string {
    if (!preg_match('/^(\d{9,12})\.([0-9a-f]{24})$/', $token, $m)) {
        return 'Please reload the page and try again.';
    }
    if (!hash_equals(substr(poll_hmac($m[1], 'webdesign-form-token'), 0, 24), $m[2])) {
        return 'Please reload the page and try again.';
    }
    $age = time() - (int)$m[1];
    if ($age < WD_TOKEN_MIN_AGE) {
        return 'That was very fast. Please take a moment, then try again.';
    }
    if ($age > WD_TOKEN_MAX_AGE) {
        return 'This form timed out. Please reload the page and try again.';
    }
    return '';
}

// ---------------------------------------------------------------- parsing
function wd_is_test(string ...$fields): bool {
    foreach ($fields as $f) {
        if (preg_match('/^\s*(test\s*:|\[test\])/i', $f)) {
            return true;
        }
    }
    return false;
}

/** A website address typed by the visitor -> normalized https URL, '' (blank) or null (not usable). */
function wd_normalize_site(string $raw): ?string {
    $raw = trim($raw);
    if ($raw === '') {
        return '';
    }
    if (preg_match('/\s/', $raw) || strlen($raw) > 200) {
        return null;
    }
    if (!preg_match('~^https?://~i', $raw)) {
        $raw = 'https://' . $raw;
    }
    $p = parse_url($raw);
    if (!is_array($p) || empty($p['host']) || isset($p['user']) || isset($p['pass'])) {
        return null;
    }
    $host = strtolower((string)$p['host']);
    if (!preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,24}$/', $host)) {
        return null;
    }
    $scheme = strtolower((string)($p['scheme'] ?? 'https'));
    if ($scheme !== 'http' && $scheme !== 'https') {
        return null;
    }
    $out = $scheme . '://' . $host . (isset($p['port']) ? ':' . (int)$p['port'] : '') . (string)($p['path'] ?? '');
    return strlen($out) <= 200 ? $out : null;
}

// ---------------------------------------------------------------- screening (FAIL CLOSED)
/**
 * Reasons to refuse a submission. Empty list = clean. Any error while screening is returned as a reason, so an
 * unscreenable submission is never stored.
 */
function wd_screen(array $p): array {
    $why = [];
    try {
        $fields = [
            'name' => (string)$p['name'], 'business' => (string)$p['business'], 'best_time' => (string)$p['best_time'],
            'message' => (string)$p['message'], 'site' => (string)$p['site_url'],
            'inspo_notes' => (string)($p['inspo_notes'] ?? ''),
        ];
        foreach (deals_guard_text($fields) as $hit) {
            $why[] = (string)($hit['category'] ?? 'text') . ' language';
        }
        $blob = implode(' ', array_values($fields));
        $lower = ' ' . mb_strtolower(preg_replace('/\s+/u', ' ', $blob) ?? $blob) . ' ';
        foreach (SUBMIT_BANNED as $w) {
            if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($w, '/') . '(?![\p{L}\p{N}])/u', $lower)) {
                $why[] = 'banned word';
                break;
            }
        }
        if (preg_match('~tricitiescentral~i', $blob)) {
            $why[] = 'competitor content';
        }
        // Links belong in the website box only. A link anywhere else is a spam signal.
        foreach (['name', 'business', 'best_time', 'message', 'inspo_notes'] as $k) {
            if (submit_url_count((string)($p[$k] ?? '')) > 0) {
                $why[] = 'link in text';
                break;
            }
        }
        if (submit_caps_ratio((string)$p['message']) > 0.7 || submit_caps_ratio((string)($p['inspo_notes'] ?? '')) > 0.7) {
            $why[] = 'mostly capital letters';
        }
        if (preg_match('~tricitiescentral~i', (string)($p['inspo_links'] ?? '')) || preg_match('~tricitiescentral~i', (string)($p['inspo_notes'] ?? ''))) {
            $why[] = 'competitor content';
        }
        if ((string)$p['site_url'] !== '') {
            $host = strtolower((string)parse_url((string)$p['site_url'], PHP_URL_HOST));
            foreach (SUBMIT_BAD_HOSTS as $bad) {
                if ($host === $bad || str_ends_with($host, '.' . $bad)) {
                    $why[] = 'blocked link host';
                    break;
                }
            }
        }
    } catch (Throwable $e) {
        error_log('webdesign screen failed: ' . get_class($e));
        $why[] = 'screening error';
    }
    return array_values(array_unique($why));
}

// ---------------------------------------------------------------- webhook (existing alerts mechanism)
function wd_queue_webhook(PDO $pdo, int $id, string $town, string $service = 'web-design'): void {
    try {
        if (!function_exists('aal_webhook_boot')) {
            require_once __DIR__ . '/askalocal-lib.php';
        }
        aal_webhook_boot();
        $claim = $pdo->prepare('UPDATE webdesign_inquiries SET webhook_fired_at = ? WHERE id = ? AND webhook_fired_at IS NULL AND is_test = 0');
        $claim->execute([wd_ts(), $id]);
        if ($claim->rowCount() < 1) {
            return;
        }
        if (!isset($GLOBALS['aal_pending_webhooks']) || !is_array($GLOBALS['aal_pending_webhooks'])) {
            $GLOBALS['aal_pending_webhooks'] = [];
        }
        if (!isset(WD_SERVICES[$service])) {
            $service = 'web-design';
        }
        $GLOBALS['aal_pending_webhooks'][] = ['event' => 'webdesign.submitted', 'id' => $id, 'town' => $town, 'service' => $service];
    } catch (Throwable $e) {
        error_log('webdesign webhook queue failed');
    }
}
