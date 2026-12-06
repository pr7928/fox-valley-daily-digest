<?php
/**
 * Public Become a Sponsor inquiry endpoint.
 * Saves each request to MySQL as status "new". Never sends email.
 */
declare(strict_types=1);
@include_once __DIR__ . '/ntfy-lib.php';
require __DIR__ . '/sponsors-lib.php';
require_once __DIR__ . '/legal-consent.php';

function sponsor_h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function sponsor_done(bool $ok, string $state, string $message, int $code = 200): void {
    if ($ok) { if (function_exists('ntfy_submission')) { ntfy_submission('Sponsor inquiry', $state, ['title_keys' => ['business_name'], 'title_on_received' => true, 'town_keys' => ['town'], 'url' => '/sponsor/']); } }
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
    $title = $ok ? 'Inquiry Received — Thank You' : 'Please Check Your Inquiry';
    $links = $ok
        ? '<a class="btn btn--gold" href="/">Back to the Digest</a> <a href="/sponsor/">Submit Another Inquiry</a>'
        : '<a class="btn btn--gold" href="/sponsor/">Go Back to the Form</a> <a href="/">Home</a>';
    $back = $ok ? '' : '<p class="submit-result__hint">Tip: use your browser’s Back button to keep what you typed.</p>';
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>' . sponsor_h($title) . ' · Fox Valley Daily Digest</title>'
        . '<link rel="icon" href="/images/favicon.svg" type="image/svg+xml"><link rel="stylesheet" href="/css/styles.css?v=' . (int)@filemtime(dirname(__DIR__) . '/css/styles.css') . '"></head>'
        . '<body class="submit-page"><main id="main" class="section section--cream section--first"><div class="wrap submit-result">'
        . '<p class="section__kicker">Fox Valley Daily Digest</p><h1 class="today-title">' . sponsor_h($title) . '</h1>'
        . '<p class="submit-result__msg">' . sponsor_h($message) . '</p>' . $back
        . '<p class="submit-result__links">' . $links . '</p></div></main></body></html>';
    exit;
}

$thanks = 'Thank you. We received your sponsorship inquiry and will reach out within 2 business days. This is an inquiry only — nothing is booked until we talk.';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    if (poll_wants_json()) {
        poll_json(['ok' => false, 'error' => 'POST required'], 405);
    }
    header('Location: /sponsor/', true, 303);
    exit;
}
if (!poll_origin_ok()) {
    sponsor_done(false, 'error', 'Invalid request.', 403);
}

// Honeypot: pretend success, store nothing.
if (trim((string)($_POST['fax'] ?? '')) !== '') {
    sponsor_done(true, 'received', $thanks);
}
if (!legal_consent_accepted()) {
    sponsor_done(false, 'error', LEGAL_AGREE_ERROR, 400);
}

$len = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($len > SPONSOR_MAX_LOGO + 262144 || ($len > 0 && empty($_POST) && empty($_FILES))) {
    sponsor_done(false, 'error', 'That submission was too large. Please keep the logo under 2 MB and try again.', 413);
}

$err = function (string $m): void { sponsor_done(false, 'error', $m, 400); };

$business = submit_clean((string)($_POST['business_name'] ?? ''), 200);
$websiteRaw = trim((string)($_POST['business_website'] ?? ''));
$industry = strtolower(trim((string)($_POST['industry'] ?? '')));
$town = strtolower(trim((string)($_POST['town'] ?? '')));
$address = submit_clean((string)($_POST['street_address'] ?? ''), 200);
$years = trim((string)($_POST['years_in_business'] ?? ''));
$contact = submit_clean((string)($_POST['contact_name'] ?? ''), 160);
$title = submit_clean((string)($_POST['contact_title'] ?? ''), 160);
$email = trim((string)($_POST['email'] ?? ''));
$phone = submit_clean((string)($_POST['phone'] ?? ''), 40);
$method = strtolower(trim((string)($_POST['preferred_contact'] ?? '')));
$best = strtolower(trim((string)($_POST['best_time'] ?? '')));
$placementRaw = $_POST['placements'] ?? [];
if (!is_array($placementRaw)) {
    $placementRaw = preg_split('/\s*,\s*/', (string)$placementRaw) ?: [];
}
$sectionRaw = $_POST['sections'] ?? [];
if (!is_array($sectionRaw)) {
    $sectionRaw = preg_split('/\s*,\s*/', (string)$sectionRaw) ?: [];
}
$startRaw = trim((string)($_POST['start_date'] ?? ''));
$duration = strtolower(trim((string)($_POST['duration'] ?? '')));
$budget = strtolower(trim((string)($_POST['budget'] ?? '')));
$message = submit_clean((string)($_POST['message'] ?? ''), 200);
$destRaw = trim((string)($_POST['destination_url'] ?? ''));
$goalRaw = $_POST['goals'] ?? [];
if (!is_array($goalRaw)) {
    $goalRaw = preg_split('/\s*,\s*/', (string)$goalRaw) ?: [];
}
$heard = strtolower(trim((string)($_POST['heard_about'] ?? '')));
$notes = submit_clean((string)($_POST['notes'] ?? ''), 4000);
$guidelines = !empty($_POST['guidelines']);
$inquiryAck = !empty($_POST['inquiry_ack']);

if (mb_strlen($business) < 2 || mb_strlen($business) > 120) {
    $err('Please enter a business name between 2 and 120 characters.');
}
$website = sponsor_normalize_url($websiteRaw);
if ($website === null || $website === '') {
    $err('Please enter your business website, starting with https:// if you can.');
}
if (!isset(SPONSOR_INDUSTRIES[$industry])) {
    $err('Please choose an industry or category.');
}
if (!isset(SPONSOR_TOWNS[$town])) {
    $err('Please choose a town.');
}
if (mb_strlen($address) > 160) {
    $err('Please keep the street address under 160 characters.');
}
if ($years !== '') {
    if (!preg_match('/^\d{1,3}$/', $years) || (int)$years > 200) {
        $err('Please enter years in business as a number, or leave it blank.');
    }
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
if (!isset(SPONSOR_CONTACT_METHODS[$method])) {
    $err('Please choose a preferred contact method.');
}
if (!isset(SPONSOR_BEST_TIMES[$best])) {
    $err('Please choose the best time to reach you.');
}

$placements = [];
foreach ($placementRaw as $p) {
    $p = strtolower(trim((string)$p));
    if (isset(SPONSOR_PLACEMENTS[$p]) && !in_array($p, $placements, true)) {
        $placements[] = $p;
    }
}
$sections = [];
foreach ($sectionRaw as $s) {
    $s = strtolower(trim((string)$s));
    if (isset(SPONSOR_SECTIONS[$s]) && !in_array($s, $sections, true)) {
        $sections[] = $s;
    }
}
if (!$placements) {
    $err('Please choose at least one placement you are interested in.');
}
if (in_array('sections', $placements, true) && !$sections) {
    $err('Please choose at least one section page, or uncheck Specific Section Page(s).');
}
if ($sections && !in_array('sections', $placements, true)) {
    $placements[] = 'sections';
}

$startDate = null;
if ($startRaw !== '') {
    $startDate = DateTimeImmutable::createFromFormat('!Y-m-d', $startRaw, new DateTimeZone(POLL_TZ));
    if (!$startDate) {
        $err('Please enter a start date as YYYY-MM-DD, or leave it blank.');
    }
}
if (!isset(SPONSOR_DURATIONS[$duration])) {
    $err('Please choose how long you have in mind, or select Not Sure.');
}
if (!isset(SPONSOR_BUDGETS[$budget])) {
    $err('Please choose a budget range, or select Not Sure.');
}
if (mb_strlen($message) > SPONSOR_MSG_MAX) {
    $err('Please keep the sponsor message to 120 characters or fewer.');
}
$destination = $destRaw === '' ? $website : sponsor_normalize_url($destRaw);
if ($destination === null || $destination === '') {
    $err('Please enter a destination URL for the sponsor link, or leave it blank to use your website.');
}

$goals = [];
foreach ($goalRaw as $g) {
    $g = strtolower(trim((string)$g));
    if (isset(SPONSOR_GOALS[$g]) && !in_array($g, $goals, true)) {
        $goals[] = $g;
    }
}
if ($heard !== '' && !isset(SPONSOR_HEARD[$heard])) {
    $err('Please choose how you heard about the Digest, or leave that field blank.');
}
if (mb_strlen($notes) > SPONSOR_NOTES_MAX) {
    $err('Please keep additional notes under 1,500 characters.');
}
if (!$guidelines) {
    $err('Please confirm the content guidelines before sending your inquiry.');
}
if (!$inquiryAck) {
    $err('Please confirm that this form is an inquiry, not a commitment.');
}

$logo = null;
try {
    $logo = sponsor_store_logo($_FILES['logo'] ?? null);
} catch (RuntimeException $e) {
    $err($e->getMessage());
}

$post = [
    'business_name' => $business,
    'message' => $message,
    'notes' => $notes,
    'contact_name' => $contact,
    'email' => $email,
];

try {
    $pdo = poll_db();
    sponsor_init_schema($pdo);
    $ip = poll_client_ip();
    $ipHash = poll_hmac($ip, 'sponsor');
    if (!poll_rate_limit($pdo, poll_hmac($ip, 'sponsor-rate'), 5, 3600)) {
        if ($logo) {
            sponsor_delete_logo($logo[0], $logo[1]);
        }
        sponsor_done(false, 'error', 'You’ve sent several inquiries in a short time. Please wait a bit and try again.', 429);
    }
    $bizKey = submit_title_key($business);
    $dup = $pdo->prepare('SELECT id FROM sponsor_inquiries WHERE ip_hash = ? AND business_key = ? AND created_at >= (NOW() - INTERVAL 7 DAY) LIMIT 1');
    $dup->execute([$ipHash, $bizKey]);
    if ($dup->fetchColumn()) {
        if ($logo) {
            sponsor_delete_logo($logo[0], $logo[1]);
        }
        sponsor_done(true, 'received', $thanks);
    }
    $reasons = sponsor_screen($post);
    $stmt = $pdo->prepare('INSERT INTO sponsor_inquiries (
        business_name, business_key, website, industry, town, street_address, years_in_business,
        contact_name, contact_title, email, phone, preferred_contact, best_time,
        placements, sections, start_date, duration, budget, message, destination_url,
        logo_ref, logo_name, logo_type, logo_bytes, goals, heard_about, notes, flag, ip_hash, status
    ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,\'new\')');
    $stmt->execute([
        $business, $bizKey, $website, $industry, $town,
        $address !== '' ? $address : null,
        $years !== '' ? $years : null,
        $contact, $title !== '' ? $title : null,
        $email, $phone, $method, $best,
        implode(',', $placements),
        $sections ? implode(',', $sections) : null,
        $startDate ? $startDate->format('Y-m-d') : null,
        $duration, $budget,
        $message !== '' ? $message : null,
        $destination,
        $logo[0] ?? null,
        $logo[3] ?? null,
        $logo[1] ?? null,
        $logo[2] ?? null,
        $goals ? implode(',', $goals) : null,
        $heard !== '' ? $heard : null,
        $notes !== '' ? $notes : null,
        $reasons ? mb_substr(implode(', ', $reasons), 0, 250) : null,
        $ipHash,
    ]);
    legal_consent_record($pdo, 'sponsor', (string)$pdo->lastInsertId(), $ipHash);
    sponsor_done(true, 'received', $thanks);
} catch (Throwable $e) {
    if ($logo) {
        sponsor_delete_logo($logo[0], $logo[1]);
    }
    error_log('sponsor inquiry failed: ' . get_class($e));
    sponsor_done(false, 'error', 'Your inquiry could not be saved just now. Please try again shortly.', 500);
}
