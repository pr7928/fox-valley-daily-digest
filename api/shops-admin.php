<?php
/**
 * Token-protected moderation hook for Shop Local listings (mirrors contractors-admin.php).
 * Used by fox-valley-digest/shops.py. Touches only shop_posts and the private shop logo folder. Sends no email.
 * Actions: export, published, set_status, logo, delete, purge_test.
 */
declare(strict_types=1);
require __DIR__ . '/shops-lib.php';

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
    shop_init_schema($pdo);
} catch (Throwable $e) {
    poll_json(['ok' => false, 'error' => 'Database unavailable'], 500);
}

function shop_admin_row(array $r): array {
    return shop_public_row($r) + [
        'status' => (string)$r['status'],
        'hold_reason' => (string)($r['hold_reason'] ?? ''),
        'contact_name' => (string)$r['contact_name'],
        'email' => (string)$r['email'],
        'owner_confirmed' => (int)$r['owner_confirmed'] === 1,
        'logo_type' => (string)($r['logo_type'] ?? ''),
        'report_count' => (int)$r['report_count'],
        'is_test' => (int)$r['is_test'] === 1,
        'created_at' => (string)$r['created_at'],
    ];
}

function shop_row(PDO $pdo, int $id): ?array {
    $st = $pdo->prepare('SELECT * FROM shop_posts WHERE id = ?');
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}

if ($action === 'export') {
    $status = preg_replace('/[^a-z]/', '', (string)($body['status'] ?? 'queue')) ?: 'queue';
    if ($status === 'queue') {
        $stmt = $pdo->query("SELECT * FROM shop_posts WHERE status IN ('held','published') ORDER BY (status = 'held') DESC, created_at DESC LIMIT 800");
    } elseif ($status === 'all') {
        $stmt = $pdo->query('SELECT * FROM shop_posts ORDER BY created_at DESC LIMIT 2000');
    } else {
        $stmt = $pdo->prepare('SELECT * FROM shop_posts WHERE status = ? ORDER BY created_at DESC LIMIT 1000');
        $stmt->execute([$status]);
    }
    poll_json(['ok' => true, 'items' => array_map('shop_admin_row', $stmt->fetchAll(PDO::FETCH_ASSOC))]);
}

if ($action === 'published') {
    $st = $pdo->query("SELECT * FROM shop_posts WHERE status = 'published' ORDER BY shop_name ASC LIMIT 1000");
    poll_json(['ok' => true, 'items' => array_map('shop_public_row', $st->fetchAll(PDO::FETCH_ASSOC))]);
}

if ($action === 'set_status') {
    $id = (int)($body['id'] ?? 0);
    $status = (string)($body['status'] ?? '');
    if ($id <= 0 || !in_array($status, ['published', 'held', 'removed'], true)) {
        poll_json(['ok' => false, 'error' => 'id and status (published|held|removed) required'], 400);
    }
    $reason = mb_substr(trim((string)($body['reason'] ?? '')), 0, 250);
    $st = $pdo->prepare('UPDATE shop_posts SET status = ?, hold_reason = ? WHERE id = ?');
    $st->execute([$status, $status === 'published' ? null : ($reason !== '' ? $reason : 'set by editor'), $id]);
    $feed = shop_write_feed($pdo);
    poll_json(['ok' => true, 'id' => $id, 'status' => $status, 'changed' => $st->rowCount(), 'live_feed' => $feed]);
}

if ($action === 'logo') {
    $r = shop_row($pdo, (int)($body['id'] ?? 0));
    if (!$r || empty($r['logo_ref'])) {
        poll_json(['ok' => false, 'error' => 'no logo'], 404);
    }
    $p = shop_logo_path((string)$r['logo_ref'], (string)$r['logo_type']);
    if (!is_file($p)) {
        poll_json(['ok' => false, 'error' => 'logo file missing'], 404);
    }
    poll_json(['ok' => true, 'type' => (string)$r['logo_type'], 'data' => base64_encode((string)file_get_contents($p))]);
}

if ($action === 'delete') {
    $r = shop_row($pdo, (int)($body['id'] ?? 0));
    if (!$r) {
        poll_json(['ok' => false, 'error' => 'not found'], 404);
    }
    shop_delete_logo($r['logo_ref'] ?? null, $r['logo_type'] ?? null);
    $pdo->prepare('DELETE FROM shop_posts WHERE id = ?')->execute([(int)$r['id']]);
    $pdo->prepare("DELETE FROM legal_agreements WHERE source = 'shops' AND record_id = ?")->execute([(string)$r['id']]);
    $feed = shop_write_feed($pdo);
    poll_json(['ok' => true, 'deleted' => (int)$r['id'], 'live_feed' => $feed]);
}

if ($action === 'purge_test') {
    $rows = $pdo->query('SELECT id, logo_ref, logo_type FROM shop_posts WHERE is_test = 1')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        shop_delete_logo($r['logo_ref'] ?? null, $r['logo_type'] ?? null);
        $pdo->prepare("DELETE FROM legal_agreements WHERE source = 'shops' AND record_id = ?")->execute([(string)$r['id']]);
    }
    $n = $pdo->exec('DELETE FROM shop_posts WHERE is_test = 1');
    $feed = shop_write_feed($pdo);
    poll_json(['ok' => true, 'purged' => (int)$n, 'live_feed' => $feed]);
}

poll_json(['ok' => false, 'error' => 'unknown action'], 400);
