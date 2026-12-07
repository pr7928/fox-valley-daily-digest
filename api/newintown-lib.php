<?php
/**
 * Shared helpers for "Just Opened? Tell Us" (New in Town: /new-in-town/#just-opened).
 * A business owner tells us about a business that opened in Batavia, Geneva or St. Charles in the last 90 days.
 * A submission is stored as:
 *   new  = screened clean; waits for the reader-submissions routine to verify that the business is real, open and in
 *          one of the three towns (then `new_in_town.py approve`) or to hold it and report it to Paul.
 *   held = the family-friendly screen flagged it (vulgar, political, nude, violent, spam); reported to Paul.
 * Only status "published" rows are public, and never the contact email or name. Sends no email.
 * Wakes the reader-submissions routine (event newintown.submitted).
 * Reuses the Volunteer form's helpers (clean text, word screen, safe URL, TEST detection).
 */
declare(strict_types=1);

require_once __DIR__ . '/volunteer-lib.php';

const NIT_NAME_MAX = 100;
const NIT_DESC_MAX = 300;
const NIT_URL_MAX = 300;
const NIT_EMAIL_MAX = 120;
const NIT_ADDR_MAX = 160;
const NIT_PER_DAY = 3;
const NIT_BURST_MAX = 5;
const NIT_BURST_WINDOW = 3600;
const NIT_ROLL_OFF_DAYS = 90;
const NIT_TOWNS = ['batavia' => 'Batavia', 'geneva' => 'Geneva', 'st-charles' => 'St. Charles'];
const NIT_TYPES = ['food' => 'Restaurant & Food', 'shop' => 'Shop', 'service' => 'Service', 'health' => 'Health & Fitness', 'other' => 'Other'];
const NIT_STATUSES = ['new', 'published', 'held', 'rejected'];
const NIT_THANKS = "Thank you! We'll check that your business is real, open and in Batavia, Geneva or St. Charles, then add it to New Businesses. If we have a question, we'll reach out at the email you gave.";
const NIT_HELD_THANKS = "Thank you! Your post was received and is waiting for a quick review before it can go up.";

function nit_init_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS newintown_posts (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        biz_name VARCHAR(100) NOT NULL,
        town VARCHAR(16) NOT NULL,
        ntype VARCHAR(16) NOT NULL DEFAULT 'other',
        description VARCHAR(300) NOT NULL,
        open_date DATE NOT NULL,
        link VARCHAR(300) NULL,
        address VARCHAR(160) NULL,
        contact_email VARCHAR(120) NOT NULL,
        ip_hash CHAR(64) NOT NULL,
        status VARCHAR(12) NOT NULL DEFAULT 'new',
        hold_reason VARCHAR(240) NULL,
        verify_note VARCHAR(400) NULL,
        is_test TINYINT(1) NOT NULL DEFAULT 0,
        webhook_fired_at DATETIME NULL DEFAULT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        published_at DATETIME NULL DEFAULT NULL,
        KEY idx_nit_status (status, created_at),
        KEY idx_nit_ip (ip_hash, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function nit_rate_ok(PDO $pdo, string $ipHash): bool {
    $st = $pdo->prepare("SELECT COUNT(*) FROM newintown_posts WHERE ip_hash = ? AND created_at >= (NOW() - INTERVAL 1 DAY)");
    $st->execute([$ipHash]);
    return (int)$st->fetchColumn() < NIT_PER_DAY;
}

/** Public row (never contact details, never IP). */
function nit_public_row(array $r): array {
    return [
        'id' => 'c' . (int)$r['id'],
        'name' => (string)$r['biz_name'],
        'town' => (string)$r['town'],
        'type' => (string)$r['ntype'],
        'what' => (string)$r['description'],
        'date' => (string)$r['open_date'],
        'url' => (string)($r['link'] ?? ''),
        'address' => (string)($r['address'] ?? ''),
    ];
}

function nit_admin_row(array $r): array {
    return nit_public_row($r) + [
        'num' => (int)$r['id'],
        'status' => (string)$r['status'],
        'hold_reason' => (string)($r['hold_reason'] ?? ''),
        'verify_note' => (string)($r['verify_note'] ?? ''),
        'contact_email' => (string)($r['contact_email'] ?? ''),
        'is_test' => (int)($r['is_test'] ?? 0) === 1,
        'created_at' => (string)$r['created_at'],
    ];
}

/** Published rows whose opening date is still inside the 90-day window (Central time), newest opening first. */
function nit_live_rows(PDO $pdo): array {
    $oldest = poll_now()->modify('-' . (NIT_ROLL_OFF_DAYS - 1) . ' days')->format('Y-m-d');
    $st = $pdo->prepare("SELECT * FROM newintown_posts WHERE status = 'published' AND is_test = 0 AND open_date >= ?
        ORDER BY open_date DESC, id DESC LIMIT 300");
    $st->execute([$oldest]);
    return array_map('nit_public_row', $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
}

function nit_json_path(): string {
    return dirname(__DIR__) . '/data/new-in-town-community.json';
}

function nit_write_json(PDO $pdo): int {
    $rows = nit_live_rows($pdo);
    $payload = json_encode(['updated' => poll_now()->format(DATE_ATOM), 'items' => $rows],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
    $path = nit_json_path();
    if (!is_dir(dirname($path))) {
        @mkdir(dirname($path), 0755, true);
    }
    $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (file_put_contents($tmp, (string)$payload, LOCK_EX) === false || !rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('could not write new-in-town-community.json');
    }
    @chmod($path, 0644);
    return count($rows);
}

/** Fire-and-forget wake (event newintown.submitted); once per row, never for TEST rows. */
function nit_queue_webhook(PDO $pdo, int $id): void {
    try {
        aal_webhook_boot();
        $st = $pdo->prepare("SELECT is_test, status FROM newintown_posts WHERE id = ?");
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row || (int)$row['is_test'] === 1) return;
        $claim = $pdo->prepare("UPDATE newintown_posts SET webhook_fired_at = ? WHERE id = ? AND webhook_fired_at IS NULL");
        $claim->execute([poll_now()->format('Y-m-d H:i:s'), $id]);
        if ($claim->rowCount() < 1) return;
        $GLOBALS['aal_pending_webhooks'] = (array)($GLOBALS['aal_pending_webhooks'] ?? []);
        $GLOBALS['aal_pending_webhooks'][] = ['event' => 'newintown.submitted', 'id' => $id, 'status' => (string)$row['status']];
    } catch (Throwable $e) {
        error_log('newintown webhook queue failed');
    }
}
