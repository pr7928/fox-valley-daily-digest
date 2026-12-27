<?php
/**
 * Private "Tell us what you think" reader feedback endpoint for /history/ (added Dec. 26, 2026).
 * POST: saves one feedback note privately (table history_feedback, status "new") for Paul to review.
 * Never published anywhere. No auto-reply to the reader.
 * Delivery to Paul: the full note is e-mailed to feedback@ (authenticated SMTP from submit@, the same
 * server-side mail path as the site's submission alerts), and the standard owner alert
 * (ntfy-lib.php: submit@ e-mail + phone) announces it.
 * Spam protection matches the site's other forms: honeypot "website", too-fast "started" check,
 * same-origin check, hashed-IP rate limit (6 per hour, 5 per day).
 */
declare(strict_types=1);
@include_once __DIR__ . '/ntfy-lib.php';
require_once __DIR__ . '/poll-lib.php';

const HF_FIRST_MAX = 60;
const HF_MSG_MIN = 3;
const HF_MSG_MAX = 3000;
const HF_BURST_MAX = 6;
const HF_BURST_WINDOW = 3600;
const HF_PER_DAY = 5;
const HF_MIN_FILL_MS = 2500;
const HF_MAX_LINKS = 3;
const HF_EMAIL_TO = 'feedback@foxvalleydailydigest.com';
const HF_THANKS = 'Thank you! Your feedback was sent privately to Fox Valley Daily Digest. We read every note.';
const HF_TOWNS = ['batavia' => 'Batavia', 'geneva' => 'Geneva', 'st-charles' => 'St. Charles', 'other' => 'Other'];

function hf_done(bool $ok, string $state, string $message, int $code = 200): void {
    if ($ok && $state === 'received' && function_exists('ntfy_submission')) {
        ntfy_submission('Town History feedback', 'received', ['title_keys' => [], 'town_keys' => ['town'], 'url' => '/history/']);
    }
    poll_json(['ok' => $ok, 'state' => $state, 'message' => $message], $ok ? 200 : $code);
}

function hf_clean(string $v, int $max, bool $multiline = false): string {
    $v = strip_tags($v);
    if ($multiline) {
        $v = str_replace(["\r\n", "\r"], "\n", $v);
        $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', ' ', $v) ?? '';
        $v = preg_replace("/[ \t]+/u", ' ', $v) ?? '';
        $v = trim(preg_replace("/\n{3,}/", "\n\n", $v) ?? '');
    } else {
        $v = preg_replace('/[\x00-\x1F\x7F]/u', ' ', $v) ?? '';
        $v = trim(preg_replace('/\s+/u', ' ', $v) ?? '');
    }
    return mb_strlen($v) > $max ? mb_substr($v, 0, $max) : $v;
}

function hf_is_test(array $vals): bool {
    foreach ($vals as $v) {
        $l = mb_strtolower(ltrim((string)$v));
        if ($l === 'test' || str_starts_with($l, 'test:') || str_starts_with($l, '[test]')) return true;
    }
    return false;
}

function hf_init_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS history_feedback (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        first_name VARCHAR(60) NOT NULL DEFAULT '',
        town VARCHAR(16) NULL,
        message TEXT NOT NULL,
        quote_ok TINYINT(1) NOT NULL DEFAULT 0,
        ip_hash CHAR(64) NOT NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'new',
        is_test TINYINT(1) NOT NULL DEFAULT 0,
        emailed TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_hf_status (status, created_at),
        KEY idx_hf_ip (ip_hash, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/** Full-text private e-mail to feedback@ only, via the site's authenticated submit@ SMTP. Never throws. */
function hf_email_owner(int $id, string $first, string $town, string $msg, bool $quote): bool {
    try {
        if (!function_exists('alert_smtp_password') || !function_exists('alert_smtp_read')) return false;
        $pw = alert_smtp_password();
        if ($pw === '') return false;
        $townLabel = HF_TOWNS[$town] ?? 'Not given';
        $when = (new DateTimeImmutable('now', new DateTimeZone('America/Chicago')))->format('D, M j, Y g:i A') . ' CT';
        $subject = "\u{1F98A} Town History feedback from /history/" . ($town !== '' && isset(HF_TOWNS[$town]) ? ' (' . HF_TOWNS[$town] . ')' : '');
        $body = "New private reader feedback from the Fox Valley History page (/history/).\n\n"
            . 'First name: ' . ($first !== '' ? $first : 'Not given') . "\n"
            . 'Town: ' . $townLabel . "\n"
            . 'Okay to quote first name and town: ' . ($quote ? 'Yes' : 'No') . "\n"
            . 'Received: ' . $when . "\n"
            . 'Feedback #' . $id . "\n\n"
            . "Message:\n" . $msg . "\n\n"
            . "--\nPrivate feedback from foxvalleydailydigest.com/history/. Nothing is posted publicly.\n";
        $headers = [
            'Date: ' . date('r'),
            'From: Fox Valley Daily Digest <' . ALERT_SMTP_USER . '>',
            'To: <' . HF_EMAIL_TO . '>',
            'Subject: ' . mb_encode_mimeheader($subject, 'UTF-8', 'B'),
            'Message-ID: <history-feedback-' . bin2hex(random_bytes(8)) . '@foxvalleydailydigest.com>',
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: 8bit',
            'Auto-Submitted: auto-generated',
            'X-Auto-Response-Suppress: All',
            'X-FVDD-Alert: history-feedback',
        ];
        $raw = implode("\r\n", $headers) . "\r\n\r\n" . $body;
        $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => ALERT_SMTP_HOST]]);
        $fp = @stream_socket_client('ssl://' . ALERT_SMTP_HOST . ':' . ALERT_SMTP_PORT, $errno, $errstr, ALERT_SMTP_TIMEOUT, STREAM_CLIENT_CONNECT, $ctx);
        if ($fp === false) { error_log('history-feedback: smtp connect failed'); return false; }
        stream_set_timeout($fp, ALERT_SMTP_TIMEOUT);
        $cmd = static function ($fp, string $c) { fwrite($fp, $c . "\r\n"); return alert_smtp_read($fp); };
        $ok = false;
        try {
            if (alert_smtp_read($fp)[0] !== 220) throw new RuntimeException('greeting');
            if ($cmd($fp, 'EHLO foxvalleydailydigest.com')[0] !== 250) throw new RuntimeException('ehlo');
            if ($cmd($fp, 'AUTH LOGIN')[0] !== 334) throw new RuntimeException('auth');
            if ($cmd($fp, base64_encode(ALERT_SMTP_USER))[0] !== 334) throw new RuntimeException('auth-user');
            if ($cmd($fp, base64_encode($pw))[0] !== 235) throw new RuntimeException('auth-pass');
            if ($cmd($fp, 'MAIL FROM:<' . ALERT_SMTP_USER . '>')[0] !== 250) throw new RuntimeException('mail-from');
            if (!in_array($cmd($fp, 'RCPT TO:<' . HF_EMAIL_TO . '>')[0], [250, 251], true)) throw new RuntimeException('rcpt-to');
            if ($cmd($fp, 'DATA')[0] !== 354) throw new RuntimeException('data');
            $data = str_replace(["\r\n", "\r"], "\n", $raw);
            $data = str_replace("\n", "\r\n", $data);
            $data = preg_replace('/^\./m', '..', $data) ?? $data;
            fwrite($fp, rtrim($data, "\r\n") . "\r\n.\r\n");
            if (alert_smtp_read($fp)[0] !== 250) throw new RuntimeException('data-end');
            $ok = true;
            @$cmd($fp, 'QUIT');
        } catch (Throwable $e) {
            error_log('history-feedback: smtp send failed at ' . $e->getMessage());
        }
        fclose($fp);
        return $ok;
    } catch (Throwable $e) {
        error_log('history-feedback: email error ' . get_class($e));
        return false;
    }
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Allow: POST');
    poll_json(['ok' => false, 'state' => 'error', 'message' => 'POST required'], 405);
}
if (!poll_origin_ok()) hf_done(false, 'error', 'Invalid request.', 403);

// Honeypot and too-fast: pretend success, store nothing, send nothing.
if (trim((string)($_POST['website'] ?? $_POST['_honey'] ?? '')) !== '') hf_done(true, 'bot', HF_THANKS);
$started = (int)($_POST['started'] ?? 0);
if ($started > 0 && (time() * 1000 - $started) < HF_MIN_FILL_MS) hf_done(true, 'bot', HF_THANKS);

$first = hf_clean((string)($_POST['first_name'] ?? ''), HF_FIRST_MAX);
$town = strtolower(trim((string)($_POST['town'] ?? '')));
$msg = hf_clean((string)($_POST['message'] ?? ''), HF_MSG_MAX + 200, true);
$quote = !empty($_POST['quote_ok']) ? 1 : 0;

if ($town !== '' && !isset(HF_TOWNS[$town])) hf_done(false, 'error', 'Please choose a town from the list, or leave it blank.', 400);
if ($msg === '') hf_done(false, 'error', 'Please write your feedback before sending.', 400);
if (mb_strlen($msg) < HF_MSG_MIN) hf_done(false, 'error', 'Please write a little more so we can understand your feedback.', 400);
if (mb_strlen($msg) > HF_MSG_MAX) hf_done(false, 'error', 'Please shorten your feedback to ' . HF_MSG_MAX . ' characters or fewer.', 400);
if (preg_match_all('~https?://|www\.~i', $msg) > HF_MAX_LINKS) hf_done(false, 'error', 'Please include no more than ' . HF_MAX_LINKS . ' links in your feedback.', 400);

$isTest = hf_is_test([$first, $msg]) ? 1 : 0;
try {
    $pdo = poll_db();
    hf_init_schema($pdo);
    $ip = poll_client_ip();
    $ipHash = poll_hmac($ip, 'hf');
    if (!poll_rate_limit($pdo, poll_hmac($ip, 'hf-rate'), HF_BURST_MAX, HF_BURST_WINDOW)) {
        hf_done(false, 'error', 'Please wait a bit and try again.', 429);
    }
    $st = $pdo->prepare('SELECT COUNT(*) FROM history_feedback WHERE ip_hash = ? AND created_at >= (NOW() - INTERVAL 1 DAY)');
    $st->execute([$ipHash]);
    if ((int)$st->fetchColumn() >= HF_PER_DAY) {
        hf_done(false, 'error', 'You can send up to five notes a day. Please come back tomorrow.', 429);
    }
    $pdo->prepare('INSERT INTO history_feedback (first_name, town, message, quote_ok, ip_hash, status, is_test) VALUES (?,?,?,?,?,?,?)')
        ->execute([$first, $town !== '' ? $town : null, $msg, $quote, $ipHash, 'new', $isTest]);
    $id = (int)$pdo->lastInsertId();
} catch (Throwable $e) {
    error_log('history feedback failed: ' . $e->getMessage());
    hf_done(false, 'error', 'Your feedback could not be saved just now. Please try again shortly.', 500);
}

if (!$isTest) {
    // Deliver after the visitor has the thank-you, so a slow mail server never delays the page.
    register_shutdown_function(static function () use ($id, $first, $town, $msg, $quote): void {
        try {
            @ignore_user_abort(true);
            if (function_exists('fastcgi_finish_request')) { @fastcgi_finish_request(); }
            elseif (function_exists('litespeed_finish_request')) { @litespeed_finish_request(); }
            if (hf_email_owner($id, $first, $town, $msg, (bool)$quote)) {
                poll_db()->prepare('UPDATE history_feedback SET emailed = 1 WHERE id = ?')->execute([$id]);
            }
        } catch (Throwable $e) {
            error_log('history-feedback: delivery error ' . get_class($e));
        }
    });
}
hf_done(true, 'received', HF_THANKS);
