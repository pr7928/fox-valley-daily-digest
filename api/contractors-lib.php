<?php
/**
 * Local Contractors (/contractors/): shared helpers.
 * A directory of independent local contractors in Batavia, Geneva and St. Charles. Contractors add their own listing
 * (self-reported). A listing that passes the strict screen is posted at once (Paul, t523u); anything flagged, and any
 * screening error, is HELD for Paul and never auto-posts (`contractors.py list`, then `approve ID` / `remove ID`).
 *
 * Privacy: the contact email is private and never shown. Phone and website are public only when the contractor ticks the
 * "show publicly" box. Review links are limited to Yelp and Google (validated here, server-side).
 * Uses the poll database and config (outside public_html). Sends no email.
 */
declare(strict_types=1);
require_once __DIR__ . '/neighbors-lib.php';

const CTR_CITIES = ['batavia' => 'Batavia', 'geneva' => 'Geneva', 'st-charles' => 'St. Charles'];
const CTR_TRADES = [
    'carpentry' => 'Carpentry',
    'cleaning' => 'Cleaning',
    'concrete-masonry' => 'Concrete & Masonry',
    'decks-porches-pergolas' => 'Decks, Porches & Pergolas',
    'designers' => 'Designers',
    'electrical' => 'Electrical',
    'fencing-gates' => 'Fencing & Gates',
    'flooring' => 'Flooring',
    'foundation-waterproofing' => 'Foundation & Waterproofing',
    'handyman' => 'Handyman',
    'heating-air-conditioning' => 'Heating & Air Conditioning (HVAC)',
    'landscaping-snow-removal' => 'Landscaping & Snow Removal',
    'painting-drywall' => 'Painting & Drywall',
    'plumbing' => 'Plumbing',
    'remodeling' => 'Remodeling',
    'roofing-siding' => 'Roofing & Siding',
    'windows-doors' => 'Windows & Doors',
    'other' => 'Other',
];
const CTR_MAX_TRADES = 4;
/** Renamed trades: old slug => current slug. Old forms, ?cat= links and stored listings are moved over. */
const CTR_TRADE_ALIASES = ['roofing' => 'roofing-siding', 'landscaping-snow' => 'landscaping-snow-removal', 'painting' => 'painting-drywall', 'hvac' => 'heating-air-conditioning'];
const CTR_DESC_MIN = 20;
const CTR_DESC_MAX = 500;
const CTR_YEAR_MIN = 1900;
const CTR_DAILY_AUTOPUBLISH = 20;
const CTR_BBB_STATUSES = ['unchecked', 'good', 'neutral', 'blocked', 'none'];
const CTR_BBB_RATINGS = ['A+', 'A', 'A-', 'B+', 'B', 'B-', 'C+', 'C', 'C-', 'D+', 'D', 'D-', 'F', 'NR'];
/** Hosts too generic to block a business by website (a shared host would hold unrelated contractors). */
const CTR_GENERIC_HOSTS = ['facebook.com', 'instagram.com', 'linkedin.com', 'twitter.com', 'x.com', 'youtube.com', 'linktr.ee', 'wixsite.com', 'weebly.com', 'squarespace.com', 'godaddysites.com', 'business.site', 'sites.google.com', 'google.com', 'yelp.com', 'bbb.org', 'nextdoor.com'];

/** Extra violence / unprofessional words (whole-word). Any hit holds the listing. */
const CTR_UNPROFESSIONAL = [
    'kill', 'kills', 'killed', 'killing', 'murder', 'shoot', 'shooting', 'gun', 'guns', 'firearm', 'firearms', 'weapon', 'weapons',
    'stab', 'stabbing', 'blood', 'bloody', 'gore', 'violence', 'violent', 'bomb', 'terror', 'terrorist', 'drug', 'drugs', 'marijuana', 'cannabis',
    'scam', 'scammer', 'rip off', 'ripoff', 'sucks', 'hate', 'ugly', 'lol', 'lmao', 'omg', 'bro', 'dude',
];

/** Obvious chains, franchises and lead-generation sites. Local independent businesses only. */
const CTR_CHAIN_PHRASES = [
    'roto-rooter', 'roto rooter', 'mr. rooter', 'mr rooter', 'mr. handyman', 'mr handyman', 'mr. electric', 'mr electric',
    'mister sparky', 'aire serv', 'one hour heating', 'one hour air', 'ars rescue rooter', 'rescue rooter',
    'benjamin franklin plumbing', 'home depot', "lowe's", 'lowes', 'menards', 'sears home', 'angi', "angie's list", 'angies list',
    'homeadvisor', 'thumbtack', 'porch.com', 'trugreen', 'lawn doctor', 'scotts lawn', 'weed man', 'spring-green', 'nutri-lawn',
    'chem-dry', 'stanley steemer', 'servpro', 'servicemaster', 'belfor', 'paul davis', 'rainbow restoration', 'molly maid',
    'merry maids', 'maid brigade', 'the maids', 'two men and a truck', 'college hunks', '1-800-got-junk', 'junk king',
    'window genie', 'kitchen tune-up', 'bath fitter', 're-bath', 'closets by design', 'california closets',
    'renewal by andersen', 'window world', 'leaffilter', 'leafguard', 'power home remodeling', 'handyman connection',
    'five star painting', 'certapro', 'fresh coat', 'college pro', 'budget blinds', 'dream doors', 'wow 1 day painting',
    'franchise', 'franchisee', 'franchised', 'nationwide', 'national chain', 'corporate office', 'locations across',
];

function ctr_init_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS contractor_posts (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        business_name VARCHAR(120) NOT NULL,
        name_key VARCHAR(140) NOT NULL,
        contact_name VARCHAR(80) NOT NULL,
        city VARCHAR(16) NOT NULL,
        trades VARCHAR(160) NOT NULL,
        description VARCHAR(600) NOT NULL,
        year_established SMALLINT UNSIGNED NOT NULL,
        licensed TINYINT NOT NULL DEFAULT 0,
        phone VARCHAR(20) NULL,
        website VARCHAR(400) NULL,
        show_contact TINYINT NOT NULL DEFAULT 0,
        email VARCHAR(254) NOT NULL,
        yelp_url VARCHAR(400) NULL,
        google_url VARCHAR(400) NULL,
        ip_hash CHAR(64) NOT NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'held',
        hold_reason VARCHAR(255) NULL,
        report_count INT UNSIGNED NOT NULL DEFAULT 0,
        is_test TINYINT NOT NULL DEFAULT 0,
        bbb_status VARCHAR(10) NOT NULL DEFAULT 'unchecked',
        bbb_rating VARCHAR(4) NULL,
        bbb_url VARCHAR(400) NULL,
        bbb_submitted_url VARCHAR(400) NULL,
        bbb_checked_at DATETIME NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_ctr_status (status, city, created_at),
        KEY idx_ctr_name (name_key, city),
        KEY idx_ctr_ip (ip_hash, created_at),
        KEY idx_ctr_bbb (bbb_status, status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS contractor_blocklist (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        block_name VARCHAR(140) NOT NULL DEFAULT '',
        block_phone VARCHAR(10) NOT NULL DEFAULT '',
        block_host VARCHAR(120) NOT NULL DEFAULT '',
        source_id INT UNSIGNED NOT NULL DEFAULT 0,
        reason VARCHAR(120) NOT NULL DEFAULT '',
        is_test TINYINT NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_cb_name (block_name),
        KEY idx_cb_phone (block_phone),
        KEY idx_cb_host (block_host)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    ctr_ensure_bbb_columns($pdo);
    ctr_migrate_trades($pdo);
}

/** Trade renames (see CTR_TRADE_ALIASES): existing listings are moved to the new slugs. Idempotent. */
function ctr_migrate_trades(PDO $pdo): void {
    foreach (CTR_TRADE_ALIASES as $old => $new) {
        try {
            $pdo->prepare("UPDATE contractor_posts SET trades = TRIM(BOTH ',' FROM REPLACE(CONCAT(',', trades, ','), ?, ?)) WHERE FIND_IN_SET(?, trades) > 0")
                ->execute([',' . $old . ',', ',' . $new . ',', $old]);
        } catch (Throwable $e) {
            error_log('contractors trade migration: ' . get_class($e));
        }
    }
}

/** Older tables get the BBB columns on first call. */
function ctr_ensure_bbb_columns(PDO $pdo): void {
    try {
        $have = array_map('strtolower', $pdo->query('SHOW COLUMNS FROM contractor_posts')->fetchAll(PDO::FETCH_COLUMN) ?: []);
        $add = [
            'bbb_status' => "VARCHAR(10) NOT NULL DEFAULT 'unchecked'",
            'bbb_rating' => 'VARCHAR(4) NULL',
            'bbb_url' => 'VARCHAR(400) NULL',
            'bbb_submitted_url' => 'VARCHAR(400) NULL',
            'bbb_checked_at' => 'DATETIME NULL',
        ];
        foreach ($add as $col => $def) {
            if (!in_array($col, $have, true)) {
                $pdo->exec("ALTER TABLE contractor_posts ADD COLUMN {$col} {$def}");
            }
        }
    } catch (Throwable $e) {
        error_log('contractors bbb columns: ' . get_class($e));
    }
}

/* ---------------- blocklist ---------------- */

/** Normalized business name: lowercase letters and digits only, without legal suffixes and "the". */
function ctr_block_name(string $name): string {
    $n = preg_replace('/^\s*(test:|\[test\])\s*/i', '', $name) ?? $name;
    $n = mb_strtolower($n);
    $n = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $n) ?? $n;
    $n = preg_replace('/\b(llc|l l c|inc|incorporated|co|corp|corporation|ltd|company|the)\b/u', ' ', $n) ?? $n;
    return mb_substr(preg_replace('/[^\p{L}\p{N}]+/u', '', $n) ?? '', 0, 140);
}

function ctr_block_phone(string $phone): string {
    $d = preg_replace('/\D/', '', $phone) ?? '';
    if (strlen($d) === 11 && str_starts_with($d, '1')) {
        $d = substr($d, 1);
    }
    return strlen($d) === 10 ? $d : '';
}

function ctr_block_host(string $url): string {
    $h = ctr_host($url);
    if ($h === '') {
        return '';
    }
    $h = preg_replace('/^www\./', '', $h) ?? $h;
    foreach (CTR_GENERIC_HOSTS as $g) {
        if ($h === $g || str_ends_with($h, '.' . $g)) {
            return '';
        }
    }
    return mb_substr($h, 0, 120);
}

/** Add a blocked business (name + phone + website) to the blocklist. */
function ctr_blocklist_add(PDO $pdo, array $r, string $reason): void {
    $name = ctr_block_name((string)$r['business_name']);
    $phone = ctr_block_phone((string)($r['phone'] ?? ''));
    $host = ctr_block_host((string)($r['website'] ?? ''));
    if ($name === '' && $phone === '' && $host === '') {
        return;
    }
    $pdo->prepare('INSERT INTO contractor_blocklist (block_name, block_phone, block_host, source_id, reason, is_test) VALUES (?,?,?,?,?,?)')
        ->execute([$name, $phone, $host, (int)$r['id'], mb_substr($reason, 0, 120), (int)($r['is_test'] ?? 0)]);
}

/** True when the name, phone or website matches a blocked business. */
function ctr_blocklisted(PDO $pdo, string $businessName, string $phone, string $website): bool {
    $name = ctr_block_name($businessName);
    $ph = ctr_block_phone($phone);
    $host = ctr_block_host($website);
    $st = $pdo->prepare("SELECT COUNT(*) FROM contractor_blocklist WHERE (block_name <> '' AND block_name = ?) OR (block_phone <> '' AND block_phone = ?) OR (block_host <> '' AND block_host = ?)");
    $st->execute([$name, $ph, $host]);
    return (int)$st->fetchColumn() > 0;
}

/* ---------------- BBB ---------------- */

function ctr_is_bbb_host(string $host): bool {
    return $host === 'bbb.org' || str_ends_with($host, '.bbb.org');
}

/** BBB profile link: bbb.org only. Empty input is allowed. */
function ctr_validate_bbb(string $raw): array {
    if (trim($raw) === '') {
        return ['', null];
    }
    $u = ctr_clean_url($raw);
    if ($u === null || !ctr_is_bbb_host(ctr_host($u))) {
        return [null, 'The BBB link must be a web address on bbb.org.'];
    }
    return [$u, null];
}

function ctr_bbb_rating_ok(string $r): bool {
    return in_array($r, CTR_BBB_RATINGS, true);
}

/* ---------------- link validation ---------------- */

/** Normalize to an https URL or return null. Never allows credentials, odd ports, control characters or non-web schemes. */
function ctr_clean_url(string $raw): ?string {
    $u = trim($raw);
    if ($u === '' || strlen($u) > 400 || preg_match('/[\s\x00-\x1F\x7F<>"\'\\\\]/', $u)) {
        return null;
    }
    if (!preg_match('~^[a-z][a-z0-9+.\-]*://~i', $u)) {
        if (preg_match('~^[a-z][a-z0-9+.\-]*:~i', $u) && !preg_match('~^[^/]+:\d+(/|$)~', $u)) {
            return null; // javascript:, data:, mailto: and friends
        }
        $u = 'https://' . ltrim($u, '/');
    }
    $p = parse_url($u);
    if (!is_array($p) || empty($p['host']) || isset($p['user']) || isset($p['pass'])) {
        return null;
    }
    $scheme = strtolower((string)($p['scheme'] ?? ''));
    if (!in_array($scheme, ['http', 'https'], true) || (isset($p['port']) && !in_array((int)$p['port'], [80, 443], true))) {
        return null;
    }
    $host = strtolower(rtrim((string)$p['host'], '.'));
    if (!preg_match('/^[a-z0-9]([a-z0-9\-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9\-]*[a-z0-9])?)+$/', $host)) {
        return null;
    }
    $path = (string)($p['path'] ?? '');
    $out = 'https://' . $host . $path;
    if (isset($p['query']) && $p['query'] !== '') {
        $out .= '?' . $p['query'];
    }
    return strlen($out) <= 400 ? $out : null;
}

function ctr_host(string $url): string {
    return strtolower(rtrim((string)parse_url($url, PHP_URL_HOST), '.'));
}

function ctr_is_yelp_host(string $host): bool {
    return $host === 'yelp.com' || str_ends_with($host, '.yelp.com');
}

function ctr_is_google_host(string $host): bool {
    return $host === 'google.com' || str_ends_with($host, '.google.com')
        || (bool)preg_match('/^maps\.google\.[a-z]{2,3}(\.[a-z]{2})?$/', $host)
        || $host === 'g.page' || $host === 'maps.app.goo.gl';
}

/** Yelp reviews link: yelp.com only. Returns [url|null, error|null]. Empty input is allowed. */
function ctr_validate_yelp(string $raw): array {
    if (trim($raw) === '') {
        return ['', null];
    }
    $u = ctr_clean_url($raw);
    if ($u === null || !ctr_is_yelp_host(ctr_host($u))) {
        return [null, 'The Yelp link must be a web address on yelp.com, such as yelp.com/biz/your-business.'];
    }
    return [$u, null];
}

/** Google reviews / Maps link: google.com, maps.google.*, g.page or maps.app.goo.gl only. */
function ctr_validate_google(string $raw): array {
    if (trim($raw) === '') {
        return ['', null];
    }
    $u = ctr_clean_url($raw);
    if ($u === null || !ctr_is_google_host(ctr_host($u))) {
        return [null, 'The Google link must be a Google Maps or Google reviews address (google.com, maps.google, g.page or maps.app.goo.gl).'];
    }
    return [$u, null];
}

/** The contractor's own website: any web address except link shorteners and blocked hosts. */
function ctr_validate_site(string $raw): array {
    if (trim($raw) === '') {
        return ['', null];
    }
    $u = ctr_clean_url($raw);
    if ($u === null) {
        return [null, 'That website does not look like a web address. Try again, or leave it blank.'];
    }
    $host = ctr_host($u);
    foreach (SUBMIT_BAD_HOSTS as $bad) {
        if ($host === $bad || str_ends_with($host, '.' . $bad)) {
            return [null, 'Please use your own website address, not a link shortener.'];
        }
    }
    return [$u, null];
}

/* ---------------- screening ---------------- */

function ctr_phrase_hit(string $blob, array $phrases): bool {
    $blob = mb_strtolower($blob);
    foreach ($phrases as $p) {
        $re = '/(?<![\p{L}\p{N}])' . preg_quote($p, '/') . '(?![\p{L}\p{N}])/u';
        if (preg_match($re, $blob)) {
            return true;
        }
    }
    return false;
}

/** Prices, rates, discounts and coupons are never listed. Matches are never echoed. */
function ctr_has_price(string $s): bool {
    if (preg_match('/[$€£¢]|\d\s*(?:dollars?|bucks|usd)\b|\b(?:usd|us\$)\b|\d\s*%\s*off|\b(?:per|an)\s+hour\b|\bhourly\b|\/\s*(?:hr|hour)\b/iu', $s)) {
        return true;
    }
    return ctr_phrase_hit($s, ['discount', 'discounts', 'coupon', 'coupons', 'promo', 'promo code', 'special offer', 'limited time', 'cheap', 'cheapest', 'lowest price', 'best price', 'low price', 'free estimate', 'free quote']);
}

/**
 * Reasons to HOLD. Empty list = clean (auto-post). Fails closed: any error means a hold with "screening error".
 * @param array<string,mixed> $p
 */
function ctr_screen(PDO $pdo, array $p): array {
    $why = [];
    try {
        $public = [
            (string)$p['business_name'], (string)$p['contact_name'], (string)$p['description'],
        ];
        $clean = [];
        foreach ($public as $f) {
            $f = preg_replace('/^\s*(test:|\[test\])\s*/i', '', $f) ?? $f;
            $clean[] = preg_replace('/\bFLAG-AUTO-PHOTO-BLOCK\b/i', ' ', $f) ?? $f;
        }
        $blob = implode(' ', $clean);
        // Strict family-friendly guard: every category (vulgar, sexual, hate, unsafe, political) holds the listing.
        foreach (deals_guard_text(['name' => $clean[0], 'owner' => $clean[1], 'description' => $clean[2]]) as $hit) {
            $cat = (string)($hit['category'] ?? '');
            $why[] = [
                'vulgar' => 'vulgar language', 'sexual' => 'sexual language', 'hate' => 'hateful language',
                'political' => 'political content', 'unsafe' => 'unsafe or spam content',
            ][$cat] ?? 'flagged language';
        }
        if (ctr_phrase_hit($blob, NB_INSULT_PHRASES)) {
            $why[] = 'disrespectful language';
        }
        if (ctr_phrase_hit($blob, CTR_UNPROFESSIONAL)) {
            $why[] = 'violent or unprofessional language';
        }
        if (submit_url_count($blob) > 0) {
            $why[] = 'link in text';
        }
        $lower = ' ' . mb_strtolower($blob) . ' ';
        foreach (SUBMIT_BANNED as $w) {
            if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($w, '/') . '(?![\p{L}\p{N}])/u', $lower)) {
                $why[] = 'banned word';
                break;
            }
        }
        if (ctr_has_price($blob)) {
            $why[] = 'price or discount language';
        }
        if (ctr_phrase_hit($blob, CTR_CHAIN_PHRASES)) {
            $why[] = 'possible chain or franchise';
        }
        if (!empty($p['had_contact'])) {
            $why[] = 'contact info in public text';
        }
        if (submit_caps_ratio($clean[0]) > 0.8 || submit_caps_ratio($clean[2]) > 0.6) {
            $why[] = 'all caps';
        }
        if (preg_match('/(.)\1{5,}|[!?]{3,}/u', $blob)) {
            $why[] = 'repeated characters';
        }
        $letters = preg_replace('/[^\p{L}]/u', '', $blob) ?? '';
        $latin = preg_replace('/[^\p{Latin}]/u', '', $letters) ?? '';
        if (mb_strlen($letters) > 20 && mb_strlen($latin) / max(1, mb_strlen($letters)) < 0.7) {
            $why[] = 'mostly non-Latin text';
        }
        if (preg_match('~tricitiescentral~i', $blob . ' ' . (string)($p['website'] ?? ''))) {
            $why[] = 'competitor content';
        }
        if (nb_has_contact((string)$p['business_name'])) {
            $why[] = 'contact info in business name';
        }
        if (!empty($p['bad_links'])) {
            $why[] = 'review link not on Yelp, Google or BBB';
        }
        if (ctr_blocklisted($pdo, (string)$p['business_name'], (string)($p['phone'] ?? ''), (string)($p['website'] ?? ''))) {
            $why[] = 'matches a blocked business';
        }
        $flood = (int)$pdo->query("SELECT COUNT(*) FROM contractor_posts WHERE status = 'published' AND created_at >= (NOW() - INTERVAL 1 DAY)")->fetchColumn();
        if ($flood >= CTR_DAILY_AUTOPUBLISH) {
            $why[] = 'daily auto-publish limit';
        }
        $dup = $pdo->prepare("SELECT id FROM contractor_posts WHERE name_key = ? AND city = ? AND status IN ('published','held') AND created_at >= (NOW() - INTERVAL 180 DAY) LIMIT 1");
        $dup->execute([$p['name_key'], $p['city']]);
        if ($dup->fetchColumn()) {
            $why[] = 'possible duplicate listing';
        }
    } catch (Throwable $e) {
        error_log('contractors screen error: ' . get_class($e));
        return ['screening error'];
    }
    return array_values(array_unique($why));
}

/* ---------------- capitalization / grammar formatting (display only; never used for screening) ---------------- */

const CTR_FMT_ACR = [
    'llc' => 'LLC', 'lp' => 'LP', 'llp' => 'LLP', 'pllc' => 'PLLC', 'pc' => 'PC', 'pa' => 'PA',
    'hvac' => 'HVAC', 'ac' => 'AC', 'usa' => 'USA', 'us' => 'US', 'il' => 'IL',
    'ii' => 'II', 'iii' => 'III', 'iv' => 'IV', 'dba' => 'DBA', 'dj' => 'DJ', 'rv' => 'RV', 'it' => 'IT',
    'seo' => 'SEO', 'led' => 'LED', 'tv' => 'TV', 'bbq' => 'BBQ',
];
const CTR_FMT_DOTTED = ['inc' => 'Inc.', 'incorporated' => 'Inc.', 'co' => 'Co.', 'corp' => 'Corp.', 'ltd' => 'Ltd.'];
const CTR_FMT_APOS = "'\x{2019}";

function ctr_fmt_letters(string $w): string {
    return preg_replace('/[^\p{L}]/u', '', $w) ?? '';
}

function ctr_fmt_cap_first(string $p): string {
    $lower = mb_strtolower($p);
    if (preg_match('/^([^\p{L}]*)(\p{L})(.*)$/us', $lower, $m)) {
        return $m[1] . mb_strtoupper($m[2]) . $m[3];
    }
    return $p;
}

/** Capitalize one piece of a word (between - / & separators). */
function ctr_fmt_piece(string $p): string {
    if ($p === '') {
        return $p;
    }
    $low = mb_strtolower($p);
    $core = rtrim($low, '.');
    if (isset(CTR_FMT_ACR[$core])) {
        return CTR_FMT_ACR[$core] . (str_ends_with($low, '.') && $core !== $low ? '.' : '');
    }
    if (isset(CTR_FMT_DOTTED[$core]) && (str_ends_with($low, '.') || $core === 'inc' || $core === 'incorporated')) {
        return CTR_FMT_DOTTED[$core];
    }
    $L = ctr_fmt_letters($p);
    if ($L === '') {
        return $p;
    }
    if (preg_match('/[' . CTR_FMT_APOS . ']/u', $p)) {
        return ctr_fmt_apostrophe($p);
    }
    $Lu = mb_strtoupper($L);
    $Ll = mb_strtolower($L);
    if (($L === $Ll || $L === $Lu) && mb_strlen($L) >= 4 && mb_substr($Ll, 0, 2) === 'mc' && mb_substr($Ll, 2) !== 's') {
        return 'Mc' . mb_strtoupper(mb_substr($L, 2, 1)) . mb_strtolower(mb_substr($L, 3)) . (str_ends_with($p, '.') ? '.' : '');
    }
    // intentional mixed case (McDonald, iPhone, eBay, ProLine, iFix) -> keep as typed
    $rest = mb_substr($L, 1);
    if ($rest !== mb_strtolower($rest) && $L !== $Lu) {
        return $p;
    }
    if ($L === $Lu && mb_strlen($L) <= 3) {
        return $p; // short unknown acronym
    }
    if ($L === $Ll || $L === $Lu || mb_substr($L, 0, 1) === mb_strtolower(mb_substr($L, 0, 1))) {
        return ctr_fmt_cap_first($p);
    }
    return $p;
}

function ctr_fmt_apostrophe(string $p): string {
    $parts = preg_split('/([' . CTR_FMT_APOS . '])/u', $p, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$p];
    $out = [];
    $n = count($parts);
    foreach ($parts as $i => $seg) {
        if ($seg === "'" || $seg === "\u{2019}") {
            $out[] = $seg;
            continue;
        }
        if ($i > 0 && mb_strlen(ctr_fmt_letters($seg)) === 1 && mb_strlen(ctr_fmt_letters($parts[$i - 2])) > 1) {
            $out[] = mb_strtolower($seg); // rock 'n' roll style
            continue;
        }
        $piece = ctr_fmt_piece($seg);
        if ($i > 0 && mb_strlen(ctr_fmt_letters($seg)) > 1 && ctr_fmt_letters($parts[$i - 2]) !== '') {
            // O'Brien style: letter right after the apostrophe is capitalized
            if (preg_match('/^([^\p{L}]*)(\p{L})(.*)$/us', $piece, $m)) {
                $piece = $m[1] . mb_strtoupper($m[2]) . $m[3];
            }
        }
        $out[] = $piece;
    }
    $res = implode('', $out);
    return preg_replace('/([' . CTR_FMT_APOS . '])S$/u', '$1s', $res) ?? $res; // possessive
}

/** Business name: trim/collapse spaces, fix spacing around punctuation, capitalize each word (acronyms kept). */
function ctr_format_business_name(string $name): string {
    $s = trim(preg_replace('/\s+/u', ' ', $name) ?? $name);
    $s = preg_replace('/\s+([,.;:!?])/u', '$1', $s) ?? $s;
    $s = preg_replace('/,(?=[^\s\d])/u', ', ', $s) ?? $s;
    if (preg_match('/\s&|&\s/', $s)) {
        $s = preg_replace('/\s*&\s*/', ' & ', $s) ?? $s;
    }
    $s = trim(preg_replace('/\s+/u', ' ', $s) ?? $s);
    if ($s === '') {
        return $s;
    }
    $words = explode(' ', $s);
    $res = [];
    $last = count($words) - 1;
    foreach ($words as $wi => $w) {
        $wl = mb_strtolower($w);
        if ($wi > 0 && preg_match('/^[' . CTR_FMT_APOS . ']?\p{L}[' . CTR_FMT_APOS . ']$/u', $w) && mb_strtolower(trim($w, "'\u{2019}")) !== 'i') {
            $res[] = mb_strtolower($w);
            continue;
        }
        if ($w === 'THE') {
            $res[] = 'The';
            continue;
        }
        if ($wl === 'co' && $wi === $last && $wi > 0) {
            $res[] = 'Co.';
            continue;
        }
        if (in_array($wl, ['inc.', 'co.', 'corp.', 'ltd.'], true) || $wl === 'inc' || $wl === 'incorporated') {
            $res[] = CTR_FMT_DOTTED[rtrim($wl, '.')];
            continue;
        }
        if ($wl === 'a/c') {
            $res[] = 'A/C';
            continue;
        }
        $L = ctr_fmt_letters($w);
        $Lu = mb_strtoupper($L);
        $rest = mb_substr($L, 1);
        $mixed = $L !== '' && $rest !== mb_strtolower($rest) && $L !== $Lu;
        $pieces = preg_split('/([\-\/&])/u', $w, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$w];
        $out = [];
        foreach ($pieces as $pc) {
            if ($pc === '-' || $pc === '/' || $pc === '&') {
                $out[] = $pc;
            } elseif ($mixed && !isset(CTR_FMT_ACR[rtrim(mb_strtolower($pc), '.')])) {
                $out[] = $pc;
            } else {
                $out[] = ctr_fmt_piece($pc);
            }
        }
        $res[] = implode('', $out);
    }
    return implode(' ', $res);
}

const CTR_FMT_NO_CAP_AFTER = ['vs', 'e.g', 'i.e', 'etc', 'a.m', 'p.m'];
const CTR_FMT_ABBR = ['st', 'mr', 'mrs', 'ms', 'dr', 'inc', 'co', 'corp', 'ltd', 'vs', 'jr', 'sr', 'no', 'ave', 'rd', 'etc', 'mt', 'ft'];

function ctr_fmt_word_before(string $s, int $dot): string {
    $j = $dot;
    while ($j > 0) {
        $ch = mb_substr($s, $j - 1, 1);
        if (preg_match('/^\p{L}$/u', $ch) || $ch === '.') {
            $j--;
        } else {
            break;
        }
    }
    return mb_strtolower(mb_substr($s, $j, $dot - $j));
}

/** Description: spacing, sentence capitalization, pronoun I, trailing period for prose (lists left alone). */
function ctr_format_description(string $text): string {
    $s = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    if ($s === '') {
        return $s;
    }
    $s = preg_replace('/\s+([,.;:!?])/u', '$1', $s) ?? $s;
    $s = preg_replace('/([,;:!?])(?=\p{L})/u', '$1 ', $s) ?? $s;
    $tld = '(?:com|net|org|biz|info|us|io|co)';
    $s = preg_replace_callback('/(?<![\d.])\.(?=\p{Lu})/u', function (array $m) use ($s, $tld): string {
        $i = mb_strlen(substr($s, 0, $m[0][1]));
        $w = ctr_fmt_word_before($s, $i);
        $rest = mb_substr($s, $i + 1);
        if (str_contains($w, '.') || $w === 'www' || preg_match('/^[\p{L}\p{N}-]+\.' . $tld . '\b/iu', $rest)) {
            return '.';
        }
        return '. ';
    }, $s, -1, $cnt, PREG_OFFSET_CAPTURE) ?? $s;
    $s = preg_replace_callback('/(?<![\d.])\.(?=\p{Ll})/u', function (array $m) use ($s, $tld): string {
        $i = mb_strlen(substr($s, 0, $m[0][1]));
        $w = ctr_fmt_word_before($s, $i);
        $rest = mb_substr($s, $i + 1);
        if (str_contains($w, '.') || preg_match('/^[\p{L}\p{N}-]+\.' . $tld . '\b/iu', $rest) || preg_match('/^(?:com|net|org|biz|info|io)\b/iu', $rest)) {
            return '.';
        }
        if (mb_strlen($w) >= 4 && !in_array($w, CTR_FMT_ABBR, true)) {
            return '. ';
        }
        return '.';
    }, $s, -1, $cnt, PREG_OFFSET_CAPTURE) ?? $s;
    // pronoun I
    $s = preg_replace('/(?<![\w\'\x{2019}@.])i(?![\w@])/u', 'I', $s) ?? $s;
    $s = preg_replace_callback('/(?<![\w\'\x{2019}@.])i([' . CTR_FMT_APOS . '](?:m|ve|ll|d))(?!\w)/u', fn(array $m): string => 'I' . $m[1], $s) ?? $s;
    // sentence starts
    $chars = preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $n = count($chars);
    $k = 0;
    while ($k < $n && !preg_match('/^\p{L}$/u', $chars[$k])) {
        if (preg_match('/^\p{N}$/u', $chars[$k])) {
            $k = $n;
            break;
        }
        $k++;
    }
    if ($k < $n) {
        $chars[$k] = mb_strtoupper($chars[$k]);
    }
    for ($i = 0; $i < $n - 1; $i++) {
        if (in_array($chars[$i], ['.', '!', '?'], true) && $i + 1 < $n && $chars[$i + 1] === ' ') {
            $j = $i + 1;
            while ($j < $n && $chars[$j] === ' ') {
                $j++;
            }
            if ($j < $n && preg_match('/^\p{Ll}$/u', $chars[$j])) {
                if ($chars[$i] === '.' && in_array(ctr_fmt_word_before($s, $i), CTR_FMT_NO_CAP_AFTER, true)) {
                    continue;
                }
                $chars[$j] = mb_strtoupper($chars[$j]);
            }
        }
    }
    $s = implode('', $chars);
    // trailing period for prose; comma-separated lists are left alone
    if ($s !== '' && !in_array(mb_substr($s, -1), ['.', '!', '?', ':', ',', ';'], true) && preg_match('/[\p{L}\p{N})]$/u', $s)) {
        $endsSentence = (bool)preg_match('/[.!?]["\x{201D}\')\]]?\s/u', $s);
        $commas = substr_count($s, ',');
        $isList = $commas >= 2 && !$endsSentence;
        $words = count(preg_split('/\s+/u', $s) ?: []);
        if (!$isList && ($words >= 4 || $endsSentence)) {
            $s .= '.';
        }
    }
    return $s;
}

/* ---------------- public rows + feed ---------------- */

function ctr_trade_list(string $csv): array {
    $out = [];
    foreach (explode(',', $csv) as $t) {
        $t = trim($t);
        if ($t !== '' && isset(CTR_TRADES[$t]) && !in_array($t, $out, true)) {
            $out[] = $t;
        }
    }
    return $out;
}

/** BBB badge data only for status "good" with a valid rating and a bbb.org profile link; otherwise null (nothing shown). */
function ctr_public_bbb(array $r): ?array {
    $url = (string)($r['bbb_url'] ?? '');
    $rating = (string)($r['bbb_rating'] ?? '');
    if ((string)($r['bbb_status'] ?? '') !== 'good' || $url === '' || !ctr_is_bbb_host(ctr_host($url)) || !ctr_bbb_rating_ok($rating)) {
        return null;
    }
    return ['rating' => $rating, 'url' => $url];
}

function ctr_public_row(array $r): array {
    $show = (int)$r['show_contact'] === 1;
    $yelp = (string)($r['yelp_url'] ?? '');
    $google = (string)($r['google_url'] ?? '');
    return [
        'id' => (int)$r['id'],
        'name' => ctr_format_business_name(nb_strip_contacts((string)$r['business_name'])),
        'city' => (string)$r['city'],
        'trades' => ctr_trade_list((string)$r['trades']),
        'description' => ctr_format_description(nb_strip_contacts((string)$r['description'])),
        'year' => (int)$r['year_established'],
        'licensed' => (int)$r['licensed'] === 1,
        'phone' => $show ? (string)($r['phone'] ?? '') : '',
        'website' => $show ? (string)($r['website'] ?? '') : '',
        'yelp' => ($yelp !== '' && ctr_is_yelp_host(ctr_host($yelp))) ? $yelp : '',
        'google' => ($google !== '' && ctr_is_google_host(ctr_host($google))) ? $google : '',
        'bbb' => ctr_public_bbb($r),
        'posted' => substr((string)$r['created_at'], 0, 10),
    ];
}

function ctr_live_rows(PDO $pdo): array {
    $st = $pdo->query("SELECT * FROM contractor_posts WHERE status = 'published' AND bbb_status <> 'blocked' ORDER BY business_name ASC LIMIT 600");
    return array_map('ctr_public_row', $st->fetchAll(PDO::FETCH_ASSOC));
}

function ctr_json_path(): string {
    return nb_site_base() . '/data/contractors.json';
}

function ctr_write_json(PDO $pdo): int {
    $rows = ctr_live_rows($pdo);
    $payload = json_encode(['updated' => poll_now()->format(DATE_ATOM), 'items' => $rows],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
    $path = ctr_json_path();
    if (!is_dir(dirname($path))) {
        @mkdir(dirname($path), 0755, true);
    }
    $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (file_put_contents($tmp, (string)$payload, LOCK_EX) === false || !rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('could not write contractors.json');
    }
    @chmod($path, 0644);
    return count($rows);
}
