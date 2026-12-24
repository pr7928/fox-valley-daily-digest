<?php
/**
 * Public "Local Contractors" endpoint (/contractors/).
 * A listing that passes the strict screen is posted at once; anything flagged (vulgar, political, nudity, violence,
 * unprofessional, chains/franchises, bad review links, any screening error) is held for Paul. A reader's
 * "Report this listing" pulls a published listing back to held. No email is sent.
 */
declare(strict_types=1);
@include_once __DIR__ . '/ntfy-lib.php';
require __DIR__ . '/contractors-lib.php';
require_once __DIR__ . '/legal-consent.php';

function ctr_h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function ctr_done(bool $ok, string $state, string $message, int $code = 200): void {
    if ($ok) { if (function_exists('ntfy_submission')) { ntfy_submission('Local Contractor sign-up', $state, ['title_keys' => ['business_name'], 'town_keys' => ['city'], 'url' => '/contractors/']); } }
    if (poll_wants_json()) {
        poll_json(['ok' => $ok, 'state' => $state, 'message' => $message], $ok ? 200 : $code);
    }
    http_response_code($ok ? 200 : $code);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    $title = $ok ? ($state === 'reported' ? 'Thanks — we’ll take a look' : ($state === 'published' ? 'Listed — thank you!' : 'Received — thank you!')) : 'Please check your listing';
    $links = '<a class="btn btn--gold" href="/contractors/' . ($ok ? '' : '#add-your-business') . '">' . ($ok ? 'Back to Local Contractors' : 'Go back to the form') . '</a>';
    $back = $ok ? '' : '<p class="submit-result__hint">Tip: use your browser’s Back button to keep what you typed.</p>';
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>' . ctr_h($title) . ' · Fox Valley Daily Digest</title>'
        . '<link rel="icon" href="/images/favicon.svg" type="image/svg+xml"><link rel="stylesheet" href="/css/styles.css?v=' . (int)@filemtime(dirname(__DIR__) . '/css/styles.css') . '"></head>'
        . '<body class="submit-page"><main id="main" class="section section--cream section--first"><div class="wrap submit-result">'
        . '<p class="section__kicker">Fox Valley Daily Digest</p><h1 class="today-title">' . ctr_h($title) . '</h1>'
        . '<p class="submit-result__msg">' . ctr_h($message) . '</p>' . $back
        . '<p class="submit-result__links">' . $links . ' <a href="/">Home</a></p></div></main></body></html>';
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    if (poll_wants_json()) {
        poll_json(['ok' => false, 'error' => 'POST required'], 405);
    }
    header('Location: /contractors/', true, 303);
    exit;
}
if (!poll_origin_ok()) {
    ctr_done(false, 'error', 'Invalid request.', 403);
}

$heldMsg = 'Thanks! We received your listing. It needs a quick review by the Digest before it appears on the page.';
$postedMsg = 'Thanks! Your business is now listed on Local Contractors.';

$reportId = (int)($_POST['report_id'] ?? 0);
if ($reportId > 0) {
    try {
        $pdo = poll_db();
        ctr_init_schema($pdo);
        $ip = poll_client_ip();
        if (!poll_rate_limit($pdo, poll_hmac($ip, 'contractors-report'), 8, 3600)) {
            ctr_done(false, 'error', 'You’ve sent several reports in a short time. Please wait a bit and try again.', 429);
        }
        $stmt = $pdo->prepare("UPDATE contractor_posts SET report_count = report_count + 1, status = 'held', hold_reason = 'reported by a reader' WHERE id = ? AND status = 'published'");
        $stmt->execute([$reportId]);
        try {
            ctr_write_json($pdo);
        } catch (Throwable $e) {
            error_log('contractors.json write failed after report');
        }
    } catch (Throwable $e) {
        error_log('contractors report failed: ' . get_class($e));
    }
    ctr_done(true, 'reported', 'Thanks. We’ll review this listing and take it down if it doesn’t belong.');
}

// Honeypot: a filled hidden field looks like a bot. Pretend success, store nothing.
if (trim((string)($_POST['website'] ?? '')) !== '') {
    ctr_done(true, 'held', $heldMsg);
}
if (!legal_consent_accepted()) {
    ctr_done(false, 'error', LEGAL_AGREE_ERROR, 400);
}

$err = function (string $m): void { ctr_done(false, 'error', $m, 400); };

$name = submit_clean((string)($_POST['business_name'] ?? ''), 200);
$owner = submit_clean((string)($_POST['contact_name'] ?? ''), 200);
$city = strtolower(trim((string)($_POST['city'] ?? '')));
$desc = submit_clean((string)($_POST['description'] ?? ''), 1200);
$yearRaw = trim((string)($_POST['year_established'] ?? ''));
$licensedRaw = strtolower(trim((string)($_POST['licensed'] ?? '')));
$phoneRaw = trim((string)($_POST['phone'] ?? ''));
$siteRaw = trim((string)($_POST['site_url'] ?? ''));
$showRaw = strtolower(trim((string)($_POST['show_contact'] ?? '')));
$email = trim((string)($_POST['email'] ?? ''));
$yelpRaw = trim((string)($_POST['yelp_url'] ?? ''));
$googleRaw = trim((string)($_POST['google_url'] ?? ''));
$bbbRaw = trim((string)($_POST['bbb_profile_url'] ?? ''));
$tradesIn = $_POST['trades'] ?? [];
if (!is_array($tradesIn)) {
    $tradesIn = [$tradesIn];
}

if ($name === '' || mb_strlen($name) > 100) $err('Please enter your business name (100 characters or fewer).');
if ($owner === '' || mb_strlen($owner) > 80) $err('Please enter the owner or contact name (80 characters or fewer). It is not shown publicly.');
if (!isset(CTR_CITIES[$city])) $err('Please choose Batavia, Geneva, or St. Charles.');

$trades = [];
foreach ($tradesIn as $t) {
    $t = strtolower(trim((string)$t));
    $t = CTR_TRADE_ALIASES[$t] ?? $t; // renamed trades: an old cached form may still send the old slug
    if (isset(CTR_TRADES[$t]) && !in_array($t, $trades, true)) {
        $trades[] = $t;
    }
}
if (count($trades) < 1) $err('Please choose at least one trade.');
if (count($trades) > CTR_MAX_TRADES) $err('Please choose no more than ' . CTR_MAX_TRADES . ' trades.');

if (mb_strlen($desc) < CTR_DESC_MIN) $err('Please describe what you do (at least ' . CTR_DESC_MIN . ' characters).');
if (mb_strlen($desc) > CTR_DESC_MAX) $err('Please keep the description to ' . CTR_DESC_MAX . ' characters or fewer.');

$thisYear = (int)poll_now()->format('Y');
if (!preg_match('/^\d{4}$/', $yearRaw) || (int)$yearRaw < CTR_YEAR_MIN || (int)$yearRaw > $thisYear) {
    $err('Please enter the year your business started, as four digits (for example 2008).');
}
$year = (int)$yearRaw;

if (!in_array($licensedRaw, ['yes', 'no'], true)) $err('Please tell us whether you are licensed and insured (yes or no). This is self-reported.');
$licensed = $licensedRaw === 'yes' ? 1 : 0;

if ($email === '' || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) $err('Please enter a valid email address. It stays private and is never shown.');

$phone = '';
if ($phoneRaw !== '') {
    $phone = (string)(nb_normalize_phone($phoneRaw) ?? '');
    if ($phone === '') $err('Please enter a 10-digit phone number, or leave it blank.');
}
[$site, $siteErr] = ctr_validate_site($siteRaw);
if ($siteErr !== null) $err($siteErr);
// A review link that is not on Yelp / Google is never stored or shown; the listing is held for Paul instead.
$badLinks = [];
[$yelp, $yelpErr] = ctr_validate_yelp($yelpRaw);
if ($yelpErr !== null) { $badLinks[] = 'Yelp: ' . mb_substr($yelpRaw, 0, 100); $yelp = ''; }
[$google, $googleErr] = ctr_validate_google($googleRaw);
if ($googleErr !== null) { $badLinks[] = 'Google: ' . mb_substr($googleRaw, 0, 100); $google = ''; }
[$bbbSubmitted, $bbbErr] = ctr_validate_bbb($bbbRaw);
if ($bbbErr !== null) { $badLinks[] = 'BBB: ' . mb_substr($bbbRaw, 0, 100); $bbbSubmitted = ''; }
$show = in_array($showRaw, ['1', 'yes', 'on', 'true'], true) ? 1 : 0;
if ($show === 1 && $phone === '' && $site === '') {
    $show = 0; // nothing to show
}

$hadContact = nb_has_contact($desc . ' ' . $owner);
$desc = nb_strip_contacts($desc);
$ownerPublic = nb_strip_contacts($owner);
if (mb_strlen($desc) < CTR_DESC_MIN) $err('Please describe what you do without an email or phone number in the text.');
if ($ownerPublic === '') $err('Please enter a contact name that does not include an email or phone number.');

$post = [
    'business_name' => $name, 'name_key' => submit_title_key($name), 'contact_name' => $ownerPublic,
    'city' => $city, 'description' => $desc, 'website' => $site, 'phone' => $phone, 'had_contact' => $hadContact, 'bad_links' => $badLinks !== [],
];

try {
    $pdo = poll_db();
    ctr_init_schema($pdo);
    $ip = poll_client_ip();
    $ipHash = poll_hmac($ip, 'contractors');
    if (!poll_rate_limit($pdo, poll_hmac($ip, 'contractors-rate'), 5, 3600)) {
        ctr_done(false, 'error', 'You’ve sent several listings in a short time. Please wait a bit and try again.', 429);
    }
    $dup = $pdo->prepare('SELECT COUNT(*) FROM contractor_posts WHERE ip_hash = ? AND name_key = ? AND created_at >= (NOW() - INTERVAL 7 DAY)');
    $dup->execute([$ipHash, $post['name_key']]);
    if ((int)$dup->fetchColumn() > 0) {
        ctr_done(true, 'held', $heldMsg);
    }
    // Screen the text exactly as submitted (all existing screening rules unchanged)...
    $reasons = ctr_screen($pdo, $post);
    // ...then also screen the formatted text, so formatting can never let anything slip past the screen.
    $fmtName = $name;
    $fmtDesc = $desc;
    try {
        $fmtName = ctr_format_business_name($name);
        $fmtDesc = ctr_format_description($desc);
        if ($fmtName === '' || mb_strlen($fmtName) > 100) {
            $fmtName = $name;
        }
        if (mb_strlen($fmtDesc) > CTR_DESC_MAX + 1 || mb_strlen($fmtDesc) < CTR_DESC_MIN) {
            $fmtDesc = $desc;
        }
        if ($fmtName !== $name || $fmtDesc !== $desc) {
            $fmtPost = $post;
            $fmtPost['business_name'] = $fmtName;
            $fmtPost['description'] = $fmtDesc;
            $reasons = array_values(array_unique(array_merge($reasons, ctr_screen($pdo, $fmtPost))));
        }
    } catch (Throwable $e) {
        error_log('contractors formatting skipped: ' . get_class($e));
        $fmtName = $name;
        $fmtDesc = $desc;
        $reasons[] = 'screening error';
    }
    $status = $reasons ? 'held' : 'published';
    if ($badLinks) {
        $reasons[] = 'submitted ' . implode(' | ', $badLinks);
    }
    $isTest = nb_is_test($name) ? 1 : 0;
    $stmt = $pdo->prepare('INSERT INTO contractor_posts (business_name, name_key, contact_name, city, trades, description, year_established, licensed, phone, website, show_contact, email, yelp_url, google_url, bbb_submitted_url, ip_hash, status, hold_reason, is_test) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $stmt->execute([
        $fmtName, $post['name_key'], $ownerPublic, $city, implode(',', $trades), $fmtDesc, $year, $licensed,
        $phone !== '' ? $phone : null, $site !== '' ? $site : null, $show, $email,
        $yelp !== '' ? $yelp : null, $google !== '' ? $google : null, $bbbSubmitted !== '' ? $bbbSubmitted : null,
        $ipHash, $status, $reasons ? mb_substr(implode(', ', $reasons), 0, 250) : null, $isTest,
    ]);
    legal_consent_record($pdo, 'contractors', (string)$pdo->lastInsertId(), $ipHash);
    if ($status === 'published') {
        try {
            ctr_write_json($pdo);
        } catch (Throwable $e) {
            error_log('contractors.json write failed');
        }
        ctr_done(true, 'published', $postedMsg);
    }
    ctr_done(true, 'held', $heldMsg);
} catch (Throwable $e) {
    error_log('contractors failed: ' . get_class($e));
    ctr_done(false, 'error', 'Your listing could not be saved just now. Please try again shortly.', 500);
}
