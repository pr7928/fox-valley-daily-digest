<?php
/**
 * Shared helpers for the Downtown Parking Guide (/parking/).
 * Readers send corrections ("Send a Correction"): a lot, what is wrong, an optional private email. Every correction
 * is HELD for review (status "held"); nothing is ever changed on the page automatically. Each real (non-TEST) one
 * wakes the reader-submissions routine with the event parking.correction (see parking_queue_webhook()).
 */
declare(strict_types=1);

require_once __DIR__ . '/volunteer-lib.php';   // poll, vl_clean, vl_is_test, webhook plumbing (askalocal-lib)
require_once __DIR__ . '/photo-lib.php';       // photo_ip_key()

const PK_STATUSES = ['held', 'resolved', 'rejected'];
const PK_EMAIL_MAX = 120;
const PK_PER_DAY = 6;
const PK_KINDS = [
    'location' => 'The location or address is wrong',
    'limit' => 'The time limit is wrong',
    'fee' => 'The fee is wrong',
    'hours' => 'The hours are wrong',
    'overnight' => 'The overnight or snow rule is wrong',
    'access' => 'Accessible or EV charging information is wrong',
    'closed' => 'The lot is closed or gone',
    'missing' => 'A lot or street is missing',
    'other' => 'Something else',
];
const PK_THANKS = 'Thank you. Your correction was received and will be checked against the city\'s information before anything on the page changes.';

function parking_init_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS parking_corrections (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        spot_ref VARCHAR(60) NOT NULL,
        spot_label VARCHAR(140) NOT NULL DEFAULT '',
        town VARCHAR(16) NOT NULL DEFAULT '',
        kind VARCHAR(16) NOT NULL,
        details VARCHAR(600) NOT NULL,
        contact_email VARCHAR(120) NULL,
        ip_hash CHAR(64) NOT NULL,
        status VARCHAR(12) NOT NULL DEFAULT 'held',
        note VARCHAR(240) NULL,
        is_test TINYINT(1) NOT NULL DEFAULT 0,
        webhook_fired_at DATETIME NULL DEFAULT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_pkc_status (status, created_at),
        KEY idx_pkc_ip (ip_hash, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function parking_rate_ok(PDO $pdo, string $ipHash, int $max = PK_PER_DAY): bool {
    $st = $pdo->prepare('SELECT COUNT(*) FROM parking_corrections WHERE ip_hash = ? AND created_at >= (NOW() - INTERVAL 1 DAY)');
    $st->execute([$ipHash]);
    return (int)$st->fetchColumn() < $max;
}

/** Fire-and-forget wake (event parking.correction); once per row, never for TEST rows. */
function parking_queue_webhook(PDO $pdo, int $id): void {
    try {
        aal_webhook_boot();
        $st = $pdo->prepare('SELECT is_test, status, spot_ref, town, kind FROM parking_corrections WHERE id = ?');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row || (int)$row['is_test'] === 1) return;
        $claim = $pdo->prepare('UPDATE parking_corrections SET webhook_fired_at = ? WHERE id = ? AND webhook_fired_at IS NULL');
        $claim->execute([poll_now()->format('Y-m-d H:i:s'), $id]);
        if ($claim->rowCount() < 1) return;
        $GLOBALS['aal_pending_webhooks'] = (array)($GLOBALS['aal_pending_webhooks'] ?? []);
        $GLOBALS['aal_pending_webhooks'][] = ['event' => 'parking.correction', 'id' => $id, 'status' => (string)$row['status'],
            'spot' => (string)$row['spot_ref'], 'town' => (string)$row['town'], 'kind' => (string)$row['kind']];
    } catch (Throwable $e) {
        error_log('parking webhook queue failed');
    }
}
