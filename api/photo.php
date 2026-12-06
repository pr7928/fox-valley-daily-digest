<?php
/**
 * Reader Photo of the Day upload endpoint (POST multipart/form-data).
 * Stores a re-encoded copy (no EXIF/GPS) outside public_html and a database row
 * with status "new". NOTHING is published from here, and no email is sent.
 * After the row is saved, the screening routine is woken (event photo.submitted).
 */
declare(strict_types=1);
@include_once __DIR__ . '/ntfy-lib.php';
require __DIR__ . '/photo-lib.php';
require_once __DIR__ . '/legal-consent.php';

const PHOTO_THANKS = 'Thanks! Your photo usually appears within minutes after a quick check, with full credit to you.';

function photo_page(bool $ok, string $message, int $code): void {
    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    $m = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
    $title = $ok ? 'Photo received' : 'Your photo was not sent';
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>' . $title . ' · Fox Valley Daily Digest</title>'
        . '<link rel="stylesheet" href="/css/styles.css"><link rel="stylesheet" href="/css/photo.css"></head>'
        . '<body class="photo-page"><main class="section section--cream section--first"><div class="wrap" style="max-width:40rem">'
        . '<p class="section__kicker">Reader Photo of the Day</p><h1 class="today-title">' . $title . '</h1>'
        . '<p class="photo-result">' . $m . '</p>'
        . '<p class="rp-result-actions"><a class="btn btn--gold" href="/photo/#submit">Back to the photo form</a> <a href="/">Home</a></p>'
        . '</div></main></body></html>';
    exit;
}

function photo_done(bool $ok, string $message, int $code = 200): void {
    if (poll_wants_json()) {
        poll_json(['ok' => $ok, 'message' => $message], $ok ? 200 : $code);
    }
    if ($ok) {
        header('Location: /photo/?sent=1#thanks', true, 303);
        exit;
    }
    photo_page(false, $message, $code);
}

function photo_clean(string $value, int $max): string {
    $value = strip_tags($value);
    $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
    if (mb_strlen($value) > $max) {
        $value = mb_substr($value, 0, $max);
    }
    return $value;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    if (poll_wants_json()) {
        poll_json(['ok' => false, 'error' => 'POST required'], 405);
    }
    header('Location: /photo/', true, 303);
    exit;
}

// A body larger than post_max_size arrives with empty $_POST/$_FILES.
$len = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($len > PHOTO_MAX_BYTES + 262144 || ($len > 0 && empty($_POST) && empty($_FILES))) {
    photo_done(false, 'That photo is too large. Please send one under 10 MB.', 413);
}

if (!poll_origin_ok()) {
    photo_done(false, 'Invalid request.', 403);
}

// Honeypot: pretend success, store nothing.
if (trim((string)($_POST['website'] ?? '')) !== '') {
    photo_done(true, PHOTO_THANKS);
}

$caption = photo_clean((string)($_POST['caption'] ?? ''), 240);
$city = strtolower(trim((string)($_POST['city'] ?? '')));
$spot = photo_clean((string)($_POST['spot'] ?? ''), 120);
$credit = photo_clean((string)($_POST['credit'] ?? ''), 80);
$handle = photo_clean((string)($_POST['handle'] ?? ''), 120);
$email = trim((string)($_POST['email'] ?? ''));
$tookIt = (string)($_POST['took_it'] ?? '') === 'yes';
$permission = (string)($_POST['permission'] ?? '') === 'yes';
$category = strtolower(trim((string)($_POST['category'] ?? '')));
$peopleConsent = (string)($_POST['people_consent'] ?? '') === 'yes';
const PHOTO_CATEGORIES = ['landscapes' => 'Landscapes & Places', 'pets' => 'Pets', 'people' => 'People & Community'];

if ($caption === '' || mb_strlen($caption) < 3) {
    photo_done(false, 'Please add a short caption (what are we looking at?).', 400);
}
if (!isset(PHOTO_CITIES[$city])) {
    photo_done(false, 'Please choose Batavia, Geneva, St. Charles, or Outside the Tri-Cities.', 400);
}
if (!isset(PHOTO_CATEGORIES[$category])) {
    photo_done(false, 'Please choose a category: Landscapes & Places, Pets, or People & Community.', 400);
}
if ($category === 'people' && !$peopleConsent) {
    photo_done(false, 'For People & Community photos, please confirm everyone pictured agreed to have the photo posted (a parent or guardian for anyone under 18).', 400);
}
if ($category !== 'people') {
    $peopleConsent = false;
}
if ($credit === '') {
    photo_done(false, 'Please tell us the name to credit the photo to.', 400);
}
if ($email === '' || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    photo_done(false, 'Please enter a valid email address so we can reach you about your photo. It is never published.', 400);
}
if (!$tookIt || !$permission) {
    photo_done(false, 'Please confirm you took the photo and give us permission to feature it.', 400);
}
if (!legal_consent_accepted()) {
    photo_done(false, LEGAL_AGREE_ERROR, 400);
}
if ($handle !== '' && preg_match('/[<>"\'\s]/', $handle) && !preg_match('#^https://#i', $handle)) {
    $handle = str_replace([' ', '<', '>', '"', "'"], '', $handle);
}

$file = $_FILES['photo'] ?? null;
if (!is_array($file) || is_array($file['error'] ?? null)) {
    photo_done(false, 'Please choose a photo to upload.', 400);
}
$err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
    photo_done(false, 'That photo is too large. Please send one under 10 MB.', 413);
}
if ($err !== UPLOAD_ERR_OK || !is_uploaded_file((string)$file['tmp_name'])) {
    photo_done(false, 'Please choose a photo to upload.', 400);
}
$tmp = (string)$file['tmp_name'];
$size = (int)filesize($tmp);
if ($size <= 0 || $size > PHOTO_MAX_BYTES) {
    photo_done(false, 'That photo is too large. Please send one under 10 MB.', 413);
}
$type = photo_sniff_type($tmp);
if ($type === null || !photo_finfo_ok($tmp, $type)) {
    photo_done(false, 'That file does not look like a photo. Please send a JPEG, PNG, or HEIC image.', 415);
}
if ($type === 'heic' && !photo_heic_supported()) {
    photo_done(false, 'We can’t read HEIC files yet. On iPhone, choose “Most Compatible” in Settings › Camera › Formats, or send a JPEG.', 415);
}

$isTest = (int)(str_starts_with(strtoupper($caption), 'TEST:') || strtoupper($credit) === 'TEST');

try {
    $pdo = photo_db();
    $ip = photo_ip_key();
    if (!poll_rate_limit($pdo, poll_hmac($ip, 'photo-rate'), 4, 3600)) {
        photo_done(false, 'Thanks for the enthusiasm! Please wait a while before sending another photo.', 429);
    }
    $ipHash = poll_hmac($ip, 'photo');
    $sha = hash_file('sha256', $tmp) ?: '';
    $dup = $pdo->prepare('SELECT id FROM photo_submissions WHERE file_sha = ? LIMIT 1');
    $dup->execute([$sha]);
    if ($dup->fetchColumn()) {
        // Same exact file already in the queue: say thanks, store nothing new.
        photo_done(true, PHOTO_THANKS);
    }
    $daily = $pdo->prepare('SELECT COUNT(*) FROM photo_submissions WHERE ip_hash = ? AND created_at >= (NOW() - INTERVAL 1 DAY)');
    $daily->execute([$ipHash]);
    if ((int)$daily->fetchColumn() >= 6) {
        photo_done(false, 'You’ve sent several photos today. Please try again tomorrow.', 429);
    }

    $ref = bin2hex(random_bytes(8));
    [$webOut, $thumbOut] = photo_paths($ref);
    @set_time_limit(60);
    try {
        [$w, $h] = photo_reencode($tmp, $type, $webOut, $thumbOut);
    } catch (Throwable $e) {
        @unlink($webOut);
        @unlink($thumbOut);
        photo_done(false, 'We couldn’t read that image. Please try a different JPEG or PNG.', 415);
    }
    @chmod($webOut, 0640);
    @chmod($thumbOut, 0640);
    if ($w < 600 && $h < 600) {
        @unlink($webOut);
        @unlink($thumbOut);
        photo_done(false, 'That photo is too small to feature. Please send one at least 600 pixels wide.', 400);
    }
    $stmt = $pdo->prepare('INSERT INTO photo_submissions (ref, caption, city, spot, credit_name, handle, email, ip_hash, file_sha, src_type, width, height, status, is_test, category, people_consent)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $stmt->execute([$ref, $caption, $city, $spot !== '' ? $spot : null, $credit, $handle !== '' ? $handle : null,
        $email, $ipHash, $sha, $type, $w, $h, 'new', $isTest, $category, (int)$peopleConsent]);
    $id = (int)$pdo->lastInsertId();
    legal_consent_record($pdo, 'photo', (string)$id, $ipHash);
    photo_queue_webhook($pdo, $id);
    if (function_exists('ntfy_submission')) { ntfy_submission('Photo upload', 'received', ['title_keys' => [], 'town_keys' => ['city'], 'url' => '/photos/']); }
    photo_done(true, PHOTO_THANKS);
} catch (Throwable $e) {
    error_log('photo submit failed: ' . get_class($e));
    photo_done(false, 'Your photo could not be saved just now. Please try again shortly.', 500);
} finally {
    @unlink($tmp);
}
