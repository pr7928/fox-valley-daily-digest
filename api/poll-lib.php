<?php
/**
 * Shared helpers for the Fox Valley Daily Digest poll API.
 * Credentials are loaded from a config file outside public_html.
 */
declare(strict_types=1);

const POLL_TZ = 'America/Chicago';
const QUEUE_REL = '/data/polls-queue.yaml';

function poll_config_paths(): array {
    $doc = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    $paths = [];
    if ($doc !== '') {
        $paths[] = dirname($doc) . '/polls-config.php';
        $paths[] = dirname($doc) . '/private/polls-config.php';
    }
    // Local fallback used only on the build box, never deployed.
    $paths[] = '/home/box/.polls-secrets/polls-config.php';
    return $paths;
}

function poll_config(): array {
    static $cfg = null;
    if ($cfg !== null) {
        return $cfg;
    }
    foreach (poll_config_paths() as $path) {
        if (is_readable($path)) {
            $loaded = require $path;
            if (is_array($loaded)) {
                $cfg = $loaded;
                return $cfg;
            }
        }
    }
    return [];
}

function poll_db(): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $cfg = poll_config();
    if (empty($cfg['db_name']) || empty($cfg['db_user']) || !isset($cfg['db_pass'])) {
        throw new RuntimeException('poll config missing');
    }
    $host = $cfg['db_host'] ?? 'localhost';
    $dsn = "mysql:host={$host};dbname={$cfg['db_name']};charset=utf8mb4";
    $pdo = new PDO($dsn, $cfg['db_user'], $cfg['db_pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    poll_init_schema($pdo);
    poll_migrate_votes_index($pdo);
    return $pdo;
}

function poll_init_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS votes (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        poll_id VARCHAR(80) NOT NULL,
        choice_id VARCHAR(80) NOT NULL,
        ip_hash CHAR(64) NOT NULL,
        cookie_hash CHAR(64) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_poll_ip (poll_id, ip_hash),
        KEY idx_poll_choice (poll_id, choice_id),
        KEY idx_poll_cookie (poll_id, cookie_hash)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS vote_hits (
        ip_hash CHAR(64) NOT NULL,
        window_start INT UNSIGNED NOT NULL,
        hits INT UNSIGNED NOT NULL DEFAULT 1,
        PRIMARY KEY (ip_hash, window_start)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS ask_questions (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        question VARCHAR(320) NOT NULL,
        city VARCHAR(32) NOT NULL,
        display_name VARCHAR(80) NULL,
        email VARCHAR(254) NULL,
        ip_hash CHAR(64) NOT NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'new',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_ask_status (status, created_at),
        KEY idx_ask_ip (ip_hash, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/** Weekly polls: one vote per device (cookie), up to this many votes per home internet connection. */
const POLL_MAX_PER_HOUSEHOLD = 4;

/**
 * The first version of the votes table had UNIQUE (poll_id, ip_hash), which allowed ONE vote per
 * internet connection: a second person at home (or on the same mobile carrier address) was told
 * "already recorded" and nothing was saved. Replace it with a plain index; the household limit is
 * now counted in poll_record_vote(). Idempotent and never fatal.
 */
function poll_migrate_votes_index(PDO $pdo): void {
    try {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            return;
        }
        $has = $pdo->query("SHOW INDEX FROM votes WHERE Key_name = 'uniq_poll_ip'")->fetchAll();
        if ($has) {
            $pdo->exec('ALTER TABLE votes DROP INDEX uniq_poll_ip, ADD KEY idx_poll_ip (poll_id, ip_hash)');
        }
    } catch (Throwable $e) {
        error_log('poll votes index migration failed');
    }
}

/** Household key: IPv4 as is; IPv6 grouped by its /64 so one home (and its rotating privacy addresses) counts once. */
function poll_household_key(): string {
    $ip = poll_client_ip();
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
        $bin = @inet_pton($ip);
        if ($bin !== false && strlen($bin) === 16) {
            return 'v6:' . bin2hex(substr($bin, 0, 8));
        }
    }
    return $ip;
}

/**
 * Insert one vote unless this connection already has $max votes on the poll.
 * The count and the insert are one statement, so two simultaneous votes cannot both slip past the limit.
 * Returns 'ok' or 'limit'.
 */
function poll_record_vote(PDO $pdo, string $pollId, string $choice, string $ipHash, string $cookieHash, int $max = POLL_MAX_PER_HOUSEHOLD): string {
    $max = max(1, $max);
    $stmt = $pdo->prepare(
        'INSERT INTO votes (poll_id, choice_id, ip_hash, cookie_hash)
         SELECT ?, ?, ?, ? FROM (SELECT 1 AS one) AS t
         WHERE (SELECT COUNT(*) FROM votes WHERE poll_id = ? AND ip_hash = ?) < ' . $max
    );
    $stmt->execute([$pollId, $choice, $ipHash, $cookieHash, $pollId, $ipHash]);
    return $stmt->rowCount() === 1 ? 'ok' : 'limit';
}

function poll_now(): DateTimeImmutable {
    return new DateTimeImmutable('now', new DateTimeZone(POLL_TZ));
}

function poll_parse_time(string $value): DateTimeImmutable {
    $tz = new DateTimeZone(POLL_TZ);
    $raw = trim($value);
    if ($raw === '') {
        throw new RuntimeException('empty timestamp');
    }
    if (str_ends_with($raw, 'Z')) {
        return (new DateTimeImmutable(substr($raw, 0, -1), new DateTimeZone('UTC')))->setTimezone($tz);
    }
    try {
        $dt = new DateTimeImmutable($raw, $tz);
    } catch (Exception $e) {
        $dt = new DateTimeImmutable($raw);
        $dt = $dt->setTimezone($tz);
    }
    return $dt;
}

function poll_ip_is_public(string $ip): bool {
    return (bool)filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
}

function poll_client_ip(): string {
    // Use REMOTE_ADDR when it is a public address. Do not trust the first
    // X-Forwarded-For hop — clients can spoof that header to stuff votes.
    $remote = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    if (poll_ip_is_public($remote)) {
        return $remote;
    }
    $forwarded = (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
    if ($forwarded !== '') {
        $parts = array_reverse(array_map('trim', explode(',', $forwarded)));
        foreach ($parts as $part) {
            if (poll_ip_is_public($part)) {
                return $part;
            }
        }
        foreach ($parts as $part) {
            if (filter_var($part, FILTER_VALIDATE_IP)) {
                return $part;
            }
        }
    }
    return $remote;
}

function poll_hmac(string $value, string $pollId): string {
    $cfg = poll_config();
    $secret = (string)($cfg['hmac_secret'] ?? '');
    if ($secret === '') {
        throw new RuntimeException('hmac secret missing');
    }
    return hash_hmac('sha256', $pollId . '|' . $value, $secret);
}

function poll_rate_limit(PDO $pdo, string $ipHash, int $maxHits = 20, int $window = 60): bool {
    $start = intdiv(time(), $window) * $window;
    $pdo->prepare('INSERT INTO vote_hits (ip_hash, window_start, hits) VALUES (?, ?, 1)
                   ON DUPLICATE KEY UPDATE hits = hits + 1')
        ->execute([$ipHash, $start]);
    $stmt = $pdo->prepare('SELECT hits FROM vote_hits WHERE ip_hash = ? AND window_start = ?');
    $stmt->execute([$ipHash, $start]);
    $hits = (int)$stmt->fetchColumn();
    if (random_int(1, 20) === 1) {
        $pdo->prepare('DELETE FROM vote_hits WHERE window_start < ?')->execute([$start - 3600]);
    }
    return $hits <= $maxHits;
}

function poll_queue(): array {
    $doc = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? dirname(__DIR__)), '/');
    $path = $doc . QUEUE_REL;
    if (!is_readable($path)) {
        return [];
    }
    $text = file_get_contents($path);
    if ($text === false) {
        return [];
    }
    if (function_exists('yaml_parse')) {
        $data = yaml_parse($text);
        return is_array($data) ? ($data['polls'] ?? []) : [];
    }
    // Minimal YAML subset: our queue file is indented lists of key: value and nested options.
    return poll_parse_queue_yaml($text);
}

function poll_parse_queue_yaml(string $text): array {
    $polls = [];
    $current = null;
    $option = null;
    $inOptions = false;
    foreach (preg_split("/\r\n|\n|\r/", $text) as $line) {
        if (preg_match('/^\s*#/', $line) || trim($line) === '' || preg_match('/^polls:\s*$/', $line)) {
            continue;
        }
        if (preg_match('/^  - id:\s*(.+)$/', $line, $m)) {
            if ($current) {
                if ($option) {
                    $current['options'][] = $option;
                    $option = null;
                }
                $polls[] = $current;
            }
            $current = ['id' => trim($m[1], " \t\"'"), 'options' => []];
            $inOptions = false;
            continue;
        }
        if ($current === null) {
            continue;
        }
        if (preg_match('/^    options:\s*$/', $line)) {
            $inOptions = true;
            continue;
        }
        if ($inOptions && preg_match('/^      - id:\s*(.+)$/', $line, $m)) {
            if ($option) {
                $current['options'][] = $option;
            }
            $option = ['id' => trim($m[1], " \t\"'"), 'label' => ''];
            continue;
        }
        if ($inOptions && $option && preg_match('/^        ([a-z_]+):\s*(.*)$/', $line, $m)) {
            // label, site, logo, logo_source, logo_tried
            $option[$m[1]] = trim($m[2], " \t\"'");
            continue;
        }
        if (preg_match('/^    ([a-z_]+):\s*(.*)$/', $line, $m)) {
            if ($option) {
                $current['options'][] = $option;
                $option = null;
            }
            $inOptions = false;
            $current[$m[1]] = trim($m[2], " \t\"'");
        }
    }
    if ($option && $current) {
        $current['options'][] = $option;
    }
    if ($current) {
        $polls[] = $current;
    }
    return $polls;
}

function poll_by_id(string $id): ?array {
    if ($id === 'internal-test') {
        $cfg = poll_config();
        if (!empty($cfg['allow_test'])) {
            return [
                'id' => 'internal-test',
                'question' => 'Internal test poll',
                'opens' => '2020-01-01T00:00:00',
                'closes' => '2099-01-01T00:00:00',
                'options' => [
                    ['id' => 'yes', 'label' => 'Yes'],
                    ['id' => 'no', 'label' => 'No'],
                ],
            ];
        }
        return null;
    }
    foreach (poll_queue() as $poll) {
        if (($poll['id'] ?? '') === $id) {
            return $poll;
        }
    }
    return null;
}

function poll_window_status(array $poll): string {
    $now = poll_now();
    $opens = poll_parse_time((string)$poll['opens']);
    $closes = poll_parse_time((string)$poll['closes']);
    if ($now < $opens) {
        return 'teaser';
    }
    // Close is exclusive so a poll that closes at Sunday 4:00 AM hands off
    // to the next poll that opens at the same moment.
    if ($now < $closes) {
        return 'open';
    }
    return 'closed';
}

function poll_valid_choice(array $poll, string $choice): bool {
    foreach ($poll['options'] as $opt) {
        if (($opt['id'] ?? '') === $choice) {
            return true;
        }
    }
    return false;
}

function poll_cookie_name(string $pollId): string {
    $safe = preg_replace('/[^A-Za-z0-9_-]/', '', $pollId) ?: 'poll';
    return 'fvdd_poll_' . $safe;
}

function poll_set_cookie(string $pollId, string $choice): void {
    $name = poll_cookie_name($pollId);
    $expires = time() + 60 * 60 * 24 * 180;
    $opts = [
        'expires' => $expires,
        'path' => '/',
        'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
        'httponly' => false, // so the thank-you script can read the choice
        'samesite' => 'Lax',
    ];
    setcookie($name, $choice, $opts);
    $_COOKIE[$name] = $choice;
}

function poll_json(array $payload, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function poll_wants_json(): bool {
    $accept = (string)($_SERVER['HTTP_ACCEPT'] ?? '');
    $xhr = (string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '');
    return str_contains($accept, 'application/json') || strcasecmp($xhr, 'XMLHttpRequest') === 0;
}

function poll_origin_ok(): bool {
    $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    $origin = strtolower((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
    $referer = strtolower((string)($_SERVER['HTTP_REFERER'] ?? ''));
    $allowed = [
        'foxvalleydailydigest.com',
        'www.foxvalleydailydigest.com',
        'faithful-olivedrab-duck-36.hostingersite.com',
    ];
    $okHost = false;
    foreach ($allowed as $h) {
        if ($host === $h || str_ends_with($host, '.' . $h)) {
            $okHost = true;
            break;
        }
    }
    if (!$okHost) {
        return false;
    }
    if ($origin === '' && $referer === '') {
        // No-JS form posts sometimes omit Origin; same-site cookies still apply.
        return true;
    }
    foreach ($allowed as $h) {
        if ($origin !== '' && (str_contains($origin, '://' . $h) || str_contains($origin, '://www.' . $h))) {
            return true;
        }
        if ($referer !== '' && (str_contains($referer, '://' . $h) || str_contains($referer, '://www.' . $h))) {
            return true;
        }
    }
    return false;
}

function poll_counts(PDO $pdo, string $pollId, array $poll): array {
    $stmt = $pdo->prepare('SELECT choice_id, COUNT(*) AS c FROM votes WHERE poll_id = ? GROUP BY choice_id');
    $stmt->execute([$pollId]);
    $raw = [];
    $total = 0;
    foreach ($stmt as $row) {
        $raw[(string)$row['choice_id']] = (int)$row['c'];
        $total += (int)$row['c'];
    }
    $options = [];
    foreach ($poll['options'] as $opt) {
        $count = $raw[$opt['id']] ?? 0;
        $options[] = [
            'id' => $opt['id'],
            'label' => $opt['label'],
            'count' => $count,
            'percent' => $total ? round(100.0 * $count / $total, 1) : 0,
        ];
    }
    return ['total' => $total, 'options' => $options];
}


/**
 * Where live-result snapshots are cached: beside polls-config.php (outside public_html) when
 * writable, else the system temp dir. Null if neither works (then every call queries the DB).
 */
function poll_cache_dir(): ?string {
    static $dir = false;
    if ($dir !== false) {
        return $dir;
    }
    $doc = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    $cands = [];
    if ($doc !== '') {
        $cands[] = dirname($doc) . '/poll-cache';
    }
    $cands[] = rtrim(sys_get_temp_dir(), '/') . '/fvdd-poll-cache';
    foreach ($cands as $cand) {
        if (!is_dir($cand)) {
            @mkdir($cand, 0700, true);
        }
        if (is_dir($cand) && is_writable($cand)) {
            $dir = $cand;
            return $dir;
        }
    }
    $dir = null;
    return $dir;
}

function poll_cache_file(string $pollId): ?string {
    $dir = poll_cache_dir();
    if ($dir === null) {
        return null;
    }
    return $dir . '/live-' . preg_replace('/[^A-Za-z0-9_-]/', '', $pollId) . '.json';
}

/** A vote just landed: drop the snapshot, but at most once every 15 seconds so a vote storm cannot hammer the DB. */
function poll_cache_nudge(string $pollId): void {
    $file = poll_cache_file($pollId);
    if ($file !== null && is_file($file) && (time() - (int)@filemtime($file)) >= 15) {
        @unlink($file);
    }
}

/**
 * Live tallies for an open poll: total, every choice's percent, and the Top 3. No voter data.
 * Cheap: one DB query per poll per `live_cache_ttl` seconds (default 60) however many visitors ask,
 * and a stale snapshot is served if the database hiccups.
 */
function poll_live_results(array $poll): ?array {
    $ttl = max(5, (int)(poll_config()['live_cache_ttl'] ?? 60));
    $file = poll_cache_file((string)$poll['id']);
    $cached = null;
    if ($file !== null && is_readable($file)) {
        $decoded = json_decode((string)@file_get_contents($file), true);
        if (is_array($decoded) && isset($decoded['total'], $decoded['options'])) {
            $cached = $decoded;
            if ((time() - (int)@filemtime($file)) < $ttl) {
                return $cached;
            }
        }
    }
    try {
        $counts = poll_counts(poll_db(), (string)$poll['id'], $poll);
    } catch (Throwable $e) {
        error_log('poll live results failed');
        return $cached; // stale beats nothing; null when there is no snapshot at all
    }
    $options = [];
    foreach ($counts['options'] as $i => $o) {
        $options[] = ['id' => $o['id'], 'label' => $o['label'], 'percent' => (float)$o['percent'], 'count' => (int)$o['count'], 'pos' => $i];
    }
    usort($options, static function (array $a, array $b): int {
        return [$b['count'], $a['pos']] <=> [$a['count'], $b['pos']];
    });
    $top3 = [];
    foreach (array_slice($options, 0, 3) as $rank => $o) {
        if ($o['count'] > 0) {
            $top3[] = ['rank' => $rank + 1, 'id' => $o['id'], 'label' => $o['label'], 'percent' => $o['percent']];
        }
    }
    $byPos = $options;
    usort($byPos, static fn(array $a, array $b): int => $a['pos'] <=> $b['pos']);
    $payload = [
        'total' => (int)$counts['total'],
        'updated' => time(),
        'top3' => $top3,
        'options' => array_map(static fn(array $o): array => ['id' => $o['id'], 'label' => $o['label'], 'percent' => $o['percent']], $byPos),
    ];
    if ($file !== null) {
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, json_encode($payload, JSON_UNESCAPED_UNICODE)) !== false) {
            @rename($tmp, $file);
        } else {
            @unlink($tmp);
        }
    }
    return $payload;
}
