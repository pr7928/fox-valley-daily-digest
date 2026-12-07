<?php
/**
 * Real Estate extras: Open Houses and the Local Agent directory, plus the private manage keys
 * shared with the Current Listings board. Sends no email. Same screening as Local Contractors:
 * strictly professional, family friendly, no discriminatory wording; anything flagged is HELD for Paul.
 */
declare(strict_types=1);
require_once __DIR__ . '/realestate-lib.php';

const REX_OH_MAX_DAYS_AHEAD = 45;
const REX_OH_NOTE_MAX = 140;
const REX_AGENT_EXPIRE_DAYS = 365;
const REX_AGENT_BIO_MAX = 200;
const REX_DAILY_AUTOPUBLISH = 25;

function rex_init_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS realestate_openhouses (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        city VARCHAR(16) NOT NULL,
        address VARCHAR(160) NOT NULL,
        starts_at DATETIME NOT NULL,
        ends_at DATETIME NOT NULL,
        price INT UNSIGNED NULL,
        link VARCHAR(400) NULL,
        note VARCHAR(160) NULL,
        agent_name VARCHAR(80) NOT NULL,
        brokerage VARCHAR(80) NULL,
        email VARCHAR(254) NOT NULL,
        manage_hash CHAR(64) NOT NULL,
        ip_hash CHAR(64) NOT NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'held',
        hold_reason VARCHAR(255) NULL,
        report_count INT UNSIGNED NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_oh_live (status, ends_at),
        KEY idx_oh_manage (manage_hash),
        KEY idx_oh_ip (ip_hash, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS realestate_agents (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(80) NOT NULL,
        brokerage VARCHAR(80) NOT NULL,
        towns VARCHAR(60) NOT NULL,
        phone VARCHAR(32) NULL,
        website VARCHAR(400) NULL,
        bio VARCHAR(220) NULL,
        email VARCHAR(254) NOT NULL,
        manage_hash CHAR(64) NOT NULL,
        ip_hash CHAR(64) NOT NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'held',
        hold_reason VARCHAR(255) NULL,
        report_count INT UNSIGNED NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        expires_at DATETIME NOT NULL,
        KEY idx_ag_live (status, expires_at),
        KEY idx_ag_manage (manage_hash),
        KEY idx_ag_ip (ip_hash, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/** Private manage key: "<l|o|a>_<32 hex>". Only its SHA-256 is stored. */
function rex_new_key(string $kind): array {
    $key = $kind . '_' . bin2hex(random_bytes(16));
    return [$key, hash('sha256', $key)];
}

function rex_key_hash(string $key): string {
    return hash('sha256', $key);
}

function rex_manage_url(string $key): string {
    return 'https://foxvalleydailydigest.com/real-estate/manage/?key=' . rawurlencode($key);
}

function rex_clean_link(string $raw): ?string {
    $raw = trim($raw);
    if ($raw === '') {
        return '';
    }
    if (!preg_match('~^https?://~i', $raw)) {
        $raw = 'https://' . $raw;
    }
    $scheme = strtolower((string)parse_url($raw, PHP_URL_SCHEME));
    $host = strtolower((string)parse_url($raw, PHP_URL_HOST));
    if (strlen($raw) > 400 || !filter_var($raw, FILTER_VALIDATE_URL) || !in_array($scheme, ['http', 'https'], true) || !str_contains($host, '.')) {
        return null;
    }
    return $raw;
}

function rex_link_reasons(string $link): array {
    if ($link === '') {
        return [];
    }
    $host = strtolower((string)parse_url($link, PHP_URL_HOST));
    $host = preg_replace('/^www\./', '', $host) ?? $host;
    foreach (SUBMIT_BAD_HOSTS as $bad) {
        if ($host === $bad || str_ends_with($host, '.' . $bad)) {
            return ['link host not allowed'];
        }
    }
    if (preg_match('~tricitiescentral~i', $link)) {
        return ['competitor content'];
    }
    return [];
}

/* ---------------- open houses ---------------- */

function rex_oh_screen(PDO $pdo, array $p): array {
    $why = [];
    try {
        $text = (string)$p['address'] . ' ' . (string)$p['note'] . ' ' . (string)$p['agent_name'] . ' ' . (string)$p['brokerage'];
        $why = realestate_text_reasons(['address' => $p['address'], 'note' => $p['note'], 'agent' => $p['agent_name'], 'brokerage' => $p['brokerage']]);
        $lower = ' ' . mb_strtolower($text) . ' ';
        $why = array_merge($why, realestate_fair_housing_reasons($lower, $text));
        $why = array_merge($why, realestate_scam_reasons($lower));
        $why = array_merge($why, realestate_area_reasons((string)$p['address'], (string)$p['city']));
        $why = array_merge($why, rex_link_reasons((string)($p['link'] ?? '')));
        if (submit_url_count($text) > 0) {
            $why[] = 'link in text';
        }
        if (!empty($p['had_contact'])) {
            $why[] = 'contact info in public text';
        }
        if (submit_caps_ratio((string)$p['note']) > 0.6) {
            $why[] = 'all caps';
        }
        if (preg_match('/(.)\1{5,}|[!?$]{3,}/u', $text)) {
            $why[] = 'repeated characters';
        }
        $flood = (int)$pdo->query("SELECT COUNT(*) FROM realestate_openhouses WHERE status = 'published' AND created_at >= (NOW() - INTERVAL 1 DAY)")->fetchColumn();
        if ($flood >= REX_DAILY_AUTOPUBLISH) {
            $why[] = 'daily auto-publish limit';
        }
    } catch (Throwable $e) {
        error_log('realestate openhouse screen error: ' . get_class($e));
        return ['screening error'];
    }
    return array_values(array_unique($why));
}

function rex_oh_public_row(array $r): array {
    $price = $r['price'] !== null && $r['price'] !== '' ? (int)$r['price'] : 0;
    return [
        'id' => (int)$r['id'],
        'city' => (string)$r['city'],
        'address' => realestate_strip_contacts((string)$r['address']),
        'date' => substr((string)$r['starts_at'], 0, 10),
        'start' => substr((string)$r['starts_at'], 11, 5),
        'end' => substr((string)$r['ends_at'], 11, 5),
        'ends_at' => (string)$r['ends_at'],
        'price_label' => $price > 0 ? '$' . number_format($price) : '',
        'link' => (string)($r['link'] ?? ''),
        'note' => realestate_strip_contacts((string)($r['note'] ?? '')),
        'agent_name' => realestate_strip_contacts((string)$r['agent_name']),
        'brokerage' => realestate_strip_contacts((string)($r['brokerage'] ?? '')),
    ];
}

function rex_oh_live_rows(PDO $pdo, DateTimeImmutable $now): array {
    $stmt = $pdo->prepare("SELECT * FROM realestate_openhouses WHERE status = 'published' AND ends_at >= ? ORDER BY starts_at ASC, id ASC LIMIT 200");
    $stmt->execute([$now->format('Y-m-d H:i:s')]);
    return array_map('rex_oh_public_row', $stmt->fetchAll());
}

/* ---------------- agents ---------------- */

function rex_agent_screen(PDO $pdo, array $p): array {
    $why = [];
    try {
        $text = (string)$p['name'] . ' ' . (string)$p['brokerage'] . ' ' . (string)$p['bio'];
        $why = realestate_text_reasons(['name' => $p['name'], 'brokerage' => $p['brokerage'], 'bio' => $p['bio']]);
        $lower = ' ' . mb_strtolower($text) . ' ';
        $why = array_merge($why, realestate_fair_housing_reasons($lower, $text));
        $why = array_merge($why, realestate_scam_reasons($lower));
        $why = array_merge($why, rex_link_reasons((string)($p['website'] ?? '')));
        if (submit_url_count($text) > 0) {
            $why[] = 'link in text';
        }
        if (!empty($p['had_contact'])) {
            $why[] = 'contact info in public text';
        }
        if (submit_caps_ratio((string)$p['name']) > 0.8 || submit_caps_ratio((string)$p['bio']) > 0.6) {
            $why[] = 'all caps';
        }
        if (preg_match('/(.)\1{5,}|[!?$]{3,}/u', $text)) {
            $why[] = 'repeated characters';
        }
        $dup = $pdo->prepare("SELECT id FROM realestate_agents WHERE name = ? AND brokerage = ? AND status IN ('published','held') AND expires_at >= NOW() LIMIT 1");
        $dup->execute([$p['name'], $p['brokerage']]);
        if ($dup->fetchColumn()) {
            $why[] = 'possible duplicate agent';
        }
        $flood = (int)$pdo->query("SELECT COUNT(*) FROM realestate_agents WHERE status = 'published' AND created_at >= (NOW() - INTERVAL 1 DAY)")->fetchColumn();
        if ($flood >= REX_DAILY_AUTOPUBLISH) {
            $why[] = 'daily auto-publish limit';
        }
    } catch (Throwable $e) {
        error_log('realestate agent screen error: ' . get_class($e));
        return ['screening error'];
    }
    return array_values(array_unique($why));
}

function rex_agent_public_row(array $r): array {
    $towns = array_values(array_filter(explode(',', (string)$r['towns']), static fn ($t) => isset(RE_CITIES[$t])));
    return [
        'id' => (int)$r['id'],
        'name' => realestate_strip_contacts((string)$r['name']),
        'brokerage' => realestate_strip_contacts((string)$r['brokerage']),
        'towns' => $towns,
        'phone' => (string)($r['phone'] ?? ''),
        'website' => (string)($r['website'] ?? ''),
        'bio' => realestate_strip_contacts((string)($r['bio'] ?? '')),
    ];
}

function rex_agent_live_rows(PDO $pdo, DateTimeImmutable $now): array {
    $stmt = $pdo->prepare("SELECT * FROM realestate_agents WHERE status = 'published' AND expires_at >= ? ORDER BY name ASC, id ASC LIMIT 300");
    $stmt->execute([$now->format('Y-m-d H:i:s')]);
    return array_map('rex_agent_public_row', $stmt->fetchAll());
}

/* ---------------- JSON feeds (public fields only; never email) ---------------- */

function rex_data_path(string $file): string {
    $doc = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    $base = $doc !== '' ? $doc : dirname(__DIR__);
    return $base . '/data/' . $file;
}

function rex_write_feed(string $file, array $rows): int {
    $payload = json_encode(['updated' => poll_now()->format(DATE_ATOM), 'items' => $rows], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
    $path = rex_data_path($file);
    if (!is_dir(dirname($path))) {
        @mkdir(dirname($path), 0755, true);
    }
    $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (file_put_contents($tmp, (string)$payload, LOCK_EX) === false || !rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('could not write ' . $file);
    }
    @chmod($path, 0644);
    return count($rows);
}

function rex_write_openhouses(PDO $pdo): int {
    return rex_write_feed('re-openhouses.json', rex_oh_live_rows($pdo, poll_now()));
}

function rex_write_agents(PDO $pdo): int {
    return rex_write_feed('re-agents.json', rex_agent_live_rows($pdo, poll_now()));
}

/** Rewrite whichever feed a manage key belongs to. */
function rex_rewrite_all(PDO $pdo): void {
    try { realestate_write_json($pdo); } catch (Throwable $e) { error_log('re json'); }
    try { rex_write_openhouses($pdo); } catch (Throwable $e) { error_log('re oh json'); }
    try { rex_write_agents($pdo); } catch (Throwable $e) { error_log('re agents json'); }
}
