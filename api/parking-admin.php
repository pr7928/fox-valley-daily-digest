<?php
/**
 * Token-protected queue hook for the Downtown Parking Guide corrections. Used by fox-valley-digest/parking.py. Sends no email.
 * Actions: list (status held|resolved|rejected|all), set_status (resolved|rejected|held, optional note), delete, purge_test.
 * Corrections never change the page by themselves; a person edits data/parking.json and rebuilds.
 */
declare(strict_types=1);
require_once __DIR__ . '/parking-lib.php';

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
    parking_init_schema($pdo);
} catch (Throwable $e) {
    poll_json(['ok' => false, 'error' => 'Database unavailable'], 500);
}
$id = (int)($body['id'] ?? 0);
if ($action === 'list') {
    $status = preg_replace('/[^a-z]/', '', (string)($body['status'] ?? 'held')) ?: 'held';
    if ($status === 'all') {
        $rows = $pdo->query('SELECT * FROM parking_corrections ORDER BY id DESC LIMIT 1000')->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $st = $pdo->prepare('SELECT * FROM parking_corrections WHERE status = ? ORDER BY id ASC LIMIT 1000');
        $st->execute([$status]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
    $out = [];
    foreach ($rows as $r) {
        $out[] = ['num' => (int)$r['id'], 'spot' => (string)$r['spot_ref'], 'spot_label' => (string)$r['spot_label'], 'town' => (string)$r['town'],
                  'kind' => (string)$r['kind'], 'kind_label' => PK_KINDS[$r['kind']] ?? (string)$r['kind'], 'details' => (string)$r['details'],
                  'contact_email' => (string)($r['contact_email'] ?? ''), 'status' => (string)$r['status'], 'note' => (string)($r['note'] ?? ''),
                  'is_test' => (int)$r['is_test'] === 1, 'created_at' => (string)$r['created_at']];
    }
    poll_json(['ok' => true, 'count' => count($out), 'corrections' => $out]);
}
if ($action === 'set_status') {
    $status = (string)($body['status'] ?? '');
    if (!in_array($status, PK_STATUSES, true)) poll_json(['ok' => false, 'error' => 'Bad status'], 400);
    $note = vl_clean((string)($body['note'] ?? ''), 240) ?: null;
    $st = $pdo->prepare('UPDATE parking_corrections SET status = ?, note = ? WHERE id = ?');
    $st->execute([$status, $note, $id]);
    poll_json(['ok' => true, 'updated' => $st->rowCount()]);
}
if ($action === 'delete') {
    $st = $pdo->prepare('DELETE FROM parking_corrections WHERE id = ?');
    $st->execute([$id]);
    poll_json(['ok' => true, 'deleted' => $st->rowCount()]);
}
if ($action === 'purge_test') {
    $m = $pdo->exec('DELETE FROM parking_corrections WHERE is_test = 1');
    poll_json(['ok' => true, 'deleted' => (int)$m]);
}
poll_json(['ok' => false, 'error' => 'Unknown action'], 400);
