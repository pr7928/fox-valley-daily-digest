<?php
/**
 * Shared helpers for Tri-Cities real-estate listings.
 * Uses the poll database and config (outside public_html). Sends no email.
 * Photos are re-encoded via photo-lib.php (resize, WebP, EXIF/GPS stripped).
 */
declare(strict_types=1);
require_once __DIR__ . '/submit-lib.php';
require_once __DIR__ . '/photo-lib.php';
require_once __DIR__ . '/deals-guard.php';

const RE_KINDS = [
    'sale' => 'For sale',
    'rent' => 'For rent',
];
const RE_TYPES = [
    'single-family' => 'Single-family',
    'townhome-condo' => 'Townhome / condo',
    'multi-family' => 'Multi-family',
    'apartment' => 'Apartment',
    'land' => 'Land',
    'commercial' => 'Commercial',
];
const RE_CITIES = [
    'batavia' => 'Batavia',
    'geneva' => 'Geneva',
    'st-charles' => 'St. Charles',
];
const RE_POSTERS = [
    'owner' => 'Owner',
    'agent' => 'Agent',
    'landlord' => 'Landlord',
];
const RE_DESC_MAX = 300;
const RE_EXPIRE_DAYS = 60;
const RE_RENEW_GRACE_DAYS = 30; // an expired listing can still be renewed this long
const RE_DAILY_AUTOPUBLISH = 25;
const RE_MAX_PHOTOS = 3;
const RE_PHOTO_MAX_BYTES = 8388608; // 8 MB
const RE_PHOTO_MIN_EDGE = 400;
const RE_LOCAL_ZIPS = ['60510', '60134', '60174', '60175'];

function realestate_init_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS realestate_posts (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(160) NOT NULL,
        title_key VARCHAR(160) NOT NULL,
        listing_kind VARCHAR(16) NOT NULL,
        property_type VARCHAR(32) NOT NULL,
        city VARCHAR(16) NOT NULL,
        address VARCHAR(200) NOT NULL,
        price INT UNSIGNED NOT NULL,
        beds DECIMAL(4,1) NULL,
        baths DECIMAL(4,1) NULL,
        sqft INT UNSIGNED NULL,
        description VARCHAR(320) NOT NULL,
        listing_link VARCHAR(400) NULL,
        poster_name VARCHAR(80) NULL,
        brokerage VARCHAR(80) NULL,
        poster_type VARCHAR(16) NOT NULL,
        phone VARCHAR(32) NULL,
        photos TEXT NULL,
        email VARCHAR(254) NOT NULL,
        ip_hash CHAR(64) NOT NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'held',
        hold_reason VARCHAR(255) NULL,
        report_count INT UNSIGNED NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        expires_at DATETIME NOT NULL,
        KEY idx_re_status (status, expires_at, created_at),
        KEY idx_re_title (title_key),
        KEY idx_re_ip (ip_hash, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    realestate_migrate($pdo);
}

/** Add the agent-form columns once. Safe to call on every request (one cheap SHOW COLUMNS). */
function realestate_migrate(PDO $pdo): void {
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    $have = [];
    foreach ($pdo->query('SHOW COLUMNS FROM realestate_posts')->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $have[(string)$c['Field']] = true;
    }
    $add = [
        'agent_email' => 'VARCHAR(254) NULL',
        'manage_hash' => 'CHAR(64) NULL',
        'rights_ok' => 'TINYINT(1) NOT NULL DEFAULT 0',
        'auth_ok' => 'TINYINT(1) NOT NULL DEFAULT 0',
        'photo_status' => "VARCHAR(12) NOT NULL DEFAULT 'none'",
        'photo_note' => 'VARCHAR(255) NULL',
        'webhook_fired_at' => 'DATETIME NULL',
        'sold_at' => 'DATETIME NULL',
        'renewed_at' => 'DATETIME NULL',
        'renew_count' => 'INT UNSIGNED NOT NULL DEFAULT 0',
    ];
    foreach ($add as $col => $def) {
        if (!isset($have[$col])) {
            $pdo->exec("ALTER TABLE realestate_posts ADD COLUMN {$col} {$def}");
            if ($col === 'photo_status') {
                // listings that already show photos were published before the box check existed
                $pdo->exec("UPDATE realestate_posts SET photo_status = 'ok' WHERE photos LIKE '%/images/real-estate/%'");
            }
        }
    }
    if (!isset($have['manage_hash'])) {
        try {
            $pdo->exec('ALTER TABLE realestate_posts ADD KEY idx_re_manage (manage_hash)');
        } catch (Throwable $e) {
            // key may already exist
        }
    }
}

const RE_VIOLENT = [
    'kill', 'kills', 'killed', 'killing', 'murder', 'shoot', 'shooting', 'stab', 'stabbing', 'blood', 'bloody', 'gore',
    'violence', 'violent', 'bomb', 'terror', 'terrorist', 'weapon', 'weapons', 'firearm', 'firearms', 'drug', 'drugs',
    'marijuana', 'cannabis',
];
const RE_INSULTS = ['idiot', 'idiots', 'stupid', 'dumb', 'moron', 'morons', 'loser', 'losers', 'jerk', 'jerks', 'scumbag', 'suck', 'sucks', 'hate', 'ugly'];

/** Strict family-friendly + professional text screen shared by listings, open houses and agents. Returns hold reasons. */
function realestate_text_reasons(array $fields): array {
    $why = [];
    $clean = [];
    foreach ($fields as $k => $v) {
        $v = preg_replace('/^\s*(test:|\[test\])\s*/i', '', (string)$v) ?? (string)$v;
        $clean[$k] = $v;
    }
    foreach (deals_guard_text($clean) as $hit) {
        $why[] = [
            'vulgar' => 'vulgar language', 'sexual' => 'sexual language', 'hate' => 'hateful language',
            'political' => 'political content', 'unsafe' => 'unsafe or spam content',
        ][(string)($hit['category'] ?? '')] ?? 'flagged language';
    }
    $blob = ' ' . mb_strtolower(implode(' ', $clean)) . ' ';
    foreach (RE_VIOLENT as $w) {
        if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($w, '/') . '(?![\p{L}\p{N}])/u', $blob)) {
            $why[] = 'violent or unprofessional language';
            break;
        }
    }
    foreach (RE_INSULTS as $w) {
        if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($w, '/') . '(?![\p{L}\p{N}])/u', $blob)) {
            $why[] = 'disrespectful language';
            break;
        }
    }
    foreach (SUBMIT_BANNED as $w) {
        if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($w, '/') . '(?![\p{L}\p{N}])/u', $blob)) {
            $why[] = 'banned word';
            break;
        }
    }
    return array_values(array_unique($why));
}

function realestate_has_contact(string $s): bool {
    if (preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $s)) {
        return true;
    }
    if (preg_match('/(?:\+?1[\s.\-]?)?(?:\(?\d{3}\)?[\s.\-]*)\d{3}[\s.\-]?\d{4}\b/', $s)) {
        return true;
    }
    return false;
}

function realestate_strip_contacts(string $s): string {
    $s = preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '', $s) ?? $s;
    $s = preg_replace('/(?:\+?1[\s.\-]?)?(?:\(?\d{3}\)?[\s.\-]*)\d{3}[\s.\-]?\d{4}\b/', '', $s) ?? $s;
    $s = preg_replace('/\s+/u', ' ', $s) ?? $s;
    return trim($s, " \t\n\r\0\x0B,;/|-");
}

function realestate_is_residential(string $type): bool {
    return in_array($type, ['single-family', 'townhome-condo', 'multi-family', 'apartment'], true);
}

function realestate_make_title(string $kind, string $type, string $city, ?float $beds, string $address): string {
    $typeLabel = RE_TYPES[$type] ?? 'Listing';
    $cityLabel = RE_CITIES[$city] ?? '';
    $bit = $typeLabel;
    if ($beds !== null && $type !== 'land') {
        if ($beds <= 0) {
            $bit = 'Studio ' . mb_strtolower($typeLabel);
        } else {
            $n = fmod($beds, 1.0) === 0.0 ? (string)(int)$beds : rtrim(rtrim(number_format($beds, 1, '.', ''), '0'), '.');
            $bit = $n . '-bed ' . mb_strtolower($typeLabel);
        }
    }
    $title = $cityLabel !== '' ? ($bit . ' in ' . $cityLabel) : $bit;
    $isTest = (bool)preg_match('/^\s*(test:|\[test\])/i', $address);
    if ($isTest && !preg_match('/^\s*(test:|\[test\])/i', $title)) {
        $title = 'TEST: ' . $title;
    }
    return mb_substr($title, 0, 160);
}

function realestate_format_price(int $price, string $kind): string {
    $n = '$' . number_format($price);
    return $kind === 'rent' ? ($n . ' / month') : $n;
}

function realestate_parse_price(string $raw): ?int {
    $s = trim($raw);
    $s = preg_replace('/[$,\s]/', '', $s) ?? $s;
    if ($s === '' || !preg_match('/^\d+(\.\d{1,2})?$/', $s)) {
        return null;
    }
    $n = (int)round((float)$s);
    return $n > 0 ? $n : null;
}

function realestate_parse_half(string $raw, int $max = 20): ?float {
    $s = trim($raw);
    if ($s === '') {
        return null;
    }
    if (!preg_match('/^\d+(\.0|\.5)?$/', $s)) {
        return null;
    }
    $n = (float)$s;
    if ($n < 0 || $n > $max) {
        return null;
    }
    return $n;
}

function realestate_normalize_phone(string $raw): ?string {
    $digits = preg_replace('/\D/', '', $raw) ?? '';
    if (strlen($digits) === 11 && $digits[0] === '1') {
        $digits = substr($digits, 1);
    }
    if (strlen($digits) !== 10) {
        return null;
    }
    return sprintf('(%s) %s-%s', substr($digits, 0, 3), substr($digits, 3, 3), substr($digits, 6));
}

function realestate_is_senior_housing(string $text): bool {
    return (bool)preg_match('/\b(55\s*\+|55\s*and\s*(over|older|above)|housing for older persons|age[-\s]?restricted|senior(s)?\s+(housing|community|living|apartments?))\b/i', $text);
}

/**
 * Returns reasons to hold (empty list = clean, auto-publish).
 */
function realestate_screen(PDO $pdo, array $p, DateTimeImmutable $now): array {
    $why = [];
    $text = trim(($p['title'] ?? '') . ' ' . ($p['description'] ?? '') . ' ' . ($p['address'] ?? '') . ' ' . ($p['poster_name'] ?? '') . ' ' . ($p['brokerage'] ?? ''));
    $lower = ' ' . mb_strtolower($text) . ' ';

    foreach (SUBMIT_BANNED as $w) {
        if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($w, '/') . '(?![\p{L}\p{N}])/u', $lower)) {
            $why[] = 'banned word';
            break;
        }
    }
    if (submit_url_count(($p['poster_name'] ?? '') . ' ' . ($p['brokerage'] ?? '') . ' ' . ($p['address'] ?? '')) > 0) {
        $why[] = 'link in name or address';
    }
    if (submit_url_count($p['description'] ?? '') > 1) {
        $why[] = 'too many links in text';
    }
    $titleNoTest = preg_replace('/^\s*(test:|\[test\])\s*/i', '', $p['title'] ?? '') ?? ($p['title'] ?? '');
    $descNoTest = preg_replace('/^\s*(test:|\[test\])\s*/i', '', $p['description'] ?? '') ?? ($p['description'] ?? '');
    if (submit_caps_ratio($titleNoTest) > 0.7 || submit_caps_ratio($descNoTest) > 0.6) {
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
    if (($p['listing_link'] ?? '') !== '') {
        $host = strtolower((string)parse_url($p['listing_link'], PHP_URL_HOST));
        $host = preg_replace('/^www\./', '', $host) ?? $host;
        foreach (SUBMIT_BAD_HOSTS as $bad) {
            if ($host === $bad || str_ends_with($host, '.' . $bad)) {
                $why[] = 'link host not allowed';
                break;
            }
        }
    }
    if (preg_match('~tricitiescentral~i', $text . ' ' . ($p['listing_link'] ?? ''))) {
        $why[] = 'competitor content';
    }
    if (!empty($p['had_contact'])) {
        $why[] = 'contact info in public text';
    }

    $why = array_merge($why, realestate_text_reasons([
        'address' => (string)($p['address'] ?? ''), 'description' => (string)($p['description'] ?? ''),
        'agent' => (string)($p['poster_name'] ?? ''), 'brokerage' => (string)($p['brokerage'] ?? ''),
    ]));

    $fhWhy = realestate_fair_housing_reasons($lower, $text);
    $why = array_merge($why, $fhWhy);

    $scamWhy = realestate_scam_reasons($lower);
    $why = array_merge($why, $scamWhy);

    $areaWhy = realestate_area_reasons((string)($p['address'] ?? ''), (string)($p['city'] ?? ''));
    $why = array_merge($why, $areaWhy);

    $priceWhy = realestate_price_reasons((int)($p['price'] ?? 0), (string)($p['listing_kind'] ?? ''), (string)($p['property_type'] ?? ''));
    $why = array_merge($why, $priceWhy);

    $sqft = $p['sqft'] ?? null;
    if ($sqft !== null && ((int)$sqft < 100 || (int)$sqft > 50000) && ($p['property_type'] ?? '') !== 'land' && ($p['property_type'] ?? '') !== 'commercial') {
        $why[] = 'implausible square footage';
    }

    $dup = $pdo->prepare("SELECT id FROM realestate_posts WHERE title_key = ? AND status IN ('published','held') AND created_at >= (NOW() - INTERVAL 60 DAY) LIMIT 1");
    $dup->execute([$p['title_key']]);
    if ($dup->fetchColumn()) {
        $why[] = 'duplicate listing';
    }
    $flood = (int)$pdo->query("SELECT COUNT(*) FROM realestate_posts WHERE status = 'published' AND created_at >= (NOW() - INTERVAL 1 DAY)")->fetchColumn();
    if ($flood >= RE_DAILY_AUTOPUBLISH) {
        $why[] = 'daily auto-publish limit';
    }
    return array_values(array_unique($why));
}

function realestate_fair_housing_reasons(string $lower, string $text): array {
    $why = [];
    $senior = realestate_is_senior_housing($text);
    $family = [
        'no kids', 'no children', 'no child', 'children not allowed', 'children not welcome',
        'children not permitted', 'adults only', 'adult only', 'adult community', 'no families',
        'families with children not', 'no family with children',
    ];
    if (!$senior) {
        foreach ($family as $phrase) {
            if (str_contains($lower, $phrase)) {
                $why[] = 'fair housing: family/age preference';
                break;
            }
        }
    }
    $protected = [
        'no blacks', 'no black people', 'no whites', 'whites only', 'white only', 'caucasian only',
        'caucasians only', 'no hispanics', 'no hispanic', 'no latinos', 'no latino', 'no asians',
        'no asian', 'no immigrants', 'no foreigners', 'christians only', 'christian only',
        'muslims only', 'muslim only', 'jews only', 'jewish only', 'hindus only',
        'no muslims', 'no jews', 'no christians', 'no mexicans', 'no irish',
        'no section 8', 'no section eight', 'section 8 not', 'no housing vouchers',
        'no disabled', 'no handicapped', 'able-bodied only', 'able bodied only',
        'males only', 'male only', 'females only', 'female only', 'men only', 'women only',
        'no men', 'no women',
    ];
    foreach ($protected as $phrase) {
        if (str_contains($lower, $phrase)) {
            $why[] = 'fair housing: discriminatory preference';
            break;
        }
    }
    if (preg_match('/\b(prefer(?:ably)?|must be|only)\s+(white|caucasian|black|african[-\s]?american|hispanic|latino|latina|asian|christian|muslim|jewish|hindu|immigrant)\b/i', $lower)) {
        $why[] = 'fair housing: discriminatory preference';
    }
    if (preg_match('/\bno\s+(white|black|african[-\s]?american|hispanic|latino|asian|christian|muslim|jewish|hindu|immigrant)s?\b/i', $lower)) {
        $why[] = 'fair housing: discriminatory preference';
    }
    return $why;
}

function realestate_scam_reasons(string $lower): array {
    $why = [];
    $phrases = [
        'wire transfer', 'wire the money', 'wired funds', 'western union', 'moneygram', 'money gram',
        'gift card', 'steam card', 'bitcoin', 'cryptocurrency', ' crypto ', 'usdt', 'ethereum',
        'deposit before viewing', 'deposit before you view', 'deposit before the tour',
        'deposit before seeing', 'deposit before you see', 'deposit before visiting',
        'pay before viewing', 'pay before you view', 'send a deposit to hold',
        'send deposit to reserve', 'send earnest money to hold',
        'out of the country', 'i am overseas', "i'm overseas", 'i am abroad', "i'm abroad",
        'in another country', 'cannot show the property', "can't show the property",
        'cannot show the home', "can't show the home", 'cannot show the unit',
        'send the keys after payment', 'keys after you wire', 'paypal friends',
        'pay with zelle', 'pay via zelle', 'pay by zelle', 'pay with cashapp',
        'pay with cash app', 'pay with venmo', 'cashapp to reserve', 'venmo to reserve',
        'zelle to reserve', 'cashier\'s check only', 'cashiers check only',
    ];
    foreach ($phrases as $phrase) {
        if (str_contains($lower, $phrase)) {
            $why[] = 'scam language';
            break;
        }
    }
    if (preg_match('/\b(wire|western union|moneygram|gift card|bitcoin|crypto|zelle|cashapp|cash app|venmo)\b/i', $lower)
        && preg_match('/\b(deposit|earnest|reserve|hold|send|pay|transfer|wire)\b/i', $lower)) {
        $why[] = 'scam language';
    }
    if (preg_match('/\b(deposit|earnest money|first month|security deposit)\b.{0,40}\b(before|prior to)\b.{0,30}\b(view|tour|see|visit|showing)\b/i', $lower)) {
        $why[] = 'scam language';
    }
    return array_values(array_unique($why));
}

function realestate_area_reasons(string $address, string $city): array {
    $why = [];
    $lower = ' ' . mb_strtolower($address) . ' ';
    if (preg_match('/\b(\d{5})(?:-\d{4})?\b/', $address, $m)) {
        if (!in_array($m[1], RE_LOCAL_ZIPS, true)) {
            $why[] = 'out-of-area zip code';
        }
    }
    $far = [
        'aurora', 'naperville', 'wheaton', 'elgin', 'west chicago', 'north aurora', 'montgomery',
        'oswego', 'yorkville', 'sugar grove', 'south elgin', 'bartlett', 'chicago', 'evanston',
        'joliet', 'rockford', 'milwaukee', 'schaumburg', 'aurora il', 'downers grove', 'lombard',
        'miami', 'houston', 'dallas', 'phoenix', 'atlanta', 'orlando', 'tampa', 'las vegas',
        'out of state', 'out-of-state',
    ];
    // Allow the chosen town and the other two Tri-Cities (border addresses).
    $local = ['batavia', 'geneva', 'st. charles', 'st charles', 'saint charles'];
    foreach ($far as $name) {
        if (preg_match('/(?<![\p{L}])' . preg_quote($name, '/') . '(?![\p{L}])/u', $lower)) {
            $why[] = 'out-of-area address';
            break;
        }
    }
    return $why;
}

function realestate_price_reasons(int $price, string $kind, string $type): array {
    if ($price <= 0) {
        return ['implausible price'];
    }
    if ($kind === 'rent') {
        $min = $type === 'commercial' ? 200 : 300;
        $max = $type === 'commercial' ? 50000 : 12000;
        if ($price < $min || $price > $max) {
            return ['implausible rent'];
        }
        return [];
    }
    $min = $type === 'land' ? 5000 : 20000;
    $max = $type === 'commercial' ? 20000000 : 8000000;
    if ($price < $min || $price > $max) {
        return ['implausible price'];
    }
    return [];
}

/** Public fields only: never email. Phone only if the poster chose to share it. */
function realestate_public_row(array $r): array {
    $photos = [];
    if (!empty($r['photos'])) {
        $decoded = json_decode((string)$r['photos'], true);
        if (is_array($decoded)) {
            foreach ($decoded as $ph) {
                if (!is_array($ph)) {
                    continue;
                }
                $src = (string)($ph['src'] ?? '');
                $thumb = (string)($ph['thumb'] ?? $src);
                if ($src === '' || !str_starts_with($src, '/images/real-estate/')) {
                    continue;
                }
                $photos[] = [
                    'src' => $src,
                    'thumb' => str_starts_with($thumb, '/images/real-estate/') ? $thumb : $src,
                    'w' => (int)($ph['w'] ?? 0),
                    'h' => (int)($ph['h'] ?? 0),
                ];
            }
        }
    }
    $beds = $r['beds'] !== null && $r['beds'] !== '' ? (float)$r['beds'] : null;
    $baths = $r['baths'] !== null && $r['baths'] !== '' ? (float)$r['baths'] : null;
    $kind = (string)$r['listing_kind'];
    $price = (int)$r['price'];
    return [
        'id' => (int)$r['id'],
        'title' => (string)$r['title'],
        'listing_kind' => $kind,
        'property_type' => (string)$r['property_type'],
        'city' => (string)$r['city'],
        'address' => realestate_strip_contacts((string)$r['address']),
        'price' => $price,
        'price_label' => realestate_format_price($price, $kind),
        'beds' => $beds,
        'baths' => $baths,
        'sqft' => isset($r['sqft']) && $r['sqft'] !== null && $r['sqft'] !== '' ? (int)$r['sqft'] : null,
        'description' => realestate_strip_contacts((string)$r['description']),
        'listing_link' => (string)($r['listing_link'] ?? ''),
        'poster_name' => realestate_strip_contacts((string)($r['poster_name'] ?? '')),
        'brokerage' => realestate_strip_contacts((string)($r['brokerage'] ?? '')),
        'poster_type' => (string)$r['poster_type'],
        'phone' => (string)($r['phone'] ?? ''),
        'agent_email' => (string)($r['agent_email'] ?? ''),
        'photos' => $photos,
        'posted' => substr((string)$r['created_at'], 0, 10),
        'expires' => substr((string)$r['expires_at'], 0, 10),
    ];
}

/** Published, not expired rows (public fields only). */
function realestate_live_rows(PDO $pdo, DateTimeImmutable $now): array {
    $stmt = $pdo->prepare("SELECT * FROM realestate_posts WHERE status = 'published' AND expires_at >= ? ORDER BY created_at DESC LIMIT 400");
    $stmt->execute([$now->format('Y-m-d H:i:s')]);
    $rows = [];
    foreach ($stmt->fetchAll() as $r) {
        $pub = realestate_public_row($r);
        // Held or unpublished photos must not appear on the public board.
        if ($r['status'] !== 'published') {
            continue;
        }
        $rows[] = $pub;
    }
    return $rows;
}

function realestate_json_path(): string {
    $doc = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    $base = $doc !== '' ? $doc : dirname(__DIR__);
    return $base . '/data/realestate.json';
}

function realestate_write_json(PDO $pdo): int {
    $now = poll_now();
    $rows = realestate_live_rows($pdo, $now);
    $payload = json_encode(['updated' => $now->format(DATE_ATOM), 'items' => $rows], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
    $path = realestate_json_path();
    if (!is_dir(dirname($path))) {
        @mkdir(dirname($path), 0755, true);
    }
    $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (file_put_contents($tmp, (string)$payload, LOCK_EX) === false || !rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('could not write realestate.json');
    }
    @chmod($path, 0644);
    return count($rows);
}

function realestate_private_dir(): string {
    $doc = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    $candidates = [];
    if ($doc !== '') {
        $candidates[] = dirname($doc) . '/fvdd-realestate-photos';
    }
    $candidates[] = __DIR__ . '/../private-uploads/realestate-photos';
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
    throw new RuntimeException('no writable real-estate photo store');
}

function realestate_public_dir(): string {
    $doc = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    $base = $doc !== '' ? $doc : dirname(__DIR__);
    $dir = $base . '/images/real-estate';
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
        throw new RuntimeException('no writable public photo dir');
    }
    return $dir;
}

function realestate_write_webp(string $jpeg, string $webp): bool {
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

/**
 * Re-encode an uploaded photo to stripped JPEG (and WebP) in the private store.
 * The original upload is never kept. Returns [privWeb, privThumb, w, h, ext].
 */
function realestate_reencode_upload(string $tmpPath, string $origName, int $size): array {
    if ($size <= 0 || $size > RE_PHOTO_MAX_BYTES) {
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
    if ($w < RE_PHOTO_MIN_EDGE && $h < RE_PHOTO_MIN_EDGE) {
        @unlink($tmpWeb);
        @unlink($tmpThumb);
        throw new RuntimeException('photo too small');
    }
    return [$tmpWeb, $tmpThumb, $w, $h];
}

function realestate_store_private(int $id, int $n, string $tmpWeb, string $tmpThumb): array {
    $dir = realestate_private_dir();
    $web = sprintf('%s/%d-%d.jpg', $dir, $id, $n);
    $thumb = sprintf('%s/%d-%d-thumb.jpg', $dir, $id, $n);
    if (!@rename($tmpWeb, $web)) {
        if (!@copy($tmpWeb, $web)) {
            throw new RuntimeException('could not store photo');
        }
        @unlink($tmpWeb);
    }
    if (!@rename($tmpThumb, $thumb)) {
        if (!@copy($tmpThumb, $thumb)) {
            throw new RuntimeException('could not store photo thumb');
        }
        @unlink($tmpThumb);
    }
    @chmod($web, 0640);
    @chmod($thumb, 0640);
    return [$web, $thumb];
}

/** Copy private JPEGs to public WebP (JPEG fallback). Returns public photo records. */
function realestate_publish_photos(int $id, array $photosMeta): array {
    $priv = realestate_private_dir();
    $pub = realestate_public_dir();
    $out = [];
    foreach ($photosMeta as $i => $ph) {
        $n = $i + 1;
        $srcJpg = sprintf('%s/%d-%d.jpg', $priv, $id, $n);
        $thJpg = sprintf('%s/%d-%d-thumb.jpg', $priv, $id, $n);
        if (!is_file($srcJpg)) {
            continue;
        }
        $webPub = sprintf('%s/%d-%d.webp', $pub, $id, $n);
        $thPub = sprintf('%s/%d-%d-thumb.webp', $pub, $id, $n);
        $srcUrl = sprintf('/images/real-estate/%d-%d.webp', $id, $n);
        $thUrl = sprintf('/images/real-estate/%d-%d-thumb.webp', $id, $n);
        if (!realestate_write_webp($srcJpg, $webPub)) {
            $webPub = sprintf('%s/%d-%d.jpg', $pub, $id, $n);
            @copy($srcJpg, $webPub);
            $srcUrl = sprintf('/images/real-estate/%d-%d.jpg', $id, $n);
        }
        $thumbSrc = is_file($thJpg) ? $thJpg : $srcJpg;
        if (!realestate_write_webp($thumbSrc, $thPub)) {
            $thPub = sprintf('%s/%d-%d-thumb.jpg', $pub, $id, $n);
            @copy($thumbSrc, $thPub);
            $thUrl = sprintf('/images/real-estate/%d-%d-thumb.jpg', $id, $n);
        }
        @chmod($webPub, 0644);
        @chmod($thPub, 0644);
        $out[] = [
            'src' => $srcUrl,
            'thumb' => $thUrl,
            'w' => (int)($ph['w'] ?? 0),
            'h' => (int)($ph['h'] ?? 0),
        ];
    }
    return $out;
}

function realestate_unpublish_photos(int $id): void {
    $pub = realestate_public_dir();
    foreach (glob($pub . '/' . $id . '-*') ?: [] as $path) {
        @unlink($path);
    }
}

function realestate_delete_photos(int $id): void {
    try {
        realestate_unpublish_photos($id);
    } catch (Throwable $e) {
        // continue
    }
    try {
        $priv = realestate_private_dir();
        foreach (glob($priv . '/' . $id . '-*') ?: [] as $path) {
            @unlink($path);
        }
    } catch (Throwable $e) {
        // continue
    }
}

function realestate_sync_photos_for_status(PDO $pdo, int $id, string $status): void {
    $stmt = $pdo->prepare('SELECT photos, photo_status FROM realestate_posts WHERE id = ?');
    $stmt->execute([$id]);
    $prow = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $raw = $prow['photos'] ?? null;
    if ($status === 'published' && (string)($prow['photo_status'] ?? 'none') !== 'ok') {
        return; // photos go public only after the nudity/text check (or Paul's manual OK)
    }
    $meta = [];
    if (is_string($raw) && $raw !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $meta = $decoded;
        }
    }
    // Private meta may only have w/h if we stored that; count from private files if needed.
    if ($status === 'published') {
        $count = 0;
        try {
            $priv = realestate_private_dir();
            for ($n = 1; $n <= RE_MAX_PHOTOS; $n++) {
                if (is_file(sprintf('%s/%d-%d.jpg', $priv, $id, $n))) {
                    $count++;
                }
            }
        } catch (Throwable $e) {
            $count = count($meta);
        }
        if ($count < 1 && !$meta) {
            return;
        }
        $slots = $meta ?: array_fill(0, max(1, $count), ['w' => 0, 'h' => 0]);
        $pub = realestate_publish_photos($id, $slots);
        $stmt = $pdo->prepare('UPDATE realestate_posts SET photos = ? WHERE id = ?');
        $stmt->execute([json_encode($pub, JSON_UNESCAPED_SLASHES), $id]);
    } else {
        realestate_unpublish_photos($id);
        // Keep private dimensions in the photos column as non-public placeholders? Public JSON
        // only emits /images/real-estate/ paths, so leftover private-only records are safe.
    }
}

/**
 * Collect uploaded photos from $_FILES['photos'] or photos[].
 * Returns a list of [tmp_name, name, size] for valid incoming files (not yet re-encoded).
 */
function realestate_incoming_files(): array {
    $bag = $_FILES['photos'] ?? null;
    if (!is_array($bag)) {
        return [];
    }
    $out = [];
    if (isset($bag['tmp_name']) && is_array($bag['tmp_name'])) {
        $n = count($bag['tmp_name']);
        for ($i = 0; $i < $n; $i++) {
            $err = (int)($bag['error'][$i] ?? UPLOAD_ERR_NO_FILE);
            if ($err === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            $out[] = [
                'tmp_name' => (string)($bag['tmp_name'][$i] ?? ''),
                'name' => (string)($bag['name'][$i] ?? ''),
                'size' => (int)($bag['size'][$i] ?? 0),
                'error' => $err,
            ];
        }
    } else {
        $err = (int)($bag['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err !== UPLOAD_ERR_NO_FILE) {
            $out[] = [
                'tmp_name' => (string)($bag['tmp_name'] ?? ''),
                'name' => (string)($bag['name'] ?? ''),
                'size' => (int)($bag['size'] ?? 0),
                'error' => $err,
            ];
        }
    }
    return $out;
}
