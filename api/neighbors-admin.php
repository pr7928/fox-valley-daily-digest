<?php
/**
 * Token-protected moderation hook for the Community Board.
 * Used by fox-valley-digest/neighbors_queue.py and the daily build. Sends no email.
 * Actions: export, messages, message_status, published, set_status (optional alt for a photo), photo_fetch,
 *          reject_photo, flag_photo, publish_photo, reunited, refresh, purge_test.
 */
declare(strict_types=1);
require __DIR__ . '/neighbors-lib.php';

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
    nb_init_schema($pdo);
} catch (Throwable $e) {
    poll_json(['ok' => false, 'error' => 'Database unavailable'], 500);
}

function nb_admin_row(array $r): array {
    $pub = nb_public_row($r, poll_now());
    return $pub + [
        'status' => (string)$r['status'],
        'hold_reason' => (string)($r['hold_reason'] ?? ''),
        'photo_status' => (string)($r['photo_status'] ?? 'none'),
        'contact_mode' => (string)($r['contact_mode'] ?? ''),
        'phone_private' => (string)($r['phone'] ?? ''),
        'email' => (string)$r['email'],
        'report_count' => (int)$r['report_count'],
        'geocode_status' => (string)($r['geocode_status'] ?? ''),
        'created_at' => (string)$r['created_at'],
        'expires_at' => (string)$r['expires_at'],
    ];
}

function nb_sync_photo(PDO $pdo, int $id, bool $publish, string $alt = ''): void {
    $st = $pdo->prepare('SELECT board, title, status, photo, photo_status FROM neighbors_posts WHERE id = ?');
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row || ($row['photo_status'] ?? 'none') === 'none') {
        return;
    }
    $meta = json_decode((string)($row['photo'] ?? ''), true) ?: [];
    if ($alt === '' && (string)($row['board'] ?? '') === 'shoutout') {
        $name = trim((string)($row['title'] ?? ''));
        $alt = 'Photo shared with the Shout-Out for ' . ($name !== '' ? $name : 'this post');
    }
    if ($alt !== '') {
        $meta['alt'] = mb_substr(trim(strip_tags($alt)), 0, 160);
    }
    if ($publish) {
        $pub = nb_publish_photo($id, $meta);
        if ($pub) {
            if ((string)$row['status'] === 'published') {
                $pdo->prepare("UPDATE neighbors_posts SET photo = ?, photo_status = 'published', hold_reason = NULL WHERE id = ?")
                    ->execute([json_encode($pub, JSON_UNESCAPED_SLASHES), $id]);
            } else {
                $pdo->prepare("UPDATE neighbors_posts SET photo = ?, photo_status = 'published' WHERE id = ?")
                    ->execute([json_encode($pub, JSON_UNESCAPED_SLASHES), $id]);
            }
        }
    } else {
        nb_unpublish_photo($id);
        $pdo->prepare("UPDATE neighbors_posts SET photo_status = 'held' WHERE id = ? AND photo_status = 'published'")->execute([$id]);
    }
}

nb_expire($pdo);

if ($action === 'export') {
    $status = preg_replace('/[^a-z-]/', '', (string)($body['status'] ?? 'queue')) ?: 'queue';
    $days = max(1, min(365, (int)($body['days'] ?? 30)));
    if ($status === 'queue') {
        $st = $pdo->prepare("SELECT * FROM neighbors_posts WHERE status = 'held' OR photo_status = 'held' OR created_at >= (NOW() - INTERVAL ? DAY) ORDER BY created_at DESC LIMIT 500");
        $st->execute([$days]);
    } elseif ($status === 'all') {
        $st = $pdo->query('SELECT * FROM neighbors_posts ORDER BY created_at DESC LIMIT 2000');
    } else {
        $st = $pdo->prepare('SELECT * FROM neighbors_posts WHERE status = ? ORDER BY created_at DESC LIMIT 1000');
        $st->execute([$status]);
    }
    $rows = array_map('nb_admin_row', $st->fetchAll(PDO::FETCH_ASSOC));
    poll_json(['ok' => true, 'count' => count($rows), 'items' => $rows]);
}

if ($action === 'messages') {
    $st = $pdo->query("SELECT m.*, p.title AS post_title, p.email AS owner_email, p.phone AS owner_phone FROM neighbors_messages m LEFT JOIN neighbors_posts p ON p.id = m.post_id WHERE m.status = 'new' OR m.created_at >= (NOW() - INTERVAL 14 DAY) ORDER BY m.created_at DESC LIMIT 500");
    poll_json(['ok' => true, 'items' => $st->fetchAll(PDO::FETCH_ASSOC)]);
}

if ($action === 'message_status') {
    $id = (int)($body['id'] ?? 0);
    $status = (string)($body['status'] ?? '');
    if ($id <= 0 || !in_array($status, ['new', 'passed', 'spam'], true)) {
        poll_json(['ok' => false, 'error' => 'id and status (new|passed|spam) required'], 400);
    }
    $pdo->prepare('UPDATE neighbors_messages SET status = ? WHERE id = ?')->execute([$status, $id]);
    poll_json(['ok' => true, 'id' => $id, 'status' => $status]);
}

if ($action === 'published') {
    poll_json(['ok' => true, 'items' => nb_live_rows($pdo, poll_now())]);
}

if ($action === 'set_status') {
    $id = (int)($body['id'] ?? 0);
    $status = (string)($body['status'] ?? '');
    if ($id <= 0 || !in_array($status, ['published', 'held', 'removed'], true)) {
        poll_json(['ok' => false, 'error' => 'id and status (published|held|removed) required'], 400);
    }
    $st = $pdo->prepare('SELECT id FROM neighbors_posts WHERE id = ?');
    $st->execute([$id]);
    if (!$st->fetchColumn()) {
        poll_json(['ok' => false, 'error' => 'not found', 'id' => $id], 404);
    }
    try {
        // Decide in PHP: comparing a bound parameter to a literal in SQL fails with "Illegal mix of collations" on this server.
        if ($status === 'published') {
            $pdo->prepare('UPDATE neighbors_posts SET status = ?, hold_reason = NULL WHERE id = ?')->execute([$status, $id]);
        } else {
            $pdo->prepare('UPDATE neighbors_posts SET status = ? WHERE id = ?')->execute([$status, $id]);
        }
    } catch (Throwable $e) {
        error_log('neighbors set_status failed: ' . $e->getMessage());
        poll_json(['ok' => false, 'error' => 'database update failed: ' . ($e instanceof PDOException ? (string)($e->errorInfo[2] ?? $e->getCode()) : get_class($e))], 500);
    }
    try {
        nb_sync_photo($pdo, $id, $status === 'published' && empty($body['keep_photo_held']), (string)($body['alt'] ?? ''));
    } catch (Throwable $e) {
        error_log('neighbors photo sync failed: ' . $e->getMessage());
    }
    poll_json(['ok' => true, 'id' => $id, 'status' => $status, 'live' => nb_write_json($pdo)]);
}

/* Screening copy of a held photo (private web-size JPEG, base64) so the reviewer can look at it. */
if ($action === 'photo_fetch') {
    $id = (int)($body['id'] ?? 0);
    $st = $pdo->prepare('SELECT photo_status FROM neighbors_posts WHERE id = ?');
    $st->execute([$id]);
    $ps = $st->fetchColumn();
    if ($ps === false) {
        poll_json(['ok' => false, 'error' => 'not found', 'id' => $id], 404);
    }
    if (!in_array((string)$ps, ['held', 'flagged', 'published'], true)) {
        poll_json(['ok' => false, 'error' => 'no photo on file', 'photo_status' => (string)$ps], 404);
    }
    $file = nb_private_dir() . '/' . $id . '.jpg';
    if (!is_file($file)) {
        poll_json(['ok' => false, 'error' => 'no photo on file', 'photo_status' => (string)$ps], 404);
    }
    poll_json(['ok' => true, 'id' => $id, 'photo_status' => (string)$ps, 'jpg_b64' => base64_encode((string)file_get_contents($file))]);
}

/* Photo failed screening: delete its files and keep the post (the text is still reviewed on its own). */
if ($action === 'reject_photo') {
    $id = (int)($body['id'] ?? 0);
    $st = $pdo->prepare('SELECT photo_status FROM neighbors_posts WHERE id = ?');
    $st->execute([$id]);
    $ps = $st->fetchColumn();
    if ($ps === false) {
        poll_json(['ok' => false, 'error' => 'not found', 'id' => $id], 404);
    }
    if (!in_array($ps, ['held', 'published', 'flagged'], true)) {
        poll_json(['ok' => false, 'error' => 'no photo to reject', 'photo_status' => (string)$ps], 409);
    }
    $removed = nb_reject_photo($pdo, $id, (string)($body['reason'] ?? 'other'));
    poll_json(['ok' => true, 'id' => $id, 'files_removed' => $removed, 'live' => nb_write_json($pdo)]);
}


/* Mark a held photo as flagged (nudity/explicit). Files stay private; the post text is unchanged. */
if ($action === 'flag_photo') {
    $id = (int)($body['id'] ?? 0);
    $reason = preg_replace('/[^a-z0-9 _-]/i', '', (string)($body['reason'] ?? 'nudity')) ?: 'nudity';
    $reason = mb_substr($reason, 0, 40);
    $st = $pdo->prepare('SELECT photo_status, status FROM neighbors_posts WHERE id = ?');
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        poll_json(['ok' => false, 'error' => 'not found', 'id' => $id], 404);
    }
    if (!in_array((string)$row['photo_status'], ['held', 'flagged'], true)) {
        poll_json(['ok' => false, 'error' => 'no held photo to flag', 'photo_status' => (string)$row['photo_status']], 409);
    }
    $note = mb_substr('photo flagged: ' . $reason, 0, 250);
    $pdo->prepare("UPDATE neighbors_posts SET photo_status = 'flagged', hold_reason = ? WHERE id = ?")
        ->execute([$note, $id]);
    poll_json(['ok' => true, 'id' => $id, 'photo_status' => 'flagged', 'reason' => $reason, 'live' => nb_write_json($pdo)]);
}

/* Publish a held or flagged photo on an already-published post (after screening). */
if ($action === 'publish_photo') {
    $id = (int)($body['id'] ?? 0);
    $st = $pdo->prepare('SELECT status, photo_status FROM neighbors_posts WHERE id = ?');
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        poll_json(['ok' => false, 'error' => 'not found', 'id' => $id], 404);
    }
    if ((string)$row['status'] !== 'published') {
        poll_json(['ok' => false, 'error' => 'post is not published', 'status' => (string)$row['status']], 409);
    }
    if (!in_array((string)$row['photo_status'], ['held', 'flagged'], true)) {
        poll_json(['ok' => false, 'error' => 'no photo to publish', 'photo_status' => (string)$row['photo_status']], 409);
    }
    try {
        nb_sync_photo($pdo, $id, true, (string)($body['alt'] ?? ''));
    } catch (Throwable $e) {
        error_log('neighbors publish_photo failed: ' . $e->getMessage());
        poll_json(['ok' => false, 'error' => 'photo publish failed'], 500);
    }
    poll_json(['ok' => true, 'id' => $id, 'live' => nb_write_json($pdo)]);
}

if ($action === 'reunited') {
    $id = (int)($body['id'] ?? 0);
    $exp = poll_now()->modify('+' . NB_REUNITED_DAYS . ' days')->format('Y-m-d H:i:s');
    $st = $pdo->prepare("UPDATE neighbors_posts SET reunited_at = NOW(), expires_at = ? WHERE id = ? AND board = 'pet'");
    $st->execute([$exp, $id]);
    if ($st->rowCount() < 1) {
        poll_json(['ok' => false, 'error' => 'not a pet post'], 404);
    }
    poll_json(['ok' => true, 'id' => $id, 'live' => nb_write_json($pdo)]);
}

if ($action === 'refresh') {
    poll_json(['ok' => true, 'live' => nb_write_json($pdo)]);
}

if ($action === 'purge_test') {
    $where = "title LIKE 'TEST:%' OR title LIKE '[test]%' OR message LIKE 'TEST:%' OR message LIKE '[test]%'";
    $ids = array_map('intval', $pdo->query("SELECT id FROM neighbors_posts WHERE $where")->fetchAll(PDO::FETCH_COLUMN));
    foreach ($ids as $id) {
        nb_delete_photo($id);
    }
    if ($ids) {
        $in = implode(',', $ids);
        $pdo->exec("DELETE FROM neighbors_messages WHERE post_id IN ($in)");
    }
    $pdo->exec("DELETE FROM neighbors_messages WHERE message LIKE 'TEST:%' OR message LIKE '[test]%'");
    $del = $pdo->prepare("DELETE FROM neighbors_posts WHERE $where");
    $del->execute();
    poll_json(['ok' => true, 'removed' => $del->rowCount(), 'live' => nb_write_json($pdo)]);
}

poll_json(['ok' => false, 'error' => 'Unknown action'], 400);
