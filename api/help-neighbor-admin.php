<?php
/**
 * Token-protected moderation hook for Help a Neighbor. Used by fox-valley-digest/help_neighbor.py and the daily build.
 * Actions: export, published, set_status (published|held|removed), messages, release_message, send_pending,
 *          completed_log, refresh, purge_test.
 * Sends email only through send_pending (a retry of relay messages that were queued while the site mail switch was off).
 */
declare(strict_types=1);
require __DIR__ . '/help-neighbor-lib.php';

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
    hn_init_schema($pdo);
} catch (Throwable $e) {
    poll_json(['ok' => false, 'error' => 'Database unavailable'], 500);
}
hn_expire($pdo);

function hn_admin_row(array $r): array {
    return hn_public_row($r) + [
        'status_row' => (string)$r['status'], 'hold_reason' => (string)($r['hold_reason'] ?? ''),
        'email' => (string)$r['email'], 'phone' => (string)($r['phone'] ?? ''), 'report_count' => (int)$r['report_count'],
        'is_test' => (int)$r['is_test'], 'completed_at' => (string)($r['completed_at'] ?? ''), 'hn_terms_agreed_at' => (string)($r['hn_terms_agreed_at'] ?? ''), 'hn_terms_version' => (string)($r['hn_terms_version'] ?? ''),
        'created_at' => (string)$r['created_at'], 'expires_at' => (string)$r['expires_at'],
    ];
}

if ($action === 'export') {
    $status = preg_replace('/[^a-z-]/', '', (string)($body['status'] ?? 'queue')) ?: 'queue';
    if ($status === 'queue') {
        $st = $pdo->query("SELECT * FROM help_posts WHERE status = 'held' OR created_at >= (NOW() - INTERVAL 30 DAY) ORDER BY created_at DESC LIMIT 500");
    } elseif ($status === 'all') {
        $st = $pdo->query('SELECT * FROM help_posts ORDER BY created_at DESC LIMIT 2000');
    } else {
        $st = $pdo->prepare('SELECT * FROM help_posts WHERE status = ? ORDER BY created_at DESC LIMIT 1000');
        $st->execute([$status]);
    }
    $rows = array_map('hn_admin_row', $st->fetchAll(PDO::FETCH_ASSOC));
    poll_json(['ok' => true, 'count' => count($rows), 'items' => $rows, 'helped' => hn_helped_count($pdo)]);
}

if ($action === 'published') {
    poll_json(['ok' => true, 'items' => hn_live_rows($pdo), 'helped' => hn_helped_count($pdo)]);
}

if ($action === 'set_status') {
    $id = (int)($body['id'] ?? 0);
    $status = (string)($body['status'] ?? '');
    if ($id <= 0 || !in_array($status, ['published', 'held', 'removed'], true)) {
        poll_json(['ok' => false, 'error' => 'id and status (published|held|removed) required'], 400);
    }
    $st = $pdo->prepare('SELECT id FROM help_posts WHERE id = ?');
    $st->execute([$id]);
    if (!$st->fetchColumn()) {
        poll_json(['ok' => false, 'error' => 'not found', 'id' => $id], 404);
    }
    if ($status === 'published') {
        $pdo->prepare('UPDATE help_posts SET status = ?, hold_reason = NULL WHERE id = ?')->execute([$status, $id]);
    } else {
        $pdo->prepare('UPDATE help_posts SET status = ? WHERE id = ?')->execute([$status, $id]);
    }
    poll_json(['ok' => true, 'id' => $id, 'status' => $status, 'live' => hn_write_json($pdo)]);
}

if ($action === 'messages') {
    $st = $pdo->query('SELECT id, post_id, direction, sender_name, sender_city, sender_contact, message, helper_name, helper_city, requester_name, requester_city, job_label, relay_status, hold_reason, is_test, confirmed_at, hn_terms_agreed_at, hn_terms_version, created_at FROM help_messages ORDER BY id DESC LIMIT 500');
    poll_json(['ok' => true, 'items' => $st->fetchAll(PDO::FETCH_ASSOC), 'mail_live' => nl_live($pdo)]);
}

/* Paul's OK for a message that screening held: it is queued and then sent by send_pending. */
if ($action === 'release_message') {
    $id = (int)($body['id'] ?? 0);
    $st = $pdo->prepare("UPDATE help_messages SET relay_status = 'queued', hold_reason = NULL WHERE id = ? AND relay_status = 'held'");
    $st->execute([$id]);
    poll_json(['ok' => $st->rowCount() > 0, 'id' => $id], $st->rowCount() > 0 ? 200 : 404);
}

/* Retry relay for queued/logged messages (never TEST rows). Does nothing while the mail switch is off. */
if ($action === 'send_pending') {
    if (!nl_live($pdo)) {
        poll_json(['ok' => true, 'sent' => 0, 'note' => 'mail switch is off; nothing sent']);
    }
    $st = $pdo->query("SELECT * FROM help_messages WHERE relay_status IN ('queued','logged') AND is_test = 0 AND confirmed_at IS NULL ORDER BY id LIMIT 50");
    $sent = 0;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $m) {
        $res = hn_deliver($pdo, $m);
        $pdo->prepare('UPDATE help_messages SET relay_status = ? WHERE id = ?')->execute([$res['status'], (int)$m['id']]);
        if ($res['status'] === 'sent') {
            $sent++;
            if ((string)$m['direction'] === 'request_offer') {
                $pdo->prepare("UPDATE help_posts SET help_status = 'matched' WHERE id = ? AND help_status = 'open'")->execute([(int)$m['post_id']]);
            }
        }
    }
    hn_write_json($pdo);
    poll_json(['ok' => true, 'sent' => $sent]);
}

if ($action === 'completed_log') {
    $info = ['file' => false];
    try {
        $dir = hn_private_dir();
        $f = $dir . '/help-completed.csv';
        $doc = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
        $info = ['file' => is_file($f), 'rows' => is_file($f) ? max(0, count(file($f)) - 1) : 0, 'outside_web_root' => $doc !== '' && !str_starts_with(realpath($dir) ?: $dir, $doc . '/'),
            'perms' => is_file($f) ? substr(sprintf('%o', fileperms($f)), -4) : null, 'has_htaccess_deny' => is_file($dir . '/.htaccess')];
    } catch (Throwable $e) {
        $info['error'] = get_class($e);
    }
    poll_json(['ok' => true, 'helped' => hn_helped_count($pdo), 'volunteers' => hn_completed_by_volunteer($pdo, !empty($body['include_test'])), 'private_csv' => $info]);
}

if ($action === 'refresh') {
    poll_json(['ok' => true, 'live' => hn_write_json($pdo), 'helped' => hn_helped_count($pdo)]);
}

if ($action === 'purge_test') {
    $ids = array_map('intval', $pdo->query('SELECT id FROM help_posts WHERE is_test = 1')->fetchAll(PDO::FETCH_COLUMN));
    $removedMsgs = 0;
    if ($ids) {
        $in = implode(',', $ids);
        $removedMsgs += (int)$pdo->exec("DELETE FROM help_messages WHERE post_id IN ($in)");
    }
    $removedMsgs += (int)$pdo->exec('DELETE FROM help_messages WHERE is_test = 1');
    $del = $pdo->prepare('DELETE FROM help_posts WHERE is_test = 1');
    $del->execute();
    try {
        hn_log_purge_tests();
        $pdo->exec("DELETE FROM nl_mail_log WHERE subject IN ('A neighbor would like to help with your request','A neighbor asked for your help') AND (email LIKE '%@example.test' OR email LIKE '%@example.com')");
    } catch (Throwable $e) {
        error_log('help-neighbor purge log failed');
    }
    poll_json(['ok' => true, 'removed_posts' => $del->rowCount(), 'removed_messages' => $removedMsgs, 'live' => hn_write_json($pdo)]);
}

poll_json(['ok' => false, 'error' => 'Unknown action'], 400);
