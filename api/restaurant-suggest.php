<?php
/**
 * Spin the Wheel "Suggest a Restaurant" endpoint (/games/dinner/).
 * POST: queue one suggestion (status "new"). Never adds to the wheel. Sends no email.
 */
declare(strict_types=1);
@include_once __DIR__ . '/ntfy-lib.php';
require_once __DIR__ . '/restaurant-suggest-lib.php';
require_once __DIR__ . '/legal-consent.php';

function rs_done(bool $ok, string $state, string $message, int $code = 200): void {
    if ($ok) { if (function_exists('ntfy_submission')) { ntfy_submission('Restaurant suggestion', $state, ['title_keys' => ['restaurant'], 'title_on_received' => true, 'town_keys' => ['town'], 'url' => '/games/dinner/']); } }
    if (poll_wants_json()) {
        poll_json(['ok' => $ok, 'state' => $state, 'message' => $message], $ok ? 200 : $code);
    }
    http_response_code($ok ? 200 : $code);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    $h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $title = $ok ? 'Thank You!' : 'Please Check Your Suggestion';
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>' . $h($title) . ' · Fox Valley Daily Digest</title>'
        . '<link rel="stylesheet" href="/css/styles.css"></head><body class="submit-page"><main id="main" class="section section--cream section--first"><div class="wrap submit-result">'
        . '<p class="section__kicker">Spin the Wheel</p><h1 class="today-title">' . $h($title) . '</h1><p class="submit-result__msg">' . $h($message) . '</p>'
        . '<p class="submit-result__links"><a class="btn btn--gold" href="/games/dinner/">Back to Spin the Wheel</a></p></div></main></body></html>';
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: /games/dinner/#dn-suggest', true, 303);
    exit;
}
if (!poll_origin_ok()) rs_done(false, 'error', 'Invalid request.', 403);

// Honeypot and too-fast: pretend success, store nothing.
if (trim((string)($_POST['website'] ?? '')) !== '') rs_done(true, 'received', RS_THANKS);
$started = (int)($_POST['started'] ?? 0);
if ($started > 0 && (time() * 1000 - $started) < 3000) rs_done(true, 'received', RS_THANKS);

$name = rs_clean((string)($_POST['restaurant'] ?? ''), RS_NAME_MAX);
$town = strtolower(trim((string)($_POST['town'] ?? '')));
$address = rs_clean((string)($_POST['address'] ?? ''), RS_ADDR_MAX);
$cuisine = rs_clean((string)($_POST['cuisine'] ?? ''), RS_CUISINE_MAX);
$urlRaw = rs_clean((string)($_POST['link'] ?? ''), RS_URL_MAX);
$why = rs_clean((string)($_POST['why'] ?? ''), RS_WHY_MAX);
$who = rs_clean((string)($_POST['submitter_name'] ?? ''), RS_SUBMITTER_MAX);
$email = rs_clean((string)($_POST['submitter_email'] ?? ''), RS_EMAIL_MAX);

if (mb_strlen($name) < 2) rs_done(false, 'error', 'Please enter the restaurant name.', 400);
if (!isset(RS_TOWNS[$town])) rs_done(false, 'error', 'Please choose a town: Batavia, Geneva or St. Charles.', 400);
$url = null;
if ($urlRaw !== '') {
    $url = rs_safe_url($urlRaw);
    if ($url === null) rs_done(false, 'error', 'Please enter a valid website or Google Maps link, or leave it blank.', 400);
}
if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) rs_done(false, 'error', 'Please enter a valid email, or leave it blank.', 400);
if (!legal_consent_accepted()) rs_done(false, 'error', LEGAL_AGREE_ERROR, 400);
$bad = rs_screen(implode(' ', [$name, $address, $cuisine, $why, $who, (string)$url]));
if ($bad !== null) rs_done(false, 'error', $bad, 400);

$hit = rs_on_wheel($name, $town);
if ($hit !== null) {
    rs_done(true, 'duplicate', 'Good news: ' . $hit['name'] . ' is already on the wheel for ' . $hit['town'] . '. Give it a spin!');
}

$isTest = rs_is_test([$name, $why, $who]) ? 1 : 0;
try {
    $pdo = poll_db();
    rs_init_schema($pdo);
    $ip = poll_client_ip();
    $ipHash = poll_hmac($ip, 'rs');
    if (!poll_rate_limit($pdo, poll_hmac($ip, 'rs-rate'), RS_BURST_MAX, RS_BURST_WINDOW)) {
        rs_done(false, 'error', 'Please wait a bit and try again.', 429);
    }
    if (!rs_rate_ok($pdo, $ipHash)) {
        rs_done(false, 'error', 'You can suggest up to five restaurants a day. Please come back tomorrow.', 429);
    }
    $dupe = $pdo->prepare("SELECT name FROM restaurant_suggestions WHERE town = ? AND status IN ('new','added')");
    $dupe->execute([$town]);
    foreach ($dupe->fetchAll(PDO::FETCH_COLUMN) ?: [] as $n) {
        if (rs_norm((string)$n) === rs_norm($name)) {
            rs_done(true, 'received', "Thanks! Someone already suggested that one, and it's on our list to check out.");
        }
    }
    $st = $pdo->prepare('INSERT INTO restaurant_suggestions
        (name, town, address, cuisine, url, why, submitter_name, submitter_email, ip_hash, status, is_test)
        VALUES (?,?,?,?,?,?,?,?,?,?,?)');
    $st->execute([$name, $town, $address ?: null, $cuisine ?: null, $url, $why ?: null, $who ?: null, $email ?: null, $ipHash, 'new', $isTest]);
    $id = (int)$pdo->lastInsertId();
    legal_consent_record($pdo, 'restaurant-suggest', (string)$id, $ipHash);
    rs_queue_webhook($pdo, $id);
} catch (Throwable $e) {
    error_log('restaurant suggest failed: ' . $e->getMessage());
    rs_done(false, 'error', 'Your suggestion could not be saved just now. Please try again shortly.', 500);
}
rs_done(true, 'received', RS_THANKS);
