<?php
/**
 * Fox Valley Passport: shared helpers (Paul, Dec. 3, 2026, t442u).
 *
 * Partner shops show a monthly code (and a QR that pre-fills it) at the register. Readers enter it on
 * /passport/ to check in; each check-in is one entry in that month's drawing.
 *
 * Codes are never stored: code = HMAC(hmac_secret, "passport|<YYYY-MM>|<partner slug>") mapped to 6 characters,
 * shown as FOX-XXXXXX. They change on the 1st of each month (America/Chicago). Last month's code still works
 * through the 3rd so a shop has time to put out its new sign; the entry counts toward the current month.
 *
 * Emails are private: stored only for the drawing and the winner notice, never returned by a public endpoint.
 * Sends no email.
 */
declare(strict_types=1);
require_once __DIR__ . '/poll-lib.php';

const PP_ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';
const PP_CODE_LEN = 6;
const PP_GRACE_DAYS = 3;
const PP_TOWNS = ['batavia' => 'Batavia', 'geneva' => 'Geneva', 'st-charles' => 'St. Charles'];
const PP_CLAIM_DAYS = 7;

function pp_init_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS passport_partners (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        slug VARCHAR(60) NOT NULL UNIQUE,
        name VARCHAR(120) NOT NULL,
        town VARCHAR(20) NOT NULL,
        address VARCHAR(200) NOT NULL DEFAULT '',
        website VARCHAR(300) NOT NULL DEFAULT '',
        blurb VARCHAR(200) NOT NULL DEFAULT '',
        lat DECIMAL(9,6) NULL,
        lng DECIMAL(9,6) NULL,
        active TINYINT(1) NOT NULL DEFAULT 1,
        is_test TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS passport_checkins (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        month CHAR(7) NOT NULL,
        day DATE NOT NULL,
        partner_id INT UNSIGNED NOT NULL,
        method VARCHAR(10) NOT NULL DEFAULT 'code',
        email VARCHAR(254) NOT NULL,
        email_hash CHAR(64) NOT NULL,
        first_name VARCHAR(40) NOT NULL,
        ip_hash CHAR(64) NOT NULL DEFAULT '',
        is_test TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_daily (partner_id, email_hash, day),
        KEY idx_month (month, is_test),
        KEY idx_email_month (email_hash, month)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS passport_prizes (
        month CHAR(7) NOT NULL PRIMARY KEY,
        partner_id INT UNSIGNED NOT NULL,
        description VARCHAR(200) NOT NULL,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS passport_winners (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        month CHAR(7) NOT NULL,
        checkin_id INT UNSIGNED NOT NULL,
        email_hash CHAR(64) NOT NULL,
        token_hash CHAR(64) NOT NULL,
        claim_code VARCHAR(12) NOT NULL DEFAULT '',
        status VARCHAR(12) NOT NULL DEFAULT 'pending',
        drawn_at DATETIME NOT NULL,
        expires_at DATETIME NOT NULL,
        claimed_at DATETIME NULL,
        KEY idx_month (month),
        UNIQUE KEY uniq_token (token_hash)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS passport_inquiries (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        shop_name VARCHAR(120) NOT NULL,
        contact_name VARCHAR(80) NOT NULL,
        contact VARCHAR(254) NOT NULL,
        town VARCHAR(20) NOT NULL,
        message VARCHAR(600) NOT NULL DEFAULT '',
        status VARCHAR(12) NOT NULL DEFAULT 'new',
        ip_hash CHAR(64) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function pp_month(?DateTimeImmutable $d = null): string {
    return ($d ?? poll_now())->format('Y-m');
}

function pp_prev_month(string $m): string {
    return (new DateTimeImmutable($m . '-01', new DateTimeZone(POLL_TZ)))->modify('-1 month')->format('Y-m');
}

function pp_valid_month(string $m): bool {
    return (bool)preg_match('/^20\d\d-(0[1-9]|1[0-2])$/', $m);
}

/** Monthly code for a partner, e.g. "FOX-7K3QZM". */
function pp_code(string $slug, string $month): string {
    $cfg = poll_config();
    $secret = (string)($cfg['hmac_secret'] ?? '');
    if ($secret === '') {
        throw new RuntimeException('hmac secret missing');
    }
    $raw = hash_hmac('sha256', 'passport|' . $month . '|' . $slug, $secret, true);
    $out = '';
    $n = strlen(PP_ALPHABET);
    for ($i = 0; $i < PP_CODE_LEN; $i++) {
        $out .= PP_ALPHABET[ord($raw[$i]) % $n];
    }
    return 'FOX-' . $out;
}

function pp_norm_code(string $code): string {
    $c = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
    if (str_starts_with($c, 'FOX')) {
        $c = substr($c, 3);
    }
    $c = strtr($c, ['0' => 'O', '1' => 'I', 'L' => 'I']);  // forgiving: O/0, I/1/L are not in the alphabet
    return $c === '' ? '' : 'FOX-' . $c;
}

/** The partner a code belongs to, this month (or last month during the grace days), or null. */
function pp_partner_for_code(PDO $pdo, string $code): ?array {
    $code = pp_norm_code($code);
    if (!preg_match('/^FOX-[' . PP_ALPHABET . ']{' . PP_CODE_LEN . '}$/', $code)) {
        return null;
    }
    $now = poll_now();
    $months = [pp_month($now)];
    if ((int)$now->format('j') <= PP_GRACE_DAYS) {
        $months[] = pp_prev_month($months[0]);
    }
    $rows = $pdo->query('SELECT * FROM passport_partners WHERE active = 1')->fetchAll() ?: [];
    foreach ($rows as $p) {
        foreach ($months as $m) {
            if (hash_equals(pp_code((string)$p['slug'], $m), $code)) {
                return $p;
            }
        }
    }
    return null;
}

/** Rate-limit key: IPv4 as is, IPv6 grouped by its /64 (one household or phone gets a whole /64). */
function pp_ip_key(string $salt): string {
    $ip = poll_client_ip();
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
        $bin = inet_pton($ip);
        if ($bin !== false) {
            $ip = bin2hex(substr($bin, 0, 8)) . '::/64';
        }
    }
    return poll_hmac($ip, $salt);
}

function pp_email_hash(string $email): string {
    return poll_hmac(strtolower(trim($email)), 'passport-email');
}

function pp_clean(string $s, int $max): string {
    $s = trim(preg_replace('/\s+/u', ' ', strip_tags($s)) ?? '');
    return mb_substr($s, 0, $max);
}

function pp_public_partner(array $p): array {
    return [
        'slug' => (string)$p['slug'], 'name' => (string)$p['name'], 'town' => PP_TOWNS[$p['town']] ?? '',
        'townSlug' => (string)$p['town'], 'address' => (string)$p['address'], 'website' => (string)$p['website'],
        'blurb' => (string)$p['blurb'],
        'lat' => $p['lat'] !== null ? (float)$p['lat'] : null, 'lng' => $p['lng'] !== null ? (float)$p['lng'] : null,
    ];
}

function pp_public_partners(PDO $pdo): array {
    $rows = $pdo->query("SELECT * FROM passport_partners WHERE active = 1 AND is_test = 0
        ORDER BY FIELD(town, 'batavia', 'geneva', 'st-charles'), name")->fetchAll() ?: [];
    return array_map('pp_public_partner', $rows);
}

function pp_prize(PDO $pdo, string $month): ?array {
    $st = $pdo->prepare('SELECT z.description, p.name, p.town, p.slug FROM passport_prizes z
        JOIN passport_partners p ON p.id = z.partner_id WHERE z.month = ? AND p.is_test = 0');
    $st->execute([$month]);
    $r = $st->fetch();
    if (!$r) {
        return null;
    }
    return ['month' => $month, 'description' => (string)$r['description'], 'shop' => (string)$r['name'],
            'town' => PP_TOWNS[$r['town']] ?? '', 'slug' => (string)$r['slug']];
}

function pp_entries_for(PDO $pdo, string $emailHash, string $month): int {
    $st = $pdo->prepare('SELECT COUNT(*) FROM passport_checkins WHERE email_hash = ? AND month = ?');
    $st->execute([$emailHash, $month]);
    return (int)$st->fetchColumn();
}

function pp_draw_date(string $month): string {
    return (new DateTimeImmutable($month . '-01', new DateTimeZone(POLL_TZ)))->modify('+1 month')->format('F j, Y');
}

function pp_mask_email(string $e): string {
    $parts = explode('@', $e, 2);
    if (count($parts) !== 2) {
        return '***';
    }
    return mb_substr($parts[0], 0, 1) . '***@' . $parts[1];
}
