<?php
/**
 * Public endpoint for the Real Estate extras (JSON or plain HTML fallback). Sends no email.
 *   POST kind=openhouse   add an open house (date, times, address, optional link)
 *   POST kind=agent       add a free Local Agent directory entry
 *   POST kind=report      report an open house or agent entry (id, what=openhouse|agent)
 * Clean entries post at once; anything flagged is held for review. Past open houses drop off by themselves
 * (read-time filter on the feed + the feed is rewritten on every change); directory entries last a year.
 */
declare(strict_types=1);
@include_once __DIR__ . '/ntfy-lib.php';
require __DIR__ . '/realestate-extras-lib.php';
require_once __DIR__ . '/legal-consent.php';

function rx_h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function rx_done(bool $ok, string $state, string $message, int $code = 200, array $extra = [], string $ntfyKind = ''): void {
    if ($ok && $ntfyKind !== '' && function_exists('ntfy_submission')) {
        ntfy_submission($ntfyKind, $state, ['title' => (string)($extra['_title'] ?? ''), 'town_keys' => ['city', 'towns'], 'url' => '/real-estate/']);
    }
    unset($extra['_title']);
    if (poll_wants_json()) {
        poll_json(['ok' => $ok, 'state' => $state, 'message' => $message] + $extra, $ok ? 200 : $code);
    }
    http_response_code($ok ? 200 : $code);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    $title = $ok ? 'Thank you!' : 'Please check your entry';
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>'
        . rx_h($title) . ' · Fox Valley Daily Digest</title><link rel="stylesheet" href="/css/styles.css"></head><body class="submit-page"><main id="main" class="section section--cream section--first"><div class="wrap submit-result">'
        . '<p class="section__kicker">Fox Valley Daily Digest</p><h1 class="today-title">' . rx_h($title) . '</h1><p class="submit-result__msg">' . rx_h($message) . '</p>'
        . (!empty($extra['manage_url']) ? '<p class="submit-result__msg"><strong>Your private link</strong> (save it; shown only once):<br><a href="' . rx_h((string)$extra['manage_url']) . '" rel="noopener">' . rx_h((string)$extra['manage_url']) . '</a></p>' : '')
        . '<p class="submit-result__links"><a class="btn btn--gold" href="/real-estate/">Back to Real Estate</a></p></div></main></body></html>';
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    if (poll_wants_json()) {
        poll_json(['ok' => false, 'error' => 'POST required'], 405);
    }
    header('Location: /real-estate/', true, 303);
    exit;
}
if (!poll_origin_ok()) {
    rx_done(false, 'error', 'Invalid request.', 403);
}
$kind = strtolower(trim((string)($_POST['kind'] ?? '')));
$heldMsg = 'Thanks! We received it. It needs a quick review before it appears.';

if (trim((string)($_POST['website_hp'] ?? '')) !== '') { // honeypot: pretend success, store nothing
    rx_done(true, 'held', $heldMsg);
}

try {
    $pdo = poll_db();
    realestate_init_schema($pdo);
    rex_init_schema($pdo);
} catch (Throwable $e) {
    rx_done(false, 'error', 'This could not be saved just now. Please try again shortly.', 500);
}
$ip = poll_client_ip();
$ipHash = poll_hmac($ip, 'realestate-extras');
$err = function (string $m): void { rx_done(false, 'error', $m, 400); };

/* ---- report ---- */
if ($kind === 'report') {
    $what = (string)($_POST['what'] ?? '');
    $id = (int)($_POST['id'] ?? 0);
    try {
        if (!poll_rate_limit($pdo, poll_hmac($ip, 'realestate-extras-report'), 8, 3600)) {
            rx_done(false, 'error', 'You’ve sent several reports in a short time. Please wait a bit and try again.', 429);
        }
        $table = $what === 'openhouse' ? 'realestate_openhouses' : ($what === 'agent' ? 'realestate_agents' : '');
        if ($table !== '' && $id > 0) {
            $pdo->prepare("UPDATE {$table} SET report_count = report_count + 1, status = 'held', hold_reason = 'reported by a reader' WHERE id = ? AND status = 'published'")->execute([$id]);
            rex_rewrite_all($pdo);
        }
    } catch (Throwable $e) {
        error_log('realestate extras report failed: ' . get_class($e));
    }
    rx_done(true, 'reported', 'Thanks. We’ll review it and take it down if it doesn’t belong.');
}

if (!in_array($kind, ['openhouse', 'agent'], true)) {
    $err('Unknown request.');
}
if (!legal_consent_accepted()) {
    rx_done(false, 'error', LEGAL_AGREE_ERROR, 400);
}
$authOk = isset($_POST['auth_ok']) && in_array(strtolower((string)$_POST['auth_ok']), ['1', 'on', 'yes', 'true'], true);
$email = trim((string)($_POST['email'] ?? ''));
if ($email === '' || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    $err('Please enter a valid email address. It stays private.');
}
if (!$authOk) {
    $err($kind === 'openhouse' ? 'Please confirm this open house is real and you are authorized to advertise it.' : 'Please confirm the information is accurate and you are authorized to list yourself here.');
}
$now = poll_now();

/* ---- open house ---- */
if ($kind === 'openhouse') {
    $city = strtolower(trim((string)($_POST['city'] ?? '')));
    $address = submit_clean((string)($_POST['address'] ?? ''), 200);
    $date = trim((string)($_POST['date'] ?? ''));
    $startRaw = trim((string)($_POST['start'] ?? ''));
    $endRaw = trim((string)($_POST['end'] ?? ''));
    $note = submit_clean((string)($_POST['note'] ?? ''), 300);
    $agent = submit_clean((string)($_POST['agent_name'] ?? ''), 80);
    $brokerage = submit_clean((string)($_POST['brokerage'] ?? ''), 80);
    $priceRaw = trim((string)($_POST['price'] ?? ''));
    $link = rex_clean_link((string)($_POST['link'] ?? ''));

    if (!isset(RE_CITIES[$city])) $err('Please choose a town: Batavia, Geneva, or St. Charles.');
    if ($address === '' || mb_strlen($address) > 160) $err('Please enter the street address (160 characters or fewer).');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) $err('Please choose the open house date.');
    if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $startRaw) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $endRaw)) $err('Please choose a start and end time.');
    if ($agent === '') $err('Please enter the hosting agent’s name.');
    if (mb_strlen($note) > REX_OH_NOTE_MAX) $err('Please keep the note to ' . REX_OH_NOTE_MAX . ' characters or fewer.');
    if ($link === null) $err('That link does not look like a web address. Leave it blank, or try again.');
    $price = $priceRaw !== '' ? realestate_parse_price($priceRaw) : null;
    if ($priceRaw !== '' && $price === null) $err('Please enter the price as a number, or leave it blank.');
    try {
        $starts = new DateTimeImmutable($date . ' ' . $startRaw . ':00', $now->getTimezone());
        $ends = new DateTimeImmutable($date . ' ' . $endRaw . ':00', $now->getTimezone());
    } catch (Throwable $e) {
        $err('That date does not look right.');
    }
    if ($ends <= $starts) $err('The end time must be after the start time.');
    if ($ends < $now) $err('That open house time has already passed.');
    if ($starts > $now->modify('+' . REX_OH_MAX_DAYS_AHEAD . ' days')) $err('Please list open houses no more than ' . REX_OH_MAX_DAYS_AHEAD . ' days ahead.');

    $hadContact = realestate_has_contact($address . ' ' . $note . ' ' . $agent . ' ' . $brokerage);
    $address = realestate_strip_contacts($address);
    $note = realestate_strip_contacts($note);
    $agent = realestate_strip_contacts($agent);
    $brokerage = realestate_strip_contacts($brokerage);
    if ($address === '' || $agent === '') $err('Please keep emails and phone numbers out of the address and name fields.');

    try {
        if (!poll_rate_limit($pdo, poll_hmac($ip, 'realestate-oh-rate'), 6, 3600)) {
            rx_done(false, 'error', 'You’ve sent several open houses in a short time. Please wait a bit and try again.', 429);
        }
        $dup = $pdo->prepare("SELECT id FROM realestate_openhouses WHERE city = ? AND address = ? AND starts_at = ? AND status IN ('published','held') LIMIT 1");
        $dup->execute([$city, $address, $starts->format('Y-m-d H:i:s')]);
        if ($dup->fetchColumn()) {
            rx_done(true, 'published', 'Thanks! That open house is already on the list.');
        }
        $p = ['city' => $city, 'address' => $address, 'note' => $note, 'agent_name' => $agent, 'brokerage' => $brokerage, 'link' => (string)$link, 'had_contact' => $hadContact];
        $reasons = rex_oh_screen($pdo, $p);
        $status = $reasons ? 'held' : 'published';
        [$key, $hash] = rex_new_key('o');
        $stmt = $pdo->prepare('INSERT INTO realestate_openhouses (city, address, starts_at, ends_at, price, link, note, agent_name, brokerage, email, manage_hash, ip_hash, status, hold_reason) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $stmt->execute([
            $city, $address, $starts->format('Y-m-d H:i:s'), $ends->format('Y-m-d H:i:s'), $price,
            $link !== '' ? $link : null, $note !== '' ? $note : null, $agent, $brokerage !== '' ? $brokerage : null,
            $email, $hash, $ipHash, $status, $reasons ? mb_substr(implode(', ', $reasons), 0, 250) : null,
        ]);
        $id = (int)$pdo->lastInsertId();
        legal_consent_record($pdo, 'realestate-openhouse', (string)$id, $ipHash);
        rex_rewrite_all($pdo);
        $extra = ['manage_url' => rex_manage_url($key), '_title' => $address];
        if ($status === 'published') {
            rx_done(true, 'published', 'Thanks! Your open house is on the list. It drops off by itself after it ends. Use your private link if you need to remove it sooner.', 200, $extra, 'Open house');
        }
        rx_done(true, 'held', $heldMsg, 200, $extra, 'Open house');
    } catch (Throwable $e) {
        error_log('realestate openhouse failed: ' . get_class($e) . ' ' . $e->getMessage());
        rx_done(false, 'error', 'Your open house could not be saved just now. Please try again shortly.', 500);
    }
}

/* ---- agent directory ---- */
$name = submit_clean((string)($_POST['name'] ?? ''), 80);
$brokerage = submit_clean((string)($_POST['brokerage'] ?? ''), 80);
$bio = submit_clean((string)($_POST['bio'] ?? ''), 400);
$phoneRaw = trim((string)($_POST['phone'] ?? ''));
$website = rex_clean_link((string)($_POST['site_link'] ?? ''));
$towns = $_POST['towns'] ?? [];
$towns = is_array($towns) ? $towns : [$towns];
$towns = array_values(array_unique(array_filter(array_map(static fn ($t) => strtolower(trim((string)$t)), $towns), static fn ($t) => isset(RE_CITIES[$t]))));
if ($name === '') $err('Please enter your name.');
if ($brokerage === '') $err('Please enter your brokerage.');
if (!$towns) $err('Please choose at least one town you serve.');
if (mb_strlen($bio) > REX_AGENT_BIO_MAX) $err('Please keep the short intro to ' . REX_AGENT_BIO_MAX . ' characters or fewer.');
if ($website === null) $err('That website does not look like a web address. Leave it blank, or try again.');
$phone = null;
if ($phoneRaw !== '') {
    $phone = realestate_normalize_phone($phoneRaw);
    if ($phone === null) $err('Please enter a 10-digit U.S. phone number, or leave it blank.');
}
if ($phone === null && $website === '') $err('Please add a phone number or a website so people can reach you.');
$hadContact = realestate_has_contact($name . ' ' . $brokerage . ' ' . $bio);
$name = realestate_strip_contacts($name);
$brokerage = realestate_strip_contacts($brokerage);
$bio = realestate_strip_contacts($bio);
if ($name === '' || $brokerage === '') $err('Please keep emails and phone numbers out of the name and brokerage fields.');

try {
    if (!poll_rate_limit($pdo, poll_hmac($ip, 'realestate-agent-rate'), 4, 3600)) {
        rx_done(false, 'error', 'You’ve sent several entries in a short time. Please wait a bit and try again.', 429);
    }
    $p = ['name' => $name, 'brokerage' => $brokerage, 'bio' => $bio, 'website' => (string)$website, 'had_contact' => $hadContact];
    $reasons = rex_agent_screen($pdo, $p);
    $status = $reasons ? 'held' : 'published';
    [$key, $hash] = rex_new_key('a');
    $expires = $now->modify('+' . REX_AGENT_EXPIRE_DAYS . ' days');
    $stmt = $pdo->prepare('INSERT INTO realestate_agents (name, brokerage, towns, phone, website, bio, email, manage_hash, ip_hash, status, hold_reason, expires_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
    $stmt->execute([
        $name, $brokerage, implode(',', $towns), $phone, $website !== '' ? $website : null, $bio !== '' ? $bio : null,
        $email, $hash, $ipHash, $status, $reasons ? mb_substr(implode(', ', $reasons), 0, 250) : null, $expires->format('Y-m-d H:i:s'),
    ]);
    $id = (int)$pdo->lastInsertId();
    legal_consent_record($pdo, 'realestate-agent', (string)$id, $ipHash);
    rex_rewrite_all($pdo);
    $extra = ['manage_url' => rex_manage_url($key), '_title' => $name];
    if ($status === 'published') {
        rx_done(true, 'published', 'Thanks! You are now in the Local Agent directory, free. Use your private link to renew your entry each year or remove it.', 200, $extra, 'Agent directory');
    }
    rx_done(true, 'held', $heldMsg, 200, $extra, 'Agent directory');
} catch (Throwable $e) {
    error_log('realestate agent failed: ' . get_class($e) . ' ' . $e->getMessage());
    rx_done(false, 'error', 'Your entry could not be saved just now. Please try again shortly.', 500);
}
