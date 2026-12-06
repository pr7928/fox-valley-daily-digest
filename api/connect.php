<?php
/**
 * Public "Let's Connect" endpoint.
 * Clean listings publish on /connect/ at once; anything that trips the
 * spam screen is held for review. No email is sent.
 * An optional flyer (JPEG, PNG, WebP, HEIC or PDF, up to 10 MB) is stored privately and checked on the box
 * before it appears (see connect-lib.php); the listing itself does not wait for it.
 */
declare(strict_types=1);
@include_once __DIR__ . '/ntfy-lib.php';
require __DIR__ . '/connect-lib.php';
require_once __DIR__ . '/legal-consent.php';

function connect_h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Finish the request: JSON for the enhanced form, a small HTML page for no-JS posts. */
function connect_done(bool $ok, string $state, string $message, int $code = 200): void {
    if ($ok) { if (function_exists('ntfy_submission')) { ntfy_submission('Let’s Connect post', $state, ['title_keys' => ['title'], 'town_keys' => ['city'], 'url' => '/connect/']); } }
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
    $links = '<a class="btn btn--gold" href="/connect/">' . ($ok ? 'Post another' : 'Go back to the form') . '</a>';
    if ($ok && $state === 'published') {
        $links = '<a class="btn btn--gold" href="/connect/#board">See it on the board</a> ' . $links;
    }
    if ($ok && $state === 'reported') {
        $title = 'Thanks — we’ll take a look';
        $links = '<a class="btn btn--gold" href="/connect/#board">Back to Let’s Connect</a>';
    }
    $back = $ok ? '' : '<p class="submit-result__hint">Tip: use your browser’s Back button to keep what you typed.</p>';
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>' . connect_h($title) . ' · Fox Valley Daily Digest</title>'
        . '<link rel="icon" href="/images/favicon.svg" type="image/svg+xml"><link rel="stylesheet" href="/css/styles.css?v=' . (int)@filemtime(dirname(__DIR__) . '/css/styles.css') . '"></head>'
        . '<body class="submit-page"><main id="main" class="section section--cream section--first"><div class="wrap submit-result">'
        . '<p class="section__kicker">Fox Valley Daily Digest</p><h1 class="today-title">' . connect_h($title) . '</h1>'
        . '<p class="submit-result__msg">' . connect_h($message) . '</p>' . $back
        . '<p class="submit-result__links">' . $links . ' <a href="/">Home</a></p></div></main></body></html>';
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    if (poll_wants_json()) {
        poll_json(['ok' => false, 'error' => 'POST required'], 405);
    }
    header('Location: /connect/', true, 303);
    exit;
}
if (!poll_origin_ok()) {
    connect_done(false, 'error', 'Invalid request.', 403);
}

// A body larger than post_max_size arrives with empty $_POST/$_FILES; say so instead of a confusing form error.
$bodyLen = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($bodyLen > CONNECT_FLYER_MAX_BYTES + 262144 || ($bodyLen > 0 && empty($_POST) && empty($_FILES))) {
    connect_done(false, 'error', 'That flyer is too large. Please send one under 10 MB, or post without a flyer.', 413);
}

$heldMsg = 'Thanks! We received your listing. It needs a quick review before it appears on the board.';

// Report a listing (public). Always thank the reporter; never reveal whether it existed.
$reportId = (int)($_POST['report_id'] ?? 0);
if ($reportId > 0) {
    try {
        $pdo = poll_db();
        connect_init_schema($pdo);
        $ip = poll_client_ip();
        if (!poll_rate_limit($pdo, poll_hmac($ip, 'connect-report'), 8, 3600)) {
            connect_done(false, 'error', 'You’ve sent several reports in a short time. Please wait a bit and try again.', 429);
        }
        $stmt = $pdo->prepare("UPDATE connect_posts SET report_count = report_count + 1, status = 'held', hold_reason = 'reported by a reader' WHERE id = ? AND status = 'published'");
        $stmt->execute([$reportId]);
        if ($stmt->rowCount() > 0) {
            try {
                connect_flyer_sync($pdo, $reportId, 'held'); // a reported listing's flyer comes down with it
            } catch (Throwable $e) {
                error_log('connect flyer unpublish failed after report');
            }
        }
        try {
            connect_write_json($pdo);
        } catch (Throwable $e) {
            error_log('connect.json write failed after report');
        }
    } catch (Throwable $e) {
        error_log('connect report failed: ' . get_class($e));
    }
    connect_done(true, 'reported', 'Thanks. We’ll review this listing and take it down if it doesn’t belong.');
}

// Honeypot: pretend success, store nothing.
if (trim((string)($_POST['website'] ?? '')) !== '') {
    connect_done(true, 'held', $heldMsg);
}
if (!legal_consent_accepted()) {
    connect_done(false, 'error', LEGAL_AGREE_ERROR, 400);
}
if (!connect_terms_accepted()) {
    connect_done(false, 'error', CN_TERMS_AGREE_ERROR, 400);
}

$title = submit_clean((string)($_POST['title'] ?? ''), 200);
$category = strtolower(trim((string)($_POST['category'] ?? '')));
$city = strtolower(trim((string)($_POST['city'] ?? '')));
$place = submit_clean((string)($_POST['place'] ?? ''), 200);
$whenKind = strtolower(trim((string)($_POST['when_kind'] ?? '')));
$rawWhen = trim((string)($_POST['starts'] ?? ''));
$whenNote = submit_clean((string)($_POST['when_note'] ?? ''), 200);
$groupSize = strtolower(trim((string)($_POST['group_size'] ?? '')));
$desc = submit_clean((string)($_POST['description'] ?? ''), 2000);
$organizer = submit_clean((string)($_POST['organizer'] ?? ''), 200);
$link = trim((string)($_POST['join_link'] ?? ''));
$email = trim((string)($_POST['email'] ?? ''));

$err = function (string $m): void { connect_done(false, 'error', $m, 400); };
if (mb_strlen($title) < 4 || mb_strlen($title) > 120) $err('Please enter a title between 4 and 120 characters.');
if (!isset(CONNECT_CATEGORIES[$category])) $err('Please choose a category.');
if (!isset(CONNECT_CITIES[$city])) $err('Please choose a town.');
if ($place === '' || mb_strlen($place) > 150) $err('Please enter a public meeting place (150 characters or fewer).');
if (!isset(CONNECT_WHEN[$whenKind])) $err('Please choose when this get-together happens.');
if (!isset(CONNECT_SIZES[$groupSize])) $err('Please choose a group size.');
if ($desc === '' || mb_strlen($desc) > CONNECT_DESC_MAX) $err('Please enter a short description of 400 characters or fewer.');
if ($organizer === '' || mb_strlen($organizer) > 80) $err('Please enter a first name or nickname to show on the listing.');
if ($email === '' || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) $err('Please enter a valid email address. It stays private.');
if (mb_strlen($whenNote) > 150) $err('Please keep the schedule note under 150 characters.');

$startsAt = null;
if ($whenKind === 'datetime') {
    if ($rawWhen === '') $err('Please enter the date and time of this get-together.');
    $tz = new DateTimeZone(POLL_TZ);
    $startsAt = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $rawWhen, $tz)
        ?: DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', $rawWhen, $tz)
        ?: DateTimeImmutable::createFromFormat('!Y-m-d', $rawWhen, $tz);
    if (!$startsAt) $err('Please enter the date and time like 2026-12-12 7:00 PM.');
} else {
    $startsAt = null;
}

if ($link !== '') {
    if (!preg_match('~^https?://~i', $link)) {
        $link = 'https://' . $link;
    }
    $scheme = strtolower((string)parse_url($link, PHP_URL_SCHEME));
    $host = (string)parse_url($link, PHP_URL_HOST);
    if (strlen($link) > 400 || !filter_var($link, FILTER_VALIDATE_URL) || !in_array($scheme, ['http', 'https'], true) || !str_contains($host, '.')) {
        $err('That join link does not look like a web address. Leave it blank, or try again.');
    }
}

$publicBlob = $title . ' ' . $place . ' ' . $desc . ' ' . $organizer . ' ' . $whenNote;
$hadContact = connect_has_contact($publicBlob);
$title = connect_strip_contacts($title);
$place = connect_strip_contacts($place);
$desc = connect_strip_contacts($desc);
$organizer = connect_strip_contacts($organizer);
$whenNote = connect_strip_contacts($whenNote);
if (mb_strlen($title) < 4) $err('Please enter a title that does not include an email or phone number.');
if ($place === '') $err('Please enter a public meeting place that does not include an email or phone number.');
if ($desc === '') $err('Please enter a short description that does not include an email or phone number.');
if ($organizer === '') $err('Please enter a first name or nickname, not an email or phone number.');

$prep = null;
$incoming = connect_incoming_flyer();
if ($incoming) {
    $e = (int)$incoming['error'];
    if ($e === UPLOAD_ERR_INI_SIZE || $e === UPLOAD_ERR_FORM_SIZE || $incoming['size'] > CONNECT_FLYER_MAX_BYTES) {
        connect_done(false, 'error', 'That flyer is too large. Please send one under 10 MB, or post without a flyer.', 413);
    }
    if ($e !== UPLOAD_ERR_OK || !is_uploaded_file($incoming['tmp_name'])) {
        $err('The flyer could not be uploaded. Please try again, or post without a flyer.');
    }
    try {
        $prep = connect_flyer_prepare($incoming['tmp_name'], $incoming['size']);
    } catch (Throwable $ex) {
        $m = $ex->getMessage();
        if ($m === 'flyer too large') connect_done(false, 'error', 'That flyer is too large. Please send one under 10 MB, or post without a flyer.', 413);
        if ($m === 'flyer type not allowed') connect_done(false, 'error', 'That file is not a flyer we can use. Please send a JPEG, PNG, WebP, HEIC or PDF, or save your flyer as a JPG or PNG.', 415);
        if ($m === 'flyer too small') $err('That flyer is too small to read. Please use an image at least ' . CONNECT_FLYER_MIN_EDGE . ' pixels on the long side.');
        $err('We couldn’t read that flyer. Please save it as a JPG or PNG and try again, or post without a flyer.');
    }
    // Any early exit (rate limit, duplicate, error) must not leave re-encoded temp files behind.
    register_shutdown_function(static function () use (&$prep): void {
        if ($prep) connect_flyer_discard($prep);
    });
}

$post = [
    'title' => $title, 'title_key' => submit_title_key($title), 'category' => $category, 'city' => $city,
    'place' => $place, 'when_kind' => $whenKind, 'starts_at' => $startsAt, 'when_note' => $whenNote,
    'group_size' => $groupSize, 'description' => $desc, 'organizer' => $organizer,
    'join_link' => $link, 'had_contact' => $hadContact,
];

try {
    $pdo = poll_db();
    connect_init_schema($pdo);
    $ip = poll_client_ip();
    $ipHash = poll_hmac($ip, 'connect');
    if (!poll_rate_limit($pdo, poll_hmac($ip, 'connect-rate'), 5, 3600)) {
        connect_done(false, 'error', 'You’ve sent several listings in a short time. Please wait a bit and try again.', 429);
    }
    $dup = $pdo->prepare('SELECT status FROM connect_posts WHERE ip_hash = ? AND title_key = ? AND created_at >= (NOW() - INTERVAL 7 DAY) LIMIT 1');
    $dup->execute([$ipHash, $post['title_key']]);
    $prev = $dup->fetchColumn();
    if ($prev !== false) {
        if ($prep) connect_flyer_discard($prep);
        if ($prev === 'published') {
            connect_done(true, 'published', 'Thanks! This one is already on the Let’s Connect board.');
        }
        connect_done(true, 'held', $heldMsg);
    }
    $now = poll_now();
    $reasons = connect_screen($pdo, $post, $now);
    $status = $reasons ? 'held' : 'published';
    $stmt = $pdo->prepare('INSERT INTO connect_posts (title, title_key, category, city, place, when_kind, starts_at, when_note, group_size, description, organizer, join_link, email, ip_hash, status, hold_reason) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $stmt->execute([
        $title, $post['title_key'], $category, $city, $place, $whenKind,
        $startsAt ? $startsAt->format('Y-m-d H:i:s') : null,
        $whenNote !== '' ? $whenNote : null,
        $groupSize, $desc, $organizer, $link !== '' ? $link : null,
        $email, $ipHash, $status, $reasons ? mb_substr(implode(', ', $reasons), 0, 250) : null,
    ]);
    $newId = (int)$pdo->lastInsertId();
    legal_consent_record($pdo, 'connect', (string)$newId, $ipHash);
    connect_record_terms($pdo, $newId, $ipHash);
    $flyerOk = false;
    if ($prep) {
        try {
            connect_flyer_store($pdo, $newId, $prep);
            $flyerOk = true;
        } catch (Throwable $ex) {
            error_log('connect flyer store failed: ' . get_class($ex));
            connect_flyer_discard($prep);
        }
    }
    $flyerNote = $prep ? ($flyerOk ? ' Your flyer appears after a quick automatic check, usually within 15 minutes.' : ' We couldn’t save your flyer, so it was left off. You can post it again later.') : '';
    if ($status === 'published') {
        try {
            connect_write_json($pdo);
        } catch (Throwable $e) {
            error_log('connect.json write failed');
        }
        connect_done(true, 'published', 'Thanks! Your get-together is now on the Let’s Connect board.' . $flyerNote);
    }
    connect_done(true, 'held', $heldMsg . ($prep && $flyerOk ? ' Your flyer is checked at the same time.' : $flyerNote));
} catch (Throwable $e) {
    error_log('connect failed: ' . get_class($e));
    connect_done(false, 'error', 'Your listing could not be saved just now. Please try again shortly.', 500);
}
