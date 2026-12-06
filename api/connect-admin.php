<?php
/**
 * Token-protected moderation hook for Let's Connect listings.
 * Used by fox-valley-digest/connect_queue.py and the daily build. Sends no email.
 * Actions: export, published, set_status, refresh, purge_test, and for the optional flyer:
 *   flyer_fetch (private copy for the box check), flyer_attach (box-rendered PDF page / converted HEIC),
 *   flyer_result (ok | flag | reject from the box check), flyer_approve (Paul's override), flyer_reject (takedown).
 */
declare(strict_types=1);
@include_once __DIR__ . '/ntfy-lib.php';
require __DIR__ . '/connect-lib.php';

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
    connect_init_schema($pdo);
} catch (Throwable $e) {
    poll_json(['ok' => false, 'error' => 'Database unavailable'], 500);
}

function connect_admin_row(array $r): array {
    return connect_public_row($r) + [
        'status' => (string)$r['status'],
        'hold_reason' => (string)($r['hold_reason'] ?? ''),
        'email' => (string)$r['email'],
        'report_count' => (int)$r['report_count'],
        'created_at' => (string)$r['created_at'],
        'flyer_status' => (string)($r['flyer_status'] ?? 'none'),
        'flyer_kind' => (string)($r['flyer_kind'] ?? ''),
        'flyer_reason' => (string)($r['flyer_reason'] ?? ''),
    ];
}

if ($action === 'export') {
    $status = preg_replace('/[^a-z-]/', '', (string)($body['status'] ?? 'queue')) ?: 'queue';
    $days = max(1, min(365, (int)($body['days'] ?? 30)));
    if ($status === 'queue') {
        $stmt = $pdo->prepare("SELECT * FROM connect_posts WHERE status = 'held' OR flyer_status IN ('held','flagged') OR created_at >= (NOW() - INTERVAL ? DAY) ORDER BY created_at DESC LIMIT 500");
        $stmt->execute([$days]);
    } elseif ($status === 'all') {
        $stmt = $pdo->query('SELECT * FROM connect_posts ORDER BY created_at DESC LIMIT 2000');
    } else {
        $stmt = $pdo->prepare('SELECT * FROM connect_posts WHERE status = ? ORDER BY created_at DESC LIMIT 1000');
        $stmt->execute([$status]);
    }
    $rows = array_map('connect_admin_row', $stmt->fetchAll());
    poll_json(['ok' => true, 'count' => count($rows), 'items' => $rows]);
}

if ($action === 'published') {
    poll_json(['ok' => true, 'items' => connect_live_rows($pdo, poll_now())]);
}

if ($action === 'set_status') {
    $id = (int)($body['id'] ?? 0);
    $status = (string)($body['status'] ?? '');
    if ($id <= 0 || !in_array($status, ['published', 'held', 'removed'], true)) {
        poll_json(['ok' => false, 'error' => 'id and status (published|held|removed) required'], 400);
    }
    $stmt = $pdo->prepare('UPDATE connect_posts SET status = ? WHERE id = ?');
    $stmt->execute([$status, $id]);
    $found = (bool)$pdo->query('SELECT COUNT(*) FROM connect_posts WHERE id = ' . $id)->fetchColumn();
    if ($found) {
        connect_flyer_sync($pdo, $id, $status);
    }
    $live = connect_write_json($pdo);
    poll_json(['ok' => $found, 'id' => $id, 'status' => $status, 'live' => $live, 'error' => $found ? null : 'not found']);
}

if ($action === 'refresh') {
    $gc = 0;
    try {
        $gc = connect_flyer_gc($pdo, poll_now());
    } catch (Throwable $e) {
        error_log('connect flyer gc failed');
    }
    poll_json(['ok' => true, 'live' => connect_write_json($pdo), 'flyers_removed' => $gc]);
}

/* ---- optional flyer: box-side screening hooks ---- */
if (str_starts_with($action, 'flyer_')) {
    $id = (int)($body['id'] ?? 0);
    $st = $pdo->prepare('SELECT id, title, status, flyer_status, flyer_kind FROM connect_posts WHERE id = ?');
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        poll_json(['ok' => false, 'error' => 'not found', 'id' => $id], 404);
    }
    $fs = (string)$row['flyer_status'];
    $live = static fn () => connect_write_json($pdo);

    if ($action === 'flyer_fetch') {
        if ($fs === 'none' || $fs === 'rejected') {
            poll_json(['ok' => false, 'error' => 'no flyer on file', 'flyer_status' => $fs], 404);
        }
        $dir = connect_flyer_private_dir();
        $kind = (string)$row['flyer_kind'];
        $file = $kind === 'image' ? "$dir/$id.jpg" : "$dir/$id." . ($kind === 'pdf' ? 'pdf' : 'heic');
        if (!is_file($file)) {
            poll_json(['ok' => false, 'error' => 'no flyer file', 'flyer_status' => $fs], 404);
        }
        poll_json(['ok' => true, 'id' => $id, 'flyer_status' => $fs, 'kind' => $kind, 'post_status' => (string)$row['status'],
            'title' => (string)$row['title'], 'b64' => base64_encode((string)file_get_contents($file))]);
    }

    if ($action === 'flyer_attach') {
        if (!in_array($fs, ['held', 'flagged'], true)) {
            poll_json(['ok' => false, 'error' => 'flyer is ' . $fs], 409);
        }
        try {
            $meta = connect_flyer_attach_image($pdo, $id, (string)base64_decode((string)($body['image_b64'] ?? ''), true));
        } catch (Throwable $e) {
            poll_json(['ok' => false, 'error' => 'could not use that image: ' . $e->getMessage()], 400);
        }
        poll_json(['ok' => true, 'id' => $id, 'w' => $meta['w'], 'h' => $meta['h']]);
    }

    if ($action === 'flyer_result') {
        $verdict = (string)($body['verdict'] ?? '');
        $reason = mb_substr(trim(preg_replace('/[^\p{L}\p{N} ,:;()\/_.-]/u', '', (string)($body['reason'] ?? '')) ?? ''), 0, 180);
        if (!in_array($verdict, ['ok', 'flag', 'reject'], true)) {
            poll_json(['ok' => false, 'error' => 'verdict must be ok, flag or reject'], 400);
        }
        if (!in_array($fs, ['held', 'flagged'], true)) {
            poll_json(['ok' => true, 'id' => $id, 'flyer_status' => $fs, 'note' => 'already ' . $fs]); // idempotent
        }
        if ($verdict === 'ok') {
            $textFlags = connect_flyer_text_flags(mb_substr((string)($body['ocr_text'] ?? ''), 0, 20000));
            if ($textFlags) {
                $verdict = 'flag';
                $reason = implode('; ', $textFlags);
            }
        }
        if ($verdict === 'ok') {
            if ($row['status'] === 'published') {
                $ok = connect_flyer_publish($pdo, $id);
                $new = $ok ? 'published' : 'held';
            } else {
                $pdo->prepare("UPDATE connect_posts SET flyer_status = 'cleared', flyer_reason = NULL WHERE id = ?")->execute([$id]);
                $new = 'cleared';
            }
        } elseif ($verdict === 'flag') {
            connect_flyer_unpublish_files($id);
            $pdo->prepare("UPDATE connect_posts SET flyer_status = 'flagged', flyer_reason = ? WHERE id = ?")->execute([$reason !== '' ? $reason : 'needs review', $id]);
            $new = 'flagged';
        } else {
            connect_flyer_delete_files($id);
            $pdo->prepare("UPDATE connect_posts SET flyer_status = 'rejected', flyer_reason = ?, flyer_meta = NULL WHERE id = ?")->execute([$reason !== '' ? $reason : 'rejected', $id]);
            $new = 'rejected';
        }
        if ($new === 'flagged' || $new === 'rejected') { if (function_exists('ntfy_submission')) { ntfy_submission('Let’s Connect flyer', $new, ['force_status' => $new === 'flagged' ? 'held' : 'rejected', 'url' => '/connect/']); } }
        poll_json(['ok' => true, 'id' => $id, 'flyer_status' => $new, 'reason' => $reason, 'live' => $live()]);
    }

    if ($action === 'flyer_approve') {
        if (!in_array($fs, ['held', 'flagged', 'cleared', 'published'], true)) {
            poll_json(['ok' => false, 'error' => 'flyer is ' . $fs], 409);
        }
        if ($row['status'] === 'published') {
            $ok = connect_flyer_publish($pdo, $id);
            if (!$ok) {
                poll_json(['ok' => false, 'error' => 'flyer image is not ready (PDF/HEIC not converted yet)'], 409);
            }
            $new = 'published';
        } else {
            $pdo->prepare("UPDATE connect_posts SET flyer_status = 'cleared', flyer_reason = NULL WHERE id = ?")->execute([$id]);
            $new = 'cleared';
        }
        poll_json(['ok' => true, 'id' => $id, 'flyer_status' => $new, 'live' => $live()]);
    }

    if ($action === 'flyer_reject') {
        if ($fs === 'none') {
            poll_json(['ok' => false, 'error' => 'no flyer to reject'], 409);
        }
        $reason = mb_substr(trim(preg_replace('/[^\p{L}\p{N} ,:;()\/_.-]/u', '', (string)($body['reason'] ?? 'rejected')) ?? ''), 0, 120);
        $n = connect_flyer_delete_files($id);
        $pdo->prepare("UPDATE connect_posts SET flyer_status = 'rejected', flyer_reason = ?, flyer_meta = NULL WHERE id = ?")->execute(['flyer rejected: ' . ($reason !== '' ? $reason : 'other'), $id]);
        poll_json(['ok' => true, 'id' => $id, 'files_removed' => $n, 'live' => $live()]);
    }
    poll_json(['ok' => false, 'error' => 'Unknown action'], 400);
}

if ($action === 'purge_test') {
    foreach ($pdo->query("SELECT id FROM connect_posts WHERE title LIKE 'TEST:%' OR title LIKE '[test]%'")->fetchAll(PDO::FETCH_COLUMN) as $tid) {
        connect_flyer_delete_files((int)$tid);
    }
    $stmt = $pdo->prepare("DELETE FROM connect_posts WHERE title LIKE 'TEST:%' OR title LIKE '[test]%'");
    $stmt->execute();
    $removed = $stmt->rowCount();
    poll_json(['ok' => true, 'removed' => $removed, 'live' => connect_write_json($pdo)]);
}

poll_json(['ok' => false, 'error' => 'Unknown action'], 400);
