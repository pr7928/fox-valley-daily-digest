<?php
/**
 * Token-protected hook for the 4:15 AM CT pipeline (counts, test cleanup).
 * The token lives in the config file outside public_html.
 */
declare(strict_types=1);
require __DIR__ . '/poll-lib.php';
require_once __DIR__ . '/ask-lib.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    poll_json(['ok' => false, 'error' => 'POST required'], 405);
}

$cfg = poll_config();
$token = (string)($cfg['pipeline_token'] ?? '');
$given = (string)($_SERVER['HTTP_X_PIPELINE_TOKEN'] ?? '');
if ($token === '' || !hash_equals($token, $given)) {
    poll_json(['ok' => false, 'error' => 'Unauthorized'], 403);
}

$raw = file_get_contents('php://input') ?: '';
$body = json_decode($raw, true);
if (!is_array($body)) {
    $body = $_POST;
}
$action = (string)($body['action'] ?? '');
$pollId = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($body['poll'] ?? '')) ?? '';

try {
    $pdo = poll_db();
} catch (Throwable $e) {
    poll_json(['ok' => false, 'error' => 'Database unavailable'], 500);
}

if ($action === 'counts') {
    $poll = poll_by_id($pollId);
    if (!$poll) {
        poll_json(['ok' => false, 'error' => 'Unknown poll'], 404);
    }
    $counts = poll_counts($pdo, $pollId, $poll);
    poll_json(['ok' => true, 'poll' => $pollId, 'total' => $counts['total'], 'options' => $counts['options']]);
}

if ($action === 'selftest_household') {
    // Exercises poll_record_vote() on the hidden internal-test poll with throwaway hashes and deletes them
    // in the same call. Never touches a real poll's tally.
    $pid = 'internal-test';
    $a = poll_hmac('selftest-a-' . bin2hex(random_bytes(6)), $pid);
    $b = poll_hmac('selftest-b-' . bin2hex(random_bytes(6)), $pid);
    $ch = poll_hmac('selftest-cookie', $pid);
    $out = ['household_a' => [], 'household_b' => []];
    try {
        for ($i = 0; $i < POLL_MAX_PER_HOUSEHOLD + 1; $i++) {
            $out['household_a'][] = poll_record_vote($pdo, $pid, 'yes', $a, $ch);
        }
        $out['household_b'][] = poll_record_vote($pdo, $pid, 'no', $b, $ch);
    } finally {
        $del = $pdo->prepare('DELETE FROM votes WHERE poll_id = ? AND ip_hash IN (?, ?)');
        $del->execute([$pid, $a, $b]);
        $out['removed'] = $del->rowCount();
    }
    $idx = [];
    foreach ($pdo->query('SHOW INDEX FROM votes')->fetchAll() as $row) {
        $idx[$row['Key_name']] = ((int)$row['Non_unique'] === 0 ? 'unique' : 'plain');
    }
    $out['indexes'] = $idx;
    $out['limit'] = POLL_MAX_PER_HOUSEHOLD;
    poll_json(['ok' => true] + $out);
}

if ($action === 'init') {
    poll_json(['ok' => true, 'message' => 'schema ready']);
}

if ($action === 'test_vote') {
    // Temporary test poll: never shown on the public pages.
    $pollId = 'internal-test';
    $choice = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($body['choice'] ?? 'yes')) ?: 'yes';
    $ipHash = poll_hmac('test-' . bin2hex(random_bytes(8)), $pollId);
    $stmt = $pdo->prepare('INSERT INTO votes (poll_id, choice_id, ip_hash, cookie_hash) VALUES (?, ?, ?, ?)');
    $stmt->execute([$pollId, $choice, $ipHash, poll_hmac('test-cookie', $pollId)]);
    $fake = ['id' => $pollId, 'options' => [['id' => 'yes', 'label' => 'Yes'], ['id' => 'no', 'label' => 'No']]];
    $counts = poll_counts($pdo, $pollId, $fake);
    poll_json(['ok' => true, 'poll' => $pollId, 'total' => $counts['total'], 'options' => $counts['options']]);
}

if ($action === 'purge_test') {
    $stmt = $pdo->prepare('DELETE FROM votes WHERE poll_id = ?');
    $stmt->execute(['internal-test']);
    $removed = $stmt->rowCount();
    poll_json(['ok' => true, 'removed' => $removed]);
}

if ($action === 'ask_export') {
    $status = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($body['status'] ?? 'new')) ?: 'new';
    if ($status === 'all') {
        $stmt = $pdo->query('SELECT id, question, city, display_name, email, status, created_at FROM ask_questions ORDER BY created_at ASC');
        $rows = $stmt->fetchAll();
    } else {
        $stmt = $pdo->prepare('SELECT id, question, city, display_name, email, status, created_at FROM ask_questions WHERE status = ? ORDER BY created_at ASC');
        $stmt->execute([$status]);
        $rows = $stmt->fetchAll();
    }
    $out = [];
    foreach ($rows as $row) {
        $email = (string)($row['email'] ?? '');
        $out[] = [
            'id' => (int)$row['id'],
            'question' => (string)$row['question'],
            'city' => (string)$row['city'],
            'name' => (string)($row['display_name'] ?? ''),
            'has_email' => $email !== '',
            'email' => $email,
            'status' => (string)$row['status'],
            'created_at' => (string)$row['created_at'],
        ];
    }
    poll_json(['ok' => true, 'count' => count($out), 'questions' => $out]);
}

if ($action === 'ask_purge_test') {
    try {
        ask_init_schema($pdo);
        $removed = ask_purge_test($pdo);
    } catch (Throwable $e) {
        error_log('ask_purge_test failed');
        poll_json(['ok' => false, 'error' => 'Could not purge test questions just now.'], 500);
    }
    poll_json(['ok' => true, 'removed' => $removed]);
}

if ($action === 'ask_set_status') {
    $id = (int)($body['id'] ?? 0);
    $status = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($body['status'] ?? ''));
    try {
        $result = ask_set_status($pdo, $id, $status);
    } catch (Throwable $e) {
        error_log('ask_set_status failed');
        poll_json(['ok' => false, 'error' => 'Could not update that question just now.'], 500);
    }
    if (empty($result['ok'])) {
        $err = (string)($result['error'] ?? 'Could not update that question.');
        $code = str_contains(strtolower($err), 'not found') ? 404 : 400;
        poll_json(['ok' => false, 'error' => $err], $code);
    }
    poll_json(['ok' => true, 'id' => (int)$result['id'], 'status' => (string)$result['status']]);
}

if ($action === 'ask_unanswered') {
    try {
        ask_init_schema($pdo);
        $rows = ask_unanswered($pdo);
    } catch (Throwable $e) {
        error_log('ask_unanswered failed: ' . $e->getMessage());
        poll_json(['ok' => false, 'error' => 'Could not load unanswered questions just now.'], 500);
    }
    poll_json(['ok' => true, 'count' => count($rows), 'questions' => $rows]);
}

poll_json(['ok' => false, 'error' => 'Unknown action'], 400);
