<?php
/**
 * "Just Opened? Tell Us" endpoint (New in Town: /new-in-town/#just-opened).
 * POST: store one new-business tip as "new" (clean) or "held" (screen flagged). Nothing is public until the
 * reader-submissions routine verifies a real, open business in Batavia, Geneva or St. Charles and publishes it.
 * Sends no email.
 */
declare(strict_types=1);
@include_once __DIR__ . '/ntfy-lib.php';
require_once __DIR__ . '/newintown-lib.php';
require_once __DIR__ . '/legal-consent.php';

function nit_done(bool $ok, string $state, string $message, int $code = 200): void {
    if ($ok && $state !== 'quiet') {
        if (function_exists('ntfy_submission')) {
            ntfy_submission('New Business tip', $state, ['title_keys' => [], 'town_keys' => ['town'], 'url' => '/new-in-town/']);
        }
    }
    if (poll_wants_json()) {
        poll_json(['ok' => $ok, 'state' => $ok && $state === 'quiet' ? 'received' : $state, 'message' => $message], $ok ? 200 : $code);
    }
    http_response_code($ok ? 200 : $code);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    $h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $title = $ok ? 'Thank You!' : 'Please Check Your Post';
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>' . $h($title) . ' · Fox Valley Daily Digest</title>'
        . '<link rel="stylesheet" href="/css/styles.css"></head><body class="submit-page"><main id="main" class="section section--cream section--first"><div class="wrap submit-result">'
        . '<p class="section__kicker">New Businesses</p><h1 class="today-title">' . $h($title) . '</h1><p class="submit-result__msg">' . $h($message) . '</p>'
        . '<p class="submit-result__links"><a class="btn btn--gold" href="/new-in-town/">Back to New Businesses</a></p></div></main></body></html>';
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: /new-in-town/#just-opened', true, 303);
    exit;
}
if (!poll_origin_ok()) nit_done(false, 'error', 'Invalid request.', 403);

// Honeypot and too-fast: pretend success, store nothing.
if (trim((string)($_POST['website'] ?? '')) !== '') nit_done(true, 'quiet', NIT_THANKS);
$started = (int)($_POST['started'] ?? 0);
if ($started > 0 && (time() * 1000 - $started) < 3000) nit_done(true, 'quiet', NIT_THANKS);

$name = vl_clean((string)($_POST['biz_name'] ?? ''), NIT_NAME_MAX);
$town = strtolower(trim((string)($_POST['town'] ?? '')));
$type = strtolower(trim((string)($_POST['ntype'] ?? '')));
$desc = vl_clean((string)($_POST['description'] ?? ''), NIT_DESC_MAX);
$dateRaw = trim((string)($_POST['open_date'] ?? ''));
$urlRaw = vl_clean((string)($_POST['link'] ?? ''), NIT_URL_MAX);
$email = vl_clean((string)($_POST['contact_email'] ?? ''), NIT_EMAIL_MAX);

if (mb_strlen($name) < 2) nit_done(false, 'error', 'Please enter the business name.', 400);
if (!isset(NIT_TOWNS[$town])) nit_done(false, 'error', 'Please choose a town: Batavia, Geneva or St. Charles.', 400);
if (!isset(NIT_TYPES[$type])) nit_done(false, 'error', 'Please choose a type of business.', 400);
if (mb_strlen($desc) < 20) nit_done(false, 'error', 'Please describe the business in a sentence or two (at least 20 characters).', 400);
$d = DateTime::createFromFormat('!Y-m-d', $dateRaw, new DateTimeZone('America/Chicago'));
if (!$d || $d->format('Y-m-d') !== $dateRaw) nit_done(false, 'error', 'Please choose the date the business opened.', 400);
if ($dateRaw > poll_now()->format('Y-m-d')) nit_done(false, 'error', 'New Businesses lists businesses that have already opened. Please choose a date that is today or earlier.', 400);
if ($dateRaw < poll_now()->modify('-' . (NIT_ROLL_OFF_DAYS - 1) . ' days')->format('Y-m-d')) {
    nit_done(false, 'error', 'New Businesses lists businesses that opened in the last 90 days. Please choose a more recent opening date.', 400);
}
$url = null;
if ($urlRaw !== '') {
    $url = vl_safe_url($urlRaw);
    if ($url === null) nit_done(false, 'error', "Please enter a website link starting with https://, or leave the website blank.", 400);
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) nit_done(false, 'error', 'Please enter a valid contact email. It is never shown on the site.', 400);
if (!legal_consent_accepted()) nit_done(false, 'error', LEGAL_AGREE_ERROR, 400);

$reason = vl_screen(implode(' ', [$name, $desc, (string)$url]));
$status = $reason === null ? 'new' : 'held';
$isTest = vl_is_test([$name, $desc]) ? 1 : 0;

try {
    $pdo = poll_db();
    nit_init_schema($pdo);
    $ip = poll_client_ip();
    $ipHash = poll_hmac($ip, 'nit');
    if (!poll_rate_limit($pdo, poll_hmac($ip, 'nit-rate'), NIT_BURST_MAX, NIT_BURST_WINDOW)) {
        nit_done(false, 'error', 'Please wait a bit and try again.', 429);
    }
    if (!nit_rate_ok($pdo, $ipHash)) {
        nit_done(false, 'error', 'You can send up to three new-business tips a day. Please come back tomorrow.', 429);
    }
    $st = $pdo->prepare('INSERT INTO newintown_posts
        (biz_name, town, ntype, description, open_date, link, contact_email, ip_hash, status, hold_reason, is_test)
        VALUES (?,?,?,?,?,?,?,?,?,?,?)');
    $st->execute([$name, $town, $type, $desc, $dateRaw, $url, $email, $ipHash, $status, $reason, $isTest]);
    $id = (int)$pdo->lastInsertId();
    legal_consent_record($pdo, 'new-in-town', (string)$id, $ipHash);
    nit_queue_webhook($pdo, $id);
} catch (Throwable $e) {
    error_log('new in town post failed: ' . $e->getMessage());
    nit_done(false, 'error', 'Your post could not be saved just now. Please try again shortly.', 500);
}
if ($isTest) {
    nit_done(true, 'quiet', $status === 'held' ? NIT_HELD_THANKS : NIT_THANKS);
}
nit_done(true, $status === 'held' ? 'held' : 'received', $status === 'held' ? NIT_HELD_THANKS : NIT_THANKS);
