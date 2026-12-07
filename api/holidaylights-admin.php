<?php
/**
 * Token-protected queue hook for the Holiday Lights map. Used by fox-valley-digest/holiday_lights.py. Sends no email.
 * Actions: export (status new|held|published|rejected|removed|all), published, set_status (published|held|rejected|new|removed,
 * optional note), set_fields (label text fields), geocode (re-place a listing), photo (private thumbnail as base64 for review),
 * delete, purge_test, refresh, reports (status new|resolved|all), report_status (resolved|new, note), report_delete.
 */
declare(strict_types=1);
require_once __DIR__ . '/holidaylights-lib.php';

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
    hl_init_schema($pdo);
} catch (Throwable $e) {
    poll_json(['ok' => false, 'error' => 'Database unavailable'], 500);
}
$id = (int)($body['id'] ?? 0);
$get = static function (PDO $pdo, int $id): ?array {
    $st = $pdo->prepare('SELECT * FROM holiday_lights WHERE id = ?');
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
};
$refresh = static function (PDO $pdo): void {
    try { hl_write_json($pdo); } catch (Throwable $e) { error_log('holiday lights json: ' . $e->getMessage()); }
};

if ($action === 'export') {
    $status = preg_replace('/[^a-z]/', '', (string)($body['status'] ?? 'new')) ?: 'new';
    if ($status === 'all') {
        $st = $pdo->query('SELECT * FROM holiday_lights ORDER BY id DESC LIMIT 2000');
        $rows = $st ? $st->fetchAll(PDO::FETCH_ASSOC) : [];
    } else {
        $st = $pdo->prepare('SELECT * FROM holiday_lights WHERE status = ? ORDER BY id ASC LIMIT 1000');
        $st->execute([$status]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
    $items = array_map('hl_admin_row', $rows);
    poll_json(['ok' => true, 'count' => count($items), 'posts' => $items]);
}
if ($action === 'published') {
    poll_json(['ok' => true, 'items' => hl_live_rows($pdo)]);
}
if ($action === 'set_status') {
    $status = (string)($body['status'] ?? '');
    if (!in_array($status, HL_STATUSES, true)) poll_json(['ok' => false, 'error' => 'Bad status'], 400);
    $row = $get($pdo, $id);
    if (!$row) poll_json(['ok' => false, 'error' => 'Not found'], 404);
    $note = vl_clean((string)($body['note'] ?? ''), 240) ?: null;
    if ($status === 'published') {
        if ($row['lat'] === null) poll_json(['ok' => false, 'error' => 'No map location yet. Run geocode first.'], 400);
        if (!empty($row['photo_ref'])) { try { hl_publish_photo((string)$row['photo_ref']); } catch (Throwable $e) { poll_json(['ok' => false, 'error' => 'Photo could not be published'], 500); } }
    } elseif (!empty($row['photo_ref']) && in_array($status, ['held', 'new'], true)) {
        hl_unpublish_photo((string)$row['photo_ref']);
    }
    if (in_array($status, ['rejected', 'removed'], true)) {
        hl_take_down($pdo, $row, $status, $note);
        poll_json(['ok' => true, 'post' => hl_admin_row($get($pdo, $id))]);
    }
    $up = $pdo->prepare('UPDATE holiday_lights SET status = ?, hold_reason = ?, verify_note = COALESCE(?, verify_note),
        published_at = ' . ($status === 'published' ? 'NOW()' : 'NULL') . ' WHERE id = ?');
    $up->execute([$status, $status === 'held' ? $note : null, $status === 'published' ? $note : null, $id]);
    $refresh($pdo);
    poll_json(['ok' => true, 'post' => hl_admin_row($get($pdo, $id))]);
}
if ($action === 'set_fields') {
    $row = $get($pdo, $id);
    if (!$row) poll_json(['ok' => false, 'error' => 'Not found'], 404);
    $desc = vl_clean((string)($body['description'] ?? $row['description']), HL_DESC_MAX);
    $view = vl_clean((string)($body['viewing'] ?? $row['viewing']), HL_VIEW_MAX);
    $pdo->prepare('UPDATE holiday_lights SET description = ?, viewing = ? WHERE id = ?')->execute([$desc, $view, $id]);
    $refresh($pdo);
    poll_json(['ok' => true, 'post' => hl_admin_row($get($pdo, $id))]);
}
if ($action === 'geocode') {
    $row = $get($pdo, $id);
    if (!$row) poll_json(['ok' => false, 'error' => 'Not found'], 404);
    if ((string)$row['mode'] === 'hood') poll_json(['ok' => false, 'error' => 'A neighborhood is placed by the outline its submitter drew, so there is nothing to geocode.'], 422);
    $line = (string)($row['mode'] === 'exact' ? $row['address'] : $row['street']);
    $geo = hl_geocode($pdo, (string)$row['mode'], $line, (string)$row['town'], (string)($row['cross_street'] ?? ''));
    if (!$geo['ok']) poll_json(['ok' => false, 'error' => $geo['code'] . ': ' . $geo['message']], 422);
    $pdo->prepare('UPDATE holiday_lights SET lat = ?, lng = ?, precision_kind = ?, geo_town = ? WHERE id = ?')
        ->execute([$geo['lat'], $geo['lng'], $geo['precision'], $geo['town'], $id]);
    $refresh($pdo);
    poll_json(['ok' => true, 'post' => hl_admin_row($get($pdo, $id))]);
}
if ($action === 'photo') {
    $row = $get($pdo, $id);
    if (!$row || empty($row['photo_ref'])) poll_json(['ok' => false, 'error' => 'No photo'], 404);
    [$web, $thumb] = hl_private_paths((string)$row['photo_ref']);
    $path = is_file($web) ? $web : $thumb;
    if (!is_file($path)) poll_json(['ok' => false, 'error' => 'Photo file missing'], 404);
    poll_json(['ok' => true, 'mime' => 'image/jpeg', 'b64' => base64_encode((string)file_get_contents($path))]);
}
if ($action === 'delete') {
    $row = $get($pdo, $id);
    if ($row) hl_delete_photo($row['photo_ref'] ?? null);
    $st = $pdo->prepare('DELETE FROM holiday_lights WHERE id = ?');
    $st->execute([$id]);
    $refresh($pdo);
    poll_json(['ok' => true, 'deleted' => $st->rowCount()]);
}
if ($action === 'purge_test') {
    $n = 0;
    foreach ($pdo->query('SELECT id, photo_ref FROM holiday_lights WHERE is_test = 1')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        hl_delete_photo($r['photo_ref'] ?? null);
        $d = $pdo->prepare('DELETE FROM holiday_lights WHERE id = ?'); $d->execute([(int)$r['id']]); $n += $d->rowCount();
    }
    $m = $pdo->exec('DELETE FROM holiday_light_reports WHERE is_test = 1');
    $refresh($pdo);
    poll_json(['ok' => true, 'deleted' => $n, 'reports_deleted' => (int)$m]);
}
if ($action === 'refresh') {
    poll_json(['ok' => true, 'count' => hl_write_json($pdo)]);
}
if ($action === 'reports') {
    $status = preg_replace('/[^a-z]/', '', (string)($body['status'] ?? 'new')) ?: 'new';
    if ($status === 'all') {
        $rows = $pdo->query('SELECT * FROM holiday_light_reports ORDER BY id DESC LIMIT 1000')->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $st = $pdo->prepare('SELECT * FROM holiday_light_reports WHERE status = ? ORDER BY id ASC LIMIT 1000');
        $st->execute([$status]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
    $out = [];
    foreach ($rows as $r) {
        $out[] = ['num' => (int)$r['id'], 'ref' => (string)$r['ref'], 'reason' => (string)$r['reason'], 'details' => (string)$r['details'],
                  'contact_email' => (string)($r['contact_email'] ?? ''), 'status' => (string)$r['status'], 'note' => (string)($r['note'] ?? ''),
                  'is_test' => (int)$r['is_test'] === 1, 'created_at' => (string)$r['created_at']];
    }
    poll_json(['ok' => true, 'count' => count($out), 'reports' => $out]);
}
if ($action === 'report_status') {
    $status = (string)($body['status'] ?? '');
    if (!in_array($status, ['new', 'resolved'], true)) poll_json(['ok' => false, 'error' => 'Bad status'], 400);
    $note = vl_clean((string)($body['note'] ?? ''), 240) ?: null;
    $st = $pdo->prepare('UPDATE holiday_light_reports SET status = ?, note = ? WHERE id = ?');
    $st->execute([$status, $note, $id]);
    poll_json(['ok' => true, 'updated' => $st->rowCount()]);
}
if ($action === 'report_delete') {
    $st = $pdo->prepare('DELETE FROM holiday_light_reports WHERE id = ?');
    $st->execute([$id]);
    poll_json(['ok' => true, 'deleted' => $st->rowCount()]);
}
poll_json(['ok' => false, 'error' => 'Unknown action'], 400);
