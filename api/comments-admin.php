<?php
/**
 * Token-protected review hook for reader comments. Used by fox-valley-digest/comments_queue.py. Sends no email.
 * Actions: export, set_status (new|reviewed|archived), delete, purge_test.
 */
declare(strict_types=1);
require_once __DIR__ . '/comments-lib.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') poll_json(['ok' => false, 'error' => 'POST required'], 405);
$token = (string)(poll_config()['pipeline_token'] ?? '');
if ($token === '' || !hash_equals($token, (string)($_SERVER['HTTP_X_PIPELINE_TOKEN'] ?? ''))) {
    poll_json(['ok' => false, 'error' => 'Unauthorized'], 403);
}
$body = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($body)) $body = $_POST;
$action = (string)($body['action'] ?? '');
try {
    $pdo = poll_db();
    rc_init_schema($pdo);
} catch (Throwable $e) {
    poll_json(['ok' => false, 'error' => 'Database unavailable'], 500);
}
$id = (int)($body['id'] ?? 0);

if ($action === 'export') {
    $status = preg_replace('/[^a-z]/', '', (string)($body['status'] ?? 'new')) ?: 'new';
    $type = (string)($body['type'] ?? '');
    $where = [];
    $args = [];
    if ($status !== 'all') { $where[] = 'status = ?'; $args[] = $status; }
    if (in_array($type, RC_TYPES, true)) { $where[] = 'type = ?'; $args[] = $type; }
    $st = $pdo->prepare('SELECT * FROM reader_comments' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY id ' . ($status === 'all' ? 'DESC' : 'ASC') . ' LIMIT 2000');
    $st->execute($args);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $items = array_map('rc_admin_row', $rows);
    poll_json(['ok' => true, 'count' => count($items), 'comments' => $items]);
}
if ($action === 'set_status') {
    $status = (string)($body['status'] ?? '');
    if (!in_array($status, ['new', 'reviewed', 'archived'], true)) poll_json(['ok' => false, 'error' => 'Bad status'], 400);
    $up = $pdo->prepare('UPDATE reader_comments SET status = ? WHERE id = ?');
    $up->execute([$status, $id]);
    poll_json(['ok' => true, 'updated' => $up->rowCount()]);
}
if ($action === 'delete') {
    $st = $pdo->prepare('DELETE FROM reader_comments WHERE id = ?');
    $st->execute([$id]);
    poll_json(['ok' => true, 'deleted' => $st->rowCount()]);
}
if ($action === 'purge_test') {
    $n = (int)$pdo->exec('DELETE FROM reader_comments WHERE is_test = 1');
    poll_json(['ok' => true, 'deleted' => $n]);
}
poll_json(['ok' => false, 'error' => 'Unknown action'], 400);
