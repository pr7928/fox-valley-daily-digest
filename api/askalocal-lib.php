<?php
/**
 * Shared helpers for Ask a Local on /visit/.
 * Questions and answers publish at once when clean. Sends no email.
 */
declare(strict_types=1);

require_once __DIR__ . '/poll-lib.php';
require_once __DIR__ . '/submit-lib.php';

const AAL_TZ = 'America/Chicago';
const AAL_Q_MIN = 15;
const AAL_Q_MAX = 500;
const AAL_A_MIN = 10;
const AAL_A_MAX = 800;
const AAL_NAME_MAX = 80;
const AAL_FROM_MAX = 80;
const AAL_Q_PER_DAY = 3;
const AAL_A_PER_DAY = 6;
const AAL_REPORTS_TO_HIDE = 3;
const AAL_TOWNS = [
    'batavia' => 'Batavia',
    'geneva' => 'Geneva',
    'st-charles' => 'St. Charles',
    'all' => 'All Three',
    'other' => 'Other',
];
const AAL_Q_TOWNS = ['batavia', 'geneva', 'st-charles', 'all'];
const AAL_A_TOWNS = ['batavia', 'geneva', 'st-charles', 'other'];

function aal_init_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS askalocal_questions (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        display_name VARCHAR(80) NOT NULL,
        visiting_from VARCHAR(80) NOT NULL,
        town VARCHAR(32) NOT NULL,
        body VARCHAR(500) NOT NULL,
        ip_hash CHAR(64) NOT NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'published',
        hold_reason VARCHAR(160) NULL,
        report_count INT UNSIGNED NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_aal_q_status (status, created_at),
        KEY idx_aal_q_ip (ip_hash, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS askalocal_answers (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        question_id INT UNSIGNED NOT NULL,
        display_name VARCHAR(80) NOT NULL,
        town VARCHAR(32) NOT NULL,
        body VARCHAR(800) NOT NULL,
        ip_hash CHAR(64) NOT NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'published',
        hold_reason VARCHAR(160) NULL,
        report_count INT UNSIGNED NOT NULL DEFAULT 0,
        upvotes INT UNSIGNED NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_aal_a_q (question_id, status, upvotes, created_at),
        KEY idx_aal_a_ip (ip_hash, created_at),
        KEY idx_aal_a_status (status, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS askalocal_votes (
        answer_id INT UNSIGNED NOT NULL,
        ip_hash CHAR(64) NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (answer_id, ip_hash)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS askalocal_reports (
        target_type VARCHAR(16) NOT NULL,
        target_id INT UNSIGNED NOT NULL,
        ip_hash CHAR(64) NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (target_type, target_id, ip_hash)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function aal_town_label(string $slug): string {
    return AAL_TOWNS[$slug] ?? $slug;
}

function aal_has_url(string $s): bool {
    return submit_url_count($s) > 0;
}

function aal_banned_hit(string $text): bool {
    $lower = ' ' . mb_strtolower($text) . ' ';
    foreach (SUBMIT_BANNED as $w) {
        if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($w, '/') . '(?![\p{L}\p{N}])/u', $lower)) {
            return true;
        }
    }
    return false;
}

/**
 * @return array{0:string,1:?string} [status, hold_reason]
 */
function aal_screen(PDO $pdo, string $name, string $body, string $extra = ''): array {
    $text = $name . ' ' . $extra . ' ' . $body;
    if (aal_banned_hit($text)) {
        return ['held', 'profanity or banned word'];
    }
    if (preg_match('/(.)\1{5,}|[!?$]{3,}/u', $text)) {
        return ['held', 'repeated characters'];
    }
    if (submit_caps_ratio($body) > 0.7) {
        return ['held', 'all caps'];
    }
    $letters = preg_replace('/[^\p{L}]/u', '', $text) ?? '';
    $latin = preg_replace('/[^\p{Latin}]/u', '', $letters) ?? '';
    if (mb_strlen($letters) > 20 && mb_strlen($latin) / max(1, mb_strlen($letters)) < 0.7) {
        return ['held', 'mostly non-Latin text'];
    }
    if (preg_match('~tricitiescentral~i', $text)) {
        return ['held', 'competitor content'];
    }
    return ['published', null];
}

function aal_day_start_sql(): string {
    return poll_now()->setTime(0, 0, 0)->format('Y-m-d H:i:s');
}

function aal_rate_ok(PDO $pdo, string $table, string $ipHash, int $limit): bool {
    $st = $pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE ip_hash = ? AND created_at >= ?");
    $st->execute([$ipHash, aal_day_start_sql()]);
    return ((int)$st->fetchColumn()) < $limit;
}

function aal_public_question(array $r): array {
    return [
        'id' => (int)$r['id'],
        'display_name' => (string)$r['display_name'],
        'visiting_from' => (string)$r['visiting_from'],
        'town' => (string)$r['town'],
        'town_label' => aal_town_label((string)$r['town']),
        'body' => (string)$r['body'],
        'created_at' => (string)$r['created_at'],
    ];
}

function aal_public_answer(array $r): array {
    return [
        'id' => (int)$r['id'],
        'question_id' => (int)$r['question_id'],
        'display_name' => (string)$r['display_name'],
        'town' => (string)$r['town'],
        'town_label' => aal_town_label((string)$r['town']),
        'body' => (string)$r['body'],
        'upvotes' => (int)$r['upvotes'],
        'created_at' => (string)$r['created_at'],
    ];
}

function aal_admin_row(array $r, string $kind): array {
    $base = [
        'kind' => $kind,
        'id' => (int)$r['id'],
        'display_name' => (string)$r['display_name'],
        'town' => (string)$r['town'],
        'body' => (string)$r['body'],
        'status' => (string)$r['status'],
        'hold_reason' => (string)($r['hold_reason'] ?? ''),
        'report_count' => (int)$r['report_count'],
        'created_at' => (string)$r['created_at'],
        'ip_hash' => (string)($r['ip_hash'] ?? ''),
    ];
    if ($kind === 'question') {
        $base['visiting_from'] = (string)($r['visiting_from'] ?? '');
    } else {
        $base['question_id'] = (int)($r['question_id'] ?? 0);
        $base['upvotes'] = (int)($r['upvotes'] ?? 0);
    }
    return $base;
}

/** @return list<array{question:array,answers:list<array>}> */
function aal_live_threads(PDO $pdo): array {
    $qs = $pdo->query("SELECT * FROM askalocal_questions WHERE status = 'published' ORDER BY created_at DESC, id DESC LIMIT 200")
        ->fetchAll(PDO::FETCH_ASSOC);
    if (!$qs) {
        return [];
    }
    $ids = array_map(static fn($r) => (int)$r['id'], $qs);
    $in = implode(',', array_map('intval', $ids));
    $ans = $pdo->query("SELECT * FROM askalocal_answers WHERE status = 'published' AND question_id IN ($in)
        ORDER BY upvotes DESC, created_at DESC, id DESC")->fetchAll(PDO::FETCH_ASSOC);
    $byQ = [];
    foreach ($ans as $a) {
        $byQ[(int)$a['question_id']][] = aal_public_answer($a);
    }
    $threads = [];
    foreach ($qs as $q) {
        $threads[] = [
            'question' => aal_public_question($q),
            'answers' => $byQ[(int)$q['id']] ?? [],
        ];
    }
    return $threads;
}

function aal_table_for(string $kind): ?string {
    return $kind === 'question' ? 'askalocal_questions' : ($kind === 'answer' ? 'askalocal_answers' : null);
}
