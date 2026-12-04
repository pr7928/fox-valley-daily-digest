<?php
/**
 * Shared helpers for the Visitor Guest Book on /visit/.
 * Entries are saved with status "new" and published after a quick screen.
 * Sends no email.
 */
declare(strict_types=1);

require_once __DIR__ . '/askalocal-lib.php'; // poll, submit_clean, webhook plumbing
require_once __DIR__ . '/countries.php'; // GB_COUNTRIES (ISO 3166-1 alpha-2)

const GB_NAME_MAX = 80;
const GB_HOMETOWN_MAX = 80;
const GB_REGION_MAX = 80;
const GB_TITLE_MIN = 5;
const GB_TITLE_MAX = 80;
const GB_BODY_MIN = 50;
const GB_BODY_MAX = 1500;
const GB_PER_DAY = 3;
const GB_BURST_MAX = 5;
const GB_BURST_WINDOW = 3600;
const GB_TOWNS = [
    'batavia' => 'Batavia',
    'geneva' => 'Geneva',
    'st-charles' => 'St. Charles',
];
const GB_REASONS = ['nudity', 'sexual', 'violence', 'political', 'spam', 'hate', 'personal-info', 'other'];
const GB_THANKS = 'Thanks! Your story usually appears within minutes after a quick check.';

function gb_init_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS guestbook_entries (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        display_name VARCHAR(80) NOT NULL,
        hometown VARCHAR(80) NULL,
        towns VARCHAR(64) NOT NULL,
        visit_month CHAR(7) NULL,
        rating TINYINT UNSIGNED NULL,
        title VARCHAR(80) NOT NULL,
        body TEXT NOT NULL,
        ip_hash CHAR(64) NOT NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'new',
        is_test TINYINT(1) NOT NULL DEFAULT 0,
        reject_reason VARCHAR(32) NULL,
        reject_note VARCHAR(240) NULL,
        webhook_fired_at DATETIME NULL DEFAULT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_gb_status (status, created_at),
        KEY idx_gb_ip (ip_hash, created_at),
        KEY idx_gb_test (is_test)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    gb_migrate_country($pdo);
}

/** Add country (ISO alpha-2) and region columns once; existing rows keep NULL. */
function gb_migrate_country(PDO $pdo): void {
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    try {
        $st = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'guestbook_entries' AND COLUMN_NAME IN ('country','region')");
        $have = $st ? $st->fetchAll(PDO::FETCH_COLUMN) : [];
        if (!in_array('country', $have, true)) {
            $pdo->exec("ALTER TABLE guestbook_entries ADD COLUMN country CHAR(2) NULL DEFAULT NULL AFTER hometown, ADD KEY idx_gb_country (country)");
        }
        if (!in_array('region', $have, true)) {
            $pdo->exec("ALTER TABLE guestbook_entries ADD COLUMN region VARCHAR(80) NULL DEFAULT NULL AFTER country");
        }
    } catch (Throwable $e) {
        error_log('guestbook country migration failed: ' . $e->getMessage());
    }
}

/** Validate an ISO alpha-2 code (or exact country name) against the list; '' when absent or unknown. */
function gb_parse_country($raw): string {
    $v = trim((string)$raw);
    if ($v === '') {
        return '';
    }
    $up = strtoupper($v);
    if (strlen($up) === 2 && isset(GB_COUNTRIES[$up])) {
        return $up;
    }
    foreach (GB_COUNTRIES as $code => $name) {
        if (mb_strtolower($name) === mb_strtolower($v)) {
            return $code;
        }
    }
    return '';
}

function gb_flag(string $code): string {
    if (!preg_match('/^[A-Z]{2}$/', $code)) {
        return '';
    }
    return mb_chr(0x1F1E6 + ord($code[0]) - 65, 'UTF-8') . mb_chr(0x1F1E6 + ord($code[1]) - 65, 'UTF-8');
}

/** Published, non-TEST entries grouped by country, most visitors first. */
function gb_country_tally(PDO $pdo): array {
    $st = $pdo->query("SELECT country, COUNT(*) AS n FROM guestbook_entries
        WHERE status = 'published' AND is_test = 0 AND country IS NOT NULL AND country <> ''
        GROUP BY country");
    $out = [];
    foreach (($st ? $st->fetchAll(PDO::FETCH_ASSOC) : []) as $r) {
        $code = strtoupper((string)$r['country']);
        if (!isset(GB_COUNTRIES[$code])) {
            continue;
        }
        $out[] = ['code' => $code, 'name' => GB_COUNTRIES[$code], 'flag' => gb_flag($code), 'count' => (int)$r['n']];
    }
    usort($out, fn($a, $b) => ($b['count'] <=> $a['count']) ?: strcmp($a['name'], $b['name']));
    return $out;
}

function gb_clean(string $v, int $max, bool $multiline = false): string {
    $v = strip_tags($v);
    $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $v) ?? '';
    if ($multiline) {
        $v = preg_replace("/[ \t]+/u", ' ', $v) ?? '';
        $v = preg_replace("/\r\n?/", "\n", $v) ?? '';
        $v = preg_replace("/\n{3,}/", "\n\n", $v) ?? '';
        $v = trim($v);
    } else {
        $v = trim(preg_replace('/\s+/u', ' ', $v) ?? '');
    }
    if (mb_strlen($v) > $max) {
        $v = mb_substr($v, 0, $max);
    }
    return $v;
}

function gb_is_test(string $name, string $title, string $body, string $hometown = ''): bool {
    foreach ([$name, $title, $body, $hometown] as $v) {
        $lower = mb_strtolower(ltrim($v));
        if ($lower === 'test'
            || str_starts_with($lower, 'test:')
            || str_starts_with($lower, 'test :')
            || str_starts_with($lower, '[test]')) {
            return true;
        }
    }
    return false;
}

function gb_parse_towns($raw): array {
    if (is_array($raw)) {
        $parts = $raw;
    } else {
        $parts = preg_split('/[,\s]+/', (string)$raw) ?: [];
    }
    $out = [];
    foreach ($parts as $p) {
        $slug = strtolower(trim((string)$p));
        if (isset(GB_TOWNS[$slug]) && !in_array($slug, $out, true)) {
            $out[] = $slug;
        }
    }
    return $out;
}

function gb_town_labels(array $slugs): array {
    $labels = [];
    foreach ($slugs as $slug) {
        if (isset(GB_TOWNS[$slug])) {
            $labels[] = GB_TOWNS[$slug];
        }
    }
    return $labels;
}

function gb_parse_month(?string $month, ?string $year): ?string {
    $month = trim((string)$month);
    $year = trim((string)$year);
    if ($month === '' && $year === '') {
        return null;
    }
    if (!preg_match('/^(0[1-9]|1[0-2])$/', $month) || !preg_match('/^\d{4}$/', $year)) {
        return null;
    }
    $y = (int)$year;
    $nowY = (int)poll_now()->format('Y');
    if ($y < $nowY - 10 || $y > $nowY) {
        return null;
    }
    return sprintf('%04d-%s', $y, $month);
}

function gb_month_label(?string $ym): string {
    if (!$ym || !preg_match('/^(\d{4})-(\d{2})$/', $ym, $m)) {
        return '';
    }
    $names = [
        '01' => 'January', '02' => 'February', '03' => 'March', '04' => 'April',
        '05' => 'May', '06' => 'June', '07' => 'July', '08' => 'August',
        '09' => 'September', '10' => 'October', '11' => 'November', '12' => 'December',
    ];
    $month = $names[$m[2]] ?? '';
    return $month !== '' ? $month . ' ' . $m[1] : '';
}

function gb_parse_rating($raw): ?int {
    if ($raw === '' || $raw === null) {
        return null;
    }
    if (!is_numeric($raw)) {
        return null;
    }
    $n = (int)$raw;
    return ($n >= 1 && $n <= 5) ? $n : null;
}

function gb_has_url(string $s): bool {
    return function_exists('submit_url_count') ? submit_url_count($s) > 0 : (bool)preg_match('~https?://|www\.~i', $s);
}

function gb_public_entry(array $r): array {
    $slugs = gb_parse_towns((string)($r['towns'] ?? ''));
    $rating = isset($r['rating']) && $r['rating'] !== null && $r['rating'] !== '' ? (int)$r['rating'] : null;
    $month = (string)($r['visit_month'] ?? '');
    $cc = strtoupper((string)($r['country'] ?? ''));
    if (!isset(GB_COUNTRIES[$cc])) {
        $cc = '';
    }
    return [
        'id' => (int)$r['id'],
        'name' => (string)$r['display_name'],
        'hometown' => (string)($r['hometown'] ?? ''),
        'country' => $cc,
        'country_name' => $cc !== '' ? GB_COUNTRIES[$cc] : '',
        'country_flag' => gb_flag($cc),
        'region' => (string)($r['region'] ?? ''),
        'towns' => $slugs,
        'town_labels' => gb_town_labels($slugs),
        'visit_month' => $month,
        'visit_month_label' => gb_month_label($month !== '' ? $month : null),
        'rating' => $rating,
        'title' => (string)$r['title'],
        'body' => (string)$r['body'],
        'created_at' => (string)$r['created_at'],
    ];
}

function gb_admin_entry(array $r): array {
    $pub = gb_public_entry($r);
    $blob = (string)$r['display_name'] . ' ' . (string)($r['hometown'] ?? '') . ' ' . (string)($r['region'] ?? '') . ' ' . (string)$r['title'] . ' ' . (string)$r['body'];
    $pub['status'] = (string)$r['status'];
    $pub['is_test'] = (int)($r['is_test'] ?? 0) === 1;
    $pub['reject_reason'] = (string)($r['reject_reason'] ?? '');
    $pub['reject_note'] = (string)($r['reject_note'] ?? '');
    $pub['has_url'] = gb_has_url($blob);
    $pub['webhook_fired_at'] = (string)($r['webhook_fired_at'] ?? '');
    return $pub;
}

function gb_live_entries(PDO $pdo, int $limit = 200): array {
    $limit = max(1, min(500, $limit));
    $st = $pdo->prepare("SELECT id, display_name, hometown, country, region, towns, visit_month, rating, title, body, created_at
        FROM guestbook_entries WHERE status = 'published' ORDER BY created_at DESC, id DESC LIMIT {$limit}");
    $st->execute();
    return array_map('gb_public_entry', $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
}

/**
 * Queue one fire-and-forget wake for a new, unscreened entry (event guestbook.submitted).
 * At most one POST per entry (claimed in webhook_fired_at), never for TEST entries,
 * sent after the visitor's response is finished. Never throws.
 */
function gb_queue_webhook(PDO $pdo, int $id): void {
    try {
        aal_webhook_boot();
        if ($id <= 0) {
            return;
        }
        $st = $pdo->prepare("SELECT id, is_test FROM guestbook_entries WHERE id = ? AND status = 'new'");
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row || (int)$row['is_test'] === 1) {
            return;
        }
        $claim = $pdo->prepare("UPDATE guestbook_entries SET webhook_fired_at = ? WHERE id = ? AND status = 'new' AND webhook_fired_at IS NULL");
        $claim->execute([poll_now()->format('Y-m-d H:i:s'), $id]);
        if ($claim->rowCount() < 1) {
            return;
        }
        if (!isset($GLOBALS['aal_pending_webhooks']) || !is_array($GLOBALS['aal_pending_webhooks'])) {
            $GLOBALS['aal_pending_webhooks'] = [];
        }
        $GLOBALS['aal_pending_webhooks'][] = ['event' => 'guestbook.submitted', 'id' => $id];
    } catch (Throwable $e) {
        error_log('guestbook webhook queue failed');
    }
}

function gb_rate_ok(PDO $pdo, string $ipHash, int $maxPerDay): bool {
    $st = $pdo->prepare("SELECT COUNT(*) FROM guestbook_entries WHERE ip_hash = ? AND created_at >= (NOW() - INTERVAL 1 DAY)");
    $st->execute([$ipHash]);
    return (int)$st->fetchColumn() < $maxPerDay;
}
