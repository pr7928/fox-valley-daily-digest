<?php
/**
 * Shared helpers for For Sale listings and garage sales.
 * Uses the poll database and config (outside public_html). Sends no email.
 *
 * Hold policy (consistent with Jobs / Real Estate):
 *   Clean item-only listings with no photos and no street address auto-publish.
 *   Photos, garage-sale addresses, prohibited-item language, spam, or a failed
 *   geocode are held for review. Exact home addresses are never published
 *   unless the seller opts in via the garage-sale toggle.
 */
declare(strict_types=1);
require_once __DIR__ . '/submit-lib.php';
require_once __DIR__ . '/photo-lib.php';

const FS_CITIES = [
    'batavia' => 'Batavia',
    'geneva' => 'Geneva',
    'st-charles' => 'St. Charles',
];
const FS_CATEGORIES = [
    'furniture' => 'Furniture',
    'electronics' => 'Electronics',
    'clothing-shoes' => 'Clothing & Shoes',
    'kids-baby' => 'Kids & Baby',
    'toys-games' => 'Toys & Games',
    'tools-garden' => 'Tools & Garden',
    'sports-outdoors' => 'Sports & Outdoors',
    'home-kitchen' => 'Home & Kitchen',
    'vehicles-parts' => 'Vehicles & Parts',
    'collectibles-antiques' => 'Collectibles & Antiques',
    'free-stuff' => 'Free Stuff',
    'other' => 'Other',
];
const FS_DESC_MAX = 400;
const FS_EXPIRE_DAYS = 30;
const FS_DAILY_AUTOPUBLISH = 25;
const FS_MAX_PHOTOS = 3;
const FS_PHOTO_MAX_BYTES = 8388608; // 8 MB
const FS_PHOTO_MIN_EDGE = 400;
const FS_LOCAL_ZIPS = ['60510', '60134', '60174', '60175'];
const FS_BOUNDS = [41.80, -88.42, 41.99, -88.20]; // south, west, north, east
const FS_TOWN_CENTERS = [
    'batavia' => [41.8500, -88.3126],
    'geneva' => [41.8875, -88.3054],
    'st-charles' => [41.9139, -88.3087],
];
const FS_GEO_UA = 'FoxValleyDailyDigest/1.0 (https://foxvalleydailydigest.com/for-sale/; garage-sale map geocoding)';
const FS_TERMS_EFFECTIVE = '2026-12-03';
const FS_TERMS_AGREE_ERROR = 'Please confirm you have read and agree to the For Sale Terms, and that you understand Fox Valley Daily Digest is not responsible for any item, sale, or its outcome.';
const FS_CITY_ALIASES = [
    'batavia' => ['batavia'],
    'geneva' => ['geneva'],
    'st-charles' => ['st charles', 'saint charles', 'stcharles', 'st. charles'],
];

function forsale_init_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS forsale_posts (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(140) NOT NULL,
        title_key VARCHAR(140) NOT NULL,
        category VARCHAR(32) NOT NULL,
        city VARCHAR(16) NOT NULL,
        price_label VARCHAR(40) NOT NULL,
        price_cents INT NULL,
        description VARCHAR(500) NOT NULL,
        garage_sale TINYINT(1) NOT NULL DEFAULT 0,
        address VARCHAR(200) NULL,
        sale_start DATE NULL,
        sale_end DATE NULL,
        sale_hours VARCHAR(80) NULL,
        lat DECIMAL(9,6) NULL,
        lng DECIMAL(9,6) NULL,
        geocode_status VARCHAR(20) NULL,
        photos TEXT NULL,
        phone VARCHAR(20) NULL,
        email VARCHAR(254) NOT NULL,
        ip_hash CHAR(64) NOT NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'held',
        hold_reason VARCHAR(255) NULL,
        report_count INT UNSIGNED NOT NULL DEFAULT 0,
        fs_terms_agreed_at DATETIME NULL,
        fs_terms_version VARCHAR(10) NULL,
        expires_at DATETIME NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_fs_status (status, expires_at, created_at),
        KEY idx_fs_title (title_key),
        KEY idx_fs_ip (ip_hash, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS forsale_geocode_cache (
        addr_key VARCHAR(191) NOT NULL PRIMARY KEY,
        lat DECIMAL(9,6) NOT NULL,
        lng DECIMAL(9,6) NOT NULL,
        city VARCHAR(64) NULL,
        zip VARCHAR(10) NULL,
        display_name VARCHAR(255) NULL,
        source VARCHAR(20) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    forsale_ensure_terms_columns($pdo);
}

function forsale_ensure_terms_columns(PDO $pdo): void {
    try {
        $cols = $pdo->query('SHOW COLUMNS FROM forsale_posts')->fetchAll(PDO::FETCH_COLUMN) ?: [];
        $have = array_map('strtolower', $cols);
        if (!in_array('fs_terms_agreed_at', $have, true)) {
            $pdo->exec("ALTER TABLE forsale_posts ADD COLUMN fs_terms_agreed_at DATETIME NULL");
        }
        if (!in_array('fs_terms_version', $have, true)) {
            $pdo->exec("ALTER TABLE forsale_posts ADD COLUMN fs_terms_version VARCHAR(10) NULL");
        }
    } catch (Throwable $e) {
        error_log('forsale terms columns: ' . get_class($e));
    }
}

function forsale_terms_accepted(): bool {
    $raw = $_POST['fs_terms_agree'] ?? $_POST['fsTermsAgree'] ?? '';
    if (is_array($raw)) {
        $raw = reset($raw);
    }
    $v = strtolower(trim((string)$raw));
    return in_array($v, ['1', 'yes', 'on', 'true', 'agreed'], true);
}

function forsale_terms_stamp(): array {
    return [
        'agreed_at' => poll_now()->format('Y-m-d H:i:s'),
        'version' => FS_TERMS_EFFECTIVE,
    ];
}

/** Record the For Sale Terms acknowledgment on the row and in legal_agreements. Never throws. */
function forsale_record_terms(PDO $pdo, int $id, string $ipHash): void {
    try {
        require_once __DIR__ . '/legal-consent.php';
        $st = forsale_terms_stamp();
        $pdo->prepare("UPDATE forsale_posts SET fs_terms_agreed_at = ?, fs_terms_version = ? WHERE id = ?")
            ->execute([$st['agreed_at'], $st['version'], $id]);
        legal_consent_ensure($pdo);
        $pdo->prepare('INSERT INTO legal_agreements (source, record_id, agreed_at, legal_effective, ip_hash) VALUES (?,?,?,?,?)')
            ->execute(['forsale_terms', (string)$id, $st['agreed_at'], $st['version'], $ipHash]);
    } catch (Throwable $e) {
        error_log('forsale terms record failed: ' . get_class($e));
    }
}

function forsale_has_contact(string $s): bool {
    if (preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $s)) {
        return true;
    }
    if (preg_match('/(?:\+?1[\s.\-]?)?(?:\(?\d{3}\)?[\s.\-]*)\d{3}[\s.\-]?\d{4}\b/', $s)) {
        return true;
    }
    return false;
}

function forsale_strip_contacts(string $s): string {
    $s = preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '', $s) ?? $s;
    $s = preg_replace('/(?:\+?1[\s.\-]?)?(?:\(?\d{3}\)?[\s.\-]*)\d{3}[\s.\-]?\d{4}\b/', '', $s) ?? $s;
    $s = preg_replace('/\s+/u', ' ', $s) ?? $s;
    return trim($s, " \t\n\r\0\x0B,;/|-");
}

function forsale_normalize_phone(string $raw): ?string {
    $digits = preg_replace('/\D/', '', $raw) ?? '';
    if (strlen($digits) === 11 && str_starts_with($digits, '1')) {
        $digits = substr($digits, 1);
    }
    if (strlen($digits) !== 10) {
        return null;
    }
    return sprintf('(%s) %s-%s', substr($digits, 0, 3), substr($digits, 3, 3), substr($digits, 6));
}

/**
 * Seller's own price wording is kept (up to 40 characters). "Free" / $0 is fine.
 * Returns [price_label, price_cents|null] or null if the field is empty when required.
 */
function forsale_parse_price(string $raw, string $category): ?array {
    $raw = trim($raw);
    if ($category === 'free-stuff' && $raw === '') {
        return ['Free', 0];
    }
    if (preg_match('/^\s*(free|no charge|\$?\s*0(?:\.00)?)\s*$/i', $raw)) {
        return ['Free', 0];
    }
    if ($raw === '') {
        return null;
    }
    $label = mb_substr($raw, 0, 40);
    if (preg_match('/(\d[\d,]*(?:\.\d{1,2})?)/', $raw, $m)) {
        $cents = (int)round((float)str_replace(',', '', $m[1]) * 100);
        return [$label, $cents];
    }
    return [$label, null];
}

function forsale_expires_at(DateTimeImmutable $now, bool $garage, ?string $saleEnd): DateTimeImmutable {
    if ($garage && $saleEnd) {
        try {
            $end = new DateTimeImmutable($saleEnd . ' 23:59:59', $now->getTimezone());
            return $end->modify('+1 day')->setTime(0, 0, 0);
        } catch (Exception $e) {
            // fall through to 30 days
        }
    }
    return $now->modify('+' . FS_EXPIRE_DAYS . ' days');
}

function forsale_norm_city_name(string $name): string {
    $n = mb_strtolower(trim($name));
    $n = str_replace(['.', ',', '  '], ['', '', ' '], $n);
    $n = preg_replace('/\s+/', ' ', $n) ?? $n;
    return $n;
}

function forsale_city_key_from_name(string $name): ?string {
    $n = forsale_norm_city_name($name);
    foreach (FS_CITY_ALIASES as $key => $aliases) {
        foreach ($aliases as $a) {
            if ($n === $a || str_starts_with($n, $a . ' ')) {
                return $key;
            }
        }
    }
    return null;
}

function forsale_in_bounds(float $lat, float $lng): bool {
    return $lat >= FS_BOUNDS[0] && $lat <= FS_BOUNDS[2] && $lng >= FS_BOUNDS[1] && $lng <= FS_BOUNDS[3];
}

function forsale_http_get(string $url, int $timeout = 8): ?string {
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_USERAGENT => FS_GEO_UA,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($body === false || $code >= 400) {
            return null;
        }
        return (string)$body;
    }
    $ctx = stream_context_create([
        'http' => [
            'method' => 'GET',
            'timeout' => $timeout,
            'header' => "Accept: application/json\r\nUser-Agent: " . FS_GEO_UA . "\r\n",
        ],
    ]);
    $body = @file_get_contents($url, false, $ctx);
    return $body === false ? null : $body;
}

/**
 * Geocode a street address in one of the three towns.
 * Tries the Census Bureau geocoder first, then Nominatim.
 * Returns ['lat'=>float,'lng'=>float,'city'=>?string,'zip'=>?string,'display'=>string,'source'=>string] or null.
 */
function forsale_geocode_lookup(string $address, string $city): ?array {
    $cityName = FS_CITIES[$city] ?? $city;
    $q = trim($address);
    if (!preg_match('/,\s*(Batavia|Geneva|St\.?\s*Charles)/i', $q)) {
        $q = $address . ', ' . $cityName . ', IL';
    } elseif (!preg_match('/\bIL\b|\bIllinois\b/i', $q)) {
        $q .= ', IL';
    }

    $censusUrl = 'https://geocoding.geo.census.gov/geocoder/locations/onelineaddress?'
        . http_build_query([
            'address' => $q,
            'benchmark' => 'Public_AR_Current',
            'format' => 'json',
        ]);
    $body = forsale_http_get($censusUrl, 8);
    if ($body) {
        $data = json_decode($body, true);
        $matches = $data['result']['addressMatches'] ?? [];
        if (is_array($matches) && $matches) {
            $m = $matches[0];
            $lng = (float)($m['coordinates']['x'] ?? 0);
            $lat = (float)($m['coordinates']['y'] ?? 0);
            $comps = $m['addressComponents'] ?? [];
            $cityGuess = (string)($comps['city'] ?? '');
            $zip = (string)($comps['zip'] ?? '');
            $display = (string)($m['matchedAddress'] ?? $q);
            if ($lat && $lng && forsale_in_bounds($lat, $lng)) {
                return [
                    'lat' => round($lat, 6),
                    'lng' => round($lng, 6),
                    'city' => $cityGuess,
                    'zip' => $zip,
                    'display' => $display,
                    'source' => 'census',
                ];
            }
        }
    }

    $nomUrl = 'https://nominatim.openstreetmap.org/search?'
        . http_build_query([
            'q' => $q,
            'format' => 'json',
            'addressdetails' => 1,
            'limit' => 1,
            'countrycodes' => 'us',
        ]);
    $body = forsale_http_get($nomUrl, 8);
    if ($body) {
        $data = json_decode($body, true);
        if (is_array($data) && $data) {
            $m = $data[0];
            $lat = (float)($m['lat'] ?? 0);
            $lng = (float)($m['lon'] ?? 0);
            $addr = is_array($m['address'] ?? null) ? $m['address'] : [];
            $cityGuess = (string)($addr['city'] ?? $addr['town'] ?? $addr['village'] ?? $addr['hamlet'] ?? '');
            $zip = (string)($addr['postcode'] ?? '');
            $display = (string)($m['display_name'] ?? $q);
            if ($lat && $lng && forsale_in_bounds($lat, $lng)) {
                return [
                    'lat' => round($lat, 6),
                    'lng' => round($lng, 6),
                    'city' => $cityGuess,
                    'zip' => $zip,
                    'display' => $display,
                    'source' => 'nominatim',
                ];
            }
        }
    }
    return null;
}

function forsale_addr_key(string $address, string $city): string {
    $s = mb_strtolower(trim($address . '|' . $city));
    $s = preg_replace('/[^a-z0-9]+/', ' ', $s) ?? $s;
    return mb_substr(trim($s), 0, 191);
}

/**
 * Geocode with a DB cache. Validates the result is in the chosen town
 * (or another of the three towns). Returns the lookup array plus
 * 'ok' and 'reason' (reason set when the pin is out of area or mismatched).
 */
function forsale_geocode(PDO $pdo, string $address, string $city): array {
    $key = forsale_addr_key($address, $city);
    $cached = $pdo->prepare('SELECT lat, lng, city, zip, display_name, source FROM forsale_geocode_cache WHERE addr_key = ?');
    $cached->execute([$key]);
    $row = $cached->fetch(PDO::FETCH_ASSOC);
    $hit = null;
    if ($row) {
        $hit = [
            'lat' => (float)$row['lat'],
            'lng' => (float)$row['lng'],
            'city' => (string)$row['city'],
            'zip' => (string)$row['zip'],
            'display' => (string)$row['display_name'],
            'source' => (string)$row['source'],
        ];
    } else {
        $hit = forsale_geocode_lookup($address, $city);
        if ($hit) {
            $ins = $pdo->prepare('INSERT INTO forsale_geocode_cache (addr_key, lat, lng, city, zip, display_name, source) VALUES (?,?,?,?,?,?,?)');
            try {
                $ins->execute([
                    $key, $hit['lat'], $hit['lng'], $hit['city'] ?? '',
                    $hit['zip'] ?? '', mb_substr((string)$hit['display'], 0, 255), $hit['source'],
                ]);
            } catch (Throwable $e) {
                // cache is best-effort
            }
        }
    }
    if (!$hit) {
        return ['ok' => false, 'reason' => 'address could not be verified'];
    }
    $zip = preg_replace('/\D/', '', (string)($hit['zip'] ?? '')) ?? '';
    $zip5 = substr($zip, 0, 5);
    $foundKey = forsale_city_key_from_name((string)($hit['city'] ?? ''));
    if ($zip5 !== '' && !in_array($zip5, FS_LOCAL_ZIPS, true) && !$foundKey) {
        return $hit + ['ok' => false, 'reason' => 'out-of-area address'];
    }
    if ($foundKey && $foundKey !== $city) {
        $other = FS_CITIES[$foundKey];
        return $hit + ['ok' => false, 'reason' => 'address looks like ' . $other];
    }
    if (!$foundKey && $zip5 !== '' && !in_array($zip5, FS_LOCAL_ZIPS, true)) {
        return $hit + ['ok' => false, 'reason' => 'out-of-area address'];
    }
    if (!forsale_in_bounds((float)$hit['lat'], (float)$hit['lng'])) {
        return $hit + ['ok' => false, 'reason' => 'out-of-area address'];
    }
    return $hit + ['ok' => true, 'reason' => null];
}

function forsale_town_pin(string $city, int $id): array {
    $c = FS_TOWN_CENTERS[$city] ?? FS_TOWN_CENTERS['geneva'];
    $seed = ($id * 1103515245 + 12345) & 0x7fffffff;
    $ang = ($seed % 360) * M_PI / 180;
    $dist = 0.0012 + (($seed >> 9) % 80) / 100000.0;
    $lat = $c[0] + $dist * sin($ang);
    $lng = $c[1] + ($dist * cos($ang)) / max(0.2, cos(deg2rad($c[0])));
    return [round($lat, 5), round($lng, 5)];
}

const FS_PROHIBITED = [
    'firearm', 'firearms', 'handgun', 'handguns', 'pistol', 'pistols', 'rifle', 'rifles',
    'shotgun', 'shotguns', 'ammunition', 'ammo', 'assault rifle', 'ghost gun',
    'switchblade', 'brass knuckles', 'stun gun', 'taser', 'silencer', 'suppressor',
    'explosive', 'explosives', 'grenade', 'land mine',
    'cocaine', 'heroin', 'methamphetamine', 'fentanyl', 'oxycodone', 'xanax',
    'prescription pills', 'controlled substance', 'marijuana', 'cannabis',
    'thc gummies', 'thc oil', 'weed for sale', 'drug paraphernalia',
    'keg of beer', 'kegs of beer', 'liquor', 'hard alcohol', 'bottles of vodka',
    'selling alcohol', 'selling beer', 'selling wine', 'sell alcohol',
    'puppy for sale', 'puppies for sale', 'kitten for sale', 'kittens for sale',
    'dogs for sale', 'cats for sale', 'rehoming fee', 'livestock for sale',
    'recalled item', 'recalled product', 'fda recall',
];

const FS_SCAM_PHRASES = [
    'wire transfer', 'western union', 'gift card', 'google play card',
    'apple gift card', 'send payment first', 'pay before pickup',
    'overpay', 'over payment', 'cashier check', "cashier's check",
    'pay pal goods', 'friends and family', 'crypto', 'bitcoin', 'usdt',
    'zelle first', 'send a deposit', 'pay a deposit first',
];

function forsale_prohibited_hit(string $lower): ?string {
    foreach (FS_PROHIBITED as $w) {
        if (str_contains($lower, $w)) {
            return 'prohibited item';
        }
    }
    // Broader weapon / animal holds when clearly selling, not "toy gun" kitchenware, etc.
    if (preg_match('/\b(gun|guns|ammo)\b/i', $lower) && !preg_match('/\b(glue gun|staple gun|heat gun|nail gun|spray gun|toy gun|nerf|water gun)\b/i', $lower)) {
        return 'prohibited item';
    }
    if (preg_match('/\b(puppy|puppies|kitten|kittens|dog|dogs|cat|cats|horse|goat|chicken)\b/i', $lower)
        && preg_match('/\b(for sale|rehome|rehoming|adoption fee|akc|litter)\b/i', $lower)) {
        return 'prohibited item';
    }
    return null;
}

/**
 * Returns reasons to hold (empty list = clean, auto-publish).
 * Photos and garage-sale addresses always hold for review.
 */
function forsale_screen(PDO $pdo, array $p, DateTimeImmutable $now): array {
    $why = [];
    $text = $p['title'] . ' ' . $p['description'] . ' ' . ($p['price_label'] ?? '') . ' ' . ($p['address'] ?? '');
    $lower = ' ' . mb_strtolower($text) . ' ';
    foreach (SUBMIT_BANNED as $w) {
        if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($w, '/') . '(?![\p{L}\p{N}])/u', $lower)) {
            $why[] = 'banned word';
            break;
        }
    }
    $prohibited = forsale_prohibited_hit($lower);
    if ($prohibited) {
        $why[] = $prohibited;
    }
    foreach (FS_SCAM_PHRASES as $w) {
        if (str_contains($lower, $w)) {
            $why[] = 'scam language';
            break;
        }
    }
    if (!empty($p['garage_sale'])) {
        $why[] = 'garage sale address';
    }
    if (!empty($p['has_photos'])) {
        $why[] = 'photos for review';
    }
    if (!empty($p['geocode_hold'])) {
        $why[] = (string)$p['geocode_hold'];
    }
    if (!empty($p['had_contact'])) {
        $why[] = 'contact info in public text';
    }
    if (submit_url_count($p['title']) > 0) {
        $why[] = 'link in title';
    }
    if (submit_url_count($p['description'] . ' ' . ($p['address'] ?? '') . ' ' . ($p['price_label'] ?? '')) > 1) {
        $why[] = 'too many links in text';
    }
    $titleNoTest = preg_replace('/^\s*(test:|\[test\])\s*/i', '', $p['title']) ?? $p['title'];
    if (submit_caps_ratio($titleNoTest) > 0.7 || submit_caps_ratio($p['description']) > 0.6) {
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
    $dup = $pdo->prepare("SELECT id FROM forsale_posts WHERE title_key = ? AND status IN ('published','held') AND created_at >= (NOW() - INTERVAL 60 DAY) LIMIT 1");
    $dup->execute([$p['title_key']]);
    if ($dup->fetchColumn()) {
        $why[] = 'duplicate title';
    }
    $flood = (int)$pdo->query("SELECT COUNT(*) FROM forsale_posts WHERE status = 'published' AND created_at >= (NOW() - INTERVAL 1 DAY)")->fetchColumn();
    if ($flood >= FS_DAILY_AUTOPUBLISH) {
        $why[] = 'daily auto-publish limit';
    }
    return array_values(array_unique($why));
}

function forsale_public_row(array $r): array {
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
                if ($src === '' || !str_starts_with($src, '/images/for-sale/')) {
                    continue;
                }
                $photos[] = [
                    'src' => $src,
                    'thumb' => str_starts_with($thumb, '/images/for-sale/') ? $thumb : $src,
                    'w' => (int)($ph['w'] ?? 0),
                    'h' => (int)($ph['h'] ?? 0),
                ];
            }
        }
    }
    $id = (int)$r['id'];
    $city = (string)$r['city'];
    $garage = ((int)($r['garage_sale'] ?? 0)) === 1;
    $address = $garage ? forsale_strip_contacts((string)($r['address'] ?? '')) : '';
    $lat = $r['lat'] !== null && $r['lat'] !== '' ? (float)$r['lat'] : null;
    $lng = $r['lng'] !== null && $r['lng'] !== '' ? (float)$r['lng'] : null;
    $pinKind = 'town';
    if ($garage && $lat !== null && $lng !== null && forsale_in_bounds($lat, $lng)) {
        $pinKind = 'exact';
    } else {
        [$lat, $lng] = forsale_town_pin($city, $id);
        $pinKind = 'town';
        $address = '';
    }
    return [
        'id' => $id,
        'title' => forsale_strip_contacts((string)$r['title']),
        'category' => (string)$r['category'],
        'city' => $city,
        'price_label' => forsale_strip_contacts((string)$r['price_label']),
        'price_cents' => isset($r['price_cents']) && $r['price_cents'] !== null && $r['price_cents'] !== '' ? (int)$r['price_cents'] : null,
        'description' => forsale_strip_contacts((string)$r['description']),
        'garage_sale' => $garage,
        'address' => $address,
        'sale_start' => $garage ? substr((string)($r['sale_start'] ?? ''), 0, 10) : '',
        'sale_end' => $garage ? substr((string)($r['sale_end'] ?? ''), 0, 10) : '',
        'sale_hours' => $garage ? forsale_strip_contacts((string)($r['sale_hours'] ?? '')) : '',
        'lat' => $lat,
        'lng' => $lng,
        'pin_kind' => $pinKind,
        'phone' => (string)($r['phone'] ?? ''),
        'photos' => $photos,
        'posted' => substr((string)$r['created_at'], 0, 10),
        'expires' => substr((string)$r['expires_at'], 0, 10),
    ];
}

function forsale_live_rows(PDO $pdo, DateTimeImmutable $now): array {
    $stmt = $pdo->prepare("SELECT * FROM forsale_posts WHERE status = 'published' AND expires_at >= ? ORDER BY created_at DESC LIMIT 400");
    $stmt->execute([$now->format('Y-m-d H:i:s')]);
    $rows = [];
    foreach ($stmt->fetchAll() as $r) {
        if (($r['status'] ?? '') !== 'published') {
            continue;
        }
        $rows[] = forsale_public_row($r);
    }
    return forsale_sort_rows($rows, $now);
}

/**
 * t643u: garage sales that have not ended, by START date, soonest first; then
 * other listings by posted date, newest first; undated last. Sales that are
 * over are left out. Same rule as js/forsale.js.
 */
function forsale_sort_rows(array $rows, DateTimeImmutable $now): array {
    $today = $now->format('Y-m-d');
    $rows = array_values(array_filter($rows, static function (array $it) use ($today): bool {
        if (empty($it['garage_sale'])) {
            return true;
        }
        $end = substr((string)($it['sale_end'] ?? ''), 0, 10);
        return !(preg_match('/^\d{4}-\d{2}-\d{2}$/', $end) && $end < $today);
    }));
    $key = static function (array $it) use ($today): array {
        $start = substr((string)($it['sale_start'] ?? ''), 0, 10);
        $end = substr((string)($it['sale_end'] ?? ''), 0, 10);
        $posted = substr((string)($it['posted'] ?? ''), 0, 10);
        if ($start === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $start)) {
            $start = $posted;
        }
        if ($end === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $end)) {
            $end = $start;
        }
        if ($start && $end && $end < $start) {
            $end = $start;
        }
        $title = (string)($it['title'] ?? '');
        if (!$start) {
            return [2, 0, $title];
        }
        $day = static fn(string $d): int => (int)floor(strtotime($d . ' 12:00:00 UTC') / 86400);
        if (!empty($it['garage_sale'])) {
            return $end >= $today ? [0, $day($start), $title] : [3, -$day($end), $title];
        }
        return [1, -$day($start), $title];
    };
    usort($rows, static function ($a, $b) use ($key) {
        return $key($a) <=> $key($b);
    });
    return $rows;
}

function forsale_json_path(): string {
    $doc = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    $base = $doc !== '' ? $doc : dirname(__DIR__);
    return $base . '/data/forsale.json';
}

function forsale_write_json(PDO $pdo): int {
    $now = poll_now();
    $rows = forsale_live_rows($pdo, $now);
    $payload = json_encode(['updated' => $now->format(DATE_ATOM), 'items' => $rows], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
    $path = forsale_json_path();
    if (!is_dir(dirname($path))) {
        @mkdir(dirname($path), 0755, true);
    }
    $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (file_put_contents($tmp, (string)$payload, LOCK_EX) === false || !rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('could not write forsale.json');
    }
    @chmod($path, 0644);
    return count($rows);
}

function forsale_private_dir(): string {
    $doc = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    $candidates = [];
    if ($doc !== '') {
        $candidates[] = dirname($doc) . '/fvdd-forsale-photos';
    }
    $candidates[] = __DIR__ . '/../private-uploads/forsale-photos';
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
    throw new RuntimeException('no writable for-sale photo store');
}

function forsale_public_dir(): string {
    $doc = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    $base = $doc !== '' ? $doc : dirname(__DIR__);
    $dir = $base . '/images/for-sale';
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

function forsale_write_webp(string $jpeg, string $webp): bool {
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

function forsale_reencode_upload(string $tmpPath, string $origName, int $size): array {
    if ($size <= 0 || $size > FS_PHOTO_MAX_BYTES) {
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
    if ($w < FS_PHOTO_MIN_EDGE && $h < FS_PHOTO_MIN_EDGE) {
        @unlink($tmpWeb);
        @unlink($tmpThumb);
        throw new RuntimeException('photo too small');
    }
    return [$tmpWeb, $tmpThumb, $w, $h];
}

function forsale_store_private(int $id, int $n, string $tmpWeb, string $tmpThumb): array {
    $dir = forsale_private_dir();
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

function forsale_publish_photos(int $id, array $photosMeta): array {
    $priv = forsale_private_dir();
    $pub = forsale_public_dir();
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
        $srcUrl = sprintf('/images/for-sale/%d-%d.webp', $id, $n);
        $thUrl = sprintf('/images/for-sale/%d-%d-thumb.webp', $id, $n);
        if (!forsale_write_webp($srcJpg, $webPub)) {
            $webPub = sprintf('%s/%d-%d.jpg', $pub, $id, $n);
            @copy($srcJpg, $webPub);
            $srcUrl = sprintf('/images/for-sale/%d-%d.jpg', $id, $n);
        }
        $thumbSrc = is_file($thJpg) ? $thJpg : $srcJpg;
        if (!forsale_write_webp($thumbSrc, $thPub)) {
            $thPub = sprintf('%s/%d-%d-thumb.jpg', $pub, $id, $n);
            @copy($thumbSrc, $thPub);
            $thUrl = sprintf('/images/for-sale/%d-%d-thumb.jpg', $id, $n);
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

function forsale_unpublish_photos(int $id): void {
    $pub = forsale_public_dir();
    foreach (glob($pub . '/' . $id . '-*') ?: [] as $path) {
        @unlink($path);
    }
}

function forsale_delete_photos(int $id): void {
    try {
        forsale_unpublish_photos($id);
    } catch (Throwable $e) {
        // continue
    }
    try {
        $priv = forsale_private_dir();
        foreach (glob($priv . '/' . $id . '-*') ?: [] as $path) {
            @unlink($path);
        }
    } catch (Throwable $e) {
        // continue
    }
}

function forsale_sync_photos_for_status(PDO $pdo, int $id, string $status): void {
    $stmt = $pdo->prepare('SELECT photos FROM forsale_posts WHERE id = ?');
    $stmt->execute([$id]);
    $raw = $stmt->fetchColumn();
    $meta = [];
    if (is_string($raw) && $raw !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $meta = $decoded;
        }
    }
    if ($status === 'published') {
        $count = 0;
        try {
            $priv = forsale_private_dir();
            for ($n = 1; $n <= FS_MAX_PHOTOS; $n++) {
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
        $pub = forsale_publish_photos($id, $slots);
        $stmt = $pdo->prepare('UPDATE forsale_posts SET photos = ? WHERE id = ?');
        $stmt->execute([json_encode($pub, JSON_UNESCAPED_SLASHES), $id]);
    } else {
        forsale_unpublish_photos($id);
    }
}

function forsale_incoming_files(): array {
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
