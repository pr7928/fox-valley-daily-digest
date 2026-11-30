<?php
/**
 * Shared helpers for Local Jobs listings.
 * Uses the poll database and config (outside public_html). Sends no email.
 */
declare(strict_types=1);
require_once __DIR__ . '/submit-lib.php';

const JOBS_CITIES = [
    'batavia' => 'Batavia',
    'geneva' => 'Geneva',
    'st-charles' => 'St. Charles',
];
const JOBS_TYPES = [
    'full-time' => 'Full-time',
    'part-time' => 'Part-time',
    'seasonal' => 'Seasonal',
    'internship' => 'Internship',
];
const JOBS_APPLY = [
    'link' => 'Apply online',
    'in-person' => 'Apply in person',
];
const JOBS_HIGHLIGHT_MAX = 160;
const JOBS_EXPIRE_DAYS = 30;
const JOBS_DAILY_AUTOPUBLISH = 25;

const JOBS_OUT_OF_AREA = [
    'chicago', 'naperville', 'aurora', 'north aurora', 'elgin', 'south elgin',
    'wheaton', 'schaumburg', 'rockford', 'joliet', 'evanston', 'oak park',
    'dekalb', 'de kalb', 'milwaukee', 'indianapolis', 'west chicago',
    'carol stream', 'glen ellyn', 'lombard', 'downers grove', 'bolingbrook',
    'oswego', 'yorkville', 'montgomery', 'plainfield', 'hoffman estates',
    'nationwide', 'work from anywhere', 'any city', 'remote only', 'remote-only',
];

const JOBS_FEE_PHRASES = [
    'application fee', 'apply fee', 'processing fee', 'listing fee', 'pay to apply',
    'payment to apply', 'fee to apply', 'send payment', 'wire transfer', 'western union',
    'gift card', 'training fee', 'starter kit', 'registration fee', 'recruitment fee',
    'upfront fee', 'pay us', 'send money', 'cash app', 'venmo to apply', 'zelle to apply',
    'pay for the application', 'purchase a kit', 'buy a starter',
];

function jobs_init_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS job_posts (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        employer VARCHAR(120) NOT NULL,
        title VARCHAR(140) NOT NULL,
        title_key VARCHAR(140) NOT NULL,
        city VARCHAR(16) NOT NULL,
        job_type VARCHAR(20) NOT NULL,
        pay VARCHAR(80) NULL,
        highlight VARCHAR(180) NOT NULL,
        apply_kind VARCHAR(16) NOT NULL,
        apply_link VARCHAR(400) NULL,
        apply_address VARCHAR(200) NULL,
        email VARCHAR(254) NOT NULL,
        ip_hash CHAR(64) NOT NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'held',
        hold_reason VARCHAR(255) NULL,
        report_count INT UNSIGNED NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_job_status (status, created_at),
        KEY idx_job_title (title_key),
        KEY idx_job_ip (ip_hash, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function jobs_has_contact(string $s): bool {
    if (preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $s)) {
        return true;
    }
    if (preg_match('/(?:\+?1[\s.\-]?)?(?:\(?\d{3}\)?[\s.\-]*)\d{3}[\s.\-]?\d{4}\b/', $s)) {
        return true;
    }
    return false;
}

function jobs_strip_contacts(string $s): string {
    $s = preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '', $s) ?? $s;
    $s = preg_replace('/(?:\+?1[\s.\-]?)?(?:\(?\d{3}\)?[\s.\-]*)\d{3}[\s.\-]?\d{4}\b/', '', $s) ?? $s;
    $s = preg_replace('/\s+/u', ' ', $s) ?? $s;
    return trim($s, " \t\n\r\0\x0B,;/|-");
}

function jobs_out_of_area(string $text): bool {
    $lower = ' ' . mb_strtolower($text) . ' ';
    // Don't treat "St. Charles" / "Fox Valley" / "Kane County" / the three towns as out of area.
    $lower = preg_replace('/\b(st\.?\s*charles|batavia|geneva|fox valley|tri-?cit(?:y|ies)|kane county)\b/u', ' ', $lower) ?? $lower;
    foreach (JOBS_OUT_OF_AREA as $w) {
        if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($w, '/') . '(?![\p{L}\p{N}])/u', $lower)) {
            return true;
        }
    }
    return false;
}

/**
 * Returns reasons to hold (empty list = clean, auto-publish).
 */
function jobs_screen(PDO $pdo, array $p, DateTimeImmutable $now): array {
    $why = [];
    $text = $p['employer'] . ' ' . $p['title'] . ' ' . $p['highlight'] . ' ' . ($p['pay'] ?? '') . ' ' . ($p['apply_address'] ?? '');
    $lower = ' ' . mb_strtolower($text) . ' ';
    foreach (SUBMIT_BANNED as $w) {
        if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($w, '/') . '(?![\p{L}\p{N}])/u', $lower)) {
            $why[] = 'banned word';
            break;
        }
    }
    foreach (JOBS_FEE_PHRASES as $w) {
        if (str_contains($lower, $w)) {
            $why[] = 'fee or payment request';
            break;
        }
    }
    if (preg_match('/work from home/i', $lower) && preg_match('/(earn|make money|\$\$\$|guaranteed income|get rich)/i', $lower)) {
        $why[] = 'work from home earn offer';
    }
    if (preg_match('/\b(crypto|bitcoin|ethereum|usdt|nft)\b/i', $lower)) {
        $why[] = 'crypto';
    }
    $employer = trim((string)$p['employer']);
    if ($employer === '' || preg_match('/^(n\/?a|none|unknown|\.|-+)$/i', $employer)) {
        $why[] = 'missing employer';
    }
    if (jobs_out_of_area($text)) {
        $why[] = 'out-of-area location';
    }
    if (submit_url_count($p['title'] . ' ' . $p['employer']) > 0) {
        $why[] = 'link in title/employer';
    }
    if (submit_url_count($p['highlight'] . ' ' . ($p['apply_address'] ?? '') . ' ' . ($p['pay'] ?? '')) > 1) {
        $why[] = 'too many links in text';
    }
    $titleNoTest = preg_replace('/^\s*(test:|\[test\])\s*/i', '', $p['title']) ?? $p['title'];
    if (submit_caps_ratio($titleNoTest) > 0.7 || submit_caps_ratio($p['highlight']) > 0.6) {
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
    if (($p['apply_link'] ?? '') !== '') {
        $host = strtolower((string)parse_url($p['apply_link'], PHP_URL_HOST));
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
    $dup = $pdo->prepare("SELECT id FROM job_posts WHERE title_key = ? AND employer = ? AND status IN ('published','held') AND created_at >= (NOW() - INTERVAL 60 DAY) LIMIT 1");
    $dup->execute([$p['title_key'], $p['employer']]);
    if ($dup->fetchColumn()) {
        $why[] = 'duplicate title';
    }
    $flood = (int)$pdo->query("SELECT COUNT(*) FROM job_posts WHERE status = 'published' AND created_at >= (NOW() - INTERVAL 1 DAY)")->fetchColumn();
    if ($flood >= JOBS_DAILY_AUTOPUBLISH) {
        $why[] = 'daily auto-publish limit';
    }
    return array_values(array_unique($why));
}

function jobs_public_row(array $r): array {
    return [
        'id' => (int)$r['id'],
        'employer' => jobs_strip_contacts((string)$r['employer']),
        'title' => jobs_strip_contacts((string)$r['title']),
        'city' => (string)$r['city'],
        'job_type' => (string)$r['job_type'],
        'pay' => jobs_strip_contacts((string)($r['pay'] ?? '')),
        'highlight' => jobs_strip_contacts((string)$r['highlight']),
        'apply_kind' => (string)$r['apply_kind'],
        'apply_link' => (string)($r['apply_link'] ?? ''),
        'apply_address' => jobs_strip_contacts((string)($r['apply_address'] ?? '')),
        'posted' => substr((string)$r['created_at'], 0, 10),
    ];
}

function jobs_live_rows(PDO $pdo, DateTimeImmutable $now): array {
    $cut = $now->modify('-' . JOBS_EXPIRE_DAYS . ' days')->format('Y-m-d H:i:s');
    $stmt = $pdo->prepare("SELECT * FROM job_posts WHERE status = 'published' AND created_at >= ? ORDER BY created_at DESC LIMIT 400");
    $stmt->execute([$cut]);
    return array_map('jobs_public_row', $stmt->fetchAll());
}

function jobs_json_path(): string {
    $doc = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    $base = $doc !== '' ? $doc : dirname(__DIR__);
    return $base . '/data/jobs.json';
}

function jobs_write_json(PDO $pdo): int {
    $now = poll_now();
    $rows = jobs_live_rows($pdo, $now);
    $payload = json_encode(['updated' => $now->format(DATE_ATOM), 'items' => $rows], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
    $path = jobs_json_path();
    if (!is_dir(dirname($path))) {
        @mkdir(dirname($path), 0755, true);
    }
    $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (file_put_contents($tmp, (string)$payload, LOCK_EX) === false || !rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('could not write jobs.json');
    }
    @chmod($path, 0644);
    return count($rows);
}
