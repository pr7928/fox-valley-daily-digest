<?php
/**
 * Token-protected moderation hook for Fox Valley Quiz Bowl. Sends no email.
 * POST JSON or form with header X-Pipeline-Token. Actions:
 *   export                    all rows (no hashes), newest first
 *   remove  {id, reason}      hide one entry from every leaderboard (status removed, row kept)
 *   restore {id}              put it back
 *   remove_name {nickname}    hide every entry with that exact nickname
 *   purge_removed             hard-delete rows WHERE status = 'removed' AND week = 1
 */
declare(strict_types=1);
require_once __DIR__ . '/quiz-bowl-lib.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    qb_json(['ok' => false, 'error' => 'POST required'], 405);
}
$cfg = poll_config();
$token = (string)($cfg['pipeline_token'] ?? '');
$given = (string)($_SERVER['HTTP_X_PIPELINE_TOKEN'] ?? '');
if ($token === '' || !hash_equals($token, $given)) {
    qb_json(['ok' => false, 'error' => 'Unauthorized'], 403);
}
$body = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($body)) {
    $body = $_POST;
}
$action = (string)($body['action'] ?? '');
try {
    $pdo = qb_db();
} catch (Throwable $e) {
    qb_json(['ok' => false, 'error' => 'Database unavailable'], 500);
}

if ($action === 'export') {
    $st = $pdo->query('SELECT id, week, school, team, nickname, score, total, seconds, status, note, created_at FROM quiz_bowl_scores ORDER BY id DESC LIMIT 5000');
    $rows = $st ? $st->fetchAll(PDO::FETCH_ASSOC) : [];
    qb_json(['ok' => true, 'count' => count($rows), 'entries' => $rows]);
}
if ($action === 'remove' || $action === 'restore') {
    $id = (int)($body['id'] ?? 0);
    if ($id <= 0) {
        qb_json(['ok' => false, 'error' => 'Missing id'], 400);
    }
    $status = $action === 'remove' ? 'removed' : 'ok';
    $note = $action === 'remove' ? mb_substr(trim((string)($body['reason'] ?? 'moderation')), 0, 120) : null;
    $st = $pdo->prepare('UPDATE quiz_bowl_scores SET status = ?, note = ? WHERE id = ?');
    $st->execute([$status, $note, $id]);
    qb_json(['ok' => true, 'updated' => $st->rowCount()]);
}
if ($action === 'remove_name') {
    $nick = trim((string)($body['nickname'] ?? ''));
    if ($nick === '') {
        qb_json(['ok' => false, 'error' => 'Missing nickname'], 400);
    }
    $st = $pdo->prepare("UPDATE quiz_bowl_scores SET status = 'removed', note = ? WHERE nickname = ?");
    $st->execute([mb_substr(trim((string)($body['reason'] ?? 'moderation')), 0, 120), $nick]);
    qb_json(['ok' => true, 'updated' => $st->rowCount()]);
}
if ($action === 'purge_removed') {
    $st = $pdo->prepare("DELETE FROM quiz_bowl_scores WHERE status = 'removed' AND week = 1");
    $st->execute();
    qb_json(['ok' => true, 'deleted' => $st->rowCount()]);
}
qb_json(['ok' => false, 'error' => 'Unknown action'], 400);
