<?php
/**
 * Token-protected moderation hook for community submissions.
 * Used by fox-valley-digest/submissions_queue.py and the daily build. Sends no email.
 * Actions: export, published, set_status, refresh, purge_test.
 */
declare(strict_types=1);
require __DIR__ . '/submit-lib.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    poll_json(['ok' => false, 'error' => 'POST required'], 405);
}
$cfg = poll_config();
$token = (string)($cfg['pipeline_token'] ?? '');
$given = (string)($_SERVER['HTTP_X_PIPELINE_TOKEN'] ?? '');
if ($token === '' || !hash_equals($token, $given)) {
    poll_json(['ok' => false, 'error' => 'Unauthorized'], 403);
}
$body = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($body)) {
    $body = $_POST;
}
$action = (string)($body['action'] ?? '');

try {
    $pdo = poll_db();
    submit_init_schema($pdo);
} catch (Throwable $e) {
    poll_json(['ok' => false, 'error' => 'Database unavailable'], 500);
}

function admin_row(array $r): array {
    return submit_public_row($r) + [
        'status' => (string)$r['status'],
        'hold_reason' => (string)($r['hold_reason'] ?? ''),
        'contact_name' => (string)$r['contact_name'],
        'email' => (string)$r['email'],
        'created_at' => (string)$r['created_at'],
    ];
}

if ($action === 'export') {
    $status = preg_replace('/[^a-z]/', '', (string)($body['status'] ?? 'queue')) ?: 'queue';
    $days = max(1, min(365, (int)($body['days'] ?? 30)));
    if ($status === 'queue') {
        $stmt = $pdo->prepare("SELECT * FROM community_posts WHERE status = 'held' OR created_at >= (NOW() - INTERVAL ? DAY) ORDER BY created_at DESC LIMIT 500");
        $stmt->execute([$days]);
    } elseif ($status === 'all') {
        $stmt = $pdo->query('SELECT * FROM community_posts ORDER BY created_at DESC LIMIT 2000');
    } else {
        $stmt = $pdo->prepare('SELECT * FROM community_posts WHERE status = ? ORDER BY created_at DESC LIMIT 1000');
        $stmt->execute([$status]);
    }
    $rows = array_map('admin_row', $stmt->fetchAll());
    poll_json(['ok' => true, 'count' => count($rows), 'items' => $rows]);
}

if ($action === 'published') {
    poll_json(['ok' => true, 'items' => submit_live_rows($pdo, poll_now())]);
}

if ($action === 'set_status') {
    $id = (int)($body['id'] ?? 0);
    $status = (string)($body['status'] ?? '');
    if ($id <= 0 || !in_array($status, ['published', 'held', 'removed'], true)) {
        poll_json(['ok' => false, 'error' => 'id and status (published|held|removed) required'], 400);
    }
    $stmt = $pdo->prepare('UPDATE community_posts SET status = ? WHERE id = ?');
    $stmt->execute([$status, $id]);
    $found = (bool)$pdo->query('SELECT COUNT(*) FROM community_posts WHERE id = ' . $id)->fetchColumn();
    $live = submit_write_json($pdo);
    poll_json(['ok' => $found, 'id' => $id, 'status' => $status, 'live' => $live, 'error' => $found ? null : 'not found']);
}

if ($action === 'refresh') {
    poll_json(['ok' => true, 'live' => submit_write_json($pdo)]);
}

if ($action === 'purge_test') {
    $stmt = $pdo->prepare("DELETE FROM community_posts WHERE title LIKE 'TEST:%' OR title LIKE '[test]%'");
    $stmt->execute();
    $removed = $stmt->rowCount();
    poll_json(['ok' => true, 'removed' => $removed, 'live' => submit_write_json($pdo)]);
}

poll_json(['ok' => false, 'error' => 'Unknown action'], 400);
