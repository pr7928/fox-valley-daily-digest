<?php
/**
 * Public Neighborhood Correspondents endpoint (/correspondents/), GB-60.
 *   action=volunteer  sign-up (always held as pending for the editor)
 *   action=dispatch   a dispatch from an approved correspondent's access code (always held)
 *   action=kid_signup a parent/guardian signs up a Kid Correspondent (8-17; always pending)
 *   action=check_code JSON only: is this code a kid's? (shows kid prompts; rate-limited)
 * Honeypot, too-fast check, hashed-IP rate limits, spam flags. Sends no email.
 */
declare(strict_types=1);
@include_once __DIR__ . '/ntfy-lib.php';
require __DIR__ . '/correspondents-lib.php';
require_once __DIR__ . '/legal-consent.php';

function cr_h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function cr_done(bool $ok, string $state, string $message, int $code = 200, array $extra = []): void {
    if ($ok) { if (function_exists('ntfy_submission')) { ntfy_submission(['volunteer' => 'Correspondent sign-up', 'kid_signup' => 'Kid Correspondent sign-up', 'dispatch' => 'Correspondent dispatch'][(string)($_POST['action'] ?? '')] ?? 'Correspondent form', $state, ['title_keys' => [], 'town_keys' => ['town'], 'url' => '/correspondents/']); } }
    if (poll_wants_json()) {
        poll_json(['ok' => $ok, 'state' => $state, 'message' => $message] + $extra, $ok ? 200 : $code);
    }
    http_response_code($ok ? 200 : $code);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    $title = $ok ? 'Received, Thank You!' : 'Please Check Your Form';
    $back = $ok ? '' : '<p class="submit-result__hint">Tip: use your browser’s Back button to keep what you typed.</p>';
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>' . cr_h($title) . ' · Fox Valley Daily Digest</title>'
        . '<link rel="icon" href="/images/favicon.svg" type="image/svg+xml"><link rel="stylesheet" href="/css/styles.css?v=' . (int)@filemtime(dirname(__DIR__) . '/css/styles.css') . '"></head>'
        . '<body class="submit-page"><main id="main" class="section section--cream section--first"><div class="wrap submit-result">'
        . '<p class="section__kicker">Neighborhood Correspondents</p><h1 class="today-title">' . cr_h($title) . '</h1>'
        . '<p class="submit-result__msg">' . cr_h($message) . '</p>' . $back
        . '<p class="submit-result__links"><a class="btn btn--gold" href="/correspondents/">Back to Neighborhood Correspondents</a> <a href="/">Home</a></p></div></main></body></html>';
    exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if ($method !== 'POST') {
    if (poll_wants_json()) {
        poll_json(['ok' => false, 'error' => 'POST required'], 405);
    }
    header('Location: /correspondents/', true, 303);
    exit;
}
if (!poll_origin_ok()) {
    cr_done(false, 'error', 'Invalid request.', 403);
}

$action = (string)($_POST['action'] ?? '');
$err = function (string $m): void { cr_done(false, 'error', $m, 400); };
$started = (int)($_POST['started'] ?? 0);
$tooFast = $started > 0 && (time() * 1000 - $started) < 3000;

/* ---------------- volunteer sign-up ---------------- */
if ($action === 'volunteer') {
    $okMsg = 'Thanks for volunteering! The editor reads every sign-up. If you’re a good fit, the editor will reach out with your personal access code for sending dispatches.';
    if (trim((string)($_POST['website'] ?? '')) !== '') {
        cr_done(true, 'held', $okMsg);
    }
    if (!legal_consent_accepted()) {
        cr_done(false, 'error', LEGAL_AGREE_ERROR, 400);
    }
    $byline = submit_clean((string)($_POST['byline'] ?? ''), 80);
    $email = trim((string)($_POST['email'] ?? ''));
    $town = strtolower(trim((string)($_POST['town'] ?? '')));
    $beatType = strtolower(trim((string)($_POST['beat_type'] ?? '')));
    $beatName = submit_clean((string)($_POST['beat_name'] ?? ''), 120);
    $bio = submit_clean((string)($_POST['bio'] ?? ''), CR_BIO_MAX + 40);
    $why = submit_clean((string)($_POST['why'] ?? ''), CR_WHY_MAX + 40);
    $freq = strtolower(trim((string)($_POST['frequency'] ?? '')));
    $adult = (string)($_POST['adult'] ?? '') !== '';
    $consent = (string)($_POST['consent'] ?? '') !== '';

    if (mb_strlen($byline) < 2 || mb_strlen($byline) > 60) $err('Please enter your name as it should appear in the byline (2 to 60 characters).');
    if ($email === '' || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) $err('Please enter a valid email address. It stays private.');
    if (!isset(CR_TOWNS[$town])) $err('Please choose a town: Batavia, Geneva, or St. Charles.');
    if (!isset(CR_BEATS[$beatType])) $err('Please choose a beat type: Neighborhood/Subdivision or School.');
    if (mb_strlen($beatName) < 2 || mb_strlen($beatName) > 100) $err('Please name your subdivision, neighborhood, or school.');
    if (mb_strlen($bio) < 10 || mb_strlen($bio) > CR_BIO_MAX) $err('Please write a short bio of 10 to 300 characters.');
    if (mb_strlen($why) < 10 || mb_strlen($why) > CR_WHY_MAX) $err('Please tell us why you’d like to do this (10 to 600 characters).');
    if (!isset(CR_FREQ[$freq])) $err('Please choose how often you’d send a dispatch.');
    if (!$adult) $err('Correspondents must be 18 or older. Parents, teachers, and staff are welcome to cover a school.');
    if (!$consent) $err('Please agree to the Correspondent Guidelines.');

    $hadContact = cr_has_contact($byline . ' ' . $beatName . ' ' . $bio);
    $byline = cr_strip_contacts($byline);
    $beatName = cr_strip_contacts($beatName);
    $bio = cr_strip_contacts($bio);
    if (mb_strlen($byline) < 2) $err('Please enter a byline name without an email or phone number.');
    if (cr_is_test($bio) && !cr_is_test($byline)) {
        $byline = 'TEST: ' . $byline;
    }
    $flags = cr_screen($byline . ' ' . $beatName . ' ' . $bio . ' ' . $why, $hadContact);
    if ($tooFast) $flags[] = 'sent too fast';

    try {
        $pdo = poll_db();
        cr_init_schema($pdo);
        $ip = poll_client_ip();
        $ipHash = poll_hmac($ip, 'correspondents');
        if (!poll_rate_limit($pdo, poll_hmac($ip, 'corr-vol-rate'), 4, 3600)) {
            cr_done(false, 'error', 'You’ve sent several sign-ups in a short time. Please wait a bit and try again.', 429);
        }
        $dup = $pdo->prepare("SELECT id FROM corr_volunteers WHERE email = ? AND status IN ('pending','approved') LIMIT 1");
        $dup->execute([$email]);
        if ($dup->fetchColumn()) {
            cr_done(true, 'held', 'Thanks! We already have a sign-up from this email address, and the editor will be in touch.');
        }
        $pdo->prepare('INSERT INTO corr_volunteers (byline, email, town, beat_type, beat_name, bio, why, frequency, adult, consent, ip_hash, status, flags) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$byline, $email, $town, $beatType, $beatName, $bio, $why, $freq, 1, 1, $ipHash, 'pending',
                $flags ? mb_substr(implode(', ', $flags), 0, 250) : null]);
        legal_consent_record($pdo, 'correspondent_volunteer', (string)$pdo->lastInsertId(), $ipHash);
    } catch (Throwable $e) {
        error_log('correspondents volunteer failed: ' . get_class($e));
        cr_done(false, 'error', 'Your sign-up could not be saved just now. Please try again shortly.', 500);
    }
    cr_done(true, 'held', $okMsg);
}

/* ---------------- Kid Correspondent sign-up (parent or guardian) ---------------- */
if ($action === 'kid_signup') {
    $okMsg = 'Thank you! The editor reads every Kid Correspondent sign-up. If approved, the access code goes to you, the parent or guardian, so you can review each dispatch before it’s sent.';
    if (trim((string)($_POST['website'] ?? '')) !== '') {
        cr_done(true, 'held', $okMsg);
    }
    if (!legal_consent_accepted()) {
        cr_done(false, 'error', LEGAL_AGREE_ERROR, 400);
    }
    $parent = submit_clean((string)($_POST['parent_name'] ?? ''), 100);
    $email = trim((string)($_POST['email'] ?? ''));
    $rel = strtolower(trim((string)($_POST['relationship'] ?? '')));
    $kidRaw = submit_clean((string)($_POST['kid_name'] ?? ''), 40);
    $grade = trim((string)($_POST['grade'] ?? ''));
    $town = strtolower(trim((string)($_POST['town'] ?? '')));
    $beatType = strtolower(trim((string)($_POST['beat_type'] ?? '')));
    $beatName = submit_clean((string)($_POST['beat_name'] ?? ''), 120);
    $age = (string)($_POST['age'] ?? '');
    $bio = submit_clean((string)($_POST['bio'] ?? ''), CR_KID_BIO_MAX + 40);
    $freq = strtolower(trim((string)($_POST['frequency'] ?? 'weekly')));
    $consent = (string)($_POST['consent'] ?? '') !== '';

    if (mb_strlen($parent) < 2 || mb_strlen($parent) > 80) $err('Please enter your name (the parent or guardian).');
    if ($email === '' || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) $err('Please enter your email address (the parent’s). It stays private.');
    if (!isset(CR_RELATIONSHIPS[$rel])) $err('Please choose your relationship to the child.');
    $kidNoTest = preg_replace('/^\s*(test:|\[test\])\s*/i', '', $kidRaw) ?? $kidRaw;
    if (!preg_match("/^[\p{L}][\p{L}'’\-]{0,19}$/u", $kidNoTest)) $err('Please enter the child’s first name only (one word, letters only). We never publish last names.');
    if (!isset(CR_GRADES[$grade])) $err('Please choose the child’s grade.');
    if (!preg_match('/^\d{1,2}$/', $age) || (int)$age < CR_KID_AGE_MIN || (int)$age > CR_KID_AGE_MAX) $err('Kid Correspondents must be 8 to 17 years old. Adults 18 and up can sign up with the adult form.');
    if (!isset(CR_TOWNS[$town])) $err('Please choose a town: Batavia, Geneva, or St. Charles.');
    if (!isset(CR_BEATS[$beatType])) $err('Please choose School or Neighborhood.');
    if (mb_strlen($beatName) < 2 || mb_strlen($beatName) > 100) $err('Please name the child’s school or neighborhood.');
    if (mb_strlen($bio) > CR_KID_BIO_MAX) $err('Please keep the bio under 200 characters.');
    if (!isset(CR_FREQ[$freq])) $freq = 'weekly';
    if (!$consent) $err('Please check the parent or guardian consent box.');

    $hadContact = cr_has_contact($kidRaw . ' ' . $beatName . ' ' . $bio);
    $kidName = cr_first_name($kidRaw);
    $beatName = cr_strip_contacts($beatName);
    $bio = cr_strip_contacts($bio);
    if (cr_is_test($bio . ' ' . $parent) && !cr_is_test($kidName)) {
        $kidName = 'TEST: ' . $kidName;
    }
    $flags = cr_screen($kidName . ' ' . $beatName . ' ' . $bio, $hadContact);
    $flags[] = 'kid';
    // Rough age/grade check (grade ~ age - 6); a mismatch is flagged for the editor, not rejected.
    if (abs(((int)$age - 6) - (int)$grade) > 2) $flags[] = 'age/grade mismatch (age ' . (int)$age . ')';
    if ($tooFast) $flags[] = 'sent too fast';

    try {
        $pdo = poll_db();
        cr_init_schema($pdo);
        $ip = poll_client_ip();
        $ipHash = poll_hmac($ip, 'correspondents');
        if (!poll_rate_limit($pdo, poll_hmac($ip, 'corr-vol-rate'), 4, 3600)) {
            cr_done(false, 'error', 'You’ve sent several sign-ups in a short time. Please wait a bit and try again.', 429);
        }
        $dup = $pdo->prepare("SELECT id FROM corr_volunteers WHERE email = ? AND is_kid = 1 AND byline = ? AND status IN ('pending','approved') LIMIT 1");
        $dup->execute([$email, $kidName]);
        if ($dup->fetchColumn()) {
            cr_done(true, 'held', 'Thanks! We already have this sign-up, and the editor will be in touch with you.');
        }
        // Age itself is only validated, not stored (minimal data).
        $pdo->prepare('INSERT INTO corr_volunteers (byline, email, town, beat_type, beat_name, bio, why, frequency, adult, consent, ip_hash, status, flags, is_kid, grade, parent_name, relationship) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$kidName, $email, $town, $beatType, $beatName, $bio, '', $freq, 0, 1, $ipHash, 'pending',
                mb_substr(implode(', ', array_unique($flags)), 0, 250), 1, $grade, $parent, $rel]);
        legal_consent_record($pdo, 'correspondent_kid', (string)$pdo->lastInsertId(), $ipHash);
    } catch (Throwable $e) {
        error_log('correspondents kid signup failed: ' . get_class($e));
        cr_done(false, 'error', 'Your sign-up could not be saved just now. Please try again shortly.', 500);
    }
    cr_done(true, 'held', $okMsg);
}

/* ---------------- Does this code belong to a kid? (JSON; shows kid prompts) ---------------- */
if ($action === 'check_code') {
    $code = (string)($_POST['code'] ?? '');
    if (strlen(cr_normalize_code($code)) !== 8) {
        poll_json(['ok' => true, 'valid' => false]);
    }
    try {
        $pdo = poll_db();
        cr_init_schema($pdo);
        if (!poll_rate_limit($pdo, poll_hmac(poll_client_ip(), 'corr-check-rate'), 15, 3600)) {
            poll_json(['ok' => false, 'valid' => false], 429);
        }
        $st = $pdo->prepare("SELECT is_kid FROM corr_volunteers WHERE code_hash = ? AND status = 'approved' LIMIT 1");
        $st->execute([cr_code_hash($code)]);
        $k = $st->fetchColumn();
        poll_json(['ok' => true, 'valid' => $k !== false, 'kid' => $k !== false && (int)$k === 1,
            'min_words' => ($k !== false && (int)$k === 1) ? CR_KID_MIN_WORDS : CR_TEXT_MIN_WORDS]);
    } catch (Throwable $e) {
        poll_json(['ok' => false, 'valid' => false], 500);
    }
}

/* ---------------- dispatch from an approved correspondent ---------------- */
if ($action === 'dispatch') {
    $okMsg = 'Thanks! Your dispatch is in. The editor reviews every dispatch (and photo) before it appears under your byline.';
    if (trim((string)($_POST['website'] ?? '')) !== '') {
        cr_done(true, 'held', $okMsg);
    }
    if (!legal_consent_accepted()) {
        cr_done(false, 'error', LEGAL_AGREE_ERROR, 400);
    }
    $code = (string)($_POST['code'] ?? '');
    $headline = submit_clean((string)($_POST['headline'] ?? ''), 140);
    $body = cr_clean_text((string)($_POST['text'] ?? ''), CR_TEXT_MAX_CHARS + 200);
    $caption = submit_clean((string)($_POST['caption'] ?? ''), CR_CAPTION_MAX + 20);

    if (strlen(cr_normalize_code($code)) !== 8) $err('Please paste the access code the editor gave you (it looks like FVDD-XXXX-XXXX).');
    if (mb_strlen($headline) > 100) $err('Please keep the headline under 100 characters.');
    $words = cr_word_count($body);
    if ($words < CR_KID_MIN_WORDS || $words > CR_TEXT_MAX_WORDS || mb_strlen($body) > CR_TEXT_MAX_CHARS) {
        $err('Please write a dispatch of 25 to 200 words for Kid Correspondents, or 50 to 200 words for adults. Yours has ' . $words . '.');
    }
    if (mb_strlen($caption) > CR_CAPTION_MAX) $err('Please keep the photo caption under 160 characters.');

    $incoming = cr_incoming_photo();
    $encoded = null;
    try {
        $pdo = poll_db();
        cr_init_schema($pdo);
        $ip = poll_client_ip();
        $ipHash = poll_hmac($ip, 'correspondents');
        // Code guessing: 8 tries an hour per address.
        if (!poll_rate_limit($pdo, poll_hmac($ip, 'corr-code-rate'), 8, 3600)) {
            cr_done(false, 'error', 'Too many tries in a short time. Please wait a bit and try again.', 429);
        }
        $st = $pdo->prepare("SELECT * FROM corr_volunteers WHERE code_hash = ? AND status = 'approved' LIMIT 1");
        $st->execute([cr_code_hash($code)]);
        $vol = $st->fetch(PDO::FETCH_ASSOC);
        if (!$vol) {
            cr_done(false, 'error', 'That access code didn’t match an active correspondent. Please check it, or reply to the editor for help.', 403);
        }
        $vid = (int)$vol['id'];
        $isKid = !empty($vol['is_kid']);
        if (!$isKid && $words < CR_TEXT_MIN_WORDS) {
            cr_done(false, 'error', 'Please write a dispatch of 50 to 200 words. Yours has ' . $words . '.', 400);
        }
        if (!poll_rate_limit($pdo, poll_hmac('vol' . $vid, 'corr-dispatch-rate'), 3, 86400)) {
            cr_done(false, 'error', 'You’ve sent several dispatches today. Please wait until tomorrow to send another.', 429);
        }
    } catch (Throwable $e) {
        error_log('correspondents dispatch lookup failed: ' . get_class($e));
        cr_done(false, 'error', 'Your dispatch could not be saved just now. Please try again shortly.', 500);
    }

    if ($incoming) {
        $e = (int)$incoming['error'];
        if ($e === UPLOAD_ERR_INI_SIZE || $e === UPLOAD_ERR_FORM_SIZE || $incoming['size'] > CR_PHOTO_MAX_BYTES) {
            $err('The photo must be 8 MB or smaller.');
        }
        if ($e !== UPLOAD_ERR_OK || !is_uploaded_file($incoming['tmp_name'])) {
            $err('The photo could not be uploaded. Please try a JPEG, PNG, HEIC, or WebP file.');
        }
        try {
            $encoded = cr_reencode_upload($incoming['tmp_name'], $incoming['size']);
        } catch (Throwable $ex) {
            $m = $ex->getMessage();
            if ($m === 'photo too small') $err('Please use a photo at least 400 pixels on the long edge.');
            if ($m === 'heic unsupported') $err('This server could not read that HEIC photo. Please upload a JPEG, PNG, or WebP instead.');
            if ($m === 'photo too large') $err('The photo must be 8 MB or smaller.');
            $err('The photo could not be read. Please use a JPEG, PNG, HEIC, or WebP file.');
        }
    }
    $cleanup = function () use (&$encoded): void {
        if ($encoded) { @unlink($encoded[0]); @unlink($encoded[1]); }
    };

    $hadContact = cr_has_contact($headline . ' ' . $body . ' ' . $caption);
    $headline = cr_strip_contacts($headline);
    $body = cr_strip_contacts($body);
    $caption = cr_strip_contacts($caption);
    if (cr_is_test($body) && $headline !== '' && !cr_is_test($headline)) {
        $headline = 'TEST: ' . $headline;
    }
    $flags = cr_screen($headline . ' ' . $body . ' ' . $caption, $hadContact);
    if ($tooFast) $flags[] = 'sent too fast';
    if ($encoded) $flags[] = $isKid ? 'kid photo: check for other kids’ faces' : 'photo for review';
    if ($isKid) $flags[] = 'kid: editing pass';

    try {
        $dup = $pdo->prepare("SELECT id FROM corr_dispatches WHERE volunteer_id = ? AND body = ? AND status IN ('held','published') LIMIT 1");
        $dup->execute([$vid, $body]);
        if ($dup->fetchColumn()) {
            $cleanup();
            cr_done(true, 'held', 'Thanks! We already have this dispatch, and it’s waiting for the editor.');
        }
        $pdo->prepare('INSERT INTO corr_dispatches (volunteer_id, headline, body, caption, photo, photo_status, ip_hash, status, flags) VALUES (?,?,?,?,?,?,?,?,?)')
            ->execute([$vid, $headline !== '' ? $headline : null, $body, ($encoded && $caption !== '') ? $caption : null,
                $encoded ? json_encode(['w' => $encoded[2], 'h' => $encoded[3]]) : null, $encoded ? 'held' : 'none',
                $ipHash, 'held', $flags ? mb_substr(implode(', ', $flags), 0, 250) : null]);
        $id = (int)$pdo->lastInsertId();
        legal_consent_record($pdo, 'correspondent_dispatch', (string)$id, $ipHash);
        if ($encoded) {
            try {
                cr_store_private($id, $encoded[0], $encoded[1]);
            } catch (Throwable $ex) {
                $cleanup();
                $pdo->prepare("UPDATE corr_dispatches SET photo_status = 'none', photo = NULL WHERE id = ?")->execute([$id]);
            }
        }
    } catch (Throwable $e) {
        $cleanup();
        error_log('correspondents dispatch failed: ' . get_class($e));
        cr_done(false, 'error', 'Your dispatch could not be saved just now. Please try again shortly.', 500);
    }
    if ($isKid) {
        $okMsg = 'Thanks! Your dispatch is in. The editor will give it a quick read for spelling and clarity (keeping your voice!) before it appears with your first name, grade, and school.';
    }
    cr_done(true, 'held', $okMsg, 200, ['byline' => $isKid ? cr_first_name((string)$vol['byline']) : (string)$vol['byline']]);
}

cr_done(false, 'error', 'Please use the form on the Neighborhood Correspondents page.', 400);
