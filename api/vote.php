<?php
declare(strict_types=1);
require __DIR__ . '/poll-lib.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    if (poll_wants_json()) {
        poll_json(['ok' => false, 'error' => 'POST required'], 405);
    }
    header('Location: /polls/', true, 303);
    exit;
}

if (!poll_origin_ok()) {
    if (poll_wants_json()) {
        poll_json(['ok' => false, 'error' => 'Invalid request'], 403);
    }
    header('Location: /polls/', true, 303);
    exit;
}

$pollId = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($_POST['poll'] ?? '')) ?? '';
$choice = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($_POST['choice'] ?? '')) ?? '';

function vote_done(bool $ok, string $pollId, string $choice, string $message, int $code = 200): void {
    if (poll_wants_json()) {
        poll_json(['ok' => $ok, 'poll' => $pollId, 'choice' => $choice, 'message' => $message], $ok ? 200 : $code);
    }
    $to = '/polls/?voted=1';
    $ref = (string)($_SERVER['HTTP_REFERER'] ?? '');
    if ($ref !== '' && poll_origin_ok()) {
        $parts = parse_url($ref);
        $path = $parts['path'] ?? '/polls/';
        $to = $path . (str_contains($path, '?') ? '&' : '?') . 'voted=1';
    }
    header('Location: ' . $to, true, 303);
    exit;
}

if ($pollId === '' || $choice === '') {
    vote_done(false, $pollId, $choice, 'Missing poll or choice.', 400);
}

$poll = poll_by_id($pollId);
if (!$poll || !poll_valid_choice($poll, $choice)) {
    vote_done(false, $pollId, $choice, 'Unknown poll or choice.', 400);
}

$status = poll_window_status($poll);
if ($status === 'teaser') {
    vote_done(false, $pollId, $choice, 'This poll is not open yet.', 403);
}
if ($status === 'closed') {
    vote_done(false, $pollId, $choice, 'Voting has closed.', 403);
}

$cookieName = poll_cookie_name($pollId);
if (!empty($_COOKIE[$cookieName])) {
    vote_done(true, $pollId, (string)$_COOKIE[$cookieName], 'Your vote was already recorded.', 200);
}

try {
    $pdo = poll_db();
    $ipHash = poll_hmac(poll_client_ip(), $pollId);
    if (!poll_rate_limit($pdo, poll_hmac(poll_client_ip(), 'rate'))) {
        vote_done(false, $pollId, $choice, 'Please wait a moment and try again.', 429);
    }
    $cookieHash = poll_hmac($cookieName . '|' . ($choice), $pollId);
    $stmt = $pdo->prepare('INSERT INTO votes (poll_id, choice_id, ip_hash, cookie_hash) VALUES (?, ?, ?, ?)');
    try {
        $stmt->execute([$pollId, $choice, $ipHash, $cookieHash]);
    } catch (PDOException $e) {
        // Unique ip hash: already voted from this network.
        if ((int)$e->errorInfo[1] === 1062) {
            $existing = $pdo->prepare('SELECT choice_id FROM votes WHERE poll_id = ? AND ip_hash = ?');
            $existing->execute([$pollId, $ipHash]);
            $prior = (string)$existing->fetchColumn();
            if ($prior !== '') {
                poll_set_cookie($pollId, $prior);
                vote_done(true, $pollId, $prior, 'Your vote was already recorded.', 200);
            }
        }
        throw $e;
    }
    poll_set_cookie($pollId, $choice);
    poll_cache_nudge($pollId);
    vote_done(true, $pollId, $choice, 'Thanks for voting. Results are live and update every 5 minutes; final results publish Monday morning.', 200);
} catch (Throwable $e) {
    error_log('poll vote failed');
    vote_done(false, $pollId, $choice, 'The poll could not be saved just now. Please try again shortly.', 500);
}
