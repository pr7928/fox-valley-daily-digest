<?php
/**
 * Public Ask the Digest form endpoint.
 * Stores new questions only. Nothing is published from here, and no email is sent.
 */
declare(strict_types=1);
require __DIR__ . '/poll-lib.php';

const ASK_MAX_LEN = 300;
const ASK_CITIES = ['batavia' => 'Batavia', 'geneva' => 'Geneva', 'st-charles' => 'St. Charles'];

function ask_done(bool $ok, string $message, int $code = 200): void {
    if (poll_wants_json()) {
        poll_json(['ok' => $ok, 'message' => $message], $ok ? 200 : $code);
    }
    $to = '/ask/?asked=1';
    $ref = (string)($_SERVER['HTTP_REFERER'] ?? '');
    if ($ref !== '' && poll_origin_ok()) {
        $parts = parse_url($ref);
        $path = $parts['path'] ?? '/ask/';
        $to = $path . (str_contains($path, '?') ? '&' : '?') . 'asked=1';
    }
    if (!$ok) {
        $to = '/ask/?asked=0';
    }
    header('Location: ' . $to, true, 303);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    if (poll_wants_json()) {
        poll_json(['ok' => false, 'error' => 'POST required'], 405);
    }
    header('Location: /ask/', true, 303);
    exit;
}

if (!poll_origin_ok()) {
    ask_done(false, 'Invalid request.', 403);
}

// Honeypot: pretend success, store nothing.
$honey = trim((string)($_POST['website'] ?? $_POST['_honey'] ?? ''));
if ($honey !== '') {
    ask_done(true, 'Thanks. We review questions and publish answers on the Ask the Digest page — nothing is posted automatically.');
}

$question = trim(preg_replace('/\s+/u', ' ', (string)($_POST['question'] ?? '')) ?? '');
$question = strip_tags($question);
$city = strtolower(trim((string)($_POST['city'] ?? '')));
$name = trim(strip_tags((string)($_POST['name'] ?? '')));
$email = trim((string)($_POST['email'] ?? ''));

if ($question === '' || mb_strlen($question) > ASK_MAX_LEN) {
    ask_done(false, 'Please enter a question of 300 characters or fewer.', 400);
}
if (!isset(ASK_CITIES[$city])) {
    ask_done(false, 'Please choose Batavia, Geneva, or St. Charles.', 400);
}
if (mb_strlen($name) > 80) {
    $name = mb_substr($name, 0, 80);
}
if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    ask_done(false, 'That email address does not look valid. Leave it blank, or try again.', 400);
}
if (strlen($email) > 254) {
    ask_done(false, 'That email address is too long.', 400);
}

$thanks = 'Thanks. We review questions and publish answers on the Ask the Digest page — nothing is posted automatically.';

try {
    $pdo = poll_db();
    $ipHash = poll_hmac(poll_client_ip(), 'ask');
    if (!poll_rate_limit($pdo, poll_hmac(poll_client_ip(), 'ask-rate'), 3, 600)) {
        ask_done(false, 'Please wait a few minutes before sending another question.', 429);
    }
    $dup = $pdo->prepare('SELECT id FROM ask_questions WHERE ip_hash = ? AND question = ? AND created_at >= (NOW() - INTERVAL 1 DAY) LIMIT 1');
    $dup->execute([$ipHash, $question]);
    if ($dup->fetchColumn()) {
        ask_done(true, $thanks);
    }
    $stmt = $pdo->prepare('INSERT INTO ask_questions (question, city, display_name, email, ip_hash, status) VALUES (?, ?, ?, ?, ?, ?)');
    $stmt->execute([
        $question,
        $city,
        $name !== '' ? $name : null,
        $email !== '' ? $email : null,
        $ipHash,
        'new',
    ]);
    ask_done(true, $thanks);
} catch (Throwable $e) {
    error_log('ask submit failed');
    ask_done(false, 'Your question could not be saved just now. Please try again shortly.', 500);
}
