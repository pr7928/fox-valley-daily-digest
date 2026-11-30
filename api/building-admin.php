<?php
/**
 * Token-protected moderation hook for What's Being Built? reader updates.
 * Used by fox-valley-digest/building_queue.py and the daily build. Sends no email.
 * Actions: caps, export, published, set_status, refresh, purge_test.
 */
declare(strict_types=1);
require __DIR__ . '/building-lib.php';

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

if ($action === 'caps') {
    $priv = null;
    try {
        $priv = building_private_dir();
    } catch (Throwable $e) {
        $priv = null;
    }
    poll_json([
        'ok' => true,
        'projects' => count(building_projects()),
        'store_ok' => $priv !== null,
        'store_private' => $priv !== null && photo_store_is_private($priv),
        'imagick' => class_exists('Imagick'),
        'gd' => function_exists('imagecreatefromjpeg'),
        'webp' => function_exists('imagewebp') || class_exists('Imagick'),
    ]);
}

try {
    $pdo = building_db();
} catch (Throwable $e) {
    poll_json(['ok' => false, 'error' => 'Database unavailable'], 500);
}

function building_admin_row(array $r, bool $thumbs): array {
    $out = [
        'id' => (int)$r['id'],
        'project_id' => (string)$r['project_id'],
        'note' => (string)$r['note'],
        'name' => (string)$r['display_name'],
        'email' => (string)$r['email'],
        'has_photo' => !empty($r['photo_ref']),
        'width' => (int)$r['width'],
        'height' => (int)$r['height'],
        'status' => (string)$r['status'],
        'hold_reason' => (string)($r['hold_reason'] ?? ''),
        'is_test' => (bool)$r['is_test'],
        'created_at' => (string)$r['created_at'],
        'reviewed_at' => (string)($r['reviewed_at'] ?? ''),
    ];
    if ($thumbs && !empty($r['photo_ref'])) {
        try {
            [, $thumb] = building_private_paths((string)$r['photo_ref']);
            $out['thumb_b64'] = is_file($thumb) ? base64_encode((string)file_get_contents($thumb)) : '';
        } catch (Throwable $e) {
            $out['thumb_b64'] = '';
        }
    }
    return $out;
}

if ($action === 'export') {
    $status = preg_replace('/[^a-z]/', '', (string)($body['status'] ?? 'queue')) ?: 'queue';
    $thumbs = !isset($body['thumbs']) || (bool)$body['thumbs'];
    if ($status === 'queue') {
        $stmt = $pdo->query("SELECT * FROM building_updates WHERE status = 'held' ORDER BY created_at ASC LIMIT 300");
    } elseif ($status === 'all') {
        $stmt = $pdo->query('SELECT * FROM building_updates ORDER BY created_at DESC LIMIT 1000');
    } else {
        $stmt = $pdo->prepare('SELECT * FROM building_updates WHERE status = ? ORDER BY created_at DESC LIMIT 500');
        $stmt->execute([$status]);
    }
    $rows = array_map(fn($r) => building_admin_row($r, $thumbs), $stmt->fetchAll());
    poll_json(['ok' => true, 'count' => count($rows), 'items' => $rows]);
}

if ($action === 'published') {
    poll_json(['ok' => true, 'items' => building_live_rows($pdo)]);
}

if ($action === 'set_status') {
    $id = (int)($body['id'] ?? 0);
    $status = (string)($body['status'] ?? '');
    if ($id <= 0 || !in_array($status, ['published', 'held', 'removed'], true)) {
        poll_json(['ok' => false, 'error' => 'id and status (published|held|removed) required'], 400);
    }
    $sel = $pdo->prepare('SELECT * FROM building_updates WHERE id = ?');
    $sel->execute([$id]);
    $row = $sel->fetch();
    if (!$row) {
        poll_json(['ok' => false, 'error' => 'not found', 'id' => $id], 404);
    }
    $ref = (string)($row['photo_ref'] ?? '');
    try {
        if ($ref !== '') {
            if ($status === 'published') {
                building_publish_photo($ref);
            } else {
                building_unpublish_photo($ref);
            }
        }
    } catch (Throwable $e) {
        error_log('building photo sync failed: ' . $e->getMessage());
        poll_json(['ok' => false, 'error' => 'photo publish failed'], 500);
    }
    $pdo->prepare('UPDATE building_updates SET status = ?, reviewed_at = NOW() WHERE id = ?')->execute([$status, $id]);
    $live = building_write_json($pdo);
    poll_json(['ok' => true, 'id' => $id, 'status' => $status, 'live' => $live]);
}

if ($action === 'refresh') {
    poll_json(['ok' => true, 'live' => building_write_json($pdo)]);
}

if ($action === 'purge_test') {
    $rows = $pdo->query('SELECT id, photo_ref FROM building_updates WHERE is_test = 1')->fetchAll();
    $files = 0;
    foreach ($rows as $r) {
        if (!empty($r['photo_ref'])) {
            $files += building_delete_photo((string)$r['photo_ref']);
        }
    }
    $del = $pdo->prepare('DELETE FROM building_updates WHERE is_test = 1');
    $del->execute();
    poll_json(['ok' => true, 'removed' => $del->rowCount(), 'files_removed' => $files, 'live' => building_write_json($pdo)]);
}

poll_json(['ok' => false, 'error' => 'Unknown action'], 400);
