<?php
/**
 * Shop Local (private preview, Paul pt1202u): shared helpers for the free independent-shop directory.
 * Mirrors Local Contractors (contractors-lib.php) but uses its OWN tables (shop_posts) and its own private logo folder,
 * so nothing here reads or writes contractor or restaurant data. Contractor helpers are reused read-only
 * (URL cleaning, phrase screening); ctr_init_schema() / ctr_write_json() are never called from here.
 *
 * Auto-publish (pt1203u): a listing publishes at once only if it is clean AND confirmed. Paul approves held ones with
 * `fox-valley-digest/shops.py list`, then `approve ID` / `remove ID`, then `shops.py build` re-bakes the page.
 * Privacy: owner/contact name and email are private and never shown. Sends no email.
 */
declare(strict_types=1);
require_once __DIR__ . '/contractors-lib.php';

// Paul, Dec 9, 2026 4:01 PM (pt1203u): clean listings that are also confirmed (street address in the three towns + a
// website / public listing that resolves) publish automatically. Anything flagged, or not confirmed, is HELD for Paul.
const SHOP_AUTOPUBLISH = true;
const SHOP_NTFY = true;           // Paul (Dec 9, 2026): phone push for every new Shop Local submission (posted or held)
const SHOP_DAILY_AUTOPUBLISH = 20; // same daily cap as Local Contractors
const SHOP_PAGE_SLUG = 'shop-local'; // public page (launched Dec 9, 2026, Paul pt1213u); live-shops.json is written beside it
const SHOP_TOWN_ZIPS = ['batavia' => ['60510'], 'geneva' => ['60134'], 'st-charles' => ['60174', '60175']];
const SHOP_CITIES = ['batavia' => 'Batavia', 'geneva' => 'Geneva', 'st-charles' => 'St. Charles'];
const SHOP_CATEGORIES = [
    'boutiques-clothing' => 'Boutiques & Clothing',
    'gifts-specialty' => 'Gifts & Specialty',
    'antiques-resale' => 'Antiques & Resale',
    'home-decor-furniture' => 'Home Decor & Furniture',
    'books-music-games' => 'Books, Music & Games',
    'art-crafts' => 'Art & Crafts',
    'florists-garden' => 'Florists & Garden',
    'specialty-food-wine' => 'Specialty Food & Wine',
    'jewelry' => 'Jewelry',
    'pets' => 'Pets',
    'sporting-goods-bikes' => 'Sporting Goods & Bikes',
    'toys-baby' => 'Toys & Baby',
    'health-beauty' => 'Health & Beauty',
    'hardware' => 'Hardware',
    'other' => 'Other Shops',
];
const SHOP_DESC_MIN = 20;
const SHOP_DESC_MAX = 300;
const SHOP_HOURS_MAX = 160;
const SHOP_ADDR_MAX = 140;
const SHOP_LOGO_MAX = 2097152; // 2 MB
const SHOP_ZIPS = ['60510', '60134', '60174', '60175'];

/** National chains and franchises (independent shops only). Any hit holds the listing. */
const SHOP_CHAIN_PHRASES = [
    'walmart', 'kohl\'s', 'kohls', 'tj maxx', 'tjmaxx', 'marshalls', 'homegoods', 'home goods', 'ross dress',
    'old navy', 'macy\'s', 'jcpenney', 'nordstrom', 'barnes & noble', 'barnes and noble', 'michaels', 'hobby lobby',
    'joann', 'petsmart', 'petco', 'dick\'s sporting', 'ulta', 'sephora', 'bath & body works', 'bath and body works',
    'apricot lane', 'lowe\'s', 'home depot', 'menards', 'ace hardware', 'walgreens', 'cvs', 'goodwill', 'kay jewelers',
    'zales', 'pandora', 'franchise', 'franchisee', 'nationwide', 'national chain', 'corporate office', 'locations across',
];

/** Seeded directory shops (name_key|city) so a shop already on the page is held as a possible duplicate. Regenerate from data/shop_local_seed.json. */
const SHOP_SEED_KEYS = [
    '63rd street apothecary|batavia',
    'a rooted home of fox valley|batavia',
    'alt take two|batavia',
    'batavia hardwoods|batavia',
    'bird is the word|batavia',
    'boj e bikes|batavia',
    'cinco de mayo market|batavia',
    'desmond brown|batavia',
    'farmdog flowers|batavia',
    'gifts amor shop|batavia',
    'grognard games|batavia',
    'k hollis jewelers|batavia',
    'kiss the sky|batavia',
    'komal s passion leather|batavia',
    'prairie path cycles batavia|batavia',
    'red hive market|batavia',
    'rosewood farm|batavia',
    'special occasions on the avenue|batavia',
    'toys n hobbies 4 all|batavia',
    'urban apothecary|batavia',
    'warehouse 55 batavia|batavia',
    'wilson street mercantile|batavia',
    'windmill market spirits|batavia',
    '123 on third|geneva',
    'always in style|geneva',
    'anastazia treasures for the home|geneva',
    'artemisia|geneva',
    'audyn boutique|geneva',
    'bare moxie|geneva',
    'bb interiors|geneva',
    'bee coco candle|geneva',
    'the berry house|geneva',
    'black sheep threads shreds|geneva',
    'c w market and provisions|geneva',
    'cali chance|geneva',
    'cocoon|geneva',
    'the collector s kid|geneva',
    'country naturals|geneva',
    'country village meats|geneva',
    'creative sewing quilting|geneva',
    'the crystal bride|geneva',
    'denise s adornments|geneva',
    'edie boutique|geneva',
    'evernia|geneva',
    'farmstead home|geneva',
    'flair on 3rd|geneva',
    'the gift box scandinavian imports|geneva',
    'grow geneva|geneva',
    'halsa the aromatherapy shop|geneva',
    'house of 423|geneva',
    'image awards engraving creative keepsakes inc|geneva',
    'inluro|geneva',
    'isaac s upholstery furniture solutions|geneva',
    'jade clothing accessories|geneva',
    'jayne|geneva',
    'the kate at 318|geneva',
    'kernel s gourmet popcorn more|geneva',
    'little barn baby|geneva',
    'little red barn door|geneva',
    'the little traveler|geneva',
    'liz kate boutique|geneva',
    'margaret matson fine jewelry|geneva',
    'midwest nice|geneva',
    'mill race cyclery|geneva',
    'motto|geneva',
    'odalisque beauty apothecary|geneva',
    'the olive mill|geneva',
    'parla|geneva',
    'proud fox frame shop and gallery|geneva',
    'savway fine wines spirits|geneva',
    'scout gem|geneva',
    'sg shop scentimental garden|geneva',
    'shine over shade|geneva',
    'shoppes at 127|geneva',
    'state street jewelers|geneva',
    'steep n clay|geneva',
    'stitch switch|geneva',
    'stringworks violin shop|geneva',
    'sweetness clothing|geneva',
    'swish avenue|geneva',
    'two bostons|geneva',
    'urban artisan|geneva',
    'wild roots|geneva',
    'the winding deerpath|geneva',
    'windy acres farm|geneva',
    'becky s bouquets|st-charles',
    'the bike rack|st-charles',
    'blue willow mercantile|st-charles',
    'boutique baby|st-charles',
    'broken brix homebrew shop|st-charles',
    'campbell creations|st-charles',
    'chipko market|st-charles',
    'circa vintage gallery|st-charles',
    'cm florals|st-charles',
    'curious fox gift shop|st-charles',
    'the diamondaire|st-charles',
    'dick pond athletics|st-charles',
    'directions in clothing|st-charles',
    'double take consignment|st-charles',
    'gait and main|st-charles',
    'gindo s spice of life|st-charles',
    'golden valley jewelers|st-charles',
    'graham crackers comics|st-charles',
    'heinz brothers greenhouse garden center|st-charles',
    'hoarders trading post|st-charles',
    'industrial treasures|st-charles',
    'magpie gemstones|st-charles',
    'makoma house|st-charles',
    'mion artisan soap co|st-charles',
    'mr marco s jewelers|st-charles',
    'paragon flowers eclectic garden|st-charles',
    'the pep line|st-charles',
    'prairie leather co|st-charles',
    'the rotation sneaker den|st-charles',
    'sammy s bike shop|st-charles',
    'sg too consignments|st-charles',
    'town house books|st-charles',
    'trend relic|st-charles',
    'the twisted gypsy|st-charles',
    'two bostons|st-charles',
];

function shop_init_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS shop_posts (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        shop_name VARCHAR(120) NOT NULL,
        name_key VARCHAR(140) NOT NULL,
        city VARCHAR(16) NOT NULL,
        category VARCHAR(40) NOT NULL,
        address VARCHAR(160) NOT NULL,
        phone VARCHAR(20) NULL,
        website VARCHAR(400) NULL,
        facebook_url VARCHAR(400) NULL,
        instagram_url VARCHAR(400) NULL,
        description VARCHAR(400) NOT NULL,
        hours VARCHAR(200) NULL,
        contact_name VARCHAR(80) NOT NULL,
        email VARCHAR(254) NOT NULL,
        owner_confirmed TINYINT NOT NULL DEFAULT 0,
        logo_ref VARCHAR(32) NULL,
        logo_type VARCHAR(8) NULL,
        ip_hash CHAR(64) NOT NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'held',
        hold_reason VARCHAR(255) NULL,
        report_count INT UNSIGNED NOT NULL DEFAULT 0,
        is_test TINYINT NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_shop_status (status, city, created_at),
        KEY idx_shop_name (name_key, city),
        KEY idx_shop_ip (ip_hash, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/* ---------------- logos (private until Paul approves; shops.py copies approved logos into the page) ---------------- */

function shop_logo_dir(): string {
    $doc = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    $candidates = [];
    if ($doc !== '') {
        $candidates[] = dirname($doc) . '/fvdd-shop-logos';
    }
    $candidates[] = sys_get_temp_dir() . '/fvdd-shop-logos';
    foreach ($candidates as $dir) {
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        if (is_dir($dir) && is_writable($dir)) {
            $ht = $dir . '/.htaccess';
            if (!is_file($ht)) {
                @file_put_contents($ht, "Require all denied\nDeny from all\nOptions -Indexes -ExecCGI\n");
            }
            return $dir;
        }
    }
    throw new RuntimeException('no logo dir');
}

function shop_logo_path(string $ref, string $type): string {
    $ext = ['png' => 'png', 'jpg' => 'jpg', 'webp' => 'webp'][$type] ?? 'bin';
    if (!preg_match('/^[a-f0-9]{16}$/', $ref)) {
        throw new RuntimeException('bad logo ref');
    }
    return shop_logo_dir() . '/' . $ref . '.' . $ext;
}

/** @return array{0:string,1:string}|null [ref, type] or null when no file was sent. Throws RuntimeException with a reader-safe message. */
function shop_store_logo(?array $file): ?array {
    if ($file === null) {
        return null;
    }
    $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err === UPLOAD_ERR_NO_FILE || ($err === UPLOAD_ERR_OK && (int)($file['size'] ?? 0) === 0)) {
        return null;
    }
    $msg = 'Please upload a logo or photo under 2 MB, as a JPG, PNG, or WebP file.';
    if ($err !== UPLOAD_ERR_OK || (int)($file['size'] ?? 0) > SHOP_LOGO_MAX || !is_uploaded_file((string)($file['tmp_name'] ?? ''))) {
        throw new RuntimeException($msg);
    }
    $tmp = (string)$file['tmp_name'];
    $info = @getimagesize($tmp);
    $type = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_WEBP => 'webp'][$info[2] ?? 0] ?? null;
    if ($type === null || (int)($info[0] ?? 0) < 64 || (int)($info[1] ?? 0) < 64) {
        throw new RuntimeException($msg);
    }
    $ref = bin2hex(random_bytes(8));
    $dest = shop_logo_path($ref, $type);
    if (!@move_uploaded_file($tmp, $dest)) {
        throw new RuntimeException('The logo could not be saved just now. Please try again shortly.');
    }
    @chmod($dest, 0640);
    return [$ref, $type];
}

function shop_delete_logo(?string $ref, ?string $type): void {
    if (!$ref || !$type) {
        return;
    }
    try {
        $p = shop_logo_path($ref, $type);
        if (is_file($p)) {
            @unlink($p);
        }
    } catch (Throwable $e) {
    }
}

/* ---------------- validation ---------------- */

/** Facebook / Instagram profile links only. @return array{0:string|null,1:string|null} */
function shop_validate_social(string $raw, string $kind): array {
    if (trim($raw) === '') {
        return ['', null];
    }
    $u = ctr_clean_url($raw);
    $host = $u === null ? '' : ctr_host($u);
    $ok = $kind === 'facebook'
        ? in_array($host, ['facebook.com', 'www.facebook.com', 'm.facebook.com', 'fb.com'], true)
        : in_array($host, ['instagram.com', 'www.instagram.com'], true);
    if ($u === null || !$ok) {
        return [null, $kind === 'facebook' ? 'Please enter a facebook.com link, or leave it blank.' : 'Please enter an instagram.com link, or leave it blank.'];
    }
    return [$u, null];
}

/* ---------------- screening (same strict family-friendly checks as Local Contractors) ---------------- */

/** Reasons a human should look closer. Fails closed. In preview everything is held anyway; reasons help Paul review. */
function shop_screen(PDO $pdo, array $p): array {
    $why = [];
    try {
        $clean = [];
        foreach ([(string)$p['shop_name'], (string)$p['description'], (string)$p['hours']] as $f) {
            $clean[] = preg_replace('/^\s*(test:|\[test\])\s*/i', '', $f) ?? $f;
        }
        $blob = implode(' ', $clean);
        foreach (deals_guard_text(['name' => $clean[0], 'description' => $clean[1], 'hours' => $clean[2]]) as $hit) {
            $cat = (string)($hit['category'] ?? '');
            $why[] = [
                'vulgar' => 'vulgar language', 'sexual' => 'sexual language', 'hate' => 'hateful language',
                'political' => 'political content', 'unsafe' => 'unsafe or spam content',
            ][$cat] ?? 'flagged language';
        }
        if (ctr_phrase_hit($blob, NB_INSULT_PHRASES)) $why[] = 'disrespectful language';
        if (ctr_phrase_hit($blob, CTR_UNPROFESSIONAL)) $why[] = 'violent or unprofessional language';
        if (submit_url_count($blob) > 0) $why[] = 'link in text';
        $lower = ' ' . mb_strtolower($blob) . ' ';
        foreach (SUBMIT_BANNED as $w) {
            if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($w, '/') . '(?![\p{L}\p{N}])/u', $lower)) {
                $why[] = 'banned word';
                break;
            }
        }
        if (ctr_phrase_hit($clean[0] . ' ' . $clean[1], SHOP_CHAIN_PHRASES)) $why[] = 'possible chain or franchise';
        if (!empty($p['had_contact'])) $why[] = 'contact info in public text';
        if (submit_caps_ratio($clean[0]) > 0.8 || submit_caps_ratio($clean[1]) > 0.6) $why[] = 'all caps';
        if (preg_match('/(.)\1{5,}|[!?]{3,}/u', $blob)) $why[] = 'repeated characters';
        if (preg_match('~tricitiescentral~i', $blob . ' ' . (string)($p['website'] ?? ''))) $why[] = 'competitor content';
        if (!preg_match('/\b(' . implode('|', SHOP_ZIPS) . ')\b/', (string)$p['address'])) $why[] = 'no local ZIP in address (check town)';
        $dup = $pdo->prepare("SELECT id FROM shop_posts WHERE name_key = ? AND city = ? AND status IN ('published','held') AND created_at >= (NOW() - INTERVAL 180 DAY) LIMIT 1");
        $dup->execute([$p['name_key'], $p['city']]);
        if ($dup->fetchColumn()) $why[] = 'possible duplicate listing';
        $seedKey = submit_title_key((string)$p['shop_name']) . '|' . (string)$p['city'];
        if (in_array($seedKey, SHOP_SEED_KEYS, true)) $why[] = 'possible duplicate of a shop already in the directory';
    } catch (Throwable $e) {
        error_log('shops screen error: ' . get_class($e));
        return ['screening error'];
    }
    return array_values(array_unique($why));
}

/* ---------------- rows ---------------- */

function shop_public_row(array $r): array {
    return [
        'id' => (int)$r['id'],
        'name' => nb_strip_contacts((string)$r['shop_name']),
        'city' => (string)$r['city'],
        'category' => isset(SHOP_CATEGORIES[(string)$r['category']]) ? (string)$r['category'] : 'other',
        'address' => (string)$r['address'],
        'phone' => (string)($r['phone'] ?? ''),
        'website' => (string)($r['website'] ?? ''),
        'facebook' => (string)($r['facebook_url'] ?? ''),
        'instagram' => (string)($r['instagram_url'] ?? ''),
        'description' => nb_strip_contacts((string)$r['description']),
        'hours' => (string)($r['hours'] ?? ''),
        'has_logo' => !empty($r['logo_ref']),
        'posted' => substr((string)$r['created_at'], 0, 10),
    ];
}

/* ---------------- confirmation (Paul, Dec 9, 2026: "Do not add any shops that cannot be confirmed") ---------------- */

/** Street address with a house number (incl. grid addresses like 37W446) and a ZIP that matches the chosen town. */
function shop_address_confirmed(string $address, string $city): array {
    $why = [];
    $hasNumber = (bool)preg_match('/^\s*\d+[NSEW]?\d*\b/i', $address) || (bool)preg_match('/\b\d+[NSEW]\d+\b/i', $address);
    if (!$hasNumber) {
        $why[] = 'no street number in address';
    }
    $zips = [];
    if (preg_match_all('/\b(6\d{4})\b/', $address, $m)) {
        $zips = $m[1];
    }
    $townZips = SHOP_TOWN_ZIPS[$city] ?? [];
    $labels = SHOP_CITIES;
    $mentionsTown = stripos($address, $labels[$city] ?? '___') !== false || ($city === 'st-charles' && stripos($address, 'saint charles') !== false);
    if ($zips) {
        if (!array_intersect($zips, $townZips)) {
            $why[] = 'ZIP in address is not in the chosen town';
        }
    } elseif (!$mentionsTown) {
        $why[] = 'address has no local ZIP or town name';
    }
    foreach ($labels as $k => $label) {
        if ($k !== $city && stripos($address, $label) !== false) {
            // e.g. town Geneva but address says Batavia
            $why[] = 'address names a different town';
            break;
        }
    }
    return $why;
}

/** True when the host resolves only to public IPs (SSRF guard). */
function shop_host_is_public(string $host): bool {
    if ($host === '' || preg_match('/^\d+\.\d+\.\d+\.\d+$/', $host) || str_contains($host, ':')) {
        return false;
    }
    $ips = @gethostbynamel($host) ?: [];
    if (!$ips) {
        return false;
    }
    foreach ($ips as $ip) {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }
    }
    return true;
}

/**
 * Does a website or public listing (Facebook / Instagram page) resolve? Returns [ok, note].
 * 2xx/3xx = resolves. 401/403/429/999 = the site answered but blocks automated checks (still a live site).
 * 404/410/5xx/timeouts = does not resolve -> held for Paul.
 */
function shop_url_resolves(string $url): array {
    $url = trim($url);
    if ($url === '' || !preg_match('~^https?://~i', $url)) {
        return [false, 'no link'];
    }
    $host = (string)(parse_url($url, PHP_URL_HOST) ?: '');
    if (!shop_host_is_public($host)) {
        return [false, 'link host does not resolve'];
    }
    if (!function_exists('curl_init')) {
        return [false, 'link check unavailable'];
    }
    $code = 0;
    $body = '';

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_NOBODY => false,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 9,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/122 Safari/537.36',
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ]);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $body = is_string($resp) ? mb_strcut($resp, 0, 200000) : '';
        if ($code >= 200 && $code < 400) {
            // A live domain that now serves gambling/adult spam does not confirm the shop (e.g. hijacked shop domains).
            if (preg_match('/\b(casino|slot gacor|gacor|togel|toto macau|sportsbook|porn|xxx|escort)\b/i', $body)) {
                return [false, 'page is gambling/adult spam'];
            }
            return [true, 'HTTP ' . $code];
        }
        if (in_array($code, [401, 403, 429, 999], true)) {
            return [true, 'HTTP ' . $code . ' (site blocks automated checks)'];
        }
    return [false, $code ? 'HTTP ' . $code : 'no response'];
}

/** Confirmed = real street address in the chosen town AND at least one website/social listing that resolves. */
function shop_confirm(array $p): array {
    $why = shop_address_confirmed((string)$p['address'], (string)$p['city']);
    $links = array_filter([(string)($p['website'] ?? ''), (string)($p['facebook'] ?? ''), (string)($p['instagram'] ?? '')]);
    if (!$links) {
        $why[] = 'no website or public listing link to confirm the shop';
        return $why;
    }
    $notes = [];
    foreach ($links as $u) {
        [$ok, $note] = shop_url_resolves($u);
        if ($ok) {
            return $why;
        }
        $notes[] = (string)(parse_url($u, PHP_URL_HOST) ?: 'link') . ' ' . $note;
    }
    $why[] = 'website/listing did not resolve (' . implode('; ', $notes) . ')';
    return $why;
}

/* ---------------- published feed (like data/contractors.json, written beside the Shop Local page) ---------------- */

function shop_feed_path(): string {
    return nb_site_base() . '/' . SHOP_PAGE_SLUG . '/live-shops.json';
}

function shop_write_feed(PDO $pdo): int {
    $rows = $pdo->query("SELECT * FROM shop_posts WHERE status = 'published' ORDER BY shop_name ASC LIMIT 1000")->fetchAll(PDO::FETCH_ASSOC);
    $items = [];
    foreach ($rows as $r) {
        $it = shop_public_row($r);
        if (!empty($r['logo_ref'])) {
            $it['logo'] = '/api/shops-logo.php?id=' . (int)$r['id'];
        }
        $it['id'] = 'u-' . (int)$r['id'];
        $items[] = $it;
    }
    $payload = json_encode(['updated' => poll_now()->format(DATE_ATOM), 'items' => $items],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
    $path = shop_feed_path();
    if (!is_dir(dirname($path))) {
        throw new RuntimeException('shop page folder missing');
    }
    $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (file_put_contents($tmp, (string)$payload, LOCK_EX) === false || !rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('could not write live-shops.json');
    }
    @chmod($path, 0644);
    return count($items);
}
