<?php
/**
 * Public Quote of the Day endpoint (/motivation/).
 * GET  ?day=YYYY-MM-DD   quote + published posts for that day (and archive on today)
 * POST action=post       share an interpretation (publishes at once when clean)
 * POST action=report     report a post (hidden after 3 unique reports)
 * Sends no email.
 */
declare(strict_types=1);
@include_once __DIR__ . '/ntfy-lib.php';
require_once __DIR__ . '/motivation-lib.php';
require_once __DIR__ . '/legal-consent.php';

function mot_h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function mot_done(bool $ok, string $state, string $message, int $code = 200, array $extra = []): void {
    if ($ok) { if (function_exists('ntfy_submission')) { ntfy_submission('Motivation note', $state, ['title_keys' => ['body'], 'town_keys' => ['town'], 'url' => '/motivation/']); } }
    if (poll_wants_json()) {
        poll_json(['ok' => $ok, 'state' => $state, 'message' => $message] + $extra, $ok ? 200 : $code);
    }
    http_response_code($ok ? 200 : $code);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    $title = $ok
        ? ($state === 'published' ? 'Posted, Thank You!' : ($state === 'held' ? 'Received, Thank You!' : 'Thank You'))
        : 'Please Check Your Note';
    $back = $ok ? '' : '<p class="submit-result__hint">Tip: use your browser’s Back button to keep what you typed.</p>';
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>' . mot_h($title) . ' · Fox Valley Daily Digest</title>'
        . '<link rel="icon" href="/images/favicon.svg" type="image/svg+xml">'
        . '<link rel="stylesheet" href="/css/styles.css"></head>'
        . '<body class="submit-page"><main id="main" class="section section--cream section--first"><div class="wrap submit-result">'
        . '<p class="section__kicker">Quote of the Day</p><h1 class="today-title">' . mot_h($title) . '</h1>'
        . '<p class="submit-result__msg">' . mot_h($message) . '</p>' . $back
        . '<p class="submit-result__links"><a class="btn btn--gold" href="/motivation/">Back to Quote of the Day</a> <a href="/">Home</a></p>'
        . '</div></main></body></html>';
    exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

/* ---------- GET: quote + posts for a day ---------- */
if ($method === 'GET') {
    $today = mot_today();
    $requested = mot_day_string((string)($_GET['day'] ?? ''));
    $day = mot_clamp_published_day($requested, $today);
    try {
        $pdo = poll_db();
        mot_init_schema($pdo);
        $assign = ($day === $today);
        $quote = mot_quote_for($pdo, $day, $assign);
        $posts = mot_live_posts($pdo, $day);
        $published = mot_published_day_list($today);
        $out = [
            'ok' => true,
            'day' => $day,
            'today' => mot_today(),
            'quote' => $quote,
            'posts' => $posts,
            'published_days' => $published,
            'first_day' => $published[0] ?? $today,
            'prev_day' => mot_adjacent_published($day, -1, $today),
            'next_day' => mot_adjacent_published($day, 1, $today),
        ];
        if ($day === mot_today() || isset($_GET['archive'])) {
            $out['archive'] = mot_archive($pdo, mot_today(), 30);
        }
        poll_json($out);
    } catch (Throwable $e) {
        error_log('motivation get failed: ' . $e->getMessage());
        poll_json(['ok' => false, 'error' => 'Could not load this day just now.'], 500);
    }
}

if ($method !== 'POST') {
    header('Location: /motivation/', true, 303);
    exit;
}
if (!poll_origin_ok()) {
    mot_done(false, 'error', 'Invalid request.', 403);
}

$action = strtolower(trim((string)($_POST['action'] ?? 'post')));

/* ---------- report ---------- */
if ($action === 'report') {
    $id = (int)($_POST['id'] ?? $_POST['report_id'] ?? 0);
    if ($id <= 0) {
        mot_done(false, 'error', 'That note could not be found.', 400);
    }
    try {
        $pdo = poll_db();
        mot_init_schema($pdo);
        $ipHash = poll_hmac(poll_client_ip(), 'mot-report');
        if (!poll_rate_limit($pdo, $ipHash, 8, 3600)) {
            mot_done(false, 'error', 'You’ve sent several reports in a short time. Please wait a bit and try again.', 429);
        }
        $st = $pdo->prepare("SELECT id, report_count, status FROM motivation_posts WHERE id = ?");
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row || ($row['status'] ?? '') !== 'published') {
            mot_done(true, 'reported', 'Thanks. We’ll review this note and take it down if it doesn’t belong.');
        }
        try {
            $pdo->prepare('INSERT INTO motivation_reports (post_id, ip_hash) VALUES (?, ?)')->execute([$id, $ipHash]);
        } catch (PDOException $e) {
            // Duplicate report from the same IP: count it as already received.
            mot_done(true, 'reported', 'Thanks. We’ll review this note and take it down if it doesn’t belong.');
        }
        $pdo->prepare('UPDATE motivation_posts SET report_count = report_count + 1 WHERE id = ?')->execute([$id]);
        $count = (int)$row['report_count'] + 1;
        $hidden = false;
        if ($count >= MOT_REPORTS_TO_HIDE) {
            $pdo->prepare("UPDATE motivation_posts SET status = 'hidden', hold_reason = 'reported by readers' WHERE id = ? AND status = 'published'")
                ->execute([$id]);
            $hidden = true;
        }
    } catch (Throwable $e) {
        error_log('motivation report failed: ' . $e->getMessage());
    }
    $extra = ['id' => $id, 'hidden' => $hidden ?? false];
    mot_done(true, 'reported', 'Thanks. We’ll review this note and take it down if it doesn’t belong.', 200, $extra);
}

/* ---------- new interpretation ---------- */
$heldMsg = 'Thanks. We received your note. It needs a quick review before it appears on the page.';
if (trim((string)($_POST['website'] ?? '')) !== '') {
    mot_done(true, 'held', $heldMsg);
}
$started = (int)($_POST['started'] ?? 0);
if ($started > 0 && (time() * 1000 - $started) < 3000) {
    mot_done(true, 'held', $heldMsg);
}
if (!legal_consent_accepted()) {
    mot_done(false, 'error', LEGAL_AGREE_ERROR, 400);
}

$day = mot_day_string((string)($_POST['day'] ?? ''));
// Readers can comment on today or a past day that's on the page, but
// we cap the window to about a year back so the form can't be used as a dump.
// Future days are never accepted — tomorrow's message stays unpublished.
$today = mot_today();
$todayDt = new DateTimeImmutable($today, new DateTimeZone(MOT_TZ));
$dayDt = new DateTimeImmutable($day, new DateTimeZone(MOT_TZ));
$diff = (int)$todayDt->diff($dayDt)->format('%r%a');
$published = mot_published_day_list($today);
if ($diff < -400 || $diff > 0 || !in_array($day, $published, true)) {
    mot_done(false, 'error', 'Please choose a day that is on the Quote of the Day page.', 400);
}

$town = strtolower(trim((string)($_POST['town'] ?? '')));
$name = submit_clean((string)($_POST['display_name'] ?? ''), MOT_NAME_MAX + 10);
$body = submit_clean((string)($_POST['body'] ?? ''), MOT_BODY_MAX + 50);

if (!isset(MOT_CITIES[$town])) {
    mot_done(false, 'error', 'Please choose a town: Batavia, Geneva, St. Charles, or Other.', 400);
}
if (mb_strlen($name) < 1) {
    mot_done(false, 'error', 'Please enter a first name or display name.', 400);
}
if (mb_strlen($name) > MOT_NAME_MAX) {
    mot_done(false, 'error', 'Please keep your name under 80 characters.', 400);
}
$len = mb_strlen($body);
if ($len < MOT_BODY_MIN || $len > MOT_BODY_MAX) {
    mot_done(false, 'error', 'Please write a response of 10 to 500 characters.', 400);
}
if (mot_has_url($name . ' ' . $body)) {
    mot_done(false, 'error', 'Please leave links out of your note. A short reflection is enough.', 400);
}

try {
    $pdo = poll_db();
    mot_init_schema($pdo);
    $ipHash = poll_hmac(poll_client_ip(), 'mot-post');
    if (!mot_rate_ok($pdo, $ipHash)) {
        mot_done(false, 'error', 'You can share up to three notes a day. Please come back tomorrow.', 429);
    }
    if (!poll_rate_limit($pdo, poll_hmac(poll_client_ip(), 'mot-post-burst'), 6, 600)) {
        mot_done(false, 'error', 'Please wait a bit and try again.', 429);
    }
    [$status, $reason] = mot_screen($pdo, $name, $body, $ipHash, $day);
    $st = $pdo->prepare('INSERT INTO motivation_posts (day, display_name, town, body, ip_hash, status, hold_reason) VALUES (?,?,?,?,?,?,?)');
    $st->execute([$day, $name, $town, $body, $ipHash, $status, $reason]);
    $id = (int)$pdo->lastInsertId();
    legal_consent_record($pdo, 'motivation', (string)$id, $ipHash);
    $row = [
        'id' => $id, 'day' => $day, 'display_name' => $name, 'town' => $town,
        'body' => $body, 'created_at' => poll_now()->format('Y-m-d H:i:s'), 'status' => $status,
    ];
} catch (Throwable $e) {
    error_log('motivation post failed: ' . $e->getMessage());
    mot_done(false, 'error', 'Your note could not be saved just now. Please try again shortly.', 500);
}

if ($status === 'published') {
    mot_done(true, 'published', 'Thanks. Your note is on the page for your neighbors to read.', 200, ['post' => mot_public_post($row)]);
}
mot_done(true, 'held', $heldMsg, 200, ['post' => null]);
