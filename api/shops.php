<?php
/**
 * Public "Shop Local" endpoint (public page /shop-local/, launched Dec 9, 2026). Mirrors api/contractors.php.
 * Auto-publish (Paul pt1203u, Dec 9, 2026): a listing that is clean (family-friendly/obscenity, chain and duplicate
 * checks) AND confirmed (street address in the three towns + a website or public listing that resolves) is published at
 * once and the page's live-shops.json feed is rewritten (the page refreshes from it, like Local Contractors).
 * Anything flagged or unconfirmed is HELD for Paul. One ntfy phone alert per stored submission (posted or held).
 * Writes only to the shop_posts table and the private fvdd-shop-logos folder. No email is sent.
 */
declare(strict_types=1);
@include_once __DIR__ . '/ntfy-lib.php';
require __DIR__ . '/shops-lib.php';
require_once __DIR__ . '/legal-consent.php';

function shop_h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function shop_back_url(): string {
    $ref = (string)($_SERVER['HTTP_REFERER'] ?? '');
    if (preg_match('~^https://(?:www\.)?foxvalleydailydigest\.com(/shop-local/|/preview-shoplocal-[a-f0-9]{12}/)~', $ref, $m)) {
        return '/shop-local/';
    }
    return '/';
}

function shop_done(bool $ok, string $state, string $message, int $code = 200): void {
    if ($ok && SHOP_NTFY && empty($GLOBALS['shop_no_alert']) && function_exists('ntfy_submission')) {
        $kind = 'Shop Local listing';
        if (!empty($GLOBALS['shop_is_test'])) {
            $kind .= ' (TEST)';
        }
        ntfy_submission($kind, $state, ['title_keys' => ['shop_name'], 'town_keys' => ['city'], 'url' => '/' . SHOP_PAGE_SLUG . '/']);
    }
    if (poll_wants_json()) {
        poll_json(['ok' => $ok, 'state' => $state, 'message' => $message], $ok ? 200 : $code);
    }
    http_response_code($ok ? 200 : $code);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    $back = shop_back_url();
    $title = $ok ? 'Received — thank you!' : 'Please check your listing';
    $links = '<a class="btn btn--gold" href="' . shop_h($back . ($ok ? '' : '#add-your-shop')) . '">' . ($ok ? 'Back to Shop Local' : 'Go back to the form') . '</a>';
    $hint = $ok ? '' : '<p class="submit-result__hint">Tip: use your browser’s Back button to keep what you typed.</p>';
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex,nofollow"><title>' . shop_h($title) . ' · Fox Valley Daily Digest</title>'
        . '<link rel="icon" href="/images/favicon.svg" type="image/svg+xml"><link rel="stylesheet" href="/css/styles.css?v=' . (int)@filemtime(dirname(__DIR__) . '/css/styles.css') . '"></head>'
        . '<body class="submit-page"><main id="main" class="section section--cream section--first"><div class="wrap submit-result">'
        . '<p class="section__kicker">Fox Valley Daily Digest</p><h1 class="today-title">' . shop_h($title) . '</h1>'
        . '<p class="submit-result__msg">' . shop_h($message) . '</p>' . $hint
        . '<p class="submit-result__links">' . $links . ' <a href="/">Home</a></p></div></main></body></html>';
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    if (poll_wants_json()) {
        poll_json(['ok' => false, 'error' => 'POST required'], 405);
    }
    header('Location: /', true, 303);
    exit;
}
if (!poll_origin_ok()) {
    shop_done(false, 'error', 'Invalid request.', 403);
}

$heldMsg = 'Thanks! We received your shop. The Digest reviews every listing before it appears on the page, usually within a few days.';
$postedMsg = 'Thanks! Your shop is now listed on Shop Local.';

// Honeypot: a filled hidden field looks like a bot. Pretend success, store nothing, alert nobody.
if (trim((string)($_POST['website'] ?? '')) !== '') {
    $GLOBALS['shop_no_alert'] = true;
    shop_done(true, 'held', $heldMsg);
}
if (!legal_consent_accepted()) {
    shop_done(false, 'error', LEGAL_AGREE_ERROR, 400);
}

$err = function (string $m): void { shop_done(false, 'error', $m, 400); };

$name = submit_clean((string)($_POST['shop_name'] ?? ''), 200);
$city = strtolower(trim((string)($_POST['city'] ?? '')));
$category = strtolower(trim((string)($_POST['category'] ?? '')));
$address = submit_clean((string)($_POST['address'] ?? ''), 300);
$phoneRaw = trim((string)($_POST['phone'] ?? ''));
$siteRaw = trim((string)($_POST['site_url'] ?? ''));
$fbRaw = trim((string)($_POST['facebook_url'] ?? ''));
$igRaw = trim((string)($_POST['instagram_url'] ?? ''));
$desc = submit_clean((string)($_POST['description'] ?? ''), 1200);
$hours = submit_clean((string)($_POST['hours'] ?? ''), 400);
$owner = submit_clean((string)($_POST['contact_name'] ?? ''), 200);
$email = trim((string)($_POST['email'] ?? ''));
$confirm = in_array(strtolower(trim((string)($_POST['owner_confirm'] ?? ''))), ['1', 'yes', 'on', 'true'], true);

if ($name === '' || mb_strlen($name) > 100) $err('Please enter your shop name (100 characters or fewer).');
if (!isset(SHOP_CITIES[$city])) $err('Please choose Batavia, Geneva, or St. Charles.');
if (!isset(SHOP_CATEGORIES[$category])) $err('Please choose a category.');
if (mb_strlen($address) < 6 || mb_strlen($address) > SHOP_ADDR_MAX) $err('Please enter your shop’s street address (' . SHOP_ADDR_MAX . ' characters or fewer).');
if (mb_strlen($desc) < SHOP_DESC_MIN) $err('Please describe your shop (at least ' . SHOP_DESC_MIN . ' characters).');
if (mb_strlen($desc) > SHOP_DESC_MAX) $err('Please keep the description to ' . SHOP_DESC_MAX . ' characters or fewer.');
if (mb_strlen($hours) > SHOP_HOURS_MAX) $err('Please keep your hours to ' . SHOP_HOURS_MAX . ' characters or fewer.');
if ($owner === '' || mb_strlen($owner) > 80) $err('Please enter the owner or contact name (80 characters or fewer). It is not shown publicly.');
if ($email === '' || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) $err('Please enter a valid email address. It stays private and is never shown.');
if (!$confirm) $err('Please confirm you are the owner or are authorized to list this shop.');

$phone = '';
if ($phoneRaw !== '') {
    $phone = (string)(nb_normalize_phone($phoneRaw) ?? '');
    if ($phone === '') $err('Please enter a 10-digit phone number, or leave it blank.');
}
[$site, $siteErr] = ctr_validate_site($siteRaw);
if ($siteErr !== null) $err($siteErr);
[$fb, $fbErr] = shop_validate_social($fbRaw, 'facebook');
if ($fbErr !== null) $err($fbErr);
[$ig, $igErr] = shop_validate_social($igRaw, 'instagram');
if ($igErr !== null) $err($igErr);

$hadContact = nb_has_contact($desc . ' ' . $hours);
$desc = nb_strip_contacts($desc);
$hours = nb_strip_contacts($hours);
if (mb_strlen($desc) < SHOP_DESC_MIN) $err('Please describe your shop without an email or phone number in the text.');

$post = [
    'shop_name' => $name, 'name_key' => submit_title_key($name), 'city' => $city, 'address' => $address,
    'description' => $desc, 'hours' => $hours, 'website' => $site, 'facebook' => $fb, 'instagram' => $ig,
    'had_contact' => $hadContact,
];

$logo = null;
try {
    $pdo = poll_db();
    shop_init_schema($pdo);
    $ip = poll_client_ip();
    $ipHash = poll_hmac($ip, 'shops');
    if (!poll_rate_limit($pdo, poll_hmac($ip, 'shops-rate'), 5, 3600)) {
        shop_done(false, 'error', 'You’ve sent several listings in a short time. Please wait a bit and try again.', 429);
    }
    $dup = $pdo->prepare('SELECT COUNT(*) FROM shop_posts WHERE ip_hash = ? AND name_key = ? AND created_at >= (NOW() - INTERVAL 7 DAY)');
    $dup->execute([$ipHash, $post['name_key']]);
    if ((int)$dup->fetchColumn() > 0) {
        $GLOBALS['shop_no_alert'] = true; // same person re-sending the same shop: nothing new stored
        shop_done(true, 'held', $heldMsg);
    }
    try {
        $logo = shop_store_logo($_FILES['logo'] ?? null);
    } catch (RuntimeException $e) {
        $err($e->getMessage());
    }
    $reasons = shop_screen($pdo, $post);
    foreach (shop_confirm($post) as $c) {
        $reasons[] = 'not confirmed: ' . $c;
    }
    if (SHOP_AUTOPUBLISH) {
        $flood = (int)$pdo->query("SELECT COUNT(*) FROM shop_posts WHERE status = 'published' AND is_test = 0 AND updated_at >= (NOW() - INTERVAL 1 DAY)")->fetchColumn();
        if ($flood >= SHOP_DAILY_AUTOPUBLISH) {
            $reasons[] = 'daily auto-publish limit';
        }
    }
    $reasons = array_values(array_unique($reasons));
    $status = (SHOP_AUTOPUBLISH && !$reasons) ? 'published' : 'held';
    $isTest = nb_is_test($name) ? 1 : 0;
    $GLOBALS['shop_is_test'] = $isTest === 1;
    $stmt = $pdo->prepare('INSERT INTO shop_posts (shop_name, name_key, city, category, address, phone, website, facebook_url, instagram_url, description, hours, contact_name, email, owner_confirmed, logo_ref, logo_type, ip_hash, status, hold_reason, is_test) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $stmt->execute([
        $name, $post['name_key'], $city, $category, $address,
        $phone !== '' ? $phone : null, $site !== '' ? $site : null, $fb !== '' ? $fb : null, $ig !== '' ? $ig : null,
        $desc, $hours !== '' ? $hours : null, nb_strip_contacts($owner) ?: $owner, $email, 1,
        $logo[0] ?? null, $logo[1] ?? null, $ipHash, $status, mb_substr(implode(', ', $reasons), 0, 250), $isTest,
    ]);
    legal_consent_record($pdo, 'shops', (string)$pdo->lastInsertId(), $ipHash);
    if ($status === 'published') {
        try {
            shop_write_feed($pdo);
        } catch (Throwable $e) {
            error_log('shops feed write failed after publish');
        }
        shop_done(true, 'published', $postedMsg);
    }
    shop_done(true, 'held', $heldMsg);
} catch (Throwable $e) {
    if ($logo) {
        shop_delete_logo($logo[0], $logo[1]);
    }
    error_log('shops failed: ' . get_class($e));
    shop_done(false, 'error', 'Your listing could not be saved just now. Please try again shortly.', 500);
}
