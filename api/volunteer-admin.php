<?php
/**
 * Token-protected queue hook for Post a Volunteer Need. Used by fox-valley-digest/volunteer.py. Sends no email.
 * Actions: export (status new|held|published|rejected|all), published (public rows), set_status
 * (published|held|rejected|new, optional note), verify_note, delete, purge_test, refresh.
 */
declare(strict_types=1);
require_once __DIR__ . '/volunteer-lib.php';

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
    vl_init_schema($pdo);
} catch (Throwable $e) {
    poll_json(['ok' => false, 'error' => 'Database unavailable'], 500);
}
$id = (int)($body['id'] ?? 0);
$get = static function (PDO $pdo, int $id): ?array {
    $st = $pdo->prepare('SELECT * FROM volunteer_needs WHERE id = ?');
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
};

if ($action === 'export') {
    $status = preg_replace('/[^a-z]/', '', (string)($body['status'] ?? 'new')) ?: 'new';
    if ($status === 'all') {
        $st = $pdo->query('SELECT * FROM volunteer_needs ORDER BY id DESC LIMIT 2000');
        $rows = $st ? $st->fetchAll(PDO::FETCH_ASSOC) : [];
    } else {
        $st = $pdo->prepare('SELECT * FROM volunteer_needs WHERE status = ? ORDER BY id ASC LIMIT 1000');
        $st->execute([$status]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
    $items = array_map('vl_admin_row', $rows);
    poll_json(['ok' => true, 'count' => count($items), 'needs' => $items]);
}
if ($action === 'published') {
    poll_json(['ok' => true, 'items' => vl_live_rows($pdo)]);
}
if ($action === 'set_status') {
    $status = (string)($body['status'] ?? '');
    if (!in_array($status, VL_STATUSES, true)) poll_json(['ok' => false, 'error' => 'Bad status'], 400);
    if (!$get($pdo, $id)) poll_json(['ok' => false, 'error' => 'Not found'], 404);
    $note = vl_clean((string)($body['note'] ?? ''), 240) ?: null;
    $up = $pdo->prepare('UPDATE volunteer_needs SET status = ?, hold_reason = ?, verify_note = COALESCE(?, verify_note),
        published_at = ' . ($status === 'published' ? 'NOW()' : 'NULL') . ' WHERE id = ?');
    $up->execute([$status, in_array($status, ['held', 'rejected'], true) ? $note : null, $status === 'published' ? $note : null, $id]);
    try { vl_write_json($pdo); } catch (Throwable $e) { error_log('volunteer json: ' . $e->getMessage()); }
    poll_json(['ok' => true, 'need' => vl_admin_row($get($pdo, $id))]);
}
if ($action === 'verify_note') {
    if (!$get($pdo, $id)) poll_json(['ok' => false, 'error' => 'Not found'], 404);
    $up = $pdo->prepare('UPDATE volunteer_needs SET verify_note = ? WHERE id = ?');
    $up->execute([vl_clean((string)($body['note'] ?? ''), 400), $id]);
    poll_json(['ok' => true]);
}
if ($action === 'delete') {
    $st = $pdo->prepare('DELETE FROM volunteer_needs WHERE id = ?');
    $st->execute([$id]);
    try { vl_write_json($pdo); } catch (Throwable $e) { error_log('volunteer json: ' . $e->getMessage()); }
    poll_json(['ok' => true, 'deleted' => $st->rowCount()]);
}
if ($action === 'purge_test') {
    $n = (int)$pdo->exec("DELETE FROM volunteer_needs WHERE is_test = 1");
    try { vl_write_json($pdo); } catch (Throwable $e) { error_log('volunteer json: ' . $e->getMessage()); }
    poll_json(['ok' => true, 'deleted' => $n]);
}
if ($action === 'refresh') {
    try { poll_json(['ok' => true, 'count' => vl_write_json($pdo)]); } catch (Throwable $e) { poll_json(['ok' => false, 'error' => 'write failed'], 500); }
}
poll_json(['ok' => false, 'error' => 'Unknown action'], 400);
