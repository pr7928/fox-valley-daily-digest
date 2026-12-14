<?php
/**
 * Shared helpers for the dedicated Comments page (reader comments to the editor).
 * Comments are saved server-side (table reader_comments, status "new") for Paul to review.
 * Nothing is ever published automatically. Sends NO email to the commenter (no auto-reply).
 * The only alert is the site's standard owner alert (ntfy-lib.php: submit@ to Paul, kind/town/status only, no comment text).
 */
declare(strict_types=1);

require_once __DIR__ . '/poll-lib.php';

const RC_FIRST_MAX = 60;
const RC_LAST_MAX = 60;
const RC_EMAIL_MAX = 120;
const RC_URL_MAX = 300;
const RC_MSG_MIN = 10;
const RC_MSG_MAX = 3000;
const RC_PER_DAY = 5;
const RC_BURST_MAX = 6;
const RC_BURST_WINDOW = 3600;
const RC_MIN_FILL_MS = 3000;
const RC_MAX_LINKS = 2;
const RC_THANKS = 'Thank you! Your comment has been received. Paul reads every one.';
const RC_THANKS_SUGGESTION = 'Thank you! Your suggestion has been received. Paul reads every one.';

/** slug => label, the union of both sections. */
const RC_CATEGORIES = [
    'general'      => 'General Feedback',
    'compliment'   => 'Compliment or Kind Words',
    'story-tip'    => 'Story Idea or News Tip',
    'correction'   => 'Correction Request',
    'events'       => 'Events Calendar',
    'newsletter'   => 'Newsletter',
    'restaurants'  => 'Restaurants & Dining',
    'deals'        => 'Shop Local & Deals',
    'sports'       => 'Sports',
    'polls'        => 'Weekly Polls',
    'photos'       => 'Photo Gallery & Contest',
    'games'        => 'Games & Trivia',
    'music'        => 'Music Teachers',
    'contractors'  => 'Contractors & Business Listings',
    'advertising'  => 'Advertising & Sponsorship',
    'website-bug'  => 'Website Problem or Bug Report',
    'accessibility'=> 'Accessibility',
    'new-feature'  => 'New Feature or Tool',
    'coverage'     => 'Coverage We Should Add',
    'design'       => 'Design or Layout Improvement',
    'other'        => 'Something Else',
];
/** The two sections of the page. type => dropdown slugs, in display order. */
const RC_TYPES = ['comment', 'suggestion'];
const RC_TYPE_LABELS = ['comment' => 'Comments & Critique', 'suggestion' => 'Suggestions & Improvements'];
const RC_TYPE_CATS = [
    'comment' => ['general', 'compliment', 'correction', 'events', 'newsletter', 'restaurants', 'deals', 'sports', 'polls', 'photos', 'games', 'music', 'contractors', 'website-bug', 'accessibility', 'other'],
    'suggestion' => ['story-tip', 'new-feature', 'coverage', 'events', 'newsletter', 'restaurants', 'deals', 'sports', 'games', 'music', 'contractors', 'design', 'accessibility', 'advertising', 'other'],
];
/** Always in this order. */
const RC_TOWNS = ['batavia' => 'Batavia', 'geneva' => 'Geneva', 'st-charles' => 'St. Charles', 'other' => 'Other'];

function rc_init_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS reader_comments (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        first_name VARCHAR(60) NOT NULL,
        last_name VARCHAR(60) NOT NULL DEFAULT '',
        email VARCHAR(120) NOT NULL,
        type VARCHAR(12) NOT NULL DEFAULT 'comment',
        category VARCHAR(24) NOT NULL,
        town VARCHAR(16) NULL,
        page_url VARCHAR(300) NULL,
        message TEXT NOT NULL,
        publish_ok TINYINT(1) NOT NULL DEFAULT 0,
        reply_ok TINYINT(1) NOT NULL DEFAULT 0,
        ip_hash CHAR(64) NOT NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'new',
        is_test TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_rc_status (status, created_at),
        KEY idx_rc_ip (ip_hash, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // Upgrade a table created before the type column (comment vs suggestion) existed.
    $has = $pdo->query("SHOW COLUMNS FROM reader_comments LIKE 'type'");
    if ($has && !$has->fetch()) {
        $pdo->exec("ALTER TABLE reader_comments ADD COLUMN type VARCHAR(12) NOT NULL DEFAULT 'comment' AFTER email");
    }
}

function rc_clean(string $v, int $max, bool $multiline = false): string {
    $v = strip_tags($v);
    if ($multiline) {
        $v = str_replace(["\r\n", "\r"], "\n", $v);
        $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', ' ', $v) ?? '';
        $v = preg_replace("/[ \t]+/u", ' ', $v) ?? '';
        $v = trim(preg_replace("/\n{3,}/", "\n\n", $v) ?? '');
    } else {
        $v = preg_replace('/[\x00-\x1F\x7F]/u', ' ', $v) ?? '';
        $v = trim(preg_replace('/\s+/u', ' ', $v) ?? '');
    }
    return mb_strlen($v) > $max ? mb_substr($v, 0, $max) : $v;
}

/** A site path ("/events/") or an http(s) URL, else null. */
function rc_safe_page(string $url): ?string {
    $url = trim($url);
    if ($url === '') return null;
    if ($url[0] === '/' && !str_starts_with($url, '//')) return $url;
    if (!preg_match('~^https?://~i', $url)) $url = 'https://' . $url;
    if (!filter_var($url, FILTER_VALIDATE_URL)) return null;
    return in_array(strtolower((string)parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true) ? $url : null;
}

function rc_is_test(array $vals): bool {
    foreach ($vals as $v) {
        $l = mb_strtolower(ltrim((string)$v));
        if ($l === 'test' || str_starts_with($l, 'test:') || str_starts_with($l, '[test]')) return true;
    }
    return false;
}

function rc_rate_ok(PDO $pdo, string $ipHash): bool {
    $st = $pdo->prepare('SELECT COUNT(*) FROM reader_comments WHERE ip_hash = ? AND created_at >= (NOW() - INTERVAL 1 DAY)');
    $st->execute([$ipHash]);
    return (int)$st->fetchColumn() < RC_PER_DAY;
}

function rc_admin_row(array $r): array {
    return [
        'id' => (int)$r['id'],
        'first_name' => (string)$r['first_name'],
        'last_name' => (string)$r['last_name'],
        'email' => (string)$r['email'],
        'type' => (string)($r['type'] ?? 'comment'),
        'category' => RC_CATEGORIES[(string)$r['category']] ?? (string)$r['category'],
        'town' => RC_TOWNS[(string)($r['town'] ?? '')] ?? '',
        'page_url' => (string)($r['page_url'] ?? ''),
        'message' => (string)$r['message'],
        'may_publish_first_name_and_town' => (int)$r['publish_ok'] === 1,
        'wants_reply' => (int)$r['reply_ok'] === 1,
        'status' => (string)$r['status'],
        'is_test' => (int)($r['is_test'] ?? 0) === 1,
        'created_at' => (string)$r['created_at'],
    ];
}
