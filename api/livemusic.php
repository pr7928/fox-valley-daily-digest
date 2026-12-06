<?php
/**
 * "Submit a Show" endpoint (Live Music: /live-music/#submit-show).
 * POST: store one upcoming show as "new" (clean) or "held" (screen flagged). Nothing is public until the
 * reader-submissions routine verifies a real venue in Batavia, Geneva or St. Charles and a family-friendly show
 * and publishes it. Sends no email.
 */
declare(strict_types=1);
@include_once __DIR__ . '/ntfy-lib.php';
require_once __DIR__ . '/livemusic-lib.php';
require_once __DIR__ . '/legal-consent.php';

function lm_done(bool $ok, string $state, string $message, int $code = 200): void {
    if ($ok && $state !== 'quiet') {
        if (function_exists('ntfy_submission')) {
            ntfy_submission('Live Music show', $state, ['title_keys' => [], 'town_keys' => ['town'], 'url' => '/live-music/']);
        }
    }
    if (poll_wants_json()) {
        poll_json(['ok' => $ok, 'state' => $ok && $state === 'quiet' ? 'received' : $state, 'message' => $message], $ok ? 200 : $code);
    }
    http_response_code($ok ? 200 : $code);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    $h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $title = $ok ? 'Thank You!' : 'Please Check Your Show';
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>' . $h($title) . ' · Fox Valley Daily Digest</title>'
        . '<link rel="stylesheet" href="/css/styles.css"></head><body class="submit-page"><main id="main" class="section section--cream section--first"><div class="wrap submit-result">'
        . '<p class="section__kicker">Live Music</p><h1 class="today-title">' . $h($title) . '</h1><p class="submit-result__msg">' . $h($message) . '</p>'
        . '<p class="submit-result__links"><a class="btn btn--gold" href="/live-music/">Back to Live Music</a></p></div></main></body></html>';
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: /live-music/#submit-show', true, 303);
    exit;
}
if (!poll_origin_ok()) lm_done(false, 'error', 'Invalid request.', 403);

// Honeypot and too-fast: pretend success, store nothing.
if (trim((string)($_POST['website'] ?? '')) !== '') lm_done(true, 'quiet', LM_THANKS);
$started = (int)($_POST['started'] ?? 0);
if ($started > 0 && (time() * 1000 - $started) < 3000) lm_done(true, 'quiet', LM_THANKS);

$act = vl_clean((string)($_POST['act'] ?? ''), LM_ACT_MAX);
$venue = vl_clean((string)($_POST['venue'] ?? ''), LM_VENUE_MAX);
$venueId = preg_replace('/[^a-z0-9-]/', '', strtolower(trim((string)($_POST['venue_id'] ?? '')))) ?: '';
$town = strtolower(trim((string)($_POST['town'] ?? '')));
$dateRaw = trim((string)($_POST['show_date'] ?? ''));
$timeRaw = trim((string)($_POST['show_time'] ?? ''));
$urlRaw = vl_clean((string)($_POST['link'] ?? ''), LM_URL_MAX);
$genre = vl_clean((string)($_POST['genre'] ?? ''), LM_GENRE_MAX);
$cost = vl_clean((string)($_POST['cost'] ?? ''), LM_COST_MAX);
$email = vl_clean((string)($_POST['contact_email'] ?? ''), LM_EMAIL_MAX);

if (mb_strlen($act) < 2) lm_done(false, 'error', 'Please enter the band or act name.', 400);
if (mb_strlen($venue) < 2) lm_done(false, 'error', 'Please enter the venue name.', 400);
if (!isset(LM_TOWNS[$town])) lm_done(false, 'error', 'Please choose a town: Batavia, Geneva or St. Charles.', 400);
$d = DateTime::createFromFormat('!Y-m-d', $dateRaw, new DateTimeZone('America/Chicago'));
if (!$d || $d->format('Y-m-d') !== $dateRaw) lm_done(false, 'error', 'Please choose the date of the show.', 400);
if ($dateRaw < poll_now()->format('Y-m-d')) lm_done(false, 'error', 'Live Music lists upcoming shows. Please choose a date that is today or later.', 400);
if ($dateRaw > poll_now()->modify('+' . LM_HORIZON_DAYS . ' days')->format('Y-m-d')) {
    lm_done(false, 'error', 'Please choose a show date within the next six months.', 400);
}
if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $timeRaw)) lm_done(false, 'error', 'Please choose the start time of the show.', 400);
$url = null;
if ($urlRaw !== '') {
    $url = vl_safe_url($urlRaw);
    if ($url === null) lm_done(false, 'error', "Please enter a link starting with https://, or leave the link blank.", 400);
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) lm_done(false, 'error', 'Please enter a valid contact email. It is never shown on the site.', 400);
if (!legal_consent_accepted()) lm_done(false, 'error', LEGAL_AGREE_ERROR, 400);

$reason = vl_screen(implode(' ', [$act, $venue, $genre, $cost, (string)$url]));
$status = $reason === null ? 'new' : 'held';
$isTest = vl_is_test([$act, $venue]) ? 1 : 0;

try {
    $pdo = poll_db();
    lm_init_schema($pdo);
    $ip = poll_client_ip();
    $ipHash = poll_hmac($ip, 'lm');
    if (!poll_rate_limit($pdo, poll_hmac($ip, 'lm-rate'), LM_BURST_MAX, LM_BURST_WINDOW)) {
        lm_done(false, 'error', 'Please wait a bit and try again.', 429);
    }
    if (!lm_rate_ok($pdo, $ipHash)) {
        lm_done(false, 'error', 'You can send up to five shows a day. Please come back tomorrow.', 429);
    }
    $st = $pdo->prepare('INSERT INTO livemusic_posts
        (act, venue_name, venue_id, town, show_date, start_time, link, genre, cost, contact_email, ip_hash, status, hold_reason, is_test)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $st->execute([$act, $venue, $venueId !== '' ? $venueId : null, $town, $dateRaw, $timeRaw . ':00', $url,
        $genre !== '' ? $genre : null, $cost !== '' ? $cost : null, $email, $ipHash, $status, $reason, $isTest]);
    $id = (int)$pdo->lastInsertId();
    legal_consent_record($pdo, 'live-music', (string)$id, $ipHash);
    lm_queue_webhook($pdo, $id);
} catch (Throwable $e) {
    error_log('live music post failed: ' . $e->getMessage());
    lm_done(false, 'error', 'Your show could not be saved just now. Please try again shortly.', 500);
}
if ($isTest) {
    lm_done(true, 'quiet', $status === 'held' ? LM_HELD_THANKS : LM_THANKS);
}
lm_done(true, $status === 'held' ? 'held' : 'received', $status === 'held' ? LM_HELD_THANKS : LM_THANKS);
