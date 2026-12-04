<?php
/**
 * Need a Babysitter (/community/#need-a-babysitter): shared helpers. Paul, Dec. 4, 2026 (t635u).
 * A parent or legal guardian (18+) lists their teen babysitter (age 12 to 17). Families looking for a sitter contact the
 * PARENT through a private site relay; the minor is never contacted directly.
 *
 * Privacy (minors): the public feed carries only the sitter's first name + last initial, age, town, general availability,
 * experience text and self-reported course/certification ticks. Never a photo, school, street address, phone or email.
 * The parent's name, email and phone are private (admin only). Individual listings are NOT put in site search.
 *
 * Moderation: EVERY new or edited listing is HELD for Paul's review (because it involves minors); the family-friendly screen
 * still runs and its reasons are stored with the hold. Listings expire after 90 days unless the parent renews them from the
 * private manage link (edit / renew / remove). Removed listings are deleted (with their messages); expired listings and
 * relay messages are purged after 30 more days (data minimization).
 */
declare(strict_types=1);
require_once __DIR__ . '/neighbors-lib.php';
require_once __DIR__ . '/newsletters-lib.php';
require_once __DIR__ . '/help-neighbor-lib.php';

const BS_CITIES = NB_CITIES;
const BS_DAYS = 90;
const BS_PURGE_AFTER_DAYS = 30;
const BS_MIN_AGE = 12;
const BS_MAX_AGE = 17;
const BS_MSG_MAX = 500;
const BS_SITE = 'https://foxvalleydailydigest.com';
const BS_TERMS_EFFECTIVE = '2026-12-04';
const BS_RELATIONSHIPS = ['parent' => 'Parent', 'guardian' => 'Legal Guardian'];
const BS_AVAIL = [
    'weekday-after' => 'Weekday Afternoons', 'weekday-eve' => 'Weekday Evenings', 'fri-sat-nights' => 'Friday & Saturday Nights',
    'weekend-days' => 'Weekend Days', 'summer' => 'Summer Break', 'holidays' => 'School Holidays',
];
const BS_CERTS = [
    'babysitting-course' => 'Babysitting Course (e.g., Red Cross Babysitting Basics)',
    'cpr' => 'CPR', 'first-aid' => 'First Aid', 'safe-sitter' => 'Safe Sitter',
];
const BS_CERT_SHORT = ['babysitting-course' => 'Babysitting Course', 'cpr' => 'CPR', 'first-aid' => 'First Aid', 'safe-sitter' => 'Safe Sitter'];
/* Every parent acknowledgment is required, in addition to the sitewide Legal Statements checkbox. */
const BS_ACKS = [
    'ack_guardian' => 'I am the parent or legal guardian of this babysitter, and I am at least 18 years old.',
    'ack_consent' => 'I consent to this listing and I will supervise every babysitting arrangement.',
    'ack_contact' => 'Families will contact me, not my child, and I will approve every job before it is accepted.',
    'ack_no_vetting' => 'I understand Fox Valley Daily Digest does not employ, screen, background-check, vet or endorse sitters or families, and that every arrangement is private between the families involved.',
    'ack_safety' => 'I have read the Babysitter Safety Guidelines.',
    'ack_remove' => 'I understand I can edit or remove this listing at any time with my private link.',
];
const BS_ACK_ERROR = 'Please check every parent or guardian confirmation box. Each one is required.';
const BS_RELAY_ACK_ERROR = 'Please confirm you are an adult (18 or older) arranging care for your own family, and that you agree to the Need a Babysitter Terms.';
const BS_HELD_MSG = 'Thank you! Because this listing is for a minor, it will appear after a quick review by the editor. Use your private link below to edit, renew or remove it any time.';
const BS_SAFETY_TEXT = "Safety first: meet the parent (and the sitter) before the first job, interview and check references, share emergency contacts, agree on pay and hours up front, and have the parents arrange transportation. In an emergency, call 911. "
    . "Fox Valley Daily Digest does not employ, screen, background-check, vet or endorse sitters or families.";

function bs_init_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS babysitter_listings (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        parent_name VARCHAR(80) NOT NULL,
        parent_email VARCHAR(254) NOT NULL,
        parent_phone VARCHAR(20) NOT NULL,
        relationship VARCHAR(10) NOT NULL,
        sitter_first VARCHAR(30) NOT NULL,
        sitter_initial CHAR(1) NOT NULL,
        sitter_age TINYINT UNSIGNED NOT NULL,
        city VARCHAR(16) NOT NULL,
        availability VARCHAR(160) NOT NULL,
        experience VARCHAR(600) NOT NULL,
        certs VARCHAR(120) NOT NULL DEFAULT '',
        owner_token CHAR(64) NOT NULL,
        ip_hash CHAR(64) NOT NULL,
        status VARCHAR(12) NOT NULL DEFAULT 'held',
        hold_reason VARCHAR(255) NULL,
        report_count INT UNSIGNED NOT NULL DEFAULT 0,
        is_test TINYINT NOT NULL DEFAULT 0,
        acks VARCHAR(255) NOT NULL DEFAULT '',
        terms_agreed_at DATETIME NULL,
        terms_version VARCHAR(10) NULL,
        webhook_fired_at DATETIME NULL,
        published_at DATETIME NULL,
        expires_at DATETIME NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_bs_status (status, expires_at, created_at),
        KEY idx_bs_ip (ip_hash, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS babysitter_messages (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        listing_id INT UNSIGNED NOT NULL,
        sender_name VARCHAR(60) NOT NULL,
        sender_city VARCHAR(16) NOT NULL,
        sender_contact VARCHAR(254) NOT NULL,
        message VARCHAR(600) NOT NULL,
        relay_status VARCHAR(10) NOT NULL DEFAULT 'queued',
        hold_reason VARCHAR(255) NULL,
        is_test TINYINT NOT NULL DEFAULT 0,
        terms_agreed_at DATETIME NULL,
        ip_hash CHAR(64) NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_bm_listing (listing_id, created_at),
        KEY idx_bm_relay (relay_status, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS babysitter_concerns (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        listing_id INT UNSIGNED NULL,
        reporter_name VARCHAR(60) NOT NULL DEFAULT '',
        reporter_contact VARCHAR(254) NOT NULL DEFAULT '',
        concern VARCHAR(1200) NOT NULL,
        status VARCHAR(10) NOT NULL DEFAULT 'new',
        is_test TINYINT NOT NULL DEFAULT 0,
        ip_hash CHAR(64) NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_bc_status (status, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function bs_ts(?DateTimeImmutable $d = null): string {
    return ($d ?? poll_now())->format('Y-m-d H:i:s');
}

function bs_checked(string $name): bool {
    $raw = $_POST[$name] ?? '';
    if (is_array($raw)) {
        $raw = reset($raw);
    }
    return in_array(strtolower(trim((string)$raw)), ['1', 'yes', 'on', 'true', 'agreed'], true);
}

function bs_acks_ok(): bool {
    foreach (array_keys(BS_ACKS) as $k) {
        if (!bs_checked($k)) {
            return false;
        }
    }
    return true;
}

function bs_is_test(string $s): bool {
    return nb_is_test($s);
}

/** Pick allowed keys from a multi-value POST field. */
function bs_pick(string $field, array $allowed): array {
    $raw = $_POST[$field] ?? [];
    if (!is_array($raw)) {
        $raw = [$raw];
    }
    $out = [];
    foreach ($raw as $v) {
        $v = strtolower(trim((string)$v));
        if (isset($allowed[$v]) && !in_array($v, $out, true)) {
            $out[] = $v;
        }
    }
    return $out;
}

/** School names, grades and other details that could identify or locate a minor. Matches are held, never published as-is. */
function bs_identifying(string $s): bool {
    return (bool)preg_match('/\b(?:school|academy|elementary|middle|junior high|high\s*school|freshman|sophomore|junior|senior|grade|bhs|ghs|sche|schn|rotolo|thompson|haines|wredling|kaneland|marmion|rosary|instagram|snapchat|tiktok|facebook|discord|whatsapp|my address|i live)\b/i', $s);
}

/** Screen public text. Empty = clean. Fails closed. */
function bs_screen(array $fields): array {
    try {
        $why = hn_screen($fields, true);
        $why = array_values(array_filter($why, static fn($r) => $r !== 'paid or commercial language')); // pay talk is fine here, prices are screened below
        $blob = implode(' ', $fields);
        if (preg_match('/[$€£]|\d\s*(?:dollars?|bucks)\b|\bper hour\b|\/\s*h(?:ou)?r\b/i', $blob)) {
            $why[] = 'pay or price in public text';
        }
        if (bs_identifying($blob)) {
            $why[] = 'possible school or identifying detail';
        }
        return array_values(array_unique($why));
    } catch (Throwable $e) {
        error_log('babysitter screen error: ' . get_class($e));
        return ['screening error'];
    }
}

function bs_public_row(array $r): array {
    $certs = array_values(array_filter(explode(',', (string)$r['certs']), static fn($c) => isset(BS_CERTS[$c])));
    $avail = array_values(array_filter(explode(',', (string)$r['availability']), static fn($a) => isset(BS_AVAIL[$a])));
    return [
        'id' => (int)$r['id'],
        'first' => (string)$r['sitter_first'],
        'initial' => strtoupper((string)$r['sitter_initial']),
        'age' => (int)$r['sitter_age'],
        'city' => (string)$r['city'],
        'availability' => $avail,
        'certs' => $certs,
        'experience' => nb_strip_contacts((string)$r['experience']),
        'posted' => substr((string)($r['published_at'] ?: $r['created_at']), 0, 10),
        'expires' => substr((string)$r['expires_at'], 0, 10),
    ];
}

function bs_live_rows(PDO $pdo): array {
    $st = $pdo->prepare("SELECT * FROM babysitter_listings WHERE status = 'published' AND expires_at >= ? AND is_test = 0 ORDER BY COALESCE(published_at, created_at) DESC LIMIT 300");
    $st->execute([bs_ts()]);
    return array_map('bs_public_row', $st->fetchAll(PDO::FETCH_ASSOC));
}

function bs_write_json(PDO $pdo): int {
    $rows = bs_live_rows($pdo);
    $payload = json_encode(['updated' => poll_now()->format(DATE_ATOM), 'items' => $rows],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
    $path = nb_site_base() . '/data/babysitters.json';
    if (!is_dir(dirname($path))) {
        @mkdir(dirname($path), 0755, true);
    }
    $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (file_put_contents($tmp, (string)$payload, LOCK_EX) === false || !rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('could not write babysitters.json');
    }
    @chmod($path, 0644);
    return count($rows);
}

/** Expire listings past 90 days; purge expired listings and old relay messages after 30 more days. */
function bs_sweep(PDO $pdo): array {
    $now = poll_now();
    $st = $pdo->prepare("UPDATE babysitter_listings SET status = 'expired' WHERE status IN ('published','held') AND expires_at < ?");
    $st->execute([bs_ts($now)]);
    $expired = $st->rowCount();
    $cut = bs_ts($now->modify('-' . BS_PURGE_AFTER_DAYS . ' days'));
    $old = $pdo->prepare("SELECT id FROM babysitter_listings WHERE status = 'expired' AND expires_at < ?");
    $old->execute([$cut]);
    $purged = 0;
    foreach ($old->fetchAll(PDO::FETCH_COLUMN) as $id) {
        bs_delete_listing($pdo, (int)$id);
        $purged++;
    }
    $pdo->prepare('DELETE FROM babysitter_messages WHERE created_at < ?')->execute([bs_ts($now->modify('-' . (BS_DAYS + BS_PURGE_AFTER_DAYS) . ' days'))]);
    return ['expired' => $expired, 'purged' => $purged];
}

/** Hard delete: the listing and every relay message about it. */
function bs_delete_listing(PDO $pdo, int $id): void {
    $pdo->prepare('DELETE FROM babysitter_messages WHERE listing_id = ?')->execute([$id]);
    $pdo->prepare('DELETE FROM babysitter_listings WHERE id = ?')->execute([$id]);
}

function bs_record_terms(PDO $pdo, string $table, int $id, string $ipHash, string $source): void {
    try {
        $at = bs_ts();
        $pdo->prepare("UPDATE {$table} SET terms_agreed_at = ? WHERE id = ?")->execute([$at, $id]);
        legal_consent_ensure($pdo);
        $pdo->prepare('INSERT INTO legal_agreements (source, record_id, agreed_at, legal_effective, ip_hash) VALUES (?,?,?,?,?)')
            ->execute([$source, (string)$id, $at, BS_TERMS_EFFECTIVE, $ipHash]);
    } catch (Throwable $e) {
        error_log('babysitter terms record failed: ' . get_class($e));
    }
}

/** Fire-and-forget wake so the fast-handling routine can tell Paul a listing is waiting. Never for TEST rows; no minor details. */
function bs_queue_webhook(PDO $pdo, int $id, string $town): void {
    try {
        if (!function_exists('aal_webhook_boot')) {
            require_once __DIR__ . '/askalocal-lib.php';
        }
        aal_webhook_boot();
        $claim = $pdo->prepare('UPDATE babysitter_listings SET webhook_fired_at = ? WHERE id = ? AND webhook_fired_at IS NULL AND is_test = 0');
        $claim->execute([bs_ts(), $id]);
        if ($claim->rowCount() < 1) {
            return;
        }
        if (!isset($GLOBALS['aal_pending_webhooks']) || !is_array($GLOBALS['aal_pending_webhooks'])) {
            $GLOBALS['aal_pending_webhooks'] = [];
        }
        $GLOBALS['aal_pending_webhooks'][] = ['event' => 'babysitter.submitted', 'id' => $id, 'town' => $town];
    } catch (Throwable $e) {
        error_log('babysitter webhook queue failed');
    }
}

function bs_sitter_label(array $l): string {
    return (string)$l['sitter_first'] . ' ' . strtoupper((string)$l['sitter_initial']) . '.';
}

/** Relay a family's message to the PARENT by email (site mail switch). Returns sent | logged. */
function bs_deliver(PDO $pdo, array $m): string {
    $st = $pdo->prepare('SELECT * FROM babysitter_listings WHERE id = ?');
    $st->execute([(int)$m['listing_id']]);
    $l = $st->fetch(PDO::FETCH_ASSOC);
    if (!$l) {
        return 'failed';
    }
    $city = NB_CITIES[(string)$m['sender_city']] ?? (string)$m['sender_city'];
    $text = 'Hello ' . $l['parent_name'] . ",\n\n"
        . $m['sender_name'] . " from $city saw the Need a Babysitter listing for " . bs_sitter_label($l)
        . " on Fox Valley Daily Digest and would like to talk with you about babysitting.\n\n"
        . "Their message:\n\"" . $m['message'] . "\"\n\n"
        . 'How to reach them: ' . $m['sender_contact'] . "\n\n"
        . "This message came to you, the parent or guardian, not to your child. You decide whether to reply and you approve every job. "
        . "Please meet the family before the first job, and agree on pay, hours and transportation up front.\n\n"
        . BS_SAFETY_TEXT . "\n\n"
        . "Manage, renew or remove your listing any time with the private link you saved when you posted it.\n\n"
        . "Fox Valley Daily Digest\nBatavia · Geneva · St. Charles\n" . BS_SITE . "/community/#need-a-babysitter\n";
    $ok = false;
    try {
        nl_init_schema($pdo);
        $ok = nl_send_mail($pdo, (string)$l['parent_email'], 'A family is interested in your babysitter listing', $text);
    } catch (Throwable $e) {
        error_log('babysitter relay mail failed: ' . get_class($e));
    }
    return $ok ? 'sent' : 'logged';
}
