<?php
/**
 * Nominate a Business endpoint (/spotlight/#nominate).
 * POST action=nominate   saves a nomination as status "new" for review.
 * Honeypot, too-fast check, burst and daily rate limits. Sends no email.
 * Nothing is public: there is no GET listing.
 */
declare(strict_types=1);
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
    header('Location: /spotlight/#nominate', true, 303);
    exit;
}
if (!poll_origin_ok()) {
    spl_done(false, 'Invalid request.', 403);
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
foreach ([$name, $why, $person] as $field) {
    if (preg_match('/tri[\s\-]*cities[\s\-]*central|tricitiescentral/i', $field)) {
        spl_done(false, 'Please check your nomination and try again.', 400);
    }
}

$isTest = spl_is_test($name, $why, $person) ? 1 : 0;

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
    legal_consent_record($pdo, 'spotlight', (string)$pdo->lastInsertId(), $ipHash);
} catch (Throwable $e) {
    error_log('spotlight nominate failed: ' . $e->getMessage());
    spl_done(false, 'Your nomination could not be saved just now. Please try again shortly.', 500);
}

spl_done(true, SPL_THANKS);
