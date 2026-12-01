<?php
/**
 * Token-protected review hook for Nominate a Business (/spotlight/#nominate).
 * Used by fox-valley-digest/spotlight_queue.py. Sends no email.
 * Actions: export, set_status, purge_test.
 * Statuses: new -> reviewed | queued | declined | archived.
 */
declare(strict_types=1);
require_once __DIR__ . '/spotlight-lib.php';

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
    spl_init_schema($pdo);
} catch (Throwable $e) {
    poll_json(['ok' => false, 'error' => 'Database unavailable'], 500);
}

if ($action === 'export') {
    $status = preg_replace('/[^a-z-]/', '', (string)($body['status'] ?? 'new')) ?: 'new';
    if ($status === 'all') {
        $st = $pdo->query("SELECT * FROM spotlight_nominations ORDER BY created_at DESC, id DESC LIMIT 2000");
        $rows = $st ? $st->fetchAll(PDO::FETCH_ASSOC) : [];
    } else {
        $st = $pdo->prepare("SELECT * FROM spotlight_nominations WHERE status = ? ORDER BY created_at ASC, id ASC LIMIT 1000");
        $st->execute([$status]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
    $items = array_map('spl_admin_row', $rows);
    poll_json(['ok' => true, 'count' => count($items), 'nominations' => $items]);
}

if ($action === 'set_status') {
    $id = (int)($body['id'] ?? 0);
    $status = strtolower(trim((string)($body['status'] ?? '')));
    $note = spl_clean((string)($body['note'] ?? ''), 240);
    if ($id <= 0) {
        poll_json(['ok' => false, 'error' => 'Missing id'], 400);
    }
    if (!in_array($status, SPL_STATUSES, true)) {
        poll_json(['ok' => false, 'error' => 'Status must be one of: ' . implode(', ', SPL_STATUSES)], 400);
    }
    $st = $pdo->prepare('SELECT * FROM spotlight_nominations WHERE id = ?');
    $st->execute([$id]);
    if (!$st->fetch(PDO::FETCH_ASSOC)) {
        poll_json(['ok' => false, 'error' => 'Nomination not found'], 404);
    }
    $up = $pdo->prepare('UPDATE spotlight_nominations SET status = ?, note = ? WHERE id = ?');
    $up->execute([$status, $note !== '' ? $note : null, $id]);
    $st->execute([$id]);
    poll_json(['ok' => true, 'nomination' => spl_admin_row($st->fetch(PDO::FETCH_ASSOC))]);
}

if ($action === 'purge_test') {
    $st = $pdo->query("SELECT id FROM spotlight_nominations WHERE is_test = 1
        OR LOWER(LTRIM(business_name)) = 'test'
        OR LOWER(LTRIM(business_name)) LIKE 'test:%'
        OR LOWER(LTRIM(business_name)) LIKE 'test :%'
        OR LOWER(LTRIM(business_name)) LIKE '[test]%'
        OR LOWER(LTRIM(why)) LIKE 'test:%'
        OR LOWER(LTRIM(why)) LIKE '[test]%'");
    $ids = array_map(static fn($r) => (int)$r['id'], $st ? $st->fetchAll(PDO::FETCH_ASSOC) : []);
    $deleted = 0;
    if ($ids) {
        $deleted = (int)$pdo->exec('DELETE FROM spotlight_nominations WHERE id IN (' . implode(',', $ids) . ')');
    }
    poll_json(['ok' => true, 'deleted' => $deleted, 'ids' => $ids]);
}

poll_json(['ok' => false, 'error' => 'Unknown action'], 400);
