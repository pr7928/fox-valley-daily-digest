<?php
// Fox Valley School Sports team calendars: /sports/cal/<team>.ics. HTTPS only; webcal:// clients are redirected.
$fwd = strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
$httpsOn = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || $fwd === 'https'
    || ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443);
$clearlyHttp = ($fwd === 'http') || ((isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'off') && $fwd === '');
if (!$httpsOn && $clearlyHttp) {
    $uri = (string)($_SERVER['REQUEST_URI'] ?? '/sports/cal/');
    header('Location: https://foxvalleydailydigest.com' . $uri, true, 301);
    exit;
}
$t = isset($_GET['t']) ? (string)$_GET['t'] : '';
if ($t === '') { header('Content-Type: text/plain; charset=utf-8'); header('X-Robots-Tag: noindex'); echo "Fox Valley School Sports team calendars. Pick a team under Follow a Team on the School Sports page.\n"; exit; }
if (!preg_match('/^[a-z0-9-]{3,90}$/', $t)) { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); echo "Calendar not found\n"; exit; }
$raw = @file_get_contents(__DIR__ . '/calendars.json');
$all = $raw ? json_decode($raw, true) : null;
if (!is_array($all) || !isset($all['cals'][$t])) { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); echo "Calendar not found\n"; exit; }
header('Content-Type: text/calendar; charset=utf-8');
header('Cache-Control: public, max-age=1800');
header('X-Robots-Tag: noindex');
header('Content-Disposition: ' . (isset($_GET['dl']) ? 'attachment' : 'inline') . '; filename="' . $t . '.ics"');
echo $all['cals'][$t];
