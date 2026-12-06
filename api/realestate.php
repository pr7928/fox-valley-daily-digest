<?php
/**
 * Public Real Estate listings endpoint.
 * Clean listings publish on /real-estate/ at once; anything that trips the
 * screen is held for review. No email is sent.
 */
declare(strict_types=1);
@include_once __DIR__ . '/ntfy-lib.php';
require __DIR__ . '/realestate-lib.php';
require_once __DIR__ . '/legal-consent.php';

function re_h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Finish the request: JSON for the enhanced form, a small HTML page for no-JS posts. */
function re_done(bool $ok, string $state, string $message, int $code = 200): void {
    if ($ok) { if (function_exists('ntfy_submission')) { ntfy_submission('Real Estate listing', $state, ['title_keys' => ['title'], 'town_keys' => ['city'], 'url' => '/real-estate/']); } }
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
    $title = $ok ? ($state === 'published' ? 'Posted — thank you!' : 'Received — thank you!') : 'Please check your listing';
    $links = '<a class="btn btn--gold" href="/real-estate/">' . ($ok ? 'Post another' : 'Go back to the form') . '</a>';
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
        . '<p class="submit-result__msg">' . re_h($message) . '</p>' . $back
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

$kind = strtolower(trim((string)($_POST['listing_kind'] ?? '')));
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
$sharePhone = isset($_POST['share_phone']) && (string)$_POST['share_phone'] !== '' && (string)$_POST['share_phone'] !== '0';

$err = function (string $m): void { re_done(false, 'error', $m, 400); };

if (!isset(RE_KINDS[$kind])) $err('Please choose whether this is for sale or for rent.');
if (!isset(RE_TYPES[$type])) $err('Please choose a property type.');
if (!isset(RE_CITIES[$city])) $err('Please choose a town: Batavia, Geneva, or St. Charles.');
if ($address === '' || mb_strlen($address) > 160) $err('Please enter a street address or general area (160 characters or fewer).');
if ($price === null) $err($kind === 'rent' ? 'Please enter the monthly rent as a number.' : 'Please enter the price as a number.');
if ($desc === '' || mb_strlen($desc) > RE_DESC_MAX) $err('Please enter a short description of 300 characters or fewer.');
if (!isset(RE_POSTERS[$posterType])) $err('Please tell us whether you are the owner, an agent, or the landlord.');
if ($email === '' || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) $err('Please enter a valid email address. It stays private.');
if (mb_strlen($posterName) > 80) $err('Please keep the name under 80 characters.');
if (mb_strlen($brokerage) > 80) $err('Please keep the brokerage name under 80 characters.');

$beds = null;
$baths = null;
if (realestate_is_residential($type)) {
    if ($bedsRaw === '') $err('Please enter the number of bedrooms (use 0 for a studio).');
    $beds = realestate_parse_half($bedsRaw, 20);
    if ($beds === null) $err('Please enter bedrooms as a number, with an optional .5.');
    if ($bathsRaw === '') $err('Please enter the number of bathrooms.');
    $baths = realestate_parse_half($bathsRaw, 20);
    if ($baths === null || $baths <= 0) $err('Please enter bathrooms as a number, with an optional .5.');
} else {
    if ($bedsRaw !== '') {
        $beds = realestate_parse_half($bedsRaw, 20);
        if ($beds === null) $err('Please enter bedrooms as a number, with an optional .5, or leave it blank.');
    }
    if ($bathsRaw !== '') {
        $baths = realestate_parse_half($bathsRaw, 20);
        if ($baths === null) $err('Please enter bathrooms as a number, with an optional .5, or leave it blank.');
    }
}

$sqft = null;
if ($sqftRaw !== '') {
    $sqftClean = preg_replace('/[,\s]/', '', $sqftRaw) ?? $sqftRaw;
    if (!preg_match('/^\d+$/', $sqftClean)) $err('Please enter approximate square feet as a whole number, or leave it blank.');
    $sqft = (int)$sqftClean;
    if ($sqft < 1 || $sqft > 1000000) $err('That square footage does not look right. Please check it, or leave it blank.');
}

$phone = null;
if ($sharePhone) {
    if ($phoneRaw === '') $err('Enter the phone number you want to share, or uncheck “Show this phone number on the listing.”');
    $phone = realestate_normalize_phone($phoneRaw);
    if ($phone === null) $err('Please enter a 10-digit U.S. phone number, or leave it blank.');
} elseif ($phoneRaw !== '') {
    // Filled in but not explicitly shared — do not publish or store it.
    $phone = null;
}

if ($link !== '') {
    if (!preg_match('~^https?://~i', $link)) {
        $link = 'https://' . $link;
    }
    $scheme = strtolower((string)parse_url($link, PHP_URL_SCHEME));
    $host = (string)parse_url($link, PHP_URL_HOST);
    if (strlen($link) > 400 || !filter_var($link, FILTER_VALIDATE_URL) || !in_array($scheme, ['http', 'https'], true) || !str_contains($host, '.')) {
        $err('That listing link does not look like a web address. Leave it blank, or try again.');
    }
}

$incoming = realestate_incoming_files();
if (count($incoming) > RE_MAX_PHOTOS) {
    $err('Please attach up to 3 photos.');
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
// If the only phone in the public text is the one they opted to share, don't treat that as a hold.
if ($hadContact && $phone) {
    $digitsPub = preg_replace('/\D/', '', $publicBlob) ?? '';
    $digitsPhone = preg_replace('/\D/', '', $phone) ?? '';
    $strippedTest = realestate_strip_contacts($publicBlob);
    if ($digitsPhone !== '' && str_contains($digitsPub, $digitsPhone) && !preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $publicBlob) && !realestate_has_contact($strippedTest . ' ')) {
        $hadContact = false;
    }
}
$address = realestate_strip_contacts($address);
$desc = realestate_strip_contacts($desc);
$posterName = realestate_strip_contacts($posterName);
$brokerage = realestate_strip_contacts($brokerage);
if ($address === '') $err('Please enter a street address or general area that does not include an email or phone number.');
if ($desc === '') $err('Please enter a short description that does not include an email or phone number.');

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
            re_done(true, 'published', 'Thanks! This one is already on the Real Estate board.');
        }
        re_done(true, 'held', $heldMsg);
    }
    $now = poll_now();
    $reasons = realestate_screen($pdo, $post, $now);
    $status = $reasons ? 'held' : 'published';
    $expires = $now->modify('+' . RE_EXPIRE_DAYS . ' days');
    $stmt = $pdo->prepare('INSERT INTO realestate_posts (title, title_key, listing_kind, property_type, city, address, price, beds, baths, sqft, description, listing_link, poster_name, brokerage, poster_type, phone, photos, email, ip_hash, status, hold_reason, expires_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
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
    ]);
    $id = (int)$pdo->lastInsertId();
    legal_consent_record($pdo, 'realestate', (string)$id, $ipHash);
    $photoMeta = [];
    try {
        foreach ($encoded as $i => $enc) {
            realestate_store_private($id, $i + 1, $enc[0], $enc[1]);
            $photoMeta[] = ['w' => $enc[2], 'h' => $enc[3]];
        }
        $publicPhotos = [];
        if ($status === 'published' && $photoMeta) {
            $publicPhotos = realestate_publish_photos($id, $photoMeta);
        } else {
            $publicPhotos = $photoMeta; // private-only records; public JSON filters non-public paths
        }
        if ($photoMeta) {
            $up = $pdo->prepare('UPDATE realestate_posts SET photos = ? WHERE id = ?');
            $up->execute([json_encode($publicPhotos, JSON_UNESCAPED_SLASHES), $id]);
        }
    } catch (Throwable $e) {
        error_log('realestate photos failed: ' . $e->getMessage());
        foreach ($encoded as $enc) { @unlink($enc[0]); @unlink($enc[1]); }
        if ($status === 'published') {
            $pdo->prepare("UPDATE realestate_posts SET status = 'held', hold_reason = 'photo could not be stored' WHERE id = ?")->execute([$id]);
            $status = 'held';
        }
    }
    if ($status === 'published') {
        try {
            realestate_write_json($pdo);
        } catch (Throwable $e) {
            error_log('realestate.json write failed');
        }
        re_done(true, 'published', 'Thanks! Your listing is now on the Real Estate board. It will stay up for 45 days.');
    }
    re_done(true, 'held', $heldMsg);
} catch (Throwable $e) {
    foreach ($encoded as $enc) { @unlink($enc[0]); @unlink($enc[1]); }
    error_log('realestate failed: ' . get_class($e) . ' ' . $e->getMessage());
    re_done(false, 'error', 'Your listing could not be saved just now. Please try again shortly.', 500);
}
