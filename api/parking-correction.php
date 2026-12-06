<?php
/**
 * "Send a Correction" endpoint for the Downtown Parking Guide (/parking/#correction). Public form.
 * Every correction is HELD for review (nothing on the page changes automatically). It wakes the reader-submissions
 * routine with the event parking.correction. Honeypot, 2-second timer, rate limit, required Legal Statements checkbox.
 */
declare(strict_types=1);
@include_once __DIR__ . '/ntfy-lib.php';
require_once __DIR__ . '/parking-lib.php';
require_once __DIR__ . '/legal-consent.php';

function pk_done(bool $ok, string $message, int $code = 200): void {
    if ($ok && function_exists('ntfy_submission')) ntfy_submission('Parking correction', 'held', ['title_keys' => [], 'town_keys' => [], 'url' => '/parking/']);
    if (poll_wants_json()) poll_json(['ok' => $ok, 'state' => $ok ? 'held' : 'error', 'message' => $message], $ok ? 200 : $code);
    http_response_code($ok ? 200 : $code);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    $h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">'
        . '<title>Parking Guide · Fox Valley Daily Digest</title><link rel="stylesheet" href="/css/styles.css"></head><body class="submit-page"><main id="main" class="section section--cream section--first"><div class="wrap submit-result">'
        . '<p class="section__kicker">Downtown Parking Guide</p><h1 class="today-title">' . ($ok ? 'Thank You!' : 'Please Check Your Correction') . '</h1><p class="submit-result__msg">' . $h($message) . '</p>'
        . '<p class="submit-result__links"><a class="btn btn--gold" href="/parking/">Back to the Parking Guide</a></p></div></main></body></html>';
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') { header('Location: /parking/#correction', true, 303); exit; }
if (!poll_origin_ok()) pk_done(false, 'Invalid request.', 403);
if (trim((string)($_POST['website'] ?? '')) !== '') pk_done(true, PK_THANKS);
$started = (int)($_POST['started'] ?? 0);
if ($started > 0 && (time() * 1000 - $started) < 2000) pk_done(true, PK_THANKS);

$ref = trim((string)($_POST['spot'] ?? ''));
$label = vl_clean((string)($_POST['spot_label'] ?? ''), 140);
$town = (string)($_POST['town'] ?? '');
$kind = (string)($_POST['kind'] ?? '');
$details = vl_clean((string)($_POST['details'] ?? ''), 600);
$email = vl_clean((string)($_POST['contact_email'] ?? ''), PK_EMAIL_MAX);
if (!preg_match('/^[a-z0-9][a-z0-9-]{1,60}$/', $ref) && $ref !== 'other') pk_done(false, 'Please choose which lot or street this is about.', 400);
if (!isset(PK_KINDS[$kind])) pk_done(false, 'Please choose what is wrong.', 400);
if (!in_array($town, ['', 'batavia', 'geneva', 'st-charles'], true)) $town = '';
if (mb_strlen($details) < 10) pk_done(false, 'Please tell us a little more (at least 10 characters).', 400);
if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) pk_done(false, 'That email does not look right. It is optional and private; you can leave it blank.', 400);
if (!legal_consent_accepted()) pk_done(false, LEGAL_AGREE_ERROR, 400);
$isTest = vl_is_test([$details]) ? 1 : 0;
try {
    $pdo = poll_db();
    parking_init_schema($pdo);
    $ipHash = poll_hmac(photo_ip_key(), 'pk');
    if (!poll_rate_limit($pdo, poll_hmac(photo_ip_key(), 'pk-rate'), 5, 3600)) pk_done(false, 'Please wait a bit and try again.', 429);
    if (!parking_rate_ok($pdo, $ipHash)) pk_done(false, 'You have sent several corrections today. Please try again tomorrow.', 429);
    $pdo->prepare('INSERT INTO parking_corrections (spot_ref, spot_label, town, kind, details, contact_email, ip_hash, status, is_test) VALUES (?,?,?,?,?,?,?,?,?)')
        ->execute([$ref, $label, $town, $kind, $details, $email !== '' ? $email : null, $ipHash, 'held', $isTest]);
    $id = (int)$pdo->lastInsertId();
    legal_consent_record($pdo, 'parking-correction', (string)$id, $ipHash);
    parking_queue_webhook($pdo, $id);
} catch (Throwable $e) {
    error_log('parking correction failed: ' . $e->getMessage());
    pk_done(false, 'Your correction could not be saved just now. Please try again shortly.', 500);
}
pk_done(true, PK_THANKS);
