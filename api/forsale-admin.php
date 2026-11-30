<?php
/**
 * Token-protected moderation hook for For Sale listings.
 * Used by fox-valley-digest/forsale_queue.py and the daily build. Sends no email.
 * Actions: export, published, set_status, refresh, purge_test, geocode.
 */
declare(strict_types=1);
require __DIR__ . '/forsale-lib.php';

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
    forsale_init_schema($pdo);
} catch (Throwable $e) {
    poll_json(['ok' => false, 'error' => 'Database unavailable'], 500);
}

function forsale_admin_row(array $r): array {
    $pub = forsale_public_row($r);
    // Moderators see the stored address even before publish; public_row hides it for non-garage items.
    if (!((int)($r['garage_sale'] ?? 0))) {
        $pub['address'] = '';
    } else {
        $pub['address'] = forsale_strip_contacts((string)($r['address'] ?? ''));
    }
    $pub['lat'] = $r['lat'] !== null && $r['lat'] !== '' ? (float)$r['lat'] : null;
    $pub['lng'] = $r['lng'] !== null && $r['lng'] !== '' ? (float)$r['lng'] : null;
    return $pub + [
        'status' => (string)$r['status'],
        'hold_reason' => (string)($r['hold_reason'] ?? ''),
        'geocode_status' => (string)($r['geocode_status'] ?? ''),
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
        $stmt = $pdo->prepare("SELECT * FROM forsale_posts WHERE status = 'held' OR created_at >= (NOW() - INTERVAL ? DAY) ORDER BY created_at DESC LIMIT 500");
        $stmt->execute([$days]);
    } elseif ($status === 'all') {
        $stmt = $pdo->query('SELECT * FROM forsale_posts ORDER BY created_at DESC LIMIT 2000');
    } else {
        $stmt = $pdo->prepare('SELECT * FROM forsale_posts WHERE status = ? ORDER BY created_at DESC LIMIT 1000');
        $stmt->execute([$status]);
    }
    $rows = array_map('forsale_admin_row', $stmt->fetchAll());
    poll_json(['ok' => true, 'count' => count($rows), 'items' => $rows]);
}

if ($action === 'published') {
    poll_json(['ok' => true, 'items' => forsale_live_rows($pdo, poll_now())]);
}

if ($action === 'set_status') {
    $id = (int)($body['id'] ?? 0);
    $status = (string)($body['status'] ?? '');
    if ($id <= 0 || !in_array($status, ['published', 'held', 'removed'], true)) {
        poll_json(['ok' => false, 'error' => 'id and status (published|held|removed) required'], 400);
    }
    $rowStmt = $pdo->prepare('SELECT * FROM forsale_posts WHERE id = ?');
    $rowStmt->execute([$id]);
    $row = $rowStmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        poll_json(['ok' => false, 'error' => 'not found', 'id' => $id], 404);
    }
    if ($status === 'published' && (int)$row['garage_sale'] === 1) {
        $need = ($row['lat'] === null || $row['lat'] === '' || $row['lng'] === null || $row['lng'] === '' || ($row['geocode_status'] ?? '') !== 'ok');
        if ($need) {
            $geo = forsale_geocode($pdo, (string)$row['address'], (string)$row['city']);
            if (empty($geo['ok'])) {
                $why = (string)($geo['reason'] ?? 'address could not be verified');
                $pdo->prepare("UPDATE forsale_posts SET geocode_status = 'failed', hold_reason = ? WHERE id = ?")->execute([$why, $id]);
                poll_json(['ok' => false, 'error' => 'Could not verify the garage sale address (' . $why . '). Fix the address or hold the listing.', 'id' => $id], 400);
            }
            $pdo->prepare("UPDATE forsale_posts SET lat = ?, lng = ?, geocode_status = 'ok' WHERE id = ?")
                ->execute([$geo['lat'], $geo['lng'], $id]);
        }
    }
    $stmt = $pdo->prepare('UPDATE forsale_posts SET status = ? WHERE id = ?');
    $stmt->execute([$status, $id]);
    try {
        forsale_sync_photos_for_status($pdo, $id, $status);
    } catch (Throwable $e) {
        error_log('forsale photo sync failed: ' . $e->getMessage());
        if ($status === 'published') {
            $pdo->prepare("UPDATE forsale_posts SET status = 'held', hold_reason = 'photo could not be published' WHERE id = ?")->execute([$id]);
            poll_json(['ok' => false, 'error' => 'Photos could not be published. Listing left on hold.', 'id' => $id], 500);
        }
    }
    $live = forsale_write_json($pdo);
    poll_json(['ok' => true, 'id' => $id, 'status' => $status, 'live' => $live]);
}

if ($action === 'refresh') {
    poll_json(['ok' => true, 'live' => forsale_write_json($pdo)]);
}

if ($action === 'geocode') {
    $id = (int)($body['id'] ?? 0);
    if ($id <= 0) {
        poll_json(['ok' => false, 'error' => 'id required'], 400);
    }
    $stmt = $pdo->prepare('SELECT * FROM forsale_posts WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        poll_json(['ok' => false, 'error' => 'not found'], 404);
    }
    if ((int)$row['garage_sale'] !== 1 || trim((string)$row['address']) === '') {
        poll_json(['ok' => false, 'error' => 'not a garage sale with an address'], 400);
    }
    $geo = forsale_geocode($pdo, (string)$row['address'], (string)$row['city']);
    if (empty($geo['ok'])) {
        $why = (string)($geo['reason'] ?? 'address could not be verified');
        $pdo->prepare("UPDATE forsale_posts SET geocode_status = 'failed' WHERE id = ?")->execute([$id]);
        poll_json(['ok' => false, 'error' => $why, 'geo' => $geo], 400);
    }
    $pdo->prepare("UPDATE forsale_posts SET lat = ?, lng = ?, geocode_status = 'ok' WHERE id = ?")
        ->execute([$geo['lat'], $geo['lng'], $id]);
    poll_json(['ok' => true, 'id' => $id, 'lat' => $geo['lat'], 'lng' => $geo['lng'], 'source' => $geo['source'] ?? '', 'display' => $geo['display'] ?? '']);
}

if ($action === 'purge_test') {
    $stmt = $pdo->query("SELECT id FROM forsale_posts WHERE title LIKE 'TEST:%' OR title LIKE '[test]%' OR address LIKE 'TEST:%' OR address LIKE '[test]%' OR description LIKE 'TEST:%' OR description LIKE '[test]%'");
    $ids = $stmt ? array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)) : [];
    foreach ($ids as $id) {
        try {
            forsale_delete_photos($id);
        } catch (Throwable $e) {
            // continue
        }
    }
    $del = $pdo->prepare("DELETE FROM forsale_posts WHERE title LIKE 'TEST:%' OR title LIKE '[test]%' OR address LIKE 'TEST:%' OR address LIKE '[test]%' OR description LIKE 'TEST:%' OR description LIKE '[test]%'");
    $del->execute();
    $removed = $del->rowCount();
    poll_json(['ok' => true, 'removed' => $removed, 'live' => forsale_write_json($pdo)]);
}

poll_json(['ok' => false, 'error' => 'Unknown action'], 400);
