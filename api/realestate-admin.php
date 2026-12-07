<?php
/**
 * Token-protected moderation hook for Real Estate listings.
 * Used by fox-valley-digest/realestate_queue.py and the daily build. Sends no email.
 * Actions: export, published, set_status, refresh, purge_test,
 *   photos_pending, photo_get, photo_result, photo_force (box nudity/text check of listing photos),
 *   extras_export, extras_set_status (open houses + agents).
 */
declare(strict_types=1);
require __DIR__ . '/realestate-extras-lib.php';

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
    rex_init_schema($pdo);
} catch (Throwable $e) {
    poll_json(['ok' => false, 'error' => 'Database unavailable'], 500);
}

function realestate_admin_row(array $r): array {
    return realestate_public_row($r) + [
        'status' => (string)$r['status'],
        'hold_reason' => (string)($r['hold_reason'] ?? ''),
        'email' => (string)$r['email'],
        'report_count' => (int)$r['report_count'],
        'photo_status' => (string)($r['photo_status'] ?? 'none'),
        'photo_note' => (string)($r['photo_note'] ?? ''),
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
    $live = realestate_write_json($pdo);
    rex_write_openhouses($pdo);
    rex_write_agents($pdo);
    poll_json(['ok' => true, 'live' => $live]);
}

if ($action === 'photos_pending') {
    $stmt = $pdo->query("SELECT id, status, title FROM realestate_posts WHERE photo_status = 'pending' AND status IN ('published','held') ORDER BY id ASC LIMIT 50");
    $out = [];
    foreach ($stmt->fetchAll() as $r) {
        $files = [];
        try {
            $priv = realestate_private_dir();
            for ($n = 1; $n <= RE_MAX_PHOTOS; $n++) {
                if (is_file(sprintf('%s/%d-%d.jpg', $priv, (int)$r['id'], $n))) {
                    $files[] = $n;
                }
            }
        } catch (Throwable $e) {
            // no private dir: nothing to check
        }
        $out[] = ['id' => (int)$r['id'], 'status' => (string)$r['status'], 'title' => (string)$r['title'], 'photos' => $files];
    }
    poll_json(['ok' => true, 'items' => $out]);
}

if ($action === 'photo_get') {
    $id = (int)($body['id'] ?? 0);
    $n = (int)($body['n'] ?? 0);
    if ($id <= 0 || $n < 1 || $n > RE_MAX_PHOTOS) {
        poll_json(['ok' => false, 'error' => 'id and n required'], 400);
    }
    $path = sprintf('%s/%d-%d.jpg', realestate_private_dir(), $id, $n);
    if (!is_file($path)) {
        poll_json(['ok' => false, 'error' => 'not found'], 404);
    }
    poll_json(['ok' => true, 'b64' => base64_encode((string)file_get_contents($path))]);
}

if ($action === 'photo_result' || $action === 'photo_force') {
    $id = (int)($body['id'] ?? 0);
    $row = null;
    if ($id > 0) {
        $q = $pdo->prepare('SELECT * FROM realestate_posts WHERE id = ?');
        $q->execute([$id]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
    }
    if (!$row) {
        poll_json(['ok' => false, 'error' => 'not found'], 404);
    }
    $verdict = $action === 'photo_force' ? 'ok' : (string)($body['verdict'] ?? '');
    $reason = mb_substr(trim((string)($body['reason'] ?? '')), 0, 200);
    $text = (string)($body['text'] ?? '');
    if ($verdict === 'ok' && $action === 'photo_result' && trim($text) !== '') {
        // words printed on the photo get the same strict text screen as the listing
        $why = realestate_text_reasons(['photo_text' => $text]);
        if ($why) {
            $verdict = 'flag';
            $reason = 'text in photo: ' . implode(', ', $why);
        }
    }
    if ($verdict === 'ok') {
        $pdo->prepare("UPDATE realestate_posts SET photo_status = 'ok', photo_note = NULL WHERE id = ?")->execute([$id]);
        if ((string)$row['status'] === 'published') {
            realestate_sync_photos_for_status($pdo, $id, 'published');
        }
        $result = 'ok';
    } elseif ($verdict === 'flag') {
        realestate_unpublish_photos($id);
        $pdo->prepare("UPDATE realestate_posts SET photo_status = 'flagged', photo_note = ?, status = 'held', hold_reason = ? WHERE id = ?")
            ->execute([$reason, mb_substr('photo flagged: ' . $reason, 0, 250), $id]);
        $result = 'held';
    } else {
        $pdo->prepare("UPDATE realestate_posts SET photo_note = ? WHERE id = ?")->execute([mb_substr('check error: ' . $reason, 0, 250), $id]);
        $result = 'pending';
    }
    $live = realestate_write_json($pdo);
    poll_json(['ok' => true, 'id' => $id, 'result' => $result, 'live' => $live]);
}

if ($action === 'extras_export') {
    $what = (string)($body['what'] ?? 'all');
    $out = [];
    if ($what === 'all' || $what === 'openhouse') {
        foreach ($pdo->query('SELECT * FROM realestate_openhouses ORDER BY created_at DESC LIMIT 300')->fetchAll() as $r) {
            $out[] = ['kind' => 'openhouse', 'status' => $r['status'], 'hold_reason' => (string)($r['hold_reason'] ?? ''), 'email' => $r['email'], 'reports' => (int)$r['report_count']] + rex_oh_public_row($r);
        }
    }
    if ($what === 'all' || $what === 'agent') {
        foreach ($pdo->query('SELECT * FROM realestate_agents ORDER BY created_at DESC LIMIT 300')->fetchAll() as $r) {
            $out[] = ['kind' => 'agent', 'status' => $r['status'], 'hold_reason' => (string)($r['hold_reason'] ?? ''), 'email' => $r['email'], 'reports' => (int)$r['report_count']] + rex_agent_public_row($r);
        }
    }
    poll_json(['ok' => true, 'count' => count($out), 'items' => $out]);
}

if ($action === 'extras_set_status') {
    $what = (string)($body['what'] ?? '');
    $id = (int)($body['id'] ?? 0);
    $status = (string)($body['status'] ?? '');
    $table = $what === 'openhouse' ? 'realestate_openhouses' : ($what === 'agent' ? 'realestate_agents' : '');
    if ($table === '' || $id <= 0 || !in_array($status, ['published', 'held', 'removed'], true)) {
        poll_json(['ok' => false, 'error' => 'what (openhouse|agent), id and status (published|held|removed) required'], 400);
    }
    $stmt = $pdo->prepare("UPDATE {$table} SET status = ? WHERE id = ?");
    $stmt->execute([$status, $id]);
    rex_rewrite_all($pdo);
    poll_json(['ok' => true, 'id' => $id, 'what' => $what, 'status' => $status]);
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
    $oh = $pdo->exec("DELETE FROM realestate_openhouses WHERE address LIKE 'TEST:%' OR address LIKE '[test]%' OR note LIKE 'TEST:%' OR agent_name LIKE 'TEST:%'");
    $ag = $pdo->exec("DELETE FROM realestate_agents WHERE name LIKE 'TEST:%' OR name LIKE '[test]%' OR bio LIKE 'TEST:%'");
    $live = realestate_write_json($pdo);
    rex_write_openhouses($pdo);
    rex_write_agents($pdo);
    poll_json(['ok' => true, 'removed' => $removed, 'removed_openhouses' => (int)$oh, 'removed_agents' => (int)$ag, 'live' => $live]);
}

poll_json(['ok' => false, 'error' => 'Unknown action'], 400);
