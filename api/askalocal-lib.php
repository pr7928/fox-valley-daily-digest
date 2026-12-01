<?php
/**
 * Shared helpers for Ask a Local on /visit/.
 * Questions and answers publish at once when clean. Sends no email.
 */
declare(strict_types=1);

require_once __DIR__ . '/poll-lib.php';
require_once __DIR__ . '/submit-lib.php';

const AAL_TZ = 'America/Chicago';
const AAL_Q_MIN = 15;
const AAL_Q_MAX = 500;
const AAL_A_MIN = 10;
const AAL_A_MAX = 800;
const AAL_NAME_MAX = 80;
const AAL_FROM_MAX = 80;
const AAL_Q_PER_DAY = 3;
const AAL_A_PER_DAY = 6;
const AAL_REPORTS_TO_HIDE = 3;
const AAL_TOWNS = [
    'batavia' => 'Batavia',
    'geneva' => 'Geneva',
    'st-charles' => 'St. Charles',
    'all' => 'All Three',
    'other' => 'Other',
];
const AAL_Q_TOWNS = ['batavia', 'geneva', 'st-charles', 'all'];
const AAL_A_TOWNS = ['batavia', 'geneva', 'st-charles', 'other'];
const AAL_OFFICIAL_NAME = 'The Digest';
const AAL_OFFICIAL_MD_MAX = 2500;
const AAL_OFFICIAL_HTML_MAX = 8000;
const AAL_OFFICIAL_LIST_MAX = 8;

function aal_init_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS askalocal_questions (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        display_name VARCHAR(80) NOT NULL,
        visiting_from VARCHAR(80) NOT NULL,
        town VARCHAR(32) NOT NULL,
        body VARCHAR(500) NOT NULL,
        ip_hash CHAR(64) NOT NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'published',
        hold_reason VARCHAR(160) NULL,
        report_count INT UNSIGNED NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_aal_q_status (status, created_at),
        KEY idx_aal_q_ip (ip_hash, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS askalocal_answers (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        question_id INT UNSIGNED NOT NULL,
        display_name VARCHAR(80) NOT NULL,
        town VARCHAR(32) NOT NULL,
        body VARCHAR(800) NOT NULL,
        ip_hash CHAR(64) NOT NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'published',
        hold_reason VARCHAR(160) NULL,
        report_count INT UNSIGNED NOT NULL DEFAULT 0,
        upvotes INT UNSIGNED NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_aal_a_q (question_id, status, upvotes, created_at),
        KEY idx_aal_a_ip (ip_hash, created_at),
        KEY idx_aal_a_status (status, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS askalocal_votes (
        answer_id INT UNSIGNED NOT NULL,
        ip_hash CHAR(64) NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (answer_id, ip_hash)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS askalocal_reports (
        target_type VARCHAR(16) NOT NULL,
        target_id INT UNSIGNED NOT NULL,
        ip_hash CHAR(64) NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (target_type, target_id, ip_hash)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    aal_migrate($pdo);
}

function aal_town_label(string $slug): string {
    return AAL_TOWNS[$slug] ?? $slug;
}

function aal_has_url(string $s): bool {
    return submit_url_count($s) > 0;
}

function aal_banned_hit(string $text): bool {
    $lower = ' ' . mb_strtolower($text) . ' ';
    foreach (SUBMIT_BANNED as $w) {
        if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($w, '/') . '(?![\p{L}\p{N}])/u', $lower)) {
            return true;
        }
    }
    return false;
}

/**
 * @return array{0:string,1:?string} [status, hold_reason]
 */
function aal_screen(PDO $pdo, string $name, string $body, string $extra = ''): array {
    $text = $name . ' ' . $extra . ' ' . $body;
    if (aal_banned_hit($text)) {
        return ['held', 'profanity or banned word'];
    }
    if (preg_match('/(.)\1{5,}|[!?$]{3,}/u', $text)) {
        return ['held', 'repeated characters'];
    }
    if (submit_caps_ratio($body) > 0.7) {
        return ['held', 'all caps'];
    }
    $letters = preg_replace('/[^\p{L}]/u', '', $text) ?? '';
    $latin = preg_replace('/[^\p{Latin}]/u', '', $letters) ?? '';
    if (mb_strlen($letters) > 20 && mb_strlen($latin) / max(1, mb_strlen($letters)) < 0.7) {
        return ['held', 'mostly non-Latin text'];
    }
    if (preg_match('~tricitiescentral~i', $text)) {
        return ['held', 'competitor content'];
    }
    return ['published', null];
}

function aal_day_start_sql(): string {
    return poll_now()->setTime(0, 0, 0)->format('Y-m-d H:i:s');
}

function aal_rate_ok(PDO $pdo, string $table, string $ipHash, int $limit): bool {
    $st = $pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE ip_hash = ? AND created_at >= ?");
    $st->execute([$ipHash, aal_day_start_sql()]);
    return ((int)$st->fetchColumn()) < $limit;
}

function aal_public_question(array $r): array {
    return [
        'id' => (int)$r['id'],
        'display_name' => (string)$r['display_name'],
        'visiting_from' => (string)$r['visiting_from'],
        'town' => (string)$r['town'],
        'town_label' => aal_town_label((string)$r['town']),
        'body' => (string)$r['body'],
        'created_at' => (string)$r['created_at'],
    ];
}

function aal_public_answer(array $r): array {
    $official = !empty($r['is_official']);
    $body = (string)$r['body'];
    if ($official) {
        $body = aal_polish_official_html($body);
    }
    return [
        'id' => (int)$r['id'],
        'question_id' => (int)$r['question_id'],
        'display_name' => (string)$r['display_name'],
        'town' => (string)$r['town'],
        'town_label' => aal_town_label((string)$r['town']),
        'body' => $body,
        'body_format' => $official ? 'html' : 'text',
        'is_official' => $official,
        'upvotes' => (int)$r['upvotes'],
        'created_at' => (string)$r['created_at'],
    ];
}

function aal_admin_row(array $r, string $kind): array {
    $base = [
        'kind' => $kind,
        'id' => (int)$r['id'],
        'display_name' => (string)$r['display_name'],
        'town' => (string)$r['town'],
        'body' => (string)$r['body'],
        'status' => (string)$r['status'],
        'hold_reason' => (string)($r['hold_reason'] ?? ''),
        'report_count' => (int)$r['report_count'],
        'created_at' => (string)$r['created_at'],
        'ip_hash' => (string)($r['ip_hash'] ?? ''),
    ];
    if ($kind === 'question') {
        $base['visiting_from'] = (string)($r['visiting_from'] ?? '');
    } else {
        $base['question_id'] = (int)($r['question_id'] ?? 0);
        $base['upvotes'] = (int)($r['upvotes'] ?? 0);
        $base['is_official'] = !empty($r['is_official']);
    }
    return $base;
}

/** @return list<array{question:array,answers:list<array>}> */
function aal_live_threads(PDO $pdo): array {
    $qs = $pdo->query("SELECT * FROM askalocal_questions WHERE status = 'published' ORDER BY created_at DESC, id DESC LIMIT 200")
        ->fetchAll(PDO::FETCH_ASSOC);
    if (!$qs) {
        return [];
    }
    $ids = array_map(static fn($r) => (int)$r['id'], $qs);
    $in = implode(',', array_map('intval', $ids));
    $order = aal_has_column($pdo, 'askalocal_answers', 'is_official')
        ? 'is_official DESC, upvotes DESC, created_at DESC, id DESC'
        : 'upvotes DESC, created_at DESC, id DESC';
    $ans = $pdo->query("SELECT * FROM askalocal_answers WHERE status = 'published' AND question_id IN ($in)
        ORDER BY {$order}")->fetchAll(PDO::FETCH_ASSOC);
    $byQ = [];
    foreach ($ans as $a) {
        $byQ[(int)$a['question_id']][] = aal_public_answer($a);
    }
    $threads = [];
    foreach ($qs as $q) {
        $threads[] = [
            'question' => aal_public_question($q),
            'answers' => $byQ[(int)$q['id']] ?? [],
        ];
    }
    return $threads;
}

function aal_table_for(string $kind): ?string {
    return $kind === 'question' ? 'askalocal_questions' : ($kind === 'answer' ? 'askalocal_answers' : null);
}

function aal_has_column(PDO $pdo, string $table, string $col): bool {
    $table = preg_replace('/[^a-z0-9_]/i', '', $table) ?? '';
    $col = preg_replace('/[^a-z0-9_]/i', '', $col) ?? '';
    if ($table === '' || $col === '') {
        return false;
    }
    $rows = $pdo->query("SHOW COLUMNS FROM {$table}")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    foreach ($rows as $r) {
        if (strcasecmp((string)($r['Field'] ?? ''), $col) === 0) {
            return true;
        }
    }
    return false;
}

function aal_has_index(PDO $pdo, string $table, string $name): bool {
    $rows = $pdo->query("SHOW INDEX FROM {$table}")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    foreach ($rows as $r) {
        if (($r['Key_name'] ?? '') === $name) {
            return true;
        }
    }
    return false;
}

/** Add official-answer columns. Safe to call on every request. */
function aal_migrate(PDO $pdo): void {
    static $done = false;
    if ($done) {
        return;
    }
    try {
        if (!aal_has_column($pdo, 'askalocal_answers', 'is_official')) {
            $pdo->exec("ALTER TABLE askalocal_answers ADD COLUMN is_official TINYINT(1) NOT NULL DEFAULT 0");
        }
        $col = $pdo->query("SHOW COLUMNS FROM askalocal_answers LIKE 'body'")->fetch(PDO::FETCH_ASSOC);
        $type = strtolower((string)($col['Type'] ?? ''));
        if ($col && str_contains($type, 'varchar')) {
            $pdo->exec("ALTER TABLE askalocal_answers MODIFY body TEXT NOT NULL");
        }
        if (!aal_has_column($pdo, 'askalocal_answers', 'official_of')) {
            $pdo->exec("ALTER TABLE askalocal_answers ADD COLUMN official_of INT UNSIGNED GENERATED ALWAYS AS (IF(is_official = 1 AND status = 'published', question_id, NULL)) STORED");
        }
        if (aal_has_column($pdo, 'askalocal_answers', 'official_of') && !aal_has_index($pdo, 'askalocal_answers', 'uniq_aal_official')) {
            $pdo->exec("ALTER TABLE askalocal_answers ADD UNIQUE KEY uniq_aal_official (official_of)");
        }
        if (!aal_has_column($pdo, 'askalocal_questions', 'webhook_fired_at')) {
            $pdo->exec("ALTER TABLE askalocal_questions ADD COLUMN webhook_fired_at DATETIME NULL DEFAULT NULL");
        }
    } catch (Throwable $e) {
        error_log('askalocal migrate failed: ' . $e->getMessage());
    }
    $done = true;
}

function aal_bot_key_paths(): array {
    $doc = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    $paths = [];
    if ($doc !== '') {
        $parent = dirname($doc);
        // Sibling of public_html, never inside the web root.
        if ($parent !== '' && $parent !== '/' && $parent !== $doc) {
            $paths[] = $parent . '/askalocal-bot-key.txt';
            $paths[] = $parent . '/private/askalocal-bot-key.txt';
        }
    }
    $paths[] = '/home/box/.polls-secrets/askalocal-bot-key.txt';
    return $paths;
}

function aal_bot_key(): string {
    $cfg = poll_config();
    $fromCfg = trim((string)($cfg['askalocal_bot_key'] ?? ''));
    if ($fromCfg !== '') {
        return $fromCfg;
    }
    foreach (aal_bot_key_paths() as $path) {
        if (is_readable($path)) {
            $key = trim((string)file_get_contents($path));
            if ($key !== '') {
                return $key;
            }
        }
    }
    return '';
}

function aal_bot_key_given(): string {
    $header = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['HTTP_X_ASKALOCAL_BOT_KEY'] ?? '');
    if (stripos($header, 'Bearer ') === 0) {
        return trim(substr($header, 7));
    }
    if ($header !== '' && empty($_SERVER['HTTP_AUTHORIZATION'])) {
        return trim($header);
    }
    // Some CGI setups only expose REDIRECT_HTTP_AUTHORIZATION.
    $redir = (string)($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if (stripos($redir, 'Bearer ') === 0) {
        return trim(substr($redir, 7));
    }
    return '';
}

function aal_bot_key_ok(): bool {
    $expected = aal_bot_key();
    $given = aal_bot_key_given();
    return $expected !== '' && $given !== '' && hash_equals($expected, $given);
}

/** Write the bot key next to polls-config.php, outside the web root. */
function aal_install_bot_key(string $key): array {
    $key = trim($key);
    if (strlen($key) < 32) {
        return ['ok' => false, 'error' => 'Key is too short.'];
    }
    $paths = aal_bot_key_paths();
    $target = $paths[0] ?? '';
    if ($target === '' || str_contains($target, '/home/box/')) {
        return ['ok' => false, 'error' => 'Could not resolve a path outside the web root.'];
    }
    $dir = dirname($target);
    if (!is_dir($dir)) {
        return ['ok' => false, 'error' => 'Config directory is not available.'];
    }
    $ok = @file_put_contents($target, $key . "\n", LOCK_EX);
    if ($ok === false) {
        $altDir = $dir . '/private';
        if (!is_dir($altDir)) {
            @mkdir($altDir, 0700, true);
        }
        $alt = $altDir . '/askalocal-bot-key.txt';
        $ok = @file_put_contents($alt, $key . "\n", LOCK_EX);
        if ($ok === false) {
            return ['ok' => false, 'error' => 'Could not write the key file.'];
        }
        $target = $alt;
    }
    @chmod($target, 0600);
    return ['ok' => true, 'installed' => true];
}

function aal_outside_webroot_paths(string $filename): array {
    $filename = basename($filename);
    $doc = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    $paths = [];
    if ($doc !== '') {
        $parent = dirname($doc);
        if ($parent !== '' && $parent !== '/' && $parent !== $doc) {
            $paths[] = $parent . '/' . $filename;
            $paths[] = $parent . '/private/' . $filename;
        }
    }
    $paths[] = '/home/box/.polls-secrets/' . $filename;
    return $paths;
}

/** Write a secret file next to polls-config.php, outside the web root. Never returns the value. */
function aal_install_outside_webroot(string $filename, string $value, int $minLen = 16): array {
    $filename = basename($filename);
    $value = trim($value);
    if (strlen($value) < $minLen) {
        return ['ok' => false, 'error' => 'Value is too short.'];
    }
    $paths = aal_outside_webroot_paths($filename);
    $target = $paths[0] ?? '';
    if ($target === '' || str_contains($target, '/home/box/')) {
        return ['ok' => false, 'error' => 'Could not resolve a path outside the web root.'];
    }
    $dir = dirname($target);
    if (!is_dir($dir)) {
        return ['ok' => false, 'error' => 'Config directory is not available.'];
    }
    $ok = @file_put_contents($target, $value . "\n", LOCK_EX);
    if ($ok === false) {
        $altDir = $dir . '/private';
        if (!is_dir($altDir)) {
            @mkdir($altDir, 0700, true);
        }
        $alt = $altDir . '/' . $filename;
        $ok = @file_put_contents($alt, $value . "\n", LOCK_EX);
        if ($ok === false) {
            return ['ok' => false, 'error' => 'Could not write the secret file.'];
        }
        $target = $alt;
    }
    @chmod($target, 0600);
    return ['ok' => true, 'installed' => true];
}

function aal_read_outside_webroot(string $filename, string $configKey = ''): string {
    if ($configKey !== '') {
        $cfg = poll_config();
        $fromCfg = trim((string)($cfg[$configKey] ?? ''));
        if ($fromCfg !== '') {
            return $fromCfg;
        }
    }
    foreach (aal_outside_webroot_paths($filename) as $path) {
        if (is_readable($path)) {
            $v = trim((string)file_get_contents($path));
            if ($v !== '') {
                return $v;
            }
        }
    }
    return '';
}

function aal_webhook_url(): string {
    $url = aal_read_outside_webroot('askalocal-routine-webhook-url.txt', 'askalocal_webhook_url');
    if ($url === '' || strlen($url) > 500 || preg_match('/\s/', $url)) {
        return '';
    }
    if (!str_starts_with(strtolower($url), 'https://')) {
        return '';
    }
    return $url;
}

function aal_webhook_secret(): string {
    return aal_read_outside_webroot('askalocal-routine-webhook-secret.txt', 'askalocal_webhook_secret');
}

function aal_is_test_question(array $r): bool {
    foreach (['display_name', 'visiting_from', 'body'] as $key) {
        $v = mb_strtolower(ltrim((string)($r[$key] ?? '')));
        if (str_starts_with($v, 'test:') || str_starts_with($v, 'test :') || str_starts_with($v, '[test]')) {
            return true;
        }
    }
    return false;
}

function aal_webhook_boot(): void {
    static $booted = false;
    if ($booted) {
        return;
    }
    $booted = true;
    register_shutdown_function('aal_flush_webhooks');
}

/**
 * Queue a fire-and-forget wake for a newly published question.
 * At most one POST per question. Never throws.
 */
function aal_queue_question_webhook(PDO $pdo, int $id): void {
    try {
        aal_webhook_boot();
        if ($id <= 0) {
            return;
        }
        $st = $pdo->prepare("SELECT * FROM askalocal_questions WHERE id = ? AND status = 'published'");
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row || aal_is_test_question($row)) {
            return;
        }
        if (aal_has_column($pdo, 'askalocal_questions', 'webhook_fired_at')) {
            $claim = $pdo->prepare("UPDATE askalocal_questions SET webhook_fired_at = ? WHERE id = ? AND status = 'published' AND webhook_fired_at IS NULL");
            $claim->execute([poll_now()->format('Y-m-d H:i:s'), $id]);
            if ($claim->rowCount() < 1) {
                return;
            }
        } else {
            // Debounce in this process only if the column is not in place yet.
            static $fired = [];
            if (isset($fired[$id])) {
                return;
            }
            $fired[$id] = true;
        }
        if (!isset($GLOBALS['aal_pending_webhooks']) || !is_array($GLOBALS['aal_pending_webhooks'])) {
            $GLOBALS['aal_pending_webhooks'] = [];
        }
        $GLOBALS['aal_pending_webhooks'][] = [
            'event' => 'askalocal.question',
            'id' => (int)$row['id'],
            'town' => (string)$row['town'],
        ];
    } catch (Throwable $e) {
        error_log('askalocal webhook queue failed');
    }
}

function aal_flush_webhooks(): void {
    $jobs = $GLOBALS['aal_pending_webhooks'] ?? [];
    $GLOBALS['aal_pending_webhooks'] = [];
    if (!is_array($jobs) || !$jobs) {
        return;
    }
    try {
        if (function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            @litespeed_finish_request();
        }
    } catch (Throwable $e) {
        // The reader already has a response; keep going.
    }
    foreach ($jobs as $payload) {
        if (is_array($payload)) {
            aal_webhook_post($payload);
        }
    }
}

function aal_webhook_post(array $payload): void {
    try {
        $url = aal_webhook_url();
        $secret = aal_webhook_secret();
        if ($url === '' || $secret === '') {
            return;
        }
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
        if (!is_string($json) || $json === '') {
            return;
        }
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            if ($ch === false) {
                return;
            }
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $json,
                CURLOPT_HTTPHEADER => [
                    'Authorization: Bearer ' . $secret,
                    'Content-Type: application/json',
                    'Accept: application/json',
                    'User-Agent: FVDD-askalocal-webhook/1',
                ],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT => 3,
                CURLOPT_PROTOCOLS => defined('CURLPROTO_HTTPS') ? CURLPROTO_HTTPS : 2,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
            ]);
            curl_exec($ch);
            curl_close($ch);
            return;
        }
        $ctx = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Authorization: Bearer {$secret}\r\nContent-Type: application/json\r\nAccept: application/json\r\nUser-Agent: FVDD-askalocal-webhook/1\r\n",
                'content' => $json,
                'timeout' => 3,
                'ignore_errors' => true,
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);
        @file_get_contents($url, false, $ctx);
    } catch (Throwable $e) {
        error_log('askalocal webhook post failed');
    }
}

function aal_safe_url(string $url): ?string {
    $url = trim($url);
    if ($url === '' || strlen($url) > 500 || preg_match('/\s/', $url)) {
        return null;
    }
    $parts = parse_url($url);
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
        return null;
    }
    $scheme = strtolower((string)$parts['scheme']);
    if ($scheme !== 'http' && $scheme !== 'https') {
        return null;
    }
    if (isset($parts['user']) || isset($parts['pass'])) {
        return null;
    }
    $host = strtolower((string)$parts['host']);
    if ($host === '' || str_contains($host, 'tricitiescentral')) {
        return null;
    }
    $path = (string)($parts['path'] ?? '');
    $isMapsShort = $host === 'maps.app.goo.gl'
        || ($host === 'goo.gl' && str_starts_with($path, '/maps'));
    if (!$isMapsShort) {
        foreach (SUBMIT_BAD_HOSTS as $bad) {
            $bad = strtolower($bad);
            if ($host === $bad || str_ends_with($host, '.' . $bad)) {
                return null;
            }
        }
    }
    $port = isset($parts['port']) ? ':' . (int)$parts['port'] : '';
    $query = isset($parts['query']) ? '?' . $parts['query'] : '';
    $frag = isset($parts['fragment']) ? '#' . $parts['fragment'] : '';
    return $scheme . '://' . $host . $port . $path . $query . $frag;
}

function aal_esc(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Escape text, turning paired **bold** into <strong> and dropping unmatched **. */
function aal_format_text(string $s): string {
    $out = '';
    $pos = 0;
    if (preg_match_all('/\*\*(.+?)\*\*/us', $s, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
        foreach ($matches as $hit) {
            $start = (int)$hit[0][1];
            $out .= aal_esc(str_replace('**', '', substr($s, $pos, $start - $pos)));
            $out .= '<strong>' . aal_esc(str_replace('**', '', (string)$hit[1][0])) . '</strong>';
            $pos = $start + strlen($hit[0][0]);
        }
    }
    $out .= aal_esc(str_replace('**', '', substr($s, $pos)));
    return $out;
}

function aal_anchor(string $url, string $innerHtml): string {
    $safe = aal_safe_url($url);
    if ($safe === null) {
        return $innerHtml;
    }
    return '<a href="' . aal_esc($safe) . '" target="_blank" rel="noopener noreferrer">' . $innerHtml . '</a>';
}

/**
 * Render a tight markdown subset. Both **[Name](url)** and [**Name**](url)
 * become a bold link. Leftover unmatched ** is stripped, never shown.
 */
function aal_inline_md(string $s): string {
    $out = '';
    $pos = 0;
    $re = '/\*\*\[([^\[\]]+)\]\(([^)\s]+)\)\*\*|\[([^\[\]]+)\]\(([^)\s]+)\)|\*\*(.+?)\*\*/us';
    if (preg_match_all($re, $s, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
        foreach ($matches as $hit) {
            $start = (int)$hit[0][1];
            $out .= aal_format_text(substr($s, $pos, $start - $pos));
            $full = $hit[0][0];
            if (str_starts_with($full, '**[')) {
                $label = str_replace('**', '', (string)($hit[1][0] ?? ''));
                $out .= aal_anchor((string)($hit[2][0] ?? ''), '<strong>' . aal_esc($label) . '</strong>');
            } elseif (str_starts_with($full, '[')) {
                $out .= aal_anchor((string)($hit[4][0] ?? ''), aal_format_text((string)($hit[3][0] ?? '')));
            } else {
                $out .= '<strong>' . aal_inline_md((string)($hit[5][0] ?? '')) . '</strong>';
            }
            $pos = $start + strlen($full);
        }
    }
    $out .= aal_format_text(substr($s, $pos));
    return $out;
}

/** Fix already-stored official HTML that still contains markdown asterisks. */
function aal_polish_official_html(string $html): string {
    $html = preg_replace('/\*\*(.+?)\*\*/us', '<strong>$1</strong>', $html) ?? $html;
    return str_replace('**', '', $html);
}

/**
 * Convert a tight markdown subset (paragraphs, **bold**, [text](url), hyphen lists)
 * into sanitized HTML. Any raw markup is escaped.
 */
function aal_official_html(string $md): string {
    $md = str_replace(["\r\n", "\r"], "\n", $md);
    $md = trim($md);
    if ($md === '') {
        return '';
    }
    $lines = explode("\n", $md);
    $blocks = [];
    $list = [];
    $para = [];
    $flushPara = static function () use (&$para, &$blocks): void {
        if (!$para) {
            return;
        }
        $text = trim(implode("\n", $para));
        $para = [];
        if ($text !== '') {
            $blocks[] = '<p>' . aal_inline_md($text) . '</p>';
        }
    };
    $flushList = static function () use (&$list, &$blocks): void {
        if (!$list) {
            return;
        }
        $items = [];
        foreach (array_slice($list, 0, AAL_OFFICIAL_LIST_MAX) as $item) {
            $items[] = '<li>' . aal_inline_md($item) . '</li>';
        }
        $blocks[] = '<ul>' . implode('', $items) . '</ul>';
        $list = [];
    };
    foreach ($lines as $line) {
        if (preg_match('/^\s*[-*]\s+(.+)$/u', $line, $m)) {
            $flushPara();
            $list[] = $m[1];
            continue;
        }
        if (trim($line) === '') {
            $flushPara();
            $flushList();
            continue;
        }
        $flushList();
        $para[] = $line;
    }
    $flushPara();
    $flushList();
    return aal_polish_official_html(implode('', $blocks));
}

/** @return list<array{id:int,text:string,town:string,created:string}> */
function aal_unanswered(PDO $pdo): array {
    $sql = "SELECT q.id, q.body AS text, q.town, q.created_at AS created
        FROM askalocal_questions q
        WHERE q.status = 'published'
          AND NOT EXISTS (
            SELECT 1 FROM askalocal_answers a
            WHERE a.question_id = q.id AND a.is_official = 1 AND a.status = 'published'
          )
        ORDER BY q.created_at ASC, q.id ASC";
    $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $out = [];
    foreach ($rows as $r) {
        $out[] = [
            'id' => (int)$r['id'],
            'text' => (string)$r['text'],
            'town' => (string)$r['town'],
            'created' => (string)$r['created'],
        ];
    }
    return $out;
}

/**
 * Insert or return the single official answer for a question.
 * @return array{ok:bool, already?:bool, error?:string, answer?:array, question_id?:int}
 */
function aal_post_official(PDO $pdo, int $questionId, string $markdown): array {
    if ($questionId <= 0) {
        return ['ok' => false, 'error' => 'Please choose a question to answer.'];
    }
    $markdown = trim(str_replace("\0", '', $markdown));
    if ($markdown === '') {
        return ['ok' => false, 'error' => 'Please write an official answer.'];
    }
    if (mb_strlen($markdown) > AAL_OFFICIAL_MD_MAX) {
        return ['ok' => false, 'error' => 'Please keep the official answer under 2,500 characters.'];
    }
    $html = aal_official_html($markdown);
    if ($html === '' || mb_strlen(trim(html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8'))) < 10) {
        return ['ok' => false, 'error' => 'The answer was empty after formatting.'];
    }
    if (mb_strlen($html) > AAL_OFFICIAL_HTML_MAX) {
        return ['ok' => false, 'error' => 'The formatted answer is too long.'];
    }
    $plain = $html . ' ' . $markdown;
    if (aal_banned_hit(AAL_OFFICIAL_NAME . ' ' . strip_tags($html) . ' ' . $markdown)) {
        return ['ok' => false, 'error' => 'The answer did not pass the content screen.'];
    }
    if (preg_match('~tricitiescentral~i', $plain)) {
        return ['ok' => false, 'error' => 'Competitor content is not allowed.'];
    }
    $st = $pdo->prepare("SELECT * FROM askalocal_questions WHERE id = ? AND status = 'published'");
    $st->execute([$questionId]);
    $q = $st->fetch(PDO::FETCH_ASSOC);
    if (!$q) {
        return ['ok' => false, 'error' => 'That question is not published.'];
    }
    $existing = $pdo->prepare("SELECT * FROM askalocal_answers
        WHERE question_id = ? AND is_official = 1 AND status = 'published' LIMIT 1");
    $existing->execute([$questionId]);
    $row = $existing->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        return ['ok' => true, 'already' => true, 'question_id' => $questionId, 'answer' => aal_public_answer($row)];
    }
    $town = (string)$q['town'];
    if (!in_array($town, AAL_A_TOWNS, true)) {
        $town = 'other';
    }
    $ipHash = poll_hmac('askalocal-bot', 'aal-official');
    try {
        $ins = $pdo->prepare('INSERT INTO askalocal_answers
            (question_id, display_name, town, body, ip_hash, status, hold_reason, is_official)
            VALUES (?,?,?,?,?,?,?,1)');
        $ins->execute([$questionId, AAL_OFFICIAL_NAME, $town, $html, $ipHash, 'published', null]);
        $id = (int)$pdo->lastInsertId();
    } catch (PDOException $e) {
        // Unique official answer: treat a race as already posted.
        $existing->execute([$questionId]);
        $row = $existing->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            return ['ok' => true, 'already' => true, 'question_id' => $questionId, 'answer' => aal_public_answer($row)];
        }
        throw $e;
    }
    $row = [
        'id' => $id,
        'question_id' => $questionId,
        'display_name' => AAL_OFFICIAL_NAME,
        'town' => $town,
        'body' => $html,
        'upvotes' => 0,
        'created_at' => poll_now()->format('Y-m-d H:i:s'),
        'is_official' => 1,
    ];
    return ['ok' => true, 'already' => false, 'question_id' => $questionId, 'answer' => aal_public_answer($row)];
}
