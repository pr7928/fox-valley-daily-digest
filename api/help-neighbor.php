<?php
/**
 * Public Help a Neighbor endpoint (/community/#help-a-neighbor). Everything here is free.
 * post    : a help request or an offer. Clean posts publish at once; flagged (or paid/commercial) posts are held for Paul.
 * relay   : "Offer to Help" / "Ask for Help": the message is screened and relayed by email to the other person
 *           (private; contact details are never shown on the site).
 * confirm : the requester's private "Confirm You Were Helped" link (GET shows a button, POST confirms).
 * manage  : the poster's private link (confirm, open again, remove). report: a reader flags a post (held at once).
 */
declare(strict_types=1);
@include_once __DIR__ . '/ntfy-lib.php';
require __DIR__ . '/help-neighbor-lib.php';
require_once __DIR__ . '/legal-consent.php';

function hn_h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function hn_page(string $title, string $bodyHtml, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>' . hn_h($title) . ' · Fox Valley Daily Digest</title>'
        . '<link rel="icon" href="/images/favicon.svg" type="image/svg+xml"><link rel="stylesheet" href="/css/styles.css?v=' . (int)@filemtime(dirname(__DIR__) . '/css/styles.css') . '"></head>'
        . '<body class="submit-page"><main id="main" class="section section--cream section--first"><div class="wrap submit-result">'
        . '<p class="section__kicker">Help a Neighbor</p><h1 class="today-title">' . hn_h($title) . '</h1>' . $bodyHtml
        . '<p class="submit-result__links"><a class="btn btn--gold" href="/community/#help-a-neighbor">Back to Help a Neighbor</a> <a href="/">Home</a></p></div></main></body></html>';
    exit;
}

function hn_done(bool $ok, string $state, string $message, int $code = 200, array $extra = []): void {
    if ($ok) { if (function_exists('ntfy_submission')) { ntfy_submission(isset($_POST['relay_id']) ? 'Help a Neighbor message' : (strtolower((string)($_POST['kind'] ?? '')) === 'request' ? 'Help a Neighbor request' : 'Help a Neighbor offer'), $state, ['title_keys' => [], 'town_keys' => ['city'], 'url' => '/community/']); } }
    if (poll_wants_json()) {
        poll_json(['ok' => $ok, 'state' => $state, 'message' => $message] + $extra, $ok ? 200 : $code);
    }
    $extraHtml = '';
    if (!empty($extra['manage_url'])) {
        $extraHtml = '<p class="submit-result__msg">Save this private link. It lets you confirm you were helped or remove your post:<br><a href="'
            . hn_h((string)$extra['manage_url']) . '">' . hn_h((string)$extra['manage_url']) . '</a></p>';
    }
    if (!empty($extra['confirm_url'])) {
        $extraHtml .= '<p class="submit-result__msg">Save this private link. After you have been helped, open it to confirm:<br><a href="'
            . hn_h((string)$extra['confirm_url']) . '">' . hn_h((string)$extra['confirm_url']) . '</a></p>';
    }
    hn_page($ok ? 'Thank You!' : 'Please Check Your Post', '<p class="submit-result__msg">' . hn_h($message) . '</p>' . $extraHtml
        . ($ok ? '' : '<p class="submit-result__hint">Tip: use your browser’s Back button to keep what you typed.</p>'), $ok ? 200 : $code);
}

function hn_token(string $raw): string {
    return preg_replace('/[^a-f0-9]/', '', strtolower($raw)) ?? '';
}

function hn_first(string $raw, int $max = 40): string {
    $v = submit_clean($raw, $max);
    return preg_replace('/[^\p{L}\p{M}\s\'’.-]/u', '', $v) ?? '';
}

$method = $_SERVER['REQUEST_METHOD'] ?? '';
$action = (string)($_POST['action'] ?? $_GET['action'] ?? 'post');

try {
    $pdo = poll_db();
    hn_init_schema($pdo);
} catch (Throwable $e) {
    hn_done(false, 'error', 'This is unavailable right now. Please try again shortly.', 503);
}

/* ---------------- confirm (requester's private email link) ---------------- */
if ($action === 'confirm') {
    $mid = (int)($_REQUEST['m'] ?? 0);
    $tok = hn_token((string)($_REQUEST['t'] ?? ''));
    $st = $pdo->prepare('SELECT * FROM help_messages WHERE id = ?');
    $st->execute([$mid]);
    $m = $st->fetch(PDO::FETCH_ASSOC);
    $valid = $m && $tok !== '' && (string)$m['confirm_hash'] !== '' && hash_equals((string)$m['confirm_hash'], hash('sha256', $tok));
    if (!$valid) {
        hn_page('That Link Is Not Valid', '<p class="submit-result__msg">This confirmation link is not valid or has been replaced. Please use the newest message we sent you.</p>', 403);
    }
    $who = hn_h((string)$m['direction'] === 'request_offer' ? (string)$m['helper_name'] : (string)$m['helper_name']);
    if ($method !== 'POST') {
        if (!empty($m['confirmed_at'])) {
            hn_page('Already Confirmed', '<p class="submit-result__msg">Thank you. This was already marked as helped.</p>');
        }
        hn_page('Confirm You Were Helped', '<p class="submit-result__msg">Did ' . $who . ' help you? Tap the button to let us know. Your details stay private. Thank you for being part of a neighborly community!</p>'
            . '<form method="post" action="/api/help-neighbor.php"><input type="hidden" name="action" value="confirm"><input type="hidden" name="m" value="' . $mid . '">'
            . '<input type="hidden" name="t" value="' . hn_h($tok) . '"><button class="btn btn--gold" type="submit">Yes, I Was Helped</button></form>');
    }
    if (!poll_origin_ok()) {
        hn_done(false, 'error', 'Invalid request.', 403);
    }
    try {
        [, $state] = hn_confirm($pdo, $mid);
    } catch (Throwable $e) {
        error_log('help-neighbor confirm failed: ' . get_class($e));
        hn_page('Please Try Again', '<p class="submit-result__msg">That could not be saved just now. Please try again shortly.</p>', 500);
    }
    hn_page($state === 'already' ? 'Already Confirmed' : 'Thank You!', '<p class="submit-result__msg">'
        . ($state === 'already' ? 'This was already marked as helped.' : 'Wonderful! Your request is marked Completed. Thank you for letting us know that a neighbor helped.') . '</p>');
}

/* ---------------- manage (poster's private owner link) ---------------- */
if ($action === 'manage') {
    $id = (int)($_REQUEST['id'] ?? 0);
    $tok = hn_token((string)($_REQUEST['t'] ?? ''));
    $st = $pdo->prepare('SELECT * FROM help_posts WHERE id = ?');
    $st->execute([$id]);
    $p = $st->fetch(PDO::FETCH_ASSOC);
    if (!$p || $tok === '' || !hash_equals((string)$p['owner_token'], hash('sha256', $tok))) {
        hn_page('That Link Is Not Valid', '<p class="submit-result__msg">This private link is not valid. If you lost it, reply to the Digest and we’ll help.</p>', 403);
    }
    $note = '';
    if ($method === 'POST') {
        if (!poll_origin_ok()) {
            hn_done(false, 'error', 'Invalid request.', 403);
        }
        $op = (string)($_POST['op'] ?? '');
        try {
            if ($op === 'confirm') {
                $mid = (int)($_POST['m'] ?? 0);
                $own = $pdo->prepare("SELECT id FROM help_messages WHERE id = ? AND post_id = ? AND direction = 'request_offer'");
                $own->execute([$mid, $id]);
                if ($own->fetchColumn()) {
                    [, $state] = hn_confirm($pdo, $mid);
                    $note = $state === 'already' ? 'This request was already marked Completed.' : 'Wonderful! Your request is marked Completed. Thank you!';
                }
            } elseif ($op === 'reopen' && (string)$p['help_status'] === 'matched') {
                $pdo->prepare("UPDATE help_posts SET help_status = 'open' WHERE id = ?")->execute([$id]);
                hn_write_json($pdo);
                $note = 'Your request is open again.';
            } elseif ($op === 'remove') {
                $pdo->prepare("UPDATE help_posts SET status = 'removed' WHERE id = ?")->execute([$id]);
                hn_write_json($pdo);
                hn_page('Post Removed', '<p class="submit-result__msg">Your post has been taken down. Thank you.</p>');
            }
        } catch (Throwable $e) {
            error_log('help-neighbor manage failed: ' . get_class($e));
            $note = 'That could not be saved just now. Please try again shortly.';
        }
        $st->execute([$id]);
        $p = $st->fetch(PDO::FETCH_ASSOC) ?: $p;
    }
    $form = static fn(string $fields, string $label, string $cls = 'btn') => '<form method="post" action="/api/help-neighbor.php" style="margin:.6rem 0"><input type="hidden" name="action" value="manage">'
        . '<input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="t" value="' . hn_h($tok) . '">' . $fields
        . '<button class="' . $cls . '" type="submit">' . hn_h($label) . '</button></form>';
    $html = ($note !== '' ? '<p class="submit-result__msg"><strong>' . hn_h($note) . '</strong></p>' : '');
    $html .= '<p class="submit-result__msg">Your ' . ((string)$p['kind'] === 'request' ? 'request' : 'offer') . ' (' . hn_h(hn_label($p)) . ') is '
        . ((string)$p['status'] === 'published' ? 'on the Community Board' : ((string)$p['status'] === 'held' ? 'waiting for a quick review' : hn_h((string)$p['status']))) . '.'
        . ((string)$p['kind'] === 'request' ? ' Status: <strong>' . hn_h(ucfirst((string)$p['help_status'])) . '</strong>.' : '') . '</p>';
    if ((string)$p['kind'] === 'request') {
        $ms = $pdo->prepare("SELECT id, sender_name, sender_city, confirmed_at FROM help_messages WHERE post_id = ? AND direction = 'request_offer' AND relay_status IN ('sent','logged') ORDER BY id");
        $ms->execute([$id]);
        $rows = $ms->fetchAll(PDO::FETCH_ASSOC);
        $done = (string)$p['help_status'] === 'completed';
        if ($rows) {
            $html .= '<h2>Neighbors Who Offered to Help</h2>';
            foreach ($rows as $r) {
                $label = hn_h((string)$r['sender_name']) . ' from ' . hn_h(NB_CITIES[(string)$r['sender_city']] ?? '');
                $html .= '<div>' . $label . ($r['confirmed_at'] ? ' — <strong>confirmed helped</strong>'
                    : ($done ? '' : $form('<input type="hidden" name="op" value="confirm"><input type="hidden" name="m" value="' . (int)$r['id'] . '">', 'Confirm ' . (string)$r['sender_name'] . ' Helped Me', 'btn btn--gold'))) . '</div>';
            }
        } else {
            $html .= '<p class="submit-result__msg">No neighbor has offered yet. We’ll email you when someone does.</p>';
        }
        if ((string)$p['help_status'] === 'matched') {
            $html .= $form('<input type="hidden" name="op" value="reopen">', 'Open My Request Again');
        }
    }
    if ((string)$p['status'] !== 'removed') {
        $html .= $form('<input type="hidden" name="op" value="remove">', 'Remove My Post');
    }
    hn_page('Manage Your Post', $html);
}

/* ---------------- everything below is a POST ---------------- */
if ($method !== 'POST') {
    if (poll_wants_json()) {
        poll_json(['ok' => false, 'error' => 'POST required'], 405);
    }
    header('Location: /community/#help-a-neighbor', true, 303);
    exit;
}
if (!poll_origin_ok()) {
    hn_done(false, 'error', 'Invalid request.', 403);
}

$heldMsg = 'Thanks! We’d like to take a quick look at this one before it appears. Remember, Help a Neighbor is always free.';

/* Report a post: it goes back on hold right away. */
$reportId = (int)($_POST['report_id'] ?? 0);
if ($reportId > 0) {
    try {
        if (!poll_rate_limit($pdo, poll_hmac(poll_client_ip(), 'hn-report'), 8, 3600)) {
            hn_done(false, 'error', 'You’ve sent several reports in a short time. Please wait a bit and try again.', 429);
        }
        $pdo->prepare("UPDATE help_posts SET report_count = report_count + 1, status = 'held', hold_reason = 'reported by a reader' WHERE id = ? AND status = 'published'")->execute([$reportId]);
        hn_write_json($pdo);
    } catch (Throwable $e) {
        error_log('help-neighbor report failed: ' . get_class($e));
    }
    hn_done(true, 'reported', 'Thanks. We’ll review this post and take it down if it doesn’t belong.');
}

/* ---------------- relay: Offer to Help (on a request) or Ask for Help (on an offer) ---------------- */
$relayId = (int)($_POST['relay_id'] ?? 0);
if ($relayId > 0) {
    if (trim((string)($_POST['website'] ?? '')) !== '') {
        hn_done(true, 'relayed', 'Thanks! Your message was received.');
    }
    if (!legal_consent_accepted()) {
        hn_done(false, 'error', LEGAL_AGREE_ERROR, 400);
    }
    if (!hn_terms_accepted()) {
        hn_done(false, 'error', HN_TERMS_AGREE_ERROR, 400);
    }
    $name = hn_first((string)($_POST['name'] ?? ''), 40);
    $city = strtolower(trim((string)($_POST['city'] ?? '')));
    $contact = submit_clean((string)($_POST['contact'] ?? ''), 254);
    $msg = submit_clean((string)($_POST['message'] ?? ''), HN_MSG_MAX);
    if (mb_strlen($name) < 2) hn_done(false, 'error', 'Please enter your first name.', 400);
    if (!isset(HN_CITIES[$city])) hn_done(false, 'error', 'Please choose your town: Batavia, Geneva, or St. Charles.', 400);
    $isEmail = (bool)filter_var($contact, FILTER_VALIDATE_EMAIL);
    if (mb_strlen($contact) < 7 || (!$isEmail && nb_normalize_phone($contact) === null)) {
        hn_done(false, 'error', 'Please enter an email address or 10-digit phone number so they can reach you. It is only shared privately with them.', 400);
    }
    if ($isEmail && preg_match('/[\r\n]/', $contact)) hn_done(false, 'error', 'Please enter a valid email address.', 400);
    if (mb_strlen($msg) < 5) hn_done(false, 'error', 'Please write a short message.', 400);
    try {
        $ipHash = poll_hmac(poll_client_ip(), 'hn-relay');
        if (!poll_rate_limit($pdo, $ipHash, 6, 3600)) {
            hn_done(false, 'error', 'You’ve sent several messages in a short time. Please wait a bit and try again.', 429);
        }
        $st = $pdo->prepare("SELECT * FROM help_posts WHERE id = ? AND status = 'published' AND expires_at >= ?");
        $st->execute([$relayId, poll_now()->format('Y-m-d H:i:s')]);
        $post = $st->fetch(PDO::FETCH_ASSOC);
        if (!$post) {
            hn_done(false, 'error', 'That post is no longer on the board.', 404);
        }
        if ((string)$post['kind'] === 'request' && (string)$post['help_status'] !== 'open') {
            hn_done(false, 'error', (string)$post['help_status'] === 'completed' ? 'This neighbor has already been helped. Thank you!' : 'A neighbor is already connected with this request. Thank you for offering!', 409);
        }
        $cnt = $pdo->prepare('SELECT COUNT(*) FROM help_messages WHERE post_id = ? AND created_at >= (NOW() - INTERVAL 1 DAY)');
        $cnt->execute([$relayId]);
        if ((int)$cnt->fetchColumn() >= 5) {
            hn_done(false, 'error', 'This neighbor has received several messages today. Please try again tomorrow.', 429);
        }
        $isReq = (string)$post['kind'] === 'request';
        $test = hn_is_test($msg) || hn_is_test($name) ? 1 : 0;
        $why = hn_screen([$name, $msg], false);
        $label = hn_label($post);
        $pdo->prepare('INSERT INTO help_messages (post_id, direction, sender_name, sender_city, sender_contact, message, helper_name, helper_city, helper_contact, requester_name, requester_city, job_label, relay_status, hold_reason, is_test, ip_hash) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([
                $relayId, $isReq ? 'request_offer' : 'offer_ask', $name, $city, $contact, $msg,
                $isReq ? $name : (string)$post['first_name'], $isReq ? $city : (string)$post['city'], $isReq ? $contact : (string)$post['email'],
                $isReq ? (string)$post['first_name'] : $name, $isReq ? (string)$post['city'] : $city,
                mb_substr($label, 0, 160), $why ? 'held' : 'queued', $why ? mb_substr(implode(', ', $why), 0, 250) : null, $test, $ipHash,
            ]);
        $mid = (int)$pdo->lastInsertId();
        legal_consent_record($pdo, 'help_neighbor_relay', (string)$mid, $ipHash);
        hn_record_terms($pdo, 'help_messages', $mid, $ipHash, 'help_neighbor_terms_relay');
        if ($why) {
            hn_done(true, 'held', 'Thanks! We’ll take a quick look at your message before passing it along. Help a Neighbor is always free and family friendly.');
        }
        $st = $pdo->prepare('SELECT * FROM help_messages WHERE id = ?');
        $st->execute([$mid]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        $res = hn_deliver($pdo, $row);
        $pdo->prepare('UPDATE help_messages SET relay_status = ? WHERE id = ?')->execute([$res['status'], $mid]);
        if ($isReq) {
            $pdo->prepare("UPDATE help_posts SET help_status = 'matched' WHERE id = ? AND help_status = 'open'")->execute([$relayId]);
            hn_write_json($pdo);
        }
    } catch (Throwable $e) {
        error_log('help-neighbor relay failed: ' . get_class($e) . ' ' . $e->getMessage());
        hn_done(false, 'error', 'Your message could not be sent just now. Please try again shortly.', 500);
    }
    $extra = [];
    if (!$isReq) {
        $extra['confirm_url'] = hn_confirm_url($mid, $res['token']);
    }
    hn_done(true, 'relayed', $isReq
        ? 'Thank you for offering to help! Your message was sent privately to the neighbor, who will reach out to you. Remember, this is always free.'
        : 'Your message was sent privately to the volunteer, who will reach out to you. Help a Neighbor is always free. After you are helped, you can confirm below.', 200, $extra);
}

/* ---------------- new post ---------------- */
if (trim((string)($_POST['website'] ?? '')) !== '') {
    hn_done(true, 'held', $heldMsg);
}
if (!legal_consent_accepted()) {
    hn_done(false, 'error', LEGAL_AGREE_ERROR, 400);
}
if (!hn_terms_accepted()) {
    hn_done(false, 'error', HN_TERMS_AGREE_ERROR, 400);
}
$started = (int)($_POST['started'] ?? 0);
$tooFast = $started > 0 && (time() * 1000 - $started) < 3000;
$err = function (string $m): void { hn_done(false, 'error', $m, 400); };

$kind = strtolower(trim((string)($_POST['kind'] ?? '')));
if (!isset(HN_KINDS[$kind])) $err('Please choose Request Help or Offer to Help.');
$first = hn_first((string)($_POST['first_name'] ?? ''), 40);
if (mb_strlen($first) < 2) $err('Please enter your first name (letters only).');
$city = strtolower(trim((string)($_POST['city'] ?? '')));
if (!isset(HN_CITIES[$city])) $err('Please choose a town: Batavia, Geneva, or St. Charles.');
$email = trim((string)($_POST['email'] ?? ''));
if ($email === '' || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) $err('Please enter a valid email address. It stays private.');
$phoneRaw = trim((string)($_POST['phone'] ?? ''));
$phone = null;
if ($phoneRaw !== '') {
    $phone = nb_normalize_phone($phoneRaw);
    if ($phone === null) $err('Please enter a 10-digit phone number, or leave it blank. It stays private.');
}
$message = submit_clean((string)($_POST['message'] ?? ''), HN_MSG_MAX + 50);
$category = null; $skills = null; $avail = null;
if ($kind === 'request') {
    $category = strtolower(trim((string)($_POST['category'] ?? '')));
    if (!isset(HN_CATS[$category])) $err('Please choose what kind of help you need.');
    if (mb_strlen($message) < 10 || mb_strlen($message) > HN_MSG_MAX) $err('Please describe what you need in 10 to 500 characters.');
} else {
    $skills = submit_clean((string)($_POST['skills'] ?? ''), 150);
    $avail = submit_clean((string)($_POST['availability'] ?? ''), 150);
    if (mb_strlen($skills) < 3 || mb_strlen($skills) > 120) $err('Please tell us your skills, like Retired Electrician, Yard Work, or Handy Person.');
    if (mb_strlen($avail) < 3 || mb_strlen($avail) > 120) $err('Please tell us when you are available, like Weekday evenings or Saturday mornings.');
    if ($message !== '' && mb_strlen($message) > HN_MSG_MAX) $err('Please keep your note under 500 characters.');
}

$publicBlob = $first . ' ' . $skills . ' ' . $avail . ' ' . $message;
$hadContact = nb_has_contact($publicBlob);
$first = nb_strip_contacts($first);
$skills = $skills !== null ? nb_strip_contacts($skills) : null;
$avail = $avail !== null ? nb_strip_contacts($avail) : null;
$message = nb_strip_contacts($message);
if (mb_strlen($first) < 2) $err('Please enter your first name only, without an email or phone number.');
$test = hn_is_test($message) || hn_is_test((string)$skills) || hn_is_test($first) ? 1 : 0;

try {
    $ip = poll_client_ip();
    $ipHash = poll_hmac($ip, 'help-neighbor');
    if (!poll_rate_limit($pdo, poll_hmac($ip, 'help-neighbor-rate'), 5, 3600)) {
        hn_done(false, 'error', 'You’ve sent several posts in a short time. Please wait a bit and try again.', 429);
    }
    $titleKey = submit_title_key($kind . ' ' . $first . ' ' . $city . ' ' . $category . ' ' . $skills . ' ' . mb_substr($message, 0, 40));
    $dup = $pdo->prepare('SELECT status FROM help_posts WHERE ip_hash = ? AND title_key = ? AND created_at >= (NOW() - INTERVAL 7 DAY) LIMIT 1');
    $dup->execute([$ipHash, $titleKey]);
    $prev = $dup->fetchColumn();
    if ($prev !== false) {
        hn_done(true, $prev === 'published' ? 'published' : 'held', $prev === 'published' ? 'Thanks! This one is already on the board.' : $heldMsg);
    }

    $reasons = hn_screen($kind === 'request' ? [$first, HN_CATS[$category], $message] : [$first, (string)$skills, (string)$avail, $message], true);
    if ($hadContact && !in_array('contact info in public text', $reasons, true)) $reasons[] = 'contact info in public text';
    if ($tooFast) $reasons[] = 'sent too fast';
    $flood = (int)$pdo->query("SELECT COUNT(*) FROM help_posts WHERE status = 'published' AND created_at >= (NOW() - INTERVAL 1 DAY)")->fetchColumn();
    if ($flood >= HN_DAILY_AUTOPUBLISH) $reasons[] = 'daily auto-publish limit';
    $status = $reasons ? 'held' : 'published';
    $token = bin2hex(random_bytes(16));
    $expires = poll_now()->modify('+' . HN_DAYS . ' days')->format('Y-m-d H:i:s');
    $pdo->prepare('INSERT INTO help_posts (kind, first_name, city, category, skills, availability, message, email, phone, title_key, owner_token, ip_hash, status, hold_reason, is_test, expires_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$kind, $first, $city, $category, $skills, $avail, $message, $email, $phone, $titleKey, hash('sha256', $token), $ipHash,
            $status, $reasons ? mb_substr(implode(', ', array_unique($reasons)), 0, 250) : null, $test, $expires]);
    $id = (int)$pdo->lastInsertId();
    legal_consent_record($pdo, 'help_neighbor', (string)$id, $ipHash);
    hn_record_terms($pdo, 'help_posts', $id, $ipHash, 'help_neighbor_terms');
    $extra = ['id' => $id, 'manage_url' => HN_SITE . '/api/help-neighbor.php?action=manage&id=' . $id . '&t=' . $token, 'manage_token' => $token];
    if ($status === 'published') {
        try {
            hn_write_json($pdo);
        } catch (Throwable $ex) {
            error_log('help-neighbor json write failed');
        }
        hn_done(true, 'published', $kind === 'request'
            ? 'Your request is on the board! A neighbor can offer to help, and we’ll email you privately when someone does. Remember, Help a Neighbor is always free.'
            : 'Thank you for offering to help! Your offer is on the board. Neighbors can message you privately, and your contact details are never shown.', 200, $extra);
    }
    hn_done(true, 'held', $heldMsg, 200, $extra);
} catch (Throwable $e) {
    error_log('help-neighbor post failed: ' . get_class($e) . ' ' . $e->getMessage());
    hn_done(false, 'error', 'Your post could not be saved just now. Please try again shortly.', 500);
}
