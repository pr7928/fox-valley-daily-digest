<?php
/**
 * Shared helpers for Spin the Wheel "Suggest a Restaurant" (/games/dinner/).
 * Suggestions are queued (status "new") and never added to the wheel automatically.
 * Sends no email. Wakes the reader-submissions routine (event restaurant.suggested).
 */
declare(strict_types=1);

require_once __DIR__ . '/askalocal-lib.php'; // poll, submit_clean, SUBMIT_BANNED, webhook plumbing

const RS_NAME_MAX = 100;
const RS_ADDR_MAX = 160;
const RS_CUISINE_MAX = 60;
const RS_URL_MAX = 300;
const RS_WHY_MAX = 300;
const RS_SUBMITTER_MAX = 80;
const RS_EMAIL_MAX = 120;
const RS_PER_DAY = 5;
const RS_BURST_MAX = 6;
const RS_BURST_WINDOW = 3600;
const RS_TOWNS = ['batavia' => 'Batavia', 'geneva' => 'Geneva', 'st-charles' => 'St. Charles'];
const RS_REASONS = ['not-restaurant', 'closed', 'outside-area', 'duplicate', 'chain', 'inappropriate', 'spam', 'other'];
const RS_THANKS = "Thanks! We'll check it out and add it to the wheel.";
const RS_POLITICAL = ['trump', 'biden', 'harris', 'maga', 'democrat', 'democrats', 'republican', 'republicans',
    'liberal', 'liberals', 'conservative', 'conservatives', 'election', 'vote for', 'gop', 'socialist', 'communist', 'abortion'];
const RS_ADULT = ['nude', 'nudes', 'naked', 'nudity', 'porn', 'xxx', 'strip club', 'onlyfans', 'sex', 'sexy', 'topless'];

function rs_init_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS restaurant_suggestions (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(100) NOT NULL,
        town VARCHAR(16) NOT NULL,
        address VARCHAR(160) NULL,
        cuisine VARCHAR(60) NULL,
        url VARCHAR(300) NULL,
        why VARCHAR(300) NULL,
        submitter_name VARCHAR(80) NULL,
        submitter_email VARCHAR(120) NULL,
        ip_hash CHAR(64) NOT NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'new',
        is_test TINYINT(1) NOT NULL DEFAULT 0,
        reject_reason VARCHAR(32) NULL,
        reject_note VARCHAR(240) NULL,
        verify_note VARCHAR(400) NULL,
        webhook_fired_at DATETIME NULL DEFAULT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_rs_status (status, created_at),
        KEY idx_rs_ip (ip_hash, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function rs_clean(string $v, int $max): string {
    $v = strip_tags($v);
    $v = preg_replace('/[\x00-\x1F\x7F]/u', ' ', $v) ?? '';
    $v = trim(preg_replace('/\s+/u', ' ', $v) ?? '');
    return mb_strlen($v) > $max ? mb_substr($v, 0, $max) : $v;
}

function rs_norm(string $name): string {
    $n = mb_strtolower($name);
    $n = str_replace(['’', "'", '&'], ['', '', ' and '], $n);
    $n = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $n) ?? '';
    $n = preg_replace('/^the\s+|\s+(restaurant|bar and grill|grill|cafe|kitchen|tavern|pub)$/u', '', trim($n)) ?? $n;
    return trim(preg_replace('/\s+/u', ' ', $n) ?? '');
}

/** @return array{name:string,town:string}|null wheel entry matching this name (any town). */
function rs_on_wheel(string $name, string $town): ?array {
    $path = dirname(__DIR__) . '/data/dinner-wheel.json';
    $doc = is_file($path) ? json_decode((string)file_get_contents($path), true) : null;
    $want = rs_norm($name);
    if (!is_array($doc) || $want === '') {
        return null;
    }
    $townLabel = RS_TOWNS[$town] ?? '';
    foreach ((array)($doc['restaurants'] ?? []) as $r) {
        if (!is_array($r)) continue;
        if (rs_norm((string)($r['name'] ?? '')) === $want && (string)($r['town'] ?? '') === $townLabel) {
            return ['name' => (string)$r['name'], 'town' => (string)$r['town']];
        }
    }
    return null;
}

function rs_word_hit(string $text, array $words): bool {
    $lower = ' ' . mb_strtolower($text) . ' ';
    foreach ($words as $w) {
        if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($w, '/') . '(?![\p{L}\p{N}])/u', $lower)) {
            return true;
        }
    }
    return false;
}

/** Family-friendly screen. Returns an error message or null. */
function rs_screen(string $text): ?string {
    if (rs_word_hit($text, SUBMIT_BANNED) || rs_word_hit($text, RS_ADULT)) {
        return 'Please keep it family friendly. Remove any vulgar or adult wording and try again.';
    }
    if (rs_word_hit($text, RS_POLITICAL)) {
        return 'Please leave politics out of restaurant suggestions and try again.';
    }
    if (preg_match('~tricitiescentral~i', $text)) {
        return 'Please remove that link and try again.';
    }
    return null;
}

function rs_safe_url(string $url): ?string {
    $url = trim($url);
    if ($url === '') return null;
    if (!preg_match('~^https?://~i', $url)) $url = 'https://' . $url;
    if (!filter_var($url, FILTER_VALIDATE_URL)) return null;
    $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
    return in_array($scheme, ['http', 'https'], true) ? $url : null;
}

function rs_is_test(array $vals): bool {
    foreach ($vals as $v) {
        $l = mb_strtolower(ltrim((string)$v));
        if ($l === 'test' || str_starts_with($l, 'test:') || str_starts_with($l, 'test :') || str_starts_with($l, '[test]')) {
            return true;
        }
    }
    return false;
}

function rs_rate_ok(PDO $pdo, string $ipHash): bool {
    $st = $pdo->prepare("SELECT COUNT(*) FROM restaurant_suggestions WHERE ip_hash = ? AND created_at >= (NOW() - INTERVAL 1 DAY)");
    $st->execute([$ipHash]);
    return (int)$st->fetchColumn() < RS_PER_DAY;
}

function rs_admin_row(array $r): array {
    return [
        'id' => (int)$r['id'],
        'name' => (string)$r['name'],
        'town' => RS_TOWNS[(string)$r['town']] ?? (string)$r['town'],
        'address' => (string)($r['address'] ?? ''),
        'cuisine' => (string)($r['cuisine'] ?? ''),
        'url' => (string)($r['url'] ?? ''),
        'why' => (string)($r['why'] ?? ''),
        'submitter_name' => (string)($r['submitter_name'] ?? ''),
        'has_email' => trim((string)($r['submitter_email'] ?? '')) !== '',
        'status' => (string)$r['status'],
        'is_test' => (int)($r['is_test'] ?? 0) === 1,
        'reject_reason' => (string)($r['reject_reason'] ?? ''),
        'verify_note' => (string)($r['verify_note'] ?? ''),
        'created_at' => (string)$r['created_at'],
    ];
}

/** Fire-and-forget wake (event restaurant.suggested); once per row, never for TEST rows. */
function rs_queue_webhook(PDO $pdo, int $id): void {
    try {
        aal_webhook_boot();
        $st = $pdo->prepare("SELECT is_test FROM restaurant_suggestions WHERE id = ? AND status = 'new'");
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row || (int)$row['is_test'] === 1) return;
        $claim = $pdo->prepare("UPDATE restaurant_suggestions SET webhook_fired_at = ? WHERE id = ? AND webhook_fired_at IS NULL");
        $claim->execute([poll_now()->format('Y-m-d H:i:s'), $id]);
        if ($claim->rowCount() < 1) return;
        $GLOBALS['aal_pending_webhooks'] = (array)($GLOBALS['aal_pending_webhooks'] ?? []);
        $GLOBALS['aal_pending_webhooks'][] = ['event' => 'restaurant.suggested', 'id' => $id];
    } catch (Throwable $e) {
        error_log('restaurant suggest webhook queue failed');
    }
}
