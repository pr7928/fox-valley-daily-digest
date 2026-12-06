<?php
/**
 * Public Local Deals endpoint.
 * Actions: list (GET), logo (GET, approved deals only), track (POST),
 * and the default POST submits a deal. A clean, family-friendly deal is approved on the
 * spot; anything else is declined (row kept for audit). Never sends email.
 */
declare(strict_types=1);
@include_once __DIR__ . '/ntfy-lib.php';
require __DIR__ . '/deals-lib.php';
require_once __DIR__ . '/legal-consent.php';

function deal_h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function deal_done(bool $ok, string $state, string $message, int $code = 200): void {
    if ($ok || $state === 'declined') { if (function_exists('ntfy_submission')) { ntfy_submission('Local Deal', $state, ['title_keys' => ['offer_headline'], 'town_keys' => ['town'], 'url' => '/deals/']); } }
    if (poll_wants_json()) {
        poll_json([
            'ok' => $ok,
            'state' => $state,
            'message' => $message,
        ], $ok ? 200 : $code);
    }
    http_response_code($ok ? 200 : $code);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    $title = $ok ? ($state === 'posted' ? 'Your Deal Is Posted' : 'Deal Received — Thank You') : 'Please Check Your Deal';
    $links = $ok
        ? '<a class="btn btn--gold" href="/deals/">Back to Local Deals</a> <a href="/deals/submit/">Submit Another Deal</a>'
        : '<a class="btn btn--gold" href="/deals/submit/">Go Back to the Form</a> <a href="/deals/">Local Deals</a>';
    $back = $ok ? '' : '<p class="submit-result__hint">Tip: use your browser’s Back button to keep what you typed.</p>';
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>' . deal_h($title) . ' · Fox Valley Daily Digest</title>'
        . '<link rel="icon" href="/images/favicon.svg" type="image/svg+xml"><link rel="stylesheet" href="/css/styles.css?v=' . (int)@filemtime(dirname(__DIR__) . '/css/styles.css') . '"></head>'
        . '<body class="submit-page"><main id="main" class="section section--cream section--first"><div class="wrap submit-result">'
        . '<p class="section__kicker">Fox Valley Daily Digest</p><h1 class="today-title">' . deal_h($title) . '</h1>'
        . '<p class="submit-result__msg">' . deal_h($message) . '</p>' . $back
        . '<p class="submit-result__links">' . $links . '</p></div></main></body></html>';
    exit;
}

$action = strtolower(trim((string)($_GET['action'] ?? $_POST['action'] ?? '')));
$method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');

try {
    $pdo = poll_db();
    deals_init_schema($pdo);
} catch (Throwable $e) {
    if ($method === 'GET' && ($action === 'list' || $action === '')) {
        poll_json(['ok' => false, 'error' => 'Database unavailable', 'items' => []], 500);
    }
    if (poll_wants_json()) {
        poll_json(['ok' => false, 'error' => 'Database unavailable'], 500);
    }
    deal_done(false, 'error', 'The deals wall could not be reached just now. Please try again shortly.', 500);
}

if ($method === 'GET' && ($action === 'list' || $action === '')) {
    $items = deals_live_rows($pdo);
    poll_json(['ok' => true, 'count' => count($items), 'items' => $items, 'today' => deals_today()->format('Y-m-d')]);
}

if ($method === 'GET' && $action === 'logo') {
    $id = (int)($_GET['id'] ?? 0);
    if ($id <= 0) {
        poll_json(['ok' => false, 'error' => 'id required'], 400);
    }
    deals_expire_due($pdo);
    $stmt = $pdo->prepare("SELECT logo_ref, logo_type, logo_name, logo_state, status, start_date, end_date FROM deals WHERE id = ?");
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    // Only approved or expired deals whose logo passed the image check are served.
    if (!$row || !in_array((string)$row['status'], ['approved', 'expired'], true) || (string)$row['logo_state'] !== 'ok') {
        poll_json(['ok' => false, 'error' => 'not found'], 404);
    }
    deals_serve_logo($row);
}

if ($method === 'POST' && $action === 'track') {
    if (!poll_origin_ok()) {
        poll_json(['ok' => false, 'error' => 'Invalid request.'], 403);
    }
    $body = json_decode(file_get_contents('php://input') ?: '', true);
    if (!is_array($body)) {
        $body = $_POST;
    }
    $id = (int)($body['id'] ?? 0);
    $event = strtolower(trim((string)($body['event'] ?? '')));
    if ($id <= 0 || !in_array($event, ['view', 'tap'], true)) {
        poll_json(['ok' => false, 'error' => 'id and event (view|tap) required'], 400);
    }
    $stmt = $pdo->prepare("SELECT id, status FROM deals WHERE id = ?");
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row || !in_array((string)$row['status'], ['approved', 'expired'], true)) {
        poll_json(['ok' => false, 'error' => 'not found'], 404);
    }
    $ipHash = poll_hmac(poll_client_ip(), 'deal-stat-' . $id);
    $counted = deals_track($pdo, $id, $event, $ipHash);
    poll_json(['ok' => true, 'counted' => $counted]);
}

$thanks = 'Thank you! Your deal is posted on the Local Deals wall. It comes down automatically after the end date.';
$declinedMsg = 'Thank you for sending your deal. It does not meet our family-friendly guidelines (no vulgar language, no nudity or sexual content, and no political content), so it was not posted. You are welcome to edit it and try again.';

if ($method !== 'POST') {
    if (poll_wants_json()) {
        poll_json(['ok' => false, 'error' => 'POST required'], 405);
    }
    header('Location: /deals/submit/', true, 303);
    exit;
}

if (!poll_origin_ok()) {
    deal_done(false, 'error', 'Invalid request.', 403);
}

// Honeypot: pretend success, store nothing.
if (trim((string)($_POST['fax'] ?? '')) !== '') {
    deal_done(true, 'received', $thanks);
}

$len = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($len > DEAL_MAX_LOGO + 262144 || ($len > 0 && empty($_POST) && empty($_FILES))) {
    deal_done(false, 'error', 'That submission was too large. Please keep the logo under 2 MB and try again.', 413);
}

$err = static function (string $m): void { deal_done(false, 'error', $m, 400); };

$business = submit_clean((string)($_POST['business_name'] ?? ''), 200);
$websiteRaw = trim((string)($_POST['business_website'] ?? ''));
$town = strtolower(trim((string)($_POST['town'] ?? '')));
$address = submit_clean((string)($_POST['street_address'] ?? ''), 200);
$contact = submit_clean((string)($_POST['contact_name'] ?? ''), 160);
$title = submit_clean((string)($_POST['contact_title'] ?? ''), 160);
$email = trim((string)($_POST['email'] ?? ''));
$phone = submit_clean((string)($_POST['phone'] ?? ''), 40);
$category = strtolower(trim((string)($_POST['category'] ?? '')));
$headline = submit_clean((string)($_POST['offer_headline'] ?? ''), 200);
$details = submit_clean((string)($_POST['offer_details'] ?? ''), 4000);
$startRaw = trim((string)($_POST['start_date'] ?? ''));
$endRaw = trim((string)($_POST['end_date'] ?? ''));
$codeRaw = (string)($_POST['redemption_code'] ?? '');
$guidelines = !empty($_POST['guidelines']);
$postingAck = !empty($_POST['posting_ack']);

if (mb_strlen($business) < 2 || mb_strlen($business) > 120) {
    $err('Please enter a business name between 2 and 120 characters.');
}
$website = $websiteRaw === '' ? '' : deals_normalize_url($websiteRaw);
if ($website === null) {
    $err('Please enter a website starting with https://, or leave it blank.');
}
if (!isset(DEAL_TOWNS[$town])) {
    $err('Please choose a town: Batavia, Geneva, or St. Charles.');
}
if (mb_strlen($address) > 160) {
    $err('Please keep the street address under 160 characters.');
}
if ($contact === '' || mb_strlen($contact) > 80) {
    $err('Please enter a contact name.');
}
if (mb_strlen($title) > 80) {
    $err('Please keep the job title under 80 characters.');
}
if ($email === '' || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    $err('Please enter a valid email address. It stays private.');
}
if ($phone === '' || mb_strlen($phone) > 30) {
    $err('Please enter a phone number so we can follow up.');
}
if (!isset(DEAL_CATEGORIES[$category])) {
    $err('Please choose a category: Food & Drink, Retail, Services, or Family & Fun.');
}
if (mb_strlen($headline) < 4 || mb_strlen($headline) > DEAL_HEADLINE_MAX) {
    $err('Please enter an offer headline between 4 and 80 characters.');
}
if (mb_strlen($details) > DEAL_DETAILS_MAX) {
    $err('Please keep the details and fine print under 800 characters.');
}

$tz = new DateTimeZone(POLL_TZ);
$today = deals_today()->setTime(0, 0);
$startDate = DateTimeImmutable::createFromFormat('!Y-m-d', $startRaw, $tz);
$endDate = DateTimeImmutable::createFromFormat('!Y-m-d', $endRaw, $tz);
if (!$startDate || $startDate->format('Y-m-d') !== $startRaw) {
    $err('Please choose a start date.');
}
if (!$endDate || $endDate->format('Y-m-d') !== $endRaw) {
    $err('Please choose an end date.');
}
if ($startDate < $today) {
    $err('The start date cannot be in the past.');
}
if ($endDate < $startDate) {
    $err('The end date must be on or after the start date.');
}
$span = (int)$startDate->diff($endDate)->format('%a') + 1;
if ($span > DEAL_MAX_DAYS) {
    $err('Please keep the deal to 30 days or fewer.');
}
$horizon = $today->modify('+60 days');
if ($startDate > $horizon) {
    $err('Please choose a start date within the next 60 days.');
}

$code = deals_normalize_code($codeRaw);
if ($code === null) {
    $err('Please use 3 to 16 letters or numbers for the redemption code, or leave it blank and we will create one.');
}
if ($code === '') {
    $code = deals_make_code();
}

if (!$guidelines) {
    $err('Please confirm the content guidelines before sending your deal.');
}
if (!$postingAck) {
    $err('Please confirm that you understand your deal posts right away if it meets the family-friendly guidelines.');
}
if (!legal_consent_accepted()) {
    $err(LEGAL_AGREE_ERROR);
}

// Family-friendly text guard over every free-text field, including the logo file name.
$guardFields = [
    'business_name' => $business,
    'business_website' => $website,
    'street_address' => $address,
    'contact_name' => $contact,
    'contact_title' => $title,
    'email' => $email,
    'phone' => $phone,
    'offer_headline' => $headline,
    'offer_details' => $details,
    'redemption_code' => $code,
    'logo_name' => (string)($_FILES['logo']['name'] ?? ''),
];
$found = deals_guard_text($guardFields);

$logo = null;
try {
    $logo = deals_store_logo($_FILES['logo'] ?? null);
} catch (RuntimeException $e) {
    $err($e->getMessage());
}
if ($logo && $logo[1] === 'svg') {
    $svgPath = deals_logo_path($logo[0], $logo[1]);
    $svgText = is_file($svgPath) ? (string)file_get_contents($svgPath) : '';
    $found = array_merge($found, deals_guard_text(['logo_svg_text' => deals_guard_svg_text($svgText)]));
}

$post = [
    'business_name' => $business,
    'offer_headline' => $headline,
    'offer_details' => $details,
    'contact_name' => $contact,
    'email' => $email,
];

try {
    $ip = poll_client_ip();
    $ipHash = poll_hmac($ip, 'deal');
    if (!poll_rate_limit($pdo, poll_hmac($ip, 'deal-rate'), 5, 3600)) {
        if ($logo) {
            deals_delete_logo($logo[0], $logo[1]);
        }
        deal_done(false, 'error', 'You’ve sent several deals in a short time. Please wait a bit and try again.', 429);
    }
    $bizKey = submit_title_key($business);
    $headKey = submit_title_key($headline);
    $dup = $pdo->prepare('SELECT id FROM deals WHERE ip_hash = ? AND business_key = ? AND offer_headline = ? AND status <> \'declined\' AND created_at >= (NOW() - INTERVAL 7 DAY) LIMIT 1');
    $dup->execute([$ipHash, $bizKey, $headline]);
    if ($dup->fetchColumn()) {
        if ($logo) {
            deals_delete_logo($logo[0], $logo[1]);
        }
        deal_done(true, 'posted', $thanks);
    }
    if ($found) {
        // Fails the family-friendly guidelines: keep the row for audit, never show it, drop the logo.
        if ($logo) {
            deals_delete_logo($logo[0], $logo[1]);
            $logo = null;
        }
        $reasons = [];
        $status = 'declined';
        $flag = deals_guard_note($found);
    } else {
        $reasons = deals_screen($post);
        $status = 'approved';
        $flag = $reasons ? mb_substr('auto-approved; ' . implode(', ', $reasons), 0, 250) : null;
    }
    $stmt = $pdo->prepare('INSERT INTO deals (
        business_name, business_key, website, town, street_address,
        contact_name, contact_title, email, phone, category,
        offer_headline, offer_details, start_date, end_date, redemption_code,
        logo_ref, logo_name, logo_type, logo_bytes, flag, ip_hash, status, status_at, logo_state
    ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW(),\'held\')');
    $stmt->execute([
        $business, $bizKey,
        $website !== '' ? $website : null,
        $town,
        $address !== '' ? $address : null,
        $contact, $title !== '' ? $title : null,
        $email, $phone, $category,
        $headline, $details !== '' ? $details : null,
        $startDate->format('Y-m-d'), $endDate->format('Y-m-d'), $code,
        $logo[0] ?? null,
        $logo[3] ?? null,
        $logo[1] ?? null,
        $logo[2] ?? null,
        $flag,
        $ipHash,
        $status,
    ]);
    $dealId = (int)$pdo->lastInsertId();
    legal_consent_record($pdo, 'deals', (string)$dealId, $ipHash);
    if ($status === 'declined') {
        deal_done(false, 'declined', $declinedMsg, 422);
    }
    $msg = $thanks;
    if ($startDate > $today) {
        $msg = 'Thank you! Your deal is approved and will appear on the Local Deals wall on ' . $startDate->format('F j, Y') . '.';
    }
    if ($logo) {
        $msg .= ' Your logo is being checked and will be added shortly.';
    }
    deal_done(true, 'posted', $msg);
} catch (Throwable $e) {
    if ($logo) {
        deals_delete_logo($logo[0], $logo[1]);
    }
    error_log('deal submit failed: ' . get_class($e));
    deal_done(false, 'error', 'Your deal could not be saved just now. Please try again shortly.', 500);
}
