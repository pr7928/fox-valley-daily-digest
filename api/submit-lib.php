<?php
/**
 * Shared helpers for community event / fundraiser / news tip submissions.
 * Uses the poll database and config (outside public_html). Sends no email.
 */
declare(strict_types=1);
require_once __DIR__ . '/poll-lib.php';

const SUBMIT_KINDS = ['event' => 'Event', 'fundraiser' => 'Fundraiser', 'tip' => 'News tip'];
const SUBMIT_CITIES = ['batavia' => 'Batavia', 'geneva' => 'Geneva', 'st-charles' => 'St. Charles', 'all' => 'All three cities'];
// Slug => [title, page path]. Keep in step with submissions.py SECTIONS.
const SUBMIT_SECTIONS = [
    'city-events' => ['City Events', '/sections/city-events.html'],
    'local-business' => ['Local Business Happenings', '/sections/local-business.html'],
    'schools' => ['School Happenings', '/sections/schools.html'],
    'parks' => ['Park District Happenings', '/sections/parks.html'],
    'library' => ['Library Happenings', '/sections/library.html'],
    'trending-news' => ['Trending News', '/sections/trending-news.html'],
    'impacts' => ['Impacts to Daily Life', '/sections/impacts.html'],
    'city-business' => ['City Business', '/sections/city-business.html'],
    'forest-preserve' => ['Forest Preserve Happenings', '/sections/forest-preserve.html'],
    'attractions' => ['Attractions', '/sections/attractions.html'],
];
const SUBMIT_DESC_MAX = 400;
const SUBMIT_TIP_DAYS = 14;          // tips without a date stay up this long
const SUBMIT_DAILY_AUTOPUBLISH = 25; // flood guard: after this many in 24h, hold the rest

function submit_init_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS community_posts (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        kind VARCHAR(16) NOT NULL,
        section VARCHAR(40) NOT NULL,
        city VARCHAR(16) NOT NULL,
        title VARCHAR(140) NOT NULL,
        title_key VARCHAR(140) NOT NULL,
        starts_at DATETIME NULL,
        location VARCHAR(160) NULL,
        description VARCHAR(420) NOT NULL,
        link VARCHAR(400) NULL,
        org VARCHAR(120) NOT NULL,
        contact_name VARCHAR(80) NOT NULL,
        email VARCHAR(254) NOT NULL,
        ip_hash CHAR(64) NOT NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'held',
        hold_reason VARCHAR(255) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_cp_status (status, starts_at),
        KEY idx_cp_section (section, status),
        KEY idx_cp_title (title_key),
        KEY idx_cp_ip (ip_hash, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/** Plain text only: strip tags, control chars, collapse whitespace. */
function submit_clean(string $v, int $max): string {
    $v = strip_tags($v);
    $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $v) ?? '';
    $v = trim(preg_replace('/\s+/u', ' ', $v) ?? '');
    if (mb_strlen($v) > $max) {
        $v = mb_substr($v, 0, $max);
    }
    return $v;
}

function submit_title_key(string $title): string {
    $t = preg_replace('/^\s*(test:|\[test\])\s*/i', '', $title) ?? $title;
    $t = mb_strtolower($t);
    $t = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $t) ?? $t;
    return mb_substr(trim($t), 0, 140);
}

function submit_caps_ratio(string $s): float {
    $letters = preg_replace('/[^A-Za-z]/', '', $s) ?? '';
    $n = strlen($letters);
    if ($n < 8) {
        return 0.0;
    }
    $upper = strlen(preg_replace('/[^A-Z]/', '', $letters) ?? '');
    return $upper / $n;
}

function submit_url_count(string $s): int {
    return preg_match_all('~(https?://|www\.|\b[a-z0-9-]+\.(com|net|org|info|biz|xyz|io|co|ru|cn|top|click|link)\b)~i', $s);
}

const SUBMIT_BANNED = [
    // profanity / slurs (word-boundary matched, lowercase)
    'fuck', 'fucking', 'shit', 'bitch', 'cunt', 'asshole', 'dick', 'pussy', 'bastard', 'nigger', 'nigga', 'faggot', 'retard', 'whore', 'slut',
    // spam
    'viagra', 'cialis', 'casino', 'betting', 'sportsbook', 'crypto', 'bitcoin', 'btc', 'forex', 'nft', 'porn', 'xxx', 'escort', 'onlyfans',
    'payday loan', 'loan approval', 'work from home', 'make money', 'earn money', 'get rich', 'seo services', 'backlinks', 'weight loss pills',
    'click here', 'buy followers', 'telegram', 'whatsapp me', 'free gift card', 'investment opportunity',
];
const SUBMIT_BAD_HOSTS = ['tricitiescentral.com', 'bit.ly', 'tinyurl.com', 't.co', 'goo.gl', 'ow.ly', 'is.gd', 'buff.ly', 'cutt.ly', 'rebrand.ly', 'shorturl.at', 'rb.gy'];

/**
 * Returns a list of reasons to hold (empty list = clean, auto-publish).
 */
function submit_screen(PDO $pdo, array $p, DateTimeImmutable $now): array {
    $why = [];
    $text = $p['title'] . ' ' . $p['description'] . ' ' . $p['location'] . ' ' . $p['org'];
    $lower = ' ' . mb_strtolower($text) . ' ';
    foreach (SUBMIT_BANNED as $w) {
        if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($w, '/') . '(?![\p{L}\p{N}])/u', $lower)) {
            $why[] = 'banned word';
            break;
        }
    }
    if (submit_url_count($p['title'] . ' ' . $p['org']) > 0) {
        $why[] = 'link in title/org';
    }
    if (submit_url_count($p['description'] . ' ' . $p['location']) > 1) {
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
    if ($p['link'] !== '') {
        $host = strtolower((string)parse_url($p['link'], PHP_URL_HOST));
        foreach (SUBMIT_BAD_HOSTS as $bad) {
            if ($host === $bad || str_ends_with($host, '.' . $bad)) {
                $why[] = 'link host not allowed';
                break;
            }
        }
    }
    if (preg_match('~tricitiescentral~i', $text)) {
        $why[] = 'competitor content';
    }
    if ($p['starts_at'] instanceof DateTimeImmutable) {
        if ($p['starts_at'] < $now->modify('-1 hour')) {
            $why[] = 'date in the past';
        } elseif ($p['starts_at'] > $now->modify('+400 days')) {
            $why[] = 'date too far ahead';
        }
    }
    $dup = $pdo->prepare("SELECT id FROM community_posts WHERE title_key = ? AND status IN ('published','held') AND created_at >= (NOW() - INTERVAL 60 DAY) LIMIT 1");
    $dup->execute([$p['title_key']]);
    if ($dup->fetchColumn()) {
        $why[] = 'duplicate title';
    }
    $flood = (int)$pdo->query("SELECT COUNT(*) FROM community_posts WHERE status = 'published' AND created_at >= (NOW() - INTERVAL 1 DAY)")->fetchColumn();
    if ($flood >= SUBMIT_DAILY_AUTOPUBLISH) {
        $why[] = 'daily auto-publish limit';
    }
    return array_values(array_unique($why));
}

function submit_public_row(array $r): array {
    $starts = $r['starts_at'] ? str_replace(' ', 'T', (string)$r['starts_at']) : '';
    return [
        'id' => (int)$r['id'],
        'kind' => (string)$r['kind'],
        'section' => (string)$r['section'],
        'city' => (string)$r['city'],
        'title' => (string)$r['title'],
        'starts' => $starts,
        'location' => (string)($r['location'] ?? ''),
        'description' => (string)$r['description'],
        'link' => (string)($r['link'] ?? ''),
        'org' => (string)$r['org'],
        'posted' => substr((string)$r['created_at'], 0, 10),
    ];
}

/** Published, not expired rows (public fields only). */
function submit_live_rows(PDO $pdo, DateTimeImmutable $now): array {
    $today = $now->format('Y-m-d') . ' 00:00:00';
    $tipCut = $now->modify('-' . SUBMIT_TIP_DAYS . ' days')->format('Y-m-d H:i:s');
    $stmt = $pdo->prepare("SELECT * FROM community_posts WHERE status = 'published'
        AND ((starts_at IS NOT NULL AND starts_at >= ?) OR (starts_at IS NULL AND created_at >= ?))
        ORDER BY (starts_at IS NULL), starts_at ASC, created_at DESC LIMIT 400");
    $stmt->execute([$today, $tipCut]);
    return array_map('submit_public_row', $stmt->fetchAll());
}

function submit_data_dir(): string {
    $doc = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    return ($doc !== '' ? $doc : dirname(__DIR__)) . '/data';
}

function submit_json_path(): string {
    return submit_data_dir() . '/community.json';
}

function submit_geo_path(): string {
    return submit_data_dir() . '/community-geo.json';
}

/** Downtown civic pins used when a submitted address cannot be geocoded. */
const SUBMIT_TOWN_CENTERS = [
    'batavia' => ['lat' => 41.851976, 'lng' => -88.308207, 'town' => 'Batavia'],
    'geneva' => ['lat' => 41.886451, 'lng' => -88.308889, 'town' => 'Geneva'],
    'st-charles' => ['lat' => 41.914156, 'lng' => -88.313159, 'town' => 'St. Charles'],
    'all' => ['lat' => 41.886451, 'lng' => -88.308889, 'town' => 'Geneva'],
];

function submit_load_geo(): array {
    $path = submit_geo_path();
    if (!is_file($path)) {
        return [];
    }
    $data = json_decode((string)file_get_contents($path), true);
    if (is_array($data['items'] ?? null)) {
        return $data['items'];
    }
    return is_array($data) ? $data : [];
}

function submit_save_geo(array $items): void {
    $path = submit_geo_path();
    if (!is_dir(dirname($path))) {
        @mkdir(dirname($path), 0755, true);
    }
    $payload = json_encode(['updated' => (new DateTimeImmutable('now', new DateTimeZone(POLL_TZ)))->format(DATE_ATOM), 'items' => $items], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (file_put_contents($tmp, (string)$payload, LOCK_EX) === false || !rename($tmp, $path)) {
        @unlink($tmp);
        return;
    }
    @chmod($path, 0644);
}

/** Strip room suffixes (" - Main Gym") and add a town if the address has none. */
function submit_geo_query(string $location, string $city): string {
    $q = trim($location);
    $q = (string)preg_replace('/\s+[-–—]\s+[A-Za-z][^-]*$/', '', $q);
    $q = trim($q, " ,");
    if ($q === '') {
        return '';
    }
    if (!preg_match('/\b(IL|Illinois|Batavia|Geneva|St\.?\s*Charles)\b/i', $q)) {
        $town = SUBMIT_CITIES[$city] ?? '';
        if ($town !== '' && $town !== 'All three cities') {
            $q .= ', ' . $town . ', IL';
        } else {
            $q .= ', Kane County, IL';
        }
    }
    return $q;
}

function submit_nominatim(string $query): ?array {
    $url = 'https://nominatim.openstreetmap.org/search?' . http_build_query([
        'q' => $query,
        'format' => 'jsonv2',
        'addressdetails' => 1,
        'limit' => 3,
        'countrycodes' => 'us',
        'viewbox' => '-88.45,41.99,-88.20,41.80',
    ]);
    $ctx = stream_context_create([
        'http' => [
            'method' => 'GET',
            'timeout' => 12,
            'header' => "User-Agent: FoxValleyDailyDigest/1.0 (https://foxvalleydailydigest.com/events/)\r\nAccept: application/json\r\nAccept-Language: en\r\n",
        ],
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
    ]);
    $raw = @file_get_contents($url, false, $ctx);
    if ($raw === false || $raw === '') {
        return null; // transient; do not cache a miss
    }
    $rows = json_decode($raw, true);
    if (!is_array($rows)) {
        return null;
    }
    $today = (new DateTimeImmutable('now', new DateTimeZone(POLL_TZ)))->format('Y-m-d');
    foreach ($rows as $row) {
        $lat = isset($row['lat']) ? (float)$row['lat'] : 0.0;
        $lng = isset($row['lon']) ? (float)$row['lon'] : 0.0;
        if ($lat < 41.80 || $lat > 41.99 || $lng < -88.45 || $lng > -88.20) {
            continue;
        }
        $addr = is_array($row['address'] ?? null) ? $row['address'] : [];
        $town = '';
        foreach (['city', 'town', 'village', 'hamlet', 'municipality'] as $k) {
            $v = str_replace('Saint ', 'St. ', trim((string)($addr[$k] ?? '')));
            foreach (['Batavia', 'Geneva', 'St. Charles'] as $t) {
                if (strcasecmp($v, $t) === 0) {
                    $town = $t;
                    break 2;
                }
            }
        }
        return ['lat' => round($lat, 6), 'lng' => round($lng, 6), 'approx' => false, 'town' => $town, 'query' => $query, 'checked' => $today];
    }
    return ['lat' => null, 'lng' => null, 'approx' => true, 'town' => '', 'query' => $query, 'checked' => $today];
}

/**
 * Resolve lat/lng for a published event. Cached in data/community-geo.json.
 * Falls back to a town-center pin (approx) when Nominatim cannot place the address.
 */
function submit_geocode_item(array $item, array &$cache, bool $allowNet = true): array {
    $id = (string)($item['id'] ?? '');
    $city = (string)($item['city'] ?? '');
    $query = submit_geo_query((string)($item['location'] ?? ''), $city);
    $hit = $cache[$id] ?? null;
    $today = (new DateTimeImmutable('now', new DateTimeZone(POLL_TZ)))->format('Y-m-d');
    if (is_array($hit) && isset($hit['lat']) && $hit['lat'] !== null && ($query === '' || ($hit['query'] ?? '') === $query || ($hit['query'] ?? '') === '')) {
        return $hit;
    }
    if ($query !== '' && $allowNet) {
        $key = strtolower(preg_replace('/\s+/', ' ', $query));
        // Reuse a positive hit already stored under another id for the same query.
        foreach ($cache as $prev) {
            if (is_array($prev) && ($prev['lat'] ?? null) !== null && strtolower(preg_replace('/\s+/', ' ', (string)($prev['query'] ?? ''))) === $key) {
                $prev['query'] = $query;
                $cache[$id] = $prev;
                return $prev;
            }
        }
        if (is_array($hit) && ($hit['lat'] ?? null) === null && ($hit['query'] ?? '') === $query) {
            $age = 0;
            try {
                $age = (new DateTimeImmutable($today))->diff(new DateTimeImmutable((string)($hit['checked'] ?? $today)))->days;
            } catch (Throwable $e) {
                $age = 0;
            }
            if ($age < 14) {
                $query = ''; // skip net; fall through to town center
            } else {
                $got = submit_nominatim($query);
                if ($got !== null) {
                    $cache[$id] = $got;
                    $hit = $got;
                }
            }
        } else {
            $got = submit_nominatim($query);
            if ($got !== null) {
                $cache[$id] = $got;
                $hit = $got;
            }
        }
    }
    if (is_array($hit) && ($hit['lat'] ?? null) !== null) {
        return $hit;
    }
    $center = SUBMIT_TOWN_CENTERS[$city] ?? SUBMIT_TOWN_CENTERS['geneva'];
    $fallback = ['lat' => $center['lat'], 'lng' => $center['lng'], 'approx' => true, 'town' => $center['town'], 'query' => $query, 'checked' => $today];
    $cache[$id] = $fallback;
    return $fallback;
}

/** Geocode every live event and attach lat/lng/approx on those rows. Persists the cache. */
function submit_attach_geo(array $rows, bool $allowNet = true): array {
    $cache = submit_load_geo();
    $changed = false;
    foreach ($rows as $i => $row) {
        if (($row['kind'] ?? '') !== 'event') {
            continue;
        }
        $before = $cache[(string)$row['id']] ?? null;
        $hit = submit_geocode_item($row, $cache, $allowNet);
        if ($before !== $hit) {
            $changed = true;
        }
        if (($hit['lat'] ?? null) !== null) {
            $rows[$i]['lat'] = $hit['lat'];
            $rows[$i]['lng'] = $hit['lng'];
            $rows[$i]['approx'] = !empty($hit['approx']);
            if (!empty($hit['town'])) {
                $rows[$i]['geo_town'] = $hit['town'];
            }
        }
    }
    if ($changed || !is_file(submit_geo_path())) {
        submit_save_geo($cache);
    }
    return $rows;
}

/** Shape a community event for the Events Map and event-ics.php (same fields as data/events.json). */
function submit_map_event(array $item): ?array {
    if (($item['kind'] ?? '') !== 'event' || empty($item['starts'])) {
        return null;
    }
    $starts = (string)$item['starts'];
    if (!preg_match('/^\d{4}-\d{2}-\d{2}(?:T\d{2}:\d{2})/', $starts)) {
        return null;
    }
    $allDay = !preg_match('/T\d{2}:\d{2}/', $starts);
    $loc = trim((string)($item['location'] ?? ''));
    $loc = (string)preg_replace('/\s+[-–—]\s+[A-Za-z][^-]*$/', '', $loc);
    $venue = $loc;
    $address = $loc;
    if (preg_match('/^([^,]+),\s+(\d[\s\S]*)$/', $loc, $m)) {
        $venue = trim($m[1]);
        $address = trim($m[2]);
    }
    $cats = [
        'schools' => 'Schools',
        'parks' => 'Parks & Nature',
        'forest-preserve' => 'Parks & Nature',
        'library' => 'Library',
    ];
    $city = (string)($item['city'] ?? '');
    $town = SUBMIT_CITIES[$city] ?? '';
    if ($town === 'All three cities') {
        $town = (string)($item['geo_town'] ?? 'Geneva');
    }
    if ($town === '') {
        $town = (string)($item['geo_town'] ?? 'Geneva');
    }
    $org = trim((string)($item['org'] ?? ''));
    return [
        'id' => 'c' . (int)$item['id'],
        'title' => (string)$item['title'],
        'start' => $starts,
        'end' => null,
        'all_day' => $allDay,
        'time_listed' => !$allDay,
        'venue' => $venue !== '' ? $venue : $town,
        'address' => $address,
        'lat' => isset($item['lat']) ? (float)$item['lat'] : null,
        'lng' => isset($item['lng']) ? (float)$item['lng'] : null,
        'approx' => !empty($item['approx']),
        'town' => $town,
        'url' => (string)($item['link'] ?? ''),
        'source' => $org !== '' ? 'Reader submitted · ' . $org : 'Reader submitted',
        'description' => (string)($item['description'] ?? ''),
        'family_friendly' => false,
        'free' => false,
        'category' => $cats[$item['section'] ?? ''] ?? 'Community',
        'submitted' => true,
    ];
}


/** Rewrite /data/community.json atomically. Returns the row count. */
function submit_write_json(PDO $pdo): int {
    $now = poll_now();
    $rows = submit_attach_geo(submit_live_rows($pdo, $now));
    $payload = json_encode(['updated' => $now->format(DATE_ATOM), 'items' => $rows], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
    $path = submit_json_path();
    if (!is_dir(dirname($path))) {
        @mkdir(dirname($path), 0755, true);
    }
    $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (file_put_contents($tmp, (string)$payload, LOCK_EX) === false || !rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('could not write community.json');
    }
    @chmod($path, 0644);
    return count($rows);
}
