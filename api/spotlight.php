<?php
/**
 * Nominate a Business endpoint (/spotlight/#nominate).
 * POST action=nominate   saves a nomination as status "new" for review.
 * Honeypot, too-fast check, burst and daily rate limits. Sends no email.
 * The nomination itself is never public. An optional photo and/or short video vignette is stored privately,
 * screened on the box (spotlight_media.py), and only then shown in "Reader Photos and Video Vignettes".
 * GET ?media=1 serves that public list (data/spotlight-media.json), nothing else.
 */
declare(strict_types=1);
@include_once __DIR__ . '/ntfy-lib.php';
require_once __DIR__ . '/spotlight-lib.php';
require_once __DIR__ . '/legal-consent.php';

function spl_h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function spl_done(bool $ok, string $message, int $code = 200): void {
    if (poll_wants_json()) {
        poll_json(['ok' => $ok, 'message' => $message], $ok ? 200 : $code);
    }
    http_response_code($ok ? 200 : $code);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    $title = $ok ? 'Received, Thank You!' : 'Please Check Your Nomination';
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>' . spl_h($title) . ' · Fox Valley Daily Digest</title>'
        . '<link rel="icon" href="/images/favicon.svg" type="image/svg+xml">'
        . '<link rel="stylesheet" href="/css/styles.css"></head>'
        . '<body class="submit-page"><main id="main" class="section section--cream section--first"><div class="wrap submit-result">'
        . '<p class="section__kicker">Local Business Spotlight</p><h1 class="today-title">' . spl_h($title) . '</h1>'
        . '<p class="submit-result__msg">' . spl_h($message) . '</p>'
        . ($ok ? '' : '<p class="submit-result__hint">Tip: use your browser’s Back button to keep what you typed.</p>')
        . '<p class="submit-result__links"><a class="btn btn--gold" href="/spotlight/#nominate">Back to the Spotlight</a> <a href="/">Home</a></p>'
        . '</div></main></body></html>';
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    if (isset($_GET['media'])) {
        $file = spl_media_json_path();
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: public, max-age=60');
        header('X-Content-Type-Options: nosniff');
        echo is_file($file) ? (string)file_get_contents($file) : '{"items":[]}';
        exit;
    }
    header('Location: /spotlight/#nominate', true, 303);
    exit;
}
if (!poll_origin_ok()) {
    spl_done(false, 'Invalid request.', 403);
}
// A body larger than post_max_size arrives with empty $_POST/$_FILES; say so instead of a confusing form error.
$bodyLen = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($bodyLen > SPL_VIDEO_MAX_BYTES + SPL_PHOTO_MAX_BYTES + 1048576 || ($bodyLen > 0 && empty($_POST) && empty($_FILES))) {
    spl_done(false, 'That upload is too large. Photos can be up to 10 MB and videos up to 60 MB (30 seconds or shorter). Please choose smaller files, or send your nomination without them.', 413);
}
$action = strtolower(trim((string)($_POST['action'] ?? 'nominate')));
if ($action !== 'nominate') {
    spl_done(false, 'Invalid request.', 400);
}

// Honeypot: pretend success, store nothing.
if (trim((string)($_POST['fax'] ?? $_POST['website_url'] ?? $_POST['_honey'] ?? '')) !== '') {
    spl_done(true, SPL_THANKS);
}
// Too fast to be a person: pretend success, store nothing.
$started = (int)($_POST['started'] ?? 0);
if ($started > 0 && (time() * 1000 - $started) < 3000) {
    spl_done(true, SPL_THANKS);
}
if (!legal_consent_accepted()) {
    spl_done(false, LEGAL_AGREE_ERROR, 400);
}

$name = spl_clean((string)($_POST['business_name'] ?? ''), SPL_NAME_MAX);
$townRaw = strtolower(trim((string)($_POST['town'] ?? '')));
$why = spl_clean((string)($_POST['why'] ?? ''), SPL_WHY_MAX + 50, true);
$website = spl_clean_url((string)($_POST['business_website'] ?? ''));
$person = spl_clean((string)($_POST['nominator_name'] ?? ''), SPL_PERSON_MAX);
$caption = spl_clean((string)($_POST['media_caption'] ?? ''), SPL_CAPTION_MAX);
$email = spl_clean((string)($_POST['nominator_email'] ?? ''), SPL_EMAIL_MAX);
if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    spl_done(false, 'Please enter a valid email address, or leave it blank.', 400);
}
if (mb_strlen($name) < 2) {
    spl_done(false, 'Please enter the business name.', 400);
}
if (!isset(SPL_TOWNS[$townRaw])) {
    spl_done(false, 'Please choose Batavia, Geneva, or St. Charles.', 400);
}
$len = mb_strlen($why);
if ($len < SPL_WHY_MIN || $len > SPL_WHY_MAX) {
    spl_done(false, 'Please tell us in 20 to 600 characters why this business deserves the spotlight.', 400);
}
foreach ([$name, $why, $person, $caption] as $field) {
    if (preg_match('/tri[\s\-]*cities[\s\-]*central|tricitiescentral/i', $field)) {
        spl_done(false, 'Please check your nomination and try again.', 400);
    }
}

$isTest = spl_is_test($name, $why, $person, $caption) ? 1 : 0;

// Optional photo / short video. Early, cheap checks only; re-encoding happens after the rate limits below.
$photoIn = spl_incoming_file('photo');
$videoIn = spl_incoming_file('video');
$uploadErrors = [
    UPLOAD_ERR_INI_SIZE => 'That file is too large for the server. Photos can be up to 10 MB and videos up to 60 MB.',
    UPLOAD_ERR_FORM_SIZE => 'That file is too large. Photos can be up to 10 MB and videos up to 60 MB.',
    UPLOAD_ERR_PARTIAL => 'The upload was interrupted. Please try again, or send your nomination without the file.',
    UPLOAD_ERR_NO_TMP_DIR => 'We couldn’t accept uploads just now. Please try again shortly.',
    UPLOAD_ERR_CANT_WRITE => 'We couldn’t accept uploads just now. Please try again shortly.',
    UPLOAD_ERR_EXTENSION => 'We couldn’t accept that upload.',
];
foreach ([$photoIn, $videoIn] as $in) {
    if ($in !== null && $in['error'] !== UPLOAD_ERR_OK) {
        spl_done(false, $uploadErrors[$in['error']] ?? 'The upload failed. Please try again, or send your nomination without the file.', in_array($in['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 413 : 400);
    }
}

try {
    $pdo = poll_db();
    spl_init_schema($pdo);
    $ip = poll_client_ip();
    $ipHash = poll_hmac($ip, 'spl');
    if (!poll_rate_limit($pdo, poll_hmac($ip, 'spl-rate'), SPL_BURST_MAX, SPL_BURST_WINDOW)) {
        spl_done(false, 'Please wait a bit and try again.', 429);
    }
    if (!spl_rate_ok($pdo, $ipHash, SPL_PER_DAY)) {
        spl_done(false, 'You can nominate up to three businesses a day. Please come back tomorrow.', 429);
    }
    // Validate uploads now that the request has passed the rate limits.
    $photoPrep = null;
    $videoPrep = null;
    try {
        if ($photoIn !== null) {
            $photoPrep = spl_photo_prepare($photoIn['tmp_name'], $photoIn['size']);
        }
        if ($videoIn !== null) {
            if (spl_video_backlog($pdo) >= SPL_MEDIA_PENDING_VIDEO_MAX) {
                spl_done(false, 'Video uploads are paused for a little while. Please try again later, or send your nomination without a video.', 503);
            }
            $videoPrep = spl_video_prepare($videoIn['tmp_name'], $videoIn['size']);
        }
    } catch (RuntimeException $mx) {
        if ($photoPrep) {
            spl_media_discard($photoPrep);
        }
        $m = $mx->getMessage();
        $msgs = [
            'photo too large' => ['That photo is larger than 10 MB. Please choose a smaller one.', 413],
            'photo type not allowed' => ['That file isn’t a photo we can use. Please choose a JPEG, PNG, WebP or HEIC image.', 415],
            'photo too small' => ['That photo is too small. Please use one at least ' . SPL_PHOTO_MIN_EDGE . ' pixels on the long side.', 400],
            'photo heic unsupported' => ['We couldn’t read that HEIC photo. Please save it as a JPG or PNG and try again.', 400],
            'photo unreadable' => ['We couldn’t read that photo. Please save it as a JPG or PNG and try again.', 400],
            'video too large' => ['That video is larger than 60 MB. Please trim it to 30 seconds or shorter, or choose a smaller file.', 413],
            'video type not allowed' => ['That file isn’t a video we can use. Please choose an MP4, MOV or WebM video.', 415],
            'video too long' => ['Videos must be 30 seconds or shorter. Please trim it and try again.', 400],
            'video unreadable length' => ['We couldn’t read that video’s length. Please save it as a standard MP4 and try again.', 400],
            'video too short' => ['That video is too short to use. Please choose a clip of at least half a second.', 400],
        ];
        [$text, $code] = $msgs[$m] ?? ['We couldn’t use that file. Please try a different one, or send your nomination without it.', 400];
        spl_done(false, $text, $code);
    }
    $st = $pdo->prepare('INSERT INTO spotlight_nominations
        (business_name, town, why, website, nominator_name, nominator_email, ip_hash, status, is_test)
        VALUES (?,?,?,?,?,?,?,?,?)');
    $st->execute([
        $name,
        $townRaw,
        $why,
        $website !== '' ? $website : null,
        $person !== '' ? $person : null,
        $email !== '' ? $email : null,
        $ipHash,
        'new',
        $isTest,
    ]);
    $nominationId = (int)$pdo->lastInsertId();
    legal_consent_record($pdo, 'spotlight', (string)$nominationId, $ipHash);
    // The reader's own words that will sit next to the media in public (business name, caption, first name).
    $textFlags = ($photoPrep || $videoPrep) ? spl_text_flags($name . ' . ' . $caption . ' . ' . $person, 'in the title or caption') : [];
    $mediaStatus = $textFlags ? 'flagged' : 'held';
    $mediaReason = $textFlags ? implode('; ', $textFlags) : '';
    $mediaSaved = 0;
    $mediaFailed = 0;
    foreach ([['photo', $photoPrep], ['video', $videoPrep]] as [$kind, $prep]) {
        if (!$prep) {
            continue;
        }
        try {
            if ($kind === 'photo') {
                spl_photo_store($pdo, $nominationId, $prep, $caption, $mediaStatus, $mediaReason);
            } else {
                spl_video_store($pdo, $nominationId, $prep, $caption, $mediaStatus, $mediaReason);
            }
            $mediaSaved++;
        } catch (Throwable $mx) {
            error_log('spotlight media store failed: ' . get_class($mx));
            $mediaFailed++;
            if ($kind === 'photo') {
                spl_media_discard($prep);
            }
        }
    }
} catch (Throwable $e) {
    error_log('spotlight nominate failed: ' . $e->getMessage());
    spl_done(false, 'Your nomination could not be saved just now. Please try again shortly.', 500);
}

$thanks = SPL_THANKS;
if (($mediaSaved ?? 0) > 0) {
    $thanks .= ' Your ' . (($photoPrep && $videoPrep) ? 'photo and video' : ($photoPrep ? 'photo' : 'video')) . ' will appear in Reader Photos and Video Vignettes after a quick automatic check, usually within 15 minutes.';
} elseif (($mediaFailed ?? 0) > 0) {
    $thanks .= ' We couldn’t save your upload, so it was left off. You can send it again with another nomination.';
}
if (function_exists('ntfy_submission')) { ntfy_submission(($mediaSaved ?? 0) > 0 ? 'Spotlight nomination with upload' : 'Spotlight nomination', 'received', ['title_keys' => ['business_name'], 'title_on_received' => true, 'town_keys' => ['town'], 'url' => '/spotlight/']); }
spl_done(true, $thanks);
