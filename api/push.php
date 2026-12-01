<?php
/**
 * Public breaking-news push endpoint.
 * GET                     {publicKey, towns}  (public VAPID key for pushManager.subscribe)
 * POST JSON {action: subscribe|update|unsubscribe|status, subscription:{endpoint, keys:{p256dh, auth}}, towns:[...]}
 * Stores only the browser's push address, its two public keys, and the towns the reader picked.
 * No name, email or login. Rate limited. Same-site requests only.
 */
declare(strict_types=1);
require_once __DIR__ . '/push-lib.php';

function push_fail(string $msg, int $code = 400): void {
    poll_json(['ok' => false, 'error' => $msg], $code);
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
try {
    $pdo = push_db();
} catch (Throwable $e) {
    error_log('push db: ' . $e->getMessage());
    push_fail('Alerts are unavailable right now.', 503);
}

if ($method === 'GET') {
    $pub = push_vapid_public($pdo);
    if ($pub === '') {
        poll_json(['ok' => false, 'error' => 'Alerts are not switched on yet.']);
    }
    poll_json(['ok' => true, 'publicKey' => $pub, 'towns' => PUSH_TOWNS]);
}
if ($method !== 'POST') {
    push_fail('Method not allowed.', 405);
}
if (!poll_origin_ok() || (string)($_SERVER['HTTP_ORIGIN'] ?? '') === '' && (string)($_SERVER['HTTP_REFERER'] ?? '') === '') {
    push_fail('Invalid request.', 403);
}
$ct = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
if (strpos($ct, 'application/json') === false) {
    push_fail('Invalid request.', 415);
}
$raw = file_get_contents('php://input', false, null, 0, 6001);
if ($raw === false || strlen($raw) > 6000) {
    push_fail('Request too large.', 413);
}
$in = json_decode($raw, true);
if (!is_array($in)) {
    push_fail('Invalid request.');
}

try {
    $ipHash = poll_hmac(poll_client_ip(), 'push');
    if (!poll_rate_limit($pdo, $ipHash, 20, 3600)) {
        push_fail('Too many requests. Please try again in a little while.', 429);
    }
    $action = (string)($in['action'] ?? '');
    $sub = is_array($in['subscription'] ?? null) ? $in['subscription'] : [];
    $endpoint = (string)($sub['endpoint'] ?? ($in['endpoint'] ?? ''));
    if (!push_endpoint_ok($endpoint)) {
        push_fail('That browser is not supported.');
    }
    $hash = hash('sha256', $endpoint);

    if ($action === 'unsubscribe') {
        $pdo->prepare('DELETE FROM push_subs WHERE endpoint_hash = ?')->execute([$hash]);
        poll_json(['ok' => true, 'subscribed' => false]);
    }
    if ($action === 'status') {
        $st = $pdo->prepare('SELECT towns FROM push_subs WHERE endpoint_hash = ?');
        $st->execute([$hash]);
        $towns = $st->fetchColumn();
        poll_json(['ok' => true, 'subscribed' => $towns !== false, 'towns' => $towns === false ? [] : explode(',', (string)$towns)]);
    }
    if ($action === 'update') {
        $towns = push_towns_clean($in['towns'] ?? null);
        $st = $pdo->prepare('UPDATE push_subs SET towns = ? WHERE endpoint_hash = ?');
        $st->execute([$towns, $hash]);
        $has = $pdo->prepare('SELECT 1 FROM push_subs WHERE endpoint_hash = ?');
        $has->execute([$hash]);
        poll_json(['ok' => true, 'subscribed' => (bool)$has->fetchColumn(), 'towns' => explode(',', $towns)]);
    }
    if ($action !== 'subscribe') {
        push_fail('Invalid request.');
    }
    $keys = is_array($sub['keys'] ?? null) ? $sub['keys'] : [];
    $p256 = (string)($keys['p256dh'] ?? '');
    $auth = (string)($keys['auth'] ?? '');
    $pubRaw = push_unb64u($p256);
    if (!preg_match('/^[A-Za-z0-9_-]+$/', $p256) || strlen($pubRaw) !== 65 || $pubRaw[0] !== "\x04"
        || !preg_match('/^[A-Za-z0-9_-]+$/', $auth) || strlen(push_unb64u($auth)) !== 16
        || !openssl_pkey_get_public(push_pub_pem($pubRaw))) {
        push_fail('That subscription looks invalid.');
    }
    $exists = $pdo->prepare('SELECT 1 FROM push_subs WHERE endpoint_hash = ?');
    $exists->execute([$hash]);
    $towns = push_towns_clean($in['towns'] ?? null);
    $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    $fam = stripos($ua, 'firefox') !== false ? 'firefox' : (stripos($ua, 'edg') !== false ? 'edge'
        : (stripos($ua, 'chrome') !== false || stripos($ua, 'crios') !== false ? 'chrome' : (stripos($ua, 'safari') !== false ? 'safari' : 'other')));
    if (!$exists->fetchColumn()) {
        $total = (int)$pdo->query('SELECT COUNT(*) FROM push_subs')->fetchColumn();
        if ($total >= PUSH_MAX_SUBS) {
            push_fail('Alerts are full right now. Please try again later.', 503);
        }
        $per = $pdo->prepare('SELECT COUNT(*) FROM push_subs WHERE ip_hash = ? AND created_at >= (NOW() - INTERVAL 1 DAY)');
        $per->execute([$ipHash]);
        if ((int)$per->fetchColumn() >= 10) {
            push_fail('Too many sign-ups from this connection today.', 429);
        }
    }
    $pdo->prepare('INSERT INTO push_subs (endpoint_hash, endpoint, p256dh, auth, towns, ua_family, ip_hash)
        VALUES (?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE endpoint = VALUES(endpoint), p256dh = VALUES(p256dh), auth = VALUES(auth),
            towns = VALUES(towns), fail_count = 0')
        ->execute([$hash, $endpoint, $p256, $auth, $towns, $fam, $ipHash]);
    poll_json(['ok' => true, 'subscribed' => true, 'towns' => explode(',', $towns)]);
} catch (Throwable $e) {
    error_log('push api: ' . $e->getMessage());
    push_fail('Something went wrong. Please try again.', 500);
}
