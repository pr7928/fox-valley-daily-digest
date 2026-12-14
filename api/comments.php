<?php
/**
 * Reader Comments endpoint (the dedicated Comments page).
 * POST: save one comment (status "new") for Paul to review. Never published automatically.
 * Sends NO email to the commenter. The only alert is the standard owner alert (ntfy-lib.php, to Paul's own submit@ mailbox).
 */
declare(strict_types=1);
@include_once __DIR__ . '/ntfy-lib.php';
require_once __DIR__ . '/comments-lib.php';
require_once __DIR__ . '/legal-consent.php';

function rc_done(bool $ok, string $state, string $message, int $code = 200, array $extra = []): void {
    if ($ok && $state === 'received') {
        if (function_exists('ntfy_submission')) {
            ntfy_submission(($GLOBALS['rc_type'] ?? 'comment') === 'suggestion' ? 'Reader suggestion' : 'Reader comment', $state, ['title_keys' => [], 'town_keys' => ['town'], 'url' => '/']);
        }
    }
    if (poll_wants_json()) {
        poll_json(['ok' => $ok, 'state' => $state, 'message' => $message] + $extra, $ok ? 200 : $code);
    }
    http_response_code($ok ? 200 : $code);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    $h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $title = $ok ? 'Thank You!' : 'Please Check Your Comment';
    $back = $ok ? '' : '<p class="submit-result__hint">Tip: use your browser’s Back button to keep what you typed.</p>';
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>' . $h($title) . ' · Fox Valley Daily Digest</title>'
        . '<link rel="stylesheet" href="/css/styles.css"></head><body class="submit-page"><main id="main" class="section section--cream section--first"><div class="wrap submit-result">'
        . '<p class="section__kicker">Comments</p><h1 class="today-title">' . $h($title) . '</h1><p class="submit-result__msg">' . $h($message) . '</p>' . $back
        . '<p class="submit-result__links"><a class="btn btn--gold" href="/">Back to the Digest</a></p></div></main></body></html>';
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: /', true, 303);
    exit;
}
$type = strtolower(trim((string)($_POST['type'] ?? 'comment')));
if (!in_array($type, RC_TYPES, true)) $type = 'comment';
$GLOBALS['rc_type'] = $type;
if (!poll_origin_ok()) rc_done(false, 'error', 'Invalid request.', 403);

// Honeypot and too-fast: pretend success, store nothing, send nothing.
if (trim((string)($_POST['website'] ?? $_POST['_honey'] ?? '')) !== '') rc_done(true, 'bot', $type === 'suggestion' ? RC_THANKS_SUGGESTION : RC_THANKS);
$started = (int)($_POST['started'] ?? 0);
if ($started > 0 && (time() * 1000 - $started) < RC_MIN_FILL_MS) rc_done(true, 'bot', $type === 'suggestion' ? RC_THANKS_SUGGESTION : RC_THANKS);

$first = rc_clean((string)($_POST['first_name'] ?? ''), RC_FIRST_MAX);
$last = rc_clean((string)($_POST['last_name'] ?? ''), RC_LAST_MAX);
$email = rc_clean((string)($_POST['email'] ?? ''), RC_EMAIL_MAX);
$cat = strtolower(trim((string)($_POST['category'] ?? '')));
$town = strtolower(trim((string)($_POST['town'] ?? '')));
$pageRaw = rc_clean((string)($_POST['page_url'] ?? ''), RC_URL_MAX);
$msg = rc_clean((string)($_POST['message'] ?? ''), RC_MSG_MAX + 200, true);
$publish = !empty($_POST['publish_ok']) ? 1 : 0;
$reply = !empty($_POST['reply_ok']) ? 1 : 0;

if (mb_strlen($first) < 1) rc_done(false, 'error', 'Please enter your first name.', 400);
if (mb_strlen($last) < 1) rc_done(false, 'error', 'Please enter your last name.', 400);
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) rc_done(false, 'error', 'Please enter a valid email address.', 400);
if (!in_array($cat, RC_TYPE_CATS[$type], true)) rc_done(false, 'error', 'Please choose what this is about.', 400);
if ($town !== '' && !isset(RC_TOWNS[$town])) rc_done(false, 'error', 'Please choose a town from the list, or leave it blank.', 400);
$page = null;
if ($pageRaw !== '') {
    $page = rc_safe_page($pageRaw);
    if ($page === null) rc_done(false, 'error', 'Please enter a valid page address, or leave it blank.', 400);
}
if (mb_strlen($msg) < RC_MSG_MIN) rc_done(false, 'error', 'Please write a little more (at least ' . RC_MSG_MIN . ' characters).', 400);
if (mb_strlen($msg) > RC_MSG_MAX) rc_done(false, 'error', 'Please shorten your comment to ' . RC_MSG_MAX . ' characters or fewer.', 400);
if (preg_match_all('~https?://|www\.~i', $msg) > RC_MAX_LINKS) rc_done(false, 'error', 'Please include no more than ' . RC_MAX_LINKS . ' links in a comment.', 400);
if (!legal_consent_accepted()) rc_done(false, 'error', LEGAL_AGREE_ERROR, 400);

$isTest = rc_is_test([$first, $last, $msg]) ? 1 : 0;
try {
    $pdo = poll_db();
    rc_init_schema($pdo);
    $ip = poll_client_ip();
    $ipHash = poll_hmac($ip, 'rc');
    if (!poll_rate_limit($pdo, poll_hmac($ip, 'rc-rate'), RC_BURST_MAX, RC_BURST_WINDOW)) {
        rc_done(false, 'error', 'Please wait a bit and try again.', 429);
    }
    if (!rc_rate_ok($pdo, $ipHash)) {
        rc_done(false, 'error', 'You can send up to five comments a day. Please come back tomorrow.', 429);
    }
    $st = $pdo->prepare('INSERT INTO reader_comments
        (first_name, last_name, email, type, category, town, page_url, message, publish_ok, reply_ok, ip_hash, status, is_test)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $st->execute([$first, $last, $email, $type, $cat, $town !== '' ? $town : null, $page, $msg, $publish, $reply, $ipHash, 'new', $isTest]);
    $id = (int)$pdo->lastInsertId();
    legal_consent_record($pdo, 'comments', (string)$id, $ipHash);
} catch (Throwable $e) {
    error_log('reader comment failed: ' . $e->getMessage());
    rc_done(false, 'error', 'Your comment could not be saved just now. Please try again shortly.', 500);
}
rc_done(true, 'received', $type === 'suggestion' ? RC_THANKS_SUGGESTION : RC_THANKS);
