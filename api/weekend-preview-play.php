<?php
// Friday 60-Second Weekend Preview play counter (GB-506, Dec 24, 2026).
// POST {"date":"YYYY-MM-DD","event":"play"|"complete","placement":"homepage"|"archive"} -> {"ok":true}
// GET -> {"ok":true,"episodes":{"YYYY-MM-DD":{"play":N,"complete":N,"homepage":N,"archive":N}}}
// Stores only counts per episode date. No IP addresses, cookies, user agents or other personal data.
// Counts live outside public_html (../private/weekend-preview-plays.json) so they are never web-readable
// and never overwritten by uploads.
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function mb_out(int $code, array $data): void {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_SLASHES);
    exit;
}

function mb_store_path(): ?string {
    $doc = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    if ($doc === '' || !is_dir($doc)) {
        $doc = dirname(__DIR__);
    }
    $dir = dirname($doc) . '/private';
    if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
        return null;
    }
    if (!is_writable($dir)) {
        return null;
    }
    return $dir . '/weekend-preview-plays.json';
}

function mb_known_dates(): array {
    $f = dirname(__DIR__) . '/weekend-preview/episodes.json';
    $j = is_readable($f) ? json_decode((string)@file_get_contents($f), true) : null;
    $out = [];
    if (is_array($j) && isset($j['episodes']) && is_array($j['episodes'])) {
        foreach ($j['episodes'] as $e) {
            if (is_array($e) && isset($e['date']) && is_string($e['date'])) {
                $out[$e['date']] = true;
            }
        }
    }
    return $out;
}

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$path = mb_store_path();

if ($method === 'GET' || $method === 'HEAD') {
    $data = [];
    if ($path !== null && is_readable($path)) {
        $data = json_decode((string)@file_get_contents($path), true) ?: [];
    }
    mb_out(200, ['ok' => true, 'episodes' => (object)($data['episodes'] ?? [])]);
}

if ($method !== 'POST') {
    header('Allow: GET, POST');
    mb_out(405, ['ok' => false, 'error' => 'method']);
}

$raw = (string)file_get_contents('php://input', false, null, 0, 1024);
if ($raw === '' || strlen($raw) >= 1024) {
    mb_out(400, ['ok' => false, 'error' => 'body']);
}
$in = json_decode($raw, true);
if (!is_array($in)) {
    // tolerate form-encoded posts
    $in = $_POST;
}
$date = (string)($in['date'] ?? '');
$event = (string)($in['event'] ?? 'play');
$placement = (string)($in['placement'] ?? 'archive');
if (!preg_match('/^20\d{2}-(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])$/', $date)) {
    mb_out(400, ['ok' => false, 'error' => 'date']);
}
[$y, $m, $d] = array_map('intval', explode('-', $date));
if (!checkdate($m, $d, $y)) {
    mb_out(400, ['ok' => false, 'error' => 'date']);
}
if (!in_array($event, ['play', 'complete'], true)) {
    mb_out(400, ['ok' => false, 'error' => 'event']);
}
if (!in_array($placement, ['homepage', 'archive'], true)) {
    $placement = 'archive';
}
if (!isset(mb_known_dates()[$date])) {
    mb_out(404, ['ok' => false, 'error' => 'unknown episode']);
}
if ($path === null) {
    mb_out(503, ['ok' => false, 'error' => 'storage']);
}

$fh = @fopen($path, 'c+');
if ($fh === false) {
    mb_out(503, ['ok' => false, 'error' => 'storage']);
}
flock($fh, LOCK_EX);
$data = json_decode((string)stream_get_contents($fh), true);
if (!is_array($data)) {
    $data = [];
}
$eps = is_array($data['episodes'] ?? null) ? $data['episodes'] : [];
$row = is_array($eps[$date] ?? null) ? $eps[$date] : [];
$row[$event] = (int)($row[$event] ?? 0) + 1;
if ($event === 'play') {
    $row[$placement] = (int)($row[$placement] ?? 0) + 1;
}
$eps[$date] = $row;
ksort($eps);
$data['episodes'] = $eps;
$data['updated'] = gmdate('c');
$json = json_encode($data, JSON_UNESCAPED_SLASHES);
if (strlen((string)$json) > 200000) {  // size cap
    flock($fh, LOCK_UN);
    fclose($fh);
    mb_out(507, ['ok' => false, 'error' => 'full']);
}
ftruncate($fh, 0);
rewind($fh);
fwrite($fh, (string)$json);
fflush($fh);
flock($fh, LOCK_UN);
fclose($fh);
mb_out(200, ['ok' => true]);
