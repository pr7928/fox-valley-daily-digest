<?php
/**
 * Breaking-news backstop that runs on the Hostinger account (cron, every 10 minutes), so the homepage
 * takeover for life-safety weather keeps working even when the box is down.
 *
 * - Fetches National Weather Service warnings for the points in Batavia, Geneva and St. Charles.
 * - Only strict life-safety warnings qualify (tornado, severe thunderstorm, flash flood, blizzard...).
 * - Writes data/breaking.json (same schema the box poller uses; origin = "host").
 * - Expires items past their end time on every run, even when no new warning exists.
 * - Never removes box-created items, never takes more than 2 slots.
 * Access: CLI (cron) or ?k=<token> (token stored only as a hash below). Prints one status line.
 */
if (php_sapi_name() !== 'cli') {
    $k = isset($_GET['k']) ? (string)$_GET['k'] : '';
    if (!hash_equals('5336238b8f77e8daaf87060f0e07880dbe0402f8a8ed4e3ea85481b8c2d43396', hash('sha256', $k))) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
}
date_default_timezone_set('America/Chicago');
// Stability (Dec 29, 2026): hard cap so this cron can never hold a PHP worker for minutes.
@set_time_limit(25);
const BRK_MAX = 2;
const BRK_UA = 'FoxValleyDailyDigest/1.0 (feedback@foxvalleydailydigest.com)';
const BRK_LINK = 'https://forecast.weather.gov/showsigwx.php?warnzone=ILZ012&warncounty=ILC089';
$EVENTS = array(
    'Tornado Warning' => array('weather', 100), 'Flash Flood Emergency' => array('weather', 100),
    'Extreme Wind Warning' => array('weather', 95), 'Civil Emergency Message' => array('safety', 95),
    'Shelter In Place Warning' => array('safety', 95), 'Evacuation Immediate' => array('safety', 95),
    'Hazardous Materials Warning' => array('safety', 90), 'Law Enforcement Warning' => array('safety', 90),
    'Fire Warning' => array('fire', 90), 'Severe Thunderstorm Warning' => array('weather', 85),
    'Flash Flood Warning' => array('weather', 85), 'Blizzard Warning' => array('weather', 80),
    'Ice Storm Warning' => array('weather', 80), 'Snow Squall Warning' => array('weather', 80),
);
$POINTS = array('Batavia' => '41.8500,-88.3126', 'Geneva' => '41.8875,-88.3054', 'St. Charles' => '41.9142,-88.3087');

function brk_http($url) {
    $ch = curl_init($url);
    curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_FOLLOWLOCATION => true, CURLOPT_USERAGENT => BRK_UA, CURLOPT_HTTPHEADER => array('Accept: application/geo+json')));
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ($body !== false && $code === 200) ? $body : null;
}
function brk_slug($s) { return trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($s)), '-'); }
function brk_short($s, $n) {
    $s = trim(preg_replace('/\s+/', ' ', (string)$s));
    return strlen($s) <= $n ? $s : rtrim(substr($s, 0, $n - 1), " ,;:") . '…';
}

$base = dirname(__DIR__);
$path = $base . '/data/breaking.json';
$fp = @fopen($base . '/data/.breaking.lock', 'c');
if ($fp && !flock($fp, LOCK_EX | LOCK_NB)) {
    echo "breaking-cron: previous run still active, skipped\n";
    exit(0);
}
$doc = array('version' => 1, 'updated' => date('c'), 'items' => array());
$raw = @file_get_contents($path);
if ($raw !== false) {
    $j = json_decode($raw, true);
    if (is_array($j) && isset($j['items']) && is_array($j['items'])) { $doc['items'] = $j['items']; }
}
$now = time();
$changed = false;
$expired = 0;

// 1. expire
$keep = array();
foreach ($doc['items'] as $it) {
    $ex = isset($it['expires']) ? strtotime($it['expires']) : 0;
    if ($ex && $ex > $now) { $keep[] = $it; } else { $expired++; $changed = true; }
}
$doc['items'] = $keep;

// 2. NWS warnings by point
$found = array();
$ok = true;
foreach ($POINTS as $town => $pt) {
    $body = brk_http('https://api.weather.gov/alerts/active?point=' . $pt);
    if ($body === null) { $ok = false; continue; }
    $data = json_decode($body, true);
    if (!is_array($data) || !isset($data['features'])) { $ok = false; continue; }
    foreach ($data['features'] as $f) {
        $p = isset($f['properties']) ? $f['properties'] : array();
        $ev = isset($p['event']) ? $p['event'] : '';
        if (!isset($EVENTS[$ev])) { continue; }
        if (!isset($p['status']) || $p['status'] !== 'Actual') { continue; }
        if (isset($p['messageType']) && $p['messageType'] === 'Cancel') { continue; }
        $endS = !empty($p['ends']) ? $p['ends'] : (isset($p['expires']) ? $p['expires'] : '');
        $ends = $endS ? strtotime($endS) : 0;
        if (!empty($p['expires'])) { $ends = max($ends, strtotime($p['expires'])); }
        if (!$ends || $ends <= $now) { continue; }
        if (!isset($found[$ev])) { $found[$ev] = array('towns' => array(), 'p' => $p, 'ends' => $ends); }
        $found[$ev]['towns'][$town] = true;
        if ($ends > $found[$ev]['ends']) { $found[$ev]['ends'] = $ends; $found[$ev]['p'] = $p; }
    }
}

// Early clear: an NWS item that NWS no longer lists (cancelled / ended) goes after 2 clean misses in a row.
if ($ok) {
    $keep = array();
    foreach ($doc['items'] as $it) {
        if (isset($it['key']) && strpos($it['key'], 'nws:') === 0) {
            $listed = false;
            foreach ($found as $ev => $e) { if ('nws:' . brk_slug($ev) === $it['key']) { $listed = true; } }
            $m = $listed ? 0 : (isset($it['misses']) ? (int)$it['misses'] : 0) + 1;
            if ($m >= 2) { $expired++; $changed = true; continue; }
            if ((isset($it['misses']) ? (int)$it['misses'] : 0) !== $m) { $it['misses'] = $m; $changed = true; }
        }
        $keep[] = $it;
    }
    $doc['items'] = $keep;
}

$added = 0;
foreach ($found as $ev => $e) {
    $key = 'nws:' . brk_slug($ev);
    $capEnd = $now + 12 * 3600;
    $exp = min($e['ends'] + 20 * 60, $capEnd);
    $exp = max($exp, $now + 30 * 60);
    $hit = false;
    foreach ($doc['items'] as $i => $it) {
        if (isset($it['key']) && $it['key'] === $key) {
            $hit = true;
            $first = isset($it['posted']) ? strtotime($it['posted']) : $now;
            $newExp = min($e['ends'] + 20 * 60, $first + 12 * 3600);
            if ($newExp > strtotime($it['expires'])) { $doc['items'][$i]['expires'] = date('c', $newExp); $changed = true; }
        }
    }
    if ($hit) { continue; }
    if (count($doc['items']) >= BRK_MAX) { continue; }  // both slots in use; the box poller handles displacement
    $towns = array();
    foreach (array('Batavia', 'Geneva', 'St. Charles') as $t) { if (isset($e['towns'][$t])) { $towns[] = $t; } }
    $city = count($towns) === 3 ? 'Fox Valley' : $towns[0];
    $where = count($towns) === 3 ? 'Batavia, Geneva and St. Charles'
        : (count($towns) > 1 ? implode(', ', array_slice($towns, 0, -1)) . ' and ' . end($towns) : $towns[0]);
    $p = $e['p'];
    $summary = brk_short(isset($p['headline']) ? $p['headline'] : '', 140);
    if (!empty($p['instruction'])) { $summary = trim($summary . ' ' . brk_short($p['instruction'], 130)); }
    $kind = $EVENTS[$ev][0];
    $doc['items'][] = array(
        'id' => 'h' . date('YmdHi') . '-' . substr(sha1($key), 0, 6),
        'key' => $key, 'origin' => 'host', 'kind' => $kind, 'prio' => $EVENTS[$ev][1],
        'headline' => $ev . ' in Effect for ' . $where, 'summary' => $summary,
        'url' => BRK_LINK, 'source' => 'National Weather Service', 'city' => $city,
        'posted' => !empty($p['sent']) ? date('c', strtotime($p['sent'])) : date('c'),
        'expires' => date('c', $exp),
        'image' => array('src' => 'images/breaking/graphic-' . $kind . '.svg', 'kind' => 'graphic', 'alt' => '', 'credit' => '', 'credit_url' => ''),
    );
    $added++; $changed = true;
}
// 3. write (atomic) only when something changed
if ($changed) {
    usort($doc['items'], function ($a, $b) { return ((isset($b['prio']) ? $b['prio'] : 0) - (isset($a['prio']) ? $a['prio'] : 0)); });
    $doc['updated'] = date('c');
    $tmp = $path . '.tmp';
    if (@file_put_contents($tmp, json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n", LOCK_EX) === false || !@rename($tmp, $path)) {
        echo "breaking-cron: WRITE FAILED\n";
        exit(1);
    }
}
// 4. Web push: one push per NEW item in data/breaking.json (written by this script or by the box poller).
// Never lets a push problem break the cron; push_dispatch() dedupes, caps and spaces sends itself.
$pushLine = '';
try {
    if (empty($_SERVER['DOCUMENT_ROOT'])) { $_SERVER['DOCUMENT_ROOT'] = $base; }
    require_once __DIR__ . '/push-lib.php';
    $pushLine = ' ' . push_dispatch($path);
} catch (Throwable $e) {
    error_log('breaking-cron push: ' . $e->getMessage());
    $pushLine = ' push: error';
}
echo 'breaking-cron ' . date('c') . ' nws=' . ($ok ? 'ok' : 'partial') . ' active=' . count($doc['items']) . ' added=' . $added . ' expired=' . $expired . $pushLine . "\n";
