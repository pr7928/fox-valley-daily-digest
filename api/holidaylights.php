<?php
/**
 * "Add Your Display" endpoint for the Holiday Lights map (/holiday-lights/#add).
 * POST multipart/form-data. The location is checked on the server (geocoded, cached) and must be inside the chosen
 * town (Batavia, Geneva or St. Charles). Clean listings are stored as "new" for the reader-submissions routine to
 * verify and publish; anything the family-friendly screen flags is "held" for Paul. Nothing is public until then.
 * The only email is the submitter's own private removal link (through the site's mail switch).
 */
declare(strict_types=1);
@include_once __DIR__ . '/ntfy-lib.php';
require_once __DIR__ . '/holidaylights-lib.php';
require_once __DIR__ . '/legal-consent.php';

function hl_h(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

function hl_done(bool $ok, string $state, string $message, int $code = 200, array $extra = []): void {
    if ($ok && $state !== 'quiet' && function_exists('ntfy_submission')) {
        ntfy_submission('Holiday Lights listing', $state, ['title_keys' => [], 'town_keys' => ['town'], 'url' => '/holiday-lights/']);
    }
    if (poll_wants_json()) {
        poll_json(['ok' => $ok, 'state' => $ok && $state === 'quiet' ? 'received' : $state, 'message' => $message] + $extra, $ok ? 200 : $code);
    }
    http_response_code($ok ? 200 : $code);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    $title = $ok ? 'Thank You!' : 'Please Check Your Listing';
    $link = isset($extra['remove_url']) ? '<p class="submit-result__msg">Your private removal link (save it, and do not share it): <br><a href="' . hl_h((string)$extra['remove_url']) . '">' . hl_h((string)$extra['remove_url']) . '</a></p>' : '';
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>' . hl_h($title) . ' · Fox Valley Daily Digest</title>'
        . '<link rel="stylesheet" href="/css/styles.css"></head><body class="submit-page"><main id="main" class="section section--cream section--first"><div class="wrap submit-result">'
        . '<p class="section__kicker">Holiday Lights</p><h1 class="today-title">' . hl_h($title) . '</h1><p class="submit-result__msg">' . hl_h($message) . '</p>' . $link
        . '<p class="submit-result__links"><a class="btn btn--gold" href="/holiday-lights/">Back to Holiday Lights</a></p></div></main></body></html>';
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: /holiday-lights/#add', true, 303);
    exit;
}
$len = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($len > HL_PHOTO_MAX_BYTES + 262144 || ($len > 0 && empty($_POST) && empty($_FILES))) {
    hl_done(false, 'error', 'That photo is too large. Please send one under 10 MB.', 413);
}
if (!poll_origin_ok()) hl_done(false, 'error', 'Invalid request.', 403);
// Honeypot and too-fast: pretend success, store nothing.
if (trim((string)($_POST['website'] ?? '')) !== '') hl_done(true, 'quiet', HL_THANKS);
$started = (int)($_POST['started'] ?? 0);
if ($started > 0 && (time() * 1000 - $started) < 3000) hl_done(true, 'quiet', HL_THANKS);

$holiday = strtolower(trim((string)($_POST['holiday'] ?? '')));
$town = strtolower(trim((string)($_POST['town'] ?? '')));
$mode = strtolower(trim((string)($_POST['mode'] ?? 'exact')));
$addr = vl_clean((string)($_POST['address'] ?? ''), HL_ADDR_MAX);
$street = vl_clean((string)($_POST['street'] ?? ''), HL_STREET_MAX);
$cross = vl_clean((string)($_POST['cross_street'] ?? ''), HL_CROSS_MAX);
$desc = vl_clean((string)($_POST['description'] ?? ''), HL_DESC_MAX);
$viewing = vl_clean((string)($_POST['viewing'] ?? ''), HL_VIEW_MAX);
$music = isset($_POST['x_music_on']) ? vl_clean((string)($_POST['x_music'] ?? ''), HL_MUSIC_MAX) : '';
$donation = isset($_POST['x_donation_on']) ? vl_clean((string)($_POST['x_donation'] ?? ''), HL_DONATE_MAX) : '';
$walk = isset($_POST['x_walk']) ? 1 : 0;
$email = vl_clean((string)($_POST['contact_email'] ?? ''), HL_EMAIL_MAX);

if (!isset(HL_HOLIDAYS[$holiday])) hl_done(false, 'error', 'Please choose Christmas or Halloween.', 400);
if (!isset(HL_TOWNS[$town])) hl_done(false, 'error', 'Please choose a town: Batavia, Geneva or St. Charles.', 400);
if (!in_array($mode, ['exact', 'street', 'hood'], true)) hl_done(false, 'error', 'Please choose Exact address, Street and town only, or Whole neighborhood.', 400);
$hoodName = '';
$area = null;
$pin = null;
if ($mode === 'hood') {
    // Whole neighborhood: a name plus an outline drawn on the map. No house number, no homeowner checkbox.
    // Optional main street + nearest cross street give neighbors a general idea of where it is (pt938u).
    $hoodName = vl_clean((string)($_POST['neighborhood'] ?? ''), HL_HOOD_NAME_MAX);
    if (mb_strlen($hoodName) < 3) hl_done(false, 'error', 'Please enter the neighborhood name, like Mill Creek.', 400);
    if (preg_match('/^\s*\d/u', $hoodName) || preg_match('/\d{3,}/u', $hoodName)) hl_done(false, 'error', 'Please enter just the neighborhood name, like Mill Creek, without a house number.', 400);
    if ($street !== '' && (mb_strlen($street) < 3 || preg_match('/^\d/', $street))) hl_done(false, 'error', 'Please enter just the main street name, like Randall Rd, without a house number.', 400);
    if ($cross !== '' && (mb_strlen($cross) < 2 || preg_match('/^\d/', $cross))) hl_done(false, 'error', 'Please enter just the nearest cross street, like Fabyan Pkwy, without a house number.', 400);
    if ($cross !== '' && $street !== '' && mb_strtolower($cross) === mb_strtolower($street)) $cross = '';
    if ($street === '') $cross = '';
    $chk = hl_check_area((string)($_POST['area'] ?? ''), $town);
    if (!$chk['ok']) hl_done(false, 'error', (string)$chk['message'], 400);
    $area = $chk;
    $line = $street;
    $label = $hoodName;
} elseif ($mode === 'exact') {
    if (!preg_match('/^\d{1,6}\s+\S+/u', $addr)) hl_done(false, 'error', 'Please enter the street address with the house number, like 123 Main Street. Or choose "Main street and nearest cross street".', 400);
    $line = $addr;
    $label = $addr;
    $street = '';
    $cross = '';
} else {
    // Street-level listing: main street and nearest cross street are both required (pt938u).
    if (mb_strlen($street) < 3 || preg_match('/^\d/', $street)) hl_done(false, 'error', 'Please enter just the main street name, like Fabyan Pkwy, without a house number.', 400);
    if (mb_strlen($cross) < 3 || preg_match('/^\d/', $cross)) hl_done(false, 'error', 'Please enter the nearest cross street, like Batavia Ave, without a house number.', 400);
    if (mb_strtolower($cross) === mb_strtolower($street)) hl_done(false, 'error', 'Please enter a different nearest cross street, not the same as the main street.', 400);
    $line = $street;
    $label = $street;
}
if ($mode !== 'hood') {
    // Optional pin dropped on the map (single display): it places the listing, after an in-town check.
    try { $pin = hl_parse_pin($_POST['pin_lat'] ?? '', $_POST['pin_lng'] ?? ''); } catch (InvalidArgumentException $e) { hl_done(false, 'error', $e->getMessage(), 400); }
    if ($pin !== null) {
        $pc = hl_point_check($pin[0], $pin[1], $town);
        if (!$pc['ok']) hl_done(false, 'error', (string)$pc['message'], 400);
        $pinUnverified = !empty($pc['unverified']);
    }
}
if (mb_strlen($desc) < 15) hl_done(false, 'error', 'Please describe the display in a sentence or two (at least 15 characters).', 400);
if (mb_strlen($viewing) < 3) hl_done(false, 'error', 'Please tell us the best viewing hours or dates, like "Nightly 5 to 10 PM".', 400);
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) hl_done(false, 'error', 'Please enter a valid email. It is private and never shown on the site.', 400);
if ($mode === 'exact' && (string)($_POST['homeowner_ok'] ?? '') === '') hl_done(false, 'error', "Please confirm you are the homeowner or have the homeowner's permission to list this display at this address. (Know a street with great lights? Choose Main street and nearest cross street instead.)", 400);
if (!legal_consent_accepted()) hl_done(false, 'error', LEGAL_AGREE_ERROR, 400);

$now = poll_now();
$season = hl_season_year($holiday, $now, true);
if ($season === null) {
    $when = $holiday === 'halloween' ? 'October' : 'November';
    hl_done(false, 'error', HL_HOLIDAYS[$holiday] . ' displays can be added closer to the season. Please check back in ' . $when . '.', 400);
}

// Optional photo.
$file = $_FILES['photo'] ?? null;
$hasPhoto = is_array($file) && !is_array($file['error'] ?? null) && (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
$tmp = '';
$ptype = null;
if ($hasPhoto) {
    $err = (int)$file['error'];
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) hl_done(false, 'error', 'That photo is too large. Please send one under 10 MB.', 413);
    if ($err !== UPLOAD_ERR_OK || !is_uploaded_file((string)$file['tmp_name'])) hl_done(false, 'error', 'Your photo did not upload. Please try again.', 400);
    $tmp = (string)$file['tmp_name'];
    $size = (int)filesize($tmp);
    if ($size <= 0 || $size > HL_PHOTO_MAX_BYTES) hl_done(false, 'error', 'That photo is too large. Please send one under 10 MB.', 413);
    $ptype = photo_sniff_type($tmp);
    if ($ptype === null || !photo_finfo_ok($tmp, $ptype)) hl_done(false, 'error', 'That file does not look like a photo. Please send a JPEG, PNG, or HEIC image.', 415);
    if ($ptype === 'heic' && !photo_heic_supported()) hl_done(false, 'error', "We can't read HEIC files yet. On iPhone, choose Most Compatible in Settings > Camera > Formats, or send a JPEG.", 415);
}

$screenText = implode(' ', [$label, $street, $cross, $desc, $viewing, $music, $donation]);
$reason = vl_screen($screenText);
$isTest = vl_is_test([$desc, $label]) ? 1 : 0;

try {
    $pdo = poll_db();
    hl_init_schema($pdo);
    $ip = photo_ip_key();
    if (!poll_rate_limit($pdo, poll_hmac($ip, 'hl-rate'), HL_BURST_MAX, HL_BURST_WINDOW)) hl_done(false, 'error', 'Please wait a bit and try again.', 429);
    $ipHash = poll_hmac($ip, 'hl');
    if (!hl_rate_ok($pdo, $ipHash)) hl_done(false, 'error', 'You can add up to three displays a day. Please come back tomorrow.', 429);

    // Location check: a neighborhood outline or dropped pin was already checked against the town boundary; otherwise geocode inside the chosen town.
    $lat = $lng = null;
    $precision = 'street';
    $status = $reason === null ? 'new' : 'held';
    if ($mode === 'hood') {
        [$lat, $lng] = $area['centroid'];
        $precision = 'area';
        if (!empty($area['unverified'])) { $status = 'held'; $reason = $reason ?? 'town boundary file unavailable: check the outline is inside ' . HL_TOWNS[$town]; }
    } elseif ($pin !== null) {
        [$lat, $lng] = $pin;
        $precision = $mode === 'exact' ? 'exact' : 'street';
        if (!empty($pinUnverified)) { $status = 'held'; $reason = $reason ?? 'town boundary file unavailable: check the pin is inside ' . HL_TOWNS[$town]; }
        if ($mode === 'exact') {
            // Sanity check the dropped pin against the typed address (soft: only holds for a look).
            $g2 = hl_geocode($pdo, $mode, $line, $town, '');
            if ($g2['ok'] && hl_distance_m($lat, $lng, (float)$g2['lat'], (float)$g2['lng']) > HL_PIN_MISMATCH_M) {
                $status = 'held';
                $reason = $reason ?? 'pin is about ' . (int)round(hl_distance_m($lat, $lng, (float)$g2['lat'], (float)$g2['lng']), -1) . ' m from the typed address: check the location';
            }
        }
    } else {
        $geo = hl_geocode($pdo, $mode, $line, $town, $mode === 'street' ? $cross : '');
        if ($geo['ok']) {
            $lat = $geo['lat']; $lng = $geo['lng']; $precision = $geo['precision'];
        } elseif ($geo['code'] === 'unavailable') {
            // Map service down: keep the listing, hold it so the box can place it later (holiday_lights.py geocode ID).
            $status = 'held';
            $reason = $reason ?? 'location not placed yet (map service unavailable)';
        } else {
            // No usable geocode and no pin. Ask the person to drop a pin on the map (pt938u).
            $msg = (string)$geo['message'];
            if ($mode === 'street') {
                $msg = ($geo['code'] === 'notfound')
                    ? ('We could not find ' . $street . ' near ' . $cross . ' in ' . HL_TOWNS[$town] . '. Please check the spelling, or drop a pin on the map to show the spot.')
                    : ($msg . ' Or drop a pin on the map to show the spot.');
            }
            hl_done(false, 'error', $msg, 400);
        }
    }

    $ref = null; $sha = null; $w = 0; $h = 0;
    if ($hasPhoto) {
        $sha = hash_file('sha256', $tmp) ?: null;
        $dup = $pdo->prepare("SELECT id FROM holiday_lights WHERE file_sha = ? AND status <> 'removed' LIMIT 1");
        $dup->execute([$sha]);
        if ($dup->fetchColumn()) hl_done(false, 'error', 'That photo is already on a listing. Please choose a different one, or leave the photo out.', 400);
        $ref = bin2hex(random_bytes(8));
        [$webOut, $thumbOut] = hl_private_paths($ref);
        @set_time_limit(60);
        try {
            [$w, $h] = photo_reencode($tmp, (string)$ptype, $webOut, $thumbOut);
        } catch (Throwable $e) {
            @unlink($webOut); @unlink($thumbOut);
            hl_done(false, 'error', "We couldn't read that image. Please try a different JPEG or PNG.", 415);
        }
        @chmod($webOut, 0640); @chmod($thumbOut, 0640);
        if ($w < HL_PHOTO_MIN_EDGE && $h < HL_PHOTO_MIN_EDGE) {
            @unlink($webOut); @unlink($thumbOut);
            hl_done(false, 'error', 'That photo is too small. Please send one at least 300 pixels wide.', 400);
        }
    }
    $token = bin2hex(random_bytes(24));
    $crossStore = (($mode === 'street' || $mode === 'hood') && $cross !== '') ? $cross : null;
    $st = $pdo->prepare('INSERT INTO holiday_lights
        (holiday, town, mode, address, street, cross_street, label, description, viewing, x_music, x_donation, x_walk, lat, lng, precision_kind, geo_town,
         photo_ref, file_sha, width, height, contact_email, removal_hash, season_year, ip_hash, status, hold_reason, is_test, area_json, pin_used)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $st->execute([$holiday, $town, $mode, $mode === 'exact' ? $addr : null, ($mode === 'street' || ($mode === 'hood' && $street !== '')) ? $street : null, $crossStore, $label, $desc, $viewing,
        $music !== '' ? $music : null, $donation !== '' ? $donation : null, $walk, $lat, $lng, $precision, $lat !== null ? $town : null,
        $ref, $sha, $w, $h, $email, hash('sha256', $token), $season, $ipHash, $status, $reason, $isTest,
        $mode === 'hood' ? json_encode($area['pts']) : null, ($mode !== 'hood' && $pin !== null) ? 1 : 0]);
    $id = (int)$pdo->lastInsertId();
    legal_consent_record($pdo, 'holiday-lights', (string)$id, $ipHash);
    hl_queue_webhook($pdo, $id, 'listing');

    // Private removal link: emailed to the submitter (logged only while the site's mail switch is off) and shown once here.
    $removeUrl = hl_removal_url($token);
    try {
        nl_init_schema($pdo);
        $townName = HL_TOWNS[$town];
        nl_send_mail($pdo, $email, 'Your Holiday Lights listing: private removal link',
            "Hello,\n\nThanks for adding your " . HL_HOLIDAYS[$holiday] . ($mode === 'hood' ? " neighborhood" : " display") . " (" . $label . ", " . $townName . ") to the Fox Valley Daily Digest Holiday Lights map.\n\n"
            . "We look over every listing before it goes on the map. If you ever want to take your listing down, open this private link and confirm. Please do not share it:\n\n"
            . $removeUrl . "\n\nYour email is never shown on the site.\n\nFox Valley Daily Digest\nBatavia · Geneva · St. Charles\n" . HL_SITE . "/holiday-lights/\n");
    } catch (Throwable $e) {
        error_log('holiday lights removal mail failed: ' . get_class($e));
    }
} catch (Throwable $e) {
    error_log('holiday lights post failed: ' . $e->getMessage());
    hl_done(false, 'error', 'Your listing could not be saved just now. Please try again shortly.', 500);
} finally {
    if ($tmp !== '') @unlink($tmp);
}
$msg = $status === 'held' ? HL_HELD_THANKS : HL_THANKS;
$extra = ['remove_url' => $removeUrl, 'precision' => $precision, 'kind' => $mode === 'hood' ? 'neighborhood' : 'display'];
if ($isTest) hl_done(true, 'quiet', $msg, 200, $extra);
hl_done(true, $status === 'held' ? 'held' : 'received', $msg, 200, $extra);
