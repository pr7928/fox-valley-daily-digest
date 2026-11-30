<?php
/**
 * "Where in the Fox Valley?" guess checker (/games/where/).
 * POST JSON {day, mode: "choice"|"map", choice | lat+lng}. Returns whether the
 * guess won, the answer, the full photo + credit, and how many players got it.
 * The answer key (where-data.php) is written by games.py and holds only today
 * and past days. Aggregate stats use MySQL (polls-config.php) with a hashed-IP
 * rate limit; one counted play per IP per day. No email is sent.
 */
declare(strict_types=1);
define('FVDD_WHERE', true);
require __DIR__ . '/poll-lib.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    poll_json(['ok' => false, 'error' => 'Use POST.'], 405);
}
if (!poll_origin_ok()) {
    poll_json(['ok' => false, 'error' => 'Bad origin.'], 403);
}
$key = require __DIR__ . '/where-data.php';
if (!is_array($key) || empty($key['days'])) {
    poll_json(['ok' => false, 'error' => 'No puzzle today.'], 503);
}
$raw = (string)file_get_contents('php://input');
$in = json_decode($raw, true);
if (!is_array($in)) {
    $in = $_POST;
}
$day = (string)($in['day'] ?? '');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) || !isset($key['days'][$day])) {
    poll_json(['ok' => false, 'error' => 'That puzzle is not available.'], 404);
}
$p = $key['days'][$day];
$mode = (($in['mode'] ?? '') === 'map') ? 'map' : 'choice';
$winMiles = (float)($key['win_miles'] ?? 0.5);

function where_miles(float $la1, float $lo1, float $la2, float $lo2): float {
    $r = 3958.8;
    $dLa = deg2rad($la2 - $la1);
    $dLo = deg2rad($lo2 - $lo1);
    $a = sin($dLa / 2) ** 2 + cos(deg2rad($la1)) * cos(deg2rad($la2)) * sin($dLo / 2) ** 2;
    return 2 * $r * asin(min(1.0, sqrt($a)));
}

$distance = null;
$choice = null;
$guess = null;
if ($mode === 'map') {
    $lat = filter_var($in['lat'] ?? null, FILTER_VALIDATE_FLOAT);
    $lng = filter_var($in['lng'] ?? null, FILTER_VALIDATE_FLOAT);
    if ($lat === false || $lng === false || $lat < 41.0 || $lat > 43.0 || $lng < -89.5 || $lng > -87.0) {
        poll_json(['ok' => false, 'error' => 'Tap a spot on the map first.'], 400);
    }
    $distance = where_miles((float)$lat, (float)$lng, (float)$p['lat'], (float)$p['lng']);
    $correct = $distance <= $winMiles;
    $guess = ['lat' => round((float)$lat, 5), 'lng' => round((float)$lng, 5)];
} else {
    $c = filter_var($in['choice'] ?? null, FILTER_VALIDATE_INT);
    if ($c === false || $c < 0 || $c >= count($p['options'])) {
        poll_json(['ok' => false, 'error' => 'Pick one of the four choices.'], 400);
    }
    $choice = (int)$c;
    $correct = $choice === (int)$p['correct'];
}

$stats = null;
try {
    $pdo = poll_db();
    $ipHash = poll_hmac(poll_client_ip(), 'where-game');
    if (!poll_rate_limit($pdo, $ipHash, 30, 60)) {
        poll_json(['ok' => false, 'error' => 'Too many tries. Please wait a minute.'], 429);
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS where_plays (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        day CHAR(10) NOT NULL,
        ip_hash CHAR(64) NOT NULL,
        mode VARCHAR(8) NOT NULL,
        correct TINYINT(1) NOT NULL,
        miles DECIMAL(7,2) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_day_ip (day, ip_hash),
        KEY idx_day (day)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    if ($day === (string)($key['latest'] ?? '')) {
        $pdo->prepare('INSERT IGNORE INTO where_plays (day, ip_hash, mode, correct, miles) VALUES (?, ?, ?, ?, ?)')
            ->execute([$day, $ipHash, $mode, $correct ? 1 : 0, $distance === null ? null : round($distance, 2)]);
    }
    $st = $pdo->prepare('SELECT COUNT(*) AS n, COALESCE(SUM(correct), 0) AS w FROM where_plays WHERE day = ?');
    $st->execute([$day]);
    $row = $st->fetch() ?: ['n' => 0, 'w' => 0];
    $n = (int)$row['n'];
    $stats = ['plays' => $n, 'pct' => $n > 0 ? (int)round(100 * (int)$row['w'] / $n) : null];
} catch (Throwable $e) {
    $stats = null; // the game still works without the database
}

poll_json([
    'ok' => true,
    'day' => $day,
    'n' => (int)$p['n'],
    'mode' => $mode,
    'correct' => $correct,
    'miles' => $distance === null ? null : round($distance, 2),
    'choice' => $choice,
    'guess' => $guess,
    'answer' => [
        'index' => (int)$p['correct'],
        'name' => $p['name'],
        'city' => $p['city'],
        'lat' => $p['lat'],
        'lng' => $p['lng'],
        'fact' => $p['fact'],
        'fact_source' => $p['fact_source'],
        'photo' => $p['photo'],
    ],
    'stats' => $stats,
]);
