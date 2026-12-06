<?php
/**
 * Shared helpers for "Submit a Show" (Live Music: /live-music/#submit-show).
 * A band or venue tells us about an upcoming show in Batavia, Geneva or St. Charles. A submission is stored as:
 *   new  = screened clean; waits for the reader-submissions routine to verify a real venue in one of the three towns,
 *          a real act, a real date, and family-friendly content (then `live_music.py approve`) or to hold it and report to Paul.
 *   held = the family-friendly screen flagged it (vulgar, political, nude, violent, spam); reported to Paul, never posted.
 * Only status "published" rows are public, and never the contact email. Sends no email.
 * Wakes the reader-submissions routine (event livemusic.submitted).
 * Reuses the Volunteer form's helpers (clean text, word screen, safe URL, TEST detection).
 */
declare(strict_types=1);

require_once __DIR__ . '/volunteer-lib.php';

const LM_ACT_MAX = 100;
const LM_VENUE_MAX = 100;
const LM_URL_MAX = 300;
const LM_EMAIL_MAX = 120;
const LM_GENRE_MAX = 40;
const LM_COST_MAX = 40;
const LM_PER_DAY = 5;
const LM_BURST_MAX = 8;
const LM_BURST_WINDOW = 3600;
const LM_HORIZON_DAYS = 180;
const LM_TOWNS = ['batavia' => 'Batavia', 'geneva' => 'Geneva', 'st-charles' => 'St. Charles'];
const LM_STATUSES = ['new', 'published', 'held', 'rejected'];
const LM_THANKS = "Thank you! We'll check that the show is at a real venue in Batavia, Geneva or St. Charles and is family friendly, then add it to Live Music. If we have a question, we'll reach out at the email you gave.";
const LM_HELD_THANKS = "Thank you! Your show was received and is waiting for a quick review before it can go up.";

function lm_init_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS livemusic_posts (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        act VARCHAR(100) NOT NULL,
        venue_name VARCHAR(100) NOT NULL,
        venue_id VARCHAR(40) NULL,
        town VARCHAR(16) NOT NULL,
        show_date DATE NOT NULL,
        start_time TIME NOT NULL,
        link VARCHAR(300) NULL,
        genre VARCHAR(40) NULL,
        cost VARCHAR(40) NULL,
        contact_email VARCHAR(120) NOT NULL,
        ip_hash CHAR(64) NOT NULL,
        status VARCHAR(12) NOT NULL DEFAULT 'new',
        hold_reason VARCHAR(240) NULL,
        verify_note VARCHAR(400) NULL,
        is_test TINYINT(1) NOT NULL DEFAULT 0,
        webhook_fired_at DATETIME NULL DEFAULT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        published_at DATETIME NULL DEFAULT NULL,
        KEY idx_lm_status (status, created_at),
        KEY idx_lm_ip (ip_hash, created_at),
        KEY idx_lm_date (status, show_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function lm_rate_ok(PDO $pdo, string $ipHash): bool {
    $st = $pdo->prepare("SELECT COUNT(*) FROM livemusic_posts WHERE ip_hash = ? AND created_at >= (NOW() - INTERVAL 1 DAY)");
    $st->execute([$ipHash]);
    return (int)$st->fetchColumn() < LM_PER_DAY;
}

/** Public row (never contact details, never IP). */
function lm_public_row(array $r): array {
    return [
        'id' => 'c' . (int)$r['id'],
        'act' => (string)$r['act'],
        'venue' => (string)$r['venue_name'],
        'venue_id' => (string)($r['venue_id'] ?? ''),
        'town' => (string)$r['town'],
        'date' => (string)$r['show_date'],
        'start' => substr((string)$r['start_time'], 0, 5),
        'url' => (string)($r['link'] ?? ''),
        'genre' => (string)($r['genre'] ?? ''),
        'cost' => (string)($r['cost'] ?? ''),
    ];
}

function lm_admin_row(array $r): array {
    return lm_public_row($r) + [
        'num' => (int)$r['id'],
        'status' => (string)$r['status'],
        'hold_reason' => (string)($r['hold_reason'] ?? ''),
        'verify_note' => (string)($r['verify_note'] ?? ''),
        'contact_email' => (string)($r['contact_email'] ?? ''),
        'is_test' => (int)($r['is_test'] ?? 0) === 1,
        'created_at' => (string)$r['created_at'],
    ];
}

/** Published rows for today (Central) or later, soonest first. Past shows drop off at midnight Central. */
function lm_live_rows(PDO $pdo): array {
    $today = poll_now()->format('Y-m-d');
    $st = $pdo->prepare("SELECT * FROM livemusic_posts WHERE status = 'published' AND is_test = 0 AND show_date >= ?
        ORDER BY show_date ASC, start_time ASC, id ASC LIMIT 400");
    $st->execute([$today]);
    return array_map('lm_public_row', $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
}

function lm_json_path(): string {
    return dirname(__DIR__) . '/data/live-music-community.json';
}

function lm_write_json(PDO $pdo): int {
    $rows = lm_live_rows($pdo);
    $payload = json_encode(['updated' => poll_now()->format(DATE_ATOM), 'items' => $rows],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
    $path = lm_json_path();
    if (!is_dir(dirname($path))) {
        @mkdir(dirname($path), 0755, true);
    }
    $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (file_put_contents($tmp, (string)$payload, LOCK_EX) === false || !rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('could not write live-music-community.json');
    }
    @chmod($path, 0644);
    return count($rows);
}

/** Fire-and-forget wake (event livemusic.submitted); once per row, never for TEST rows. */
function lm_queue_webhook(PDO $pdo, int $id): void {
    try {
        aal_webhook_boot();
        $st = $pdo->prepare("SELECT is_test, status FROM livemusic_posts WHERE id = ?");
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row || (int)$row['is_test'] === 1) return;
        $claim = $pdo->prepare("UPDATE livemusic_posts SET webhook_fired_at = ? WHERE id = ? AND webhook_fired_at IS NULL");
        $claim->execute([poll_now()->format('Y-m-d H:i:s'), $id]);
        if ($claim->rowCount() < 1) return;
        $GLOBALS['aal_pending_webhooks'] = (array)($GLOBALS['aal_pending_webhooks'] ?? []);
        $GLOBALS['aal_pending_webhooks'][] = ['event' => 'livemusic.submitted', 'id' => $id, 'status' => (string)$row['status']];
    } catch (Throwable $e) {
        error_log('livemusic webhook queue failed');
    }
}
