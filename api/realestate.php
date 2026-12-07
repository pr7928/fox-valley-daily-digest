<?php
/**
 * Public Real Estate listings endpoint.
 * Clean listings publish on /real-estate/ at once; anything that trips the
 * screen is held for review. No email is sent.
 */
declare(strict_types=1);
@include_once __DIR__ . '/ntfy-lib.php';
require __DIR__ . '/realestate-lib.php';
require_once __DIR__ . '/realestate-extras-lib.php';
require_once __DIR__ . '/legal-consent.php';

function re_h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Finish the request: JSON for the enhanced form, a small HTML page for no-JS posts. */
function re_done(bool $ok, string $state, string $message, int $code = 200, array $extra = []): void {
    if ($ok) { if (function_exists('ntfy_submission')) { ntfy_submission('Real Estate listing', $state, ['title_keys' => ['title'], 'town_keys' => ['city'], 'url' => '/real-estate/']); } }
    if (poll_wants_json()) {
        poll_json([
            'ok' => $ok,
            'state' => $state,
            'message' => $message,
        ] + $extra, $ok ? 200 : $code);
    }
    http_response_code($ok ? 200 : $code);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    $title = $ok ? ($state === 'published' ? 'Listed — thank you!' : 'Received — thank you!') : 'Please check your listing';
    $links = '<a class="btn btn--gold" href="/real-estate/#post">' . ($ok ? 'List another home' : 'Go back to the form') . '</a>';
    if ($ok && $state === 'published') {
        $links = '<a class="btn btn--gold" href="/real-estate/#board">See it on the board</a> ' . $links;
    }
    if ($ok && $state === 'reported') {
        $title = 'Thanks — we’ll take a look';
        $links = '<a class="btn btn--gold" href="/real-estate/#board">Back to Real Estate</a>';
    }
    $back = $ok ? '' : '<p class="submit-result__hint">Tip: use your browser’s Back button to keep what you typed.</p>';
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>' . re_h($title) . ' · Fox Valley Daily Digest</title>'
        . '<link rel="icon" href="/images/favicon.svg" type="image/svg+xml"><link rel="stylesheet" href="/css/styles.css?v=' . (int)@filemtime(dirname(__DIR__) . '/css/styles.css') . '"></head>'
        . '<body class="submit-page"><main id="main" class="section section--cream section--first"><div class="wrap submit-result">'
        . '<p class="section__kicker">Fox Valley Daily Digest</p><h1 class="today-title">' . re_h($title) . '</h1>'
        . '<p class="submit-result__msg">' . re_h($message) . '</p>'
        . (!empty($extra['manage_url']) ? '<p class="submit-result__msg"><strong>Your private link</strong> to renew, mark sold or remove this listing. Save it; it is shown only once:<br><a href="' . re_h((string)$extra['manage_url']) . '" rel="noopener">' . re_h((string)$extra['manage_url']) . '</a></p>' : '')
        . $back
        . '<p class="submit-result__links">' . $links . ' <a href="/">Home</a></p></div></main></body></html>';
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
    re_done(false, 'error', 'Invalid request.', 403);
}

$heldMsg = 'Thanks! We received your listing. It needs a quick review before it appears on the board.';

// Report a listing (public). Always thank the reporter; never reveal whether it existed.
$reportId = (int)($_POST['report_id'] ?? 0);
if ($reportId > 0) {
    try {
        $pdo = poll_db();
        realestate_init_schema($pdo);
        $ip = poll_client_ip();
        if (!poll_rate_limit($pdo, poll_hmac($ip, 'realestate-report'), 8, 3600)) {
            re_done(false, 'error', 'You’ve sent several reports in a short time. Please wait a bit and try again.', 429);
        }
        $stmt = $pdo->prepare("UPDATE realestate_posts SET report_count = report_count + 1, status = 'held', hold_reason = 'reported by a reader' WHERE id = ? AND status = 'published'");
        $stmt->execute([$reportId]);
        if ($stmt->rowCount() > 0) {
            try {
                realestate_unpublish_photos($reportId);
            } catch (Throwable $e) {
                error_log('realestate unpublish after report failed');
            }
        }
        try {
            realestate_write_json($pdo);
        } catch (Throwable $e) {
            error_log('realestate.json write failed after report');
        }
    } catch (Throwable $e) {
        error_log('realestate report failed: ' . get_class($e));
    }
    re_done(true, 'reported', 'Thanks. We’ll review this listing and take it down if it doesn’t belong.');
}

// Honeypot: pretend success, store nothing.
if (trim((string)($_POST['website'] ?? '')) !== '') {
    re_done(true, 'held', $heldMsg);
}
if (!legal_consent_accepted()) {
    re_done(false, 'error', LEGAL_AGREE_ERROR, 400);
}

$kind = strtolower(trim((string)($_POST['listing_kind'] ?? 'sale')));
$type = strtolower(trim((string)($_POST['property_type'] ?? '')));
$city = strtolower(trim((string)($_POST['city'] ?? '')));
$address = submit_clean((string)($_POST['address'] ?? ''), 200);
$price = realestate_parse_price((string)($_POST['price'] ?? ''));
$bedsRaw = trim((string)($_POST['beds'] ?? ''));
$bathsRaw = trim((string)($_POST['baths'] ?? ''));
$sqftRaw = trim((string)($_POST['sqft'] ?? ''));
$desc = submit_clean((string)($_POST['description'] ?? ''), 400);
$link = trim((string)($_POST['listing_link'] ?? ''));
$posterName = submit_clean((string)($_POST['poster_name'] ?? ''), 80);
$brokerage = submit_clean((string)($_POST['brokerage'] ?? ''), 80);
$posterType = strtolower(trim((string)($_POST['poster_type'] ?? '')));
$email = trim((string)($_POST['email'] ?? ''));
$phoneRaw = trim((string)($_POST['phone'] ?? ''));
$agentEmail = trim((string)($_POST['agent_email'] ?? ''));
$authOk = isset($_POST['auth_ok']) && in_array(strtolower((string)$_POST['auth_ok']), ['1', 'on', 'yes', 'true'], true);
$rightsOk = isset($_POST['rights_ok']) && in_array(strtolower((string)$_POST['rights_ok']), ['1', 'on', 'yes', 'true'], true);

$err = function (string $m): void { re_done(false, 'error', $m, 400); };

if ($posterType === 'owner') {
    $err('Selling your own home? Please use our For Sale By Owner form at /real-estate/for-sale-by-owner/#list. This form is for real estate agents and landlords.');
}
if ($posterType !== 'agent' && $posterType !== 'landlord') {
    $err('Please tell us whether you are the listing agent or the landlord.');
}
if ($posterType === 'landlord') {
    $kind = 'rent';
}
if (!isset(RE_KINDS[$kind])) $err('Please choose whether this is for sale or for rent.');
if (!isset(RE_TYPES[$type])) $err('Please choose a property type.');
if (!isset(RE_CITIES[$city])) $err('Please choose a town: Batavia, Geneva, or St. Charles.');
if ($address === '' || mb_strlen($address) > 160) $err('Please enter the street address (160 characters or fewer).');
if ($price === null) $err($kind === 'rent' ? 'Please enter the monthly rent as a number.' : 'Please enter the price as a number.');
if ($desc === '' || mb_strlen($desc) > RE_DESC_MAX) $err('Please enter a short description of 300 characters or fewer.');
if ($email === '' || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) $err('Please enter a valid email address. It stays private.');
if ($posterName === '') $err($posterType === 'agent' ? 'Please enter the listing agent’s name. It is shown as “Listed by”.' : 'Please enter your name. It is shown as “Listed by”.');
if (mb_strlen($posterName) > 80) $err('Please keep the name under 80 characters.');
if ($posterType === 'agent' && $brokerage === '') $err('Please enter the brokerage name. It is shown as “Listed by”.');
if (mb_strlen($brokerage) > 80) $err('Please keep the brokerage name under 80 characters.');
if (!$authOk) $err('Please confirm the listing is real and you are authorized to advertise it.');

$beds = null;
$baths = null;
if ($bedsRaw !== '') {
    $beds = realestate_parse_half($bedsRaw, 20);
    if ($beds === null) $err('Please enter bedrooms as a number, with an optional .5, or leave it blank.');
}
if ($bathsRaw !== '') {
    $baths = realestate_parse_half($bathsRaw, 20);
    if ($baths === null) $err('Please enter bathrooms as a number, with an optional .5, or leave it blank.');
}

$sqft = null;
if ($sqftRaw !== '') {
    $sqftClean = preg_replace('/[,\s]/', '', $sqftRaw) ?? $sqftRaw;
    if (!preg_match('/^\d+$/', $sqftClean)) $err('Please enter approximate square feet as a whole number, or leave it blank.');
    $sqft = (int)$sqftClean;
    if ($sqft < 1 || $sqft > 1000000) $err('That square footage does not look right. Please check it, or leave it blank.');
}

// A phone number you type in is the public contact number; leave it blank to keep it off the listing.
$phone = null;
if ($phoneRaw !== '') {
    $phone = realestate_normalize_phone($phoneRaw);
    if ($phone === null) $err('Please enter a 10-digit U.S. phone number, or leave it blank.');
}
if ($agentEmail !== '' && (strlen($agentEmail) > 254 || !filter_var($agentEmail, FILTER_VALIDATE_EMAIL))) {
    $err('Please enter a valid public contact email, or leave it blank.');
}

$linkClean = rex_clean_link($link);
if ($linkClean === null) $err('That listing link does not look like a web address. Leave it blank, or try again.');
$link = (string)$linkClean;
if ($link === '' && $phone === null && $agentEmail === '') {
    $err('Please give buyers a way to reach you: add a listing link, a public phone number, or a public contact email.');
}

$incoming = realestate_incoming_files();
if (count($incoming) > RE_MAX_PHOTOS) {
    $err('Please attach up to 3 photos.');
}
if ($incoming && !$rightsOk) {
    $err('Please confirm you own the photo or have the right to use it.');
}
foreach ($incoming as $f) {
    $e = (int)$f['error'];
    if ($e === UPLOAD_ERR_INI_SIZE || $e === UPLOAD_ERR_FORM_SIZE || (int)$f['size'] > RE_PHOTO_MAX_BYTES) {
        $err('Each photo must be 8 MB or smaller. Please choose a smaller file.');
    }
    if ($e !== UPLOAD_ERR_OK || !is_uploaded_file((string)$f['tmp_name'])) {
        $err('One of the photos could not be uploaded. Please try a JPEG, PNG, HEIC, or WebP file.');
    }
}

$publicBlob = $address . ' ' . $desc . ' ' . $posterName . ' ' . $brokerage;
$hadContact = realestate_has_contact($publicBlob);
$address = realestate_strip_contacts($address);
$desc = realestate_strip_contacts($desc);
$posterName = realestate_strip_contacts($posterName);
$brokerage = realestate_strip_contacts($brokerage);
if ($address === '') $err('Please enter a street address that does not include an email or phone number.');
if ($desc === '') $err('Please enter a short description that does not include an email or phone number. Use the contact fields for those.');

$title = realestate_make_title($kind, $type, $city, $beds, $address . ' ' . $desc);
if (preg_match('/^\s*(test:|\[test\])/i', $desc) && !preg_match('/^\s*(test:|\[test\])/i', $title)) {
    $title = 'TEST: ' . $title;
}

$post = [
    'title' => $title,
    'title_key' => submit_title_key($kind . ' ' . $type . ' ' . $city . ' ' . $address . ' ' . $price),
    'listing_kind' => $kind,
    'property_type' => $type,
    'city' => $city,
    'address' => $address,
    'price' => $price,
    'beds' => $beds,
    'baths' => $baths,
    'sqft' => $sqft,
    'description' => $desc,
    'listing_link' => $link,
    'poster_name' => $posterName,
    'brokerage' => $brokerage,
    'poster_type' => $posterType,
    'phone' => $phone,
    'had_contact' => $hadContact,
];

// Re-encode photos before insert so a bad file never creates a row.
$encoded = [];
try {
    foreach ($incoming as $f) {
        $encoded[] = realestate_reencode_upload((string)$f['tmp_name'], (string)$f['name'], (int)$f['size']);
    }
} catch (Throwable $e) {
    $msg = $e->getMessage();
    foreach ($encoded as $enc) {
        @unlink($enc[0]);
        @unlink($enc[1]);
    }
    if ($msg === 'photo too large') {
        $err('Each photo must be 8 MB or smaller. Please choose a smaller file.');
    }
    if ($msg === 'photo too small') {
        $err('Please use a photo at least 400 pixels on the long edge.');
    }
    if ($msg === 'heic unsupported') {
        $err('This server could not read that HEIC photo. Please upload a JPEG, PNG, or WebP instead.');
    }
    $err('One of the photos could not be read. Please use a JPEG, PNG, HEIC, or WebP file.');
}

try {
    $pdo = poll_db();
    realestate_init_schema($pdo);
    $ip = poll_client_ip();
    $ipHash = poll_hmac($ip, 'realestate');
    if (!poll_rate_limit($pdo, poll_hmac($ip, 'realestate-rate'), 5, 3600)) {
        foreach ($encoded as $enc) { @unlink($enc[0]); @unlink($enc[1]); }
        re_done(false, 'error', 'You’ve sent several listings in a short time. Please wait a bit and try again.', 429);
    }
    $dup = $pdo->prepare('SELECT status FROM realestate_posts WHERE ip_hash = ? AND title_key = ? AND created_at >= (NOW() - INTERVAL 7 DAY) LIMIT 1');
    $dup->execute([$ipHash, $post['title_key']]);
    $prev = $dup->fetchColumn();
    if ($prev !== false) {
        foreach ($encoded as $enc) { @unlink($enc[0]); @unlink($enc[1]); }
        if ($prev === 'published') {
            re_done(true, 'published', 'Thanks! This one is already on the Current Listings board.');
        }
        re_done(true, 'held', $heldMsg);
    }
    $now = poll_now();
    $reasons = realestate_screen($pdo, $post, $now);
    $status = $reasons ? 'held' : 'published';
    $expires = $now->modify('+' . RE_EXPIRE_DAYS . ' days');
    [$manageKey, $manageHash] = rex_new_key('l');
    $photoStatus = $encoded ? 'pending' : 'none';
    $stmt = $pdo->prepare('INSERT INTO realestate_posts (title, title_key, listing_kind, property_type, city, address, price, beds, baths, sqft, description, listing_link, poster_name, brokerage, poster_type, phone, photos, email, ip_hash, status, hold_reason, expires_at, agent_email, manage_hash, rights_ok, auth_ok, photo_status, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $stmt->execute([
        $title, $post['title_key'], $kind, $type, $city, $address, $price,
        $beds, $baths, $sqft, $desc,
        $link !== '' ? $link : null,
        $posterName !== '' ? $posterName : null,
        $brokerage !== '' ? $brokerage : null,
        $posterType,
        $phone,
        null,
        $email, $ipHash, $status, $reasons ? mb_substr(implode(', ', $reasons), 0, 250) : null,
        $expires->format('Y-m-d H:i:s'),
        $agentEmail !== '' ? $agentEmail : null, $manageHash, $rightsOk ? 1 : 0, 1, $photoStatus, $now->format('Y-m-d H:i:s'),
    ]);
    $id = (int)$pdo->lastInsertId();
    legal_consent_record($pdo, 'realestate', (string)$id, $ipHash);
    $photoMeta = [];
    try {
        foreach ($encoded as $i => $enc) {
            realestate_store_private($id, $i + 1, $enc[0], $enc[1]);
            $photoMeta[] = ['w' => $enc[2], 'h' => $enc[3]];
        }
        // Photos stay private until the box nudity/text check passes (realestate_queue.py photos).
        if ($photoMeta) {
            $up = $pdo->prepare('UPDATE realestate_posts SET photos = ? WHERE id = ?');
            $up->execute([json_encode($photoMeta, JSON_UNESCAPED_SLASHES), $id]);
        }
    } catch (Throwable $e) {
        error_log('realestate photos failed: ' . $e->getMessage());
        foreach ($encoded as $enc) { @unlink($enc[0]); @unlink($enc[1]); }
        realestate_delete_photos($id);
        $pdo->prepare("UPDATE realestate_posts SET photo_status = 'none', photos = NULL WHERE id = ?")->execute([$id]);
        $photoMeta = [];
    }
    if ($photoMeta && !preg_match('/^\s*(test:|\[test\])/i', $desc)) {
        re_queue_photo_webhook($pdo, $id);
    }
    $extra = ['manage_url' => rex_manage_url($manageKey)];
    if ($status === 'published') {
        rex_rewrite_all($pdo);
        $msg = 'Thanks! Your listing is now on the Current Listings board. It stays up for ' . RE_EXPIRE_DAYS . ' days; use your private link to renew it or mark it sold.';
        if ($photoMeta) {
            $msg .= ' Your photo will appear after a quick automatic check.';
        }
        re_done(true, 'published', $msg, 200, $extra);
    }
    re_done(true, 'held', $heldMsg . ' Keep your private link to renew, mark sold or remove it later.', 200, $extra);
} catch (Throwable $e) {
    foreach ($encoded as $enc) { @unlink($enc[0]); @unlink($enc[1]); }
    error_log('realestate failed: ' . get_class($e) . ' ' . $e->getMessage());
    re_done(false, 'error', 'Your listing could not be saved just now. Please try again shortly.', 500);
}

/** Wake the owner's routine so the box can check a new photo (fire-and-forget, once per listing). */
function re_queue_photo_webhook(PDO $pdo, int $id): void {
    try {
        aal_webhook_boot();
        $claim = $pdo->prepare('UPDATE realestate_posts SET webhook_fired_at = ? WHERE id = ? AND webhook_fired_at IS NULL');
        $claim->execute([poll_now()->format('Y-m-d H:i:s'), $id]);
        if ($claim->rowCount() < 1) {
            return;
        }
        if (!isset($GLOBALS['aal_pending_webhooks']) || !is_array($GLOBALS['aal_pending_webhooks'])) {
            $GLOBALS['aal_pending_webhooks'] = [];
        }
        $GLOBALS['aal_pending_webhooks'][] = ['event' => 'realestate.photo', 'id' => $id];
    } catch (Throwable $e) {
        error_log('realestate webhook queue failed');
    }
}
