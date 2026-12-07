<?php
/**
 * Shared helpers for Golden Hour on the Fox "Bar owners: submit your specials" form.
 *
 * PRIVATE PREVIEW (Paul, t947u: "build it private first and let me review it before we do anything live"). While
 * HAPPYHOUR_PREVIEW_ONLY is true:
 *   - happyhour.php only accepts a post that carries the preview key (an HMAC of the pipeline token that only the
 *     private preview page knows), so nobody can write rows by hitting the endpoint directly;
 *   - every row is stamped is_preview = 1 (purge with the CLI `purge-preview`);
 *   - nothing can be approved (admin set_status approved is refused);
 *   - no routine webhook (HAPPYHOUR_WEBHOOK_ENABLED) and no ntfy push (HAPPYHOUR_NTFY_ENABLED) fire.
 * Go-live = flip those constants (see reports/happy-hour-go-live.md).
 *
 * EVERY submission is stored `held`. Nothing is ever posted from this table: an owner's submission is only a LEAD. A person
 * (or the weekly routine) checks it against the venue's own website, menu or recent post, and only then adds it to
 * fox-valley-digest/data/happy_hour.json. `approved` means "verified and added"; `rejected` means "could not confirm / not suitable".
 * Never public: contact name, email, IP hash, notes.
 */
declare(strict_types=1);

require_once __DIR__ . '/profiles-lib.php';   // volunteer-lib + legal-consent + gtk_* text helpers

const HAPPYHOUR_PREVIEW_ONLY = false;         // live: intake is open; every row is still stored held
const HAPPYHOUR_WEBHOOK_ENABLED = true;       // wake the reader-submissions routine (event happyhour.submitted) once per finished row; never for TEST or preview
const HAPPYHOUR_NTFY_ENABLED = true;          // push Paul a notification on a new owner submission (not TEST)
const HAPPYHOUR_FEED_ENABLED = false;         // reserved: nothing is ever published straight from the database
const HAPPYHOUR_TOWNS = ['batavia' => 'Batavia', 'geneva' => 'Geneva', 'st-charles' => 'St. Charles'];
const HAPPYHOUR_STATUSES = ['held', 'approved', 'rejected'];
const HAPPYHOUR_NAME_MAX = 80;
const HAPPYHOUR_PERSON_MAX = 60;
const HAPPYHOUR_TIMES_MAX = 200;
const HAPPYHOUR_SPECIALS_MAX = 900;
const HAPPYHOUR_SPECIALS_MIN = 15;
const HAPPYHOUR_PER_DAY = 3;
const HAPPYHOUR_BURST_MAX = 6;
const HAPPYHOUR_BURST_WINDOW = 3600;
const HAPPYHOUR_THANKS = "Thank you! We received your specials. Every submission is read by a person and checked against your own website, menu or recent post before anything is listed, so it won't appear right away. If we have a question, we'll write to the email you gave. It is never shown on the site.";

function happyhour_init_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS happyhour_submissions (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        status VARCHAR(12) NOT NULL DEFAULT 'held',
        venue_name VARCHAR(80) NOT NULL DEFAULT '',
        town VARCHAR(16) NOT NULL DEFAULT 'batavia',
        address VARCHAR(160) NULL,
        days_times VARCHAR(200) NOT NULL DEFAULT '',
        specials TEXT NULL,
        source_link VARCHAR(300) NULL,
        contact_name VARCHAR(60) NULL,
        contact_email VARCHAR(120) NULL,
        flags VARCHAR(400) NULL,
        hold_reason VARCHAR(200) NULL,
        verify_note VARCHAR(240) NULL,
        ip_hash CHAR(64) NULL,
        is_test TINYINT(1) NOT NULL DEFAULT 0,
        is_preview TINYINT(1) NOT NULL DEFAULT 0,
        consented_at DATETIME NULL,
        webhook_fired_at DATETIME NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        decided_at DATETIME NULL,
        KEY idx_status (status), KEY idx_ip (ip_hash, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function happyhour_preview_key(): string {
    $t = (string)(poll_config()['pipeline_token'] ?? '');
    return $t === '' ? '' : substr(hash_hmac('sha256', 'happyhour-preview-v1', $t), 0, 32);
}
function happyhour_preview_key_ok(string $given): bool {
    $k = happyhour_preview_key();
    return $k !== '' && hash_equals($k, $given);
}

/** Word screen: the shared family-friendly screen plus phone numbers, politics and volume-drinking promotions. */
function happyhour_flags(array $texts): array {
    $out = gtk_flags($texts);
    $all = implode("\n", array_filter($texts, static fn($t) => (string)$t !== ''));
    if (preg_match('/\b(?:free drinks?|unlimited|bottomless|all[- ]you[- ]can[- ](?:drink|eat)|drink(?:ing)? (?:games?|contests?)|chug|shots? (?:contest|challenge)|2[- ]?for[- ]?1 shots?|pitcher (?:chug|challenge)|get (?:drunk|wasted|hammered))\b/i', $all)) $out[] = 'volume-drinking promotion';
    if (preg_match('/\b(?:vote for|elect|election|republican|democrat|trump|biden|harris|maga)\b/i', $all)) $out[] = 'possibly political';
    if (preg_match('/\b(?:strip|topless|nude|naked|adult entertainment|bikini contest|wet t-?shirt)\b/i', $all)) $out[] = 'possibly adult content';
    return array_values(array_unique($out));
}

function happyhour_admin_row(array $r): array {
    return [
        'id' => (int)$r['id'], 'status' => (string)$r['status'], 'venue_name' => (string)$r['venue_name'], 'town' => (string)$r['town'],
        'address' => $r['address'], 'days_times' => (string)$r['days_times'], 'specials' => (string)$r['specials'], 'source_link' => $r['source_link'],
        'contact_name' => $r['contact_name'], 'contact_email' => $r['contact_email'], 'flags' => $r['flags'], 'hold_reason' => $r['hold_reason'],
        'verify_note' => $r['verify_note'], 'is_test' => (int)$r['is_test'], 'is_preview' => (int)$r['is_preview'],
        'created_at' => (string)$r['created_at'], 'decided_at' => $r['decided_at'],
    ];
}

/** Fire-and-forget wake (event happyhour.submitted), once per finished row, never for TEST or preview rows, and only when enabled. */
function happyhour_queue_webhook(PDO $pdo, int $id): void {
    if (!HAPPYHOUR_WEBHOOK_ENABLED || HAPPYHOUR_PREVIEW_ONLY) return;
    try {
        aal_webhook_boot();
        $st = $pdo->prepare('SELECT is_test, is_preview, status FROM happyhour_submissions WHERE id = ?');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row || (int)$row['is_test'] === 1 || (int)$row['is_preview'] === 1) return;
        $claim = $pdo->prepare('UPDATE happyhour_submissions SET webhook_fired_at = ? WHERE id = ? AND webhook_fired_at IS NULL');
        $claim->execute([poll_now()->format('Y-m-d H:i:s'), $id]);
        if ($claim->rowCount() < 1) return;
        $GLOBALS['aal_pending_webhooks'] = (array)($GLOBALS['aal_pending_webhooks'] ?? []);
        $GLOBALS['aal_pending_webhooks'][] = ['event' => 'happyhour.submitted', 'id' => $id, 'status' => (string)$row['status']];
    } catch (Throwable $e) {
        error_log('happyhour webhook queue failed');
    }
}

function happyhour_rate_ok(PDO $pdo, string $ipHash): bool {
    $st = $pdo->prepare("SELECT COUNT(*) FROM happyhour_submissions WHERE ip_hash = ? AND created_at >= (NOW() - INTERVAL 1 DAY)");
    $st->execute([$ipHash]);
    return (int)$st->fetchColumn() < HAPPYHOUR_PER_DAY;
}
