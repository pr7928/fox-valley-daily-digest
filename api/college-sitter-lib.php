<?php
/**
 * Home From College: Sitters Available (/community/#home-from-college). Paul, Dec. 6, 2026 (t813u).
 * College students (18 or older) post that THEY are available to babysit, nanny, pet sit or walk dogs, with one or more
 * availability windows (date ranges such as winter break or summer). Families browse and contact the student through a
 * private relay that emails the student. These are adults: no parent sign-up, but the "I am 18 or older" box is required.
 *
 * Privacy: public rows carry only first name, town, optional college, a short blurb, services and the availability
 * windows. Email is private (relay only); there is no phone field. Individual listings are not put in site search.
 *
 * Moderation: same setting as the teen listings: EVERY new or edited listing is HELD for Paul's review. The family-friendly
 * screen still runs and its reasons are stored with the hold.
 *
 * Windows: 1 to 6 date ranges. Windows that have ended are hidden; the listing expires after its last window ends
 * (and is deleted 30 days later, with its messages). Public order is soonest-available first.
 */
declare(strict_types=1);
require_once __DIR__ . '/neighbors-lib.php';
require_once __DIR__ . '/newsletters-lib.php';
require_once __DIR__ . '/help-neighbor-lib.php';
require_once __DIR__ . '/babysitter-lib.php';

const CS_MAX_WINDOWS = 6;
const CS_MAX_SPAN_DAYS = 366;
const CS_MAX_AHEAD_DAYS = 548;
const CS_PURGE_AFTER_DAYS = 30;
const CS_BLURB_MIN = 20;
const CS_BLURB_MAX = 300;
const CS_MSG_MAX = 500;
const CS_TERMS_EFFECTIVE = '2026-12-06';
const CS_SERVICES = ['babysitting' => 'Babysitting', 'nanny' => 'Nanny', 'pet-sitting' => 'Pet Sitting', 'dog-walking' => 'Dog Walking'];
const CS_LABELS = ['' => '', 'winter' => 'Winter', 'spring' => 'Spring', 'summer' => 'Summer', 'other' => 'Other'];
const CS_HELD_MSG = 'Thank you! Your listing will appear after a quick review by the editor. Use your private link below to edit or remove it any time.';
const CS_SAFETY_TEXT = "Safety first: check references and meet the student (with another adult at home, or in a public place) before the first job, agree on pay, hours and duties up front, and share emergency contacts. In an emergency, call 911. "
    . "Fox Valley Daily Digest does not employ, screen, background-check, vet or endorse sitters or families.";

function cs_init_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS college_sitters (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        first_name VARCHAR(30) NOT NULL,
        city VARCHAR(16) NOT NULL,
        college VARCHAR(80) NOT NULL DEFAULT '',
        blurb VARCHAR(400) NOT NULL,
        services VARCHAR(80) NOT NULL,
        windows TEXT NOT NULL,
        first_start DATE NOT NULL,
        last_end DATE NOT NULL,
        email VARCHAR(254) NOT NULL,
        owner_token CHAR(64) NOT NULL,
        ip_hash CHAR(64) NOT NULL,
        status VARCHAR(12) NOT NULL DEFAULT 'held',
        hold_reason VARCHAR(255) NULL,
        report_count INT UNSIGNED NOT NULL DEFAULT 0,
        is_test TINYINT NOT NULL DEFAULT 0,
        adult_ack TINYINT NOT NULL DEFAULT 0,
        terms_agreed_at DATETIME NULL,
        terms_version VARCHAR(10) NULL,
        webhook_fired_at DATETIME NULL,
        published_at DATETIME NULL,
        expires_at DATETIME NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_cs_status (status, expires_at, created_at),
        KEY idx_cs_ip (ip_hash, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS college_messages (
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
        KEY idx_cm_listing (listing_id, created_at),
        KEY idx_cm_relay (relay_status, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function cs_today(): string {
    return poll_now()->format('Y-m-d');
}

function cs_valid_date(string $d): bool {
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $d);
    return $dt !== false && $dt->format('Y-m-d') === $d;
}

/**
 * Read the parallel win_start[] / win_end[] / win_label[] fields. Rows with both dates empty are ignored.
 * @return array{0: array, 1: ?string} [windows sorted by start, error message or null]
 */
function cs_read_windows(): array {
    $starts = $_POST['win_start'] ?? [];
    $ends = $_POST['win_end'] ?? [];
    $labels = $_POST['win_label'] ?? [];
    if (!is_array($starts) || !is_array($ends)) {
        return [[], 'Please add at least one date range when you are available.'];
    }
    $today = cs_today();
    $max = poll_now()->modify('+' . CS_MAX_AHEAD_DAYS . ' days')->format('Y-m-d');
    $out = [];
    foreach ($starts as $i => $s) {
        $s = trim((string)$s);
        $e = trim((string)($ends[$i] ?? ''));
        if ($s === '' && $e === '') {
            continue;
        }
        if ($s === '' || $e === '') {
            return [[], 'Each availability window needs both a start date and an end date.'];
        }
        if (!cs_valid_date($s) || !cs_valid_date($e)) {
            return [[], 'Please enter each availability date as a real calendar date.'];
        }
        if ($e < $s) {
            return [[], 'An availability window cannot end before it starts.'];
        }
        if ($e < $today) {
            return [[], 'That availability window has already ended. Please enter dates that are still ahead.'];
        }
        if ($s > $max) {
            return [[], 'Please enter availability within the next 18 months.'];
        }
        $span = (int)((new DateTimeImmutable($e))->diff(new DateTimeImmutable($s))->days);
        if ($span > CS_MAX_SPAN_DAYS) {
            return [[], 'Each availability window can be up to a year long. Please split longer stretches.'];
        }
        $lab = strtolower(trim((string)(is_array($labels) ? ($labels[$i] ?? '') : '')));
        if (!isset(CS_LABELS[$lab])) {
            $lab = 'other';
        }
        $out[] = ['start' => $s, 'end' => $e, 'label' => $lab];
    }
    if (!$out) {
        return [[], 'Please add at least one date range when you are available.'];
    }
    if (count($out) > CS_MAX_WINDOWS) {
        return [[], 'Please list up to ' . CS_MAX_WINDOWS . ' availability windows.'];
    }
    usort($out, static fn($a, $b) => [$a['start'], $a['end']] <=> [$b['start'], $b['end']]);
    return [$out, null];
}

function cs_read_services(): array {
    $raw = $_POST['services'] ?? [];
    if (!is_array($raw)) {
        $raw = [$raw];
    }
    $out = [];
    foreach ($raw as $v) {
        $v = strtolower(trim((string)$v));
        if (isset(CS_SERVICES[$v]) && !in_array($v, $out, true)) {
            $out[] = $v;
        }
    }
    return $out;
}

/** Windows still open today (end date not yet passed), soonest first. */
function cs_active_windows(array $windows, ?string $today = null): array {
    $today = $today ?? cs_today();
    $out = array_values(array_filter($windows, static fn($w) => is_array($w) && (string)($w['end'] ?? '') >= $today));
    usort($out, static fn($a, $b) => [$a['start'], $a['end']] <=> [$b['start'], $b['end']]);
    return $out;
}

/** Soonest-first key: the earliest date a family could hire the student (today if a window is in progress). */
function cs_next_date(array $windows, ?string $today = null): string {
    $today = $today ?? cs_today();
    $act = cs_active_windows($windows, $today);
    return $act ? max((string)$act[0]['start'], $today) : '9999-12-31';
}

/** Screen public text. Empty = clean. Fails closed. Pay talk is allowed in words, prices are not. */
function cs_screen(array $fields): array {
    try {
        $why = hn_screen($fields, true);
        $why = array_values(array_filter($why, static fn($r) => $r !== 'paid or commercial language'));
        if (preg_match('/[$€£]|\d\s*(?:dollars?|bucks)\b|\bper hour\b|\/\s*h(?:ou)?r\b/i', implode(' ', $fields))) {
            $why[] = 'pay or price in public text';
        }
        return array_values(array_unique($why));
    } catch (Throwable $e) {
        error_log('college sitter screen error: ' . get_class($e));
        return ['screening error'];
    }
}

function cs_public_row(array $r, ?string $today = null): ?array {
    $today = $today ?? cs_today();
    $all = json_decode((string)$r['windows'], true);
    $act = cs_active_windows(is_array($all) ? $all : [], $today);
    if (!$act) {
        return null;
    }
    $svc = array_values(array_filter(explode(',', (string)$r['services']), static fn($s) => isset(CS_SERVICES[$s])));
    return [
        'id' => (int)$r['id'],
        'first' => (string)$r['first_name'],
        'city' => (string)$r['city'],
        'college' => (string)$r['college'],
        'blurb' => nb_strip_contacts((string)$r['blurb']),
        'services' => $svc,
        'windows' => array_map(static fn($w) => ['start' => (string)$w['start'], 'end' => (string)$w['end'], 'label' => (string)($w['label'] ?? '')], $act),
        'next' => cs_next_date($act, $today),
        'posted' => substr((string)($r['published_at'] ?: $r['created_at']), 0, 10),
    ];
}

function cs_live_rows(PDO $pdo): array {
    $today = cs_today();
    $st = $pdo->prepare("SELECT * FROM college_sitters WHERE status = 'published' AND last_end >= ? AND is_test = 0 LIMIT 500");
    $st->execute([$today]);
    $rows = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $p = cs_public_row($r, $today);
        if ($p) {
            $rows[] = $p;
        }
    }
    usort($rows, static fn($a, $b) => [$a['next'], $a['windows'][0]['start'], $a['id']] <=> [$b['next'], $b['windows'][0]['start'], $b['id']]);
    return $rows;
}

function cs_write_json(PDO $pdo): int {
    $rows = cs_live_rows($pdo);
    $payload = json_encode(['updated' => poll_now()->format(DATE_ATOM), 'items' => $rows],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
    $path = nb_site_base() . '/data/college-sitters.json';
    if (!is_dir(dirname($path))) {
        @mkdir(dirname($path), 0755, true);
    }
    $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (file_put_contents($tmp, (string)$payload, LOCK_EX) === false || !rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('could not write college-sitters.json');
    }
    @chmod($path, 0644);
    return count($rows);
}

function cs_delete_listing(PDO $pdo, int $id): void {
    $pdo->prepare('DELETE FROM college_messages WHERE listing_id = ?')->execute([$id]);
    $pdo->prepare('DELETE FROM college_sitters WHERE id = ?')->execute([$id]);
}

/** Expire listings whose last window has ended; delete them 30 days later. Rewrites the feed when anything expired. */
function cs_sweep(PDO $pdo): array {
    $today = cs_today();
    $st = $pdo->prepare("UPDATE college_sitters SET status = 'expired' WHERE status IN ('published','held') AND last_end < ?");
    $st->execute([$today]);
    $expired = $st->rowCount();
    $cut = poll_now()->modify('-' . CS_PURGE_AFTER_DAYS . ' days')->format('Y-m-d');
    $old = $pdo->prepare("SELECT id FROM college_sitters WHERE status = 'expired' AND last_end < ?");
    $old->execute([$cut]);
    $purged = 0;
    foreach ($old->fetchAll(PDO::FETCH_COLUMN) as $id) {
        cs_delete_listing($pdo, (int)$id);
        $purged++;
    }
    $pdo->prepare('DELETE FROM college_messages WHERE created_at < ?')->execute([poll_now()->modify('-' . (CS_PURGE_AFTER_DAYS + 400) . ' days')->format('Y-m-d H:i:s')]);
    if ($expired > 0) {
        try {
            cs_write_json($pdo);
        } catch (Throwable $e) {
            error_log('college sitter feed rewrite failed');
        }
    }
    return ['expired' => $expired, 'purged' => $purged];
}

function cs_record_terms(PDO $pdo, string $table, int $id, string $ipHash, string $source): void {
    try {
        $at = bs_ts();
        $pdo->prepare("UPDATE {$table} SET terms_agreed_at = ? WHERE id = ?")->execute([$at, $id]);
        legal_consent_ensure($pdo);
        $pdo->prepare('INSERT INTO legal_agreements (source, record_id, agreed_at, legal_effective, ip_hash) VALUES (?,?,?,?,?)')
            ->execute([$source, (string)$id, $at, CS_TERMS_EFFECTIVE, $ipHash]);
    } catch (Throwable $e) {
        error_log('college sitter terms record failed: ' . get_class($e));
    }
}

/** Fire-and-forget wake for the fast-handling routine. Never for TEST rows. Carries only id and town. */
function cs_queue_webhook(PDO $pdo, int $id, string $town): void {
    try {
        if (!function_exists('aal_webhook_boot')) {
            require_once __DIR__ . '/askalocal-lib.php';
        }
        aal_webhook_boot();
        $claim = $pdo->prepare('UPDATE college_sitters SET webhook_fired_at = ? WHERE id = ? AND webhook_fired_at IS NULL AND is_test = 0');
        $claim->execute([bs_ts(), $id]);
        if ($claim->rowCount() < 1) {
            return;
        }
        if (!isset($GLOBALS['aal_pending_webhooks']) || !is_array($GLOBALS['aal_pending_webhooks'])) {
            $GLOBALS['aal_pending_webhooks'] = [];
        }
        $GLOBALS['aal_pending_webhooks'][] = ['event' => 'college_sitter.submitted', 'id' => $id, 'town' => $town];
    } catch (Throwable $e) {
        error_log('college sitter webhook queue failed');
    }
}

function cs_pretty_range(array $w): string {
    $s = new DateTimeImmutable((string)$w['start']);
    $e = new DateTimeImmutable((string)$w['end']);
    $fmt = $s->format('Y') === $e->format('Y') ? 'M j' : 'M j, Y';
    return $s->format($fmt) . ' – ' . $e->format('M j, Y');
}

/** Relay a family's message to the student by email (site mail switch). Returns sent | logged | failed. */
function cs_deliver(PDO $pdo, array $m): string {
    $st = $pdo->prepare('SELECT * FROM college_sitters WHERE id = ?');
    $st->execute([(int)$m['listing_id']]);
    $l = $st->fetch(PDO::FETCH_ASSOC);
    if (!$l) {
        return 'failed';
    }
    $city = NB_CITIES[(string)$m['sender_city']] ?? (string)$m['sender_city'];
    $text = 'Hello ' . $l['first_name'] . ",\n\n"
        . $m['sender_name'] . " from $city saw your Home From College listing on Fox Valley Daily Digest and would like to talk with you.\n\n"
        . "Their message:\n\"" . $m['message'] . "\"\n\n"
        . 'How to reach them: ' . $m['sender_contact'] . "\n\n"
        . "You decide whether to reply. Please check references and meet the family before the first job, and agree on pay, hours and duties up front.\n\n"
        . CS_SAFETY_TEXT . "\n\n"
        . "You can edit or remove your listing any time with the private link you saved when you posted it.\n\n"
        . "Fox Valley Daily Digest\nBatavia · Geneva · St. Charles\n" . BS_SITE . "/community/#home-from-college\n";
    $ok = false;
    try {
        nl_init_schema($pdo);
        $ok = nl_send_mail($pdo, (string)$l['email'], 'A family is interested in your Home From College listing', $text);
    } catch (Throwable $e) {
        error_log('college sitter relay mail failed: ' . get_class($e));
    }
    return $ok ? 'sent' : 'logged';
}
