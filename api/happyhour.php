<?php
/**
 * Golden Hour on the Fox intake: "Bar owners: submit your specials". PRIVATE PREVIEW: see happyhour-lib.php.
 * POST venue_name, town, days_times, specials, source_link, contact_email (private), contact_name (private, optional), owner_ok, legal_agree.
 * Stored `held`, always. Nothing is published from here. Honeypot, too-fast check, rate limits, Legal Statements checkbox.
 * While HAPPYHOUR_PREVIEW_ONLY, a post without the preview key is refused, and no routine webhook or push fires.
 */
declare(strict_types=1);
@include_once __DIR__ . '/ntfy-lib.php';
require_once __DIR__ . '/happyhour-lib.php';

function hh_done(bool $ok, string $state, string $message, int $code = 200): void {
    if ($ok && $state === 'held' && HAPPYHOUR_NTFY_ENABLED && !HAPPYHOUR_PREVIEW_ONLY && function_exists('ntfy_submission')) {
        ntfy_submission('Golden Hour on the Fox', $state, ['title_keys' => [], 'town_keys' => ['town'], 'url' => '/golden-hour/']);
    }
    if (poll_wants_json()) {
        poll_json(['ok' => $ok, 'state' => $ok && $state === 'quiet' ? 'received' : $state, 'message' => $message], $ok ? 200 : $code);
    }
    http_response_code($ok ? 200 : $code);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex, nofollow');
    $title = $ok ? 'Thank You!' : 'Please Check Your Answers';
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex, nofollow"><title>' . gtk_h($title) . ' · Fox Valley Daily Digest</title>'
        . '<link rel="stylesheet" href="/css/styles.css"></head><body class="submit-page"><main id="main" class="section section--cream section--first"><div class="wrap submit-result">'
        . '<p class="section__kicker">Golden Hour on the Fox</p><h1 class="today-title">' . gtk_h($title) . '</h1><p class="submit-result__msg">' . gtk_h($message) . '</p>'
        . '<p class="submit-result__links"><a class="btn btn--gold" href="javascript:history.back()">Go back</a></p></div></main></body></html>';
    exit;
}

header('X-Robots-Tag: noindex, nofollow');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') { header('Allow: POST'); poll_json(['ok' => false, 'error' => 'POST required'], 405); }
if (HAPPYHOUR_PREVIEW_ONLY && !happyhour_preview_key_ok((string)($_POST['pk'] ?? ''))) {
    poll_json(['ok' => false, 'error' => 'Not found'], 404);   // preview: only the private preview page may post
}
if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 65536) hh_done(false, 'error', 'That submission is too large.', 413);
if (!poll_origin_ok()) hh_done(false, 'error', 'Invalid request.', 403);

if (trim((string)($_POST['website'] ?? '')) !== '') hh_done(true, 'quiet', HAPPYHOUR_THANKS);          // honeypot
$started = (int)($_POST['started'] ?? 0);
if ($started > 0 && (time() * 1000 - $started) < 3000) hh_done(true, 'quiet', HAPPYHOUR_THANKS);       // too fast
if (!legal_consent_accepted()) hh_done(false, 'error', LEGAL_AGREE_ERROR, 400);
$yes = static fn(string $k): bool => in_array(strtolower((string)($_POST[$k] ?? '')), ['1', 'yes', 'on', 'true'], true);

try {
    $pdo = poll_db();
    happyhour_init_schema($pdo);
    $ipHash = poll_hmac(poll_client_ip(), 'happyhour');
} catch (Throwable $e) {
    error_log('happyhour db failed: ' . $e->getMessage());
    hh_done(false, 'error', 'This could not be saved just now. Please try again shortly.', 500);
}
$preview = HAPPYHOUR_PREVIEW_ONLY ? 1 : 0;
$town = strtolower(trim((string)($_POST['town'] ?? '')));
if (!isset(HAPPYHOUR_TOWNS[$town])) hh_done(false, 'error', 'Please choose the venue’s town: Batavia, Geneva or St. Charles.', 400);
$venue = vl_clean((string)($_POST['venue_name'] ?? ''), HAPPYHOUR_NAME_MAX);
if (mb_strlen($venue) < 2) hh_done(false, 'error', 'Please enter the venue name.', 400);
$addr = vl_clean((string)($_POST['address'] ?? ''), 160);
$times = vl_clean((string)($_POST['days_times'] ?? ''), HAPPYHOUR_TIMES_MAX);
if (mb_strlen($times) < 4) hh_done(false, 'error', 'Please tell us the days and times, for example “Mon–Fri, 3–6 PM.”', 400);
$specials = gtk_clean_text((string)($_POST['specials'] ?? ''), HAPPYHOUR_SPECIALS_MAX);
if (mb_strlen($specials) < HAPPYHOUR_SPECIALS_MIN) hh_done(false, 'error', 'Please list your specials, with prices if you can.', 400);
$linkRaw = vl_clean((string)($_POST['source_link'] ?? ''), 300);
if ($linkRaw === '') hh_done(false, 'error', 'Please give us a link to your own website, menu or recent post where the specials are posted. We check every special before listing it.', 400);
if (!preg_match('~^https?://~i', $linkRaw)) $linkRaw = 'https://' . $linkRaw;
$link = vl_safe_url($linkRaw);
if ($link === null) hh_done(false, 'error', 'That link does not look right. It should look like https://example.com/happy-hour.', 400);
$email = gtk_email((string)($_POST['contact_email'] ?? ''));
if ($email === null) hh_done(false, 'error', 'Please enter your email so we can reach you. It is never shown on the site.', 400);
$contact = vl_clean((string)($_POST['contact_name'] ?? ''), HAPPYHOUR_PERSON_MAX);
if (!$yes('owner_ok')) hh_done(false, 'error', 'Please confirm that you own or manage this venue, or are authorized to share these specials.', 400);

$flagTexts = [$venue, $addr, $times, $specials, $contact];
$flags = happyhour_flags($flagTexts);
$isTest = vl_is_test([$venue, $specials, $contact]) ? 1 : 0;
try {
    if (!poll_rate_limit($pdo, poll_hmac(poll_client_ip(), 'happyhour-rate'), HAPPYHOUR_BURST_MAX, HAPPYHOUR_BURST_WINDOW)) hh_done(false, 'error', 'Please wait a bit and try again.', 429);
    if (!happyhour_rate_ok($pdo, $ipHash)) hh_done(false, 'error', 'You can send up to three submissions a day. Please come back tomorrow.', 429);
    $st = $pdo->prepare("INSERT INTO happyhour_submissions
        (status, venue_name, town, address, days_times, specials, source_link, contact_name, contact_email, consented_at, flags, hold_reason, ip_hash, is_test, is_preview)
        VALUES ('held', ?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?, ?, ?, ?, ?)");
    $st->execute([$venue, $town, $addr ?: null, $times, $specials, $link, $contact ?: null, $email,
        $flags ? implode('; ', $flags) : null, $flags ? 'flagged by the word screen' : 'waiting for a check against the venue’s own source', $ipHash, $isTest, $preview]);
    $id = (int)$pdo->lastInsertId();
    legal_consent_record($pdo, 'happyhour', (string)$id, $ipHash);
    happyhour_queue_webhook($pdo, $id);
} catch (Throwable $e) {
    error_log('happyhour post failed: ' . $e->getMessage());
    hh_done(false, 'error', 'Your specials could not be saved just now. Please try again shortly.' . (HAPPYHOUR_PREVIEW_ONLY ? ' [preview debug: ' . $e->getMessage() . ']' : ''), 500);
}
hh_done(true, $isTest ? 'quiet' : 'held', HAPPYHOUR_THANKS);
