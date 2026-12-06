<?php
/**
 * Token-protected queue hook for "Submit a Show". Used by fox-valley-digest/live_music.py. Sends no email.
 * Actions: export (status new|held|published|rejected|all), published (public rows), set_status
 * (published|held|rejected|new, optional note), set_fields (venue_id, venue, genre, cost, link), verify_note, delete,
 * purge_test, refresh.
 */
declare(strict_types=1);
require_once __DIR__ . '/livemusic-lib.php';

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
    lm_init_schema($pdo);
} catch (Throwable $e) {
    poll_json(['ok' => false, 'error' => 'Database unavailable'], 500);
}
$id = (int)($body['id'] ?? 0);
$get = static function (PDO $pdo, int $id): ?array {
    $st = $pdo->prepare('SELECT * FROM livemusic_posts WHERE id = ?');
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
};
$refresh = static function (PDO $pdo): void {
    try { lm_write_json($pdo); } catch (Throwable $e) { error_log('live music json: ' . $e->getMessage()); }
};

if ($action === 'export') {
    $status = preg_replace('/[^a-z]/', '', (string)($body['status'] ?? 'new')) ?: 'new';
    if ($status === 'all') {
        $st = $pdo->query('SELECT * FROM livemusic_posts ORDER BY id DESC LIMIT 2000');
        $rows = $st ? $st->fetchAll(PDO::FETCH_ASSOC) : [];
    } else {
        $st = $pdo->prepare('SELECT * FROM livemusic_posts WHERE status = ? ORDER BY id ASC LIMIT 1000');
        $st->execute([$status]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
    $items = array_map('lm_admin_row', $rows);
    poll_json(['ok' => true, 'count' => count($items), 'posts' => $items]);
}
if ($action === 'published') {
    poll_json(['ok' => true, 'items' => lm_live_rows($pdo)]);
}
if ($action === 'set_status') {
    $status = (string)($body['status'] ?? '');
    if (!in_array($status, LM_STATUSES, true)) poll_json(['ok' => false, 'error' => 'Bad status'], 400);
    if (!$get($pdo, $id)) poll_json(['ok' => false, 'error' => 'Not found'], 404);
    $note = vl_clean((string)($body['note'] ?? ''), 240) ?: null;
    $up = $pdo->prepare('UPDATE livemusic_posts SET status = ?, hold_reason = ?, verify_note = COALESCE(?, verify_note),
        published_at = ' . ($status === 'published' ? 'NOW()' : 'NULL') . ' WHERE id = ?');
    $up->execute([$status, in_array($status, ['held', 'rejected'], true) ? $note : null, $status === 'published' ? $note : null, $id]);
    $refresh($pdo);
    poll_json(['ok' => true, 'post' => lm_admin_row($get($pdo, $id))]);
}
if ($action === 'set_fields') {
    if (!$get($pdo, $id)) poll_json(['ok' => false, 'error' => 'Not found'], 404);
    $venueId = preg_replace('/[^a-z0-9-]/', '', strtolower(trim((string)($body['venue_id'] ?? '')))) ?: '';
    $venue = vl_clean((string)($body['venue'] ?? ''), LM_VENUE_MAX);
    $genre = vl_clean((string)($body['genre'] ?? ''), LM_GENRE_MAX);
    $cost = vl_clean((string)($body['cost'] ?? ''), LM_COST_MAX);
    $linkRaw = vl_clean((string)($body['link'] ?? ''), LM_URL_MAX);
    $link = $linkRaw === '' ? null : vl_safe_url($linkRaw);
    if ($linkRaw !== '' && $link === null) poll_json(['ok' => false, 'error' => 'Bad link'], 400);
    $up = $pdo->prepare('UPDATE livemusic_posts SET venue_id = COALESCE(?, venue_id), venue_name = COALESCE(?, venue_name),
        genre = COALESCE(?, genre), cost = COALESCE(?, cost), link = COALESCE(?, link) WHERE id = ?');
    $up->execute([$venueId !== '' ? $venueId : null, $venue !== '' ? $venue : null, $genre !== '' ? $genre : null,
        $cost !== '' ? $cost : null, $link, $id]);
    $refresh($pdo);
    poll_json(['ok' => true, 'post' => lm_admin_row($get($pdo, $id))]);
}
if ($action === 'verify_note') {
    if (!$get($pdo, $id)) poll_json(['ok' => false, 'error' => 'Not found'], 404);
    $up = $pdo->prepare('UPDATE livemusic_posts SET verify_note = ? WHERE id = ?');
    $up->execute([vl_clean((string)($body['note'] ?? ''), 400), $id]);
    poll_json(['ok' => true]);
}
if ($action === 'delete') {
    $st = $pdo->prepare('DELETE FROM livemusic_posts WHERE id = ?');
    $st->execute([$id]);
    $refresh($pdo);
    poll_json(['ok' => true, 'deleted' => $st->rowCount()]);
}
if ($action === 'purge_test') {
    $n = (int)$pdo->exec("DELETE FROM livemusic_posts WHERE is_test = 1");
    $refresh($pdo);
    poll_json(['ok' => true, 'deleted' => $n]);
}
if ($action === 'refresh') {
    try { poll_json(['ok' => true, 'count' => lm_write_json($pdo)]); } catch (Throwable $e) { poll_json(['ok' => false, 'error' => 'write failed'], 500); }
}
poll_json(['ok' => false, 'error' => 'Unknown action'], 400);
