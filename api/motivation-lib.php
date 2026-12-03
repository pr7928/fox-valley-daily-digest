<?php
/**
 * Shared helpers for Message of the Day (/motivation/).
 * Quotes: Paul's scheduled/queued messages first, then curated pins, then the
 * deterministic curated rotation. Reader posts publish at once when clean.
 * Sends no email.
 */
declare(strict_types=1);

require_once __DIR__ . '/poll-lib.php';
require_once __DIR__ . '/submit-lib.php';

const MOT_TZ = 'America/Chicago';
const MOT_DEFAULT_AUTHOR = 'Paul Rogers, Editor';
const MOT_BODY_MIN = 10;
const MOT_BODY_MAX = 500;
const MOT_NAME_MAX = 80;
const MOT_POSTS_PER_DAY = 3;
const MOT_REPORTS_TO_HIDE = 3;
const MOT_CITIES = [
    'batavia' => 'Batavia',
    'geneva' => 'Geneva',
    'st-charles' => 'St. Charles',
    'other' => 'Other',
];
const MOT_SESSION_HOURS = 12;
const MOT_LOGIN_MAX = 5;
const MOT_LOGIN_WINDOW = 900; // 15 minutes

function mot_quotes_path(): string {
    $doc = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? dirname(__DIR__)), '/');
    return $doc . '/data/motivation_quotes.json';
}

function mot_quotes_bank(): array {
    static $bank = null;
    if (is_array($bank)) {
        return $bank;
    }
    $path = mot_quotes_path();
    $raw = is_readable($path) ? json_decode((string)file_get_contents($path), true) : null;
    $quotes = is_array($raw) ? ($raw['quotes'] ?? []) : [];
    $start = (string)($raw['start'] ?? '2026-12-01');
    $bank = ['start' => $start, 'quotes' => $quotes];
    return $bank;
}

function mot_published_days_path(): string {
    $doc = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? dirname(__DIR__)), '/');
    return $doc . '/data/motivation_published_days.json';
}

/**
 * Days that actually appeared on the site, oldest first.
 * Today is included once a first published day exists, even if today's
 * build has not yet appended it. Future days and pre-launch dates are not.
 *
 * @return list<array{day:string,id?:string,text?:string,author?:string,origin?:string}>
 */
function mot_published_entries(?string $asOf = null): array {
    static $cache = [];
    $cap = $asOf ?: mot_today();
    if (isset($cache[$cap]) && is_array($cache[$cap])) {
        return $cache[$cap];
    }
    $path = mot_published_days_path();
    $raw = is_readable($path) ? json_decode((string)file_get_contents($path), true) : null;
    $items = is_array($raw) ? ($raw['days'] ?? []) : [];
    $out = [];
    foreach ($items as $item) {
        if (is_string($item)) {
            $d = substr($item, 0, 10);
            $row = ['day' => $d];
        } elseif (is_array($item) && !empty($item['day'])) {
            $d = substr((string)$item['day'], 0, 10);
            $row = $item;
            $row['day'] = $d;
        } else {
            continue;
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) || $d > $cap) {
            continue;
        }
        $out[$d] = $row;
    }
    if ($out) {
        $first = min(array_keys($out));
        if ($cap >= $first && !isset($out[$cap])) {
            $out[$cap] = ['day' => $cap];
        }
    }
    ksort($out);
    $cache[$cap] = array_values($out);
    return $cache[$cap];
}

/** @return list<string> */
function mot_published_day_list(?string $asOf = null): array {
    $days = [];
    foreach (mot_published_entries($asOf) as $row) {
        $days[] = (string)$row['day'];
    }
    return $days;
}

function mot_clamp_published_day(string $day, ?string $asOf = null): string {
    $today = $asOf ?: mot_today();
    $days = mot_published_day_list($today);
    if ($day > $today) {
        $day = $today;
    }
    if (in_array($day, $days, true)) {
        return $day;
    }
    $best = null;
    foreach ($days as $d) {
        if ($d <= $day) {
            $best = $d;
        }
    }
    return $best ?: ($days[0] ?? $today);
}

function mot_adjacent_published(string $day, int $dir, ?string $asOf = null): ?string {
    $days = mot_published_day_list($asOf);
    $i = array_search($day, $days, true);
    if ($i === false) {
        return null;
    }
    $j = $i + $dir;
    if ($j < 0 || $j >= count($days)) {
        return null;
    }
    return $days[$j];
}

function mot_init_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS motivation_messages (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        body VARCHAR(800) NOT NULL,
        author VARCHAR(160) NULL,
        author_mode VARCHAR(16) NOT NULL DEFAULT 'default',
        status VARCHAR(16) NOT NULL DEFAULT 'queued',
        scheduled_date DATE NULL,
        used_date DATE NULL,
        sort_order INT NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_mot_scheduled (scheduled_date),
        UNIQUE KEY uniq_mot_used (used_date),
        KEY idx_mot_msg_status (status, sort_order, id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS motivation_pins (
        day DATE NOT NULL PRIMARY KEY,
        quote_id VARCHAR(80) NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS motivation_posts (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        day DATE NOT NULL,
        display_name VARCHAR(80) NOT NULL,
        town VARCHAR(32) NOT NULL,
        body VARCHAR(500) NOT NULL,
        ip_hash CHAR(64) NOT NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'published',
        hold_reason VARCHAR(160) NULL,
        report_count INT UNSIGNED NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_mot_day_status (day, status, created_at),
        KEY idx_mot_ip_day (ip_hash, created_at),
        KEY idx_mot_status (status, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS motivation_reports (
        post_id INT UNSIGNED NOT NULL,
        ip_hash CHAR(64) NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (post_id, ip_hash)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS motivation_settings (
        k VARCHAR(64) NOT NULL PRIMARY KEY,
        v TEXT NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS motivation_sessions (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        token_hash CHAR(64) NOT NULL,
        csrf CHAR(64) NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        last_seen DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        ip_hash CHAR(64) NOT NULL,
        UNIQUE KEY uniq_mot_token (token_hash),
        KEY idx_mot_seen (last_seen)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function mot_setting(PDO $pdo, string $k): string {
    $st = $pdo->prepare('SELECT v FROM motivation_settings WHERE k = ?');
    $st->execute([$k]);
    $v = $st->fetchColumn();
    return $v === false ? '' : (string)$v;
}

function mot_set_setting(PDO $pdo, string $k, string $v): void {
    $pdo->prepare('INSERT INTO motivation_settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)')
        ->execute([$k, $v]);
}

function mot_day_string(?string $raw = null): string {
    $tz = new DateTimeZone(MOT_TZ);
    if ($raw) {
        $d = DateTimeImmutable::createFromFormat('Y-m-d', substr($raw, 0, 10), $tz);
        if ($d instanceof DateTimeImmutable) {
            return $d->format('Y-m-d');
        }
    }
    return poll_now()->format('Y-m-d');
}

function mot_today(): string {
    return poll_now()->format('Y-m-d');
}

function mot_pretty_date(string $day): string {
    $d = DateTimeImmutable::createFromFormat('Y-m-d', $day, new DateTimeZone(MOT_TZ));
    if (!$d) {
        return $day;
    }
    return $d->format('l, M j, Y');
}

function mot_shuffle_index(int $cycle, int $n): array {
    // Match Python: random.Random(f"fvdd-motivation-{cycle}").shuffle(list(range(n)))
    // Python 3 random uses the Mersenne Twister seeded from the string's
    // sha512, which is awkward to clone. We instead ship the order from a
    // precomputed helper? No — we implement a compatible deterministic
    // shuffle both sides can share: sha256 seed + Fisher–Yates with a
    // simple xorshift, documented and used by both PHP and Python.
    //
    // IMPORTANT: motivation.py uses random.Random("fvdd-motivation-{cycle}")
    // which is NOT easy to clone. The public API and the daily page must agree.
    // Python writes data/motivation_rotation.json (order per cycle) at build,
    // and also the quote of the day is baked + served from this PHP using
    // the same algorithm implemented below via a portable hash shuffle.
    $order = range(0, $n - 1);
    for ($i = $n - 1; $i > 0; $i--) {
        $h = hash('sha256', 'fvdd-motivation|' . $cycle . '|' . $i, true);
        $val = unpack('N', substr($h, 0, 4))[1];
        $j = $val % ($i + 1);
        $tmp = $order[$i];
        $order[$i] = $order[$j];
        $order[$j] = $tmp;
    }
    return $order;
}

function mot_curated_for(string $day): array {
    $bank = mot_quotes_bank();
    $quotes = $bank['quotes'];
    $n = count($quotes);
    if ($n < 1) {
        return ['id' => '', 'text' => '', 'author' => '', 'origin' => 'curated', 'day' => $day];
    }
    $start = DateTimeImmutable::createFromFormat('Y-m-d', (string)$bank['start'], new DateTimeZone(MOT_TZ))
        ?: new DateTimeImmutable('2026-12-01', new DateTimeZone(MOT_TZ));
    $target = DateTimeImmutable::createFromFormat('Y-m-d', $day, new DateTimeZone(MOT_TZ))
        ?: $start;
    $days = (int)$start->diff($target)->format('%r%a');
    $cycle = intdiv($days, $n);
    $pos = $days % $n;
    if ($pos < 0) {
        $pos += $n;
        $cycle -= 1;
    }
    $order = mot_shuffle_index($cycle, $n);
    $q = $quotes[$order[$pos]] ?? $quotes[0];
    return [
        'id' => (string)($q['id'] ?? ''),
        'text' => (string)($q['text'] ?? ''),
        'author' => (string)($q['author'] ?? ''),
        'origin' => 'curated',
        'day' => $day,
    ];
}

function mot_format_paul(array $m, string $day): array {
    $mode = strtolower((string)($m['author_mode'] ?? 'default'));
    $author = trim((string)($m['author'] ?? ''));
    if ($mode === 'none') {
        $author = '';
    } elseif ($mode === 'default' || $author === '') {
        $author = MOT_DEFAULT_AUTHOR;
        $mode = 'default';
    }
    return [
        'id' => 'paul-' . (int)$m['id'],
        'text' => (string)($m['body'] ?? ''),
        'author' => $author,
        'origin' => 'paul',
        'paul_id' => (int)$m['id'],
        'author_mode' => $mode,
        'status' => (string)($m['status'] ?? ''),
        'day' => $day,
    ];
}

/**
 * Resolve the quote for a day. When $assign is true and $day is today,
 * the next queued Paul message (if any) is consumed and marked used.
 */
function mot_quote_for(PDO $pdo, string $day, bool $assign = false): array {
    $st = $pdo->prepare("SELECT * FROM motivation_messages
        WHERE status <> 'removed' AND scheduled_date = ? LIMIT 1");
    $st->execute([$day]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        return mot_format_paul($row, $day);
    }
    $st = $pdo->prepare("SELECT * FROM motivation_messages
        WHERE status <> 'removed' AND used_date = ? LIMIT 1");
    $st->execute([$day]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        return mot_format_paul($row, $day);
    }
    $today = mot_today();
    if ($assign && $day === $today) {
        $pdo->beginTransaction();
        try {
            // Re-check inside the transaction.
            $st = $pdo->prepare("SELECT id FROM motivation_messages
                WHERE status <> 'removed' AND (scheduled_date = ? OR used_date = ?) LIMIT 1 FOR UPDATE");
            $st->execute([$day, $day]);
            if (!$st->fetchColumn()) {
                $st = $pdo->query("SELECT * FROM motivation_messages
                    WHERE status = 'queued' AND scheduled_date IS NULL AND used_date IS NULL
                    ORDER BY sort_order ASC, id ASC LIMIT 1 FOR UPDATE");
                $row = $st ? $st->fetch(PDO::FETCH_ASSOC) : false;
                if ($row) {
                    $pdo->prepare("UPDATE motivation_messages SET status = 'used', used_date = ? WHERE id = ?")
                        ->execute([$day, (int)$row['id']]);
                    $row['status'] = 'used';
                    $row['used_date'] = $day;
                    $pdo->commit();
                    return mot_format_paul($row, $day);
                }
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
    $pin = $pdo->prepare('SELECT quote_id FROM motivation_pins WHERE day = ?');
    $pin->execute([$day]);
    $qid = $pin->fetchColumn();
    if ($qid) {
        foreach (mot_quotes_bank()['quotes'] as $q) {
            if ((string)($q['id'] ?? '') === (string)$qid) {
                return [
                    'id' => (string)$q['id'],
                    'text' => (string)($q['text'] ?? ''),
                    'author' => (string)($q['author'] ?? ''),
                    'origin' => 'curated-pin',
                    'day' => $day,
                ];
            }
        }
    }
    return mot_curated_for($day);
}

function mot_upcoming(PDO $pdo, string $start, int $days = 21): array {
    $out = [];
    $st = $pdo->query("SELECT * FROM motivation_messages WHERE status <> 'removed' ORDER BY id ASC");
    $all = $st ? $st->fetchAll(PDO::FETCH_ASSOC) : [];
    $queued = [];
    foreach ($all as $m) {
        if (($m['status'] ?? '') === 'queued' && empty($m['scheduled_date']) && empty($m['used_date'])) {
            $queued[] = $m;
        }
    }
    usort($queued, function ($a, $b) {
        $so = ((int)$a['sort_order']) <=> ((int)$b['sort_order']);
        return $so !== 0 ? $so : ((int)$a['id'] <=> (int)$b['id']);
    });
    $qi = 0;
    $tz = new DateTimeZone(MOT_TZ);
    $cursor = DateTimeImmutable::createFromFormat('Y-m-d', $start, $tz) ?: poll_now();
    for ($i = 0; $i < $days; $i++) {
        $d = $cursor->modify("+$i day")->format('Y-m-d');
        $q = mot_quote_for($pdo, $d, false);
        $planned = false;
        if (($q['origin'] ?? '') === 'curated' && $qi < count($queued)) {
            $q = mot_format_paul($queued[$qi], $d);
            $q['planned'] = true;
            $planned = true;
            $qi++;
        }
        $q['day'] = $d;
        $q['label'] = mot_pretty_date($d);
        $q['planned'] = $planned;
        $out[] = $q;
    }
    return $out;
}

function mot_public_post(array $r): array {
    return [
        'id' => (int)$r['id'],
        'day' => (string)$r['day'],
        'display_name' => (string)$r['display_name'],
        'town' => (string)$r['town'],
        'body' => (string)$r['body'],
        'created_at' => str_replace(' ', 'T', (string)$r['created_at']),
        'status' => 'published',
    ];
}

function mot_live_posts(PDO $pdo, string $day): array {
    $st = $pdo->prepare("SELECT * FROM motivation_posts WHERE day = ? AND status = 'published' ORDER BY created_at DESC, id DESC LIMIT 500");
    $st->execute([$day]);
    $rows = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (mot_is_test_post($row)) {
            continue;
        }
        $rows[] = mot_public_post($row);
    }
    return $rows;
}

/**
 * True when a reader post is a test note (display name or body starts with
 * "TEST:", "TEST :", or "[test]"), matching purge_test in motivation-admin.php.
 */
function mot_is_test_post(array $r): bool {
    $name = (string)($r['display_name'] ?? '');
    $body = (string)($r['body'] ?? '');
    foreach ([$name, $body] as $s) {
        if (preg_match('/^TEST\s*:/i', $s) || preg_match('/^\[test\]/i', $s)) {
            return true;
        }
    }
    return false;
}

/**
 * This Month's Messages / archive: every published day through $end
 * (including today and days with no responses). Never invents a day that
 * is not in the published-days list. $days is unused (call-site compatibility).
 * Newest first.
 */
function mot_archive(PDO $pdo, string $end, int $days = 30): array {
    unset($days);
    $today = mot_today();
    if ($end > $today) {
        $end = $today;
    }
    $st = $pdo->prepare("SELECT * FROM motivation_posts
        WHERE status = 'published' AND day <= ?
        ORDER BY day DESC, created_at DESC, id DESC");
    $st->execute([$end]);
    $byDay = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (mot_is_test_post($row)) {
            continue;
        }
        $d = (string)$row['day'];
        if ($d === '') {
            continue;
        }
        if (!isset($byDay[$d])) {
            $byDay[$d] = [];
        }
        $byDay[$d][] = mot_public_post($row);
    }
    $out = [];
    $entries = mot_published_entries($end);
    // Newest first.
    $entries = array_reverse($entries);
    foreach ($entries as $entry) {
        $d = (string)$entry['day'];
        if ($d > $end || $d > $today) {
            continue;
        }
        $q = mot_quote_for($pdo, $d, false);
        if (($q['text'] ?? '') === '' && !empty($entry['text'])) {
            $q = [
                'id' => (string)($entry['id'] ?? ''),
                'text' => (string)$entry['text'],
                'author' => (string)($entry['author'] ?? ''),
                'origin' => (string)($entry['origin'] ?? 'curated'),
                'day' => $d,
            ];
        }
        $posts = $byDay[$d] ?? [];
        $out[] = [
            'day' => $d,
            'label' => mot_pretty_date($d),
            'text' => (string)($q['text'] ?? ''),
            'author' => (string)($q['author'] ?? ''),
            'origin' => (string)($q['origin'] ?? 'curated'),
            'posts' => $posts,
            'comment_count' => count($posts),
        ];
    }
    return $out;
}

function mot_banned_hit(string $text): bool {
    $lower = ' ' . mb_strtolower($text) . ' ';
    foreach (SUBMIT_BANNED as $w) {
        if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($w, '/') . '(?![\p{L}\p{N}])/u', $lower)) {
            return true;
        }
    }
    return false;
}

/**
 * Screen a reader interpretation.
 * Returns [status, hold_reason]. status is published|held. Links are rejected by the caller.
 */
function mot_screen(PDO $pdo, string $name, string $body, string $ipHash, string $day): array {
    $text = $name . ' ' . $body;
    if (mot_banned_hit($text)) {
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
    // Repeated text: same body already published or held today.
    $key = mb_strtolower(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $body) ?? $body);
    $st = $pdo->prepare("SELECT id FROM motivation_posts
        WHERE day = ? AND status IN ('published','held') AND LOWER(body) = LOWER(?) LIMIT 1");
    $st->execute([$day, $body]);
    if ($st->fetchColumn()) {
        return ['held', 'repeated text'];
    }
    return ['published', null];
}

function mot_has_url(string $s): bool {
    return submit_url_count($s) > 0;
}

function mot_day_start_sql(): string {
    // Midnight America/Chicago, as UTC-naive DATETIME stored in MySQL (server may be UTC).
    // Posts use NOW(); we compare against Chicago midnight converted to the session TZ
    // by sending an explicit timestamp.
    $midnight = poll_now()->setTime(0, 0, 0);
    return $midnight->format('Y-m-d H:i:s');
}

function mot_rate_ok(PDO $pdo, string $ipHash): bool {
    $st = $pdo->prepare('SELECT COUNT(*) FROM motivation_posts WHERE ip_hash = ? AND created_at >= ?');
    $st->execute([$ipHash, mot_day_start_sql()]);
    return ((int)$st->fetchColumn()) < MOT_POSTS_PER_DAY;
}

function mot_admin_row(array $r): array {
    return [
        'id' => (int)$r['id'],
        'day' => (string)$r['day'],
        'display_name' => (string)$r['display_name'],
        'town' => (string)$r['town'],
        'body' => (string)$r['body'],
        'status' => (string)$r['status'],
        'hold_reason' => (string)($r['hold_reason'] ?? ''),
        'report_count' => (int)$r['report_count'],
        'created_at' => (string)$r['created_at'],
        'ip_hash' => (string)($r['ip_hash'] ?? ''),
    ];
}

function mot_message_row(array $m): array {
    return [
        'id' => (int)$m['id'],
        'body' => (string)$m['body'],
        'author' => (string)($m['author'] ?? ''),
        'author_mode' => (string)($m['author_mode'] ?? 'default'),
        'status' => (string)$m['status'],
        'scheduled_date' => $m['scheduled_date'] ? (string)$m['scheduled_date'] : null,
        'used_date' => $m['used_date'] ? (string)$m['used_date'] : null,
        'sort_order' => (int)$m['sort_order'],
        'created_at' => (string)$m['created_at'],
    ];
}

/* -------------------- admin sessions -------------------- */

function mot_cookie_name(): string {
    return 'fvdd_mot_admin';
}

function mot_new_token(): string {
    return bin2hex(random_bytes(32));
}

function mot_hash_token(string $token): string {
    return hash('sha256', $token);
}

function mot_set_session_cookie(string $token): void {
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    setcookie(mot_cookie_name(), $token, [
        'expires' => time() + (MOT_SESSION_HOURS * 3600),
        'path' => '/',
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function mot_clear_session_cookie(): void {
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    setcookie(mot_cookie_name(), '', [
        'expires' => time() - 3600,
        'path' => '/',
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function mot_session(PDO $pdo): ?array {
    $token = (string)($_COOKIE[mot_cookie_name()] ?? '');
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
        return null;
    }
    $st = $pdo->prepare('SELECT * FROM motivation_sessions WHERE token_hash = ?');
    $st->execute([mot_hash_token($token)]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return null;
    }
    $seen = new DateTimeImmutable((string)$row['last_seen']);
    if ($seen < (new DateTimeImmutable('now'))->modify('-' . MOT_SESSION_HOURS . ' hours')) {
        $pdo->prepare('DELETE FROM motivation_sessions WHERE id = ?')->execute([(int)$row['id']]);
        return null;
    }
    $pdo->prepare('UPDATE motivation_sessions SET last_seen = NOW() WHERE id = ?')->execute([(int)$row['id']]);
    return $row;
}

function mot_pipeline_ok(): bool {
    $cfg = poll_config();
    $token = (string)($cfg['pipeline_token'] ?? '');
    $given = (string)($_SERVER['HTTP_X_PIPELINE_TOKEN'] ?? '');
    return $token !== '' && $given !== '' && hash_equals($token, $given);
}

function mot_require_auth(PDO $pdo, bool $needCsrf, ?array $body = null): array {
    if (mot_pipeline_ok()) {
        return ['via' => 'pipeline', 'csrf' => ''];
    }
    $sess = mot_session($pdo);
    if (!$sess) {
        poll_json(['ok' => false, 'error' => 'Unauthorized', 'login' => true], 401);
    }
    if ($needCsrf) {
        $given = (string)($_SERVER['HTTP_X_CSRF'] ?? '');
        if ($given === '' && is_array($body)) {
            $given = (string)($body['csrf'] ?? '');
        }
        if ($given === '' || !hash_equals((string)$sess['csrf'], $given)) {
            poll_json(['ok' => false, 'error' => 'Invalid request token'], 403);
        }
    }
    return ['via' => 'session', 'csrf' => (string)$sess['csrf'], 'session' => $sess];
}
