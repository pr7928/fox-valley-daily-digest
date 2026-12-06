<?php
/**
 * Public Ask the Digest endpoint.
 * GET (JSON): published threads. POST: a new question (default), or a reader answer.
 * Clean questions are published immediately. TEST posts are stored but never published.
 * No email is sent.
 */
declare(strict_types=1);
@include_once __DIR__ . '/ntfy-lib.php';
require_once __DIR__ . '/ask-lib.php';
require_once __DIR__ . '/legal-consent.php';

function ask_done(bool $ok, string $message, int $code = 200, array $extra = []): void {
    if (poll_wants_json()) {
        poll_json(array_merge(['ok' => $ok, 'message' => $message], $extra), $ok ? 200 : $code);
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

$method = $_SERVER['REQUEST_METHOD'] ?? '';

if ($method === 'GET') {
    if (poll_wants_json() || isset($_GET['threads'])) {
        try {
            $pdo = poll_db();
            ask_init_schema($pdo);
            poll_json(['ok' => true, 'threads' => ask_live_threads($pdo)]);
        } catch (Throwable $e) {
            error_log('ask threads failed: ' . $e->getMessage());
            poll_json(['ok' => false, 'error' => 'Could not load questions just now.', 'threads' => []], 500);
        }
    }
    header('Location: /ask/', true, 303);
    exit;
}

if ($method !== 'POST') {
    if (poll_wants_json()) {
        poll_json(['ok' => false, 'error' => 'POST required'], 405);
    }
    header('Location: /ask/', true, 303);
    exit;
}

if (!poll_origin_ok()) {
    ask_done(false, 'Invalid request.', 403);
}

$action = strtolower(trim((string)($_POST['action'] ?? '')));
if ($action === '') {
    $raw = file_get_contents('php://input') ?: '';
    $jsonBody = json_decode($raw, true);
    if (is_array($jsonBody) && isset($jsonBody['action'])) {
        $action = strtolower(trim((string)$jsonBody['action']));
        $_POST = array_merge($_POST, $jsonBody);
    }
}

if (in_array($action, ['answer', 'upvote', 'report'], true)) {
    ask_handle_reader_action($action);
}

// Default: question submit. Honeypot pretends success and stores nothing.
$honey = trim((string)($_POST['website'] ?? $_POST['_honey'] ?? ''));
if ($honey !== '') {
    ask_done(true, ASK_THANKS_PUBLISHED);
}
if (!legal_consent_accepted()) {
    ask_done(false, LEGAL_AGREE_ERROR, 400);
}

$question = trim(preg_replace('/\s+/u', ' ', (string)($_POST['question'] ?? '')) ?? '');
$question = strip_tags($question);
$city = strtolower(trim((string)($_POST['city'] ?? '')));
$name = trim(strip_tags((string)($_POST['name'] ?? '')));
$email = trim((string)($_POST['email'] ?? ''));

if ($question === '' || mb_strlen($question) > ASK_MAX_LEN) {
    ask_done(false, 'Please enter a question of 300 characters or fewer.', 400);
}
if (!ask_city_ok($city)) {
    ask_done(false, 'Please choose Batavia, Geneva, or St. Charles.', 400);
}
$category = strtolower(trim((string)($_POST['category'] ?? '')));
if (!ask_category_ok($category)) {
    ask_done(false, 'Please choose a category.', 400);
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

try {
    $pdo = poll_db();
    ask_init_schema($pdo);
    $ipHash = poll_hmac(poll_client_ip(), 'ask');
    if (!poll_rate_limit($pdo, poll_hmac(poll_client_ip(), 'ask-rate'), 3, 600)) {
        ask_done(false, 'Please wait a few minutes before sending another question.', 429);
    }
    $dup = $pdo->prepare('SELECT id, status FROM ask_questions WHERE ip_hash = ? AND question = ? AND created_at >= (NOW() - INTERVAL 1 DAY) LIMIT 1');
    $dup->execute([$ipHash, $question]);
    $existing = $dup->fetch(PDO::FETCH_ASSOC);
    if ($existing) {
        $thanks = ((string)$existing['status'] === 'held') ? ASK_THANKS_HELD : ASK_THANKS_PUBLISHED;
        ask_done(true, $thanks, 200, ['id' => (int)$existing['id'], 'status' => (string)$existing['status']]);
    }

    $isTest = ask_is_test($question, $name);
    if ($isTest) {
        $status = 'new';
        $thanks = ASK_THANKS_PUBLISHED;
    } else {
        [$screen, $reason] = aal_screen($pdo, $name, $question);
        if ($screen === 'published') {
            $status = 'published';
            $thanks = ASK_THANKS_PUBLISHED;
        } else {
            $status = 'held';
            $thanks = ASK_THANKS_HELD;
        }
    }

    $hasCat = aal_has_column($pdo, 'ask_questions', 'category');
    if ($hasCat) {
        $stmt = $pdo->prepare('INSERT INTO ask_questions (question, city, category, display_name, email, ip_hash, status) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute([
            $question,
            $city,
            $category,
            $name !== '' ? $name : null,
            $email !== '' ? $email : null,
            $ipHash,
            $status,
        ]);
    } else {
        $stmt = $pdo->prepare('INSERT INTO ask_questions (question, city, display_name, email, ip_hash, status) VALUES (?, ?, ?, ?, ?, ?)');
        $stmt->execute([
            $question,
            $city,
            $name !== '' ? $name : null,
            $email !== '' ? $email : null,
            $ipHash,
            $status,
        ]);
    }
    $id = (int)$pdo->lastInsertId();
    legal_consent_record($pdo, 'ask_question', (string)$id, $ipHash);
    if ($status === 'published') {
        ask_queue_question_webhook($pdo, $id);
    }
    if (function_exists('ntfy_submission')) { ntfy_submission('Ask the Digest question', $status, ['title_keys' => ['question'], 'town_keys' => ['city'], 'url' => '/ask/']); }
    ask_done(true, $thanks, 200, ['id' => $id, 'status' => $status]);
} catch (Throwable $e) {
    error_log('ask submit failed');
    ask_done(false, 'Your question could not be saved just now. Please try again shortly.', 500);
}

function ask_handle_reader_action(string $action): void {
    try {
        $pdo = poll_db();
        ask_init_schema($pdo);
        if ($action === 'answer') {
            ask_post_reader($pdo);
        }
        if ($action === 'upvote') {
            $id = (int)($_POST['id'] ?? $_POST['answer_id'] ?? 0);
            if ($id <= 0) {
                ask_done(false, 'Please choose an answer to upvote.', 400);
            }
            $st = $pdo->prepare("UPDATE ask_answers SET upvotes = upvotes + 1 WHERE id = ? AND status = 'published' AND is_official = 0");
            $st->execute([$id]);
            if ($st->rowCount() < 1) {
                ask_done(false, 'That answer could not be upvoted.', 404);
            }
            ask_done(true, 'Thanks for the upvote.', 200, ['id' => $id]);
        }
        if ($action === 'report') {
            $id = (int)($_POST['id'] ?? 0);
            $type = (string)($_POST['target_type'] ?? 'answer');
            if ($id <= 0) {
                ask_done(false, 'Please choose something to report.', 400);
            }
            if ($type === 'question') {
                // Questions stay visible; reports are acknowledged only.
                ask_done(true, 'Thanks. We will take a look.', 200, ['id' => $id]);
            }
            $rowSt = $pdo->prepare('SELECT * FROM ask_answers WHERE id = ? LIMIT 1');
            $rowSt->execute([$id]);
            $row = $rowSt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                ask_done(false, 'That answer could not be found.', 404);
            }
            if (!empty($row['is_official'])) {
                ask_done(true, 'Thanks. We will take a look.', 200, ['id' => $id]);
            }
            $pdo->prepare('UPDATE ask_answers SET report_count = report_count + 1 WHERE id = ?')->execute([$id]);
            if (function_exists('ntfy_submission')) { ntfy_submission('Ask the Digest tip', 'reported', ['url' => '/ask/']); }
            $count = (int)$row['report_count'] + 1;
            if ($count >= 3) {
                $pdo->prepare("UPDATE ask_answers SET status = 'hidden' WHERE id = ? AND is_official = 0")->execute([$id]);
            }
            ask_done(true, 'Thanks. We will take a look.', 200, ['id' => $id]);
        }
    } catch (Throwable $e) {
        error_log('ask reader action failed');
        ask_done(false, 'That could not be saved just now. Please try again shortly.', 500);
    }
    ask_done(false, 'Unknown action.', 400);
}

function ask_post_reader(PDO $pdo): void {
    if (!legal_consent_accepted()) {
        ask_done(false, LEGAL_AGREE_ERROR, 400);
    }
    $questionId = (int)($_POST['question_id'] ?? $_POST['id'] ?? 0);
    $body = trim(preg_replace('/\s+/u', ' ', (string)($_POST['body'] ?? $_POST['answer'] ?? '')) ?? '');
    $body = strip_tags($body);
    $name = trim(strip_tags((string)($_POST['name'] ?? $_POST['display_name'] ?? '')));
    $city = strtolower(trim((string)($_POST['city'] ?? '')));
    if ($questionId <= 0) {
        ask_done(false, 'Please choose a question to answer.', 400);
    }
    if ($body === '' || mb_strlen($body) > 800) {
        ask_done(false, 'Please enter an answer of 800 characters or fewer.', 400);
    }
    if (mb_strlen($name) > 80) {
        $name = mb_substr($name, 0, 80);
    }
    if ($name === '') {
        $name = 'Anonymous';
    }
    if ($city !== '' && !ask_city_ok($city)) {
        ask_done(false, 'Please choose Batavia, Geneva, or St. Charles.', 400);
    }
    if (aal_has_url($body) || aal_has_url($name)) {
        ask_done(false, 'Please leave links out of your answer. Share the tip in your own words.', 400);
    }
    if (aal_banned_hit($name . ' ' . $body) || preg_match('~tricitiescentral~i', $name . ' ' . $body)) {
        ask_done(false, 'That answer could not be posted.', 400);
    }
    $qst = $pdo->prepare("SELECT * FROM ask_questions WHERE id = ? AND status = 'published' LIMIT 1");
    $qst->execute([$questionId]);
    $q = $qst->fetch(PDO::FETCH_ASSOC);
    if (!$q || ask_is_test_row($q)) {
        ask_done(false, 'That question is not open for answers.', 404);
    }
    if ($city === '') {
        $city = (string)$q['city'];
    }
    if (!poll_rate_limit($pdo, poll_hmac(poll_client_ip(), 'ask-ans-rate'), 6, 600)) {
        ask_done(false, 'Please wait a few minutes before posting another answer.', 429);
    }
    [$screen] = aal_screen($pdo, $name, $body);
    $status = $screen === 'published' ? 'published' : 'held';
    $ipHash = poll_hmac(poll_client_ip(), 'ask-ans');
    $ins = $pdo->prepare('INSERT INTO ask_answers
        (question_id, display_name, city, body, ip_hash, status, hold_reason, is_official)
        VALUES (?,?,?,?,?,?,?,0)');
    $ins->execute([
        $questionId,
        $name,
        $city,
        $body,
        $ipHash,
        $status,
        $status === 'held' ? 'screened' : null,
    ]);
    $id = (int)$pdo->lastInsertId();
    legal_consent_record($pdo, 'ask_answer', (string)$id, $ipHash);
    if (function_exists('ntfy_submission')) { ntfy_submission('Ask the Digest tip', $status, ['title_keys' => ['body', 'answer'], 'town_keys' => ['city'], 'url' => '/ask/']); }
    if ($status !== 'published') {
        ask_done(true, 'Thanks. We received your tip. It needs a quick review before it appears.', 200, ['id' => $id, 'status' => $status]);
    }
    $row = [
        'id' => $id,
        'question_id' => $questionId,
        'display_name' => $name,
        'city' => $city,
        'body' => $body,
        'upvotes' => 0,
        'created_at' => poll_now()->format('Y-m-d H:i:s'),
        'is_official' => 0,
    ];
    ask_done(true, 'Thanks. Your local tip is on the page.', 200, ['id' => $id, 'status' => $status, 'answer' => ask_public_answer($row)]);
}
