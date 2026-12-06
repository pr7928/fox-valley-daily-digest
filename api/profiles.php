<?php
/**
 * "Get to Know Your Neighbors" intake (/get-to-know/).
 * POST kind=self      "Tell Your Story": the resident writes their own profile. Stored as `held` for Paul. Never auto-posted.
 * POST kind=nominate  "Nominate a Neighbor": stores a PRIVATE nomination (awaiting_consent) and emails the nominee one consent
 *                     link. Nothing about the nominee is public unless they say yes, finish their profile, and Paul approves it.
 * Honeypot, too-fast check, rate limits, required Legal Statements checkbox. Photo (resized) and video (30 s, 1080p) optional.
 */
declare(strict_types=1);
@include_once __DIR__ . '/ntfy-lib.php';
require_once __DIR__ . '/profiles-lib.php';

function gtk_done(bool $ok, string $state, string $message, int $code = 200): void {
    if ($ok && $state !== 'quiet' && $state !== 'nominated' && function_exists('ntfy_submission')) {
        ntfy_submission('Neighbor profile', $state, ['title_keys' => [], 'town_keys' => ['town'], 'url' => '/get-to-know/']);
    }
    if (poll_wants_json()) {
        poll_json(['ok' => $ok, 'state' => $ok && $state === 'quiet' ? 'received' : $state, 'message' => $message], $ok ? 200 : $code);
    }
    http_response_code($ok ? 200 : $code);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    $title = $ok ? 'Thank You!' : 'Please Check Your Post';
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>' . gtk_h($title) . ' · Fox Valley Daily Digest</title>'
        . '<link rel="stylesheet" href="/css/styles.css"></head><body class="submit-page"><main id="main" class="section section--cream section--first"><div class="wrap submit-result">'
        . '<p class="section__kicker">Get to Know Your Neighbors</p><h1 class="today-title">' . gtk_h($title) . '</h1><p class="submit-result__msg">' . gtk_h($message) . '</p>'
        . '<p class="submit-result__links"><a class="btn btn--gold" href="/get-to-know/">Back to Get to Know Your Neighbors</a></p></div></main></body></html>';
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: /get-to-know/', true, 303);
    exit;
}
$bodyLen = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($bodyLen > NBV_MAX_BYTES + NB_PHOTO_MAX_BYTES + 262144 || ($bodyLen > 0 && empty($_POST) && empty($_FILES))) {
    gtk_done(false, 'error', 'That upload is too large. Photos must be under 8 MB and videos under 60 MB and 30 seconds.', 413);
}
if (!poll_origin_ok()) gtk_done(false, 'error', 'Invalid request.', 403);

// Honeypot and too-fast: pretend success, store nothing.
$kind = (string)($_POST['kind'] ?? 'self');
$quietMsg = $kind === 'nominate' ? GTK_THANKS_NOMINATE : GTK_THANKS_SELF;
if (trim((string)($_POST['website'] ?? '')) !== '') gtk_done(true, 'quiet', $quietMsg);
$started = (int)($_POST['started'] ?? 0);
if ($started > 0 && (time() * 1000 - $started) < 3000) gtk_done(true, 'quiet', $quietMsg);
if (!in_array($kind, ['self', 'nominate'], true)) gtk_done(false, 'error', 'Invalid request.', 400);
if (!legal_consent_accepted()) gtk_done(false, 'error', LEGAL_AGREE_ERROR, 400);

try {
    $pdo = poll_db();
    gtk_init_schema($pdo);
    $ip = poll_client_ip();
    $ipHash = poll_hmac($ip, 'gtk');
    gtk_expire_stale($pdo);
} catch (Throwable $e) {
    error_log('profiles db failed: ' . $e->getMessage());
    gtk_done(false, 'error', 'This could not be saved just now. Please try again shortly.', 500);
}

/* ---------------------------------------------------------------- Nominate a Neighbor */
if ($kind === 'nominate') {
    $nrName = vl_clean((string)($_POST['nominator_name'] ?? ''), 60);
    $nrEmail = gtk_email((string)($_POST['nominator_email'] ?? ''));
    $first = vl_clean((string)($_POST['nominee_first'] ?? ''), GTK_NAME_MAX);
    $last = vl_clean((string)($_POST['nominee_last'] ?? ''), GTK_NAME_MAX);
    $neEmail = gtk_email((string)($_POST['nominee_email'] ?? ''));
    $town = strtolower(trim((string)($_POST['nominee_town'] ?? '')));
    $note = gtk_clean_text((string)($_POST['nominator_note'] ?? ''), GTK_NOTE_MAX);
    if (mb_strlen($nrName) < 2) gtk_done(false, 'error', 'Please enter your name.', 400);
    if ($nrEmail === null) gtk_done(false, 'error', 'Please enter your email so we can reach you if we have a question. It is never shown on the site.', 400);
    if (mb_strlen($first) < 1 || mb_strlen($last) < 1) gtk_done(false, 'error', 'Please enter your neighbor’s first and last name.', 400);
    if ($neEmail === null) gtk_done(false, 'error', 'Please enter your neighbor’s email address. They must say yes before anything about them goes up.', 400);
    if ($neEmail === $nrEmail) gtk_done(false, 'error', 'That is your own email. To share your own story, use “Tell Your Story.”', 400);
    if (!isset(GTK_TOWNS[$town])) gtk_done(false, 'error', 'Please choose your neighbor’s town: Batavia, Geneva or St. Charles.', 400);
    $adult = strtolower((string)($_POST['adult_ok'] ?? ''));
    if (!in_array($adult, ['1', 'yes', 'on', 'true'], true)) gtk_done(false, 'error', 'Please confirm that your neighbor is 18 or older.', 400);
    // Text that is emailed or shown to the nominee is screened; a flagged nomination is stored but never emailed.
    $flags = gtk_flags([$nrName, $first, $last, $note]);
    $isTest = vl_is_test([$nrName, $first, $last, $note]) ? 1 : 0;
    $neHash = gtk_email_hash($neEmail);
    try {
        if (!poll_rate_limit($pdo, poll_hmac($ip, 'gtk-rate'), GTK_BURST_MAX, GTK_BURST_WINDOW)) {
            gtk_done(false, 'error', 'Please wait a bit and try again.', 429);
        }
        if (!gtk_rate_ok($pdo, $ipHash)) {
            gtk_done(false, 'error', 'You can send up to three profiles or nominations a day. Please come back tomorrow.', 429);
        }
        $opt = $pdo->prepare('SELECT 1 FROM neighbor_profile_optout WHERE email_hash = ?');
        $opt->execute([$neHash]);
        if ($opt->fetchColumn() && !$isTest) {
            // That neighbor said no before. Say nothing specific and send nothing.
            gtk_done(true, 'nominated', GTK_THANKS_NOMINATE);
        }
        $dup = $pdo->prepare("SELECT 1 FROM neighbor_profiles WHERE email_hash = ? AND kind = 'nominated' AND created_at >= (NOW() - INTERVAL 30 DAY) AND status IN ('awaiting_consent','held','published') LIMIT 1");
        $dup->execute([$neHash]);
        if ($dup->fetchColumn()) {
            gtk_done(true, 'nominated', GTK_THANKS_NOMINATE);   // already invited; never send a second email
        }
        $token = gtk_token_new();
        $status = $flags ? 'rejected' : 'awaiting_consent';
        $st = $pdo->prepare("INSERT INTO neighbor_profiles
            (kind, status, first_name, last_name, show_initial, display_name, town, contact_email, email_hash, nominator_name, nominator_email,
             nominator_note, token_hash, consent_expires, flags, hold_reason, ip_hash, is_test)
            VALUES ('nominated', ?, ?, ?, 1, ?, ?, ?, ?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL " . GTK_CONSENT_DAYS . " DAY), ?, ?, ?, ?)");
        $st->execute([$status, $first, $last, gtk_display_name($first, $last, true), $town, $neEmail, $neHash, $nrName, $nrEmail,
            $note !== '' ? $note : null, $flags ? null : hash('sha256', $token), $flags ? implode('; ', $flags) : null,
            $flags ? 'nomination text flagged; no email sent' : null, $ipHash, $isTest]);
        $id = (int)$pdo->lastInsertId();
        legal_consent_record($pdo, 'neighbor-nominate', (string)$id, $ipHash);
        if (!$flags) {
            gtk_send_consent_email($pdo, $neEmail, $first, $nrName, $token);
        }
    } catch (Throwable $e) {
        error_log('profile nomination failed: ' . $e->getMessage());
        gtk_done(false, 'error', 'Your nomination could not be saved just now. Please try again shortly.', 500);
    }
    gtk_done(true, $isTest ? 'quiet' : 'nominated', GTK_THANKS_NOMINATE);
}

/* ---------------------------------------------------------------- Tell Your Story */
[$v, $err] = gtk_read_fields(true);
$email = gtk_email((string)($_POST['contact_email'] ?? ''));
if ($err === null && $email === null) $err = 'Please enter a valid contact email. It is never shown on the site.';
if ($err !== null) {
    gtk_done(false, 'error', $err, 400);
}
try {
    $media = gtk_intake_media();
} catch (RuntimeException $ex) {
    gtk_done(false, 'error', $ex->getMessage(), $ex->getCode() >= 400 ? (int)$ex->getCode() : 400);
}
$flags = gtk_flags(gtk_flag_texts($v));
$isTest = vl_is_test([$v['first_name'], $v['headline'], $v['story']]) ? 1 : 0;
$initial = $v['show_initial'] === '1';
try {
    if (!poll_rate_limit($pdo, poll_hmac($ip, 'gtk-rate'), GTK_BURST_MAX, GTK_BURST_WINDOW)) {
        gtk_media_discard($media);
        gtk_done(false, 'error', 'Please wait a bit and try again.', 429);
    }
    if (!gtk_rate_ok($pdo, $ipHash)) {
        gtk_media_discard($media);
        gtk_done(false, 'error', 'You can send up to three profiles or nominations a day. Please come back tomorrow.', 429);
    }
    if (!empty($media['video'])) {
        $pend = (int)$pdo->query("SELECT COUNT(*) FROM neighbor_profiles WHERE video_status = 'raw'")->fetchColumn();
        if ($pend >= GTK_VIDEO_PENDING_MAX) {
            gtk_media_discard($media);
            gtk_done(false, 'error', 'We’re checking a lot of videos right now. Please try again in a little while, or send your story without a video.', 503);
        }
    }
    $st = $pdo->prepare("INSERT INTO neighbor_profiles
        (kind, status, first_name, last_name, show_initial, display_name, town, headline, story, years_here, fav_spot, advice, links,
         contact_email, email_hash, consented_at, flags, hold_reason, ip_hash, is_test, submitted_at)
        VALUES ('self', 'held', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?, ?, ?, ?, NOW())");
    $st->execute([$v['first_name'], $v['last_name'], $initial ? 1 : 0, gtk_display_name($v['first_name'], $v['last_name'], $initial), $v['town'],
        $v['headline'], $v['story'], $v['years_here'] ?: null, $v['fav_spot'] ?: null, $v['advice'] ?: null,
        $v['links_list'] ? json_encode($v['links_list'], JSON_UNESCAPED_SLASHES) : null, $email, gtk_email_hash($email),
        $flags ? implode('; ', $flags) : null, $flags ? 'flagged by the word screen' : 'waiting for review', $ipHash, $isTest]);
    $id = (int)$pdo->lastInsertId();
    legal_consent_record($pdo, 'neighbor-profile', (string)$id, $ipHash);
    [$ps, $pm, $vs, $vm] = gtk_media_store($id, $media);
    $pdo->prepare('UPDATE neighbor_profiles SET photo_status = ?, photo_meta = ?, video_status = ?, video_meta = ? WHERE id = ?')
        ->execute([$ps, $pm, $vs, $vm, $id]);
    gtk_queue_webhook($pdo, $id);
} catch (Throwable $e) {
    gtk_media_discard($media);
    error_log('profile post failed: ' . $e->getMessage());
    gtk_done(false, 'error', 'Your story could not be saved just now. Please try again shortly.', 500);
}
gtk_done(true, $isTest ? 'quiet' : 'held', GTK_THANKS_SELF);
