<?php
/**
 * Breaking-news web push (standard Web Push + VAPID, RFC 8030 / 8291 / 8292). No outside push service.
 *
 * - Subscriptions live in MySQL (push_subs). The VAPID private key lives only in MySQL (push_meta), which sits
 *   behind the database login that is stored outside the web root. It is never written to a public file.
 * - push_dispatch() is called by api/breaking-cron.php (Hostinger cron, every 10 minutes) and by
 *   api/push-admin.php?action=dispatch. It reads data/breaking.json (written by the box poller or by the cron),
 *   sends ONE push per new item, and records every decision in push_log (the dedupe log).
 * - Caps: 3 a day, at least 30 minutes apart. Quiet hours (10 PM to 6 AM Central) hold non-life-safety items.
 *   Life-safety items (tornado, flash flood and similar) skip quiet hours and the spacing rule.
 * Pure PHP on openssl; no composer packages needed.
 */
declare(strict_types=1);

require_once __DIR__ . '/poll-lib.php';

const PUSH_SUBJECT = 'mailto:feedback@foxvalleydailydigest.com';
const PUSH_DAILY_CAP = 3;          // pushes per Central calendar day
const PUSH_LIFE_EXTRA = 2;         // extra pushes held in reserve for life-safety warnings only
const PUSH_MIN_GAP = 1800;         // seconds between pushes (non-life-safety)
const PUSH_QUIET_START = 22;       // 10 PM Central
const PUSH_QUIET_END = 6;          // 6 AM Central
const PUSH_STALE_AFTER = 7200;     // an item first seen more than 2 hours after it was posted is never pushed
const PUSH_KEY_WINDOW = 43200;     // the same story key is not pushed again within 12 hours
const PUSH_TTL = 3600;             // push service keeps an undelivered message for 1 hour
const PUSH_MAX_SUBS = 50000;
const PUSH_TOWNS = ['batavia' => 'Batavia', 'geneva' => 'Geneva', 'st-charles' => 'St. Charles'];
const PUSH_HOSTS = [               // endpoints must belong to a real browser push service (blocks SSRF)
    'fcm.googleapis.com', 'updates.push.services.mozilla.com', 'updates-autopush.stage.mozaws.net',
    'web.push.apple.com', 'push.apple.com', 'notify.windows.com', 'push.services.mozilla.com',
];
const PUSH_BLOCKED = '/tri-?cities\s*central|tricitiescentral/i';

// ------------------------------------------------------------------ small helpers
function push_b64u(string $bin): string {
    return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
}

function push_unb64u(string $s): string {
    $s = strtr($s, '-_', '+/');
    $pad = strlen($s) % 4;
    if ($pad) {
        $s .= str_repeat('=', 4 - $pad);
    }
    $out = base64_decode($s, true);
    return $out === false ? '' : $out;
}

function push_tz(): DateTimeZone {
    static $tz = null;
    return $tz ??= new DateTimeZone('America/Chicago');
}

function push_endpoint_ok(string $endpoint): bool {
    if (strlen($endpoint) > 700 || !preg_match('#^https://#i', $endpoint)) {
        return false;
    }
    $p = parse_url($endpoint);
    if (!is_array($p) || empty($p['host']) || isset($p['user']) || isset($p['port']) && (int)$p['port'] !== 443) {
        return false;
    }
    $host = strtolower((string)$p['host']);
    $path = (string)($p['path'] ?? '');
    if (preg_match('/^[a-z0-9-]+\.google\.com$/', $host) && (strpos($path, '/fcm/send/') === 0 || strpos($path, '/wp/') === 0)) {
        return true; // Chrome's push service on rotating hosts such as jmt17.google.com
    }
    foreach (PUSH_HOSTS as $h) {
        if ($host === $h || str_ends_with($host, '.' . $h)) {
            return true;
        }
    }
    return false;
}

function push_towns_clean($towns): string {
    $out = [];
    if (is_array($towns)) {
        foreach ($towns as $t) {
            $t = strtolower(trim((string)$t));
            if (isset(PUSH_TOWNS[$t])) {
                $out[$t] = true;
            }
        }
    }
    if (!$out) {
        $out = array_fill_keys(array_keys(PUSH_TOWNS), true); // default: all three towns
    }
    $keys = array_keys($out);
    sort($keys);
    return implode(',', $keys);
}

// ------------------------------------------------------------------ database
function push_db(): PDO {
    static $ready = null;
    $pdo = poll_db();
    if ($ready === null) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS push_meta (
            k VARCHAR(40) NOT NULL PRIMARY KEY,
            v TEXT NOT NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS push_subs (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            endpoint_hash CHAR(64) NOT NULL,
            endpoint TEXT NOT NULL,
            p256dh VARCHAR(128) NOT NULL,
            auth VARCHAR(64) NOT NULL,
            towns VARCHAR(40) NOT NULL DEFAULT 'batavia,geneva,st-charles',
            ua_family VARCHAR(24) NOT NULL DEFAULT '',
            ip_hash CHAR(64) NOT NULL,
            is_test TINYINT(1) NOT NULL DEFAULT 0,
            fail_count TINYINT UNSIGNED NOT NULL DEFAULT 0,
            last_ok_at DATETIME NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_push_endpoint (endpoint_hash),
            KEY idx_push_test (is_test)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS push_log (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            item_id VARCHAR(80) NOT NULL,
            item_key VARCHAR(160) NOT NULL DEFAULT '',
            headline VARCHAR(240) NOT NULL DEFAULT '',
            status VARCHAR(24) NOT NULL,
            life_safety TINYINT(1) NOT NULL DEFAULT 0,
            recipients INT UNSIGNED NOT NULL DEFAULT 0,
            delivered INT UNSIGNED NOT NULL DEFAULT 0,
            removed INT UNSIGNED NOT NULL DEFAULT 0,
            note VARCHAR(160) NOT NULL DEFAULT '',
            sent_at INT UNSIGNED NOT NULL,
            UNIQUE KEY uniq_push_item (item_id),
            KEY idx_push_key (item_key, sent_at),
            KEY idx_push_sent (status, sent_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $ready = true;
    }
    return $pdo;
}

function push_meta_get(PDO $pdo, string $k): string {
    $st = $pdo->prepare('SELECT v FROM push_meta WHERE k = ?');
    $st->execute([$k]);
    $v = $st->fetchColumn();
    return $v === false ? '' : (string)$v;
}

function push_meta_set(PDO $pdo, string $k, string $v): void {
    $pdo->prepare('INSERT INTO push_meta (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v), updated_at = NOW()')
        ->execute([$k, $v]);
}

function push_vapid_public(PDO $pdo): string {
    return push_meta_get($pdo, 'vapid_public');
}

// ------------------------------------------------------------------ Web Push crypto
/** Raw 65-byte uncompressed P-256 public key to a PEM that openssl can load. */
function push_pub_pem(string $raw): string {
    $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $raw;
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
}

function push_ec_raw_public($key): string {
    $d = openssl_pkey_get_details($key);
    if (!$d || empty($d['ec']['x']) || empty($d['ec']['y'])) {
        throw new RuntimeException('bad ec key');
    }
    return "\x04" . str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT);
}

/** Generate a VAPID key pair. Returns [private PEM, public key as base64url]. */
function push_make_vapid(): array {
    $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    if (!$key) {
        throw new RuntimeException('could not create key');
    }
    openssl_pkey_export($key, $pem);
    return [$pem, push_b64u(push_ec_raw_public($key))];
}

function push_der_to_raw(string $der): string {
    // ECDSA DER SEQUENCE { INTEGER r, INTEGER s } to fixed 64 bytes (JWS ES256).
    $o = 2;
    if (ord($der[1]) & 0x80) {
        $o += ord($der[1]) & 0x7f;
    }
    $out = '';
    for ($i = 0; $i < 2; $i++) {
        $len = ord($der[$o + 1]);
        $int = substr($der, $o + 2, $len);
        $o += 2 + $len;
        $int = ltrim($int, "\0");
        $out .= str_pad($int, 32, "\0", STR_PAD_LEFT);
    }
    return $out;
}

function push_vapid_header(string $endpoint, string $privatePem, string $publicB64u): string {
    $p = parse_url($endpoint);
    $aud = $p['scheme'] . '://' . $p['host'];
    $head = push_b64u((string)json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
    $claims = push_b64u((string)json_encode(['aud' => $aud, 'exp' => time() + 12 * 3600, 'sub' => PUSH_SUBJECT], JSON_UNESCAPED_SLASHES));
    $key = openssl_pkey_get_private($privatePem);
    if (!$key || !openssl_sign($head . '.' . $claims, $der, $key, OPENSSL_ALGO_SHA256)) {
        throw new RuntimeException('vapid signing failed');
    }
    return 'vapid t=' . $head . '.' . $claims . '.' . push_b64u(push_der_to_raw($der)) . ', k=' . $publicB64u;
}

/** RFC 8291 aes128gcm payload encryption for one subscription. */
function push_encrypt(string $payload, string $uaPublicB64u, string $authB64u): string {
    $uaPub = push_unb64u($uaPublicB64u);
    $auth = push_unb64u($authB64u);
    if (strlen($uaPub) !== 65 || $uaPub[0] !== "\x04" || strlen($auth) !== 16) {
        throw new InvalidArgumentException('bad subscription keys');
    }
    $eph = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    $asPub = push_ec_raw_public($eph);
    $peer = openssl_pkey_get_public(push_pub_pem($uaPub));
    if (!$peer) {
        throw new InvalidArgumentException('bad subscription public key');
    }
    $secret = openssl_pkey_derive($peer, $eph, 32);
    if ($secret === false) {
        throw new RuntimeException('ecdh failed');
    }
    $salt = random_bytes(16);
    $ikm = hash_hkdf('sha256', $secret, 32, "WebPush: info\0" . $uaPub . $asPub, $auth);
    $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
    $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
    $tag = '';
    $cipher = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
    if ($cipher === false) {
        throw new RuntimeException('encrypt failed');
    }
    return $salt . pack('N', 4096) . chr(65) . $asPub . $cipher . $tag;
}

/**
 * Send one payload to many subscriptions in parallel.
 * @param array $subs rows with id, endpoint, p256dh, auth
 * @return array id => HTTP status code (0 = network error, -1 = bad keys)
 */
function push_send_many(array $subs, array $payload, string $privatePem, string $publicB64u, array $opt = []): array {
    $json = (string)json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $urgency = $opt['urgency'] ?? 'high';
    $topic = isset($opt['topic']) ? substr(preg_replace('/[^A-Za-z0-9_-]/', '', (string)$opt['topic']) ?? '', 0, 32) : '';
    $result = [];
    foreach (array_chunk($subs, 25) as $chunk) {
        $mh = curl_multi_init();
        $handles = [];
        foreach ($chunk as $s) {
            try {
                $body = push_encrypt($json, (string)$s['p256dh'], (string)$s['auth']);
                $headers = [
                    'Authorization: ' . push_vapid_header((string)$s['endpoint'], $privatePem, $publicB64u),
                    'Content-Encoding: aes128gcm', 'Content-Type: application/octet-stream',
                    'TTL: ' . (int)($opt['ttl'] ?? PUSH_TTL), 'Urgency: ' . $urgency,
                ];
                if ($topic !== '') {
                    $headers[] = 'Topic: ' . $topic;
                }
            } catch (Throwable $e) {
                $result[(int)$s['id']] = -1;
                continue;
            }
            $ch = curl_init((string)$s['endpoint']);
            curl_setopt_array($ch, [
                CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers,
                CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            ]);
            curl_multi_add_handle($mh, $ch);
            $handles[(int)$s['id']] = $ch;
        }
        $running = 0;
        do {
            curl_multi_exec($mh, $running);
            if ($running) {
                curl_multi_select($mh, 1.0);
            }
        } while ($running > 0);
        foreach ($handles as $id => $ch) {
            $result[$id] = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);
    }
    return $result;
}

/** Apply send results: 404/410 delete the subscription, other failures count up and prune after 5 in a row. */
function push_apply_results(PDO $pdo, array $results): array {
    $ok = 0;
    $gone = 0;
    foreach ($results as $id => $code) {
        if ($code >= 200 && $code < 300) {
            $ok++;
            $pdo->prepare('UPDATE push_subs SET fail_count = 0, last_ok_at = NOW() WHERE id = ?')->execute([$id]);
        } elseif ($code === 404 || $code === 410 || $code === -1) {
            $gone++;
            $pdo->prepare('DELETE FROM push_subs WHERE id = ?')->execute([$id]);
        } else {
            $pdo->prepare('UPDATE push_subs SET fail_count = fail_count + 1 WHERE id = ?')->execute([$id]);
            $pdo->exec('DELETE FROM push_subs WHERE fail_count >= 5');
        }
    }
    return ['ok' => $ok, 'removed' => $gone];
}

// ------------------------------------------------------------------ dispatch (one push per NEW breaking item)
function push_life_safety(array $it): bool {
    $kind = (string)($it['kind'] ?? '');
    $prio = (int)($it['prio'] ?? 0);
    $key = (string)($it['key'] ?? '');
    return in_array($kind, ['weather', 'safety', 'fire'], true) && ($prio >= 80 || strpos($key, 'nws:') === 0);
}

function push_in_quiet_hours(?DateTimeImmutable $now = null): bool {
    $h = (int)($now ?? new DateTimeImmutable('now', push_tz()))->format('G');
    return $h >= PUSH_QUIET_START || $h < PUSH_QUIET_END;
}

function push_item_towns(array $it): array {
    $city = strtolower(trim((string)($it['city'] ?? '')));
    foreach (PUSH_TOWNS as $slug => $name) {
        if ($city === strtolower($name)) {
            return [$slug];
        }
    }
    return array_keys(PUSH_TOWNS); // "Fox Valley" or anything else: all towns
}

function push_clip(string $s, int $n): string {
    $s = trim((string)preg_replace('/\s+/u', ' ', strip_tags($s)));
    return mb_strlen($s) <= $n ? $s : rtrim(mb_substr($s, 0, $n - 1), " ,;:.") . '…';
}

function push_payload_for(array $it): array {
    $url = (string)($it['url'] ?? '');
    if (!preg_match('#^https?://#i', $url)) {
        $url = 'https://foxvalleydailydigest.com/';
    }
    $city = (string)($it['city'] ?? '');
    $title = 'Breaking' . ($city !== '' ? ' · ' . ($city === 'Fox Valley' ? 'Fox Valley' : $city) : '');
    return [
        'title' => $title,
        'body' => push_clip((string)($it['headline'] ?? 'Breaking news'), 120),
        'url' => $url,
        'tag' => 'fvdd-' . substr(sha1((string)($it['id'] ?? $url)), 0, 12),
        'ts' => time() * 1000,
    ];
}

function push_counts_today(PDO $pdo, bool $e2e = false, ?int $nowTs = null): array {
    $start = (new DateTimeImmutable('@' . ($nowTs ?? time())))->setTimezone(push_tz())->setTime(0, 0)->getTimestamp();
    $st = $pdo->prepare("SELECT COUNT(*) AS n, SUM(life_safety) AS ls, MAX(sent_at) AS last_at
        FROM push_log WHERE status = 'sent' AND sent_at >= ? AND item_id " . ($e2e ? '' : 'NOT ') . "LIKE 'e2e-%'");
    $st->execute([$start]);
    $r = $st->fetch() ?: [];
    return ['sent' => (int)($r['n'] ?? 0), 'life' => (int)($r['ls'] ?? 0), 'last_at' => (int)($r['last_at'] ?? 0)];
}

function push_log_row(PDO $pdo, array $it, string $status, bool $life, string $note = '', int $recip = 0): bool {
    $st = $pdo->prepare('INSERT IGNORE INTO push_log (item_id, item_key, headline, status, life_safety, recipients, note, sent_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    $st->execute([
        substr((string)$it['id'], 0, 80), substr((string)($it['key'] ?? ''), 0, 160),
        mb_substr((string)($it['headline'] ?? ''), 0, 240), $status, $life ? 1 : 0, $recip, mb_substr($note, 0, 160), time(),
    ]);
    return $st->rowCount() === 1;
}

/**
 * Look at data/breaking.json and push any item that has never been handled.
 * Returns a one-line summary. Safe to call from several places: it takes a lock and claims each item in push_log
 * before sending, so an item is never pushed twice, even across crashes, refreshes, or expiry.
 */
function push_dispatch(?string $jsonPath = null, bool $dry = false, ?array $inline = null, ?int $nowOverride = null): string {
    // Stability (Dec 29, 2026): was 300 s + ignore_user_abort(true), which let cron runs keep a PHP
    // worker busy long after the cron's curl gave up. Keep pushes bounded.
    @set_time_limit(25);
    $jsonPath ??= dirname(__DIR__) . '/data/breaking.json';
    $lock = @fopen(dirname(__DIR__) . '/data/.push.lock', 'c');
    if ($lock) {
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            return 'push: another dispatch is running';
        }
    }
    $notes = [];
    try {
        $pdo = push_db();
        $pub = push_vapid_public($pdo);
        $pem = push_meta_get($pdo, 'vapid_private');
        if ($pub === '' || $pem === '') {
            return 'push: no VAPID key yet';
        }
        // Inline items are the admin test mode: ids are forced to "e2e-...", they are counted apart from the real log,
        // and they can only ever go to subscriptions marked is_test (never to a real subscriber).
        $e2e = $inline !== null;
        if ($e2e) {
            $items = [];
            foreach ($inline as $row) {
                if (is_array($row) && !empty($row['id'])) {
                    $row['id'] = 'e2e-' . preg_replace('/^e2e-/', '', (string)$row['id']);
                    $items[] = $row;
                }
            }
        } else {
            $raw = @file_get_contents($jsonPath);
            $doc = $raw ? json_decode($raw, true) : null;
            $items = is_array($doc) && isset($doc['items']) && is_array($doc['items']) ? $doc['items'] : [];
        }
        $now = $e2e && $nowOverride ? $nowOverride : time();
        $nowDt = (new DateTimeImmutable('@' . $now))->setTimezone(push_tz());
        $lg = function (array $it, string $status, bool $life, string $note = '', int $recip = 0) use ($pdo, $dry, &$notes): bool {
            if ($dry) {
                $notes[] = $it['id'] . ' -> ' . $status . ($note !== '' ? ' (' . $note . ')' : '');
                return true;
            }
            return push_log_row($pdo, $it, $status, $life, $note, $recip);
        };
        usort($items, fn($a, $b) => ((int)($b['prio'] ?? 0)) <=> ((int)($a['prio'] ?? 0)));
        $sentThisRun = 0;
        foreach ($items as $it) {
            if (!is_array($it) || empty($it['id'])) {
                continue;
            }
            $exp = isset($it['expires']) ? strtotime((string)$it['expires']) : 0;
            if (!$exp || $exp <= $now) {
                continue; // expired items are never pushed late
            }
            $id = (string)$it['id'];
            $seen = $pdo->prepare('SELECT 1 FROM push_log WHERE item_id = ?');
            $seen->execute([$id]);
            if ($seen->fetchColumn()) {
                continue; // already handled: sent, capped, stale... never resend
            }
            $text = ($it['headline'] ?? '') . ' ' . ($it['url'] ?? '') . ' ' . ($it['source'] ?? '');
            if (preg_match('/^(demo|test)\b/i', (string)preg_replace('/^e2e-/', '', $id))
                || preg_match('/^\s*test\b|demo only/i', (string)($it['headline'] ?? ''))
                || preg_match(PUSH_BLOCKED, $text)) {
                $lg($it, 'skipped', false, 'blocked or test item');
                continue;
            }
            $life = push_life_safety($it);
            $key = (string)($it['key'] ?? '');
            if ($key !== '') {
                $dup = $pdo->prepare("SELECT 1 FROM push_log WHERE item_key = ? AND status = 'sent' AND sent_at > ? AND item_id " . ($e2e ? '' : 'NOT ') . "LIKE 'e2e-%'");
                $dup->execute([$key, $now - PUSH_KEY_WINDOW]);
                if ($dup->fetchColumn()) {
                    $lg($it, 'duplicate', $life, 'same story key pushed within 12 hours');
                    continue;
                }
            }
            $posted = isset($it['posted']) ? strtotime((string)$it['posted']) : 0;
            if ($posted && $now - $posted > PUSH_STALE_AFTER) {
                $lg($it, 'stale', $life, 'posted more than 2 hours before it was seen');
                continue;
            }
            if (!$life && push_in_quiet_hours($nowDt)) {
                $notes[] = $id . ' held for quiet hours';
                continue; // not logged: retried every run until 6 AM, or it expires
            }
            $today = push_counts_today($pdo, $e2e, $now);
            $cap = PUSH_DAILY_CAP + ($life ? PUSH_LIFE_EXTRA : 0);
            if ($today['sent'] >= $cap) {
                $lg($it, 'capped', $life, 'daily cap reached');
                $notes[] = $id . ' capped';
                continue;
            }
            if (!$life && ($sentThisRun > 0 || ($today['last_at'] && $now - $today['last_at'] < PUSH_MIN_GAP))) {
                $notes[] = $id . ' waiting for the 30 minute gap';
                continue; // not logged: retried next run if still active
            }
            $towns = push_item_towns($it);
            $subs = $pdo->query('SELECT id, endpoint, p256dh, auth, towns FROM push_subs WHERE is_test = ' . ($e2e ? '1' : '0'))->fetchAll();
            $subs = array_values(array_filter($subs, function ($s) use ($towns) {
                return (bool)array_intersect(explode(',', (string)$s['towns']), $towns);
            }));
            if ($dry) {
                $notes[] = $id . ' WOULD SEND to ' . count($subs) . ($life ? ' (life-safety)' : '');
                $sentThisRun++;
                continue;
            }
            if (!push_log_row($pdo, $it, 'sending', $life, '', count($subs))) {
                continue; // another run claimed it first
            }
            $res = $subs ? push_send_many($subs, push_payload_for($it), $pem, $pub, ['topic' => (string)$id, 'urgency' => 'high']) : [];
            $r = push_apply_results($pdo, $res);
            $pdo->prepare("UPDATE push_log SET status = 'sent', delivered = ?, removed = ?, sent_at = ? WHERE item_id = ?")
                ->execute([$r['ok'], $r['removed'], time(), $id]);
            $notes[] = $id . ' sent ok=' . $r['ok'] . ' removed=' . $r['removed'] . ' of ' . count($subs);
            $sentThisRun++;
        }
    } catch (Throwable $e) {
        error_log('push_dispatch: ' . $e->getMessage());
        return 'push: error ' . get_class($e);
    } finally {
        if ($lock) {
            flock($lock, LOCK_UN);
        }
    }
    return 'push: ' . ($notes ? implode('; ', $notes) : 'nothing new');
}
