<?php
/**
 * Legal Statements clickwrap: require agreement on visitor submissions,
 * and record a timestamp plus the Legal page effective date.
 *
 * Paul, Dec. 1, 2026 (t314u). Included by public POST endpoints.
 */
declare(strict_types=1);

const LEGAL_EFFECTIVE = '2026-12-01';
const LEGAL_AGREE_ERROR = 'Please confirm you have read and agree to the Legal Statements.';

function legal_consent_accepted(): bool {
    $raw = $_POST['legal_agree'] ?? $_POST['legalAgree'] ?? '';
    if (is_array($raw)) {
        $raw = reset($raw);
    }
    $v = strtolower(trim((string)$raw));
    return in_array($v, ['1', 'yes', 'on', 'true', 'agreed'], true);
}

function legal_consent_stamp(): array {
    try {
        $now = new DateTime('now', new DateTimeZone('America/Chicago'));
    } catch (Throwable $e) {
        $now = new DateTime('now');
    }
    return [
        'agreed_at' => $now->format('Y-m-d H:i:s'),
        'legal_effective' => LEGAL_EFFECTIVE,
    ];
}

function legal_consent_ensure(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS legal_agreements (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        source VARCHAR(40) NOT NULL,
        record_id VARCHAR(64) NOT NULL DEFAULT '',
        agreed_at DATETIME NOT NULL,
        legal_effective DATE NOT NULL,
        ip_hash CHAR(64) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_la_source (source, record_id),
        KEY idx_la_created (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

/**
 * Persist the agreement next to a stored submission. Never throws.
 */
function legal_consent_record(?PDO $pdo, string $source, $recordId, string $ipHash = ''): void {
    if (!$pdo) {
        return;
    }
    try {
        legal_consent_ensure($pdo);
        $st = legal_consent_stamp();
        $stmt = $pdo->prepare(
            'INSERT INTO legal_agreements (source, record_id, agreed_at, legal_effective, ip_hash) VALUES (?,?,?,?,?)'
        );
        $stmt->execute([
            mb_substr($source, 0, 40),
            mb_substr((string)$recordId, 0, 64),
            $st['agreed_at'],
            $st['legal_effective'],
            mb_substr($ipHash, 0, 64),
        ]);
    } catch (Throwable $e) {
        error_log('legal_consent_record failed: ' . $e->getMessage());
    }
}
