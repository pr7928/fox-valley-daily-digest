<?php
/**
 * Fox Valley Quiz Bowl endpoint (/quiz-bowl/).
 *   GET  ?action=quiz            this week's questions (no answers), the device's earlier result if any,
 *                                and a signed start time. Sets a random device cookie.
 *   GET  ?action=name&nickname=  early nickname check (family-friendly rules)
 *   GET  ?action=board           the public leaderboard (school standings, weeks, top players)
 *   GET  ?action=answers&week=N  answers, fun facts and sources, only after week N has closed
 *   POST action=submit           form fields: week, nickname, school, answers (comma list of choice
 *                                numbers), start, sig, legal_agree, website (honeypot). Scored here.
 * One score per device per week (hashed cookie), a per-IP weekly cap for shared school Wi-Fi,
 * a family-friendly name filter, and a minimum quiz time. No email is sent. No answers leave the
 * server while a week is open.
 */
declare(strict_types=1);
require_once __DIR__ . '/quiz-bowl-lib.php';

$method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method !== 'GET' && $method !== 'POST') {
    qb_json(['ok' => false, 'error' => 'Use GET or POST.'], 405);
}
$action = $method === 'POST' ? (string)($_POST['action'] ?? 'submit') : (string)($_GET['action'] ?? 'board');
$break = 'Quiz Bowl is taking a short break. Please try again in a few minutes.';

if ($action === 'name') {   // early nickname check, so nobody finds out after ten questions
    [$nick, $nickErr] = qb_clean_nickname((string)($_GET['nickname'] ?? $_POST['nickname'] ?? ''));
    if ($nick === null) {
        qb_json(['ok' => false, 'error' => $nickErr, 'field' => 'nickname'], 200);
    }
    qb_json(['ok' => true, 'nickname' => $nick]);
}

try {
    $pdo = qb_db();
} catch (Throwable $e) {
    error_log('quiz-bowl db: ' . $e->getMessage());
    qb_json(['ok' => false, 'error' => $break], 503);
}

if ($action === 'board') {
    try {
        qb_json(qb_board($pdo), 200, 15);
    } catch (Throwable $e) {
        error_log('quiz-bowl board: ' . $e->getMessage());
        qb_json(['ok' => false, 'error' => $break], 503);
    }
}

if ($action === 'answers') {
    $n = filter_var($_GET['week'] ?? null, FILTER_VALIDATE_INT);
    $weeks = qb_weeks_started();
    if ($n === false || !isset($weeks[$n]) || $weeks[$n]['status'] !== 'closed') {
        qb_json(['ok' => false, 'error' => 'Answers post after the week closes.'], 404);
    }
    $items = [];
    foreach ($weeks[$n]['raw']['q'] as $i => $q) {
        $items[] = ['n' => $i + 1, 'subject' => $q['s'], 'q' => $q['t'], 'answer' => $q['a'], 'fact' => $q['f'], 'source' => $q['u']];
    }
    qb_json(['ok' => true, 'week' => $n, 'label' => $weeks[$n]['label'], 'title' => $weeks[$n]['title'], 'answers' => $items], 200, 300);
}

if ($action === 'quiz') {
    $cur = qb_current_week();
    $token = qb_device_token(true);
    $dev = qb_device_hash($token);
    if (!$cur) {
        qb_json(['ok' => true, 'open' => false, 'nextOpens' => qb_next_open_label()]);
    }
    $prev = qb_previous($pdo, $cur['n'], $dev);
    $payload = [
        'ok' => true, 'open' => true,
        'week' => ['n' => $cur['n'], 'title' => $cur['title'], 'label' => $cur['label'], 'closesLabel' => $cur['closesLabel'], 'nextLabel' => $cur['nextLabel']],
        'played' => $prev,
        'schools' => array_map(fn($code, $s) => ['code' => $code, 'name' => $s[0], 'team' => $s[1]], array_keys(QB_SCHOOLS), array_values(QB_SCHOOLS)),
    ];
    if (!$prev) {
        $start = qb_now()->getTimestamp();
        $payload['questions'] = qb_public_questions($cur['raw']);
        $payload['start'] = $start;
        $payload['sig'] = qb_sign($cur['n'], $start, $dev);
    }
    qb_json($payload);
}

if ($action !== 'submit' || $method !== 'POST') {
    qb_json(['ok' => false, 'error' => 'Unknown action.'], 400);
}

// ------------------------------------------------------------------ submit
if (!poll_origin_ok()) {
    qb_json(['ok' => false, 'error' => 'Bad origin.'], 403);
}
if (trim((string)($_POST['website'] ?? '')) !== '') {   // honeypot: pretend it worked
    qb_json(['ok' => true, 'score' => 0, 'total' => 0, 'results' => [], 'ignored' => true]);
}
if (!legal_consent_accepted()) {
    qb_json(['ok' => false, 'error' => LEGAL_AGREE_ERROR, 'field' => 'legal'], 400);
}

$ip = qb_client_ip_hash();
try {
    if (!poll_rate_limit($pdo, $ip, 30, 60)) {
        qb_json(['ok' => false, 'error' => 'Too many tries. Please wait a minute.'], 429);
    }
} catch (Throwable $e) {
    // rate limiting is best effort
}

$weekN = filter_var($_POST['week'] ?? null, FILTER_VALIDATE_INT);
$weeks = qb_weeks_started();
if ($weekN === false || !isset($weeks[$weekN])) {
    qb_json(['ok' => false, 'error' => 'That quiz is not available. Please reload the page.'], 404);
}
$week = $weeks[$weekN];
$now = qb_now();
$start = filter_var($_POST['start'] ?? null, FILTER_VALIDATE_INT);
$token = qb_device_token(false);
if ($token === '') {
    qb_json(['ok' => false, 'error' => 'Please allow cookies for this site, reload the page, and try again.'], 400);
}
$dev = qb_device_hash($token);
if ($start === false || !hash_equals(qb_sign($weekN, (int)$start, $dev), (string)($_POST['sig'] ?? ''))) {
    qb_json(['ok' => false, 'error' => 'Your quiz expired. Please reload the page and start again.'], 400);
}
$startAt = (new DateTimeImmutable('@' . (int)$start))->setTimezone(new DateTimeZone(POLL_TZ));
if ($startAt < $week['opens'] || $startAt >= $week['closes'] || $now->getTimestamp() > $week['closes']->getTimestamp() + QB_GRACE_SECONDS) {
    qb_json(['ok' => false, 'error' => 'This week’s quiz has closed. Reload the page for the latest.'], 410);
}
$elapsed = $now->getTimestamp() - (int)$start;
if ($elapsed > QB_MAX_SECONDS) {
    qb_json(['ok' => false, 'error' => 'Your quiz timed out. Please reload the page and start again.'], 400);
}
if ($elapsed < QB_MIN_SECONDS) {
    qb_json(['ok' => false, 'error' => 'That was very fast. Take a little time to read each question, then try again.'], 400);
}

[$nick, $nickErr] = qb_clean_nickname((string)($_POST['nickname'] ?? ''));
if ($nick === null) {
    qb_json(['ok' => false, 'error' => $nickErr, 'field' => 'nickname'], 400);
}
$schoolCode = (string)($_POST['school'] ?? '');
if (!isset(QB_SCHOOLS[$schoolCode])) {
    qb_json(['ok' => false, 'error' => 'Please pick your school.', 'field' => 'school'], 400);
}
$team = QB_SCHOOLS[$schoolCode][1];

$questions = $week['raw']['q'];
$parts = explode(',', (string)($_POST['answers'] ?? ''));
if (count($parts) !== count($questions)) {
    qb_json(['ok' => false, 'error' => 'Please answer every question.'], 400);
}
$score = 0;
$results = [];
foreach ($questions as $i => $q) {
    $p = trim($parts[$i]);
    if ($p === '' || !preg_match('/^[0-3]$/', $p)) {
        qb_json(['ok' => false, 'error' => 'Please answer every question.'], 400);
    }
    $ok = (int)$p === (int)$q['c'];
    $results[] = $ok;
    $score += $ok ? 1 : 0;
}

$prev = qb_previous($pdo, $weekN, $dev);
if ($prev) {
    qb_json(['ok' => false, 'error' => 'You already played this week. Your first score stands.', 'played' => $prev], 409);
}
$cnt = $pdo->prepare('SELECT COUNT(*) FROM quiz_bowl_scores WHERE week = ? AND ip_hash = ?');
$cnt->execute([$weekN, $ip]);
if ((int)$cnt->fetchColumn() >= QB_IP_WEEK_CAP) {
    qb_json(['ok' => false, 'error' => 'A lot of players have already used this network this week. Please try again from a different connection.'], 429);
}

try {
    $ins = $pdo->prepare('INSERT INTO quiz_bowl_scores (week, school, team, nickname, score, total, seconds, device_hash, ip_hash, status, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
    $ins->execute([$weekN, $schoolCode, $team, $nick, $score, count($questions), min($elapsed, 3599), $dev, $ip, 'ok', $now->format('Y-m-d H:i:s')]);
    $id = (string)$pdo->lastInsertId();
} catch (PDOException $e) {
    $prev = qb_previous($pdo, $weekN, $dev);
    if ($prev) {   // double tap or a second tab: the unique key caught it
        qb_json(['ok' => false, 'error' => 'You already played this week. Your first score stands.', 'played' => $prev], 409);
    }
    error_log('quiz-bowl insert: ' . $e->getMessage());
    if ((string)$e->getCode() === '23000') {
        qb_json(['ok' => false, 'error' => 'You already played this week. Your first score stands.'], 409);
    }
    qb_json(['ok' => false, 'error' => $break], 503);
}
legal_consent_record($pdo, 'quiz_bowl', $id, $ip);

qb_json([
    'ok' => true, 'score' => $score, 'total' => count($questions), 'results' => $results,
    'played' => ['nickname' => $nick, 'school' => QB_SCHOOLS[$schoolCode][0], 'team' => $team, 'score' => $score, 'total' => count($questions)],
    'answersOn' => $week['nextLabel'],
]);
