<?php
/**
 * Advertise With Us inquiry endpoint.
 * Saves each request to the existing sponsor_inquiries table (status "new").
 * Never sends email. Test rows (TEST: or [test] prefix) skip ntfy.
 */
declare(strict_types=1);
@include_once __DIR__ . '/ntfy-lib.php';
require __DIR__ . '/sponsors-lib.php';
require_once __DIR__ . '/legal-consent.php';

$thanks = 'Thank you. We received your advertising inquiry and will reach out within 2 business days. This is an inquiry only — nothing is booked until we talk.';

function adv_done(bool $ok, string $state, string $message, int $code = 200, bool $notify = false): void {
    if ($ok && $notify && function_exists('ntfy_submission')) {
        ntfy_submission('Advertise inquiry', $state, [
            'title_keys' => ['business'],
            'title_on_received' => true,
            'url' => '/sponsor/',
        ]);
    }
    if (poll_wants_json()) {
        poll_json([
            'ok' => $ok,
            'state' => $state,
            'message' => $message,
            'error' => $ok ? null : $message,
        ], $ok ? 200 : $code);
    }
    http_response_code($ok ? 200 : $code);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    $title = $ok ? 'Inquiry Received — Thank You' : 'Please Check Your Inquiry';
    $links = $ok
        ? '<a class="btn btn--gold" href="/">Back to the Digest</a>'
        : '<a class="btn btn--gold" href="javascript:history.back()">Go Back to the Form</a> <a href="/">Home</a>';
    $back = $ok ? '' : '<p class="submit-result__hint">Tip: use your browser’s Back button to keep what you typed.</p>';
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>' . htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . ' · Fox Valley Daily Digest</title>'
        . '<link rel="icon" href="/images/favicon.svg" type="image/svg+xml"><link rel="stylesheet" href="/css/styles.css?v=' . (int)@filemtime(dirname(__DIR__) . '/css/styles.css') . '"></head>'
        . '<body class="submit-page"><main id="main" class="section section--cream section--first"><div class="wrap submit-result">'
        . '<p class="section__kicker">Fox Valley Daily Digest</p><h1 class="today-title">' . htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</h1>'
        . '<p class="submit-result__msg">' . htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>' . $back
        . '<p class="submit-result__links">' . $links . '</p></div></main></body></html>';
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    if (poll_wants_json()) {
        poll_json(['ok' => false, 'error' => 'POST required'], 405);
    }
    header('Location: /', true, 303);
    exit;
}
if (!poll_origin_ok()) {
    adv_done(false, 'error', 'Invalid request.', 403);
}

// Honeypot: pretend success, store nothing.
if (trim((string)($_POST['fax'] ?? '')) !== '') {
    adv_done(true, 'received', $thanks, 200, false);
}
if (!legal_consent_accepted()) {
    adv_done(false, 'error', LEGAL_AGREE_ERROR, 400);
}

$err = function (string $m): void { adv_done(false, 'error', $m, 400); };

$name = submit_clean((string)($_POST['name'] ?? ''), 80);
$business = submit_clean((string)($_POST['business'] ?? ''), 120);
$email = trim((string)($_POST['email'] ?? ''));
$phoneRaw = trim((string)($_POST['phone'] ?? ''));
$message = submit_clean((string)($_POST['message'] ?? ''), 1500);

$interestRaw = $_POST['interests'] ?? [];
if (!is_array($interestRaw)) {
    $interestRaw = preg_split('/\s*,\s*/', (string)$interestRaw) ?: [];
}
$allowedInterests = [
    'sidebar-square' => 'Website sidebar (square)',
    'sidebar-tall' => 'Website sidebar (tall)',
    'home-bottom' => 'Website banners',
    'newsletter' => 'Weekend newsletter',
    'midweek' => 'Midweek Bites newsletter',
    'monthly' => 'Best of the Fox Valley (monthly)',
    'founding' => 'Founding Sponsor',
    'spotlight' => 'Sponsored spotlight',
    'bundle' => 'Bundle (newsletter + website)',
    'not-sure' => 'Not sure yet',
];
$interestKeys = [];
$interestLabels = [];
foreach ($interestRaw as $p) {
    $p = strtolower(trim((string)$p));
    if (isset($allowedInterests[$p]) && !in_array($p, $interestKeys, true)) {
        $interestKeys[] = $p;
        $interestLabels[] = $allowedInterests[$p];
    }
}

$placementMap = [
    'sidebar-square' => 'sidebar-square',
    'sidebar-tall' => 'sidebar-tall',
    'home-bottom' => 'home-bottom',
    'newsletter' => 'newsletter',
    'midweek' => 'midweek',
    'monthly' => 'newsletter',
    'founding' => 'homepage',
    'spotlight' => 'newsletter',
    'bundle' => 'newsletter',
    'not-sure' => 'newsletter',
];
$placements = [];
foreach ($interestKeys as $k) {
    $mapped = $placementMap[$k] ?? '';
    if ($mapped !== '' && isset(SPONSOR_PLACEMENTS[$mapped]) && !in_array($mapped, $placements, true)) {
        $placements[] = $mapped;
    }
}
if (in_array('bundle', $interestKeys, true) && isset(SPONSOR_PLACEMENTS['sidebar-square']) && !in_array('sidebar-square', $placements, true)) {
    $placements[] = 'sidebar-square';
}
if (!$placements) {
    $placements[] = 'newsletter';
}

if ($name === '' || mb_strlen($name) > 80) {
    $err('Please enter your name.');
}
if (mb_strlen($business) < 2 || mb_strlen($business) > 120) {
    $err('Please enter a business name between 2 and 120 characters.');
}
if ($email === '' || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    $err('Please enter a valid email address. It stays private.');
}
$phone = '';
if ($phoneRaw !== '') {
    if (function_exists('realestate_normalize_phone')) {
        $norm = realestate_normalize_phone($phoneRaw);
        if ($norm === null) {
            $err('Please enter a 10-digit phone number, or leave it blank.');
        }
        $phone = $norm;
    } else {
        $phone = submit_clean($phoneRaw, 30);
        if ($phone === '') {
            $err('Please enter a 10-digit phone number, or leave it blank.');
        }
    }
}
if ($message === '' || mb_strlen($message) > 1500) {
    $err('Please add a short message, up to 1,500 characters.');
}

$isTest = false;
foreach ([$name, $business, $message] as $v) {
    $t = trim((string)$v);
    if ($t !== '' && (stripos($t, 'TEST:') === 0 || stripos($t, '[test]') === 0)) {
        $isTest = true;
        break;
    }
}

$notesParts = [
    'Source: Advertise With Us page',
    'Interested in: ' . ($interestLabels ? implode(', ', $interestLabels) : 'Not specified'),
    'Message: ' . $message,
];
$notes = implode("\n", $notesParts);
if (defined('SPONSOR_NOTES_MAX') && mb_strlen($notes) > SPONSOR_NOTES_MAX) {
    $notes = mb_substr($notes, 0, SPONSOR_NOTES_MAX);
}

try {
    $pdo = poll_db();
    sponsor_init_schema($pdo);
    $ip = poll_client_ip();
    $ipHash = poll_hmac($ip, 'advertise');
    if (!poll_rate_limit($pdo, poll_hmac($ip, 'advertise-rate'), 5, 3600)) {
        adv_done(false, 'error', 'You’ve sent several inquiries in a short time. Please wait a bit and try again.', 429);
    }
    $bizKey = submit_title_key($business);
    $dup = $pdo->prepare('SELECT id FROM sponsor_inquiries WHERE ip_hash = ? AND business_key = ? AND created_at >= (NOW() - INTERVAL 7 DAY) LIMIT 1');
    // Use a dedicated advertise ip_hash, so duplicates are checked against this form only.
    $dup->execute([$ipHash, $bizKey]);
    if ($dup->fetchColumn()) {
        adv_done(true, 'received', $thanks, 200, false);
    }
    $screen = [
        'business_name' => $business,
        'message' => mb_substr($message, 0, 120),
        'notes' => $notes,
        'contact_name' => $name,
        'email' => $email,
    ];
    $reasons = sponsor_screen($screen);
    $flag = $reasons ? implode('; ', $reasons) : null;
    $shortMsg = mb_substr($message, 0, 120);
    $stmt = $pdo->prepare('INSERT INTO sponsor_inquiries (
        business_name, business_key, website, industry, town, street_address, years_in_business,
        contact_name, contact_title, email, phone, preferred_contact, best_time,
        placements, sections, start_date, duration, budget, message, destination_url,
        logo_ref, logo_name, logo_type, logo_bytes, goals, heard_about, notes, flag, ip_hash, status
    ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,\'new\')');
    $stmt->execute([
        $business,
        $bizKey,
        '',
        'other',
        'other',
        null,
        null,
        $name,
        null,
        $email,
        $phone,
        'email',
        'anytime',
        implode(',', $placements),
        null,
        null,
        'not-sure',
        'not-sure',
        $shortMsg,
        '',
        null,
        null,
        null,
        null,
        null,
        'website',
        $notes,
        $flag,
        $ipHash,
    ]);
    $id = (int)$pdo->lastInsertId();
    legal_consent_record($pdo, 'advertise', (string)$id, $ipHash);
} catch (Throwable $e) {
    error_log('advertise insert: ' . $e->getMessage());
    adv_done(false, 'error', 'This is temporarily unavailable. Please try again shortly.', 500);
}

adv_done(true, 'received', $thanks, 200, !$isTest);
