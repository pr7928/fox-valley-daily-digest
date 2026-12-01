<?php
/**
 * Token-protected admin endpoint for breaking-news push. POST only, token in header X-Push-Token (or field k).
 * The token is stored only as a hash below (same token as api/breaking-cron.php).
 *   status                 counts, today's sends, last log rows (no addresses)
 *   keyinfo                public VAPID key and whether a private key is stored
 *   setkey   private_pem   store the VAPID private key, ONCE (refuses to overwrite)
 *   test     endpoint      send a test push ONLY to that one subscription (marks it as a test subscriber)
 *   marktest endpoint      keep a subscription out of real sends
 *   delete   endpoint      delete one subscription
 *   purge_test             delete every test subscription
 *   dispatch [dry=1]       run the new-item check now (same code the cron runs)
 *   dispatch items=[...]   test mode: judge/send inline items (ids forced to e2e-*) to test subscriptions ONLY; optional now=ISO
 *   purge_e2e_log          delete the e2e-* rows from the dedupe log
 */
declare(strict_types=1);
require_once __DIR__ . '/push-lib.php';

header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit;
}
$tok = (string)($_SERVER['HTTP_X_PUSH_TOKEN'] ?? ($_POST['k'] ?? ''));
if (!hash_equals('5336238b8f77e8daaf87060f0e07880dbe0402f8a8ed4e3ea85481b8c2d43396', hash('sha256', $tok))) {
    http_response_code(404);
    exit;
}
$in = $_POST;
if (stripos((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') !== false) {
    $j = json_decode((string)file_get_contents('php://input', false, null, 0, 20000), true);
    $in = is_array($j) ? $j : [];
}
$out = static function (array $a, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($a, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
};
try {
    $pdo = push_db();
    $action = (string)($in['action'] ?? '');
    $hashOf = static function () use ($in): string {
        $e = (string)($in['endpoint'] ?? '');
        return $e !== '' ? hash('sha256', $e) : (preg_match('/^[a-f0-9]{64}$/', (string)($in['endpoint_hash'] ?? '')) ? (string)$in['endpoint_hash'] : '');
    };
    switch ($action) {
        case 'status':
            $row = $pdo->query('SELECT COUNT(*) AS total, SUM(is_test = 0) AS real_subs, SUM(is_test = 1) AS test_subs FROM push_subs')->fetch();
            $log = $pdo->query('SELECT item_id, status, life_safety, recipients, delivered, removed, note, sent_at FROM push_log ORDER BY id DESC LIMIT 10')->fetchAll();
            $out(['ok' => true, 'subs' => $row, 'today' => push_counts_today($pdo), 'quiet_now' => push_in_quiet_hours(),
                  'has_key' => push_meta_get($pdo, 'vapid_private') !== '', 'log' => $log]);
        case 'keyinfo':
            $out(['ok' => true, 'publicKey' => push_vapid_public($pdo), 'has_private' => push_meta_get($pdo, 'vapid_private') !== '']);
        case 'setkey':
            if (push_meta_get($pdo, 'vapid_private') !== '') {
                $out(['ok' => false, 'error' => 'A key is already stored. Refusing to overwrite.'], 409);
            }
            $pem = (string)($in['private_pem'] ?? '');
            $key = openssl_pkey_get_private($pem);
            $d = $key ? openssl_pkey_get_details($key) : null;
            if (!$d || ($d['type'] ?? null) !== OPENSSL_KEYTYPE_EC || (($d['ec']['curve_name'] ?? '') !== 'prime256v1')) {
                $out(['ok' => false, 'error' => 'Not a P-256 private key.'], 400);
            }
            $pub = push_b64u(push_ec_raw_public($key));
            if (isset($in['public_key']) && (string)$in['public_key'] !== $pub) {
                $out(['ok' => false, 'error' => 'Public key does not match.'], 400);
            }
            push_meta_set($pdo, 'vapid_private', $pem);
            push_meta_set($pdo, 'vapid_public', $pub);
            $out(['ok' => true, 'publicKey' => $pub]);
        case 'marktest':
            $h = $hashOf();
            $st = $pdo->prepare('UPDATE push_subs SET is_test = 1 WHERE endpoint_hash = ?');
            $st->execute([$h]);
            $out(['ok' => true, 'marked' => $st->rowCount()]);
        case 'delete':
            $st = $pdo->prepare('DELETE FROM push_subs WHERE endpoint_hash = ?');
            $st->execute([$hashOf()]);
            $out(['ok' => true, 'deleted' => $st->rowCount()]);
        case 'purge_test':
            $n = $pdo->exec('DELETE FROM push_subs WHERE is_test = 1');
            $out(['ok' => true, 'deleted' => $n]);
        case 'test':
            $h = $hashOf();
            $st = $pdo->prepare('SELECT id, endpoint, p256dh, auth FROM push_subs WHERE endpoint_hash = ?');
            $st->execute([$h]);
            $sub = $st->fetch();
            if (!$sub) {
                $out(['ok' => false, 'error' => 'No such subscription.'], 404);
            }
            $pdo->prepare('UPDATE push_subs SET is_test = 1 WHERE id = ?')->execute([$sub['id']]);
            $payload = [
                'title' => (string)($in['title'] ?? 'Test Alert'),
                'body' => (string)($in['body'] ?? 'This is a test of Fox Valley Daily Digest alerts. Only this device got it.'),
                'url' => (string)($in['url'] ?? 'https://foxvalleydailydigest.com/'),
                'tag' => 'fvdd-test', 'ts' => time() * 1000,
            ];
            $res = push_send_many([$sub], $payload, push_meta_get($pdo, 'vapid_private'), push_vapid_public($pdo), ['urgency' => 'normal', 'ttl' => 300]);
            $code = (int)($res[(int)$sub['id']] ?? 0);
            if ($code === 404 || $code === 410) {
                $pdo->prepare('DELETE FROM push_subs WHERE id = ?')->execute([$sub['id']]);
            }
            $out(['ok' => $code >= 200 && $code < 300, 'http' => $code]);
        case 'dispatch':
            // Normal: check data/breaking.json (what the cron does). With "items": admin test mode, see push_dispatch().
            $inline = isset($in['items']) && is_array($in['items']) ? $in['items'] : null;
            $out(['ok' => true, 'result' => push_dispatch(null, !empty($in['dry']), $inline, isset($in['now']) ? (int)strtotime((string)$in['now']) : null)]);
        case 'purge_e2e_log':
            $n = $pdo->exec("DELETE FROM push_log WHERE item_id LIKE 'e2e-%'");
            $out(['ok' => true, 'deleted' => $n]);
        default:
            $out(['ok' => false, 'error' => 'Unknown action.'], 400);
    }
} catch (Throwable $e) {
    error_log('push admin: ' . $e->getMessage());
    $out(['ok' => false, 'error' => 'Server error: ' . get_class($e)], 500);
}
