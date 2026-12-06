<?php
/**
 * Public Community Board endpoint (/community/).
 * Posts: clean Shout-Outs publish at once (photos appear after a safety check);
 * flagged Shout-Outs and all Milestones are held for review; clean Lost & Found Pets
 * publish at once (photos held). Also handles reports, pet "Reunited" links,
 * relay messages to a pet poster, and click-to-reveal email. Sends no email.
 */
declare(strict_types=1);
@include_once __DIR__ . '/ntfy-lib.php';
require __DIR__ . '/neighbors-lib.php';
require_once __DIR__ . '/legal-consent.php';

function nb_h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function nb_done(bool $ok, string $state, string $message, int $code = 200, array $extra = []): void {
    if ($ok) { if (function_exists('ntfy_submission')) { ntfy_submission(isset($_POST['relay_id']) ? 'Community Board message' : (NB_BOARDS[strtolower(trim((string)($_POST['board'] ?? '')))] ?? 'Community Board post'), $state, ['title_keys' => ['pet_name', 'honoree', 'message'], 'town_keys' => ['city'], 'url' => '/community/']); } }
    if (poll_wants_json()) {
        poll_json(['ok' => $ok, 'state' => $state, 'message' => $message] + $extra, $ok ? 200 : $code);
    }
    http_response_code($ok ? 200 : $code);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    $title = $ok ? ($state === 'published' ? 'Posted, Thank You!' : 'Received, Thank You!') : 'Please Check Your Post';
    if ($ok && in_array($state, ['reported', 'relayed', 'reunited'], true)) {
        $title = $state === 'reunited' ? 'Wonderful News!' : 'Thank You';
    }
    $links = '<a class="btn btn--gold" href="/community/">Back to the Community Board</a>';
    $extraHtml = '';
    if (!empty($extra['reunite_url'])) {
        $extraHtml = '<p class="submit-result__msg">Save this private link. When your pet is home, open it to mark the post Reunited:<br><a href="'
            . nb_h((string)$extra['reunite_url']) . '">' . nb_h((string)$extra['reunite_url']) . '</a></p>';
    }
    $back = $ok ? '' : '<p class="submit-result__hint">Tip: use your browser’s Back button to keep what you typed.</p>';
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>' . nb_h($title) . ' · Fox Valley Daily Digest</title>'
        . '<link rel="icon" href="/images/favicon.svg" type="image/svg+xml"><link rel="stylesheet" href="/css/styles.css?v=' . (int)@filemtime(dirname(__DIR__) . '/css/styles.css') . '"></head>'
        . '<body class="submit-page"><main id="main" class="section section--cream section--first"><div class="wrap submit-result">'
        . '<p class="section__kicker">Fox Valley Daily Digest</p><h1 class="today-title">' . nb_h($title) . '</h1>'
        . '<p class="submit-result__msg">' . nb_h($message) . '</p>' . $extraHtml . $back
        . '<p class="submit-result__links">' . $links . ' <a href="/">Home</a></p></div></main></body></html>';
    exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? '';
$action = (string)($_POST['action'] ?? $_GET['action'] ?? 'post');

/* Reunited link from the poster (GET shows a confirm button; POST marks it). */
if ($action === 'reunite') {
    $id = (int)($_REQUEST['id'] ?? 0);
    $token = preg_replace('/[^a-f0-9]/', '', (string)($_REQUEST['t'] ?? '')) ?? '';
    if ($method !== 'POST') {
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">'
            . '<title>Mark Reunited · Fox Valley Daily Digest</title><link rel="stylesheet" href="/css/styles.css"></head><body class="submit-page">'
            . '<main id="main" class="section section--cream section--first"><div class="wrap submit-result"><p class="section__kicker">Lost &amp; Found Pets</p>'
            . '<h1 class="today-title">Is Your Pet Home?</h1><p class="submit-result__msg">Tap the button to mark your post Reunited. It stays on the board with a Reunited badge for a week, then comes down.</p>'
            . '<form method="post" action="/api/neighbors.php"><input type="hidden" name="action" value="reunite"><input type="hidden" name="id" value="' . $id . '">'
            . '<input type="hidden" name="t" value="' . nb_h($token) . '"><button class="btn btn--gold" type="submit">Mark Reunited</button></form>'
            . '<p class="submit-result__links"><a href="/community/#pets">Back to Lost &amp; Found Pets</a></p></div></main></body></html>';
        exit;
    }
    if (!poll_origin_ok()) {
        nb_done(false, 'error', 'Invalid request.', 403);
    }
    try {
        $pdo = poll_db();
        nb_init_schema($pdo);
        if (!poll_rate_limit($pdo, poll_hmac(poll_client_ip(), 'nb-reunite'), 10, 3600)) {
            nb_done(false, 'error', 'Please wait a bit and try again.', 429);
        }
        $st = $pdo->prepare("SELECT owner_token FROM neighbors_posts WHERE id = ? AND board = 'pet'");
        $st->execute([$id]);
        $hash = (string)$st->fetchColumn();
        if ($token === '' || $hash === '' || !hash_equals($hash, hash('sha256', $token))) {
            nb_done(false, 'error', 'That Reunited link is not valid. Reply to the Digest and we’ll update the post for you.', 403);
        }
        $exp = poll_now()->modify('+' . NB_REUNITED_DAYS . ' days')->format('Y-m-d H:i:s');
        $pdo->prepare('UPDATE neighbors_posts SET reunited_at = NOW(), expires_at = ? WHERE id = ?')->execute([$exp, $id]);
        nb_write_json($pdo);
    } catch (Throwable $e) {
        error_log('neighbors reunite failed: ' . get_class($e));
        nb_done(false, 'error', 'That could not be saved just now. Please try again shortly.', 500);
    }
    nb_done(true, 'reunited', 'Your post now shows Reunited. Thank you for letting your neighbors know!');
}

if ($method !== 'POST') {
    if (poll_wants_json()) {
        poll_json(['ok' => false, 'error' => 'POST required'], 405);
    }
    header('Location: /community/', true, 303);
    exit;
}
if (!poll_origin_ok()) {
    nb_done(false, 'error', 'Invalid request.', 403);
}
// A body larger than post_max_size arrives with empty $_POST/$_FILES; say so instead of a confusing form error.
$bodyLen = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($bodyLen > NBV_MAX_BYTES + PHOTO_MAX_BYTES + 262144 || ($bodyLen > 0 && empty($_POST) && empty($_FILES))) {
    nb_done(false, 'error', 'That upload is too large. Photos can be up to 10 MB and videos up to 60 MB (30 seconds or shorter), or send your post without them.', 413);
}

/* Report a post: it goes back on hold right away. */
$reportId = (int)($_POST['report_id'] ?? 0);
if ($reportId > 0) {
    try {
        $pdo = poll_db();
        nb_init_schema($pdo);
        if (!poll_rate_limit($pdo, poll_hmac(poll_client_ip(), 'nb-report'), 8, 3600)) {
            nb_done(false, 'error', 'You’ve sent several reports in a short time. Please wait a bit and try again.', 429);
        }
        $st = $pdo->prepare("UPDATE neighbors_posts SET report_count = report_count + 1, status = 'held', hold_reason = 'reported by a reader' WHERE id = ? AND status = 'published'");
        $st->execute([$reportId]);
        if ($st->rowCount() > 0) {
            nb_unpublish_photo($reportId);
            nbv_unpublish($reportId);
            $pdo->prepare("UPDATE neighbors_posts SET photo_status = IF(photo_status = 'published', 'held', photo_status), video_status = IF(video_status = 'published', 'flagged', video_status) WHERE id = ?")->execute([$reportId]);
        }
        nb_write_json($pdo);
    } catch (Throwable $e) {
        error_log('neighbors report failed: ' . get_class($e));
    }
    nb_done(true, 'reported', 'Thanks. We’ll review this post and take it down if it doesn’t belong.');
}

/* Click-to-reveal email for a pet post whose owner chose to show it (JSON only). */
$revealId = (int)($_POST['reveal_id'] ?? 0);
if ($revealId > 0) {
    try {
        $pdo = poll_db();
        nb_init_schema($pdo);
        if (!poll_rate_limit($pdo, poll_hmac(poll_client_ip(), 'nb-reveal'), 15, 3600)) {
            poll_json(['ok' => false, 'error' => 'Please wait a bit and try again.'], 429);
        }
        $st = $pdo->prepare("SELECT email FROM neighbors_posts WHERE id = ? AND board = 'pet' AND status = 'published' AND contact_mode = 'email' AND expires_at >= NOW()");
        $st->execute([$revealId]);
        $email = $st->fetchColumn();
        if (!$email) {
            poll_json(['ok' => false, 'error' => 'Not available.'], 404);
        }
        poll_json(['ok' => true, 'email' => (string)$email]);
    } catch (Throwable $e) {
        poll_json(['ok' => false, 'error' => 'Not available right now.'], 500);
    }
}

/* Relay a message to a pet poster through the Digest (held in the private inbox). */
$relayId = (int)($_POST['relay_id'] ?? 0);
if ($relayId > 0) {
    if (trim((string)($_POST['website'] ?? '')) !== '') {
        nb_done(true, 'relayed', 'Thanks! Your message was received.');
    }
    if (!legal_consent_accepted()) {
        nb_done(false, 'error', LEGAL_AGREE_ERROR, 400);
    }
    $name = submit_clean((string)($_POST['name'] ?? ''), 80);
    $contact = submit_clean((string)($_POST['contact'] ?? ''), 254);
    $msg = submit_clean((string)($_POST['message'] ?? ''), NB_MSG_MAX);
    if (mb_strlen($name) < 2) nb_done(false, 'error', 'Please enter your name.', 400);
    if (mb_strlen($contact) < 7 || (!filter_var($contact, FILTER_VALIDATE_EMAIL) && nb_normalize_phone($contact) === null)) {
        nb_done(false, 'error', 'Please enter an email address or 10-digit phone number so the owner can reach you.', 400);
    }
    if (mb_strlen($msg) < 5) nb_done(false, 'error', 'Please write a short message.', 400);
    try {
        $pdo = poll_db();
        nb_init_schema($pdo);
        $ipHash = poll_hmac(poll_client_ip(), 'nb-relay');
        if (!poll_rate_limit($pdo, $ipHash, 6, 3600)) {
            nb_done(false, 'error', 'You’ve sent several messages in a short time. Please wait a bit and try again.', 429);
        }
        $st = $pdo->prepare("SELECT id FROM neighbors_posts WHERE id = ? AND board = 'pet' AND status = 'published'");
        $st->execute([$relayId]);
        if (!$st->fetchColumn()) {
            nb_done(false, 'error', 'That post is no longer on the board.', 404);
        }
        $pdo->prepare('INSERT INTO neighbors_messages (post_id, sender_name, sender_contact, message, ip_hash) VALUES (?,?,?,?,?)')
            ->execute([$relayId, $name, $contact, $msg, $ipHash]);
        legal_consent_record($pdo, 'neighbors_relay', (string)$pdo->lastInsertId(), $ipHash);
    } catch (Throwable $e) {
        error_log('neighbors relay failed: ' . get_class($e));
        nb_done(false, 'error', 'Your message could not be saved just now. Please try again shortly.', 500);
    }
    nb_done(true, 'relayed', 'Thanks! The Digest team passes messages to the pet’s owner, usually within a few hours during the day.');
}

/* ---------------- new post ---------------- */
$heldMsg = 'Thanks! We received your post. It needs a quick review before it appears on the Community Board.';
$shoutLiveMsg = 'Your Shout-Out is live! It’s now on the Community Board.';
$shoutLivePhotoMsg = 'Your Shout-Out is live! It’s now on the Community Board. The photo appears in a moment after a quick safety check.';
$shoutLiveVideoMsg = 'Your Shout-Out is live! It’s now on the Community Board. Your video appears after a safety check, usually within a few minutes.';
$shoutHeldMsg = 'Thanks. We’d like to take a quick look at this one before it appears on the Community Board.';
if (trim((string)($_POST['website'] ?? '')) !== '') {
    nb_done(true, 'held', $heldMsg);
}
if (!legal_consent_accepted()) {
    nb_done(false, 'error', LEGAL_AGREE_ERROR, 400);
}
// Too-fast submissions (under 3 seconds after the form loaded) are almost always bots.
$started = (int)($_POST['started'] ?? 0);
$tooFast = $started > 0 && (time() * 1000 - $started) < 3000;

$board = strtolower(trim((string)($_POST['board'] ?? '')));
if (!isset(NB_BOARDS[$board])) {
    nb_done(false, 'error', 'Please choose a board.', 400);
}
$city = strtolower(trim((string)($_POST['city'] ?? '')));
$message = submit_clean((string)($_POST['message'] ?? ''), NB_MSG_MAX + 50);
$from = submit_clean((string)($_POST['from_name'] ?? ''), 80);
$email = trim((string)($_POST['email'] ?? ''));
$err = function (string $m): void { nb_done(false, 'error', $m, 400); };

if (!isset(NB_CITIES[$city])) $err('Please choose a town: Batavia, Geneva, or St. Charles.');
if (mb_strlen($message) < 10 || mb_strlen($message) > NB_MSG_MAX) $err('Please write a message of 10 to 500 characters.');
if ($email === '' || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) $err('Please enter a valid email address. It stays private.');
if (mb_strlen($from) > 60) $err('Please keep your name under 60 characters.');

$kind = '';
$species = null;
$title = '';
$seenPlace = '';
$seenDate = null;
$contactMode = 'relay';
$phone = null;
if ($board === 'shoutout') {
    $title = submit_clean((string)($_POST['honoree'] ?? ''), 120);
    if (mb_strlen($title) < 2 || mb_strlen($title) > 100) $err('Please name the person, team, or business you’re thanking.');
} elseif ($board === 'milestone') {
    $kind = strtolower(trim((string)($_POST['kind'] ?? '')));
    if (!isset(NB_MILESTONES[$kind])) $err('Please choose the type of milestone.');
    $title = submit_clean((string)($_POST['honoree'] ?? ''), 120);
    if (mb_strlen($title) < 2 || mb_strlen($title) > 100) $err('Please enter who the milestone is for.');
} else { // pet
    $kind = strtolower(trim((string)($_POST['kind'] ?? '')));
    if (!isset(NB_PET_KINDS[$kind])) $err('Please choose Lost or Found.');
    $species = strtolower(trim((string)($_POST['species'] ?? '')));
    if (!isset(NB_SPECIES[$species])) $err('Please choose the kind of animal.');
    $title = submit_clean((string)($_POST['pet_name'] ?? ''), 60);
    if ($title === '') {
        $title = NB_PET_KINDS[$kind] . ' ' . NB_SPECIES[$species];
    }
    $seenPlace = submit_clean((string)($_POST['seen_place'] ?? ''), 160);
    if (mb_strlen($seenPlace) < 3 || mb_strlen($seenPlace) > 140) $err('Please enter where the pet was last seen (a street corner or landmark is best).');
    $seenDate = trim((string)($_POST['seen_date'] ?? ''));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $seenDate)) $err('Please enter the date the pet was last seen.');
    $today = poll_now()->format('Y-m-d');
    if ($seenDate > $today) $err('The last-seen date can’t be in the future.');
    if ($seenDate < poll_now()->modify('-60 days')->format('Y-m-d')) $err('Please use a last-seen date within the past 60 days.');
    $contactMode = strtolower(trim((string)($_POST['contact_mode'] ?? 'relay')));
    if (!in_array($contactMode, NB_CONTACT_MODES, true)) $contactMode = 'relay';
    if ($contactMode === 'phone') {
        $phone = nb_normalize_phone((string)($_POST['phone'] ?? ''));
        if ($phone === null) $err('Please enter a 10-digit phone number to show, or choose another contact option.');
    }
}

$publicBlob = $title . ' ' . $message . ' ' . $from . ' ' . $seenPlace;
$hadContact = nb_has_contact($publicBlob);
$title = nb_strip_contacts($title);
$message = nb_strip_contacts($message);
$from = nb_strip_contacts($from);
$seenPlace = nb_strip_contacts($seenPlace);
if (mb_strlen($title) < 2) $err('Please enter a name that doesn’t include an email or phone number.');
if (mb_strlen($message) < 10) $err('Please write a message that doesn’t include an email or phone number.');
if (nb_is_test($message) && !nb_is_test($title)) {
    $title = 'TEST: ' . $title;
}

$incoming = nb_incoming_photo();
$encoded = null;
if ($incoming) {
    // Shout-Outs use the Reader Photos limits (10 MB, 600 px); Milestones and Pets keep 8 MB and 400 px.
    $maxBytes = $board === 'shoutout' ? NB_SHOUTOUT_PHOTO_MAX_BYTES : NB_PHOTO_MAX_BYTES;
    $minEdge = $board === 'shoutout' ? NB_SHOUTOUT_PHOTO_MIN_EDGE : NB_PHOTO_MIN_EDGE;
    $maxLabel = $board === 'shoutout' ? '10 MB' : '8 MB';
    $e = (int)$incoming['error'];
    if ($e === UPLOAD_ERR_INI_SIZE || $e === UPLOAD_ERR_FORM_SIZE || $incoming['size'] > $maxBytes) {
        nb_done(false, 'error', "That photo is too large. Please send one under $maxLabel, or send your post without a photo.", 413);
    }
    if ($e !== UPLOAD_ERR_OK || !is_uploaded_file($incoming['tmp_name'])) {
        $err('The photo could not be uploaded. Please try again, or send your post without a photo.');
    }
    try {
        $encoded = nb_reencode_upload($incoming['tmp_name'], $incoming['size'], $maxBytes, $minEdge);
    } catch (Throwable $ex) {
        $m = $ex->getMessage();
        if ($m === 'photo too small') $err("That photo is too small. Please use one at least $minEdge pixels on the long edge.");
        if ($m === 'heic unsupported') {
            nb_done(false, 'error', 'We can’t read HEIC files yet. On iPhone, choose “Most Compatible” in Settings › Camera › Formats, or send a JPEG, PNG, or WebP.', 415);
        }
        if ($m === 'photo too large') nb_done(false, 'error', "That photo is too large. Please send one under $maxLabel, or send your post without a photo.", 413);
        if ($m === 'photo type not allowed') {
            nb_done(false, 'error', 'That file does not look like a photo. Please send a JPEG, PNG, WebP, or HEIC image.', 415);
        }
        $err('We couldn’t read that image. Please try a different JPEG, PNG, or WebP.');
    }
}
/* Optional video (Shout-Outs only): length, size and picture are checked here, before anything is stored. */
$videoIn = nbv_incoming();
$videoInfo = null;
if ($videoIn) {
    $ve = (int)$videoIn['error'];
    $discardVideo = static function () use ($videoIn): void {
        if ($videoIn['tmp_name'] !== '' && is_file($videoIn['tmp_name'])) { @unlink($videoIn['tmp_name']); }
    };
    if ($board !== 'shoutout') {
        $discardVideo();
        $err('Videos can only be added to Shout-Outs.');
    }
    if ($ve === UPLOAD_ERR_INI_SIZE || $ve === UPLOAD_ERR_FORM_SIZE || $videoIn['size'] > NBV_MAX_BYTES) {
        $discardVideo();
        nb_done(false, 'error', NBV_MSG_SIZE, 413);
    }
    if ($ve !== UPLOAD_ERR_OK || !is_uploaded_file($videoIn['tmp_name'])) {
        $discardVideo();
        $err('The video could not be uploaded. Please try again, or send your Shout-Out without it.');
    }
    try {
        $videoInfo = nbv_validate($videoIn['tmp_name'], $videoIn['size']);
    } catch (Throwable $ex) {
        $discardVideo();   // a rejected video is deleted right away, never stored
        if ($encoded) { @unlink($encoded[0]); @unlink($encoded[1]); }
        nb_done(false, 'error', $ex->getMessage(), 415);
    }
}
$cleanup = function () use (&$encoded, $videoIn): void {
    if ($encoded) { @unlink($encoded[0]); @unlink($encoded[1]); }
    if ($videoIn && $videoIn['tmp_name'] !== '' && is_file($videoIn['tmp_name'])) { @unlink($videoIn['tmp_name']); }
};

try {
    $pdo = poll_db();
    nb_init_schema($pdo);
    $ip = poll_client_ip();
    $ipHash = poll_hmac($ip, 'neighbors');
    if (!poll_rate_limit($pdo, poll_hmac($ip, 'neighbors-rate'), 5, 3600)) {
        $cleanup();
        nb_done(false, 'error', 'You’ve sent several posts in a short time. Please wait a bit and try again.', 429);
    }
    if ($videoInfo) {
        if (!poll_rate_limit($pdo, poll_hmac($ip, 'neighbors-video-rate'), NBV_PER_DAY, 86400)) {
            $cleanup();
            nb_done(false, 'error', 'You’ve already sent several videos today. Please try again tomorrow, or send your Shout-Out without a video.', 429);
        }
        if (nbv_pending($pdo) >= NBV_PENDING_MAX) {
            $cleanup();
            nb_done(false, 'error', 'We’re checking a lot of videos right now. Please try again in a little while, or send your Shout-Out without a video.', 503);
        }
    }
    $titleKey = submit_title_key($board . ' ' . $title . ' ' . $city . ' ' . mb_substr($message, 0, 40));
    $dup = $pdo->prepare('SELECT status FROM neighbors_posts WHERE ip_hash = ? AND title_key = ? AND created_at >= (NOW() - INTERVAL 7 DAY) LIMIT 1');
    $dup->execute([$ipHash, $titleKey]);
    $prev = $dup->fetchColumn();
    if ($prev !== false) {
        $cleanup();
        nb_done(true, $prev === 'published' ? 'published' : 'held', $prev === 'published' ? 'Thanks! This one is already on the Community Board.' : $heldMsg);
    }

    if ($board === 'shoutout') {
        $reasons = nb_shoutout_screen($title, $message, $from);
        if ($hadContact) {
            $reasons[] = 'contact info in public text';
        }
        if ($tooFast) {
            $reasons[] = 'sent too fast';
        }
    } else {
        $reasons = nb_screen($pdo, [
            'board' => $board, 'title' => $title, 'title_key' => $titleKey, 'message' => $message,
            'from_name' => $from, 'seen_place' => $seenPlace, 'had_contact' => $hadContact,
        ]);
        if ($tooFast) $reasons[] = 'sent too fast';
        if ($board !== 'pet') {
            $reasons[] = 'review before posting';
            if ($encoded) {
                $reasons[] = 'photo for review';
            }
        }
    }
    $status = $reasons ? 'held' : 'published';

    $lat = null; $lng = null; $geo = null;
    if ($board === 'pet') {
        $hit = nb_geocode($pdo, $seenPlace, $city);
        if ($hit) {
            $lat = $hit['lat']; $lng = $hit['lng']; $geo = 'ok';
        } else {
            $geo = 'town-only';
        }
    }
    $now = poll_now();
    $expires = $board === 'pet' ? $now->modify('+' . NB_PET_DAYS . ' days') : $now->modify('+' . NB_POST_DAYS . ' days');
    $token = $board === 'pet' ? bin2hex(random_bytes(16)) : null;
    $photoStatus = $encoded ? 'held' : 'none';
    $st = $pdo->prepare('INSERT INTO neighbors_posts (board, kind, species, title, title_key, city, message, from_name, seen_place, seen_date, lat, lng, geocode_status, contact_mode, phone, email, photo, photo_status, owner_token, ip_hash, status, hold_reason, expires_at, video, video_status) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $st->execute([
        $board, $kind, $species, $title, $titleKey, $city, $message, $from !== '' ? $from : null,
        $board === 'pet' ? $seenPlace : null, $board === 'pet' ? $seenDate : null, $lat, $lng, $geo,
        $contactMode, $phone, $email,
        $encoded ? json_encode(['w' => $encoded[2], 'h' => $encoded[3]]) : null, $photoStatus,
        $token ? hash('sha256', $token) : null, $ipHash, $status,
        $reasons ? mb_substr(implode(', ', array_unique($reasons)), 0, 250) : ($encoded && $board !== 'shoutout' ? 'photo for review' : ($encoded && $board === 'shoutout' ? 'photo pending safety check' : ($videoInfo ? 'video pending safety check' : null))),
        $expires->format('Y-m-d H:i:s'),
        $videoInfo ? json_encode(['type' => $videoInfo['type'], 'seconds' => $videoInfo['seconds'], 'w' => $videoInfo['w'], 'h' => $videoInfo['h'], 'raw_bytes' => $videoInfo['bytes']]) : null,
        $videoInfo ? 'held' : 'none',
    ]);
    $id = (int)$pdo->lastInsertId();
    legal_consent_record($pdo, 'neighbors', (string)$id, $ipHash);
    if ($encoded) {
        try {
            nb_store_private($id, $encoded[0], $encoded[1]);
        } catch (Throwable $ex) {
            $cleanup();
            $pdo->prepare("UPDATE neighbors_posts SET photo_status = 'none', photo = NULL WHERE id = ?")->execute([$id]);
        }
    }
    if ($videoInfo) {
        try {
            nbv_store_raw($id, $videoIn['tmp_name'], $videoInfo['type']);
        } catch (Throwable $ex) {
            $cleanup();
            nbv_delete_files($id);
            $pdo->prepare("UPDATE neighbors_posts SET video_status = 'none', video = NULL WHERE id = ?")->execute([$id]);
            $videoInfo = null;
        }
    }
    $extra = [];
    if ($token) {
        $extra['reunite_url'] = 'https://foxvalleydailydigest.com/api/neighbors.php?action=reunite&id=' . $id . '&t=' . $token;
    }
    if ($status === 'published') {
        if ($board === 'shoutout') {
            try {
                nb_maybe_attach_editor_reply($pdo, $id);
            } catch (Throwable $ex) {
                error_log('neighbors editor reply failed');
            }
        }
        try {
            nb_write_json($pdo);
        } catch (Throwable $ex) {
            error_log('neighbors.json write failed');
        }
        if ($board === 'shoutout') {
            if ($videoInfo) {
                nb_queue_webhook($pdo, $id, 'shoutout.photo');
                nb_done(true, 'published', $shoutLiveVideoMsg, 200, $extra + ['id' => $id]);
            }
            if ($encoded) {
                nb_queue_webhook($pdo, $id, 'shoutout.photo');
                nb_done(true, 'published', $shoutLivePhotoMsg, 200, $extra + ['id' => $id]);
            }
            nb_done(true, 'published', $shoutLiveMsg, 200, $extra + ['id' => $id]);
        }
        $msg = 'Thanks! Your pet is now on the Lost & Found board and map. It stays up for 30 days.';
        if ($encoded) {
            $msg .= ' The photo appears after a quick review.';
        }
        nb_done(true, 'published', $msg, 200, $extra + ['id' => $id]);
    }
    if ($board === 'shoutout') {
        nb_queue_webhook($pdo, $id, 'shoutout.held');
        nb_done(true, 'held', $shoutHeldMsg, 200, $extra);
    }
    nb_done(true, 'held', $encoded ? $heldMsg . ' Your photo is checked at the same time.' : $heldMsg, 200, $extra);
} catch (Throwable $e) {
    $cleanup();
    error_log('neighbors failed: ' . get_class($e) . ' ' . $e->getMessage());
    nb_done(false, 'error', 'Your post could not be saved just now. Please try again shortly.', 500);
}
