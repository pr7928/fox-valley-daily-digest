<?php
/**
 * Fox Valley Passport public endpoint (/passport/).
 * GET                      month, prize, partner list (public fields only), whether check-ins are open
 * POST action=checkin      code + first name + email -> one entry (one per email per shop per Chicago day)
 * POST action=free         free entry, no code or purchase needed (one per email per Chicago day; Official Rules)
 * POST action=join         a shop asks to join (stored for the editor; no email is sent)
 * POST action=claim        winner confirms the email the claim link went to -> pickup code
 * Bot protection: same-site origin check, honeypot, 2.5-second time-on-page trap, per-IP rate limits, bad-code limit.
 * Emails are never returned. Sends no email.
 */
declare(strict_types=1);
@include_once __DIR__ . '/ntfy-lib.php';
require_once __DIR__ . '/passport-lib.php';
require_once __DIR__ . '/legal-consent.php';

function pp_h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function pp_done(bool $ok, string $state, string $message, int $code = 200, array $extra = []): void {
    if ($ok && in_array($state, ['joined', 'claimed'], true)) { if (function_exists('ntfy_submission')) { ntfy_submission($state === 'joined' ? 'Passport shop inquiry' : 'Passport prize claim', 'received', ['title_keys' => [], 'town_keys' => ['town'], 'url' => '/passport/']); } }
    if (poll_wants_json()) {
        poll_json(['ok' => $ok, 'state' => $state, 'message' => $message] + $extra, $ok ? 200 : $code);
    }
    http_response_code($ok ? 200 : $code);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    $title = $ok ? 'Thank You!' : 'Please Check and Try Again';
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>' . pp_h($title) . ' · Fox Valley Passport</title>'
        . '<link rel="icon" href="/images/favicon.svg" type="image/svg+xml"><link rel="stylesheet" href="/css/styles.css"></head>'
        . '<body class="submit-page"><main id="main" class="section section--cream section--first"><div class="wrap submit-result">'
        . '<p class="section__kicker">Fox Valley Passport</p><h1 class="today-title">' . pp_h($title) . '</h1>'
        . '<p class="submit-result__msg">' . pp_h($message) . '</p>'
        . '<p class="submit-result__links"><a class="btn btn--gold" href="/passport/">Back to the Passport</a> <a href="/">Home</a></p>'
        . '</div></main></body></html>';
    exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
try {
    $pdo = poll_db();
    pp_init_schema($pdo);
} catch (Throwable $e) {
    error_log('passport db: ' . $e->getMessage());
    pp_done(false, 'error', 'The Passport is unavailable right now. Please try again later.', 503);
}
$month = pp_month();

if ($method === 'GET') {
    $partners = pp_public_partners($pdo);
    poll_json(['ok' => true, 'month' => $month, 'monthLabel' => poll_now()->format('F Y'), 'drawDate' => pp_draw_date($month),
               'open' => count($partners) > 0, 'prize' => pp_prize($pdo, $month), 'partners' => $partners]);
}
if ($method !== 'POST') {
    header('Location: /passport/', true, 303);
    exit;
}
if (!poll_origin_ok()) {
    pp_done(false, 'error', 'Invalid request.', 403);
}
$action = strtolower(trim((string)($_POST['action'] ?? '')));
$ipHash = pp_ip_key('passport');

if (!poll_rate_limit($pdo, $ipHash, 12, 60)) {
    pp_done(false, 'slow', 'Too many tries in a short time. Please wait a minute and try again.', 429);
}
// Honeypot and too-fast submissions: pretend success, store nothing.
$bot = trim((string)($_POST['website'] ?? '')) !== '';
// Time on page is measured in the browser (elapsed ms), so a reader whose clock differs from the server's is not
// mistaken for a bot. Under 2.5 seconds from page load to submit is treated as automated.
$elapsed = isset($_POST['elapsed']) ? (int)$_POST['elapsed'] : -1;
if ($elapsed >= 0 && $elapsed < 2500) {
    $bot = true;
}
if ($bot) {
    pp_done(true, 'received', 'Thanks! We got it.');
}
if (!legal_consent_accepted()) {
    pp_done(false, 'error', LEGAL_AGREE_ERROR, 400);
}

if ($action === 'join') {
    $shop = pp_clean((string)($_POST['shop_name'] ?? ''), 120);
    $contactName = pp_clean((string)($_POST['contact_name'] ?? ''), 80);
    $contact = pp_clean((string)($_POST['contact'] ?? ''), 254);
    $town = (string)($_POST['town'] ?? '');
    $msg = pp_clean((string)($_POST['message'] ?? ''), 600);
    if (mb_strlen($shop) < 2 || mb_strlen($contactName) < 2 || mb_strlen($contact) < 5 || !isset(PP_TOWNS[$town])) {
        pp_done(false, 'error', 'Please fill in the shop name, your name, a phone or email, and the town.', 400);
    }
    $pdo->prepare('INSERT INTO passport_inquiries (shop_name, contact_name, contact, town, message, ip_hash, created_at) VALUES (?,?,?,?,?,?,?)')
        ->execute([$shop, $contactName, $contact, $town, $msg, $ipHash, poll_now()->format('Y-m-d H:i:s')]);
    legal_consent_record($pdo, 'passport-join', $pdo->lastInsertId(), $ipHash);
    pp_done(true, 'joined', 'Thank you! We saved your note and will be in touch soon about joining the Fox Valley Passport.');
}

if ($action === 'claim') {
    $token = preg_replace('/[^A-Za-z0-9]/', '', (string)($_POST['token'] ?? '')) ?? '';
    $email = strtolower(trim((string)($_POST['email'] ?? '')));
    if (!poll_rate_limit($pdo, pp_ip_key('passport-claim'), 6, 3600)) {
        pp_done(false, 'slow', 'Too many tries. Please wait an hour and try again.', 429);
    }
    $st = $pdo->prepare('SELECT * FROM passport_winners WHERE token_hash = ?');
    $st->execute([hash('sha256', $token)]);
    $w = $st->fetch();
    if (!$w || $token === '' || !hash_equals((string)$w['email_hash'], pp_email_hash($email))) {
        pp_done(false, 'error', 'That link and email do not match. Use the email address you entered with.', 400);
    }
    if ($w['status'] === 'claimed') {
        pp_done(true, 'claimed', 'Already confirmed. Show this pickup code at the shop: ' . $w['claim_code'], 200, ['claimCode' => $w['claim_code']]);
    }
    if ($w['status'] !== 'pending' || poll_now() > new DateTimeImmutable((string)$w['expires_at'], new DateTimeZone(POLL_TZ))) {
        pp_done(false, 'expired', 'Sorry, this prize claim has expired. Prizes must be claimed within ' . PP_CLAIM_DAYS . ' days.', 410);
    }
    $code = 'PP-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));
    $pdo->prepare("UPDATE passport_winners SET status = 'claimed', claimed_at = ?, claim_code = ? WHERE id = ?")
        ->execute([poll_now()->format('Y-m-d H:i:s'), $code, $w['id']]);
    $prize = pp_prize($pdo, (string)$w['month']);
    $where = $prize ? ' at ' . $prize['shop'] . ' in ' . $prize['town'] : '';
    pp_done(true, 'claimed', 'Congratulations! Your prize is confirmed. Pick it up' . $where . ' and show this code: ' . $code,
            200, ['claimCode' => $code, 'prize' => $prize]);
}

if ($action !== 'checkin' && $action !== 'free') {
    pp_done(false, 'error', 'Invalid request.', 400);
}
$first = pp_clean((string)($_POST['first_name'] ?? ''), 40);
$email = strtolower(trim((string)($_POST['email'] ?? '')));
if (mb_strlen($first) < 1 || !preg_match('/^[\p{L}\p{M}\' .-]+$/u', $first)) {
    pp_done(false, 'error', 'Please enter your first name.', 400);
}
if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    pp_done(false, 'error', 'Please enter a valid email address. We only use it to reach you if you win.', 400);
}
$emailHash = pp_email_hash($email);
$now = poll_now();
$day = $now->format('Y-m-d');
$partner = null;
if ($action === 'checkin') {
    $partner = pp_partner_for_code($pdo, (string)($_POST['code'] ?? ''));
    if (!$partner) {
        // Count wrong codes separately so guessing is slow: 15 misses per hour per IP.
        if (!poll_rate_limit($pdo, pp_ip_key('passport-badcode'), 15, 3600)) {
            pp_done(false, 'slow', 'Too many codes that did not match. Please try again in an hour.', 429);
        }
        pp_done(false, 'badcode', 'That code did not match a Passport shop this month. Check the sign at the register and try again.', 400);
    }
    $partnerId = (int)$partner['id'];
    $isTest = (int)$partner['is_test'];
    $methodName = 'code';
} else {
    if (!pp_prize($pdo, $month)) {
        pp_done(false, 'closed', 'Free entries open when this month’s drawing has a prize. Please check back soon.', 400);
    }
    $partnerId = 0;
    $isTest = 0;
    $methodName = 'free';
}
try {
    $pdo->prepare('INSERT INTO passport_checkins (month, day, partner_id, method, email, email_hash, first_name, ip_hash, is_test, created_at)
                   VALUES (?,?,?,?,?,?,?,?,?,?)')
        ->execute([$month, $day, $partnerId, $methodName, $email, $emailHash, $first, $ipHash, $isTest, $now->format('Y-m-d H:i:s')]);
    legal_consent_record($pdo, 'passport-' . $methodName, $pdo->lastInsertId(), $ipHash);
    $state = 'checked-in';
} catch (PDOException $e) {
    if ($e->getCode() !== '23000') {
        error_log('passport checkin: ' . $e->getMessage());
        pp_done(false, 'error', 'Something went wrong. Please try again.', 500);
    }
    $state = 'already';
}
$count = pp_entries_for($pdo, $emailHash, $month);
$shop = $partner ? (string)$partner['name'] : '';
$entries = $count . ' entr' . ($count === 1 ? 'y' : 'ies');
if ($state === 'already') {
    $msg = $partner ? "You already checked in at {$shop} today. Come back tomorrow! You have {$entries} this month."
                    : "You already used today’s free entry. You have {$entries} this month.";
} else {
    $msg = $partner ? "You’re checked in at {$shop}, {$first}! You have {$entries} in the " . $now->format('F') . ' drawing.'
                    : "Your free entry is in, {$first}! You have {$entries} in the " . $now->format('F') . ' drawing.';
}
pp_done(true, $state, $msg, 200, ['count' => $count, 'shop' => $shop, 'first' => $first,
                                 'monthLabel' => $now->format('F Y'), 'drawDate' => pp_draw_date($month)]);
