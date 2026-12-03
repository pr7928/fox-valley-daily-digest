<?php
/**
 * Public live Photo of the Month tallies (GET).
 * Returns counts, total, leader and the current Top 4. No voter data, no vote token.
 * Database reads are cached to at most once a minute (see pc_live_status).
 */
declare(strict_types=1);
require __DIR__ . '/photo-contest-lib.php';

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    poll_json(['ok' => false, 'error' => 'GET required'], 405);
}

$data = @include __DIR__ . '/photo-contest-data.php';
$photos = (is_array($data) && isset($data['photos']) && is_array($data['photos'])) ? $data['photos'] : [];

$requested = (string)($_GET['month'] ?? '');
$month = preg_match('/^\d{4}-\d{2}$/', $requested) ? $requested : pc_month();

try {
    $pdo = photo_db();
    $live = pc_live_status($pdo, $month, $photos);
} catch (Throwable $e) {
    poll_json(['ok' => false, 'error' => 'Voting is unavailable right now.'], 503);
}

if ($live === null) {
    poll_json(['ok' => false, 'error' => 'Voting is unavailable right now.'], 503);
}

$out = ['ok' => true] + $live;
if ($month === pc_month()) {
    $out['daysLeft'] = pc_days_left();
}
poll_json($out);
