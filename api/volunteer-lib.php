<?php
/**
 * Shared helpers for "Post a Volunteer Need" (Community Board, Volunteer tab: /community/#volunteer).
 * Local nonprofits, schools and churches post a volunteer need. A submission is stored as:
 *   new  = screened clean; waits for the reader-submissions routine to verify it is a real organization in
 *          Batavia, Geneva or St. Charles (then `volunteer.py approve`) or to hold it and report it to Paul.
 *   held = the family-friendly screen flagged it (vulgar, political, nude, violent, spam); reported to Paul.
 * Only status "published" rows are public, and never the contact email or name. Sends no email.
 * Wakes the reader-submissions routine (event volunteer.submitted).
 */
declare(strict_types=1);

require_once __DIR__ . '/askalocal-lib.php'; // poll, submit_clean, SUBMIT_BANNED, webhook plumbing

const VL_ORG_MAX = 100;
const VL_DESC_MAX = 400;
const VL_URL_MAX = 300;
const VL_EMAIL_MAX = 120;
const VL_NAME_MAX = 80;
const VL_WHEN_MAX = 60;
const VL_PER_DAY = 3;
const VL_BURST_MAX = 5;
const VL_BURST_WINDOW = 3600;
const VL_TOWNS = ['batavia' => 'Batavia', 'geneva' => 'Geneva', 'st-charles' => 'St. Charles'];
const VL_TYPES = ['food' => 'Food & Basic Needs', 'animals' => 'Animals', 'seniors' => 'Seniors', 'kids' => 'Kids & Schools',
    'environment' => 'Environment & Parks', 'health' => 'Health', 'events' => 'Events'];
const VL_STATUSES = ['new', 'published', 'held', 'rejected'];
const VL_THANKS = "Thank you! We'll check that your organization is real and local, then post your volunteer need. If we have a question, we'll reach out at the email you gave.";
const VL_HELD_THANKS = "Thank you! Your post was received and is waiting for a quick review before it can go up.";
const VL_POLITICAL = ['trump', 'biden', 'harris', 'maga', 'democrat', 'democrats', 'republican', 'republicans', 'liberal', 'liberals',
    'conservative', 'conservatives', 'election', 'vote for', 'gop', 'socialist', 'communist', 'abortion', 'campaign', 'candidate', 'protest', 'rally'];
const VL_ADULT = ['nude', 'nudes', 'naked', 'nudity', 'porn', 'xxx', 'strip club', 'onlyfans', 'sex', 'sexy', 'topless', 'erotic'];
const VL_VIOLENT = ['kill', 'murder', 'shoot', 'shooting', 'gun', 'guns', 'bomb', 'weapon', 'weapons', 'stab', 'rape', 'assault', 'terror', 'terrorist', 'suicide'];

function vl_init_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS volunteer_needs (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        org_name VARCHAR(100) NOT NULL,
        town VARCHAR(16) NOT NULL,
        vtype VARCHAR(16) NOT NULL DEFAULT 'events',
        description VARCHAR(400) NOT NULL,
        when_kind VARCHAR(8) NOT NULL DEFAULT 'ongoing',
        event_date DATE NULL,
        event_time VARCHAR(60) NULL,
        link VARCHAR(300) NOT NULL,
        contact_name VARCHAR(80) NULL,
        contact_email VARCHAR(120) NOT NULL,
        ip_hash CHAR(64) NOT NULL,
        status VARCHAR(12) NOT NULL DEFAULT 'new',
        hold_reason VARCHAR(240) NULL,
        verify_note VARCHAR(400) NULL,
        is_test TINYINT(1) NOT NULL DEFAULT 0,
        webhook_fired_at DATETIME NULL DEFAULT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        published_at DATETIME NULL DEFAULT NULL,
        KEY idx_vl_status (status, created_at),
        KEY idx_vl_ip (ip_hash, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function vl_clean(string $v, int $max): string {
    $v = strip_tags($v);
    $v = preg_replace('/[\x00-\x1F\x7F]/u', ' ', $v) ?? '';
    $v = trim(preg_replace('/\s+/u', ' ', $v) ?? '');
    return mb_strlen($v) > $max ? mb_substr($v, 0, $max) : $v;
}

function vl_word_hit(string $text, array $words): bool {
    $lower = ' ' . mb_strtolower($text) . ' ';
    foreach ($words as $w) {
        if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($w, '/') . '(?![\p{L}\p{N}])/u', $lower)) {
            return true;
        }
    }
    return false;
}

/** Family-friendly screen. Returns a short internal reason (never shown to the poster) or null when clean. */
function vl_screen(string $text): ?string {
    if (vl_word_hit($text, SUBMIT_BANNED)) return 'vulgar or spam wording';
    if (vl_word_hit($text, VL_ADULT)) return 'adult or nude content';
    if (vl_word_hit($text, VL_VIOLENT)) return 'violent content';
    if (vl_word_hit($text, VL_POLITICAL)) return 'political content';
    if (preg_match('~tricitiescentral~i', $text)) return 'blocked link';
    return null;
}

/** https URL only, no shorteners or blocked hosts. Returns null if unusable. */
function vl_safe_url(string $url): ?string {
    $url = trim($url);
    if ($url === '') return null;
    if (!preg_match('~^https?://~i', $url)) $url = 'https://' . $url;
    if (!filter_var($url, FILTER_VALIDATE_URL)) return null;
    $parts = parse_url($url);
    $scheme = strtolower((string)($parts['scheme'] ?? ''));
    $host = strtolower((string)($parts['host'] ?? ''));
    if (!in_array($scheme, ['http', 'https'], true) || $host === '' || !str_contains($host, '.')) return null;
    foreach (SUBMIT_BAD_HOSTS as $bad) {
        if ($host === $bad || str_ends_with($host, '.' . $bad)) return null;
    }
    return $url;
}

function vl_is_test(array $vals): bool {
    foreach ($vals as $v) {
        $l = mb_strtolower(ltrim((string)$v));
        if ($l === 'test' || str_starts_with($l, 'test:') || str_starts_with($l, 'test :') || str_starts_with($l, '[test]')) {
            return true;
        }
    }
    return false;
}

function vl_rate_ok(PDO $pdo, string $ipHash): bool {
    $st = $pdo->prepare("SELECT COUNT(*) FROM volunteer_needs WHERE ip_hash = ? AND created_at >= (NOW() - INTERVAL 1 DAY)");
    $st->execute([$ipHash]);
    return (int)$st->fetchColumn() < VL_PER_DAY;
}

/** Public row (never contact details, never IP). */
function vl_public_row(array $r): array {
    return [
        'id' => (int)$r['id'],
        'org' => (string)$r['org_name'],
        'town' => (string)$r['town'],
        'type' => (string)$r['vtype'],
        'what' => (string)$r['description'],
        'kind' => (string)$r['when_kind'] === 'date' ? 'date' : 'ongoing',
        'date' => $r['event_date'] ? (string)$r['event_date'] : '',
        'time' => (string)($r['event_time'] ?? ''),
        'url' => (string)$r['link'],
    ];
}

function vl_admin_row(array $r): array {
    return vl_public_row($r) + [
        'status' => (string)$r['status'],
        'hold_reason' => (string)($r['hold_reason'] ?? ''),
        'verify_note' => (string)($r['verify_note'] ?? ''),
        'contact_name' => (string)($r['contact_name'] ?? ''),
        'contact_email' => (string)($r['contact_email'] ?? ''),
        'is_test' => (int)($r['is_test'] ?? 0) === 1,
        'created_at' => (string)$r['created_at'],
    ];
}

/** Published, still-current rows: dated ones drop after their date (Central), newest ongoing first. */
function vl_live_rows(PDO $pdo): array {
    $today = poll_now()->format('Y-m-d');
    $st = $pdo->prepare("SELECT * FROM volunteer_needs WHERE status = 'published' AND is_test = 0
        AND (when_kind = 'ongoing' OR event_date IS NULL OR event_date >= ?) ORDER BY published_at DESC, id DESC LIMIT 300");
    $st->execute([$today]);
    return array_map('vl_public_row', $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
}

function vl_json_path(): string {
    return dirname(__DIR__) . '/data/volunteer-community.json';
}

function vl_write_json(PDO $pdo): int {
    $rows = vl_live_rows($pdo);
    $payload = json_encode(['updated' => poll_now()->format(DATE_ATOM), 'items' => $rows],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
    $path = vl_json_path();
    if (!is_dir(dirname($path))) {
        @mkdir(dirname($path), 0755, true);
    }
    $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (file_put_contents($tmp, (string)$payload, LOCK_EX) === false || !rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('could not write volunteer-community.json');
    }
    @chmod($path, 0644);
    return count($rows);
}

/** Fire-and-forget wake (event volunteer.submitted); once per row, never for TEST rows. */
function vl_queue_webhook(PDO $pdo, int $id): void {
    try {
        aal_webhook_boot();
        $st = $pdo->prepare("SELECT is_test, status FROM volunteer_needs WHERE id = ?");
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row || (int)$row['is_test'] === 1) return;
        $claim = $pdo->prepare("UPDATE volunteer_needs SET webhook_fired_at = ? WHERE id = ? AND webhook_fired_at IS NULL");
        $claim->execute([poll_now()->format('Y-m-d H:i:s'), $id]);
        if ($claim->rowCount() < 1) return;
        $GLOBALS['aal_pending_webhooks'] = (array)($GLOBALS['aal_pending_webhooks'] ?? []);
        $GLOBALS['aal_pending_webhooks'][] = ['event' => 'volunteer.submitted', 'id' => $id, 'status' => (string)$row['status']];
    } catch (Throwable $e) {
        error_log('volunteer webhook queue failed');
    }
}
