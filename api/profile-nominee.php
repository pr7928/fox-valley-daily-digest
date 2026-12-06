<?php
/**
 * The nominee's private page for "Get to Know Your Neighbors" (opened from the emailed consent link).
 * GET  ?t=TOKEN        shows who nominated them, then "Yes, I'd like to share my story" (the profile form) or "No thanks".
 * POST decision=decline  erases the nominee's name and email (kept only as a one-way hash so they are never invited again).
 * POST decision=accept   the nominee fills in or approves the profile, ticks the consent box, and submits. Only then is
 *                        a profile created as `held` for Paul. Paul still approves every profile before it goes live.
 * The link is a 64-hex secret, expires after 14 days, is noindex, no-store, and never sent in a Referer.
 */
declare(strict_types=1);
@include_once __DIR__ . '/ntfy-lib.php';
require_once __DIR__ . '/profiles-lib.php';

header('Referrer-Policy: same-origin');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');

function gtkn_page(string $title, string $body, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex,nofollow"><meta name="referrer" content="same-origin"><title>' . gtk_h($title) . ' · Fox Valley Daily Digest</title>'
        . '<link rel="stylesheet" href="/css/styles.css"><link rel="stylesheet" href="/css/neighbors.css"><link rel="stylesheet" href="/css/get-to-know.css"></head>'
        . '<body class="submit-page gtk-nominee"><main id="main" class="section section--cream section--first"><div class="wrap gtk-nominee__wrap">'
        . '<p class="section__kicker">Get to Know Your Neighbors</p><h1 class="today-title">' . gtk_h($title) . '</h1>' . $body
        . '<p class="submit-result__links"><a class="btn btn--gold" href="/get-to-know/">See Get to Know Your Neighbors</a></p>'
        . '</div></main></body></html>';
    exit;
}

$token = (string)($_GET['t'] ?? $_POST['t'] ?? '');
try {
    $pdo = poll_db();
    gtk_init_schema($pdo);
    gtk_expire_stale($pdo);
    $row = gtk_token_row($pdo, $token);
} catch (Throwable $e) {
    error_log('profile nominee db failed: ' . $e->getMessage());
    gtkn_page('Please Try Again', '<p class="submit-result__msg">This page could not load just now. Please try the link again in a little while.</p>', 500);
}
if (!$row || (string)$row['status'] !== 'awaiting_consent') {
    $why = ($row && (string)$row['status'] === 'held') ? 'Thank you. Your profile was already sent and is waiting for a quick review.'
        : 'This invitation link is no longer active. It may have expired, or it may already have been used. Nothing about you is published.';
    gtkn_page('Invitation Not Available', '<p class="submit-result__msg">' . gtk_h($why) . '</p>');
}
$id = (int)$row['id'];
$first = (string)$row['first_name'];
$nominator = (string)($row['nominator_name'] ?? 'A neighbor');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!poll_origin_ok()) gtkn_page('Invalid Request', '<p class="submit-result__msg">Invalid request.</p>', 403);
    $decision = (string)($_POST['decision'] ?? '');
    if ($decision === 'decline') {
        gtk_erase_nominee($pdo, $id, 'declined', true);
        gtkn_page('No Problem', '<p class="submit-result__msg">Thanks for letting us know. Nothing about you was published, and we erased your name and email from the nomination. We will not invite you again.</p>');
    }
    if ($decision !== 'accept') gtkn_page('Invalid Request', '<p class="submit-result__msg">Invalid request.</p>', 400);

    [$v, $err] = gtk_read_fields(true);
    $consent = strtolower((string)($_POST['consent'] ?? ''));
    if ($err === null && !in_array($consent, ['1', 'yes', 'on', 'true'], true)) {
        $err = 'Please tick the box to confirm you agree to have this profile shown on Get to Know Your Neighbors after it is reviewed.';
    }
    $media = ['photo' => null, 'video' => null];
    if ($err === null) {
        try {
            $media = gtk_intake_media();
        } catch (RuntimeException $ex) {
            $err = $ex->getMessage();
        }
    }
    if ($err !== null) {
        gtkn_form($row, $v, $err, $token);
    }
    $flags = gtk_flags(array_merge(gtk_flag_texts($v), [(string)($row['nominator_note'] ?? '')]));
    $initial = $v['show_initial'] === '1';
    try {
        if (!poll_rate_limit($pdo, poll_hmac(poll_client_ip(), 'gtk-nominee-rate'), 10, 3600)) {
            gtk_media_discard($media);
            gtkn_page('Please Wait', '<p class="submit-result__msg">Please wait a bit and try again.</p>', 429);
        }
        if (!empty($media['video'])) {
            $pend = (int)$pdo->query("SELECT COUNT(*) FROM neighbor_profiles WHERE video_status = 'raw'")->fetchColumn();
            if ($pend >= GTK_VIDEO_PENDING_MAX) {
                gtk_media_discard($media);
                gtkn_form($row, $v, 'We’re checking a lot of videos right now. Please try again in a little while, or send your profile without a video.', $token);
            }
        }
        $up = $pdo->prepare("UPDATE neighbor_profiles SET status = 'held', first_name = ?, last_name = ?, show_initial = ?, display_name = ?, town = ?,
            headline = ?, story = ?, years_here = ?, fav_spot = ?, advice = ?, links = ?, consented_at = NOW(), token_hash = NULL, consent_expires = NULL,
            flags = ?, hold_reason = 'nominee approved; waiting for review', submitted_at = NOW() WHERE id = ? AND status = 'awaiting_consent'");
        $up->execute([$v['first_name'], $v['last_name'], $initial ? 1 : 0, gtk_display_name($v['first_name'], $v['last_name'], $initial), $v['town'],
            $v['headline'], $v['story'], $v['years_here'] ?: null, $v['fav_spot'] ?: null, $v['advice'] ?: null,
            $v['links_list'] ? json_encode($v['links_list'], JSON_UNESCAPED_SLASHES) : null,
            $flags ? implode('; ', $flags) : null, $id]);
        if ($up->rowCount() < 1) {
            gtk_media_discard($media);
            gtkn_page('Invitation Not Available', '<p class="submit-result__msg">This invitation was already used.</p>');
        }
        legal_consent_record($pdo, 'neighbor-profile', (string)$id, poll_hmac(poll_client_ip(), 'gtk'));
        [$ps, $pm, $vs, $vm] = gtk_media_store($id, $media);
        $pdo->prepare('UPDATE neighbor_profiles SET photo_status = ?, photo_meta = ?, video_status = ?, video_meta = ? WHERE id = ?')
            ->execute([$ps, $pm, $vs, $vm, $id]);
        gtk_queue_webhook($pdo, $id);
    } catch (Throwable $e) {
        gtk_media_discard($media);
        error_log('profile nominee save failed: ' . $e->getMessage());
        gtkn_page('Please Try Again', '<p class="submit-result__msg">Your profile could not be saved just now. Please try the link again shortly.</p>', 500);
    }
    if (function_exists('ntfy_submission') && (int)$row['is_test'] !== 1) {
        ntfy_submission('Neighbor profile', 'held', ['title_keys' => [], 'town_keys' => [], 'url' => '/get-to-know/']);
    }
    gtkn_page('Thank You!', '<p class="submit-result__msg">Thank you, ' . gtk_h($v['first_name']) . '! Your profile was sent. A person at the Digest reads every profile before it goes up, so it won’t appear right away. If we have a question, we’ll write to the email this invitation came to.</p>');
}

gtkn_form($row, [
    'first_name' => $first, 'last_name' => (string)$row['last_name'], 'town' => (string)$row['town'], 'show_initial' => '1',
], null, $token);

function gtkn_form(array $row, array $v, ?string $err, string $token): void {
    $first = gtk_h((string)$row['first_name']);
    $nominator = gtk_h((string)($row['nominator_name'] ?? 'A neighbor'));
    $note = trim((string)($row['nominator_note'] ?? ''));
    $noteHtml = $note !== '' ? '<blockquote class="gtk-note"><p>' . nl2br(gtk_h($note)) . '</p><footer>— ' . $nominator . '</footer></blockquote>' : '';
    $body = '<p class="submit-result__msg">Hello ' . $first . '! ' . $nominator . ' nominated you for <strong>Get to Know Your Neighbors</strong>, a friendly page on Fox Valley Daily Digest that shares the stories and talents of people in Batavia, Geneva and St. Charles.</p>'
        . $noteHtml
        . '<p class="gtk-reassure"><strong>Nothing about you has been published, and nothing will be unless you say yes below.</strong> If you say yes, you write (or approve) your own profile, and a person at the Digest reads it before it goes live. You can ask us to remove it any time.</p>'
        . ($err !== null ? '<p class="nb-form__error" role="alert">' . gtk_h($err) . '</p>' : '')
        . '<form class="nb-form gtk-form gtk-form--nominee" method="post" action="/api/profile-nominee.php" enctype="multipart/form-data">'
        . '<input type="hidden" name="t" value="' . gtk_h($token) . '"><input type="hidden" name="decision" value="accept">'
        . '<h2 class="hn-sub">Yes, I’d Like to Share My Story</h2>'
        . '<p class="nb-form__intro">Please check your name and answer a few questions. Your email is never shown.</p>'
        . gtk_fields_html($v, 'gn')
        . '<div class="legal-agree"><label class="legal-agree__label" for="gn-consent"><input class="legal-agree__input" type="checkbox" id="gn-consent" name="consent" value="1" required>'
        . '<span class="legal-agree__text">Yes, I agree to have this profile shown on Get to Know Your Neighbors after it is reviewed.</span></label></div>'
        . gtk_legal_boxes_html('gn')
        . '<button class="btn btn--gold nb-submit" type="submit">Send My Profile for Review</button></form>'
        . '<form class="gtk-decline" method="post" action="/api/profile-nominee.php"><input type="hidden" name="t" value="' . gtk_h($token) . '"><input type="hidden" name="decision" value="decline">'
        . '<h2 class="hn-sub">Not Interested?</h2><p class="nb-form__intro">No problem at all. We will erase your name and email and won’t invite you again.</p>'
        . '<button class="nb-filter__btn" type="submit">No Thanks</button></form>';
    gtkn_page('You Were Nominated, ' . (string)$row['first_name'] . '!', $body, $err !== null ? 400 : 200);
}
