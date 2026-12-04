<?php
/**
 * Token-protected queue hook for Suggest a Restaurant. Used by
 * fox-valley-digest/restaurant_suggest_queue.py. Sends no email.
 * Actions: export, set_status (added|rejected|new), verify_note, delete, purge_test.
 */
declare(strict_types=1);
require_once __DIR__ . '/restaurant-suggest-lib.php';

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
    rs_init_schema($pdo);
} catch (Throwable $e) {
    poll_json(['ok' => false, 'error' => 'Database unavailable'], 500);
}
$id = (int)($body['id'] ?? 0);
$get = static function (PDO $pdo, int $id): ?array {
    $st = $pdo->prepare('SELECT * FROM restaurant_suggestions WHERE id = ?');
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
};

if ($action === 'export') {
    $status = preg_replace('/[^a-z]/', '', (string)($body['status'] ?? 'new')) ?: 'new';
    if ($status === 'all') {
        $st = $pdo->query('SELECT * FROM restaurant_suggestions ORDER BY id DESC LIMIT 2000');
        $rows = $st ? $st->fetchAll(PDO::FETCH_ASSOC) : [];
    } else {
        $st = $pdo->prepare('SELECT * FROM restaurant_suggestions WHERE status = ? ORDER BY id ASC LIMIT 1000');
        $st->execute([$status]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
    $items = array_map('rs_admin_row', $rows);
    poll_json(['ok' => true, 'count' => count($items), 'suggestions' => $items]);
}
if ($action === 'set_status') {
    $status = (string)($body['status'] ?? '');
    $reason = (string)($body['reason'] ?? '');
    if (!in_array($status, ['added', 'rejected', 'new'], true)) poll_json(['ok' => false, 'error' => 'Bad status'], 400);
    if ($status === 'rejected' && !in_array($reason, RS_REASONS, true)) poll_json(['ok' => false, 'error' => 'Reject reason required'], 400);
    if (!$get($pdo, $id)) poll_json(['ok' => false, 'error' => 'Not found'], 404);
    $up = $pdo->prepare('UPDATE restaurant_suggestions SET status = ?, reject_reason = ?, reject_note = ? WHERE id = ?');
    $up->execute([$status, $status === 'rejected' ? $reason : null, $status === 'rejected' ? (rs_clean((string)($body['note'] ?? ''), 240) ?: null) : null, $id]);
    poll_json(['ok' => true, 'suggestion' => rs_admin_row($get($pdo, $id))]);
}
if ($action === 'verify_note') {
    if (!$get($pdo, $id)) poll_json(['ok' => false, 'error' => 'Not found'], 404);
    $up = $pdo->prepare('UPDATE restaurant_suggestions SET verify_note = ? WHERE id = ?');
    $up->execute([rs_clean((string)($body['note'] ?? ''), 400), $id]);
    poll_json(['ok' => true]);
}
if ($action === 'delete') {
    $st = $pdo->prepare('DELETE FROM restaurant_suggestions WHERE id = ?');
    $st->execute([$id]);
    poll_json(['ok' => true, 'deleted' => $st->rowCount()]);
}
if ($action === 'purge_test') {
    $n = (int)$pdo->exec("DELETE FROM restaurant_suggestions WHERE is_test = 1");
    poll_json(['ok' => true, 'deleted' => $n]);
}
poll_json(['ok' => false, 'error' => 'Unknown action'], 400);
