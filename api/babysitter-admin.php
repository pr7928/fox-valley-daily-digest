<?php
/**
 * Token-protected moderation hook for Need a Babysitter. Used by fox-valley-digest/babysitter.py and the daily build.
 * Actions: export, published, set_status (published|held|removed), messages, release_message, send_pending,
 *          concerns, concern_status, sweep, refresh, purge_test.
 * Sends email only through send_pending (relay messages queued while the mail switch was off or released by Paul).
 */
declare(strict_types=1);
require __DIR__ . '/babysitter-lib.php';
require_once __DIR__ . '/legal-consent.php';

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
    bs_init_schema($pdo);
    $sweep = bs_sweep($pdo);
} catch (Throwable $e) {
    poll_json(['ok' => false, 'error' => 'Database unavailable'], 500);
}

function bs_admin_row(array $r): array {
    return bs_public_row($r) + [
        'status_row' => (string)$r['status'], 'hold_reason' => (string)($r['hold_reason'] ?? ''),
        'parent_name' => (string)$r['parent_name'], 'parent_email' => (string)$r['parent_email'], 'parent_phone' => (string)$r['parent_phone'],
        'relationship' => (string)$r['relationship'], 'report_count' => (int)$r['report_count'], 'is_test' => (int)$r['is_test'],
        'acks' => (string)$r['acks'], 'terms_agreed_at' => (string)($r['terms_agreed_at'] ?? ''), 'terms_version' => (string)($r['terms_version'] ?? ''),
        'created_at' => (string)$r['created_at'], 'expires_at' => (string)$r['expires_at'],
    ];
}

if ($action === 'export') {
    $status = preg_replace('/[^a-z]/', '', (string)($body['status'] ?? 'held')) ?: 'held';
    if ($status === 'all') {
        $st = $pdo->query('SELECT * FROM babysitter_listings ORDER BY created_at DESC LIMIT 1000');
    } else {
        $st = $pdo->prepare('SELECT * FROM babysitter_listings WHERE status = ? ORDER BY created_at DESC LIMIT 1000');
        $st->execute([$status]);
    }
    $rows = array_map('bs_admin_row', $st->fetchAll(PDO::FETCH_ASSOC));
    poll_json(['ok' => true, 'count' => count($rows), 'items' => $rows, 'sweep' => $sweep]);
}

if ($action === 'published') {
    poll_json(['ok' => true, 'items' => bs_live_rows($pdo)]);
}

if ($action === 'set_status') {
    $id = (int)($body['id'] ?? 0);
    $status = (string)($body['status'] ?? '');
    if ($id <= 0 || !in_array($status, ['published', 'held', 'removed'], true)) {
        poll_json(['ok' => false, 'error' => 'id and status (published|held|removed) required'], 400);
    }
    $st = $pdo->prepare('SELECT id FROM babysitter_listings WHERE id = ?');
    $st->execute([$id]);
    if (!$st->fetchColumn()) {
        poll_json(['ok' => false, 'error' => 'not found', 'id' => $id], 404);
    }
    if ($status === 'removed') {
        bs_delete_listing($pdo, $id);
    } elseif ($status === 'published') {
        $pdo->prepare('UPDATE babysitter_listings SET status = ?, hold_reason = NULL, published_at = COALESCE(published_at, ?) WHERE id = ?')->execute([$status, bs_ts(), $id]);
    } else {
        $pdo->prepare('UPDATE babysitter_listings SET status = ? WHERE id = ?')->execute([$status, $id]);
    }
    poll_json(['ok' => true, 'id' => $id, 'status' => $status, 'live' => bs_write_json($pdo)]);
}

if ($action === 'messages') {
    $st = $pdo->query('SELECT id, listing_id, sender_name, sender_city, sender_contact, message, relay_status, hold_reason, is_test, created_at FROM babysitter_messages ORDER BY id DESC LIMIT 500');
    poll_json(['ok' => true, 'items' => $st->fetchAll(PDO::FETCH_ASSOC), 'mail_live' => nl_live($pdo)]);
}

if ($action === 'release_message') {
    $id = (int)($body['id'] ?? 0);
    $st = $pdo->prepare("UPDATE babysitter_messages SET relay_status = 'queued', hold_reason = NULL WHERE id = ? AND relay_status = 'held'");
    $st->execute([$id]);
    poll_json(['ok' => $st->rowCount() > 0, 'id' => $id], $st->rowCount() > 0 ? 200 : 404);
}

if ($action === 'send_pending') {
    if (!nl_live($pdo)) {
        poll_json(['ok' => true, 'sent' => 0, 'note' => 'mail switch is off; nothing sent']);
    }
    $st = $pdo->query("SELECT m.* FROM babysitter_messages m JOIN babysitter_listings l ON l.id = m.listing_id AND l.status = 'published' WHERE m.relay_status IN ('queued','logged') AND m.is_test = 0 ORDER BY m.id LIMIT 50");
    $sent = 0;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $m) {
        $res = bs_deliver($pdo, $m);
        $pdo->prepare('UPDATE babysitter_messages SET relay_status = ? WHERE id = ?')->execute([$res, (int)$m['id']]);
        $sent += $res === 'sent' ? 1 : 0;
    }
    poll_json(['ok' => true, 'sent' => $sent]);
}

if ($action === 'concerns') {
    $st = $pdo->query('SELECT * FROM babysitter_concerns ORDER BY id DESC LIMIT 500');
    poll_json(['ok' => true, 'items' => $st->fetchAll(PDO::FETCH_ASSOC)]);
}

if ($action === 'concern_status') {
    $id = (int)($body['id'] ?? 0);
    $s = (string)($body['status'] ?? '');
    if (!in_array($s, ['new', 'reviewed', 'closed'], true)) {
        poll_json(['ok' => false, 'error' => 'status new|reviewed|closed'], 400);
    }
    $pdo->prepare('UPDATE babysitter_concerns SET status = ? WHERE id = ?')->execute([$s, $id]);
    poll_json(['ok' => true, 'id' => $id, 'status' => $s]);
}

if ($action === 'sweep' || $action === 'refresh') {
    poll_json(['ok' => true, 'sweep' => $sweep, 'live' => bs_write_json($pdo)]);
}

if ($action === 'purge_test') {
    $ids = array_map('intval', $pdo->query('SELECT id FROM babysitter_listings WHERE is_test = 1')->fetchAll(PDO::FETCH_COLUMN));
    foreach ($ids as $id) {
        bs_delete_listing($pdo, $id);
    }
    $m = (int)$pdo->exec('DELETE FROM babysitter_messages WHERE is_test = 1');
    $c = (int)$pdo->exec('DELETE FROM babysitter_concerns WHERE is_test = 1');
    try {
        if ($ids) {
            $in = implode(',', array_map(static fn($i) => "'" . (int)$i . "'", $ids));
            $pdo->exec("DELETE FROM legal_agreements WHERE source IN ('babysitter','babysitter_terms') AND record_id IN ($in)");
        }
        $pdo->exec("DELETE FROM nl_mail_log WHERE subject = 'A family is interested in your babysitter listing' AND (email LIKE '%@example.test' OR email LIKE '%@example.com')");
    } catch (Throwable $e) {
        error_log('babysitter purge extras failed');
    }
    poll_json(['ok' => true, 'removed_listings' => count($ids), 'removed_messages' => $m, 'removed_concerns' => $c, 'live' => bs_write_json($pdo)]);
}

poll_json(['ok' => false, 'error' => 'Unknown action'], 400);
