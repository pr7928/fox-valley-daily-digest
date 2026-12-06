<?php
/**
 * Token-protected queue hook for "Just Opened? Tell Us". Used by fox-valley-digest/new_in_town.py. Sends no email.
 * Actions: export (status new|held|published|rejected|all), published (public rows), set_status
 * (published|held|rejected|new, optional note), set_fields (address, link), verify_note, delete, purge_test, refresh.
 */
declare(strict_types=1);
require_once __DIR__ . '/newintown-lib.php';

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
    nit_init_schema($pdo);
} catch (Throwable $e) {
    poll_json(['ok' => false, 'error' => 'Database unavailable'], 500);
}
$id = (int)($body['id'] ?? 0);
$get = static function (PDO $pdo, int $id): ?array {
    $st = $pdo->prepare('SELECT * FROM newintown_posts WHERE id = ?');
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
};
$refresh = static function (PDO $pdo): void {
    try { nit_write_json($pdo); } catch (Throwable $e) { error_log('new in town json: ' . $e->getMessage()); }
};

if ($action === 'export') {
    $status = preg_replace('/[^a-z]/', '', (string)($body['status'] ?? 'new')) ?: 'new';
    if ($status === 'all') {
        $st = $pdo->query('SELECT * FROM newintown_posts ORDER BY id DESC LIMIT 2000');
        $rows = $st ? $st->fetchAll(PDO::FETCH_ASSOC) : [];
    } else {
        $st = $pdo->prepare('SELECT * FROM newintown_posts WHERE status = ? ORDER BY id ASC LIMIT 1000');
        $st->execute([$status]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
    $items = array_map('nit_admin_row', $rows);
    poll_json(['ok' => true, 'count' => count($items), 'posts' => $items]);
}
if ($action === 'published') {
    poll_json(['ok' => true, 'items' => nit_live_rows($pdo)]);
}
if ($action === 'set_status') {
    $status = (string)($body['status'] ?? '');
    if (!in_array($status, NIT_STATUSES, true)) poll_json(['ok' => false, 'error' => 'Bad status'], 400);
    if (!$get($pdo, $id)) poll_json(['ok' => false, 'error' => 'Not found'], 404);
    $note = vl_clean((string)($body['note'] ?? ''), 240) ?: null;
    $up = $pdo->prepare('UPDATE newintown_posts SET status = ?, hold_reason = ?, verify_note = COALESCE(?, verify_note),
        published_at = ' . ($status === 'published' ? 'NOW()' : 'NULL') . ' WHERE id = ?');
    $up->execute([$status, in_array($status, ['held', 'rejected'], true) ? $note : null, $status === 'published' ? $note : null, $id]);
    $refresh($pdo);
    poll_json(['ok' => true, 'post' => nit_admin_row($get($pdo, $id))]);
}
if ($action === 'set_fields') {
    if (!$get($pdo, $id)) poll_json(['ok' => false, 'error' => 'Not found'], 404);
    $address = vl_clean((string)($body['address'] ?? ''), NIT_ADDR_MAX);
    $linkRaw = vl_clean((string)($body['link'] ?? ''), NIT_URL_MAX);
    $link = $linkRaw === '' ? null : vl_safe_url($linkRaw);
    if ($linkRaw !== '' && $link === null) poll_json(['ok' => false, 'error' => 'Bad link'], 400);
    $up = $pdo->prepare('UPDATE newintown_posts SET address = ?, link = COALESCE(?, link) WHERE id = ?');
    $up->execute([$address !== '' ? $address : null, $link, $id]);
    $refresh($pdo);
    poll_json(['ok' => true, 'post' => nit_admin_row($get($pdo, $id))]);
}
if ($action === 'verify_note') {
    if (!$get($pdo, $id)) poll_json(['ok' => false, 'error' => 'Not found'], 404);
    $up = $pdo->prepare('UPDATE newintown_posts SET verify_note = ? WHERE id = ?');
    $up->execute([vl_clean((string)($body['note'] ?? ''), 400), $id]);
    poll_json(['ok' => true]);
}
if ($action === 'delete') {
    $st = $pdo->prepare('DELETE FROM newintown_posts WHERE id = ?');
    $st->execute([$id]);
    $refresh($pdo);
    poll_json(['ok' => true, 'deleted' => $st->rowCount()]);
}
if ($action === 'purge_test') {
    $n = (int)$pdo->exec("DELETE FROM newintown_posts WHERE is_test = 1");
    $refresh($pdo);
    poll_json(['ok' => true, 'deleted' => $n]);
}
if ($action === 'refresh') {
    try { poll_json(['ok' => true, 'count' => nit_write_json($pdo)]); } catch (Throwable $e) { poll_json(['ok' => false, 'error' => 'write failed'], 500); }
}
poll_json(['ok' => false, 'error' => 'Unknown action'], 400);
