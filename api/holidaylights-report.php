<?php
/**
 * "Request removal / report a problem" for one Holiday Lights entry. Public form. Every report is HELD for review
 * (nothing is removed instantly); it wakes the reader-submissions routine (event holidaylights.submitted, kind report).
 */
declare(strict_types=1);
@include_once __DIR__ . '/ntfy-lib.php';
require_once __DIR__ . '/holidaylights-lib.php';
require_once __DIR__ . '/legal-consent.php';

const HL_REPORT_REASONS = ['owner' => "I'm the owner and want it removed", 'ended' => 'The display is no longer up', 'wrong' => 'The location or details are wrong', 'other' => 'Something else'];

function hlr_done(bool $ok, string $message, int $code = 200): void {
    if ($ok && function_exists('ntfy_submission')) ntfy_submission('Holiday Lights report', 'held', ['title_keys' => [], 'town_keys' => [], 'url' => '/holiday-lights/']);
    if (poll_wants_json()) poll_json(['ok' => $ok, 'state' => $ok ? 'held' : 'error', 'message' => $message], $ok ? 200 : $code);
    http_response_code($ok ? 200 : $code);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    $h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">'
        . '<title>Holiday Lights · Fox Valley Daily Digest</title><link rel="stylesheet" href="/css/styles.css"></head><body class="submit-page"><main id="main" class="section section--cream section--first"><div class="wrap submit-result">'
        . '<p class="section__kicker">Holiday Lights</p><h1 class="today-title">' . ($ok ? 'Thank You!' : 'Please Check Your Request') . '</h1><p class="submit-result__msg">' . $h($message) . '</p>'
        . '<p class="submit-result__links"><a class="btn btn--gold" href="/holiday-lights/">Back to Holiday Lights</a></p></div></main></body></html>';
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') { header('Location: /holiday-lights/', true, 303); exit; }
if (!poll_origin_ok()) hlr_done(false, 'Invalid request.', 403);
if (trim((string)($_POST['website'] ?? '')) !== '') hlr_done(true, HL_REPORT_THANKS);
$started = (int)($_POST['started'] ?? 0);
if ($started > 0 && (time() * 1000 - $started) < 2000) hlr_done(true, HL_REPORT_THANKS);

$ref = trim((string)($_POST['ref'] ?? ''));
$reason = (string)($_POST['reason'] ?? '');
$details = vl_clean((string)($_POST['details'] ?? ''), 400);
$email = vl_clean((string)($_POST['contact_email'] ?? ''), HL_EMAIL_MAX);
if (!preg_match('/^(c\d{1,9}|[a-z0-9][a-z0-9-]{1,58})$/', $ref)) hlr_done(false, 'Please choose which display this is about.', 400);
if (!isset(HL_REPORT_REASONS[$reason])) hlr_done(false, 'Please choose a reason.', 400);
if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) hlr_done(false, 'That email does not look right. It is optional and private; you can leave it blank.', 400);
if ($reason === 'other' && mb_strlen($details) < 10) hlr_done(false, 'Please tell us a little more.', 400);
if (!legal_consent_accepted()) hlr_done(false, LEGAL_AGREE_ERROR, 400);
$isTest = vl_is_test([$details]) ? 1 : 0;
try {
    $pdo = poll_db();
    hl_init_schema($pdo);
    $ipHash = poll_hmac(photo_ip_key(), 'hl');
    if (!poll_rate_limit($pdo, poll_hmac(photo_ip_key(), 'hl-report-rate'), 5, 3600)) hlr_done(false, 'Please wait a bit and try again.', 429);
    if (!hl_rate_ok($pdo, $ipHash, 'holiday_light_reports', 6)) hlr_done(false, 'You have sent several requests today. Please try again tomorrow.', 429);
    $pdo->prepare('INSERT INTO holiday_light_reports (ref, reason, details, contact_email, ip_hash, is_test) VALUES (?,?,?,?,?,?)')
        ->execute([$ref, $reason, $details, $email !== '' ? $email : null, $ipHash, $isTest]);
    $id = (int)$pdo->lastInsertId();
    legal_consent_record($pdo, 'holiday-lights-report', (string)$id, $ipHash);
    hl_queue_webhook($pdo, $id, 'report');
} catch (Throwable $e) {
    error_log('holiday lights report failed: ' . $e->getMessage());
    hlr_done(false, 'Your request could not be saved just now. Please try again shortly.', 500);
}
hlr_done(true, HL_REPORT_THANKS);
