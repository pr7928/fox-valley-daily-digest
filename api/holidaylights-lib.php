<?php
/**
 * Shared helpers for the Holiday Lights map (/holiday-lights/).
 * Neighbors list a Christmas or Halloween light display in Batavia, Geneva or St. Charles (Mill Creek, north and south of Fabyan Parkway, counts as Geneva), either by exact address or
 * by street and town only. A submission is stored as:
 *   new     = screened clean, location checked server-side (geocoded inside the chosen town); waits for the
 *             reader-submissions routine to look at the text and photo (then `holiday_lights.py approve`) or hold it.
 *   held    = the family-friendly screen flagged it, or the location could not be placed; reported to Paul.
 *   published / rejected / removed (the submitter used the private removal link, or Paul took it down).
 * Only "published" rows in season are public. The submitter's email and name are NEVER public (no name is collected).
 * Wakes the reader-submissions routine (event holidaylights.submitted). The only email sent is the submitter's own
 * private removal link, through the site's mail switch (logged only while the switch is off).
 */
declare(strict_types=1);

require_once __DIR__ . '/volunteer-lib.php';      // poll, vl_clean, vl_screen, vl_is_test, webhook plumbing
require_once __DIR__ . '/photo-lib.php';          // sniff + re-encode (EXIF stripped, 1600 px + thumb)
require_once __DIR__ . '/building-lib.php';       // building_write_webp()
require_once __DIR__ . '/newsletters-lib.php';    // nl_send_mail() (private removal link)

const HL_TOWNS = ['batavia' => 'Batavia', 'geneva' => 'Geneva', 'st-charles' => 'St. Charles'];
const HL_HOLIDAYS = ['christmas' => 'Christmas', 'halloween' => 'Halloween'];
/** Default seasons (month, day). The site build writes data/holiday-lights-config.json from holiday_lights.py SEASONS; that file wins. */
const HL_SEASONS_DEFAULT = [
    'christmas' => ['start' => [11, 15], 'end' => [1, 6]],
    'halloween' => ['start' => [10, 1], 'end' => [11, 1]],
];
const HL_LEAD_DAYS = 30;           // a holiday can take listings this many days before its season opens
const HL_DESC_MAX = 300;
const HL_VIEW_MAX = 160;
const HL_STREET_MAX = 100;
const HL_CROSS_MAX = 60;
const HL_ADDR_MAX = 120;
const HL_EMAIL_MAX = 120;
const HL_MUSIC_MAX = 40;
const HL_DONATE_MAX = 100;
const HL_PER_DAY = 3;
const HL_BURST_MAX = 5;
const HL_BURST_WINDOW = 3600;
const HL_PHOTO_MAX_BYTES = 10485760;
const HL_PHOTO_MIN_EDGE = 300;
const HL_HOOD_NAME_MAX = 60;
const HL_HOOD_MIN_PTS = 3;
const HL_HOOD_MAX_PTS = 30;
const HL_HOOD_MAX_M2 = 2500000;     // about 2.5 square km
const HL_HOOD_MIN_M2 = 1500;        // too small to be an area (a line or a dot)
const HL_TOWN_TOL_M = 250;          // a point this close to the chosen town's edge still counts as in town
const HL_PIN_MISMATCH_M = 600;      // exact address vs dropped pin farther apart than this is held for a look
const HL_STATUSES = ['new', 'published', 'held', 'rejected', 'removed'];
const HL_SITE = 'https://foxvalleydailydigest.com';
const HL_BOUNDS = ['s' => 41.80, 'n' => 41.99, 'w' => -88.45, 'e' => -88.20];
const HL_THANKS = "Thank you! We'll check the location and look over your listing, then add it to the Holiday Lights map. Keep your private removal link: it lets you take the listing down any time.";
const HL_HELD_THANKS = "Thank you! Your listing was received and is waiting for a quick review before it can go on the map. Keep your private removal link: it lets you take the listing down any time.";
const HL_REPORT_THANKS = "Thank you. Your request was received and will be reviewed. Nothing changes on the map until we have looked at it.";

function hl_init_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS holiday_lights (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        holiday VARCHAR(12) NOT NULL,
        town VARCHAR(16) NOT NULL,
        mode VARCHAR(8) NOT NULL DEFAULT 'exact',
        address VARCHAR(120) NULL,
        street VARCHAR(100) NULL,
        cross_street VARCHAR(60) NULL,
        label VARCHAR(140) NOT NULL,
        description VARCHAR(300) NOT NULL,
        viewing VARCHAR(160) NOT NULL DEFAULT '',
        x_music VARCHAR(40) NULL,
        x_donation VARCHAR(100) NULL,
        x_walk TINYINT(1) NOT NULL DEFAULT 0,
        lat DOUBLE NULL,
        lng DOUBLE NULL,
        precision_kind VARCHAR(8) NOT NULL DEFAULT 'street',
        geo_town VARCHAR(16) NULL,
        photo_ref CHAR(16) NULL,
        file_sha CHAR(64) NULL,
        width INT UNSIGNED NOT NULL DEFAULT 0,
        height INT UNSIGNED NOT NULL DEFAULT 0,
        contact_email VARCHAR(120) NOT NULL,
        removal_hash CHAR(64) NOT NULL,
        season_year SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        ip_hash CHAR(64) NOT NULL,
        status VARCHAR(12) NOT NULL DEFAULT 'new',
        hold_reason VARCHAR(240) NULL,
        verify_note VARCHAR(400) NULL,
        is_test TINYINT(1) NOT NULL DEFAULT 0,
        webhook_fired_at DATETIME NULL DEFAULT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        published_at DATETIME NULL DEFAULT NULL,
        removed_at DATETIME NULL DEFAULT NULL,
        KEY idx_hl_status (status, created_at),
        KEY idx_hl_ip (ip_hash, created_at),
        KEY idx_hl_removal (removal_hash),
        KEY idx_hl_sha (file_sha)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS holiday_light_reports (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        ref VARCHAR(60) NOT NULL,
        reason VARCHAR(20) NOT NULL,
        details VARCHAR(400) NOT NULL DEFAULT '',
        contact_email VARCHAR(120) NULL,
        ip_hash CHAR(64) NOT NULL,
        status VARCHAR(12) NOT NULL DEFAULT 'new',
        note VARCHAR(240) NULL,
        is_test TINYINT(1) NOT NULL DEFAULT 0,
        webhook_fired_at DATETIME NULL DEFAULT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_hlr_status (status, created_at),
        KEY idx_hlr_ip (ip_hash, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS holiday_light_geo (
        qkey CHAR(40) NOT NULL PRIMARY KEY,
        query VARCHAR(200) NOT NULL,
        result TEXT NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    try {
        $pdo->exec("ALTER TABLE holiday_lights ADD COLUMN cross_street VARCHAR(60) NULL AFTER street");
    } catch (Throwable $e) { /* already present on existing databases */ }
    foreach (["ALTER TABLE holiday_lights ADD COLUMN area_json TEXT NULL",
              "ALTER TABLE holiday_lights ADD COLUMN pin_used TINYINT(1) NOT NULL DEFAULT 0"] as $alter) {
        try { $pdo->exec($alter); } catch (Throwable $e) { /* already present */ }
    }
}

/* ------------------------------------------------------------------ seasons */

function hl_seasons(): array {
    static $cfg = null;
    if ($cfg !== null) return $cfg;
    $cfg = HL_SEASONS_DEFAULT;
    $doc = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    $path = ($doc !== '' ? $doc : dirname(__DIR__)) . '/data/holiday-lights-config.json';
    $raw = is_readable($path) ? json_decode((string)file_get_contents($path), true) : null;
    foreach ((array)($raw['seasons'] ?? []) as $k => $s) {
        if (isset(HL_HOLIDAYS[$k]) && is_array($s['start'] ?? null) && is_array($s['end'] ?? null)
            && count($s['start']) === 2 && count($s['end']) === 2) {
            $cfg[$k] = ['start' => array_map('intval', $s['start']), 'end' => array_map('intval', $s['end'])];
        }
    }
    return $cfg;
}

/** [start, end] dates (Y-m-d strings) of the season that starts in $year. */
function hl_season_span(string $holiday, int $year): array {
    $s = hl_seasons()[$holiday];
    $endYear = ($s['end'][0] < $s['start'][0]) ? $year + 1 : $year;
    return [sprintf('%04d-%02d-%02d', $year, $s['start'][0], $s['start'][1]), sprintf('%04d-%02d-%02d', $endYear, $s['end'][0], $s['end'][1])];
}

/** Season start-year that is in season today, or (with $lead) opens within HL_LEAD_DAYS; null when neither. */
function hl_season_year(string $holiday, DateTimeImmutable $now, bool $lead = false): ?int {
    if (!isset(HL_HOLIDAYS[$holiday])) return null;
    $today = $now->format('Y-m-d');
    $y = (int)$now->format('Y');
    foreach ([$y, $y - 1] as $cand) {
        [$a, $b] = hl_season_span($holiday, $cand);
        if ($today >= $a && $today <= $b) return $cand;
    }
    if ($lead) {
        foreach ([$y, $y + 1] as $cand) {
            [$a] = hl_season_span($holiday, $cand);
            $from = (new DateTimeImmutable($a, $now->getTimezone()))->modify('-' . HL_LEAD_DAYS . ' days')->format('Y-m-d');
            if ($today >= $from && $today < $a) return $cand;
        }
    }
    return null;
}

/* ------------------------------------------------------------------ geocoding (Nominatim, cached, 1 request per second) */

function hl_norm_town(string $v): string {
    $v = trim(str_ireplace(['Saint ', 'St ', 'St. '], 'St. ', $v . ' '));
    $v = trim($v);
    foreach (HL_TOWNS as $slug => $name) {
        if (strcasecmp($v, $name) === 0) return $slug;
    }
    return '';
}

function hl_street_variants(string $street): array {
    $s = trim(preg_replace('/\s+/', ' ', $street) ?? '');
    $out = [$s];
    $ord = ['first' => '1st', 'second' => '2nd', 'third' => '3rd', 'fourth' => '4th', 'fifth' => '5th', 'sixth' => '6th', 'seventh' => '7th',
            'eighth' => '8th', 'ninth' => '9th', 'tenth' => '10th', 'eleventh' => '11th', 'twelfth' => '12th'];
    $n = $s;
    foreach ($ord as $w => $d) $n = preg_replace('/\b' . $w . '\b/i', $d, $n) ?? $n;
    $abbr = ['Street' => 'St', 'Avenue' => 'Ave', 'Road' => 'Rd', 'Drive' => 'Dr', 'Lane' => 'Ln', 'Court' => 'Ct', 'Boulevard' => 'Blvd', 'Place' => 'Pl', 'Circle' => 'Cir', 'Terrace' => 'Ter', 'Parkway' => 'Pkwy'];
    $nn = $n;
    foreach ($abbr as $w => $d) $nn = preg_replace('/\b' . $w . '\b/i', $d, $nn) ?? $nn;
    foreach ([$n, $nn, $s] as $v) if (!in_array($v, $out, true)) $out[] = $v;
    return $out;
}

function hl_nominatim_throttle(): void {
    $dir = sys_get_temp_dir();
    $f = @fopen($dir . '/fvdd-hl-nominatim.lock', 'c+');
    if (!$f) { usleep(1100000); return; }
    @flock($f, LOCK_EX);
    $last = (float)trim((string)stream_get_contents($f));
    $wait = 1.1 - (microtime(true) - $last);
    if ($wait > 0) usleep((int)($wait * 1000000));
    ftruncate($f, 0); rewind($f); fwrite($f, (string)microtime(true));
    @flock($f, LOCK_UN); fclose($f);
}

/** One Nominatim search. Returns list of candidates, or null when the service could not be reached (never cached). */
function hl_nominatim(string $q): ?array {
    hl_nominatim_throttle();
    $url = 'https://nominatim.openstreetmap.org/search?' . http_build_query([
        'q' => $q, 'format' => 'jsonv2', 'addressdetails' => 1, 'limit' => 10, 'countrycodes' => 'us',
        'viewbox' => '-88.45,41.99,-88.20,41.80',
    ]);
    $ctx = stream_context_create([
        'http' => ['method' => 'GET', 'timeout' => 12,
            'header' => "User-Agent: FoxValleyDailyDigest/1.0 (https://foxvalleydailydigest.com/holiday-lights/)\r\nAccept: application/json\r\nAccept-Language: en\r\n"],
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
    ]);
    $raw = @file_get_contents($url, false, $ctx);
    if ($raw === false || $raw === '') return null;
    $rows = json_decode($raw, true);
    if (!is_array($rows)) return null;
    $out = [];
    foreach ($rows as $r) {
        $addr = is_array($r['address'] ?? null) ? $r['address'] : [];
        $town = '';
        foreach (['city', 'town', 'village', 'municipality', 'hamlet'] as $k) {
            if (!empty($addr[$k])) { $town = (string)$addr[$k]; break; }
        }
        $out[] = ['lat' => (float)($r['lat'] ?? 0), 'lng' => (float)($r['lon'] ?? 0), 'category' => (string)($r['category'] ?? ''),
                  'type' => (string)($r['type'] ?? ''), 'addresstype' => (string)($r['addresstype'] ?? ''),
                  'town_raw' => $town, 'town' => hl_norm_town($town), 'house' => (string)($addr['house_number'] ?? ''),
                  'road' => (string)($addr['road'] ?? '')];
    }
    return $out;
}

function hl_geo_cached(PDO $pdo, string $q): ?array {
    $key = sha1(strtolower($q));
    $st = $pdo->prepare('SELECT result FROM holiday_light_geo WHERE qkey = ?');
    $st->execute([$key]);
    $v = $st->fetchColumn();
    if ($v === false) return null;
    $d = json_decode((string)$v, true);
    return is_array($d) ? $d : null;
}

function hl_geo_search(PDO $pdo, string $q): ?array {
    $hit = hl_geo_cached($pdo, $q);
    if ($hit !== null) return $hit;
    $res = hl_nominatim($q);
    if ($res === null) return null;
    $pdo->prepare('REPLACE INTO holiday_light_geo (qkey, query, result) VALUES (?,?,?)')->execute([sha1(strtolower($q)), mb_substr($q, 0, 200), json_encode($res)]);
    return $res;
}

/**
 * Place a location. $mode 'exact' (house address) or 'street'. Returns
 *   ['ok'=>true,'lat','lng','precision'=>'exact'|'street','town'=>slug]
 *   ['ok'=>false,'code'=>'outside'|'wrongtown'|'notfound'|'unavailable','town'=>slug|'' ,'message'=>...]
 */
/** Intersection query strings for Nominatim (unique, capped). */
function hl_intersection_queries(string $street, string $cross, string $townName): array {
    $suffix = ', ' . $townName . ', IL';
    $out = [];
    foreach (hl_street_variants($street) as $s) {
        foreach (hl_street_variants($cross) as $c) {
            foreach ([$s . ' & ' . $c, $c . ' & ' . $s, $s . ' and ' . $c] as $q) {
                $full = $q . $suffix;
                if (!in_array($full, $out, true)) $out[] = $full;
            }
        }
    }
    return array_slice($out, 0, 8);
}

/**
 * Try to place a street-and-cross-street intersection in the chosen town.
 * Returns the same shape as hl_geocode. A miss is code 'notfound' so the caller can fall back to the street.
 */
function hl_geocode_intersection(PDO $pdo, string $street, string $cross, string $townSlug): array {
    $townName = HL_TOWNS[$townSlug];
    $seen = false;
    foreach (hl_intersection_queries($street, $cross, $townName) as $q) {
        $res = hl_geo_search($pdo, $q);
        if ($res === null) continue;
        $seen = true;
        foreach ($res as $c) {
            if ($c['lat'] < HL_BOUNDS['s'] || $c['lat'] > HL_BOUNDS['n'] || $c['lng'] < HL_BOUNDS['w'] || $c['lng'] > HL_BOUNDS['e']) continue;
            $mc = hl_mill_creek_counts((float)$c['lat'], (float)$c['lng'], $street, $street, $cross, $townSlug);
            if ($mc) {
                if ($townSlug !== 'geneva') continue;
            } elseif ($c['town'] !== $townSlug) {
                continue;
            }
            return ['ok' => true, 'lat' => round($c['lat'], 6), 'lng' => round($c['lng'], 6), 'precision' => 'street', 'town' => $townSlug, 'intersection' => true];
        }
    }
    return ['ok' => false, 'code' => $seen ? 'notfound' : 'unavailable', 'town' => '', 'message' => ''];
}

/**
 * Place a location. $mode 'exact' (house address) or 'street'. Optional $cross is a nearest cross street
 * used only in street mode: the pin is placed at the intersection when Nominatim can find it, otherwise
 * on the street. Returns
 *   ['ok'=>true,'lat','lng','precision'=>'exact'|'street','town'=>slug, 'intersection'=>bool]
 *   ['ok'=>false,'code'=>'outside'|'wrongtown'|'notfound'|'unavailable','town'=>slug|'' ,'message'=>...]
 */
function hl_geocode(PDO $pdo, string $mode, string $line, string $townSlug, string $cross = ''): array {
    $townName = HL_TOWNS[$townSlug];
    if ($mode !== 'exact' && $cross !== '') {
        $hit = hl_geocode_intersection($pdo, $line, $cross, $townSlug);
        if ($hit['ok']) return $hit;
        // Intersection not found (or outside the town): fall back to the street midpoint.
    }
    $seen = false;   // service answered at least once
    $other = '';     // a different valid town the location seems to be in
    $outside = false;
    $queries = [];
    foreach (hl_street_variants($line) as $v) $queries[] = $v . ', ' . $townName . ', IL';
    foreach ($queries as $q) {
        $res = hl_geo_search($pdo, $q);
        if ($res === null) continue;
        $seen = true;
        foreach ($res as $c) {
            if ($c['lat'] < HL_BOUNDS['s'] || $c['lat'] > HL_BOUNDS['n'] || $c['lng'] < HL_BOUNDS['w'] || $c['lng'] > HL_BOUNDS['e']) { $outside = true; continue; }
            $mc = hl_mill_creek_counts((float)$c['lat'], (float)$c['lng'], $line, $line, $cross, $townSlug);
            if ($mc) {
                if ($townSlug !== 'geneva') { $other = 'geneva'; continue; }
            } else {
                if ($c['town'] === '') { if ($c['town_raw'] !== '') $outside = true; continue; }
                if ($c['town'] !== $townSlug) { $other = $c['town']; continue; }
            }
            $isHouse = in_array($c['addresstype'], ['house', 'building', 'place', 'amenity', 'shop', 'tourism', 'leisure', 'office', 'craft'], true)
                || $c['house'] !== '' || $c['category'] === 'building';
            if ($mode === 'street' && $c['category'] !== 'highway') continue;
            $precision = ($mode === 'exact' && $isHouse) ? 'exact' : 'street';
            return ['ok' => true, 'lat' => round($c['lat'], 6), 'lng' => round($c['lng'], 6), 'precision' => $precision, 'town' => $townSlug];
        }
    }
    if (!$seen) return ['ok' => false, 'code' => 'unavailable', 'town' => '', 'message' => 'We could not reach the map service just now.'];
    if ($other !== '') return ['ok' => false, 'code' => 'wrongtown', 'town' => $other, 'message' => 'That location looks like it is in ' . HL_TOWNS[$other] . ', not ' . $townName . '.'];
    if ($outside) return ['ok' => false, 'code' => 'outside', 'town' => '', 'message' => 'Holiday Lights lists displays in Batavia, Geneva and St. Charles only, and that location looks like it is somewhere else.'];
    return ['ok' => false, 'code' => 'notfound', 'town' => '', 'message' => 'We could not find that ' . ($mode === 'exact' ? 'address' : 'street') . ' in ' . $townName . '. Please check the spelling.'];
}

/* ------------------------------------------------------------------ map placement: pins and neighborhood outlines */

/** data/holiday-lights-towns.json: municipal rings plus the Mill Creek allowed area. */
function hl_towns_file(): ?array {
    static $raw = false;
    if ($raw !== false) return $raw;
    $path = hl_docroot() . '/data/holiday-lights-towns.json';
    $j = is_readable($path) ? json_decode((string)file_get_contents($path), true) : null;
    $raw = is_array($j) ? $j : null;
    return $raw;
}

/** Municipal boundaries (OpenStreetMap): ['towns' => slug => [ring => [[lat,lng],...]]]. */
function hl_towns_geo(): ?array {
    $f = hl_towns_file();
    return (is_array($f) && is_array($f['towns'] ?? null)) ? $f['towns'] : null;
}

/** Mill Creek subdivision (Kane County SSA + plats). Every address here is treated as Geneva. */
function hl_mill_creek(): ?array {
    static $mc = false;
    if ($mc !== false) return $mc;
    $f = hl_towns_file();
    $m = is_array($f) ? ($f['mill_creek'] ?? null) : null;
    $mc = (is_array($m) && is_array($m['rings'] ?? null) && $m['rings']) ? $m : null;
    return $mc;
}

function hl_in_mill_creek(float $lat, float $lng, float $tolM = 80.0): bool {
    $m = hl_mill_creek();
    if ($m === null) return false;
    foreach ($m['rings'] as $ring) {
        if (is_array($ring) && hl_in_ring($lat, $lng, $ring)) return true;
    }
    if ($tolM > 0) {
        foreach ($m['rings'] as $ring) {
            if (is_array($ring) && hl_ring_dist_m($lat, $lng, $ring) <= $tolM) return true;
        }
    }
    return false;
}

function hl_in_official_town(float $lat, float $lng, string $slug): bool {
    $g = hl_towns_geo();
    if ($g === null || !isset($g[$slug])) return false;
    foreach ($g[$slug] as $ring) if (hl_in_ring($lat, $lng, $ring)) return true;
    return false;
}

function hl_street_key(string $s): string {
    $s = strtolower(trim(preg_replace('/\s+/', ' ', $s) ?? ''));
    $s = str_replace(['.', ',', '#'], ' ', $s);
    $abbr = [
        'street' => 'st', 'avenue' => 'ave', 'road' => 'rd', 'drive' => 'dr',
        'lane' => 'ln', 'court' => 'ct', 'boulevard' => 'blvd', 'place' => 'pl',
        'circle' => 'cir', 'terrace' => 'ter', 'parkway' => 'pkwy', 'square' => 'sq',
        'alley' => 'aly',
    ];
    foreach ($abbr as $w => $d) $s = preg_replace('/\b' . $w . '\b/', $d, $s) ?? $s;
    return trim(preg_replace('/\s+/', ' ', $s) ?? '');
}

function hl_haystack_has_mill_creek_street(string $hay): bool {
    $m = hl_mill_creek();
    if ($m === null) return false;
    $h = hl_street_key($hay);
    if ($h === '') return false;
    $keys = [];
    foreach (($m['streets'] ?? []) as $s) {
        $k = hl_street_key((string)$s);
        if ($k !== '') $keys[$k] = true;
    }
    if (isset($keys[$h])) return true;
    foreach ($keys as $k => $_) {
        if (strlen($k) < 6) continue;
        if (preg_match('/\b' . preg_quote($k, '/') . '\b/', $h)) return true;
    }
    if (preg_match('/\bmill creek (dr|cir|blvd)\b/', $h)) return true;
    return false;
}

/** Street-name / "Mill Creek" / 60134 fallback when geocoding is off. Tight: does not match everywhere. */
function hl_mill_creek_text(string $line, string $street = '', string $cross = '', string $townSlug = ''): bool {
    $hay = trim($line . ' ' . $street . ' ' . $cross);
    if ($hay === '') return false;
    $hasStreet = hl_haystack_has_mill_creek_street($hay);
    $hasWords = (bool)preg_match('/\bmill\s*creek\b/i', $hay);
    $hasZip = false;
    $m = hl_mill_creek();
    foreach (($m['zips'] ?? ['60134']) as $z) {
        if ($z !== '' && preg_match('/\b' . preg_quote((string)$z, '/') . '\b/', $hay)) { $hasZip = true; break; }
    }
    if ($hasStreet) return true;
    if ($hasWords && ($townSlug === 'geneva' || $hasZip)) return true;
    return false;
}

/**
 * A point (or slightly-off geocode of a Mill Creek address) that should count as Geneva.
 * Never overrides a point clearly inside the official Batavia or St. Charles city limits.
 */
function hl_mill_creek_counts(float $lat, float $lng, string $line = '', string $street = '', string $cross = '', string $townSlug = ''): bool {
    if ($lat < HL_BOUNDS['s'] || $lat > HL_BOUNDS['n'] || $lng < HL_BOUNDS['w'] || $lng > HL_BOUNDS['e']) return false;
    if (hl_in_mill_creek($lat, $lng)) return true;
    if (!hl_mill_creek_text($line, $street, $cross, $townSlug)) return false;
    if (hl_in_official_town($lat, $lng, 'batavia') || hl_in_official_town($lat, $lng, 'st-charles')) return false;
    $m = hl_mill_creek();
    if ($m === null) return false;
    $minLat = 90.0; $maxLat = -90.0; $minLng = 180.0; $maxLng = -180.0;
    foreach ($m['rings'] as $ring) {
        foreach ($ring as $p) {
            $minLat = min($minLat, (float)$p[0]); $maxLat = max($maxLat, (float)$p[0]);
            $minLng = min($minLng, (float)$p[1]); $maxLng = max($maxLng, (float)$p[1]);
        }
    }
    $pad = 0.003; // about 300 m, only used with the street/"Mill Creek" text fallback
    return $lat >= $minLat - $pad && $lat <= $maxLat + $pad && $lng >= $minLng - $pad && $lng <= $maxLng + $pad;
}


function hl_in_ring(float $lat, float $lng, array $ring): bool {
    $in = false;
    $n = count($ring);
    for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) {
        $yi = (float)$ring[$i][0]; $xi = (float)$ring[$i][1];
        $yj = (float)$ring[$j][0]; $xj = (float)$ring[$j][1];
        if ((($yi > $lat) !== ($yj > $lat)) && ($lng < ($xj - $xi) * ($lat - $yi) / (($yj - $yi) ?: 1e-12) + $xi)) $in = !$in;
    }
    return $in;
}

/** Distance in meters from a point to the nearest edge of a ring. */
function hl_ring_dist_m(float $lat, float $lng, array $ring): float {
    $kx = 111320.0 * cos(deg2rad($lat)); $ky = 110540.0;
    $best = INF;
    $n = count($ring);
    for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) {
        $ax = ((float)$ring[$j][1] - $lng) * $kx; $ay = ((float)$ring[$j][0] - $lat) * $ky;
        $bx = ((float)$ring[$i][1] - $lng) * $kx; $by = ((float)$ring[$i][0] - $lat) * $ky;
        $dx = $bx - $ax; $dy = $by - $ay;
        $len2 = $dx * $dx + $dy * $dy;
        $t = $len2 > 0 ? max(0.0, min(1.0, -($ax * $dx + $ay * $dy) / $len2)) : 0.0;
        $px = $ax + $t * $dx; $py = $ay + $t * $dy;
        $d = sqrt($px * $px + $py * $py);
        if ($d < $best) $best = $d;
    }
    return $best;
}

/**
 * Is this point in the chosen town (or within HL_TOWN_TOL_M of its edge)?
 * Returns ['ok'=>true] | ['ok'=>true,'unverified'=>true] (no boundary file) | ['ok'=>false,'code'=>'wrongtown'|'outside','town'=>slug,'message'=>...]
 */
function hl_point_check(float $lat, float $lng, string $townSlug): array {
    if ($lat < HL_BOUNDS['s'] || $lat > HL_BOUNDS['n'] || $lng < HL_BOUNDS['w'] || $lng > HL_BOUNDS['e']) {
        return ['ok' => false, 'code' => 'outside', 'town' => '', 'message' => 'Holiday Lights lists displays in Batavia, Geneva and St. Charles only, and part of what you marked on the map looks like it is somewhere else.'];
    }
    if (hl_in_mill_creek($lat, $lng)) {
        if ($townSlug === 'geneva') return ['ok' => true];
        return ['ok' => false, 'code' => 'wrongtown', 'town' => 'geneva', 'message' => 'Part of what you marked on the map looks like it is in Geneva (Mill Creek), not ' . HL_TOWNS[$townSlug] . '. Please choose Geneva, or keep everything inside one town.'];
    }
    $g = hl_towns_geo();
    if ($g === null || !isset($g[$townSlug])) return ['ok' => true, 'unverified' => true];
    foreach ($g[$townSlug] as $ring) if (hl_in_ring($lat, $lng, $ring)) return ['ok' => true];
    foreach ($g as $slug => $rings) {
        if ($slug === $townSlug || !isset(HL_TOWNS[$slug])) continue;
        foreach ($rings as $ring) {
            if (hl_in_ring($lat, $lng, $ring)) {
                return ['ok' => false, 'code' => 'wrongtown', 'town' => $slug, 'message' => 'Part of what you marked on the map looks like it is in ' . HL_TOWNS[$slug] . ', not ' . HL_TOWNS[$townSlug] . '. Please choose the right town, or keep everything inside one town.'];
            }
        }
    }
    foreach ($g[$townSlug] as $ring) if (hl_ring_dist_m($lat, $lng, $ring) <= HL_TOWN_TOL_M) return ['ok' => true];
    return ['ok' => false, 'code' => 'outside', 'town' => '', 'message' => 'Part of what you marked on the map looks like it is outside ' . HL_TOWNS[$townSlug] . '. Holiday Lights lists displays in Batavia, Geneva and St. Charles only.'];
}

/** Parse a dropped pin. Returns [lat, lng] or null when absent; throws InvalidArgumentException when present but bad. */
function hl_parse_pin($latRaw, $lngRaw): ?array {
    $latRaw = trim((string)$latRaw); $lngRaw = trim((string)$lngRaw);
    if ($latRaw === '' && $lngRaw === '') return null;
    if (!is_numeric($latRaw) || !is_numeric($lngRaw)) throw new InvalidArgumentException('The pin on the map did not come through. Please drop it again.');
    return [round((float)$latRaw, 6), round((float)$lngRaw, 6)];
}

/** Parse a neighborhood outline from JSON [[lat,lng],...]. Returns list of [lat,lng] (6 decimals, repeated closing point dropped). Throws InvalidArgumentException with a reader-friendly message. */
function hl_parse_area(string $json): array {
    $d = json_decode($json, true);
    if (!is_array($d) || !isset($d[0]) || !is_array($d[0])) throw new InvalidArgumentException('Please outline the neighborhood on the map: tap at least three points around it, then choose Finish outline.');
    if (count($d) > HL_HOOD_MAX_PTS + 1) throw new InvalidArgumentException('That outline has too many points. Please use ' . HL_HOOD_MAX_PTS . ' or fewer.');
    $pts = [];
    foreach ($d as $p) {
        if (!is_array($p) || count($p) !== 2 || !is_numeric($p[0] ?? null) || !is_numeric($p[1] ?? null)) throw new InvalidArgumentException('The outline on the map did not come through. Please draw it again.');
        $lat = round((float)$p[0], 6); $lng = round((float)$p[1], 6);
        if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) throw new InvalidArgumentException('The outline on the map did not come through. Please draw it again.');
        if ($pts && $pts[count($pts) - 1] === [$lat, $lng]) continue;
        $pts[] = [$lat, $lng];
    }
    if (count($pts) > 1 && $pts[0] === $pts[count($pts) - 1]) array_pop($pts);
    if (count($pts) < HL_HOOD_MIN_PTS) throw new InvalidArgumentException('Please outline the neighborhood with at least three different points, then choose Finish outline.');
    if (count($pts) > HL_HOOD_MAX_PTS) throw new InvalidArgumentException('That outline has too many points. Please use ' . HL_HOOD_MAX_PTS . ' or fewer.');
    return $pts;
}

/** Local projection to meters around the polygon's first vertex. */
function hl_project(array $pts): array {
    $lat0 = (float)$pts[0][0]; $lng0 = (float)$pts[0][1];
    $kx = 111320.0 * cos(deg2rad($lat0)); $ky = 110540.0;
    return array_map(static fn($p) => [((float)$p[1] - $lng0) * $kx, ((float)$p[0] - $lat0) * $ky], $pts);
}

/** Polygon area in square meters. */
function hl_poly_area_m2(array $pts): float {
    $q = hl_project($pts); $n = count($q); $a = 0.0;
    for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) $a += $q[$j][0] * $q[$i][1] - $q[$i][0] * $q[$j][1];
    return abs($a) / 2.0;
}

/** Area centroid [lat, lng] (falls back to the vertex average for a degenerate shape). */
function hl_poly_centroid(array $pts): array {
    $q = hl_project($pts); $n = count($q); $a = 0.0; $cx = 0.0; $cy = 0.0;
    for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) {
        $f = $q[$j][0] * $q[$i][1] - $q[$i][0] * $q[$j][1];
        $a += $f; $cx += ($q[$j][0] + $q[$i][0]) * $f; $cy += ($q[$j][1] + $q[$i][1]) * $f;
    }
    $lat0 = (float)$pts[0][0]; $lng0 = (float)$pts[0][1];
    if (abs($a) < 1e-6) {
        $sy = array_sum(array_column($pts, 0)) / $n; $sx = array_sum(array_column($pts, 1)) / $n;
        return [round($sy, 6), round($sx, 6)];
    }
    $cx /= (3 * $a); $cy /= (3 * $a);
    return [round($lat0 + $cy / 110540.0, 6), round($lng0 + $cx / (111320.0 * cos(deg2rad($lat0))), 6)];
}

/** Basic self-intersection test: any two non-adjacent edges that cross. */
function hl_poly_self_intersects(array $pts): bool {
    $q = hl_project($pts); $n = count($q);
    $orient = static fn($a, $b, $c) => ($b[0] - $a[0]) * ($c[1] - $a[1]) - ($b[1] - $a[1]) * ($c[0] - $a[0]);
    for ($i = 0; $i < $n; $i++) {
        $a = $q[$i]; $b = $q[($i + 1) % $n];
        for ($j = $i + 1; $j < $n; $j++) {
            if ($j === $i || ($j + 1) % $n === $i || ($i + 1) % $n === $j) continue;
            $c = $q[$j]; $d = $q[($j + 1) % $n];
            $o1 = $orient($a, $b, $c); $o2 = $orient($a, $b, $d); $o3 = $orient($c, $d, $a); $o4 = $orient($c, $d, $b);
            if ((($o1 > 0) !== ($o2 > 0)) && (($o3 > 0) !== ($o4 > 0)) && $o1 != 0 && $o2 != 0 && $o3 != 0 && $o4 != 0) return true;
            if (abs($o1) < 1e-9 || abs($o2) < 1e-9 || abs($o3) < 1e-9 || abs($o4) < 1e-9) {
                // collinear touching counts when the segments overlap
                $on = static fn($p, $r, $s) => min($p[0], $r[0]) - 1e-9 <= $s[0] && $s[0] <= max($p[0], $r[0]) + 1e-9 && min($p[1], $r[1]) - 1e-9 <= $s[1] && $s[1] <= max($p[1], $r[1]) + 1e-9;
                if ((abs($o1) < 1e-9 && $on($a, $b, $c)) || (abs($o2) < 1e-9 && $on($a, $b, $d)) || (abs($o3) < 1e-9 && $on($c, $d, $a)) || (abs($o4) < 1e-9 && $on($c, $d, $b))) return true;
            }
        }
    }
    return false;
}

/** Validate a neighborhood outline for a town. Returns ['ok'=>true,'pts'=>..,'centroid'=>[lat,lng],'m2'=>float,'unverified'=>bool] or ['ok'=>false,'message'=>..]. */
function hl_check_area(string $json, string $townSlug): array {
    try { $pts = hl_parse_area($json); } catch (InvalidArgumentException $e) { return ['ok' => false, 'message' => $e->getMessage()]; }
    $m2 = hl_poly_area_m2($pts);
    if ($m2 > HL_HOOD_MAX_M2) return ['ok' => false, 'message' => 'That outline is too large for one neighborhood (the limit is about 2.5 square kilometers, roughly a mile across). Please outline a smaller area, or add a few separate neighborhoods.'];
    if (hl_poly_self_intersects($pts)) return ['ok' => false, 'message' => 'The outline crosses over itself. Please choose Clear and trace around the neighborhood without crossing lines.'];
    if ($m2 < HL_HOOD_MIN_M2) return ['ok' => false, 'message' => 'That outline is too small to be an area. Please spread the points out around the neighborhood.'];
    $centroid = hl_poly_centroid($pts);
    $unverified = false;
    foreach (array_merge($pts, [$centroid]) as $p) {
        $c = hl_point_check((float)$p[0], (float)$p[1], $townSlug);
        if (!$c['ok']) return ['ok' => false, 'message' => (string)$c['message']];
        if (!empty($c['unverified'])) $unverified = true;
    }
    return ['ok' => true, 'pts' => $pts, 'centroid' => $centroid, 'm2' => $m2, 'unverified' => $unverified];
}

function hl_distance_m(float $lat1, float $lng1, float $lat2, float $lng2): float {
    $kx = 111320.0 * cos(deg2rad(($lat1 + $lat2) / 2)); $ky = 110540.0;
    return sqrt((($lng2 - $lng1) * $kx) ** 2 + (($lat2 - $lat1) * $ky) ** 2);
}

/** Decoded outline stored on a row, or null. */
function hl_row_area(array $r): ?array {
    if ((string)($r['mode'] ?? '') !== 'hood' || empty($r['area_json'])) return null;
    $d = json_decode((string)$r['area_json'], true);
    return is_array($d) && count($d) >= HL_HOOD_MIN_PTS ? $d : null;
}

/* ------------------------------------------------------------------ rows */

function hl_docroot(): string {
    $doc = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    return $doc !== '' ? $doc : dirname(__DIR__);
}

function hl_photo_public(?string $ref, int $w, int $h): ?array {
    if (!$ref || !preg_match('/^[a-f0-9]{16}$/', $ref)) return null;
    $pub = hl_docroot() . '/images/holiday-lights';
    $full = is_file("$pub/$ref.webp") ? "/images/holiday-lights/$ref.webp" : (is_file("$pub/$ref.jpg") ? "/images/holiday-lights/$ref.jpg" : '');
    if ($full === '') return null;
    $thumb = is_file("$pub/$ref-thumb.webp") ? "/images/holiday-lights/$ref-thumb.webp" : (is_file("$pub/$ref-thumb.jpg") ? "/images/holiday-lights/$ref-thumb.jpg" : $full);
    return ['src' => $full, 'thumb' => $thumb, 'w' => $w, 'h' => $h];
}

/** Public row: never the email, name, IP, or removal token. */
function hl_public_row(array $r): array {
    return [
        'id' => 'c' . (int)$r['id'],
        'holiday' => (string)$r['holiday'],
        'town' => (string)$r['town'],
        'mode' => (string)($r['mode'] ?? '') === 'hood' ? 'neighborhood' : ((string)$r['precision_kind'] === 'exact' ? 'exact' : 'general'),
        'area' => hl_row_area($r),
        'label' => (string)$r['label'],
        'street' => trim((string)($r['street'] ?? '')),
        'cross' => trim((string)($r['cross_street'] ?? '')),
        'lat' => $r['lat'] === null ? null : (float)$r['lat'],
        'lng' => $r['lng'] === null ? null : (float)$r['lng'],
        'desc' => (string)$r['description'],
        'viewing' => (string)$r['viewing'],
        'music' => (string)($r['x_music'] ?? ''),
        'donation' => (string)($r['x_donation'] ?? ''),
        'walk' => (int)$r['x_walk'] === 1,
        'photo' => hl_photo_public($r['photo_ref'] ?? null, (int)$r['width'], (int)$r['height']),
        'season' => (int)$r['season_year'],
        'added' => substr((string)($r['published_at'] ?: $r['created_at']), 0, 10),
    ];
}

function hl_admin_row(array $r): array {
    return hl_public_row($r) + [
        'num' => (int)$r['id'],
        'status' => (string)$r['status'],
        'entry_mode' => (string)$r['mode'],
        'address' => (string)($r['address'] ?? ''),
        'street' => (string)($r['street'] ?? ''),
        'cross_street' => trim((string)($r['cross_street'] ?? '')),
        'has_photo' => !empty($r['photo_ref']),
        'kind' => (string)$r['mode'] === 'hood' ? 'neighborhood' : 'display',
        'pin_used' => (int)($r['pin_used'] ?? 0) === 1,
        'area_points' => ($a = hl_row_area($r)) ? count($a) : 0,
        'area_m2' => ($a ?? null) ? (int)round(hl_poly_area_m2($a)) : 0,
        'hold_reason' => (string)($r['hold_reason'] ?? ''),
        'verify_note' => (string)($r['verify_note'] ?? ''),
        'contact_email' => (string)($r['contact_email'] ?? ''),
        'is_test' => (int)($r['is_test'] ?? 0) === 1,
        'created_at' => (string)$r['created_at'],
    ];
}

function hl_live_rows(PDO $pdo): array {
    $st = $pdo->query("SELECT * FROM holiday_lights WHERE status = 'published' AND is_test = 0 AND lat IS NOT NULL ORDER BY town, label LIMIT 600");
    return array_map('hl_public_row', $st ? ($st->fetchAll(PDO::FETCH_ASSOC) ?: []) : []);
}

function hl_json_path(): string {
    return hl_docroot() . '/data/holiday-lights-community.json';
}

function hl_write_json(PDO $pdo): int {
    $rows = hl_live_rows($pdo);
    $payload = json_encode(['updated' => poll_now()->format(DATE_ATOM), 'items' => $rows],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
    $path = hl_json_path();
    if (!is_dir(dirname($path))) @mkdir(dirname($path), 0755, true);
    $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (file_put_contents($tmp, (string)$payload, LOCK_EX) === false || !rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('could not write holiday-lights-community.json');
    }
    @chmod($path, 0644);
    return count($rows);
}

/* ------------------------------------------------------------------ photos */

function hl_private_dir(): string {
    $doc = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    $cands = [];
    if ($doc !== '') $cands[] = dirname($doc) . '/fvdd-holiday-photos';
    $cands[] = __DIR__ . '/../private-uploads/holiday-photos';
    foreach ($cands as $dir) {
        if (!is_dir($dir)) @mkdir($dir, 0750, true);
        if (is_dir($dir) && is_writable($dir)) {
            $ht = $dir . '/.htaccess';
            if (!is_file($ht)) @file_put_contents($ht, "Require all denied\nDeny from all\nOptions -Indexes -ExecCGI\n");
            if (!is_file($dir . '/index.html')) @file_put_contents($dir . '/index.html', '');
            return $dir;
        }
    }
    throw new RuntimeException('no writable holiday photo store');
}

function hl_private_paths(string $ref): array {
    $dir = hl_private_dir();
    return [$dir . '/' . $ref . '-1600.jpg', $dir . '/' . $ref . '-thumb.jpg'];
}

function hl_public_dir(): string {
    $dir = hl_docroot() . '/images/holiday-lights';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $ht = $dir . '/.htaccess';
    if (!is_file($ht)) @file_put_contents($ht, "Options -Indexes -ExecCGI\n<IfModule mod_php.c>\nphp_flag engine off\n</IfModule>\nRemoveHandler .php .phtml .php3 .php4 .php5 .php7 .php8 .phar\nRemoveType .php .phtml .php3 .php4 .php5 .php7 .php8 .phar\n");
    if (!is_file($dir . '/index.html')) @file_put_contents($dir . '/index.html', '');
    if (!is_dir($dir) || !is_writable($dir)) throw new RuntimeException('no writable public holiday photo dir');
    return $dir;
}

function hl_publish_photo(string $ref): void {
    if (!preg_match('/^[a-f0-9]{16}$/', $ref)) return;
    [$web, $thumb] = hl_private_paths($ref);
    if (!is_file($web)) return;
    $pub = hl_public_dir();
    foreach ([[$web, "$pub/$ref"], [is_file($thumb) ? $thumb : $web, "$pub/$ref-thumb"]] as [$src, $base]) {
        if (!building_write_webp($src, $base . '.webp')) {
            @copy($src, $base . '.jpg');
            @chmod($base . '.jpg', 0644);
        } else {
            @chmod($base . '.webp', 0644);
        }
    }
}

function hl_unpublish_photo(?string $ref): void {
    if (!$ref || !preg_match('/^[a-f0-9]{16}$/', $ref)) return;
    foreach (glob(hl_docroot() . '/images/holiday-lights/' . $ref . '*') ?: [] as $p) @unlink($p);
}

function hl_delete_photo(?string $ref): void {
    if (!$ref || !preg_match('/^[a-f0-9]{16}$/', $ref)) return;
    hl_unpublish_photo($ref);
    try {
        foreach (hl_private_paths($ref) as $p) if (is_file($p)) @unlink($p);
    } catch (Throwable $e) { /* continue */ }
}

/* ------------------------------------------------------------------ removal + webhooks */

function hl_removal_url(string $token): string {
    return HL_SITE . '/api/holidaylights-remove.php?t=' . $token;
}

function hl_take_down(PDO $pdo, array $row, string $status = 'removed', ?string $note = null): void {
    hl_delete_photo($row['photo_ref'] ?? null);
    $pdo->prepare("UPDATE holiday_lights SET status = ?, removed_at = NOW(), published_at = NULL, photo_ref = NULL, hold_reason = COALESCE(?, hold_reason) WHERE id = ?")
        ->execute([$status, $note, (int)$row['id']]);
    try { hl_write_json($pdo); } catch (Throwable $e) { error_log('holiday lights json: ' . $e->getMessage()); }
}

/** Fire-and-forget wake (event holidaylights.submitted); once per row, never for TEST rows. $kind: listing | report */
function hl_queue_webhook(PDO $pdo, int $id, string $kind = 'listing'): void {
    try {
        aal_webhook_boot();
        $table = $kind === 'report' ? 'holiday_light_reports' : 'holiday_lights';
        $st = $pdo->prepare("SELECT is_test, status" . ($kind === 'report' ? '' : ', mode') . " FROM $table WHERE id = ?");
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row || (int)$row['is_test'] === 1) return;
        $claim = $pdo->prepare("UPDATE $table SET webhook_fired_at = ? WHERE id = ? AND webhook_fired_at IS NULL");
        $claim->execute([poll_now()->format('Y-m-d H:i:s'), $id]);
        if ($claim->rowCount() < 1) return;
        $GLOBALS['aal_pending_webhooks'] = (array)($GLOBALS['aal_pending_webhooks'] ?? []);
        $GLOBALS['aal_pending_webhooks'][] = ['event' => 'holidaylights.submitted', 'kind' => ($kind === 'listing' && (string)($row['mode'] ?? '') === 'hood') ? 'neighborhood' : $kind, 'id' => $id, 'status' => (string)$row['status']];
    } catch (Throwable $e) {
        error_log('holiday lights webhook queue failed');
    }
}

function hl_rate_ok(PDO $pdo, string $ipHash, string $table = 'holiday_lights', int $max = HL_PER_DAY): bool {
    $st = $pdo->prepare("SELECT COUNT(*) FROM $table WHERE ip_hash = ? AND created_at >= (NOW() - INTERVAL 1 DAY)");
    $st->execute([$ipHash]);
    return (int)$st->fetchColumn() < $max;
}
