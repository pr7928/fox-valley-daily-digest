<?php
/**
 * Shared helpers for "Share an Obituary" (/obituaries/#share).
 * EVERY submission is stored as "held" for Paul's review (hoax risk). Nothing is public until
 * `obituaries.py approve ID` (status "published"); the page is then rebuilt and uploaded by the box.
 * Public rows never include the submitter's name, email or relationship. Sends no email.
 * Wakes the reader-submissions routine (event obituary.submitted); never for TEST rows.
 * Reuses the Volunteer form's helpers (clean text, word screen, safe URL, TEST detection).
 */
declare(strict_types=1);

require_once __DIR__ . '/volunteer-lib.php';

const OB_NAME_MAX = 120;
const OB_TIME_MAX = 40;
const OB_PLACE_MAX = 160;
const OB_URL_MAX = 300;
const OB_EMAIL_MAX = 120;
const OB_SUBNAME_MAX = 80;
const OB_PER_DAY = 3;
const OB_BURST_MAX = 5;
const OB_BURST_WINDOW = 3600;
const OB_TOWNS = ['batavia' => 'Batavia', 'geneva' => 'Geneva', 'st-charles' => 'St. Charles'];
const OB_SERVICE_TYPES = ['visitation' => 'Visitation', 'funeral' => 'Funeral Service', 'mass' => 'Funeral Mass',
    'memorial' => 'Memorial Service', 'celebration' => 'Celebration of Life', 'burial' => 'Burial', 'other' => 'Service'];
const OB_RELATIONS = ['family' => 'Family member', 'friend' => 'Close friend', 'funeral-home' => 'Funeral home staff',
    'clergy' => 'Clergy', 'other' => 'Other'];
const OB_STATUSES = ['held', 'published', 'rejected'];
const OB_THANKS = "Thank you, and we're so sorry for your loss. We review every obituary before it appears, which can take a day or two. If we have a question, we'll reach out at the email you gave.";

function ob_init_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS obituary_posts (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        deceased_name VARCHAR(120) NOT NULL,
        town VARCHAR(16) NOT NULL,
        age SMALLINT NULL,
        birth_date DATE NULL,
        death_date DATE NOT NULL,
        service_type VARCHAR(16) NULL,
        service_date DATE NULL,
        service_time VARCHAR(40) NULL,
        service_place VARCHAR(160) NULL,
        link VARCHAR(300) NULL,
        submitter_name VARCHAR(80) NOT NULL,
        submitter_email VARCHAR(120) NOT NULL,
        relationship VARCHAR(16) NOT NULL,
        ip_hash CHAR(64) NOT NULL,
        status VARCHAR(12) NOT NULL DEFAULT 'held',
        hold_reason VARCHAR(240) NULL,
        verify_note VARCHAR(400) NULL,
        is_test TINYINT(1) NOT NULL DEFAULT 0,
        webhook_fired_at DATETIME NULL DEFAULT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        published_at DATETIME NULL DEFAULT NULL,
        KEY idx_ob_status (status, created_at),
        KEY idx_ob_ip (ip_hash, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function ob_rate_ok(PDO $pdo, string $ipHash): bool {
    $st = $pdo->prepare("SELECT COUNT(*) FROM obituary_posts WHERE ip_hash = ? AND created_at >= (NOW() - INTERVAL 1 DAY)");
    $st->execute([$ipHash]);
    return (int)$st->fetchColumn() < OB_PER_DAY;
}

/** Public row: facts only, never the submitter's details or IP. */
function ob_public_row(array $r): array {
    $type = (string)($r['service_type'] ?? '');
    return [
        'id' => (int)$r['id'],
        'name' => (string)$r['deceased_name'],
        'town' => (string)$r['town'],
        'age' => $r['age'] === null ? null : (int)$r['age'],
        'birth_date' => (string)($r['birth_date'] ?? ''),
        'death_date' => (string)$r['death_date'],
        'service' => [
            'type' => OB_SERVICE_TYPES[$type] ?? ($type !== '' ? 'Service' : ''),
            'date' => (string)($r['service_date'] ?? ''),
            'time' => (string)($r['service_time'] ?? ''),
            'place' => (string)($r['service_place'] ?? ''),
        ],
        'url' => (string)($r['link'] ?? ''),
    ];
}

function ob_admin_row(array $r): array {
    return ob_public_row($r) + [
        'num' => (int)$r['id'],
        'status' => (string)$r['status'],
        'hold_reason' => (string)($r['hold_reason'] ?? ''),
        'verify_note' => (string)($r['verify_note'] ?? ''),
        'submitter_name' => (string)$r['submitter_name'],
        'submitter_email' => (string)$r['submitter_email'],
        'relationship' => OB_RELATIONS[(string)$r['relationship']] ?? (string)$r['relationship'],
        'is_test' => (int)($r['is_test'] ?? 0) === 1,
        'created_at' => (string)$r['created_at'],
    ];
}

function ob_live_rows(PDO $pdo): array {
    $st = $pdo->query("SELECT * FROM obituary_posts WHERE status = 'published' AND is_test = 0 ORDER BY death_date DESC, id DESC LIMIT 1000");
    return array_map('ob_public_row', $st ? ($st->fetchAll(PDO::FETCH_ASSOC) ?: []) : []);
}

/** Fire-and-forget wake (event obituary.submitted); once per row, never for TEST rows. */
function ob_queue_webhook(PDO $pdo, int $id): void {
    try {
        aal_webhook_boot();
        $st = $pdo->prepare("SELECT is_test, status, hold_reason FROM obituary_posts WHERE id = ?");
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row || (int)$row['is_test'] === 1) return;
        $claim = $pdo->prepare("UPDATE obituary_posts SET webhook_fired_at = ? WHERE id = ? AND webhook_fired_at IS NULL");
        $claim->execute([poll_now()->format('Y-m-d H:i:s'), $id]);
        if ($claim->rowCount() < 1) return;
        $GLOBALS['aal_pending_webhooks'] = (array)($GLOBALS['aal_pending_webhooks'] ?? []);
        $GLOBALS['aal_pending_webhooks'][] = ['event' => 'obituary.submitted', 'id' => $id, 'status' => (string)$row['status'],
            'flagged' => (string)($row['hold_reason'] ?? '') !== ''];
    } catch (Throwable $e) {
        error_log('obituary webhook queue failed');
    }
}
