<?php
/**
 * Token-protected moderation hook for Become a Sponsor inquiries.
 * Used by fox-valley-digest/sponsors_queue.py. Sends no email.
 * Actions: export, show, set_status, logo, purge_test.
 */
declare(strict_types=1);
require __DIR__ . '/sponsors-lib.php';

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
    sponsor_init_schema($pdo);
} catch (Throwable $e) {
    poll_json(['ok' => false, 'error' => 'Database unavailable'], 500);
}

if ($action === 'export') {
    $status = preg_replace('/[^a-z-]/', '', (string)($body['status'] ?? 'queue')) ?: 'queue';
    $days = max(1, min(365, (int)($body['days'] ?? 30)));
    if ($status === 'queue') {
        $stmt = $pdo->prepare("SELECT * FROM sponsor_inquiries WHERE status IN ('new','contacted','approved') OR created_at >= (NOW() - INTERVAL ? DAY) ORDER BY created_at DESC LIMIT 500");
        $stmt->execute([$days]);
    } elseif ($status === 'all') {
        $stmt = $pdo->query('SELECT * FROM sponsor_inquiries ORDER BY created_at DESC LIMIT 2000');
    } else {
        if (!in_array($status, SPONSOR_STATUSES, true)) {
            poll_json(['ok' => false, 'error' => 'unknown status'], 400);
        }
        $stmt = $pdo->prepare('SELECT * FROM sponsor_inquiries WHERE status = ? ORDER BY created_at DESC LIMIT 1000');
        $stmt->execute([$status]);
    }
    $rows = array_map('sponsor_admin_row', $stmt->fetchAll());
    poll_json(['ok' => true, 'count' => count($rows), 'items' => $rows]);
}

if ($action === 'show') {
    $id = (int)($body['id'] ?? 0);
    if ($id <= 0) {
        poll_json(['ok' => false, 'error' => 'id required'], 400);
    }
    $stmt = $pdo->prepare('SELECT * FROM sponsor_inquiries WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) {
        poll_json(['ok' => false, 'error' => 'not found'], 404);
    }
    poll_json(['ok' => true, 'item' => sponsor_admin_row($row)]);
}

if ($action === 'set_status') {
    $id = (int)($body['id'] ?? 0);
    $status = (string)($body['status'] ?? '');
    if ($id <= 0 || !in_array($status, SPONSOR_STATUSES, true)) {
        poll_json(['ok' => false, 'error' => 'id and status (new|contacted|approved|declined|archived) required'], 400);
    }
    $stmt = $pdo->prepare('UPDATE sponsor_inquiries SET status = ?, status_at = NOW() WHERE id = ?');
    $stmt->execute([$status, $id]);
    $found = $stmt->rowCount() > 0;
    if (!$found) {
        $check = $pdo->prepare('SELECT COUNT(*) FROM sponsor_inquiries WHERE id = ?');
        $check->execute([$id]);
        $found = (int)$check->fetchColumn() > 0;
    }
    poll_json(['ok' => $found, 'id' => $id, 'status' => $status, 'error' => $found ? null : 'not found']);
}

if ($action === 'logo') {
    $id = (int)($body['id'] ?? 0);
    if ($id <= 0) {
        poll_json(['ok' => false, 'error' => 'id required'], 400);
    }
    $stmt = $pdo->prepare('SELECT logo_ref, logo_type, logo_name, logo_bytes FROM sponsor_inquiries WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row || empty($row['logo_ref'])) {
        poll_json(['ok' => false, 'error' => 'no logo'], 404);
    }
    $path = sponsor_logo_path((string)$row['logo_ref'], (string)$row['logo_type']);
    if (!is_file($path) || !is_readable($path)) {
        poll_json(['ok' => false, 'error' => 'logo file missing'], 404);
    }
    $types = [
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'webp' => 'image/webp',
        'svg' => 'image/svg+xml',
    ];
    $mime = $types[$row['logo_type']] ?? 'application/octet-stream';
    $name = (string)($row['logo_name'] ?: ('logo.' . $row['logo_type']));
    $name = preg_replace('/[^\w.\-]+/', '_', $name) ?: 'logo';
    header('Content-Type: ' . $mime);
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Content-Length: ' . (string)filesize($path));
    header('Cache-Control: no-store');
    header('X-Logo-Type: ' . (string)$row['logo_type']);
    header('X-Logo-Name: ' . rawurlencode($name));
    readfile($path);
    exit;
}

if ($action === 'purge_test') {
    $stmt = $pdo->query('SELECT id, logo_ref, logo_type, business_name, contact_name, message, notes FROM sponsor_inquiries');
    $removed = 0;
    $del = $pdo->prepare('DELETE FROM sponsor_inquiries WHERE id = ?');
    foreach ($stmt->fetchAll() as $row) {
        if (!sponsor_is_test_row($row)) {
            continue;
        }
        sponsor_delete_logo((string)($row['logo_ref'] ?? ''), (string)($row['logo_type'] ?? ''));
        $del->execute([(int)$row['id']]);
        $removed += $del->rowCount();
    }
    poll_json(['ok' => true, 'removed' => $removed]);
}

poll_json(['ok' => false, 'error' => 'Unknown action'], 400);
