<?php
/**
 * Token-protected moderation hook for Real Estate listings.
 * Used by fox-valley-digest/realestate_queue.py and the daily build. Sends no email.
 * Actions: export, published, set_status, refresh, purge_test.
 */
declare(strict_types=1);
require __DIR__ . '/realestate-lib.php';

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
    realestate_init_schema($pdo);
} catch (Throwable $e) {
    poll_json(['ok' => false, 'error' => 'Database unavailable'], 500);
}

function realestate_admin_row(array $r): array {
    return realestate_public_row($r) + [
        'status' => (string)$r['status'],
        'hold_reason' => (string)($r['hold_reason'] ?? ''),
        'email' => (string)$r['email'],
        'report_count' => (int)$r['report_count'],
        'created_at' => (string)$r['created_at'],
        'expires_at' => (string)$r['expires_at'],
    ];
}

if ($action === 'export') {
    $status = preg_replace('/[^a-z-]/', '', (string)($body['status'] ?? 'queue')) ?: 'queue';
    $days = max(1, min(365, (int)($body['days'] ?? 30)));
    if ($status === 'queue') {
        $stmt = $pdo->prepare("SELECT * FROM realestate_posts WHERE status = 'held' OR created_at >= (NOW() - INTERVAL ? DAY) ORDER BY created_at DESC LIMIT 500");
        $stmt->execute([$days]);
    } elseif ($status === 'all') {
        $stmt = $pdo->query('SELECT * FROM realestate_posts ORDER BY created_at DESC LIMIT 2000');
    } else {
        $stmt = $pdo->prepare('SELECT * FROM realestate_posts WHERE status = ? ORDER BY created_at DESC LIMIT 1000');
        $stmt->execute([$status]);
    }
    $rows = array_map('realestate_admin_row', $stmt->fetchAll());
    poll_json(['ok' => true, 'count' => count($rows), 'items' => $rows]);
}

if ($action === 'published') {
    poll_json(['ok' => true, 'items' => realestate_live_rows($pdo, poll_now())]);
}

if ($action === 'set_status') {
    $id = (int)($body['id'] ?? 0);
    $status = (string)($body['status'] ?? '');
    if ($id <= 0 || !in_array($status, ['published', 'held', 'removed'], true)) {
        poll_json(['ok' => false, 'error' => 'id and status (published|held|removed) required'], 400);
    }
    $stmt = $pdo->prepare('UPDATE realestate_posts SET status = ? WHERE id = ?');
    $stmt->execute([$status, $id]);
    $found = (bool)$pdo->query('SELECT COUNT(*) FROM realestate_posts WHERE id = ' . $id)->fetchColumn();
    if ($found) {
        try {
            realestate_sync_photos_for_status($pdo, $id, $status);
        } catch (Throwable $e) {
            error_log('realestate photo sync failed: ' . $e->getMessage());
        }
        if ($status !== 'published') {
            // Make sure a held/removed row is not still live in JSON with public photos.
            $pdo->prepare('UPDATE realestate_posts SET hold_reason = COALESCE(NULLIF(hold_reason, \'\'), ?) WHERE id = ? AND status != \'published\'')
                ->execute([$status === 'held' ? 'held by moderator' : 'removed', $id]);
        }
    }
    $live = realestate_write_json($pdo);
    poll_json(['ok' => $found, 'id' => $id, 'status' => $status, 'live' => $live, 'error' => $found ? null : 'not found']);
}

if ($action === 'refresh') {
    poll_json(['ok' => true, 'live' => realestate_write_json($pdo)]);
}

if ($action === 'purge_test') {
    $stmt = $pdo->query("SELECT id FROM realestate_posts WHERE title LIKE 'TEST:%' OR title LIKE '[test]%' OR address LIKE 'TEST:%' OR address LIKE '[test]%' OR description LIKE 'TEST:%' OR description LIKE '[test]%'");
    $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    foreach ($ids as $id) {
        realestate_delete_photos($id);
    }
    $del = $pdo->prepare("DELETE FROM realestate_posts WHERE title LIKE 'TEST:%' OR title LIKE '[test]%' OR address LIKE 'TEST:%' OR address LIKE '[test]%' OR description LIKE 'TEST:%' OR description LIKE '[test]%'");
    $del->execute();
    $removed = $del->rowCount();
    poll_json(['ok' => true, 'removed' => $removed, 'live' => realestate_write_json($pdo)]);
}

poll_json(['ok' => false, 'error' => 'Unknown action'], 400);
