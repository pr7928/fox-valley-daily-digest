<?php
/**
 * Public Website Design Services endpoint (JSON). Sends NO email.
 *   GET  ?action=token     signed form token (bot check)
 *   POST action=inquiry    contact form -> private row in webdesign_inquiries
 *                          (service=web-design|photo-video|website-care|logo-design; + wake event, never for TEST)
 * Fail closed: flagged or unscreenable text is refused and nothing is stored.
 */
declare(strict_types=1);
@include_once __DIR__ . '/ntfy-lib.php';
require __DIR__ . '/webdesign-lib.php';

$method = $_SERVER['REQUEST_METHOD'] ?? '';
$action = (string)($_GET['action'] ?? $_POST['action'] ?? '');

function wd_fail(string $msg, int $code = 400): void {
    poll_json(['ok' => false, 'error' => $msg], $code);
}

if ($method === 'GET') {
    if ($action === 'token') {
        header('Cache-Control: no-store');
        poll_json(['ok' => true, 'token' => wd_form_token()]);
    }
    wd_fail('POST required', 405);
}
if ($method !== 'POST') {
    wd_fail('POST required', 405);
}
if (!poll_origin_ok()) {
    wd_fail('Invalid request.', 403);
}
$len = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($len > WD_INSPO_POST_MAX || ($len > 0 && empty($_POST) && empty($_FILES))) {
    wd_fail('That submission was too large. Please keep inspiration images to 5 MB each, up to 3 files.', 413);
}
// Honeypot: pretend success, store nothing.
if (trim((string)($_POST['hp_web'] ?? '')) !== '') {
    poll_json(['ok' => true, 'message' => 'Thanks!']);
}
if ($action !== 'inquiry') {
    wd_fail('Unknown action.');
}

try {
    $pdo = wd_db();
    $ipHash = poll_hmac(poll_client_ip(), 'webdesign');
    $ipKey = poll_hmac(photo_ip_key(), 'webdesign-rate');
} catch (Throwable $e) {
    error_log('webdesign db: ' . get_class($e));
    wd_fail('This is temporarily unavailable. Please try again shortly.', 500);
}

if (!legal_consent_accepted()) {
    wd_fail(LEGAL_AGREE_ERROR);
}
$tokErr = wd_check_token((string)($_POST['form_token'] ?? ''));
if ($tokErr !== '') {
    wd_fail($tokErr);
}
if (!poll_rate_limit($pdo, $ipKey . 'w', 4, 3600)) {
    wd_fail('You’ve sent several messages in a short time. Please wait a bit and try again.', 429);
}

$service = strtolower(trim((string)($_POST['service'] ?? 'web-design')));
if ($service === '') {
    $service = 'web-design';
}
if (!isset(WD_SERVICES[$service])) {
    wd_fail('Please choose a service.');
}
if ($service === 'photo-video') {
    $needMap = WD_PHOTO_NEEDS;
} elseif ($service === 'website-care') {
    $needMap = WD_CARE_NEEDS;
} elseif ($service === 'logo-design') {
    $needMap = WD_LOGO_NEEDS;
} else {
    $needMap = WD_NEEDS;
}

$name = submit_clean((string)($_POST['name'] ?? ''), 80);
$business = submit_clean((string)($_POST['business'] ?? ''), 100);
$email = trim((string)($_POST['email'] ?? ''));
$phoneRaw = trim((string)($_POST['phone'] ?? ''));
$town = strtolower(trim((string)($_POST['town'] ?? '')));
$hasSite = strtolower(trim((string)($_POST['has_site'] ?? '')));
$siteRaw = (string)($_POST['site_url'] ?? '');
$budget = strtolower(trim((string)($_POST['budget'] ?? '')));
$cm = strtolower(trim((string)($_POST['contact_method'] ?? '')));
$bestTime = submit_clean((string)($_POST['best_time'] ?? ''), 120);
$message = wd_clean_multiline((string)($_POST['message'] ?? ''), WD_MESSAGE_MAX);
$inspoLinks = '';
$inspoNotes = '';
$inspoFilesJson = null;

if ($name === '') {
    wd_fail('Please enter your name.');
}
if ($business === '') {
    wd_fail($service === 'photo-video' ? 'Please enter your business or event name.' : 'Please enter your business name.');
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
    wd_fail('Please enter a valid email address.');
}
$phone = null;
if ($phoneRaw !== '') {
    $phone = realestate_normalize_phone($phoneRaw);
    if ($phone === null) {
        wd_fail('Please enter a 10-digit phone number, or leave it blank.');
    }
}
if (!isset(WD_TOWNS[$town])) {
    wd_fail('Please choose your town.');
}
$siteUrl = '';
if ($service === 'photo-video' || $service === 'logo-design') {
    $hasSite = 'no';
    $budget = '';
} elseif ($service === 'website-care') {
    $hasSite = 'yes';
    $budget = '';
    $n = wd_normalize_site($siteRaw);
    if ($n === null || $n === '') {
        wd_fail('Please enter your website address, like yourshop.com.');
    }
    $siteUrl = $n;
} else {
    if ($hasSite !== 'yes' && $hasSite !== 'no') {
        wd_fail('Please tell us whether your business has a website.');
    }
    if ($hasSite === 'yes') {
        $n = wd_normalize_site($siteRaw);
        if ($n === null) {
            wd_fail('Please enter your website address, like yourshop.com, or leave it blank.');
        }
        $siteUrl = $n;
    }
}
$needsIn = $_POST['needs'] ?? [];
$needsIn = is_array($needsIn) ? $needsIn : [$needsIn];
$needs = [];
foreach ($needsIn as $n) {
    $n = strtolower(trim((string)$n));
    if (isset($needMap[$n]) && !in_array($n, $needs, true)) {
        $needs[] = $n;
    }
}
if (!$needs) {
    wd_fail('Please choose at least one thing you need help with.');
}
if ($budget !== '' && !isset(WD_BUDGETS[$budget])) {
    wd_fail('Please choose a budget range, or leave it blank.');
}
if (!isset(WD_CONTACT_METHODS[$cm])) {
    wd_fail('Please choose how you would like to be reached.');
}
if (($cm === 'phone' || $cm === 'text') && $phone === null) {
    wd_fail('Please add a phone number so we can reach you that way, or pick email.');
}

if ($service === 'logo-design') {
    $inspoNotes = wd_clean_multiline((string)($_POST['inspo_notes'] ?? ''), WD_MESSAGE_MAX);
    $parsedLinks = wd_parse_inspo_links((string)($_POST['inspo_links'] ?? ''));
    if (!$parsedLinks['ok']) {
        wd_fail((string)$parsedLinks['error']);
    }
    $inspoLinks = implode("\n", $parsedLinks['urls']);
}
$p = [
    'name' => $name, 'business' => $business, 'best_time' => $bestTime, 'message' => $message,
    'site_url' => $siteUrl, 'inspo_notes' => $inspoNotes, 'inspo_links' => $inspoLinks,
];
if (wd_screen($p)) {
    wd_fail('That message could not be sent. Please keep it friendly, and put any website address in the website box or the inspiration links box instead of the message.');
}

$isTest = wd_is_test($name, $business, $message, $inspoNotes) ? 1 : 0;

// Same person sending the same thing twice: say thanks, store it once.
$dup = $pdo->prepare('SELECT id FROM webdesign_inquiries WHERE LOWER(email) = ? AND LOWER(business) = ? AND created_at >= ? LIMIT 1');
$dup->execute([strtolower($email), mb_strtolower($business), wd_ts(poll_now()->modify('-1 day'))]);
if ($dup->fetchColumn()) {
    poll_json(['ok' => true, 'message' => 'Thanks! We already have your note and will be in touch.']);
}
$flood = $pdo->prepare('SELECT COUNT(*) FROM webdesign_inquiries WHERE created_at >= ?');
$flood->execute([wd_ts(poll_now()->modify('-1 day'))]);
if ((int)$flood->fetchColumn() >= WD_DAILY_CAP) {
    wd_fail('We’ve had a lot of messages today. Please try again tomorrow.', 429);
}

if ($service === 'logo-design') {
    $stored = wd_inspo_store_uploads();
    if (!$stored['ok']) {
        wd_fail((string)$stored['error']);
    }
    if ($stored['files']) {
        $inspoFilesJson = json_encode($stored['files'], JSON_UNESCAPED_SLASHES);
    }
}
try {
    $pdo->prepare('INSERT INTO webdesign_inquiries (name, business, email, phone, town, has_site, site_url, needs, budget, contact_method, best_time, message, service, is_test, ip_hash, created_at, inspo_links, inspo_notes, inspo_files) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([
            $name, $business, $email, $phone, $town, $hasSite, $siteUrl !== '' ? $siteUrl : null, implode(',', $needs),
            $budget !== '' ? $budget : null, $cm, $bestTime !== '' ? $bestTime : null, $message !== '' ? $message : null,
            $service, $isTest, $ipHash, wd_ts(),
            $inspoLinks !== '' ? $inspoLinks : null,
            $inspoNotes !== '' ? $inspoNotes : null,
            $inspoFilesJson,
        ]);
    $id = (int)$pdo->lastInsertId();
} catch (Throwable $e) {
    wd_delete_inspo_files($inspoFilesJson);
    error_log('webdesign insert: ' . get_class($e));
    wd_fail('This is temporarily unavailable. Please try again shortly.', 500);
}
legal_consent_record($pdo, 'webdesign', (string)$id, $ipHash);
if (!$isTest) {
    wd_queue_webhook($pdo, $id, $town, $service);
}
if ($service === 'web-design') {
    $thanks = 'Thanks! Your note is in. You will hear back soon about setting up a free intro meeting.';
} else {
    $thanks = 'Thanks! Your note is in. You will hear back soon.';
}
if (function_exists('ntfy_submission')) { ntfy_submission('Web design inquiry', 'received', ['title_keys' => [], 'town_keys' => ['town'], 'url' => '/web-design/']); }
poll_json(['ok' => true, 'message' => $thanks]);
