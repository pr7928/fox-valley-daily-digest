<?php
/**
 * Shared helpers for community event / fundraiser / news tip submissions.
 * Uses the poll database and config (outside public_html). Sends no email.
 */
declare(strict_types=1);
require_once __DIR__ . '/poll-lib.php';

const SUBMIT_KINDS = ['event' => 'Event', 'fundraiser' => 'Fundraiser', 'tip' => 'News tip'];
const SUBMIT_CITIES = ['batavia' => 'Batavia', 'geneva' => 'Geneva', 'st-charles' => 'St. Charles', 'all' => 'All three cities'];
// Slug => [title, page path]. Keep in step with submissions.py SECTIONS.
const SUBMIT_SECTIONS = [
    'city-events' => ['City Events', '/sections/city-events.html'],
    'local-business' => ['Local Business Happenings', '/sections/local-business.html'],
    'schools' => ['School Happenings', '/sections/schools.html'],
    'parks' => ['Park District Happenings', '/sections/parks.html'],
    'library' => ['Library Happenings', '/sections/library.html'],
    'trending-news' => ['Trending News', '/sections/trending-news.html'],
    'impacts' => ['Impacts to Daily Life', '/sections/impacts.html'],
    'city-business' => ['City Business', '/sections/city-business.html'],
    'forest-preserve' => ['Forest Preserve Happenings', '/sections/forest-preserve.html'],
    'attractions' => ['Attractions', '/sections/attractions.html'],
];
const SUBMIT_DESC_MAX = 400;
const SUBMIT_TIP_DAYS = 14;          // tips without a date stay up this long
const SUBMIT_DAILY_AUTOPUBLISH = 25; // flood guard: after this many in 24h, hold the rest

function submit_init_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS community_posts (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        kind VARCHAR(16) NOT NULL,
        section VARCHAR(40) NOT NULL,
        city VARCHAR(16) NOT NULL,
        title VARCHAR(140) NOT NULL,
        title_key VARCHAR(140) NOT NULL,
        starts_at DATETIME NULL,
        location VARCHAR(160) NULL,
        description VARCHAR(420) NOT NULL,
        link VARCHAR(400) NULL,
        org VARCHAR(120) NOT NULL,
        contact_name VARCHAR(80) NOT NULL,
        email VARCHAR(254) NOT NULL,
        ip_hash CHAR(64) NOT NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'held',
        hold_reason VARCHAR(255) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_cp_status (status, starts_at),
        KEY idx_cp_section (section, status),
        KEY idx_cp_title (title_key),
        KEY idx_cp_ip (ip_hash, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/** Plain text only: strip tags, control chars, collapse whitespace. */
function submit_clean(string $v, int $max): string {
    $v = strip_tags($v);
    $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $v) ?? '';
    $v = trim(preg_replace('/\s+/u', ' ', $v) ?? '');
    if (mb_strlen($v) > $max) {
        $v = mb_substr($v, 0, $max);
    }
    return $v;
}

function submit_title_key(string $title): string {
    $t = preg_replace('/^\s*(test:|\[test\])\s*/i', '', $title) ?? $title;
    $t = mb_strtolower($t);
    $t = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $t) ?? $t;
    return mb_substr(trim($t), 0, 140);
}

function submit_caps_ratio(string $s): float {
    $letters = preg_replace('/[^A-Za-z]/', '', $s) ?? '';
    $n = strlen($letters);
    if ($n < 8) {
        return 0.0;
    }
    $upper = strlen(preg_replace('/[^A-Z]/', '', $letters) ?? '');
    return $upper / $n;
}

function submit_url_count(string $s): int {
    return preg_match_all('~(https?://|www\.|\b[a-z0-9-]+\.(com|net|org|info|biz|xyz|io|co|ru|cn|top|click|link)\b)~i', $s);
}

const SUBMIT_BANNED = [
    // profanity / slurs (word-boundary matched, lowercase)
    'fuck', 'fucking', 'shit', 'bitch', 'cunt', 'asshole', 'dick', 'pussy', 'bastard', 'nigger', 'nigga', 'faggot', 'retard', 'whore', 'slut',
    // spam
    'viagra', 'cialis', 'casino', 'betting', 'sportsbook', 'crypto', 'bitcoin', 'btc', 'forex', 'nft', 'porn', 'xxx', 'escort', 'onlyfans',
    'payday loan', 'loan approval', 'work from home', 'make money', 'earn money', 'get rich', 'seo services', 'backlinks', 'weight loss pills',
    'click here', 'buy followers', 'telegram', 'whatsapp me', 'free gift card', 'investment opportunity',
];
const SUBMIT_BAD_HOSTS = ['tricitiescentral.com', 'bit.ly', 'tinyurl.com', 't.co', 'goo.gl', 'ow.ly', 'is.gd', 'buff.ly', 'cutt.ly', 'rebrand.ly', 'shorturl.at', 'rb.gy'];

/**
 * Returns a list of reasons to hold (empty list = clean, auto-publish).
 */
function submit_screen(PDO $pdo, array $p, DateTimeImmutable $now): array {
    $why = [];
    $text = $p['title'] . ' ' . $p['description'] . ' ' . $p['location'] . ' ' . $p['org'];
    $lower = ' ' . mb_strtolower($text) . ' ';
    foreach (SUBMIT_BANNED as $w) {
        if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($w, '/') . '(?![\p{L}\p{N}])/u', $lower)) {
            $why[] = 'banned word';
            break;
        }
    }
    if (submit_url_count($p['title'] . ' ' . $p['org']) > 0) {
        $why[] = 'link in title/org';
    }
    if (submit_url_count($p['description'] . ' ' . $p['location']) > 1) {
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
    if ($p['link'] !== '') {
        $host = strtolower((string)parse_url($p['link'], PHP_URL_HOST));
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
    if ($p['starts_at'] instanceof DateTimeImmutable) {
        if ($p['starts_at'] < $now->modify('-1 hour')) {
            $why[] = 'date in the past';
        } elseif ($p['starts_at'] > $now->modify('+400 days')) {
            $why[] = 'date too far ahead';
        }
    }
    $dup = $pdo->prepare("SELECT id FROM community_posts WHERE title_key = ? AND status IN ('published','held') AND created_at >= (NOW() - INTERVAL 60 DAY) LIMIT 1");
    $dup->execute([$p['title_key']]);
    if ($dup->fetchColumn()) {
        $why[] = 'duplicate title';
    }
    $flood = (int)$pdo->query("SELECT COUNT(*) FROM community_posts WHERE status = 'published' AND created_at >= (NOW() - INTERVAL 1 DAY)")->fetchColumn();
    if ($flood >= SUBMIT_DAILY_AUTOPUBLISH) {
        $why[] = 'daily auto-publish limit';
    }
    return array_values(array_unique($why));
}

function submit_public_row(array $r): array {
    $starts = $r['starts_at'] ? str_replace(' ', 'T', (string)$r['starts_at']) : '';
    return [
        'id' => (int)$r['id'],
        'kind' => (string)$r['kind'],
        'section' => (string)$r['section'],
        'city' => (string)$r['city'],
        'title' => (string)$r['title'],
        'starts' => $starts,
        'location' => (string)($r['location'] ?? ''),
        'description' => (string)$r['description'],
        'link' => (string)($r['link'] ?? ''),
        'org' => (string)$r['org'],
        'posted' => substr((string)$r['created_at'], 0, 10),
    ];
}

/** Published, not expired rows (public fields only). */
function submit_live_rows(PDO $pdo, DateTimeImmutable $now): array {
    $today = $now->format('Y-m-d') . ' 00:00:00';
    $tipCut = $now->modify('-' . SUBMIT_TIP_DAYS . ' days')->format('Y-m-d H:i:s');
    $stmt = $pdo->prepare("SELECT * FROM community_posts WHERE status = 'published'
        AND ((starts_at IS NOT NULL AND starts_at >= ?) OR (starts_at IS NULL AND created_at >= ?))
        ORDER BY (starts_at IS NULL), starts_at ASC, created_at DESC LIMIT 400");
    $stmt->execute([$today, $tipCut]);
    return array_map('submit_public_row', $stmt->fetchAll());
}

function submit_json_path(): string {
    $doc = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    $base = $doc !== '' ? $doc : dirname(__DIR__);
    return $base . '/data/community.json';
}

/** Rewrite /data/community.json atomically. Returns the row count. */
function submit_write_json(PDO $pdo): int {
    $now = poll_now();
    $rows = submit_live_rows($pdo, $now);
    $payload = json_encode(['updated' => $now->format(DATE_ATOM), 'items' => $rows], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
    $path = submit_json_path();
    if (!is_dir(dirname($path))) {
        @mkdir(dirname($path), 0755, true);
    }
    $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (file_put_contents($tmp, (string)$payload, LOCK_EX) === false || !rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('could not write community.json');
    }
    @chmod($path, 0644);
    return count($rows);
}
