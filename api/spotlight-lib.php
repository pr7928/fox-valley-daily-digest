<?php
/**
 * Shared helpers for Nominate a Business on /spotlight/.
 * Nominations are stored privately (status "new") for the editor to review.
 * Nothing is published from a nomination, and no email is sent.
 */
declare(strict_types=1);

require_once __DIR__ . '/poll-lib.php';
require_once __DIR__ . '/submit-lib.php';

const SPL_NAME_MAX = 120;
const SPL_WHY_MIN = 20;
const SPL_WHY_MAX = 600;
const SPL_URL_MAX = 300;
const SPL_PERSON_MAX = 80;
const SPL_EMAIL_MAX = 254;
const SPL_PER_DAY = 3;
const SPL_BURST_MAX = 5;
const SPL_BURST_WINDOW = 3600;
const SPL_TOWNS = [
    'batavia' => 'Batavia',
    'geneva' => 'Geneva',
    'st-charles' => 'St. Charles',
];
const SPL_STATUSES = ['new', 'reviewed', 'queued', 'declined', 'archived'];
const SPL_THANKS = 'Thank you! We saved your nomination for the editor to review. We can’t promise a spot, but every nomination is read.';

function spl_init_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS spotlight_nominations (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        business_name VARCHAR(120) NOT NULL,
        town VARCHAR(32) NOT NULL,
        why TEXT NOT NULL,
        website VARCHAR(300) NULL,
        nominator_name VARCHAR(80) NULL,
        nominator_email VARCHAR(254) NULL,
        ip_hash CHAR(64) NOT NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'new',
        note VARCHAR(240) NULL,
        is_test TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_spl_status (status, created_at),
        KEY idx_spl_ip (ip_hash, created_at),
        KEY idx_spl_test (is_test)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function spl_clean(string $v, int $max, bool $multiline = false): string {
    $v = strip_tags($v);
    $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $v) ?? '';
    if ($multiline) {
        $v = preg_replace("/[ \t]+/u", ' ', $v) ?? '';
        $v = preg_replace("/\r\n?/", "\n", $v) ?? '';
        $v = preg_replace("/\n{3,}/", "\n\n", $v) ?? '';
        $v = trim($v);
    } else {
        $v = trim(preg_replace('/\s+/u', ' ', $v) ?? '');
    }
    if (mb_strlen($v) > $max) {
        $v = mb_substr($v, 0, $max);
    }
    return $v;
}

function spl_is_test(string ...$vals): bool {
    foreach ($vals as $v) {
        $lower = mb_strtolower(ltrim($v));
        if ($lower === 'test' || str_starts_with($lower, 'test:') || str_starts_with($lower, 'test :') || str_starts_with($lower, '[test]')) {
            return true;
        }
    }
    return false;
}

/** Accepts http(s) URLs only; returns '' when blank or unusable. Never a blocked host. */
function spl_clean_url(string $raw): string {
    $raw = trim($raw);
    if ($raw === '') {
        return '';
    }
    if (!preg_match('~^https?://~i', $raw)) {
        $raw = 'https://' . $raw;
    }
    if (mb_strlen($raw) > SPL_URL_MAX || !filter_var($raw, FILTER_VALIDATE_URL)) {
        return '';
    }
    $host = strtolower((string)parse_url($raw, PHP_URL_HOST));
    foreach (SUBMIT_BAD_HOSTS as $bad) {
        if ($host === $bad || str_ends_with($host, '.' . $bad)) {
            return '';
        }
    }
    return $raw;
}

function spl_rate_ok(PDO $pdo, string $ipHash, int $perDay): bool {
    $st = $pdo->prepare("SELECT COUNT(*) FROM spotlight_nominations WHERE ip_hash = ? AND created_at > (NOW() - INTERVAL 1 DAY)");
    $st->execute([$ipHash]);
    return (int)$st->fetchColumn() < $perDay;
}

function spl_admin_row(array $r): array {
    return [
        'id' => (int)$r['id'],
        'business_name' => (string)$r['business_name'],
        'town' => (string)$r['town'],
        'town_label' => SPL_TOWNS[(string)$r['town']] ?? (string)$r['town'],
        'why' => (string)$r['why'],
        'website' => (string)($r['website'] ?? ''),
        'nominator_name' => (string)($r['nominator_name'] ?? ''),
        'nominator_email' => (string)($r['nominator_email'] ?? ''),
        'status' => (string)$r['status'],
        'note' => (string)($r['note'] ?? ''),
        'is_test' => (int)($r['is_test'] ?? 0) === 1,
        'created_at' => (string)$r['created_at'],
        'ip_tag' => substr((string)($r['ip_hash'] ?? ''), 0, 8),
    ];
}
