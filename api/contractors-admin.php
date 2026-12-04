<?php
/**
 * Token-protected moderation hook for Local Contractors listings.
 * Used by fox-valley-digest/contractors.py (CLI and daily build). Sends no email.
 * Actions: export, published, set_status, refresh, purge_test.
 */
declare(strict_types=1);
require __DIR__ . '/contractors-lib.php';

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
    ctr_init_schema($pdo);
} catch (Throwable $e) {
    poll_json(['ok' => false, 'error' => 'Database unavailable'], 500);
}

function ctr_admin_row(array $r): array {
    return ctr_public_row($r) + [
        'status' => (string)$r['status'],
        'hold_reason' => (string)($r['hold_reason'] ?? ''),
        'email' => (string)$r['email'],
        'contact_name' => (string)$r['contact_name'],
        'private_phone' => (string)($r['phone'] ?? ''),
        'private_website' => (string)($r['website'] ?? ''),
        'show_contact' => (int)$r['show_contact'] === 1,
        'report_count' => (int)$r['report_count'],
        'is_test' => (int)$r['is_test'] === 1,
        'created_at' => (string)$r['created_at'],
    ];
}

if ($action === 'export') {
    $status = preg_replace('/[^a-z-]/', '', (string)($body['status'] ?? 'queue')) ?: 'queue';
    if ($status === 'queue') {
        $stmt = $pdo->query("SELECT * FROM contractor_posts WHERE status IN ('held','published') ORDER BY (status = 'held') DESC, created_at DESC LIMIT 800");
    } elseif ($status === 'all') {
        $stmt = $pdo->query('SELECT * FROM contractor_posts ORDER BY created_at DESC LIMIT 2000');
    } else {
        $stmt = $pdo->prepare('SELECT * FROM contractor_posts WHERE status = ? ORDER BY created_at DESC LIMIT 1000');
        $stmt->execute([$status]);
    }
    $rows = array_map('ctr_admin_row', $stmt->fetchAll(PDO::FETCH_ASSOC));
    poll_json(['ok' => true, 'count' => count($rows), 'items' => $rows]);
}

if ($action === 'published') {
    poll_json(['ok' => true, 'items' => ctr_live_rows($pdo)]);
}

if ($action === 'set_status') {
    $id = (int)($body['id'] ?? 0);
    $status = (string)($body['status'] ?? '');
    if ($id <= 0 || !in_array($status, ['published', 'held', 'removed'], true)) {
        poll_json(['ok' => false, 'error' => 'id and status (published|held|removed) required'], 400);
    }
    $chk = $pdo->prepare('SELECT COUNT(*) FROM contractor_posts WHERE id = ?');
    $chk->execute([$id]);
    $found = (bool)$chk->fetchColumn();
    if ($found) {
        $reason = $status === 'held' ? 'held by the Digest' : null;
        $stmt = $pdo->prepare('UPDATE contractor_posts SET status = ?, hold_reason = ? WHERE id = ?');
        $stmt->execute([$status, $status === 'published' ? null : ($reason ?? 'removed by the Digest'), $id]);
    }
    $live = ctr_write_json($pdo);
    poll_json(['ok' => $found, 'id' => $id, 'status' => $status, 'live' => $live, 'error' => $found ? null : 'not found']);
}

if ($action === 'refresh') {
    poll_json(['ok' => true, 'live' => ctr_write_json($pdo)]);
}

if ($action === 'purge_test') {
    $ids = $pdo->query("SELECT id FROM contractor_posts WHERE is_test = 1 OR business_name LIKE 'TEST:%' OR business_name LIKE '[test]%'")->fetchAll(PDO::FETCH_COLUMN) ?: [];
    $removed = 0;
    foreach ($ids as $tid) {
        $removed += $pdo->prepare('DELETE FROM contractor_posts WHERE id = ?')->execute([(int)$tid]) ? 1 : 0;
        try {
            $pdo->prepare("DELETE FROM legal_agreements WHERE source = 'contractors' AND record_id = ?")->execute([(string)(int)$tid]);
        } catch (Throwable $e) {
            error_log('contractors purge consent row skipped');
        }
    }
    poll_json(['ok' => true, 'removed' => $removed, 'live' => ctr_write_json($pdo)]);
}

poll_json(['ok' => false, 'error' => 'Unknown action'], 400);
