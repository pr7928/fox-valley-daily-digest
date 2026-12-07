<?php
/**
 * Token-protected admin hook for Fox Valley School Sports fan reports. Used by fox-valley-digest/sports_hub.py. Sends nothing.
 * Actions: stats, export (status published|held|hidden|rejected|all), get, set_status (published|held|hidden|rejected, note),
 *          correct (home_score, away_score, period?, note?), delete, purge_test, purge_preview.
 */
declare(strict_types=1);
require_once __DIR__ . '/sports-lib.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') poll_json(['ok' => false, 'error' => 'POST required'], 405);
$token = (string)(poll_config()['pipeline_token'] ?? '');
if ($token === '' || !hash_equals($token, (string)($_SERVER['HTTP_X_PIPELINE_TOKEN'] ?? ''))) poll_json(['ok' => false, 'error' => 'Unauthorized'], 403);
$body = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($body)) $body = $_POST;
$action = (string)($body['action'] ?? '');
try {
    $pdo = poll_db();
    sports_init_schema($pdo);
} catch (Throwable $e) {
    poll_json(['ok' => false, 'error' => 'Database unavailable'], 500);
}
$id = (int)($body['id'] ?? 0);
set_exception_handler(static function (Throwable $e): void { error_log('sports-admin: ' . $e->getMessage()); poll_json(['ok' => false, 'error' => 'server error: ' . get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 160)], 500); });
$get = static function (PDO $pdo, int $id): ?array {
    $st = $pdo->prepare('SELECT * FROM sports_reports WHERE id = ?');
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
};
if ($action === 'stats') {
    $o = ['preview_only' => SPORTS_PREVIEW_ONLY, 'webhook_enabled' => SPORTS_WEBHOOK_ENABLED, 'ntfy_enabled' => SPORTS_NTFY_ENABLED, 'games_index' => count(sports_games())];
    foreach ($pdo->query('SELECT status, COUNT(*) c FROM sports_reports GROUP BY status')->fetchAll(PDO::FETCH_ASSOC) as $r) $o['status_' . $r['status']] = (int)$r['c'];
    $o['preview_rows'] = (int)$pdo->query('SELECT COUNT(*) FROM sports_reports WHERE is_preview = 1')->fetchColumn();
    $o['test_rows'] = (int)$pdo->query('SELECT COUNT(*) FROM sports_reports WHERE is_test = 1')->fetchColumn();
    poll_json(['ok' => true] + $o);
}
if ($action === 'export') {
    $status = preg_replace('/[^a-z]/', '', (string)($body['status'] ?? 'held')) ?: 'held';
    if ($status === 'all') {
        $rows = $pdo->query('SELECT * FROM sports_reports ORDER BY id DESC LIMIT 2000')->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } else {
        $st = $pdo->prepare('SELECT * FROM sports_reports WHERE status = ? ORDER BY id DESC LIMIT 1000');
        $st->execute([$status]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
    $items = array_map('sports_admin_row', $rows);
    poll_json(['ok' => true, 'count' => count($items), 'reports' => $items]);
}
if ($action === 'get') {
    $r = $get($pdo, $id);
    if (!$r) poll_json(['ok' => false, 'error' => 'Not found'], 404);
    poll_json(['ok' => true, 'report' => sports_admin_row($r)]);
}
if ($action === 'set_status') {
    $status = (string)($body['status'] ?? '');
    if (!in_array($status, SPORTS_STATUSES, true)) poll_json(['ok' => false, 'error' => 'Bad status'], 400);
    if (!$get($pdo, $id)) poll_json(['ok' => false, 'error' => 'Not found'], 404);
    $note = vl_clean((string)($body['note'] ?? ''), 240) ?: null;
    $pdo->prepare('UPDATE sports_reports SET status = ?, admin_note = COALESCE(?, admin_note), updated_ts = ? WHERE id = ?')->execute([$status, $note, time(), $id]);
    if ($status === 'published') $pdo->prepare('UPDATE sports_reports SET hold_reason = NULL WHERE id = ?')->execute([$id]);
    poll_json(['ok' => true, 'id' => $id, 'status' => $status]);
}
if ($action === 'correct') {
    if (!$get($pdo, $id)) poll_json(['ok' => false, 'error' => 'Not found'], 404);
    $h = (int)($body['home_score'] ?? -1); $a = (int)($body['away_score'] ?? -1);
    if ($h < 0 || $a < 0 || $h > SPORTS_SCORE_MAX || $a > SPORTS_SCORE_MAX) poll_json(['ok' => false, 'error' => 'Bad score'], 400);
    $period = (string)($body['period'] ?? '');
    if ($period !== '' && !in_array($period, SPORTS_PERIODS, true)) poll_json(['ok' => false, 'error' => 'Bad period'], 400);
    $note = vl_clean((string)($body['note'] ?? ''), 240) ?: null;
    $cur = $get($pdo, $id);
    $pdo->prepare('UPDATE sports_reports SET home_score = ?, away_score = ?, period = ?, corrected = 1, admin_note = COALESCE(?, admin_note), updated_ts = ? WHERE id = ?')
        ->execute([$h, $a, $period !== '' ? $period : (string)$cur['period'], $note, time(), $id]);
    poll_json(['ok' => true, 'id' => $id, 'report' => sports_admin_row($get($pdo, $id))]);
}
if ($action === 'delete') {
    $r = $get($pdo, $id);
    if ($r) $pdo->prepare('DELETE FROM sports_reports WHERE id = ?')->execute([$id]);
    poll_json(['ok' => true, 'deleted' => $r ? 1 : 0]);
}
if ($action === 'purge_test' || $action === 'purge_preview') {
    $col = $action === 'purge_test' ? 'is_test' : 'is_preview';
    $n = $pdo->exec("DELETE FROM sports_reports WHERE $col = 1");
    poll_json(['ok' => true, 'deleted' => (int)$n]);
}
poll_json(['ok' => false, 'error' => 'Unknown action'], 400);
