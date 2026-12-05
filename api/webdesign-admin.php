<?php
/**
 * Token-protected inbox hook for Website Design Services inquiries.
 * Used by fox-valley-digest/webdesign_queue.py. Sends no email.
 * Actions: list, show, set_status, purge_test.
 */
declare(strict_types=1);
require __DIR__ . '/webdesign-lib.php';

$cfg = poll_config();
$token = (string)($cfg['pipeline_token'] ?? '');
$given = (string)($_SERVER['HTTP_X_PIPELINE_TOKEN'] ?? '');
if ($token === '' || !hash_equals($token, $given)) {
    poll_json(['ok' => false, 'error' => 'Unauthorized'], 403);
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    poll_json(['ok' => false, 'error' => 'POST required'], 405);
}
$raw = file_get_contents('php://input') ?: '';
$body = str_contains((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'json') ? json_decode($raw, true) : null;
if (!is_array($body)) {
    $body = $_POST;
}
$action = (string)($body['action'] ?? $_GET['action'] ?? '');

try {
    $pdo = wd_db();
} catch (Throwable $e) {
    poll_json(['ok' => false, 'error' => 'Database unavailable'], 500);
}

function wd_admin_row(array $r): array {
    return [
        'id' => (int)$r['id'], 'status' => (string)$r['status'], 'test' => (bool)$r['is_test'],
        'name' => (string)$r['name'], 'business' => (string)$r['business'], 'email' => (string)$r['email'],
        'phone' => (string)($r['phone'] ?? ''), 'town' => (string)(WD_TOWNS[$r['town']] ?? $r['town']),
        'has_site' => (string)$r['has_site'], 'site_url' => (string)($r['site_url'] ?? ''),
        'service' => (string)($r['service'] ?? 'web-design'),
        'service_label' => (string)(WD_SERVICES[$r['service'] ?? 'web-design'] ?? ($r['service'] ?? 'Website Design')),
        'needs' => array_values(array_map(fn($n) => (wd_needs_map()[$n] ?? $n), array_filter(explode(',', (string)$r['needs'])))),
        'budget' => $r['budget'] !== null ? (string)(WD_BUDGETS[$r['budget']] ?? $r['budget']) : '',
        'contact_method' => (string)(WD_CONTACT_METHODS[$r['contact_method']] ?? $r['contact_method']),
        'best_time' => (string)($r['best_time'] ?? ''), 'message' => (string)($r['message'] ?? ''),
        'inspo_links' => (string)($r['inspo_links'] ?? ''),
        'inspo_notes' => (string)($r['inspo_notes'] ?? ''),
        'inspo_files' => wd_inspo_files_public($r),
        'created_at' => (string)$r['created_at'],
    ];
}

if ($action === 'list') {
    $status = preg_replace('/[^a-z]/', '', (string)($body['status'] ?? 'new')) ?: 'new';
    $incTest = !empty($body['include_test']);
    $sql = 'SELECT * FROM webdesign_inquiries WHERE ' . ($status === 'all' ? '1=1' : 'status = ?') . ($incTest ? '' : ' AND is_test = 0') . ' ORDER BY created_at ASC LIMIT 300';
    $st = $pdo->prepare($sql);
    $st->execute($status === 'all' ? [] : [$status]);
    $items = array_map('wd_admin_row', $st->fetchAll());
    poll_json(['ok' => true, 'count' => count($items), 'items' => $items]);
}
if ($action === 'show') {
    $st = $pdo->prepare('SELECT * FROM webdesign_inquiries WHERE id = ?');
    $st->execute([(int)($body['id'] ?? 0)]);
    $r = $st->fetch();
    if (!$r) {
        poll_json(['ok' => false, 'error' => 'Not found'], 404);
    }
    poll_json(['ok' => true, 'item' => wd_admin_row($r)]);
}
if ($action === 'set_status') {
    $status = (string)($body['status'] ?? '');
    if (!in_array($status, WD_STATUSES, true)) {
        poll_json(['ok' => false, 'error' => 'Bad status'], 400);
    }
    $st = $pdo->prepare('UPDATE webdesign_inquiries SET status = ? WHERE id = ?');
    $st->execute([$status, (int)($body['id'] ?? 0)]);
    poll_json(['ok' => true, 'updated' => $st->rowCount()]);
}
if ($action === 'purge_test') {
    $ids = $pdo->query('SELECT id, inspo_files FROM webdesign_inquiries WHERE is_test = 1')->fetchAll();
    foreach ($ids as $row) {
        wd_delete_inspo_files(isset($row['inspo_files']) ? (string)$row['inspo_files'] : null);
    }
    $idList = array_map(static fn($row) => $row['id'], $ids);
    $n = (int)$pdo->exec('DELETE FROM webdesign_inquiries WHERE is_test = 1');
    try {
        legal_consent_ensure($pdo);
        foreach ($idList as $tid) {
            $pdo->prepare("DELETE FROM legal_agreements WHERE source = 'webdesign' AND record_id = ?")->execute([(string)$tid]);
        }
    } catch (Throwable $e) {
        error_log('webdesign purge consent: ' . get_class($e));
    }
    poll_json(['ok' => true, 'removed' => $n]);
}
poll_json(['ok' => false, 'error' => 'Unknown action'], 400);
