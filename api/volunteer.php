<?php
/**
 * "Post a Volunteer Need" endpoint (Community Board > Volunteer tab).
 * POST: store one volunteer need as "new" (clean) or "held" (screen flagged). Nothing is public until the
 * reader-submissions routine verifies a real local organization and publishes it. Sends no email.
 */
declare(strict_types=1);
@include_once __DIR__ . '/ntfy-lib.php';
require_once __DIR__ . '/volunteer-lib.php';
require_once __DIR__ . '/legal-consent.php';

function vl_done(bool $ok, string $state, string $message, int $code = 200): void {
    if ($ok && $state !== 'quiet') {
        if (function_exists('ntfy_submission')) {
            ntfy_submission('Volunteer need', $state, ['title_keys' => [], 'town_keys' => ['town'], 'url' => '/community/#volunteer']);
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
        . '<p class="section__kicker">Volunteer</p><h1 class="today-title">' . $h($title) . '</h1><p class="submit-result__msg">' . $h($message) . '</p>'
        . '<p class="submit-result__links"><a class="btn btn--gold" href="/community/#volunteer">Back to Volunteer</a></p></div></main></body></html>';
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: /community/#volunteer', true, 303);
    exit;
}
if (!poll_origin_ok()) vl_done(false, 'error', 'Invalid request.', 403);

// Honeypot and too-fast: pretend success, store nothing.
if (trim((string)($_POST['website'] ?? '')) !== '') vl_done(true, 'quiet', VL_THANKS);
$started = (int)($_POST['started'] ?? 0);
if ($started > 0 && (time() * 1000 - $started) < 3000) vl_done(true, 'quiet', VL_THANKS);

$org = vl_clean((string)($_POST['org'] ?? ''), VL_ORG_MAX);
$town = strtolower(trim((string)($_POST['town'] ?? '')));
$type = strtolower(trim((string)($_POST['vtype'] ?? '')));
$desc = vl_clean((string)($_POST['description'] ?? ''), VL_DESC_MAX);
$whenKind = strtolower(trim((string)($_POST['when_kind'] ?? 'ongoing'))) === 'date' ? 'date' : 'ongoing';
$dateRaw = trim((string)($_POST['event_date'] ?? ''));
$timeTxt = vl_clean((string)($_POST['event_time'] ?? ''), VL_WHEN_MAX);
$urlRaw = vl_clean((string)($_POST['link'] ?? ''), VL_URL_MAX);
$who = vl_clean((string)($_POST['contact_name'] ?? ''), VL_NAME_MAX);
$email = vl_clean((string)($_POST['contact_email'] ?? ''), VL_EMAIL_MAX);

if (mb_strlen($org) < 3) vl_done(false, 'error', 'Please enter your organization name.', 400);
if (!isset(VL_TOWNS[$town])) vl_done(false, 'error', 'Please choose a town: Batavia, Geneva or St. Charles.', 400);
if (!isset(VL_TYPES[$type])) vl_done(false, 'error', 'Please choose a type of volunteer need.', 400);
if (mb_strlen($desc) < 20) vl_done(false, 'error', 'Please describe what volunteers will do (at least a sentence).', 400);
$eventDate = null;
if ($whenKind === 'date') {
    $d = DateTime::createFromFormat('!Y-m-d', $dateRaw, new DateTimeZone('America/Chicago'));
    if (!$d || $d->format('Y-m-d') !== $dateRaw) vl_done(false, 'error', 'Please choose the date of your event, or choose Ongoing.', 400);
    if ($dateRaw < poll_now()->format('Y-m-d')) vl_done(false, 'error', 'That date has already passed. Please choose a future date.', 400);
    if ($dateRaw > poll_now()->modify('+400 days')->format('Y-m-d')) vl_done(false, 'error', 'Please choose a date within the next year.', 400);
    $eventDate = $dateRaw;
}
$url = vl_safe_url($urlRaw);
if ($url === null) vl_done(false, 'error', "Please enter your organization's website or sign-up page link (starting with https://).", 400);
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) vl_done(false, 'error', 'Please enter a valid contact email. It is never shown on the site.', 400);
if (!legal_consent_accepted()) vl_done(false, 'error', LEGAL_AGREE_ERROR, 400);

$reason = vl_screen(implode(' ', [$org, $desc, $timeTxt, $who, $url]));
$status = $reason === null ? 'new' : 'held';
$isTest = vl_is_test([$org, $desc, $who]) ? 1 : 0;

try {
    $pdo = poll_db();
    vl_init_schema($pdo);
    $ip = poll_client_ip();
    $ipHash = poll_hmac($ip, 'vl');
    if (!poll_rate_limit($pdo, poll_hmac($ip, 'vl-rate'), VL_BURST_MAX, VL_BURST_WINDOW)) {
        vl_done(false, 'error', 'Please wait a bit and try again.', 429);
    }
    if (!vl_rate_ok($pdo, $ipHash)) {
        vl_done(false, 'error', 'You can post up to three volunteer needs a day. Please come back tomorrow.', 429);
    }
    $st = $pdo->prepare('INSERT INTO volunteer_needs
        (org_name, town, vtype, description, when_kind, event_date, event_time, link, contact_name, contact_email, ip_hash, status, hold_reason, is_test)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $st->execute([$org, $town, $type, $desc, $whenKind, $eventDate, $timeTxt ?: null, $url, $who ?: null, $email, $ipHash, $status, $reason, $isTest]);
    $id = (int)$pdo->lastInsertId();
    legal_consent_record($pdo, 'volunteer-need', (string)$id, $ipHash);
    vl_queue_webhook($pdo, $id);
} catch (Throwable $e) {
    error_log('volunteer need failed: ' . $e->getMessage());
    vl_done(false, 'error', 'Your post could not be saved just now. Please try again shortly.', 500);
}
if ($isTest) {
    vl_done(true, 'quiet', $status === 'held' ? VL_HELD_THANKS : VL_THANKS);
}
vl_done(true, $status === 'held' ? 'held' : 'received', $status === 'held' ? VL_HELD_THANKS : VL_THANKS);
