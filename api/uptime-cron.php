<?php
declare(strict_types=1);
/**
 * Fox Valley Daily Digest — Server-side 5-minute Uptime Monitor & Self-Heal Guard
 *
 * Runs every 5 minutes via Hostinger cron (0 AI usage while healthy).
 * - Auth: CLI-only OR HTTPS with ?k=<cron_token> verified via hash_equals().
 *   Unauthenticated HTTP requests always receive HTTP 403 Forbidden.
 * - Checks all 12 core URLs over HTTPS with cache-busting query + no-cache headers.
 *   Catches non-200 (403/404/5xx), 0-byte / truncated HTTP 200, missing content
 *   markers, and invalid JSON.
 *   /data/contractors.json (generated on the server by PHP/MySQL) must be a JSON
 *   object with an "items" list; it is monitored only, never restored.
 * - Maintains protected last-good copies of index.html, js/ts-rotator.js and
 *   contractors/index.html in api/.uptime-guard/last-good/ (blocked over HTTP via .htaccess).
 * - On missing/corrupt/0-byte index.html, js/ts-rotator.js or contractors/index.html, atomically
 *   restores from last-good (temp file + chmod 0644 + rename()) and re-probes.
 * - Tracks consecutive failures in api/.uptime-guard/state.json. If any URL
 *   fails 2 consecutive runs OR self-heal ran, POSTs a signed JSON alert to the
 *   Cursor automation webhook with X-FVDD-Signature: t=<unix>,v1=<hmac_sha256>.
 */

const GUARD_DIR = __DIR__ . '/.uptime-guard';
const CONFIG_FILE = GUARD_DIR . '/config.json';
const STATE_FILE = GUARD_DIR . '/state.json';
const LAST_GOOD_DIR = GUARD_DIR . '/last-good';
const BASE_URL = 'https://foxvalleydailydigest.com';
const USER_AGENT = 'Mozilla/5.0 (compatible; FVDD-UptimeGuard/1.0; +https://foxvalleydailydigest.com)';

function load_guard_config(): array {
    if (!is_file(CONFIG_FILE)) {
        return [];
    }
    $raw = @file_get_contents(CONFIG_FILE);
    if ($raw === false) {
        return [];
    }
    $cfg = json_decode($raw, true);
    return is_array($cfg) ? $cfg : [];
}

function sign_fvdd_webhook(string $rawBody, string $secret, ?int $ts = null): string {
    $t = $ts ?? time();
    $sig = hash_hmac('sha256', $t . '.' . $rawBody, $secret);
    return 't=' . $t . ',v1=' . $sig;
}

// Allow CLI self-test without executing live checks
if (PHP_SAPI === 'cli' && in_array('--selftest', $argv ?? [], true)) {
    $sig = sign_fvdd_webhook('{"ok":true}', 'dummy-test-secret', 1700000000);
    $expected = 't=1700000000,v1=' . hash_hmac('sha256', '1700000000.{"ok":true}', 'dummy-test-secret');
    if (!hash_equals($expected, $sig)) {
        fwrite(STDERR, "SELFTEST FAIL: signature mismatch\n");
        exit(1);
    }
    echo "SELFTEST OK: " . $sig . "\n";
    exit(0);
}

$cfg = load_guard_config();
$isCli = (PHP_SAPI === 'cli');
$dryRun = false;

if (!$isCli) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('X-Robots-Tag: noindex, nofollow');

    $expectedToken = (string)($cfg['cron_token'] ?? '');
    $givenToken = (string)($_GET['k'] ?? '');
    if ($expectedToken === '' || $givenToken === '' || !hash_equals($expectedToken, $givenToken)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'forbidden']);
        exit;
    }
    $dryRun = (($_GET['dry_run'] ?? '') === '1');
} else {
    $dryRun = in_array('--dry-run', $argv ?? [], true);
}

// Stability (Dec 29, 2026): hard wall-clock cap and no overlapping runs, so a slow run can never
// tie up the shared PHP worker pool. A second run that finds the lock held exits right away.
@set_time_limit(25);
$UPTIME_DEADLINE = microtime(true) + 20.0;
$uptimeLock = @fopen(GUARD_DIR . '/run.lock', 'c');
if ($uptimeLock && !flock($uptimeLock, LOCK_EX | LOCK_NB)) {
    if (!$isCli) { http_response_code(200); }
    echo json_encode(['ok' => true, 'skipped' => 'previous run still active']) . "\n";
    exit(0);
}

$docroot = dirname(__DIR__);

// Core URL definitions
$checks = [
    [
        'path' => '/',
        'disk' => 'index.html',
        'min_bytes' => 20000,
        'marker' => 'Fox Valley Daily Digest',
        'json' => false,
        'healable' => true,
    ],
    [
        'path' => '/index.html',
        'disk' => 'index.html',
        'min_bytes' => 20000,
        'marker' => 'Fox Valley Daily Digest',
        'json' => false,
        'healable' => true,
    ],
    [
        'path' => '/js/ts-rotator.js',
        'disk' => 'js/ts-rotator.js',
        'min_bytes' => 1000,
        'marker' => 'data-ts-rotator',
        'json' => false,
        'healable' => true,
    ],
    [
        'path' => '/css/ts-rotator.css',
        'disk' => 'css/ts-rotator.css',
        'min_bytes' => 500,
        'marker' => null,
        'json' => false,
        'healable' => false,
    ],
    [
        'path' => '/data/top-stories-rotating.json',
        'disk' => 'data/top-stories-rotating.json',
        'min_bytes' => 500,
        'marker' => null,
        'json' => true,
        'healable' => false,
    ],
    [
        'path' => '/games/',
        'disk' => 'games/index.html',
        'min_bytes' => 1000,
        'marker' => null,
        'json' => false,
        'healable' => false,
    ],
    [
        'path' => '/fun-zone/',
        'disk' => 'fun-zone/index.html',
        'min_bytes' => 1000,
        'marker' => null,
        'json' => false,
        'healable' => false,
    ],
    [
        'path' => '/kids/',
        'disk' => 'kids/index.html',
        'min_bytes' => 1000,
        'marker' => null,
        'json' => false,
        'healable' => false,
    ],
    [
        'path' => '/jukebox/',
        'disk' => 'jukebox/index.html',
        'min_bytes' => 1000,
        'marker' => null,
        'json' => false,
        'healable' => false,
    ],
    [
        'path' => '/sitemap.xml',
        'disk' => 'sitemap.xml',
        'min_bytes' => 1000,
        'marker' => null,
        'json' => false,
        'healable' => false,
    ],
    [
        'path' => '/contractors/',
        'disk' => 'contractors/index.html',
        'min_bytes' => 15000,
        'marker' => 'Local Contractors',
        'json' => false,
        'healable' => true,
    ],
    [
        // Server-generated by PHP/MySQL: monitored only (never restored from a backup).
        'path' => '/data/contractors.json',
        'disk' => 'data/contractors.json',
        'min_bytes' => 2,
        'marker' => null,
        'json' => true,
        'json_items' => true,
        'healable' => false,
    ],
];

function probe_handle(array $spec)
{
    $nonce = time() . mt_rand(100, 999);
    $sep = (strpos($spec['path'], '?') !== false) ? '&' : '?';
    $url = BASE_URL . $spec['path'] . $sep . '_=uptime' . $nonce;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_USERAGENT => USER_AGENT,
        CURLOPT_HTTPHEADER => [
            'Accept-Encoding: identity',
            'Cache-Control: no-cache',
            'Pragma: no-cache',
        ],
    ]);
    return $ch;
}

/** Probe every spec in parallel (curl_multi) with a hard overall budget, so 12 slow URLs cost ~8 s, not 12 x 10 s. */
function probe_many(array $specs, float $budget = 9.0): array {
    global $UPTIME_DEADLINE;
    $end = min(microtime(true) + $budget, $UPTIME_DEADLINE ?? INF);
    $mh = curl_multi_init();
    $handles = [];
    foreach ($specs as $i => $spec) {
        $ch = probe_handle($spec);
        curl_multi_add_handle($mh, $ch);
        $handles[$i] = $ch;
    }
    $running = 0;
    do {
        $st = curl_multi_exec($mh, $running);
        if ($running > 0) {
            curl_multi_select($mh, 0.5);
        }
    } while ($running > 0 && $st === CURLM_OK && microtime(true) < $end);
    $out = [];
    foreach ($specs as $i => $spec) {
        $ch = $handles[$i];
        $body = curl_multi_getcontent($ch);
        $errno = curl_errno($ch);
        $err = curl_error($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($running > 0 && $code === 0 && $errno === 0) {
            $errno = CURLE_OPERATION_TIMEOUTED;
            $err = 'probe budget exceeded';
        }
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
        $out[$spec['path']] = evaluate_probe($spec, $body, $errno, $err, $code);
    }
    curl_multi_close($mh);
    return $out;
}

function probe_url(array $spec): array {
    $r = probe_many([$spec]);
    return $r[$spec['path']];
}

function evaluate_probe(array $spec, $body, int $errno, string $err, int $code): array {
    if ($body === false || $body === null || $errno !== 0) {
        return [
            'ok' => false,
            'http' => $code,
            'bytes' => 0,
            'reason' => 'curl error: ' . $err,
        ];
    }

    $len = strlen($body);
    if ($code !== 200) {
        return ['ok' => false, 'http' => $code, 'bytes' => $len, 'reason' => 'HTTP ' . $code];
    }
    if ($len === 0 || $len < $spec['min_bytes']) {
        return [
            'ok' => false,
            'http' => $code,
            'bytes' => $len,
            'reason' => 'truncated (' . $len . ' B < ' . $spec['min_bytes'] . ' B)',
        ];
    }
    if ($spec['marker'] !== null && strpos($body, $spec['marker']) === false) {
        return [
            'ok' => false,
            'http' => $code,
            'bytes' => $len,
            'reason' => 'missing marker: ' . $spec['marker'],
        ];
    }
    if ($spec['json']) {
        $decoded = json_decode($body, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return [
                'ok' => false,
                'http' => $code,
                'bytes' => $len,
                'reason' => 'invalid JSON: ' . json_last_error_msg(),
            ];
        }
        if (!empty($spec['json_items'])) {
            $isObject = (substr(ltrim($body), 0, 1) === '{');
            if (!$isObject || !is_array($decoded)) {
                return [
                    'ok' => false,
                    'http' => $code,
                    'bytes' => $len,
                    'reason' => 'JSON is not an object',
                ];
            }
            if (!isset($decoded['items']) || !is_array($decoded['items']) || !array_is_list($decoded['items'])) {
                return [
                    'ok' => false,
                    'http' => $code,
                    'bytes' => $len,
                    'reason' => 'JSON missing "items" list',
                ];
            }
        }
    }
    return ['ok' => true, 'http' => $code, 'bytes' => $len, 'reason' => 'ok'];
}

function disk_file_valid(string $filePath, int $minBytes, ?string $marker): bool {
    if (!is_file($filePath)) {
        return false;
    }
    $raw = @file_get_contents($filePath);
    if ($raw === false || strlen($raw) < $minBytes) {
        return false;
    }
    if ($marker !== null && strpos($raw, $marker) === false) {
        return false;
    }
    return true;
}

function atomic_copy_file(string $src, string $dst, int $mode = 0644): bool {
    $data = @file_get_contents($src);
    if ($data === false || strlen($data) === 0) {
        return false;
    }
    $dir = dirname($dst);
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    $tmp = $dir . '/.' . basename($dst) . '.tmp.' . getmypid() . '.' . mt_rand(1000, 9999);
    if (@file_put_contents($tmp, $data, LOCK_EX) === false) {
        @unlink($tmp);
        return false;
    }
    @chmod($tmp, $mode);
    if (!@rename($tmp, $dst)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

function refresh_last_good(string $docroot, string $rel, int $minBytes, ?string $marker): bool {
    $src = $docroot . '/' . $rel;
    if (!disk_file_valid($src, $minBytes, $marker)) {
        return false;
    }
    $dst = LAST_GOOD_DIR . '/' . $rel;
    if (is_file($dst) && @md5_file($src) === @md5_file($dst)) {
        return true;
    }
    return atomic_copy_file($src, $dst, 0600);
}

function restore_from_last_good(string $docroot, string $rel, int $minBytes, ?string $marker): bool {
    $backup = LAST_GOOD_DIR . '/' . $rel;
    if (!disk_file_valid($backup, $minBytes, $marker)) {
        return false;
    }
    $target = $docroot . '/' . $rel;
    return atomic_copy_file($backup, $target, 0644);
}

// 1. Run initial probes
$results = probe_many($checks);

// 2. Maintain last-good backups OR self-heal index.html, js/ts-rotator.js and contractors/index.html
$healTargets = [
    'index.html' => [
        'urls' => ['/', '/index.html'],
        'min_bytes' => 20000,
        'marker' => 'Fox Valley Daily Digest',
    ],
    'js/ts-rotator.js' => [
        'urls' => ['/js/ts-rotator.js'],
        'min_bytes' => 1000,
        'marker' => 'data-ts-rotator',
    ],
    'contractors/index.html' => [
        'urls' => ['/contractors/'],
        'min_bytes' => 15000,
        'marker' => 'Local Contractors',
    ],
];

$selfHealed = [];
$lastGoodStatus = [];

foreach ($healTargets as $rel => $meta) {
    $allOk = true;
    foreach ($meta['urls'] as $u) {
        if (!($results[$u]['ok'] ?? false)) {
            $allOk = false;
            break;
        }
    }
    $diskOk = disk_file_valid($docroot . '/' . $rel, $meta['min_bytes'], $meta['marker']);

    if ($allOk && $diskOk) {
        $lastGoodStatus[$rel] = refresh_last_good($docroot, $rel, $meta['min_bytes'], $meta['marker'])
            ? 'synced'
            : 'sync_failed';
    } else {
        // Attempt immediate atomic restore from last-good
        if (restore_from_last_good($docroot, $rel, $meta['min_bytes'], $meta['marker'])) {
            $selfHealed[] = $rel;
            // Re-probe affected URLs after atomic restore
            foreach ($checks as $spec) {
                if (in_array($spec['path'], $meta['urls'], true)) {
                    $results[$spec['path']] = probe_url($spec);
                }
            }
            $lastGoodStatus[$rel] = 'restored';
        } else {
            $lastGoodStatus[$rel] = 'restore_unavailable';
        }
    }
}

// 3. Load and update consecutive failure state
$state = ['consecutive' => [], 'last_alert_ts' => 0, 'last_alert_sig' => ''];
if (is_file(STATE_FILE)) {
    $rawState = @file_get_contents(STATE_FILE);
    $decoded = $rawState !== false ? json_decode($rawState, true) : null;
    if (is_array($decoded)) {
        $state = array_merge($state, $decoded);
    }
}

$failingNow = [];
$alertUrls = [];
foreach ($results as $path => $r) {
    if ($r['ok']) {
        $state['consecutive'][$path] = 0;
    } else {
        $prev = (int)($state['consecutive'][$path] ?? 0);
        $count = $prev + 1;
        $state['consecutive'][$path] = $count;
        $failingNow[$path] = $r;
        if ($count >= 2) {
            $alertUrls[$path] = array_merge($r, ['consecutive_failures' => $count]);
        }
    }
}

// 4. Fire signed webhook if any URL failed twice in a row OR self-heal restored a file
$webhookSent = false;
$webhookHttp = null;
$now = time();
$recovered = (count($failingNow) === 0);

$shouldAlert = (count($alertUrls) > 0 || count($selfHealed) > 0);
if ($shouldAlert && !$dryRun) {
    $alertSig = md5(json_encode([array_keys($alertUrls), $selfHealed, $recovered]));
    $lastTs = (int)($state['last_alert_ts'] ?? 0);
    $lastSig = (string)($state['last_alert_sig'] ?? '');
    $withinCooldown = ($lastSig === $alertSig && ($now - $lastTs) < 900 && count($selfHealed) === 0);

    $webhookUrl = (string)($cfg['webhook_url'] ?? '');
    $webhookSecret = (string)($cfg['webhook_secret'] ?? '');

    if (!$withinCooldown && $webhookUrl !== '' && $webhookSecret !== '') {
        $dtUtc = gmdate('Y-m-d\TH:i:s\Z', $now);
        $tz = new DateTimeZone('America/Chicago');
        $dtCt = (new DateTimeImmutable('@' . $now))->setTimezone($tz)->format('Y-m-d H:i:s T');

        $payload = [
            'site' => 'foxvalleydailydigest.com',
            'timestamp_utc' => $dtUtc,
            'timestamp_ct' => $dtCt,
            'failing_urls' => $alertUrls,
            'self_healed' => $selfHealed,
            'recovered' => $recovered,
            'results' => $results,
        ];
        $rawBody = json_encode($payload, JSON_UNESCAPED_SLASHES);
        $sigHeader = sign_fvdd_webhook($rawBody, $webhookSecret, $now);

        $ch = curl_init($webhookUrl);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $rawBody,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'X-FVDD-Signature: ' . $sigHeader,
                'User-Agent: ' . USER_AGENT,
            ],
        ]);
        curl_exec($ch);
        $webhookHttp = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $webhookSent = ($webhookHttp >= 200 && $webhookHttp < 300);
        if ($webhookSent) {
            $state['last_alert_ts'] = $now;
            $state['last_alert_sig'] = $alertSig;
        }
    }
}

$state['last_run_utc'] = gmdate('Y-m-d\TH:i:s\Z', $now);
$state['last_ok_count'] = count($checks) - count($failingNow);
$state['last_total_count'] = count($checks);

$tmpState = STATE_FILE . '.tmp.' . getmypid();
if (@file_put_contents($tmpState, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX) !== false) {
    @chmod($tmpState, 0600);
    @rename($tmpState, STATE_FILE);
}

$summary = [
    'ok' => $recovered,
    'dry_run' => $dryRun,
    'checked' => count($checks),
    'passed' => count($checks) - count($failingNow),
    'failing' => array_keys($failingNow),
    'results' => array_map(
        static fn(array $r): string => ($r['ok'] ? 'ok' : 'FAIL') . ' HTTP ' . $r['http'] . ' ' . $r['bytes'] . ' B'
            . ($r['ok'] ? '' : ' (' . $r['reason'] . ')'),
        $results
    ),
    'self_healed' => $selfHealed,
    'last_good' => $lastGoodStatus,
    'webhook_sent' => $webhookSent,
    'webhook_http' => $webhookHttp,
    'timestamp_utc' => $state['last_run_utc'],
];
echo json_encode($summary, JSON_UNESCAPED_SLASHES) . "\n";
