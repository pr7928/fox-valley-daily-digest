<?php
/**
 * Token-protected hook for the box worker (fox-valley-digest/newsletters_queue.py). POST only.
 * Header X-Pipeline-Token. Actions:
 *   status                    queue counts, switch, recent mail results (no addresses)
 *   pull [limit]              queued requests: id, email, mode (new|set|unsub_all), ids[], verified
 *   ack id status note [issue_link=1]   status applied|rejected|skipped|failed; issue_link emails the private link
 *   sync contacts[] [full=1]  [{email,status,ids[]}] from Reach: replaces nl_state (keyed hashes only)
 *   set_live value            0|1: the master switch (also controls whether any email can be sent)
 *   mail_log [limit]          recent logged mails (bodies only for mails that were NOT sent), for testing
 *   purge_test                delete everything tied to reserved test addresses (example.test etc.)
 * Sends no email by itself, except ack issue_link for a real address, and only while the switch is on.
 */
declare(strict_types=1);
require_once __DIR__ . '/newsletters-lib.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    poll_json(['ok' => false, 'error' => 'POST required'], 405);
}
$cfg = poll_config();
$token = (string)($cfg['pipeline_token'] ?? '');
$given = (string)($_SERVER['HTTP_X_PIPELINE_TOKEN'] ?? '');
if ($token === '' || !hash_equals($token, $given)) {
    poll_json(['ok' => false, 'error' => 'Unauthorized'], 403);
}
$body = json_decode(file_get_contents('php://input', false, null, 0, 4000000) ?: '', true);
if (!is_array($body)) {
    $body = $_POST;
}
$action = (string)($body['action'] ?? '');
try {
    $pdo = nl_db();
    $catalog = nl_catalog();
} catch (Throwable $e) {
    poll_json(['ok' => false, 'error' => 'Database unavailable'], 500);
}

if ($action === 'status') {
    $q = $pdo->query("SELECT status, COUNT(*) AS n FROM nl_queue GROUP BY status")->fetchAll();
    $m = $pdo->query("SELECT sent, COUNT(*) AS n FROM nl_mail_log WHERE created_at > DATE_SUB(NOW(), INTERVAL 7 DAY) GROUP BY sent")->fetchAll();
    poll_json(['ok' => true, 'live' => nl_live($pdo), 'queue' => $q, 'mail_7d' => $m,
               'state_rows' => (int)$pdo->query('SELECT COUNT(*) FROM nl_state')->fetchColumn(),
               'catalog' => array_keys($catalog)]);
}
if ($action === 'pull') {
    $limit = max(1, min(100, (int)($body['limit'] ?? 50)));
    $rows = $pdo->query("SELECT id, email, mode, ids, verified, created_at FROM nl_queue WHERE status = 'queued' ORDER BY id ASC LIMIT {$limit}")->fetchAll();
    foreach ($rows as &$r) {
        $r['id'] = (int)$r['id'];
        $r['verified'] = (int)$r['verified'] === 1;
        $r['ids'] = $r['ids'] === '' ? [] : explode(',', (string)$r['ids']);
    }
    unset($r);
    poll_json(['ok' => true, 'count' => count($rows), 'requests' => $rows]);
}
if ($action === 'ack') {
    $id = (int)($body['id'] ?? 0);
    $status = (string)($body['status'] ?? '');
    if ($id < 1 || !in_array($status, ['applied', 'rejected', 'skipped', 'failed'], true)) {
        poll_json(['ok' => false, 'error' => 'Bad ack'], 400);
    }
    $st = $pdo->prepare('SELECT email, ids FROM nl_queue WHERE id = ?');
    $st->execute([$id]);
    $row = $st->fetch();
    if (!$row) {
        poll_json(['ok' => false, 'error' => 'No such request'], 404);
    }
    $pdo->prepare('UPDATE nl_queue SET status = ?, note = ?, done_at = NOW() WHERE id = ?')
        ->execute([$status, mb_substr((string)($body['note'] ?? ''), 0, 250), $id]);
    $mailed = null;
    if (!empty($body['issue_link']) && $status === 'rejected') {
        // The address turned out to be in Reach already: verify ownership with the private link instead.
        $email = (string)$row['email'];
        if (nl_state($pdo, $email) === null) {
            $pdo->prepare('INSERT INTO nl_state (email_hash, ids, status) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE updated_at = NOW()')
                ->execute([nl_email_hash($email), '', 'subscribed']);
        }
        if (nl_tokens_last_hour($pdo, $email) < 3) {
            $mailed = nl_send_manage_link($pdo, $email, nl_ids_parse((string)$row['ids'], $catalog), $catalog);
        }
    }
    poll_json(['ok' => true, 'mailed' => $mailed]);
}
if ($action === 'sync') {
    $contacts = is_array($body['contacts'] ?? null) ? $body['contacts'] : [];
    $ins = $pdo->prepare('INSERT INTO nl_state (email_hash, ids, status, updated_at) VALUES (?, ?, ?, NOW())
                          ON DUPLICATE KEY UPDATE ids = VALUES(ids), status = VALUES(status), updated_at = NOW()');
    $stamp = (string)$pdo->query('SELECT NOW()')->fetchColumn();
    $n = 0;
    foreach ($contacts as $c) {
        $email = is_array($c) ? nl_email_clean((string)($c['email'] ?? '')) : null;
        if ($email === null) {
            continue;
        }
        $ids = nl_ids_from_input($c['ids'] ?? [], $catalog);
        $ins->execute([nl_email_hash($email), implode(',', $ids), mb_substr((string)($c['status'] ?? ''), 0, 16)]);
        $n++;
    }
    $removed = 0;
    if (!empty($body['full']) && $n > 0) {
        // Contacts deleted in Reach: drop rows this full sync did not touch (older than the sync start).
        $st = $pdo->prepare('DELETE FROM nl_state WHERE updated_at < ?');
        $st->execute([$stamp]);
        $removed = $st->rowCount();
    }
    poll_json(['ok' => true, 'synced' => $n, 'removed' => $removed]);
}
if ($action === 'set_live') {
    $v = !empty($body['value']) && (string)$body['value'] !== '0' ? '1' : '0';
    nl_meta_set($pdo, 'live', $v);
    poll_json(['ok' => true, 'live' => $v === '1']);
}
if ($action === 'mail_log') {
    $limit = max(1, min(50, (int)($body['limit'] ?? 10)));
    $rows = $pdo->query("SELECT id, email, subject, body, sent, note, created_at FROM nl_mail_log ORDER BY id DESC LIMIT {$limit}")->fetchAll();
    poll_json(['ok' => true, 'mail' => $rows]);
}
if ($action === 'purge_test') {
    $where = "email LIKE '%.test' OR email LIKE '%.invalid' OR email LIKE '%.example' OR email LIKE '%.localhost'"
        . " OR email LIKE '%@example.com' OR email LIKE '%@example.org' OR email LIKE '%@example.net'";
    $n = 0;
    foreach (['nl_queue', 'nl_tokens', 'nl_mail_log'] as $t) {
        $n += (int)$pdo->exec("DELETE FROM {$t} WHERE {$where}");
    }
    foreach ((array)($body['state_emails'] ?? []) as $e) {
        $e = nl_email_clean((string)$e);
        if ($e !== null && nl_is_test_email($e)) {
            $st = $pdo->prepare('DELETE FROM nl_state WHERE email_hash = ?');
            $st->execute([nl_email_hash($e)]);
            $n += $st->rowCount();
        }
    }
    poll_json(['ok' => true, 'deleted' => $n]);
}
poll_json(['ok' => false, 'error' => 'Unknown action'], 400);
