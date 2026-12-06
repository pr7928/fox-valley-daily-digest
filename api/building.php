<?php
/**
 * What's Being Built? — reader "Snap a Photo / Submit an Update" endpoint.
 * POST multipart/form-data. Every submission is HELD for review; nothing is
 * published from here and no email is sent.
 */
declare(strict_types=1);
@include_once __DIR__ . '/ntfy-lib.php';
require __DIR__ . '/building-lib.php';
require_once __DIR__ . '/legal-consent.php';

const BLD_THANKS = 'Thanks! Your update is in our review queue. We check every photo and note before it appears on the map, and we never publish your email.';

function bld_h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function bld_done(bool $ok, string $message, int $code = 200): void {
    if ($ok) { if (function_exists('ntfy_submission')) { ntfy_submission('What’s Being Built update', 'held', ['url' => '/building/']); } }
    if (poll_wants_json()) {
        poll_json(['ok' => $ok, 'state' => $ok ? 'held' : 'error', 'message' => $message], $ok ? 200 : $code);
    }
    if ($ok) {
        header('Location: /building/?sent=1#thanks', true, 303);
        exit;
    }
    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>Your update was not sent · Fox Valley Daily Digest</title>'
        . '<link rel="icon" href="/images/favicon.svg" type="image/svg+xml"><link rel="stylesheet" href="/css/styles.css?v=' . (int)@filemtime(dirname(__DIR__) . '/css/styles.css') . '"></head>'
        . '<body class="submit-page"><main id="main" class="section section--cream section--first"><div class="wrap submit-result">'
        . '<p class="section__kicker">What’s Being Built?</p><h1 class="today-title">Your Update Was Not Sent</h1>'
        . '<p class="submit-result__msg">' . bld_h($message) . '</p>'
        . '<p class="submit-result__hint">Tip: use your browser’s Back button to keep what you typed.</p>'
        . '<p class="submit-result__links"><a class="btn btn--gold" href="/building/#update">Back to the form</a> <a href="/">Home</a></p></div></main></body></html>';
    exit;
}

function bld_clean(string $value, int $max): string {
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
    header('Location: /building/', true, 303);
    exit;
}

$len = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($len > BLD_PHOTO_MAX_BYTES + 262144 || ($len > 0 && empty($_POST) && empty($_FILES))) {
    bld_done(false, 'That photo is too large. Please send one under 10 MB.', 413);
}
if (!poll_origin_ok()) {
    bld_done(false, 'Invalid request.', 403);
}
// Honeypot: pretend success, store nothing.
if (trim((string)($_POST['website'] ?? '')) !== '') {
    bld_done(true, BLD_THANKS);
}
// Time trap: a human takes more than 3 seconds to fill this in.
$started = (int)($_POST['started'] ?? 0);
if ($started > 0 && (time() * 1000 - $started) < 3000) {
    bld_done(true, BLD_THANKS);
}
if (!legal_consent_accepted()) {
    bld_done(false, LEGAL_AGREE_ERROR, 400);
}

$projectId = (string)($_POST['project_id'] ?? '');
$note = bld_clean((string)($_POST['note'] ?? ''), BLD_NOTE_MAX);
$name = bld_clean((string)($_POST['name'] ?? ''), BLD_NAME_MAX);
$email = trim((string)($_POST['email'] ?? ''));
$consent = (string)($_POST['consent'] ?? '') === 'yes';

$projects = building_projects();
if (!preg_match('/^[a-z0-9-]{2,64}$/', $projectId) || !isset($projects[$projectId])) {
    bld_done(false, 'Please choose which project your update is about.', 400);
}
if ($name === '' || mb_strlen($name) < 2) {
    bld_done(false, 'Please add your name or initials so we can credit you.', 400);
}
if ($email === '' || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    bld_done(false, 'Please enter a valid email address. It stays private and is never published.', 400);
}
if (!$consent) {
    bld_done(false, 'Please confirm you took the photo (or saw this yourself) and that we may publish it after review.', 400);
}

$file = $_FILES['photo'] ?? null;
$hasPhoto = is_array($file) && !is_array($file['error'] ?? null) && (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
if (!$hasPhoto && mb_strlen($note) < 10) {
    bld_done(false, 'Please add a photo or a short note (at least 10 characters) about what you saw.', 400);
}

$tmp = '';
$type = null;
if ($hasPhoto) {
    $err = (int)$file['error'];
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
        bld_done(false, 'That photo is too large. Please send one under 10 MB.', 413);
    }
    if ($err !== UPLOAD_ERR_OK || !is_uploaded_file((string)$file['tmp_name'])) {
        bld_done(false, 'Your photo did not upload. Please try again.', 400);
    }
    $tmp = (string)$file['tmp_name'];
    $size = (int)filesize($tmp);
    if ($size <= 0 || $size > BLD_PHOTO_MAX_BYTES) {
        bld_done(false, 'That photo is too large. Please send one under 10 MB.', 413);
    }
    $type = photo_sniff_type($tmp);
    if ($type === null || !photo_finfo_ok($tmp, $type)) {
        bld_done(false, 'That file does not look like a photo. Please send a JPEG, PNG, or HEIC image.', 415);
    }
    if ($type === 'heic' && !photo_heic_supported()) {
        bld_done(false, 'We can’t read HEIC files yet. On iPhone, choose “Most Compatible” in Settings › Camera › Formats, or send a JPEG.', 415);
    }
}

$isTest = (int)(preg_match('/^\s*(TEST:|\[test\])/i', $note) || strtoupper($name) === 'TEST');

try {
    $pdo = building_db();
    $ip = photo_ip_key();
    if (!poll_rate_limit($pdo, poll_hmac($ip, 'building-rate'), 5, 3600)) {
        bld_done(false, 'Thanks for all the updates! Please wait a while before sending another.', 429);
    }
    $ipHash = poll_hmac($ip, 'building');
    $daily = $pdo->prepare('SELECT COUNT(*) FROM building_updates WHERE ip_hash = ? AND created_at >= (NOW() - INTERVAL 1 DAY)');
    $daily->execute([$ipHash]);
    if ((int)$daily->fetchColumn() >= 10) {
        bld_done(false, 'You’ve sent several updates today. Please try again tomorrow.', 429);
    }

    $ref = null;
    $sha = null;
    $w = 0;
    $h = 0;
    if ($hasPhoto) {
        $sha = hash_file('sha256', $tmp) ?: null;
        $dup = $pdo->prepare('SELECT id FROM building_updates WHERE file_sha = ? LIMIT 1');
        $dup->execute([$sha]);
        if ($dup->fetchColumn()) {
            bld_done(true, BLD_THANKS);
        }
        $ref = bin2hex(random_bytes(8));
        [$webOut, $thumbOut] = building_private_paths($ref);
        @set_time_limit(60);
        try {
            [$w, $h] = photo_reencode($tmp, (string)$type, $webOut, $thumbOut);
        } catch (Throwable $e) {
            @unlink($webOut);
            @unlink($thumbOut);
            bld_done(false, 'We couldn’t read that image. Please try a different JPEG or PNG.', 415);
        }
        @chmod($webOut, 0640);
        @chmod($thumbOut, 0640);
        if ($w < BLD_PHOTO_MIN_EDGE && $h < BLD_PHOTO_MIN_EDGE) {
            @unlink($webOut);
            @unlink($thumbOut);
            bld_done(false, 'That photo is too small. Please send one at least 400 pixels wide.', 400);
        }
    }
    $flags = building_flags(['note' => $note, 'name' => $name, 'has_photo' => $hasPhoto]);
    $reason = 'held for review' . ($flags ? ': ' . implode('; ', $flags) : '');
    $stmt = $pdo->prepare('INSERT INTO building_updates (project_id, note, display_name, email, ip_hash, photo_ref, file_sha, width, height, status, hold_reason, is_test)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $stmt->execute([$projectId, $note, $name, $email, $ipHash, $ref, $sha, $w, $h, 'held', mb_substr($reason, 0, 255), $isTest]);
    legal_consent_record($pdo, 'building', (string)$pdo->lastInsertId(), $ipHash);
    bld_done(true, BLD_THANKS);
} catch (Throwable $e) {
    error_log('building submit failed: ' . get_class($e));
    bld_done(false, 'Your update could not be saved just now. Please try again shortly.', 500);
} finally {
    if ($tmp !== '') {
        @unlink($tmp);
    }
}
