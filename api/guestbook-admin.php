<?php
/**
 * Token-protected moderation hook for the Visitor Guest Book (/visit/#guest-book).
 * Used by fox-valley-digest/guestbook_queue.py. Sends no email.
 * Actions: export, set_status, purge_test, published.
 * Statuses: new (unscreened) -> published | rejected (reason).
 */
declare(strict_types=1);
require_once __DIR__ . '/guestbook-lib.php';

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
    gb_init_schema($pdo);
} catch (Throwable $e) {
    poll_json(['ok' => false, 'error' => 'Database unavailable'], 500);
}

if ($action === 'export') {
    $status = preg_replace('/[^a-z-]/', '', (string)($body['status'] ?? 'new')) ?: 'new';
    if ($status === 'all') {
        $st = $pdo->query("SELECT * FROM guestbook_entries ORDER BY created_at DESC, id DESC LIMIT 2000");
        $rows = $st ? $st->fetchAll(PDO::FETCH_ASSOC) : [];
    } else {
        $st = $pdo->prepare("SELECT * FROM guestbook_entries WHERE status = ? ORDER BY created_at ASC, id ASC LIMIT 1000");
        $st->execute([$status]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
    $items = array_map('gb_admin_entry', $rows);
    poll_json(['ok' => true, 'count' => count($items), 'entries' => $items]);
}

if ($action === 'published') {
    $entries = gb_live_entries($pdo);
    poll_json(['ok' => true, 'count' => count($entries), 'entries' => $entries, 'countries' => gb_country_tally($pdo)]);
}

if ($action === 'countries') {
    poll_json(['ok' => true, 'countries' => gb_country_tally($pdo)]);
}

if ($action === 'set_status') {
    $id = (int)($body['id'] ?? 0);
    $status = strtolower(trim((string)($body['status'] ?? '')));
    $reason = strtolower(trim((string)($body['reason'] ?? '')));
    $note = gb_clean((string)($body['note'] ?? ''), 240);
    if ($id <= 0) {
        poll_json(['ok' => false, 'error' => 'Missing id'], 400);
    }
    if (!in_array($status, ['published', 'rejected'], true)) {
        poll_json(['ok' => false, 'error' => 'Status must be published or rejected'], 400);
    }
    $st = $pdo->prepare('SELECT * FROM guestbook_entries WHERE id = ?');
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        poll_json(['ok' => false, 'error' => 'Entry not found'], 404);
    }
    if ($status === 'rejected') {
        if (!in_array($reason, GB_REASONS, true)) {
            poll_json(['ok' => false, 'error' => 'Reject reason required'], 400);
        }
        $up = $pdo->prepare("UPDATE guestbook_entries SET status = 'rejected', reject_reason = ?, reject_note = ? WHERE id = ?");
        $up->execute([$reason, $note !== '' ? $note : null, $id]);
    } else {
        $up = $pdo->prepare("UPDATE guestbook_entries SET status = 'published', reject_reason = NULL, reject_note = NULL WHERE id = ?");
        $up->execute([$id]);
    }
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC) ?: $row;
    poll_json(['ok' => true, 'entry' => gb_admin_entry($row)]);
}

if ($action === 'purge_test') {
    $st = $pdo->query("SELECT id FROM guestbook_entries WHERE is_test = 1
        OR LOWER(LTRIM(display_name)) IN ('test')
        OR LOWER(LTRIM(display_name)) LIKE 'test:%'
        OR LOWER(LTRIM(display_name)) LIKE 'test :%'
        OR LOWER(LTRIM(display_name)) LIKE '[test]%'
        OR LOWER(LTRIM(title)) LIKE 'test:%'
        OR LOWER(LTRIM(title)) LIKE 'test :%'
        OR LOWER(LTRIM(title)) LIKE '[test]%'
        OR LOWER(LTRIM(body)) LIKE 'test:%'
        OR LOWER(LTRIM(body)) LIKE 'test :%'
        OR LOWER(LTRIM(body)) LIKE '[test]%'
        OR LOWER(LTRIM(IFNULL(hometown,''))) LIKE 'test:%'
        OR LOWER(LTRIM(IFNULL(hometown,''))) LIKE '[test]%'");
    $ids = array_map(static fn($r) => (int)$r['id'], $st ? $st->fetchAll(PDO::FETCH_ASSOC) : []);
    $deleted = 0;
    if ($ids) {
        $in = implode(',', $ids);
        $deleted = (int)$pdo->exec("DELETE FROM guestbook_entries WHERE id IN ({$in})");
    }
    poll_json(['ok' => true, 'deleted' => $deleted, 'ids' => $ids]);
}

poll_json(['ok' => false, 'error' => 'Unknown action'], 400);
