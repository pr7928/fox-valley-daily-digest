<?php
/**
 * "Share an Obituary" endpoint (/obituaries/#share).
 * POST: store one family submission as "held" (ALWAYS; Paul reviews every one). Nothing is public until approved.
 * Honeypot + too-fast check, required accuracy confirmation and Legal Statements checkbox, rate limit 3/day per IP.
 * Sends no email. TEST: names are quiet (no webhook, no phone alert) and never public.
 */
declare(strict_types=1);
@include_once __DIR__ . '/ntfy-lib.php';
require_once __DIR__ . '/obituaries-lib.php';
require_once __DIR__ . '/legal-consent.php';

function ob_done(bool $ok, string $state, string $message, int $code = 200): void {
    if ($ok && $state !== 'quiet' && function_exists('ntfy_submission')) {
        ntfy_submission('Obituary shared', 'held', ['title_keys' => [], 'town_keys' => ['town'], 'url' => '/obituaries/']);
    }
    if (poll_wants_json()) {
        poll_json(['ok' => $ok, 'state' => $ok ? 'received' : $state, 'message' => $message], $ok ? 200 : $code);
    }
    http_response_code($ok ? 200 : $code);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    $h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $title = $ok ? 'Thank You' : 'Please Check Your Submission';
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>' . $h($title) . ' · Fox Valley Daily Digest</title>'
        . '<link rel="stylesheet" href="/css/styles.css"></head><body class="submit-page"><main id="main" class="section section--cream section--first"><div class="wrap submit-result">'
        . '<p class="section__kicker">Obituaries</p><h1 class="today-title">' . $h($title) . '</h1><p class="submit-result__msg">' . $h($message) . '</p>'
        . '<p class="submit-result__links"><a class="btn btn--gold" href="/obituaries/">Back to Obituaries</a></p></div></main></body></html>';
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: /obituaries/#share', true, 303);
    exit;
}
if (!poll_origin_ok()) ob_done(false, 'error', 'Invalid request.', 403);

if (trim((string)($_POST['website'] ?? '')) !== '') ob_done(true, 'quiet', OB_THANKS);
$started = (int)($_POST['started'] ?? 0);
if ($started > 0 && (time() * 1000 - $started) < 3000) ob_done(true, 'quiet', OB_THANKS);

$tz = new DateTimeZone('America/Chicago');
$today = poll_now()->format('Y-m-d');
$dateOk = static function (string $raw) use ($tz): ?string {
    if ($raw === '') return null;
    $d = DateTime::createFromFormat('!Y-m-d', $raw, $tz);
    return ($d && $d->format('Y-m-d') === $raw) ? $raw : null;
};

$name = vl_clean((string)($_POST['deceased_name'] ?? ''), OB_NAME_MAX);
$town = strtolower(trim((string)($_POST['town'] ?? '')));
$death = $dateOk(trim((string)($_POST['death_date'] ?? '')));
$birthRaw = trim((string)($_POST['birth_date'] ?? ''));
$birth = $dateOk($birthRaw);
$ageRaw = trim((string)($_POST['age'] ?? ''));
$stype = strtolower(trim((string)($_POST['service_type'] ?? '')));
$sdateRaw = trim((string)($_POST['service_date'] ?? ''));
$sdate = $dateOk($sdateRaw);
$stime = vl_clean((string)($_POST['service_time'] ?? ''), OB_TIME_MAX);
$splace = vl_clean((string)($_POST['service_place'] ?? ''), OB_PLACE_MAX);
$urlRaw = vl_clean((string)($_POST['link'] ?? ''), OB_URL_MAX);
$subName = vl_clean((string)($_POST['submitter_name'] ?? ''), OB_SUBNAME_MAX);
$email = vl_clean((string)($_POST['submitter_email'] ?? ''), OB_EMAIL_MAX);
$rel = strtolower(trim((string)($_POST['relationship'] ?? '')));

if (mb_strlen($name) < 3 || !preg_match('/\p{L}/u', $name)) ob_done(false, 'error', 'Please enter the full name of your loved one.', 400);
if (!isset(OB_TOWNS[$town])) ob_done(false, 'error', 'Please choose a town: Batavia, Geneva or St. Charles.', 400);
if ($death === null) ob_done(false, 'error', 'Please choose the date of passing.', 400);
if ($death > $today) ob_done(false, 'error', 'The date of passing cannot be in the future.', 400);
if ($death < poll_now()->modify('-365 days')->format('Y-m-d')) ob_done(false, 'error', 'We list obituaries from the past year. Please check the date of passing.', 400);
if ($birthRaw !== '' && ($birth === null || $birth > $death)) ob_done(false, 'error', 'Please check the date of birth.', 400);
$age = null;
if ($ageRaw !== '') {
    if (!ctype_digit($ageRaw) || (int)$ageRaw > 115) ob_done(false, 'error', 'Please enter the age as a number, or leave it blank.', 400);
    $age = (int)$ageRaw;
}
if ($stype !== '' && !isset(OB_SERVICE_TYPES[$stype])) ob_done(false, 'error', 'Please choose a service type.', 400);
if ($sdateRaw !== '' && $sdate === null) ob_done(false, 'error', 'Please check the service date.', 400);
if ($sdate !== null && $sdate < $death) ob_done(false, 'error', 'The service date should be on or after the date of passing.', 400);
$url = null;
if ($urlRaw !== '') {
    $url = vl_safe_url($urlRaw);
    if ($url === null) ob_done(false, 'error', 'Please enter a link starting with https://, or leave it blank.', 400);
}
if (mb_strlen($subName) < 2) ob_done(false, 'error', 'Please enter your name. It is never shown on the site.', 400);
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) ob_done(false, 'error', 'Please enter a valid email. It is never shown on the site.', 400);
if (!isset(OB_RELATIONS[$rel])) ob_done(false, 'error', 'Please choose your relationship.', 400);
if ((string)($_POST['confirm'] ?? '') !== '1') ob_done(false, 'error', 'Please confirm the information is accurate and the family is comfortable sharing it.', 400);
if (!legal_consent_accepted()) ob_done(false, 'error', LEGAL_AGREE_ERROR, 400);

$reason = vl_screen(implode(' ', [$name, $stime, $splace, (string)$url, $subName]));
$isTest = vl_is_test([$name]) ? 1 : 0;

try {
    $pdo = poll_db();
    ob_init_schema($pdo);
    $ip = poll_client_ip();
    $ipHash = poll_hmac($ip, 'obit');
    if (!poll_rate_limit($pdo, poll_hmac($ip, 'obit-rate'), OB_BURST_MAX, OB_BURST_WINDOW)) {
        ob_done(false, 'error', 'Please wait a bit and try again.', 429);
    }
    if (!ob_rate_ok($pdo, $ipHash)) {
        ob_done(false, 'error', 'You can share up to three obituaries a day. Please come back tomorrow.', 429);
    }
    $st = $pdo->prepare('INSERT INTO obituary_posts
        (deceased_name, town, age, birth_date, death_date, service_type, service_date, service_time, service_place, link,
         submitter_name, submitter_email, relationship, ip_hash, status, hold_reason, is_test)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $st->execute([$name, $town, $age, $birth, $death, $stype !== '' ? $stype : null, $sdate, $stime !== '' ? $stime : null,
        $splace !== '' ? $splace : null, $url, $subName, $email, $rel, $ipHash, 'held', $reason, $isTest]);
    $id = (int)$pdo->lastInsertId();
    legal_consent_record($pdo, 'obituaries', (string)$id, $ipHash);
    ob_queue_webhook($pdo, $id);
} catch (Throwable $e) {
    error_log('obituary post failed: ' . $e->getMessage());
    ob_done(false, 'error', 'Your submission could not be saved just now. Please try again shortly.', 500);
}
ob_done(true, $isTest ? 'quiet' : 'held', OB_THANKS);
