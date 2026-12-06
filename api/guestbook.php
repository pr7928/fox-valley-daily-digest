<?php
/**
 * Public Visitor Guest Book endpoint (/visit/#guest-book).
 * GET                  published entries (newest first)
 * POST action=submit   a visitor story or review (saved as status "new")
 * Sends no email. After a row is saved, the screening routine is woken
 * (event guestbook.submitted).
 */
declare(strict_types=1);
@include_once __DIR__ . '/ntfy-lib.php';
require_once __DIR__ . '/guestbook-lib.php';
require_once __DIR__ . '/legal-consent.php';

function gb_h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function gb_done(bool $ok, string $state, string $message, int $code = 200, array $extra = []): void {
    if ($ok) { if (function_exists('ntfy_submission')) { ntfy_submission('Visitor Guestbook story', $state, ['title_keys' => [], 'url' => '/visit/']); } }
    if (poll_wants_json()) {
        poll_json(['ok' => $ok, 'state' => $state, 'message' => $message] + $extra, $ok ? 200 : $code);
    }
    http_response_code($ok ? 200 : $code);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    $title = $ok ? 'Received, Thank You!' : 'Please Check Your Story';
    $back = $ok ? '' : '<p class="submit-result__hint">Tip: use your browser’s Back button to keep what you typed.</p>';
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>' . gb_h($title) . ' · Fox Valley Daily Digest</title>'
        . '<link rel="icon" href="/images/favicon.svg" type="image/svg+xml">'
        . '<link rel="stylesheet" href="/css/styles.css"></head>'
        . '<body class="submit-page"><main id="main" class="section section--cream section--first"><div class="wrap submit-result">'
        . '<p class="section__kicker">Visitor Guest Book</p><h1 class="today-title">' . gb_h($title) . '</h1>'
        . '<p class="submit-result__msg">' . gb_h($message) . '</p>' . $back
        . '<p class="submit-result__links"><a class="btn btn--gold" href="/visit/#guest-book">Back to Visiting the Fox Valley</a> <a href="/">Home</a></p>'
        . '</div></main></body></html>';
    exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'GET') {
    try {
        $pdo = poll_db();
        gb_init_schema($pdo);
        $entries = gb_live_entries($pdo);
        poll_json(['ok' => true, 'count' => count($entries), 'entries' => $entries, 'countries' => gb_country_tally($pdo)]);
    } catch (Throwable $e) {
        error_log('guestbook get failed: ' . $e->getMessage());
        poll_json(['ok' => false, 'error' => 'Could not load the guest book just now.'], 500);
    }
}

if ($method !== 'POST') {
    header('Location: /visit/#guest-book', true, 303);
    exit;
}
if (!poll_origin_ok()) {
    gb_done(false, 'error', 'Invalid request.', 403);
}

$action = strtolower(trim((string)($_POST['action'] ?? 'submit')));
if ($action !== 'submit') {
    gb_done(false, 'error', 'Invalid request.', 400);
}

// Honeypot: pretend success, store nothing.
if (trim((string)($_POST['website'] ?? $_POST['_honey'] ?? '')) !== '') {
    gb_done(true, 'received', GB_THANKS);
}

// Too-fast: pretend success, store nothing.
$started = (int)($_POST['started'] ?? 0);
if ($started > 0 && (time() * 1000 - $started) < 3000) {
    gb_done(true, 'received', GB_THANKS);
}
if (!legal_consent_accepted()) {
    gb_done(false, 'error', LEGAL_AGREE_ERROR, 400);
}

$name = gb_clean((string)($_POST['display_name'] ?? $_POST['name'] ?? ''), GB_NAME_MAX);
$hometown = gb_clean((string)($_POST['hometown'] ?? ''), GB_HOMETOWN_MAX);
$countryIn = trim((string)($_POST['country'] ?? ''));
$country = gb_parse_country($countryIn);
if ($countryIn !== '' && $country === '') {
    gb_done(false, 'error', 'Please choose your country from the list, or leave it blank.', 400);
}
$region = gb_clean((string)($_POST['region'] ?? ''), GB_REGION_MAX);
$title = gb_clean((string)($_POST['title'] ?? ''), GB_TITLE_MAX);
$body = gb_clean((string)($_POST['body'] ?? ''), GB_BODY_MAX + 50, true);
$towns = gb_parse_towns($_POST['towns'] ?? $_POST['town'] ?? []);
$visitMonth = gb_parse_month(
    (string)($_POST['visit_month'] ?? ''),
    (string)($_POST['visit_year'] ?? '')
);
// A single YYYY-MM field is also accepted.
if ($visitMonth === null && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', trim((string)($_POST['visit_month'] ?? '')))) {
    $raw = trim((string)$_POST['visit_month']);
    $visitMonth = gb_parse_month(substr($raw, 5, 2), substr($raw, 0, 4));
}
$rating = gb_parse_rating($_POST['rating'] ?? '');

$monthIn = trim((string)($_POST['visit_month'] ?? ''));
$yearIn = trim((string)($_POST['visit_year'] ?? ''));
if (($monthIn !== '' && $yearIn === '') || ($monthIn === '' && $yearIn !== '')) {
    // Only catch the two-select form; a combined YYYY-MM in visit_month is fine.
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $monthIn)) {
        gb_done(false, 'error', 'Please choose both a month and a year, or leave both blank.', 400);
    }
}

if (mb_strlen($name) < 1) {
    gb_done(false, 'error', 'Please enter your name or initials.', 400);
}
if ($towns === []) {
    gb_done(false, 'error', 'Please choose at least one town you visited: Batavia, Geneva, or St. Charles.', 400);
}
if (mb_strlen($title) < GB_TITLE_MIN || mb_strlen($title) > GB_TITLE_MAX) {
    gb_done(false, 'error', 'Please add a title of 5 to 80 characters.', 400);
}
$len = mb_strlen($body);
if ($len < GB_BODY_MIN || $len > GB_BODY_MAX) {
    gb_done(false, 'error', 'Please write a story or review of 50 to 1,500 characters.', 400);
}

$isTest = gb_is_test($name, $title, $body, $hometown) ? 1 : 0;

try {
    $pdo = poll_db();
    gb_init_schema($pdo);
    $ip = poll_client_ip();
    $ipHash = poll_hmac($ip, 'gb');
    if (!poll_rate_limit($pdo, poll_hmac($ip, 'gb-rate'), GB_BURST_MAX, GB_BURST_WINDOW)) {
        gb_done(false, 'error', 'Please wait a bit and try again.', 429);
    }
    if (!gb_rate_ok($pdo, $ipHash, GB_PER_DAY)) {
        gb_done(false, 'error', 'You can share up to three stories a day. Please come back tomorrow.', 429);
    }
    $st = $pdo->prepare('INSERT INTO guestbook_entries
        (display_name, hometown, country, region, towns, visit_month, rating, title, body, ip_hash, status, is_test)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
    $st->execute([
        $name,
        $hometown !== '' ? $hometown : null,
        $country !== '' ? $country : null,
        $region !== '' ? $region : null,
        implode(',', $towns),
        $visitMonth,
        $rating,
        $title,
        $body,
        $ipHash,
        'new',
        $isTest,
    ]);
    $id = (int)$pdo->lastInsertId();
    legal_consent_record($pdo, 'guestbook', (string)$id, $ipHash);
    gb_queue_webhook($pdo, $id);
} catch (Throwable $e) {
    error_log('guestbook submit failed: ' . $e->getMessage());
    gb_done(false, 'error', 'Your story could not be saved just now. Please try again shortly.', 500);
}

gb_done(true, 'received', GB_THANKS, 200, ['id' => $isTest ? null : $id]);
