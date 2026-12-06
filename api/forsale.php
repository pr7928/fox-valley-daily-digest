<?php
/**
 * Public For Sale endpoint.
 * Clean item-only listings (no photos, no street address) publish at once.
 * Photos, garage-sale addresses, and anything that trips the screen are
 * held for review. No email is sent.
 */
declare(strict_types=1);
@include_once __DIR__ . '/ntfy-lib.php';
require __DIR__ . '/forsale-lib.php';
require_once __DIR__ . '/legal-consent.php';

function fs_h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function fs_done(bool $ok, string $state, string $message, int $code = 200): void {
    if ($ok) { if (function_exists('ntfy_submission')) { ntfy_submission((isset($_POST['garage_sale']) && (string)$_POST['garage_sale'] !== '' && (string)$_POST['garage_sale'] !== '0') ? 'Garage Sale listing' : 'For Sale listing', $state, ['title_keys' => ['title'], 'town_keys' => ['city'], 'url' => '/for-sale/']); } }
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
    $links = '<a class="btn btn--gold" href="/for-sale/">' . ($ok ? 'Post another' : 'Go back to the form') . '</a>';
    if ($ok && $state === 'published') {
        $links = '<a class="btn btn--gold" href="/for-sale/#board">See it on the board</a> ' . $links;
    }
    if ($ok && $state === 'reported') {
        $title = 'Thanks — we’ll take a look';
        $links = '<a class="btn btn--gold" href="/for-sale/#board">Back to For Sale</a>';
    }
    $back = $ok ? '' : '<p class="submit-result__hint">Tip: use your browser’s Back button to keep what you typed.</p>';
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>' . fs_h($title) . ' · Fox Valley Daily Digest</title>'
        . '<link rel="icon" href="/images/favicon.svg" type="image/svg+xml"><link rel="stylesheet" href="/css/styles.css?v=' . (int)@filemtime(dirname(__DIR__) . '/css/styles.css') . '"></head>'
        . '<body class="submit-page"><main id="main" class="section section--cream section--first"><div class="wrap submit-result">'
        . '<p class="section__kicker">Fox Valley Daily Digest</p><h1 class="today-title">' . fs_h($title) . '</h1>'
        . '<p class="submit-result__msg">' . fs_h($message) . '</p>' . $back
        . '<p class="submit-result__links">' . $links . ' <a href="/">Home</a></p></div></main></body></html>';
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    if (poll_wants_json()) {
        poll_json(['ok' => false, 'error' => 'POST required'], 405);
    }
    header('Location: /for-sale/', true, 303);
    exit;
}
if (!poll_origin_ok()) {
    fs_done(false, 'error', 'Invalid request.', 403);
}

$heldMsg = 'Thanks! We received your listing. It needs a quick review before it appears on the board.';

$reportId = (int)($_POST['report_id'] ?? 0);
if ($reportId > 0) {
    try {
        $pdo = poll_db();
        forsale_init_schema($pdo);
        $ip = poll_client_ip();
        if (!poll_rate_limit($pdo, poll_hmac($ip, 'forsale-report'), 8, 3600)) {
            fs_done(false, 'error', 'You’ve sent several reports in a short time. Please wait a bit and try again.', 429);
        }
        $stmt = $pdo->prepare("UPDATE forsale_posts SET report_count = report_count + 1, status = 'held', hold_reason = 'reported by a reader' WHERE id = ? AND status = 'published'");
        $stmt->execute([$reportId]);
        if ($stmt->rowCount() > 0) {
            try {
                forsale_unpublish_photos($reportId);
            } catch (Throwable $e) {
                error_log('forsale unpublish after report failed');
            }
        }
        try {
            forsale_write_json($pdo);
        } catch (Throwable $e) {
            error_log('forsale.json write failed after report');
        }
    } catch (Throwable $e) {
        error_log('forsale report failed: ' . get_class($e));
    }
    fs_done(true, 'reported', 'Thanks. We’ll review this listing and take it down if it doesn’t belong.');
}

if (trim((string)($_POST['website'] ?? '')) !== '') {
    fs_done(true, 'held', $heldMsg);
}
if (!legal_consent_accepted()) {
    fs_done(false, 'error', LEGAL_AGREE_ERROR, 400);
}
if (!forsale_terms_accepted()) {
    fs_done(false, 'error', FS_TERMS_AGREE_ERROR, 400);
}

$title = submit_clean((string)($_POST['title'] ?? ''), 200);
$category = strtolower(trim((string)($_POST['category'] ?? '')));
$city = strtolower(trim((string)($_POST['city'] ?? '')));
$priceRaw = submit_clean((string)($_POST['price'] ?? ''), 60);
$desc = submit_clean((string)($_POST['description'] ?? ''), 500);
$garage = isset($_POST['garage_sale']) && (string)$_POST['garage_sale'] !== '' && (string)$_POST['garage_sale'] !== '0';
$address = submit_clean((string)($_POST['address'] ?? ''), 200);
$saleStart = trim((string)($_POST['sale_start'] ?? ''));
$saleEnd = trim((string)($_POST['sale_end'] ?? ''));
$saleHours = submit_clean((string)($_POST['sale_hours'] ?? ''), 100);
$email = trim((string)($_POST['email'] ?? ''));
$phoneRaw = trim((string)($_POST['phone'] ?? ''));
$sharePhone = isset($_POST['share_phone']) && (string)$_POST['share_phone'] !== '' && (string)$_POST['share_phone'] !== '0';

$err = function (string $m): void { fs_done(false, 'error', $m, 400); };

if (mb_strlen($title) < 3 || mb_strlen($title) > 120) $err('Please enter an item description between 3 and 120 characters.');
if (!isset(FS_CATEGORIES[$category])) $err('Please choose a category.');
if (!isset(FS_CITIES[$city])) $err('Please choose a town: Batavia, Geneva, or St. Charles.');
$parsed = forsale_parse_price($priceRaw, $category);
if ($parsed === null) $err('Please enter a price (or “Free”).');
[$priceLabel, $priceCents] = $parsed;
if ($desc === '' || mb_strlen($desc) > FS_DESC_MAX) $err('Please enter a short description of 400 characters or fewer.');
if ($email === '' || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) $err('Please enter a valid email address. It stays private.');
if (mb_strlen($saleHours) > 80) $err('Please keep the sale hours under 80 characters.');

$prohibitedCheck = forsale_prohibited_hit(' ' . mb_strtolower($title . ' ' . $desc . ' ' . $priceLabel) . ' ');
if ($prohibitedCheck) {
    $err('That listing looks like a prohibited item. We don’t accept weapons, alcohol, drugs, animals, or recalled items.');
}

$phone = null;
if ($sharePhone) {
    if ($phoneRaw === '') $err('Enter the phone number you want to share, or uncheck “Show this phone number on the listing.”');
    $phone = forsale_normalize_phone($phoneRaw);
    if ($phone === null) $err('Please enter a 10-digit U.S. phone number, or leave it blank.');
}

$today = poll_now()->format('Y-m-d');
if ($garage) {
    if ($address === '' || mb_strlen($address) > 160) $err('Please enter the garage sale street address (160 characters or fewer).');
    if (!preg_match('/\d/', $address)) $err('Please enter a street address with a house or building number. Exact addresses are only shown for garage sales you opt into.');
    if ($saleStart === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $saleStart)) $err('Please enter the garage sale start date.');
    try {
        $startDt = new DateTimeImmutable($saleStart, poll_now()->getTimezone());
    } catch (Exception $e) {
        $err('Please enter a valid garage sale start date.');
    }
    if ($saleStart < $today) $err('The garage sale start date can’t be in the past.');
    if ($saleEnd === '') {
        $saleEnd = $saleStart;
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $saleEnd)) $err('Please enter a valid garage sale end date, or leave it blank for a one-day sale.');
    if ($saleEnd < $saleStart) $err('The garage sale end date can’t be before the start date.');
    $maxEnd = $startDt->modify('+7 days')->format('Y-m-d');
    if ($saleEnd > $maxEnd) $err('Please keep a garage sale to 7 days or fewer.');
} else {
    $address = '';
    $saleStart = '';
    $saleEnd = '';
    $saleHours = '';
}

$incoming = forsale_incoming_files();
if (count($incoming) > FS_MAX_PHOTOS) {
    $err('Please attach up to 3 photos.');
}
foreach ($incoming as $f) {
    $e = (int)$f['error'];
    if ($e === UPLOAD_ERR_INI_SIZE || $e === UPLOAD_ERR_FORM_SIZE || (int)$f['size'] > FS_PHOTO_MAX_BYTES) {
        $err('Each photo must be 8 MB or smaller. Please choose a smaller file.');
    }
    if ($e !== UPLOAD_ERR_OK || !is_uploaded_file((string)$f['tmp_name'])) {
        $err('One of the photos could not be uploaded. Please try a JPEG, PNG, HEIC, or WebP file.');
    }
}

$publicBlob = $title . ' ' . $desc . ' ' . $priceLabel . ' ' . $address . ' ' . $saleHours;
$hadContact = forsale_has_contact($publicBlob);
if ($hadContact && $phone) {
    $digitsPub = preg_replace('/\D/', '', $publicBlob) ?? '';
    $digitsPhone = preg_replace('/\D/', '', $phone) ?? '';
    $strippedTest = forsale_strip_contacts($publicBlob);
    if ($digitsPhone !== '' && str_contains($digitsPub, $digitsPhone) && !preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $publicBlob) && !forsale_has_contact($strippedTest . ' ')) {
        $hadContact = false;
    }
}
$title = forsale_strip_contacts($title);
$desc = forsale_strip_contacts($desc);
$priceLabel = forsale_strip_contacts($priceLabel);
$address = forsale_strip_contacts($address);
$saleHours = forsale_strip_contacts($saleHours);
if (mb_strlen($title) < 3) $err('Please enter an item description that does not include an email or phone number.');
if ($desc === '') $err('Please enter a short description that does not include an email or phone number.');
if ($garage && $address === '') $err('Please enter a street address that does not include an email or phone number.');

if (preg_match('/^\s*(test:|\[test\])/i', $desc) && !preg_match('/^\s*(test:|\[test\])/i', $title)) {
    $title = 'TEST: ' . $title;
}

$encoded = [];
try {
    foreach ($incoming as $f) {
        $encoded[] = forsale_reencode_upload((string)$f['tmp_name'], (string)$f['name'], (int)$f['size']);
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
    forsale_init_schema($pdo);
    $ip = poll_client_ip();
    $ipHash = poll_hmac($ip, 'forsale');
    if (!poll_rate_limit($pdo, poll_hmac($ip, 'forsale-rate'), 5, 3600)) {
        foreach ($encoded as $enc) { @unlink($enc[0]); @unlink($enc[1]); }
        fs_done(false, 'error', 'You’ve sent several listings in a short time. Please wait a bit and try again.', 429);
    }
    $titleKey = submit_title_key($title . ' ' . $category . ' ' . $city);
    $dup = $pdo->prepare('SELECT status FROM forsale_posts WHERE ip_hash = ? AND title_key = ? AND created_at >= (NOW() - INTERVAL 7 DAY) LIMIT 1');
    $dup->execute([$ipHash, $titleKey]);
    $prev = $dup->fetchColumn();
    if ($prev !== false) {
        foreach ($encoded as $enc) { @unlink($enc[0]); @unlink($enc[1]); }
        if ($prev === 'published') {
            fs_done(true, 'published', 'Thanks! This one is already on the For Sale board.');
        }
        fs_done(true, 'held', $heldMsg);
    }

    $lat = null;
    $lng = null;
    $geoStatus = null;
    $geoHold = null;
    if ($garage) {
        $geo = forsale_geocode($pdo, $address, $city);
        if (!empty($geo['ok'])) {
            $lat = $geo['lat'];
            $lng = $geo['lng'];
            $geoStatus = 'ok';
        } else {
            $geoStatus = 'failed';
            $geoHold = (string)($geo['reason'] ?? 'address could not be verified');
            if (!empty($geo['lat']) && !empty($geo['lng'])) {
                $lat = $geo['lat'];
                $lng = $geo['lng'];
            }
        }
    } else {
        $geoStatus = 'town-only';
    }

    $now = poll_now();
    $post = [
        'title' => $title,
        'title_key' => $titleKey,
        'category' => $category,
        'city' => $city,
        'price_label' => $priceLabel,
        'description' => $desc,
        'garage_sale' => $garage,
        'address' => $address,
        'had_contact' => $hadContact,
        'has_photos' => $encoded ? true : false,
        'geocode_hold' => $geoHold,
    ];
    $reasons = forsale_screen($pdo, $post, $now);
    $status = $reasons ? 'held' : 'published';
    $expires = forsale_expires_at($now, $garage, $saleEnd !== '' ? $saleEnd : null);

    $stmt = $pdo->prepare('INSERT INTO forsale_posts (title, title_key, category, city, price_label, price_cents, description, garage_sale, address, sale_start, sale_end, sale_hours, lat, lng, geocode_status, phone, photos, email, ip_hash, status, hold_reason, expires_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $stmt->execute([
        $title, $titleKey, $category, $city, $priceLabel, $priceCents, $desc,
        $garage ? 1 : 0,
        $garage ? $address : null,
        $garage ? $saleStart : null,
        $garage ? $saleEnd : null,
        $garage && $saleHours !== '' ? $saleHours : null,
        $lat, $lng, $geoStatus,
        $phone,
        null,
        $email, $ipHash, $status,
        $reasons ? mb_substr(implode(', ', $reasons), 0, 250) : null,
        $expires->format('Y-m-d H:i:s'),
    ]);
    $id = (int)$pdo->lastInsertId();
    legal_consent_record($pdo, 'forsale', (string)$id, $ipHash);
    forsale_record_terms($pdo, $id, $ipHash);
    $photoMeta = [];
    try {
        foreach ($encoded as $i => $enc) {
            forsale_store_private($id, $i + 1, $enc[0], $enc[1]);
            $photoMeta[] = ['w' => $enc[2], 'h' => $enc[3]];
        }
        $publicPhotos = [];
        if ($status === 'published' && $photoMeta) {
            $publicPhotos = forsale_publish_photos($id, $photoMeta);
        } else {
            $publicPhotos = $photoMeta;
        }
        if ($photoMeta) {
            $up = $pdo->prepare('UPDATE forsale_posts SET photos = ? WHERE id = ?');
            $up->execute([json_encode($publicPhotos, JSON_UNESCAPED_SLASHES), $id]);
        }
    } catch (Throwable $e) {
        error_log('forsale photos failed: ' . $e->getMessage());
        foreach ($encoded as $enc) { @unlink($enc[0]); @unlink($enc[1]); }
        if ($status === 'published') {
            $pdo->prepare("UPDATE forsale_posts SET status = 'held', hold_reason = 'photo could not be stored' WHERE id = ?")->execute([$id]);
            $status = 'held';
        }
    }
    if ($status === 'published') {
        try {
            forsale_write_json($pdo);
        } catch (Throwable $e) {
            error_log('forsale.json write failed');
        }
        fs_done(true, 'published', 'Thanks! Your listing is now on the For Sale board. It will stay up for 30 days.');
    }
    fs_done(true, 'held', $heldMsg);
} catch (Throwable $e) {
    foreach ($encoded as $enc) { @unlink($enc[0]); @unlink($enc[1]); }
    error_log('forsale failed: ' . get_class($e) . ' ' . $e->getMessage());
    fs_done(false, 'error', 'Your listing could not be saved just now. Please try again shortly.', 500);
}
