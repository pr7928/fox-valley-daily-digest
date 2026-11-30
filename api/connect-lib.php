<?php
/**
 * Shared helpers for Let's Connect get-together listings.
 * Uses the poll database and config (outside public_html). Sends no email.
 */
declare(strict_types=1);
require_once __DIR__ . '/submit-lib.php';

const CONNECT_CATEGORIES = [
    'walking-running' => 'Walking & running',
    'biking' => 'Biking',
    'book-club' => 'Book club',
    'games-trivia' => 'Games & trivia',
    'coffee' => 'Coffee & conversation',
    'volunteering' => 'Volunteering',
    'arts-crafts' => 'Arts & crafts',
    'music' => 'Music',
    'outdoors' => 'Outdoors & nature',
    'food' => 'Food & dining',
    'parents-kids' => 'Parents & kids',
    'seniors' => 'Seniors',
    'fitness' => 'Fitness',
    'other' => 'Other',
];
const CONNECT_CITIES = [
    'batavia' => 'Batavia',
    'geneva' => 'Geneva',
    'st-charles' => 'St. Charles',
    'all' => 'All three towns',
];
const CONNECT_WHEN = [
    'datetime' => 'A specific date & time',
    'recurring' => 'Recurring',
    'flexible' => 'Flexible',
];
const CONNECT_SIZES = [
    '2-4' => '2–4 people',
    '5-10' => '5–10 people',
    '10-plus' => '10 or more',
    'any' => 'Any size',
];
const CONNECT_DESC_MAX = 400;
const CONNECT_OPEN_DAYS = 90;
const CONNECT_DAILY_AUTOPUBLISH = 25;

function connect_init_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS connect_posts (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(140) NOT NULL,
        title_key VARCHAR(140) NOT NULL,
        category VARCHAR(40) NOT NULL,
        city VARCHAR(16) NOT NULL,
        place VARCHAR(200) NOT NULL,
        when_kind VARCHAR(16) NOT NULL,
        starts_at DATETIME NULL,
        when_note VARCHAR(200) NULL,
        group_size VARCHAR(40) NOT NULL,
        description VARCHAR(420) NOT NULL,
        organizer VARCHAR(80) NOT NULL,
        join_link VARCHAR(400) NULL,
        email VARCHAR(254) NOT NULL,
        ip_hash CHAR(64) NOT NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'held',
        hold_reason VARCHAR(255) NULL,
        report_count INT UNSIGNED NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_cn_status (status, when_kind, starts_at),
        KEY idx_cn_title (title_key),
        KEY idx_cn_ip (ip_hash, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/** True if the text looks like it contains an email or phone number. */
function connect_has_contact(string $s): bool {
    if (preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $s)) {
        return true;
    }
    if (preg_match('/(?:\+?1[\s.\-]?)?(?:\(?\d{3}\)?[\s.\-]*)\d{3}[\s.\-]?\d{4}\b/', $s)) {
        return true;
    }
    return false;
}

/** Strip emails and phone numbers from public-facing text. */
function connect_strip_contacts(string $s): string {
    $s = preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '', $s) ?? $s;
    $s = preg_replace('/(?:\+?1[\s.\-]?)?(?:\(?\d{3}\)?[\s.\-]*)\d{3}[\s.\-]?\d{4}\b/', '', $s) ?? $s;
    $s = preg_replace('/\s+/u', ' ', $s) ?? $s;
    return trim($s, " \t\n\r\0\x0B,;/|-");
}

/**
 * Returns reasons to hold (empty list = clean, auto-publish).
 * Reuses the submit form's banned-word, caps, link, and flood heuristics.
 */
function connect_screen(PDO $pdo, array $p, DateTimeImmutable $now): array {
    $why = [];
    $text = $p['title'] . ' ' . $p['description'] . ' ' . $p['place'] . ' ' . $p['organizer'] . ' ' . ($p['when_note'] ?? '');
    $lower = ' ' . mb_strtolower($text) . ' ';
    foreach (SUBMIT_BANNED as $w) {
        if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($w, '/') . '(?![\p{L}\p{N}])/u', $lower)) {
            $why[] = 'banned word';
            break;
        }
    }
    if (submit_url_count($p['title'] . ' ' . $p['organizer']) > 0) {
        $why[] = 'link in title/name';
    }
    if (submit_url_count($p['description'] . ' ' . $p['place'] . ' ' . ($p['when_note'] ?? '')) > 1) {
        $why[] = 'too many links in text';
    }
    $titleNoTest = preg_replace('/^\s*(test:|\[test\])\s*/i', '', $p['title']) ?? $p['title'];
    if (submit_caps_ratio($titleNoTest) > 0.7 || submit_caps_ratio($p['description']) > 0.6) {
        $why[] = 'all caps';
    }
    if (preg_match('/(.)\1{5,}|[!?$]{3,}/u', $text)) {
        $why[] = 'repeated characters';
    }
    $letters = preg_replace('/[^\p{L}]/u', '', $text) ?? '';
    $latin = preg_replace('/[^\p{Latin}]/u', '', $letters) ?? '';
    if (mb_strlen($letters) > 20 && mb_strlen($latin) / max(1, mb_strlen($letters)) < 0.7) {
        $why[] = 'mostly non-Latin text';
    }
    if (($p['join_link'] ?? '') !== '') {
        $host = strtolower((string)parse_url($p['join_link'], PHP_URL_HOST));
        foreach (SUBMIT_BAD_HOSTS as $bad) {
            if ($host === $bad || str_ends_with($host, '.' . $bad)) {
                $why[] = 'link host not allowed';
                break;
            }
        }
    }
    if (preg_match('~tricitiescentral~i', $text)) {
        $why[] = 'competitor content';
    }
    if (!empty($p['had_contact'])) {
        $why[] = 'contact info in public text';
    }
    if ($p['when_kind'] === 'datetime' && $p['starts_at'] instanceof DateTimeImmutable) {
        if ($p['starts_at'] < $now->modify('-1 hour')) {
            $why[] = 'date in the past';
        } elseif ($p['starts_at'] > $now->modify('+400 days')) {
            $why[] = 'date too far ahead';
        }
    }
    $dup = $pdo->prepare("SELECT id FROM connect_posts WHERE title_key = ? AND status IN ('published','held') AND created_at >= (NOW() - INTERVAL 60 DAY) LIMIT 1");
    $dup->execute([$p['title_key']]);
    if ($dup->fetchColumn()) {
        $why[] = 'duplicate title';
    }
    $flood = (int)$pdo->query("SELECT COUNT(*) FROM connect_posts WHERE status = 'published' AND created_at >= (NOW() - INTERVAL 1 DAY)")->fetchColumn();
    if ($flood >= CONNECT_DAILY_AUTOPUBLISH) {
        $why[] = 'daily auto-publish limit';
    }
    return array_values(array_unique($why));
}

/** Public fields only: never email, never raw contact details. */
function connect_public_row(array $r): array {
    $starts = $r['starts_at'] ? str_replace(' ', 'T', (string)$r['starts_at']) : '';
    return [
        'id' => (int)$r['id'],
        'title' => connect_strip_contacts((string)$r['title']),
        'category' => (string)$r['category'],
        'city' => (string)$r['city'],
        'place' => connect_strip_contacts((string)($r['place'] ?? '')),
        'when_kind' => (string)$r['when_kind'],
        'starts' => $starts,
        'when_note' => connect_strip_contacts((string)($r['when_note'] ?? '')),
        'group_size' => (string)$r['group_size'],
        'description' => connect_strip_contacts((string)$r['description']),
        'organizer' => connect_strip_contacts((string)$r['organizer']),
        'join_link' => (string)($r['join_link'] ?? ''),
        'posted' => substr((string)$r['created_at'], 0, 10),
    ];
}

/** Published, not expired rows (public fields only). Dated items drop off at the end of their day. */
function connect_live_rows(PDO $pdo, DateTimeImmutable $now): array {
    $today = $now->format('Y-m-d') . ' 00:00:00';
    $openCut = $now->modify('-' . CONNECT_OPEN_DAYS . ' days')->format('Y-m-d H:i:s');
    $stmt = $pdo->prepare("SELECT * FROM connect_posts WHERE status = 'published'
        AND (
            (when_kind = 'datetime' AND starts_at IS NOT NULL AND starts_at >= ?)
            OR (when_kind IN ('recurring','flexible') AND created_at >= ?)
        )
        ORDER BY CASE when_kind WHEN 'datetime' THEN 0 ELSE 1 END,
                 starts_at ASC, created_at DESC
        LIMIT 400");
    $stmt->execute([$today, $openCut]);
    return array_map('connect_public_row', $stmt->fetchAll());
}

function connect_json_path(): string {
    $doc = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    $base = $doc !== '' ? $doc : dirname(__DIR__);
    return $base . '/data/connect.json';
}

/** Rewrite /data/connect.json atomically. Returns the row count. */
function connect_write_json(PDO $pdo): int {
    $now = poll_now();
    $rows = connect_live_rows($pdo, $now);
    $payload = json_encode(['updated' => $now->format(DATE_ATOM), 'items' => $rows], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
    $path = connect_json_path();
    if (!is_dir(dirname($path))) {
        @mkdir(dirname($path), 0755, true);
    }
    $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (file_put_contents($tmp, (string)$payload, LOCK_EX) === false || !rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('could not write connect.json');
    }
    @chmod($path, 0644);
    return count($rows);
}
