<?php
/**
 * Website Design Services inquiries (/web-design/): shared helpers.
 *
 * A small-business owner fills in a contact form (Website Design on /web-design/, or Photo and Video,
 * Website Health Check Report or Monthly Website Watch on /paid-services/); the inquiry is stored
 * PRIVATELY in the MySQL table webdesign_inquiries, with a service field of web-design, photo-video
 * website-care or logo-design (never written to any web-readable file or JSON feed). Nothing is posted anywhere and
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
        foreach (['name', 'business', 'best_time', 'message'] as $k) {
            if (submit_url_count((string)$p[$k]) > 0) {
                $why[] = 'link in text';
                break;
            }
        }
        if (submit_caps_ratio((string)$p['message']) > 0.7) {
            $why[] = 'mostly capital letters';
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
