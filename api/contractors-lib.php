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
    'handyman' => 'Handyman',
    'electrical' => 'Electrical',
    'plumbing' => 'Plumbing',
    'hvac' => 'HVAC',
    'roofing' => 'Roofing',
    'landscaping-snow' => 'Landscaping & Snow',
    'painting' => 'Painting',
    'carpentry' => 'Carpentry',
    'remodeling' => 'Remodeling',
    'concrete-masonry' => 'Concrete & Masonry',
    'flooring' => 'Flooring',
    'cleaning' => 'Cleaning',
    'other' => 'Other',
];
const CTR_MAX_TRADES = 4;
const CTR_DESC_MIN = 20;
const CTR_DESC_MAX = 500;
const CTR_YEAR_MIN = 1900;
const CTR_DAILY_AUTOPUBLISH = 20;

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
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_ctr_status (status, city, created_at),
        KEY idx_ctr_name (name_key, city),
        KEY idx_ctr_ip (ip_hash, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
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
            $why[] = 'review link not on Yelp or Google';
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

function ctr_public_row(array $r): array {
    $show = (int)$r['show_contact'] === 1;
    $yelp = (string)($r['yelp_url'] ?? '');
    $google = (string)($r['google_url'] ?? '');
    return [
        'id' => (int)$r['id'],
        'name' => nb_strip_contacts((string)$r['business_name']),
        'city' => (string)$r['city'],
        'trades' => ctr_trade_list((string)$r['trades']),
        'description' => nb_strip_contacts((string)$r['description']),
        'year' => (int)$r['year_established'],
        'licensed' => (int)$r['licensed'] === 1,
        'phone' => $show ? (string)($r['phone'] ?? '') : '',
        'website' => $show ? (string)($r['website'] ?? '') : '',
        'yelp' => ($yelp !== '' && ctr_is_yelp_host(ctr_host($yelp))) ? $yelp : '',
        'google' => ($google !== '' && ctr_is_google_host(ctr_host($google))) ? $google : '',
        'posted' => substr((string)$r['created_at'], 0, 10),
    ];
}

function ctr_live_rows(PDO $pdo): array {
    $st = $pdo->query("SELECT * FROM contractor_posts WHERE status = 'published' ORDER BY business_name ASC LIMIT 600");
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
