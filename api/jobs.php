<?php
/**
 * Public "Local Jobs" endpoint.
 * Clean listings publish on /jobs/ at once; anything that trips the
 * spam screen is held for review. No email is sent.
 */
declare(strict_types=1);
@include_once __DIR__ . '/ntfy-lib.php';
require __DIR__ . '/jobs-lib.php';
require_once __DIR__ . '/legal-consent.php';

function jobs_h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function jobs_done(bool $ok, string $state, string $message, int $code = 200): void {
    if ($ok) { if (function_exists('ntfy_submission')) { ntfy_submission('Local Job listing', $state, ['title_keys' => ['title'], 'town_keys' => ['city'], 'url' => '/jobs/']); } }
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
    $links = '<a class="btn btn--gold" href="/jobs/">' . ($ok ? 'Post another' : 'Go back to the form') . '</a>';
    if ($ok && $state === 'published') {
        $links = '<a class="btn btn--gold" href="/jobs/#board">See it on the board</a> ' . $links;
    }
    if ($ok && $state === 'reported') {
        $title = 'Thanks — we’ll take a look';
        $links = '<a class="btn btn--gold" href="/jobs/#board">Back to Local Jobs</a>';
    }
    $back = $ok ? '' : '<p class="submit-result__hint">Tip: use your browser’s Back button to keep what you typed.</p>';
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>' . jobs_h($title) . ' · Fox Valley Daily Digest</title>'
        . '<link rel="icon" href="/images/favicon.svg" type="image/svg+xml"><link rel="stylesheet" href="/css/styles.css?v=' . (int)@filemtime(dirname(__DIR__) . '/css/styles.css') . '"></head>'
        . '<body class="submit-page"><main id="main" class="section section--cream section--first"><div class="wrap submit-result">'
        . '<p class="section__kicker">Fox Valley Daily Digest</p><h1 class="today-title">' . jobs_h($title) . '</h1>'
        . '<p class="submit-result__msg">' . jobs_h($message) . '</p>' . $back
        . '<p class="submit-result__links">' . $links . ' <a href="/">Home</a></p></div></main></body></html>';
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    if (poll_wants_json()) {
        poll_json(['ok' => false, 'error' => 'POST required'], 405);
    }
    header('Location: /jobs/', true, 303);
    exit;
}
if (!poll_origin_ok()) {
    jobs_done(false, 'error', 'Invalid request.', 403);
}

$heldMsg = 'Thanks! We received your listing. It needs a quick review before it appears on the board.';

$reportId = (int)($_POST['report_id'] ?? 0);
if ($reportId > 0) {
    try {
        $pdo = poll_db();
        jobs_init_schema($pdo);
        $ip = poll_client_ip();
        if (!poll_rate_limit($pdo, poll_hmac($ip, 'jobs-report'), 8, 3600)) {
            jobs_done(false, 'error', 'You’ve sent several reports in a short time. Please wait a bit and try again.', 429);
        }
        $stmt = $pdo->prepare("UPDATE job_posts SET report_count = report_count + 1, status = 'held', hold_reason = 'reported by a reader' WHERE id = ? AND status = 'published'");
        $stmt->execute([$reportId]);
        try {
            jobs_write_json($pdo);
        } catch (Throwable $e) {
            error_log('jobs.json write failed after report');
        }
    } catch (Throwable $e) {
        error_log('jobs report failed: ' . get_class($e));
    }
    jobs_done(true, 'reported', 'Thanks. We’ll review this listing and take it down if it doesn’t belong.');
}

if (trim((string)($_POST['website'] ?? '')) !== '') {
    jobs_done(true, 'held', $heldMsg);
}
if (!legal_consent_accepted()) {
    jobs_done(false, 'error', LEGAL_AGREE_ERROR, 400);
}

$employer = submit_clean((string)($_POST['employer'] ?? ''), 200);
$title = submit_clean((string)($_POST['title'] ?? ''), 200);
$city = strtolower(trim((string)($_POST['city'] ?? '')));
$jobType = strtolower(trim((string)($_POST['job_type'] ?? '')));
$pay = submit_clean((string)($_POST['pay'] ?? ''), 80);
$highlight = submit_clean((string)($_POST['highlight'] ?? ''), 400);
$applyKind = strtolower(trim((string)($_POST['apply_kind'] ?? '')));
$link = trim((string)($_POST['apply_link'] ?? ''));
$address = submit_clean((string)($_POST['apply_address'] ?? ''), 200);
$email = trim((string)($_POST['email'] ?? ''));

$err = function (string $m): void { jobs_done(false, 'error', $m, 400); };
if ($employer === '' || mb_strlen($employer) > 100) $err('Please enter the employer name (100 characters or fewer).');
if (mb_strlen($title) < 3 || mb_strlen($title) > 120) $err('Please enter a job title between 3 and 120 characters.');
if (!isset(JOBS_CITIES[$city])) $err('Please choose Batavia, Geneva, or St. Charles.');
if (!isset(JOBS_TYPES[$jobType])) $err('Please choose a job type.');
if (mb_strlen($pay) > 60) $err('Please keep the pay range under 60 characters.');
if ($highlight === '' || mb_strlen($highlight) > JOBS_HIGHLIGHT_MAX) $err('Please enter a short highlight of 160 characters or fewer (about two lines).');
if (!isset(JOBS_APPLY[$applyKind])) $err('Please choose how to apply: online, or in person.');
if ($email === '' || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) $err('Please enter a valid email address. It stays private.');

if ($applyKind === 'link') {
    if ($link === '') $err('Please enter an apply link, or choose “Apply in person” and add a business address.');
    if (!preg_match('~^https?://~i', $link)) {
        $link = 'https://' . $link;
    }
    $scheme = strtolower((string)parse_url($link, PHP_URL_SCHEME));
    $host = (string)parse_url($link, PHP_URL_HOST);
    if (strlen($link) > 400 || !filter_var($link, FILTER_VALIDATE_URL) || !in_array($scheme, ['http', 'https'], true) || !str_contains($host, '.')) {
        $err('That apply link does not look like a web address. Try again, or choose “Apply in person”.');
    }
    $address = '';
} else {
    $link = '';
    if ($address === '' || mb_strlen($address) > 150) $err('Please enter the business address where people can apply in person (150 characters or fewer).');
}

$publicBlob = $employer . ' ' . $title . ' ' . $highlight . ' ' . $pay . ' ' . $address;
$hadContact = jobs_has_contact($publicBlob);
$employer = jobs_strip_contacts($employer);
$title = jobs_strip_contacts($title);
$highlight = jobs_strip_contacts($highlight);
$pay = jobs_strip_contacts($pay);
$address = jobs_strip_contacts($address);
if ($employer === '') $err('Please enter an employer name that does not include an email or phone number.');
if (mb_strlen($title) < 3) $err('Please enter a job title that does not include an email or phone number.');
if ($highlight === '') $err('Please enter a short highlight that does not include an email or phone number.');
if ($applyKind === 'in-person' && $address === '') $err('Please enter a business address that does not include an email or phone number.');

$post = [
    'employer' => $employer, 'title' => $title, 'title_key' => submit_title_key($title),
    'city' => $city, 'job_type' => $jobType, 'pay' => $pay, 'highlight' => $highlight,
    'apply_kind' => $applyKind, 'apply_link' => $link, 'apply_address' => $address,
    'had_contact' => $hadContact,
];

try {
    $pdo = poll_db();
    jobs_init_schema($pdo);
    $ip = poll_client_ip();
    $ipHash = poll_hmac($ip, 'jobs');
    if (!poll_rate_limit($pdo, poll_hmac($ip, 'jobs-rate'), 5, 3600)) {
        jobs_done(false, 'error', 'You’ve sent several listings in a short time. Please wait a bit and try again.', 429);
    }
    $dup = $pdo->prepare('SELECT status FROM job_posts WHERE ip_hash = ? AND title_key = ? AND created_at >= (NOW() - INTERVAL 7 DAY) LIMIT 1');
    $dup->execute([$ipHash, $post['title_key']]);
    $prev = $dup->fetchColumn();
    if ($prev !== false) {
        if ($prev === 'published') {
            jobs_done(true, 'published', 'Thanks! This opening is already on the Local Jobs board.');
        }
        jobs_done(true, 'held', $heldMsg);
    }
    $now = poll_now();
    $reasons = jobs_screen($pdo, $post, $now);
    $status = $reasons ? 'held' : 'published';
    $stmt = $pdo->prepare('INSERT INTO job_posts (employer, title, title_key, city, job_type, pay, highlight, apply_kind, apply_link, apply_address, email, ip_hash, status, hold_reason) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $stmt->execute([
        $employer, $title, $post['title_key'], $city, $jobType,
        $pay !== '' ? $pay : null, $highlight, $applyKind,
        $link !== '' ? $link : null, $address !== '' ? $address : null,
        $email, $ipHash, $status, $reasons ? mb_substr(implode(', ', $reasons), 0, 250) : null,
    ]);
    legal_consent_record($pdo, 'jobs', (string)$pdo->lastInsertId(), $ipHash);
    if ($status === 'published') {
        try {
            jobs_write_json($pdo);
        } catch (Throwable $e) {
            error_log('jobs.json write failed');
        }
        jobs_done(true, 'published', 'Thanks! Your job highlight is now on the Local Jobs board.');
    }
    jobs_done(true, 'held', $heldMsg);
} catch (Throwable $e) {
    error_log('jobs failed: ' . get_class($e));
    jobs_done(false, 'error', 'Your listing could not be saved just now. Please try again shortly.', 500);
}
