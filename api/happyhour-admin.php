<?php
/**
 * Token-protected queue hook for Golden Hour on the Fox owner submissions. Used by fox-valley-digest/happy_hour.py. Sends no email.
 * Actions: stats, export (status held|approved|rejected|all), get, set_status (approved|held|rejected, note), delete, purge_test, purge_preview.
 * Submissions are leads only: `approved` means a person checked it against the venue's own source and added it to data/happy_hour.json.
 * While HAPPYHOUR_PREVIEW_ONLY nothing can be approved (set_status approved -> 409).
 */
declare(strict_types=1);
require_once __DIR__ . '/happyhour-lib.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') poll_json(['ok' => false, 'error' => 'POST required'], 405);
$token = (string)(poll_config()['pipeline_token'] ?? '');
if ($token === '' || !hash_equals($token, (string)($_SERVER['HTTP_X_PIPELINE_TOKEN'] ?? ''))) poll_json(['ok' => false, 'error' => 'Unauthorized'], 403);
$body = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($body)) $body = $_POST;
$action = (string)($body['action'] ?? '');
try {
    $pdo = poll_db();
    happyhour_init_schema($pdo);
} catch (Throwable $e) {
    poll_json(['ok' => false, 'error' => 'Database unavailable'], 500);
}
$id = (int)($body['id'] ?? 0);
$get = static function (PDO $pdo, int $id): ?array {
    $st = $pdo->prepare('SELECT * FROM happyhour_submissions WHERE id = ?');
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
};

if ($action === 'stats') {
    $o = ['preview_only' => HAPPYHOUR_PREVIEW_ONLY, 'webhook_enabled' => HAPPYHOUR_WEBHOOK_ENABLED, 'ntfy_enabled' => HAPPYHOUR_NTFY_ENABLED, 'feed_enabled' => HAPPYHOUR_FEED_ENABLED];
    foreach ($pdo->query('SELECT status, COUNT(*) c FROM happyhour_submissions GROUP BY status')->fetchAll(PDO::FETCH_ASSOC) as $r) $o['status_' . $r['status']] = (int)$r['c'];
    $o['preview_rows'] = (int)$pdo->query('SELECT COUNT(*) FROM happyhour_submissions WHERE is_preview = 1')->fetchColumn();
    $o['test_rows'] = (int)$pdo->query('SELECT COUNT(*) FROM happyhour_submissions WHERE is_test = 1')->fetchColumn();
    poll_json(['ok' => true] + $o);
}
if ($action === 'export') {
    $status = preg_replace('/[^a-z_]/', '', (string)($body['status'] ?? 'held')) ?: 'held';
    if ($status === 'all') {
        $st = $pdo->query('SELECT * FROM happyhour_submissions ORDER BY id DESC LIMIT 2000');
        $rows = $st ? $st->fetchAll(PDO::FETCH_ASSOC) : [];
    } else {
        $st = $pdo->prepare('SELECT * FROM happyhour_submissions WHERE status = ? ORDER BY id ASC LIMIT 1000');
        $st->execute([$status]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
    $items = array_map('happyhour_admin_row', $rows);
    poll_json(['ok' => true, 'count' => count($items), 'posts' => $items]);
}
if ($action === 'get') {
    $r = $get($pdo, $id);
    if (!$r) poll_json(['ok' => false, 'error' => 'Not found'], 404);
    poll_json(['ok' => true, 'post' => happyhour_admin_row($r)]);
}
if ($action === 'set_status') {
    $status = (string)($body['status'] ?? '');
    if (!in_array($status, HAPPYHOUR_STATUSES, true)) poll_json(['ok' => false, 'error' => 'Bad status'], 400);
    $r = $get($pdo, $id);
    if (!$r) poll_json(['ok' => false, 'error' => 'Not found'], 404);
    $note = vl_clean((string)($body['note'] ?? ''), 240) ?: null;
    $force = !empty($body['force']);
    if ($status === 'approved') {
        if (HAPPYHOUR_PREVIEW_ONLY) poll_json(['ok' => false, 'error' => 'private preview: nothing can be approved until the feature is switched on (HAPPYHOUR_PREVIEW_ONLY)'], 409);
        if ((int)$r['is_test'] === 1 && !$force) poll_json(['ok' => false, 'error' => 'this is a TEST row; it cannot be approved'], 409);
        if ($note === null) poll_json(['ok' => false, 'error' => 'give a --note saying where you verified it (the venue’s own page, menu or post)'], 409);
        $pdo->prepare("UPDATE happyhour_submissions SET status = 'approved', decided_at = NOW(), hold_reason = NULL, verify_note = ? WHERE id = ?")->execute([$note, $id]);
    } else {
        $pdo->prepare('UPDATE happyhour_submissions SET status = ?, decided_at = ' . ($status === 'held' ? 'NULL' : 'NOW()') . ', hold_reason = ?, verify_note = COALESCE(?, verify_note) WHERE id = ?')
            ->execute([$status, $status === 'held' ? ($note ?? 'on hold') : null, $note, $id]);
    }
    poll_json(['ok' => true, 'id' => $id, 'status' => (string)$get($pdo, $id)['status']]);
}
if ($action === 'delete') {
    $r = $get($pdo, $id);
    if ($r) $pdo->prepare('DELETE FROM happyhour_submissions WHERE id = ?')->execute([$id]);
    poll_json(['ok' => true, 'deleted' => $r ? 1 : 0]);
}
if ($action === 'purge_test' || $action === 'purge_preview') {
    $col = $action === 'purge_test' ? 'is_test' : 'is_preview';
    $n = $pdo->exec("DELETE FROM happyhour_submissions WHERE $col = 1");
    poll_json(['ok' => true, 'deleted' => (int)$n]);
}
poll_json(['ok' => false, 'error' => 'Unknown action'], 400);
