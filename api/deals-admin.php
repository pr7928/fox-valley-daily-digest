<?php
/**
 * Token-protected moderation hook for Local Deals.
 * Used by fox-valley-digest/deals_queue.py. Sends no email.
 * Actions: export, show, set_status, set_featured, set_dates, expire, logo, stats, purge_test,
 * delete (one deal by id + matching confirm_business; optional dry), 
 * guard_scan (text recheck), logo_queue + logo_set (held logo review).
 */
declare(strict_types=1);
@include_once __DIR__ . '/ntfy-lib.php';
require __DIR__ . '/deals-lib.php';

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
    deals_init_schema($pdo);
    deals_expire_due($pdo);
} catch (Throwable $e) {
    poll_json(['ok' => false, 'error' => 'Database unavailable'], 500);
}

if ($action === 'export') {
    $status = preg_replace('/[^a-z-]/', '', (string)($body['status'] ?? 'queue')) ?: 'queue';
    $days = max(1, min(365, (int)($body['days'] ?? 30)));
    if ($status === 'queue') {
        $stmt = $pdo->prepare("SELECT * FROM deals WHERE status IN ('new','approved') OR created_at >= (NOW() - INTERVAL ? DAY) ORDER BY created_at DESC LIMIT 500");
        $stmt->execute([$days]);
    } elseif ($status === 'current') {
        $today = deals_today()->format('Y-m-d');
        $stmt = $pdo->prepare("SELECT * FROM deals WHERE status = 'approved' AND start_date <= ? AND end_date >= ? ORDER BY featured DESC, end_date ASC, id DESC");
        $stmt->execute([$today, $today]);
    } elseif ($status === 'all') {
        $stmt = $pdo->query('SELECT * FROM deals ORDER BY created_at DESC LIMIT 2000');
    } else {
        if (!in_array($status, DEAL_STATUSES, true)) {
            poll_json(['ok' => false, 'error' => 'unknown status'], 400);
        }
        $stmt = $pdo->prepare('SELECT * FROM deals WHERE status = ? ORDER BY created_at DESC LIMIT 1000');
        $stmt->execute([$status]);
    }
    $rows = array_map('deals_admin_row', $stmt->fetchAll());
    poll_json(['ok' => true, 'count' => count($rows), 'items' => $rows]);
}

if ($action === 'show') {
    $id = (int)($body['id'] ?? 0);
    if ($id <= 0) {
        poll_json(['ok' => false, 'error' => 'id required'], 400);
    }
    $stmt = $pdo->prepare('SELECT * FROM deals WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) {
        poll_json(['ok' => false, 'error' => 'not found'], 404);
    }
    poll_json(['ok' => true, 'item' => deals_admin_row($row)]);
}

if ($action === 'set_status') {
    $id = (int)($body['id'] ?? 0);
    $status = (string)($body['status'] ?? '');
    if ($id <= 0 || !in_array($status, DEAL_STATUSES, true)) {
        poll_json(['ok' => false, 'error' => 'id and status (new|approved|declined|expired|archived) required'], 400);
    }
    $stmt = $pdo->prepare('SELECT * FROM deals WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) {
        poll_json(['ok' => false, 'error' => 'not found'], 404);
    }
    if ($status === 'approved') {
        $today = deals_today()->format('Y-m-d');
        if ((string)$row['end_date'] < $today) {
            poll_json(['ok' => false, 'error' => 'cannot approve a deal whose end date has already passed'], 400);
        }
    }
    $featured = !empty($row['featured']);
    if (in_array($status, ['declined', 'expired', 'archived'], true)) {
        $featured = false;
    }
    $upd = $pdo->prepare('UPDATE deals SET status = ?, status_at = NOW(), featured = ? WHERE id = ?');
    $upd->execute([$status, $featured ? 1 : 0, $id]);
    if ($status === 'declined' && !empty($row['logo_ref'])) {
        // A declined deal never keeps its logo.
        deals_delete_logo((string)$row['logo_ref'], (string)$row['logo_type']);
        $pdo->prepare("UPDATE deals SET logo_state = 'rejected', logo_ref = NULL, logo_bytes = NULL WHERE id = ?")->execute([$id]);
    }
    poll_json(['ok' => true, 'id' => $id, 'status' => $status, 'featured' => $featured]);
}

if ($action === 'set_featured') {
    $id = (int)($body['id'] ?? 0);
    $on = !empty($body['featured']);
    if ($id <= 0) {
        poll_json(['ok' => false, 'error' => 'id required'], 400);
    }
    $stmt = $pdo->prepare('SELECT * FROM deals WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) {
        poll_json(['ok' => false, 'error' => 'not found'], 404);
    }
    if ($on && !deals_is_current($row)) {
        poll_json(['ok' => false, 'error' => 'only a current approved deal can be featured'], 400);
    }
    $upd = $pdo->prepare('UPDATE deals SET featured = ? WHERE id = ?');
    $upd->execute([$on ? 1 : 0, $id]);
    poll_json(['ok' => true, 'id' => $id, 'featured' => $on]);
}

if ($action === 'expire') {
    $id = (int)($body['id'] ?? 0);
    if ($id <= 0) {
        poll_json(['ok' => false, 'error' => 'id required'], 400);
    }
    $stmt = $pdo->prepare("UPDATE deals SET status = 'expired', status_at = NOW(), featured = 0 WHERE id = ?");
    $stmt->execute([$id]);
    $found = $stmt->rowCount() > 0;
    if (!$found) {
        $check = $pdo->prepare('SELECT COUNT(*) FROM deals WHERE id = ?');
        $check->execute([$id]);
        $found = (int)$check->fetchColumn() > 0;
    }
    poll_json(['ok' => $found, 'id' => $id, 'status' => 'expired', 'error' => $found ? null : 'not found']);
}

if ($action === 'set_dates') {
    $id = (int)($body['id'] ?? 0);
    $startRaw = trim((string)($body['start'] ?? ''));
    $endRaw = trim((string)($body['end'] ?? ''));
    if ($id <= 0 || $startRaw === '' || $endRaw === '') {
        poll_json(['ok' => false, 'error' => 'id, start and end required'], 400);
    }
    $tz = new DateTimeZone(POLL_TZ);
    $startDate = DateTimeImmutable::createFromFormat('!Y-m-d', $startRaw, $tz);
    $endDate = DateTimeImmutable::createFromFormat('!Y-m-d', $endRaw, $tz);
    if (!$startDate || $startDate->format('Y-m-d') !== $startRaw || !$endDate || $endDate->format('Y-m-d') !== $endRaw) {
        poll_json(['ok' => false, 'error' => 'start and end must be YYYY-MM-DD'], 400);
    }
    if ($endDate < $startDate) {
        poll_json(['ok' => false, 'error' => 'start must be on or before end'], 400);
    }
    $span = (int)$startDate->diff($endDate)->format('%a') + 1;
    if ($span > DEAL_MAX_DAYS) {
        poll_json(['ok' => false, 'error' => 'deals may run 30 days or fewer'], 400);
    }
    $stmt = $pdo->prepare('SELECT * FROM deals WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) {
        poll_json(['ok' => false, 'error' => 'not found'], 404);
    }
    $upd = $pdo->prepare('UPDATE deals SET start_date = ?, end_date = ? WHERE id = ?');
    $upd->execute([$startDate->format('Y-m-d'), $endDate->format('Y-m-d'), $id]);
    $stmt = $pdo->prepare('SELECT * FROM deals WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    poll_json([
        'ok' => true,
        'id' => $id,
        'start_date' => (string)$row['start_date'],
        'end_date' => (string)$row['end_date'],
        'item' => deals_admin_row($row),
    ]);
}

if ($action === 'logo') {
    $id = (int)($body['id'] ?? 0);
    if ($id <= 0) {
        poll_json(['ok' => false, 'error' => 'id required'], 400);
    }
    $stmt = $pdo->prepare('SELECT logo_ref, logo_type, logo_name, logo_bytes FROM deals WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row || empty($row['logo_ref'])) {
        poll_json(['ok' => false, 'error' => 'no logo'], 404);
    }
    // Admin download: attachment, no-store (may be an unapproved logo).
    $path = deals_logo_path((string)$row['logo_ref'], (string)$row['logo_type']);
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

if ($action === 'guard_scan') {
    // Backstop text recheck: every approved or new deal that is not already expired.
    $stmt = $pdo->query("SELECT * FROM deals WHERE status IN ('approved','new') ORDER BY id ASC LIMIT 2000");
    $flagged = [];
    $checked = 0;
    foreach ($stmt->fetchAll() as $row) {
        $checked++;
        $fields = [
            'business_name' => (string)$row['business_name'],
            'business_website' => (string)($row['website'] ?? ''),
            'street_address' => (string)($row['street_address'] ?? ''),
            'contact_name' => (string)$row['contact_name'],
            'contact_title' => (string)($row['contact_title'] ?? ''),
            'email' => (string)$row['email'],
            'offer_headline' => (string)$row['offer_headline'],
            'offer_details' => (string)($row['offer_details'] ?? ''),
            'redemption_code' => (string)$row['redemption_code'],
            'logo_name' => (string)($row['logo_name'] ?? ''),
        ];
        $found = deals_guard_text($fields);
        if ($found) {
            $flagged[] = ['id' => (int)$row['id'], 'status' => (string)$row['status'], 'reasons' => $found, 'note' => deals_guard_note($found, 'backstop-declined')];
        }
    }
    poll_json(['ok' => true, 'checked' => $checked, 'flagged' => $flagged]);
}

if ($action === 'logo_queue') {
    $stmt = $pdo->query("SELECT id, logo_type, logo_bytes, status FROM deals WHERE logo_ref IS NOT NULL AND logo_state = 'held' AND status IN ('approved','expired') ORDER BY id ASC LIMIT 200");
    poll_json(['ok' => true, 'items' => $stmt->fetchAll()]);
}

if ($action === 'logo_set') {
    // state ok: publish the logo. state rejected: delete the file and clear the logo.
    $id = (int)($body['id'] ?? 0);
    $state = (string)($body['state'] ?? '');
    if ($id <= 0 || !in_array($state, ['ok', 'rejected'], true)) {
        poll_json(['ok' => false, 'error' => 'id and state (ok|rejected) required'], 400);
    }
    $stmt = $pdo->prepare('SELECT logo_ref, logo_type, status FROM deals WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row || empty($row['logo_ref'])) {
        poll_json(['ok' => false, 'error' => 'no logo'], 404);
    }
    if ($state === 'ok') {
        $upd = $pdo->prepare("UPDATE deals SET logo_state = 'ok' WHERE id = ? AND status IN ('approved','expired')");
        $upd->execute([$id]);
    } else {
        deals_delete_logo((string)$row['logo_ref'], (string)$row['logo_type']);
        $upd = $pdo->prepare("UPDATE deals SET logo_state = 'rejected', logo_ref = NULL, logo_bytes = NULL WHERE id = ?");
        $upd->execute([$id]);
        if (function_exists('ntfy_submission')) { ntfy_submission('Local Deal logo', 'rejected', ['force_status' => 'rejected', 'url' => '/deals/']); }
    }
    poll_json(['ok' => true, 'id' => $id, 'logo_state' => $state]);
}

if ($action === 'stats') {
    $month = trim((string)($body['month'] ?? ''));
    if ($month !== '' && !preg_match('/^\d{4}-\d{2}$/', $month)) {
        poll_json(['ok' => false, 'error' => 'month must be YYYY-MM'], 400);
    }
    $business = submit_clean((string)($body['business'] ?? ''), 180);
    $params = [];
    $where = '1=1';
    if ($month !== '') {
        $where .= ' AND e.day >= ? AND e.day < ?';
        $start = $month . '-01';
        $end = (new DateTimeImmutable($start, new DateTimeZone(POLL_TZ)))->modify('first day of next month')->format('Y-m-d');
        $params[] = $start;
        $params[] = $end;
    }
    if ($business !== '') {
        $where .= ' AND d.business_name LIKE ?';
        $params[] = '%' . $business . '%';
    }
    $sql = "SELECT d.id, d.business_name, d.offer_headline, d.town, d.category, d.status, d.featured,
                   d.start_date, d.end_date, d.views AS lifetime_views, d.taps AS lifetime_taps,
                   DATE_FORMAT(e.day, '%Y-%m') AS month,
                   SUM(e.event = 'view') AS views,
                   SUM(e.event = 'tap') AS taps
            FROM deal_events e
            INNER JOIN deals d ON d.id = e.deal_id
            WHERE $where
            GROUP BY d.id, DATE_FORMAT(e.day, '%Y-%m')
            ORDER BY month DESC, d.business_name, d.id";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = [];
    foreach ($stmt->fetchAll() as $r) {
        $rows[] = [
            'id' => (int)$r['id'],
            'business_name' => (string)$r['business_name'],
            'offer_headline' => (string)$r['offer_headline'],
            'town' => (string)$r['town'],
            'town_label' => DEAL_TOWNS[$r['town']] ?? (string)$r['town'],
            'category' => (string)$r['category'],
            'category_label' => DEAL_CATEGORIES[$r['category']] ?? (string)$r['category'],
            'status' => (string)$r['status'],
            'featured' => !empty($r['featured']),
            'start_date' => (string)$r['start_date'],
            'end_date' => (string)$r['end_date'],
            'month' => (string)$r['month'],
            'views' => (int)$r['views'],
            'taps' => (int)$r['taps'],
            'lifetime_views' => (int)$r['lifetime_views'],
            'lifetime_taps' => (int)$r['lifetime_taps'],
        ];
    }
    // Business rollup
    $byBiz = [];
    foreach ($rows as $r) {
        $key = $r['business_name'] . '|' . $r['month'];
        if (!isset($byBiz[$key])) {
            $byBiz[$key] = [
                'business_name' => $r['business_name'],
                'month' => $r['month'],
                'deals' => 0,
                'views' => 0,
                'taps' => 0,
            ];
        }
        $byBiz[$key]['deals'] += 1;
        $byBiz[$key]['views'] += $r['views'];
        $byBiz[$key]['taps'] += $r['taps'];
    }
    poll_json([
        'ok' => true,
        'month' => $month,
        'count' => count($rows),
        'items' => $rows,
        'by_business' => array_values($byBiz),
    ]);
}


if ($action === 'delete') {
    // Delete one deal by id. confirm_business must match business_name exactly.
    // dry=true returns the deal, deal_events, and any legal_agreements rows without deleting.
    // legal_agreements rows are included in the payload but are never deleted here.
    $id = (int)($body['id'] ?? 0);
    $confirm = trim((string)($body['confirm_business'] ?? ''));
    $dry = !empty($body['dry']);
    if ($id <= 0 || $confirm === '') {
        poll_json(['ok' => false, 'error' => 'id and confirm_business required'], 400);
    }
    $stmt = $pdo->prepare('SELECT * FROM deals WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) {
        poll_json(['ok' => false, 'error' => 'not found'], 404);
    }
    if ((string)$row['business_name'] !== $confirm) {
        poll_json(['ok' => false, 'error' => 'confirm_business does not match'], 409);
    }
    $evStmt = $pdo->prepare('SELECT * FROM deal_events WHERE deal_id = ? ORDER BY id');
    $evStmt->execute([$id]);
    $events = $evStmt->fetchAll();
    $agreements = [];
    try {
        $agStmt = $pdo->prepare("SELECT * FROM legal_agreements WHERE source = 'deals' AND record_id = ? ORDER BY id");
        $agStmt->execute([(string)$id]);
        $agreements = $agStmt->fetchAll();
    } catch (Throwable $e) {
        $agreements = [];
    }
    $payload = [
        'ok' => true,
        'dry' => $dry,
        'id' => $id,
        'item' => deals_admin_row($row),
        'events' => $events,
        'legal_agreements' => $agreements,
        'legal_agreements_kept' => true,
    ];
    if ($dry) {
        poll_json($payload);
    }
    deals_delete_logo((string)($row['logo_ref'] ?? ''), (string)($row['logo_type'] ?? ''));
    $delEv = $pdo->prepare('DELETE FROM deal_events WHERE deal_id = ?');
    $delEv->execute([$id]);
    $del = $pdo->prepare('DELETE FROM deals WHERE id = ? AND business_name = ?');
    $del->execute([$id, $confirm]);
    $payload['removed'] = $del->rowCount();
    $payload['events_removed'] = $delEv->rowCount();
    if ((int)$payload['removed'] < 1) {
        poll_json(['ok' => false, 'error' => 'delete failed', 'id' => $id] + $payload, 500);
    }
    poll_json($payload);
}

if ($action === 'purge_test') {
    $stmt = $pdo->query('SELECT id, logo_ref, logo_type, business_name, contact_name, offer_headline, offer_details FROM deals');
    $removed = 0;
    $del = $pdo->prepare('DELETE FROM deals WHERE id = ?');
    $delEv = $pdo->prepare('DELETE FROM deal_events WHERE deal_id = ?');
    foreach ($stmt->fetchAll() as $row) {
        if (!deals_is_test_row($row)) {
            continue;
        }
        deals_delete_logo((string)($row['logo_ref'] ?? ''), (string)($row['logo_type'] ?? ''));
        $delEv->execute([(int)$row['id']]);
        $del->execute([(int)$row['id']]);
        $removed += $del->rowCount();
    }
    poll_json(['ok' => true, 'removed' => $removed]);
}

poll_json(['ok' => false, 'error' => 'Unknown action'], 400);
