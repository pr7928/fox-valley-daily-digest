<?php
/**
 * Token-protected moderation hook for Local Contractors listings.
 * Used by fox-valley-digest/contractors.py (CLI and daily build). Sends no email.
 * Actions: export, published, set_status, set_name, refresh, purge_test.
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
        'bbb_status' => (string)($r['bbb_status'] ?? 'unchecked'),
        'bbb_rating' => (string)($r['bbb_rating'] ?? ''),
        'bbb_url' => (string)($r['bbb_url'] ?? ''),
        'bbb_submitted_url' => (string)($r['bbb_submitted_url'] ?? ''),
        'bbb_checked_at' => (string)($r['bbb_checked_at'] ?? ''),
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

if ($action === 'set_name') {
    $id = (int)($body['id'] ?? 0);
    $rawName = submit_clean((string)($body['business_name'] ?? $body['name'] ?? ''), 120);
    if ($id <= 0 || $rawName === '') {
        poll_json(['ok' => false, 'error' => 'id and business_name required'], 400);
    }
    $fmtName = ctr_format_business_name($rawName);
    $nameKey = submit_title_key($fmtName);
    $chk = $pdo->prepare('SELECT COUNT(*) FROM contractor_posts WHERE id = ?');
    $chk->execute([$id]);
    if (!(bool)$chk->fetchColumn()) {
        poll_json(['ok' => false, 'id' => $id, 'error' => 'not found'], 404);
    }
    $stmt = $pdo->prepare('UPDATE contractor_posts SET business_name = ?, name_key = ? WHERE id = ?');
    $stmt->execute([$fmtName, $nameKey, $id]);
    $live = ctr_write_json($pdo);
    poll_json(['ok' => true, 'id' => $id, 'business_name' => $fmtName, 'name_key' => $nameKey, 'live' => $live]);
}

if ($action === 'bbb_pending') {
    // Listings the BBB routine has not checked yet (live or held; never removed). Private: includes phone and website.
    $stmt = $pdo->query("SELECT * FROM contractor_posts WHERE bbb_status = 'unchecked' AND status IN ('published','held') ORDER BY created_at ASC LIMIT 200");
    $items = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $items[] = [
            'id' => (int)$r['id'],
            'name' => (string)$r['business_name'],
            'town' => CTR_CITIES[(string)$r['city']] ?? (string)$r['city'],
            'website' => (string)($r['website'] ?? ''),
            'phone' => (string)($r['phone'] ?? ''),
            'bbb_submitted_url' => (string)($r['bbb_submitted_url'] ?? ''),
        ];
    }
    poll_json(['ok' => true, 'count' => count($items), 'items' => $items]);
}

if ($action === 'bbb_set') {
    $id = (int)($body['id'] ?? 0);
    $status = (string)($body['status'] ?? '');
    $rating = strtoupper(trim((string)($body['rating'] ?? '')));
    $urlRaw = trim((string)($body['url'] ?? ''));
    if ($id <= 0 || !in_array($status, ['good', 'neutral', 'blocked', 'none'], true)) {
        poll_json(['ok' => false, 'error' => 'id and status (good|neutral|none|blocked) required'], 400);
    }
    if ($rating !== '' && !ctr_bbb_rating_ok($rating)) {
        poll_json(['ok' => false, 'error' => 'rating must be one of ' . implode(' ', CTR_BBB_RATINGS)], 400);
    }
    [$url, $urlErr] = ctr_validate_bbb($urlRaw);
    if ($urlErr !== null) {
        poll_json(['ok' => false, 'error' => $urlErr], 400);
    }
    if ($status === 'good' && ($rating === '' || $url === '')) {
        poll_json(['ok' => false, 'error' => 'status good needs --rating and a bbb.org --url'], 400);
    }
    $sel = $pdo->prepare('SELECT * FROM contractor_posts WHERE id = ?');
    $sel->execute([$id]);
    $row = $sel->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        poll_json(['ok' => false, 'id' => $id, 'error' => 'not found'], 404);
    }
    $upd = $pdo->prepare('UPDATE contractor_posts SET bbb_status = ?, bbb_rating = ?, bbb_url = ?, bbb_checked_at = NOW() WHERE id = ?');
    $upd->execute([$status, $rating !== '' ? $rating : null, $url !== '' ? $url : null, $id]);
    $blocked = false;
    if ($status === 'blocked') {
        // Out of public view at once, and the business (normalized name + phone + website) is blocklisted:
        // future submissions from it are auto-held, never posted.
        $pdo->prepare("UPDATE contractor_posts SET status = 'removed', hold_reason = ? WHERE id = ?")
            ->execute(['blocked after BBB record check', $id]);
        ctr_blocklist_add($pdo, $row, 'BBB record check');
        $blocked = true;
    }
    $live = ctr_write_json($pdo);
    poll_json(['ok' => true, 'id' => $id, 'bbb_status' => $status, 'bbb_rating' => $rating, 'bbb_url' => $url, 'blocklisted' => $blocked, 'live' => $live]);
}

if ($action === 'blocklist') {
    $rows = $pdo->query('SELECT id, block_name, block_phone, block_host, source_id, reason, created_at FROM contractor_blocklist ORDER BY id DESC LIMIT 500')->fetchAll(PDO::FETCH_ASSOC);
    poll_json(['ok' => true, 'count' => count($rows), 'items' => $rows]);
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
    $pdo->exec('DELETE FROM contractor_blocklist WHERE is_test = 1');
    poll_json(['ok' => true, 'removed' => $removed, 'live' => ctr_write_json($pdo)]);
}

poll_json(['ok' => false, 'error' => 'Unknown action'], 400);
