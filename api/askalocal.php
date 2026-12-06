<?php
/**
 * Public Ask a Local endpoint (/visit/).
 * GET                  published Q&A threads (newest questions first)
 * POST action=question visitor question (publishes at once when clean)
 * POST action=answer   reader answer (publishes at once when clean)
 * POST action=upvote   upvote an answer (one per hashed IP)
 * POST action=report   report a question or answer (hidden after 3 reports)
 * Sends no email.
 */
declare(strict_types=1);
@include_once __DIR__ . '/ntfy-lib.php';
require_once __DIR__ . '/askalocal-lib.php';
require_once __DIR__ . '/legal-consent.php';

function aal_h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function aal_done(bool $ok, string $state, string $message, int $code = 200, array $extra = []): void {
    if ($ok) { if (function_exists('ntfy_submission')) { ntfy_submission(isset($_POST['question_id']) ? 'Ask a Local answer' : 'Ask a Local question', $state, ['title_keys' => ['body'], 'town_keys' => ['town'], 'url' => '/visit/']); } }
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
        . '<meta name="robots" content="noindex"><title>' . aal_h($title) . ' · Fox Valley Daily Digest</title>'
        . '<link rel="icon" href="/images/favicon.svg" type="image/svg+xml">'
        . '<link rel="stylesheet" href="/css/styles.css"></head>'
        . '<body class="submit-page"><main id="main" class="section section--cream section--first"><div class="wrap submit-result">'
        . '<p class="section__kicker">Ask a Local</p><h1 class="today-title">' . aal_h($title) . '</h1>'
        . '<p class="submit-result__msg">' . aal_h($message) . '</p>' . $back
        . '<p class="submit-result__links"><a class="btn btn--gold" href="/visit/#ask-a-local">Back to Visiting the Fox Valley</a> <a href="/">Home</a></p>'
        . '</div></main></body></html>';
    exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'GET') {
    try {
        $pdo = poll_db();
        aal_init_schema($pdo);
        poll_json(['ok' => true, 'threads' => aal_live_threads($pdo)]);
    } catch (Throwable $e) {
        error_log('askalocal get failed: ' . $e->getMessage());
        poll_json(['ok' => false, 'error' => 'Could not load questions just now.'], 500);
    }
}

if ($method !== 'POST') {
    header('Location: /visit/#ask-a-local', true, 303);
    exit;
}
if (!poll_origin_ok()) {
    aal_done(false, 'error', 'Invalid request.', 403);
}

$action = strtolower(trim((string)($_POST['action'] ?? 'question')));
$heldMsg = 'Thanks. We received your note. It needs a quick review before it appears on the page.';

/* ---------- upvote ---------- */
if ($action === 'upvote') {
    $id = (int)($_POST['id'] ?? $_POST['answer_id'] ?? 0);
    if ($id <= 0) {
        aal_done(false, 'error', 'That answer could not be found.', 400);
    }
    try {
        $pdo = poll_db();
        aal_init_schema($pdo);
        $ipHash = poll_hmac(poll_client_ip(), 'aal-vote');
        if (!poll_rate_limit($pdo, $ipHash, 40, 3600)) {
            aal_done(false, 'error', 'Please wait a bit and try again.', 429);
        }
        $st = $pdo->prepare("SELECT id, upvotes, status FROM askalocal_answers WHERE id = ?");
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row || ($row['status'] ?? '') !== 'published') {
            aal_done(false, 'error', 'That answer could not be found.', 404);
        }
        try {
            $pdo->prepare('INSERT INTO askalocal_votes (answer_id, ip_hash) VALUES (?, ?)')->execute([$id, $ipHash]);
        } catch (PDOException $e) {
            aal_done(true, 'voted', 'You already marked this answer as helpful.', 200, [
                'id' => $id, 'upvotes' => (int)$row['upvotes'], 'already' => true,
            ]);
        }
        $pdo->prepare('UPDATE askalocal_answers SET upvotes = upvotes + 1 WHERE id = ?')->execute([$id]);
        $votes = (int)$row['upvotes'] + 1;
        aal_done(true, 'voted', 'Thanks. Your vote is in.', 200, ['id' => $id, 'upvotes' => $votes, 'already' => false]);
    } catch (Throwable $e) {
        error_log('askalocal upvote failed: ' . $e->getMessage());
        aal_done(false, 'error', 'Your vote could not be saved just now. Please try again shortly.', 500);
    }
}

/* ---------- report ---------- */
if ($action === 'report') {
    $kind = strtolower(trim((string)($_POST['target_type'] ?? $_POST['kind'] ?? '')));
    $id = (int)($_POST['id'] ?? $_POST['target_id'] ?? 0);
    $table = aal_table_for($kind);
    if (!$table || $id <= 0) {
        aal_done(false, 'error', 'That post could not be found.', 400);
    }
    $hidden = false;
    try {
        $pdo = poll_db();
        aal_init_schema($pdo);
        $ipHash = poll_hmac(poll_client_ip(), 'aal-report');
        if (!poll_rate_limit($pdo, $ipHash, 8, 3600)) {
            aal_done(false, 'error', 'You’ve sent several reports in a short time. Please wait a bit and try again.', 429);
        }
        $st = $pdo->prepare("SELECT id, report_count, status FROM {$table} WHERE id = ?");
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row || ($row['status'] ?? '') !== 'published') {
            aal_done(true, 'reported', 'Thanks. We’ll review this and take it down if it doesn’t belong.');
        }
        try {
            $pdo->prepare('INSERT INTO askalocal_reports (target_type, target_id, ip_hash) VALUES (?, ?, ?)')
                ->execute([$kind, $id, $ipHash]);
        } catch (PDOException $e) {
            aal_done(true, 'reported', 'Thanks. We’ll review this and take it down if it doesn’t belong.');
        }
        $pdo->prepare("UPDATE {$table} SET report_count = report_count + 1 WHERE id = ?")->execute([$id]);
        $count = (int)$row['report_count'] + 1;
        if ($count >= AAL_REPORTS_TO_HIDE) {
            $isOfficial = false;
            if ($kind === 'answer' && aal_has_column($pdo, 'askalocal_answers', 'is_official')) {
                $off = $pdo->prepare('SELECT is_official FROM askalocal_answers WHERE id = ?');
                $off->execute([$id]);
                $isOfficial = (int)$off->fetchColumn() === 1;
            }
            if (!$isOfficial) {
                $pdo->prepare("UPDATE {$table} SET status = 'hidden', hold_reason = 'reported by readers' WHERE id = ? AND status = 'published'")
                    ->execute([$id]);
                $hidden = true;
            }
        }
    } catch (Throwable $e) {
        error_log('askalocal report failed: ' . $e->getMessage());
    }
    aal_done(true, 'reported', 'Thanks. We’ll review this and take it down if it doesn’t belong.', 200, [
        'id' => $id, 'kind' => $kind, 'hidden' => $hidden,
    ]);
}

/* ---------- honeypot / too-fast ---------- */
if (trim((string)($_POST['website'] ?? '')) !== '') {
    aal_done(true, 'held', $heldMsg);
}
$started = (int)($_POST['started'] ?? 0);
if ($started > 0 && (time() * 1000 - $started) < 3000) {
    aal_done(true, 'held', $heldMsg);
}

/* ---------- new question ---------- */
if ($action === 'question') {
    if (!legal_consent_accepted()) {
        aal_done(false, 'error', LEGAL_AGREE_ERROR, 400);
    }
    $name = submit_clean((string)($_POST['display_name'] ?? ''), AAL_NAME_MAX + 10);
    $from = submit_clean((string)($_POST['visiting_from'] ?? ''), AAL_FROM_MAX + 10);
    $town = strtolower(trim((string)($_POST['town'] ?? '')));
    $body = submit_clean((string)($_POST['body'] ?? ''), AAL_Q_MAX + 50);
    if (!in_array($town, AAL_Q_TOWNS, true)) {
        aal_done(false, 'error', 'Please choose a town: Batavia, Geneva, St. Charles, or All Three.', 400);
    }
    if (mb_strlen($name) < 1) {
        aal_done(false, 'error', 'Please enter a first name or display name.', 400);
    }
    if (mb_strlen($name) > AAL_NAME_MAX) {
        aal_done(false, 'error', 'Please keep your name under 80 characters.', 400);
    }
    if (mb_strlen($from) < 1) {
        aal_done(false, 'error', 'Please tell us where you are visiting from.', 400);
    }
    if (mb_strlen($from) > AAL_FROM_MAX) {
        aal_done(false, 'error', 'Please keep “visiting from” under 80 characters.', 400);
    }
    $len = mb_strlen($body);
    if ($len < AAL_Q_MIN || $len > AAL_Q_MAX) {
        aal_done(false, 'error', 'Please write a question of 15 to 500 characters.', 400);
    }
    if (aal_has_url($name . ' ' . $from . ' ' . $body)) {
        aal_done(false, 'error', 'Please leave links out of your question.', 400);
    }
    try {
        $pdo = poll_db();
        aal_init_schema($pdo);
        $ipHash = poll_hmac(poll_client_ip(), 'aal-q');
        if (!aal_rate_ok($pdo, 'askalocal_questions', $ipHash, AAL_Q_PER_DAY)) {
            aal_done(false, 'error', 'You can post up to three questions a day. Please come back tomorrow.', 429);
        }
        if (!poll_rate_limit($pdo, poll_hmac(poll_client_ip(), 'aal-q-burst'), 6, 600)) {
            aal_done(false, 'error', 'Please wait a bit and try again.', 429);
        }
        [$status, $reason] = aal_screen($pdo, $name, $body, $from);
        $st = $pdo->prepare('INSERT INTO askalocal_questions (display_name, visiting_from, town, body, ip_hash, status, hold_reason) VALUES (?,?,?,?,?,?,?)');
        $st->execute([$name, $from, $town, $body, $ipHash, $status, $reason]);
        $id = (int)$pdo->lastInsertId();
        legal_consent_record($pdo, 'askalocal_question', (string)$id, $ipHash);
        $row = [
            'id' => $id, 'display_name' => $name, 'visiting_from' => $from, 'town' => $town,
            'body' => $body, 'created_at' => poll_now()->format('Y-m-d H:i:s'), 'status' => $status,
        ];
    } catch (Throwable $e) {
        error_log('askalocal question failed: ' . $e->getMessage());
        aal_done(false, 'error', 'Your question could not be saved just now. Please try again shortly.', 500);
    }
    if ($status === 'published') {
        aal_queue_question_webhook($pdo, $id);
        aal_done(true, 'published', 'Thanks. Your question is on the page.', 200, [
            'kind' => 'question', 'question' => aal_public_question($row),
        ]);
    }
    aal_done(true, 'held', $heldMsg, 200, ['kind' => 'question', 'question' => null]);
}

/* ---------- new answer ---------- */
if ($action === 'answer') {
    if (!legal_consent_accepted()) {
        aal_done(false, 'error', LEGAL_AGREE_ERROR, 400);
    }
    $qid = (int)($_POST['question_id'] ?? 0);
    $name = submit_clean((string)($_POST['display_name'] ?? ''), AAL_NAME_MAX + 10);
    $town = strtolower(trim((string)($_POST['town'] ?? '')));
    $body = submit_clean((string)($_POST['body'] ?? ''), AAL_A_MAX + 50);
    if ($qid <= 0) {
        aal_done(false, 'error', 'Please choose a question to answer.', 400);
    }
    if (!in_array($town, AAL_A_TOWNS, true)) {
        aal_done(false, 'error', 'Please choose a town: Batavia, Geneva, St. Charles, or Other.', 400);
    }
    if (mb_strlen($name) < 1) {
        aal_done(false, 'error', 'Please enter a first name or display name.', 400);
    }
    if (mb_strlen($name) > AAL_NAME_MAX) {
        aal_done(false, 'error', 'Please keep your name under 80 characters.', 400);
    }
    $len = mb_strlen($body);
    if ($len < AAL_A_MIN || $len > AAL_A_MAX) {
        aal_done(false, 'error', 'Please write an answer of 10 to 800 characters.', 400);
    }
    if (aal_has_url($name . ' ' . $body)) {
        aal_done(false, 'error', 'Please leave links out of your answer.', 400);
    }
    try {
        $pdo = poll_db();
        aal_init_schema($pdo);
        $st = $pdo->prepare("SELECT id FROM askalocal_questions WHERE id = ? AND status = 'published'");
        $st->execute([$qid]);
        if (!$st->fetchColumn()) {
            aal_done(false, 'error', 'That question is no longer open for answers.', 404);
        }
        $ipHash = poll_hmac(poll_client_ip(), 'aal-a');
        if (!aal_rate_ok($pdo, 'askalocal_answers', $ipHash, AAL_A_PER_DAY)) {
            aal_done(false, 'error', 'You can post up to six answers a day. Please come back tomorrow.', 429);
        }
        if (!poll_rate_limit($pdo, poll_hmac(poll_client_ip(), 'aal-a-burst'), 8, 600)) {
            aal_done(false, 'error', 'Please wait a bit and try again.', 429);
        }
        [$status, $reason] = aal_screen($pdo, $name, $body);
        $st = $pdo->prepare('INSERT INTO askalocal_answers (question_id, display_name, town, body, ip_hash, status, hold_reason) VALUES (?,?,?,?,?,?,?)');
        $st->execute([$qid, $name, $town, $body, $ipHash, $status, $reason]);
        $id = (int)$pdo->lastInsertId();
        legal_consent_record($pdo, 'askalocal_answer', (string)$id, $ipHash);
        $row = [
            'id' => $id, 'question_id' => $qid, 'display_name' => $name, 'town' => $town,
            'body' => $body, 'upvotes' => 0, 'created_at' => poll_now()->format('Y-m-d H:i:s'), 'status' => $status,
        ];
    } catch (Throwable $e) {
        error_log('askalocal answer failed: ' . $e->getMessage());
        aal_done(false, 'error', 'Your answer could not be saved just now. Please try again shortly.', 500);
    }
    if ($status === 'published') {
        aal_done(true, 'published', 'Thanks. Your answer is on the page.', 200, [
            'kind' => 'answer', 'answer' => aal_public_answer($row),
        ]);
    }
    aal_done(true, 'held', $heldMsg, 200, ['kind' => 'answer', 'answer' => null]);
}

aal_done(false, 'error', 'Unknown action.', 400);
