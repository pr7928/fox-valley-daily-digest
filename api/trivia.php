<?php
/**
 * Friday Fox Valley Trivia answer checker (/trivia/).
 * POST JSON:
 *   {action:"check", issue, q (0-4), choice (0-3)} -> right/wrong, correct index, answer text, fun fact, source
 *   {action:"learn", issue, qs:[0..4]}              -> post-game "Learn more" links for the missed questions (only requested indexes that have one)
 *   {action:"score", issue, score (0-5), missed}    -> records one score per IP per issue (current issue only), returns average
 *                                                       missed is an optional string of five 0/1 chars (1=right, 0=missed/unanswered)
 *   {action:"stats", issue}                         -> average score for an issue
 *   {action:"missed", issue}                        -> Most Missed breakdown + learn-more links, only if the
 *                                                       requester already has a recorded result for the current
 *                                                       issue, or the issue has closed (a newer issue is current)
 * The answer key (trivia-data.php) is written by trivia.py and holds only the
 * current and past issues. MySQL via polls-config.php; hashed-IP rate limit.
 * No email is sent.
 */
declare(strict_types=1);
define('FVDD_TRIVIA', true);
require __DIR__ . '/poll-lib.php';

const TRIVIA_PER = 5;
const TRIVIA_MIN_MISSED_PLAYS = 5;

/** @return string|null Canonical five-character 0/1 string, or null if omitted. @throws InvalidArgumentException */
function trivia_parse_missed(mixed $raw, int $score, int $per = TRIVIA_PER): ?string {
    if ($raw === null || $raw === '') {
        return null;
    }
    if (is_array($raw)) {
        if (count($raw) !== $per) {
            throw new InvalidArgumentException('missed must have one result per question.');
        }
        $bits = '';
        foreach (array_values($raw) as $v) {
            if ($v === true || $v === 1 || $v === '1') {
                $bits .= '1';
            } elseif ($v === false || $v === 0 || $v === '0') {
                $bits .= '0';
            } else {
                throw new InvalidArgumentException('Each missed result must be 0 or 1.');
            }
        }
    } elseif (is_string($raw)) {
        $bits = $raw;
        if (!preg_match('/^[01]{' . $per . '}$/', $bits)) {
            throw new InvalidArgumentException('missed must be five 0 or 1 digits.');
        }
    } else {
        throw new InvalidArgumentException('missed must be five 0 or 1 digits.');
    }
    if (substr_count($bits, '1') !== $score) {
        throw new InvalidArgumentException('missed does not match the score.');
    }
    return $bits;
}

function trivia_ensure_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS trivia_scores (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        issue INT UNSIGNED NOT NULL,
        ip_hash CHAR(64) NOT NULL,
        score TINYINT UNSIGNED NOT NULL,
        missed CHAR(5) NULL DEFAULT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_issue_ip (issue, ip_hash),
        KEY idx_issue (issue)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    try {
        $pdo->exec('ALTER TABLE trivia_scores ADD COLUMN missed CHAR(5) NULL DEFAULT NULL');
    } catch (Throwable $e) {
        $msg = strtolower($e->getMessage());
        if (!str_contains($msg, 'duplicate column') && !str_contains($msg, '1060')) {
            throw $e;
        }
    }
}

function trivia_db_stats(PDO $pdo, int $issue): array {
    trivia_ensure_schema($pdo);
    $st = $pdo->prepare('SELECT COUNT(*) AS n, AVG(score) AS a FROM trivia_scores WHERE issue = ?');
    $st->execute([$issue]);
    $row = $st->fetch() ?: ['n' => 0, 'a' => null];
    $n = (int)$row['n'];
    return ['plays' => $n, 'avg' => $n > 0 ? round((float)$row['a'], 1) : null];
}

function trivia_may_view_missed(?PDO $pdo, int $issue, int $latest, string $ipHash): bool {
    if ($issue !== $latest) {
        return true;
    }
    if (!$pdo || $ipHash === '') {
        return false;
    }
    $st = $pdo->prepare('SELECT 1 FROM trivia_scores WHERE issue = ? AND ip_hash = ? LIMIT 1');
    $st->execute([$issue, $ipHash]);
    return (bool)$st->fetchColumn();
}

function trivia_learn_link(array $item): ?array {
    $l = $item['l'] ?? null;
    if (is_array($l) && !empty($l['u']) && !empty($l['t']) && preg_match('#^https?://#i', (string)$l['u'])) {
        return ['url' => (string)$l['u'], 'label' => (string)$l['t']];
    }
    return null;
}

/** Tally per-question misses from stored bitstrings. Omits item details until enough plays exist. */
function trivia_tally_missed(array $bitstrings, array $iss): array {
    $per = count($iss['q'] ?? []);
    if ($per < 1) {
        return ['plays' => 0, 'min_plays' => TRIVIA_MIN_MISSED_PLAYS, 'ready' => false, 'items' => []];
    }
    $missedN = array_fill(0, $per, 0);
    $plays = 0;
    foreach ($bitstrings as $bits) {
        $bits = (string)$bits;
        if (!preg_match('/^[01]{' . $per . '}$/', $bits)) {
            continue;
        }
        $plays++;
        for ($i = 0; $i < $per; $i++) {
            if ($bits[$i] === '0') {
                $missedN[$i]++;
            }
        }
    }
    $ready = $plays >= TRIVIA_MIN_MISSED_PLAYS;
    $items = [];
    if ($ready) {
        for ($i = 0; $i < $per; $i++) {
            if ($missedN[$i] < 1) {
                continue;
            }
            $item = [
                'q' => $i,
                'missed_pct' => (int)round(100 * $missedN[$i] / $plays),
                'missed_n' => $missedN[$i],
                'plays' => $plays,
            ];
            $link = trivia_learn_link($iss['q'][$i] ?? []);
            if ($link) {
                $item['link'] = $link;
            }
            $items[] = $item;
        }
        usort($items, static function (array $a, array $b): int {
            if ($a['missed_pct'] !== $b['missed_pct']) {
                return $b['missed_pct'] <=> $a['missed_pct'];
            }
            if ($a['missed_n'] !== $b['missed_n']) {
                return $b['missed_n'] <=> $a['missed_n'];
            }
            return $a['q'] <=> $b['q'];
        });
    }
    return [
        'plays' => $plays,
        'min_plays' => TRIVIA_MIN_MISSED_PLAYS,
        'ready' => $ready,
        'items' => $items,
    ];
}

function trivia_missed_breakdown(PDO $pdo, int $issue, array $iss): array {
    $st = $pdo->prepare('SELECT missed FROM trivia_scores WHERE issue = ? AND missed IS NOT NULL');
    $st->execute([$issue]);
    $bits = [];
    while ($row = $st->fetch()) {
        $bits[] = (string)($row['missed'] ?? '');
    }
    return trivia_tally_missed($bits, $iss);
}

if (defined('FVDD_TRIVIA_LIB_ONLY')) {
    return;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    poll_json(['ok' => false, 'error' => 'Use POST.'], 405);
}
if (!poll_origin_ok()) {
    poll_json(['ok' => false, 'error' => 'Bad origin.'], 403);
}
$key = require __DIR__ . '/trivia-data.php';
if (!is_array($key) || empty($key['issues'])) {
    poll_json(['ok' => false, 'error' => 'No trivia is posted yet.'], 503);
}
$in = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($in)) {
    $in = $_POST;
}
$issue = filter_var($in['issue'] ?? null, FILTER_VALIDATE_INT);
if ($issue === false || !isset($key['issues'][(string)$issue])) {
    poll_json(['ok' => false, 'error' => 'That trivia issue is not available.'], 404);
}
$iss = $key['issues'][(string)$issue];
$action = (string)($in['action'] ?? 'check');
$latest = (int)($key['latest'] ?? 0);

$pdo = null;
$ipHash = '';
try {
    $pdo = poll_db();
    $ipHash = poll_hmac(poll_client_ip(), 'trivia-game');
    if (!poll_rate_limit($pdo, $ipHash, 60, 60)) {
        poll_json(['ok' => false, 'error' => 'Too many tries. Please wait a minute.'], 429);
    }
} catch (Throwable $e) {
    $pdo = null; // answers still work without the database
}

if ($action === 'check') {
    $q = filter_var($in['q'] ?? null, FILTER_VALIDATE_INT);
    $c = filter_var($in['choice'] ?? null, FILTER_VALIDATE_INT);
    if ($q === false || $q < 0 || $q >= count($iss['q'])) {
        poll_json(['ok' => false, 'error' => 'Unknown question.'], 400);
    }
    if ($c === false || $c < 0 || $c > 3) {
        poll_json(['ok' => false, 'error' => 'Pick one of the four choices.'], 400);
    }
    $item = $iss['q'][$q];
    poll_json([
        'ok' => true, 'issue' => (int)$issue, 'q' => (int)$q, 'choice' => (int)$c,
        'correct' => (int)$c === (int)$item['c'],
        'answer' => ['index' => (int)$item['c'], 'text' => $item['a'], 'fact' => $item['f'], 'source' => $item['s']],
    ]);
}

if ($action === 'learn') {
    // Called by js/trivia.js only after the game is over, for missed/unanswered questions.
    // Links are never part of the page, the question list, or the "check" response.
    $out = [];
    $qs = is_array($in['qs'] ?? null) ? array_slice($in['qs'], 0, 5) : [];
    foreach ($qs as $qi) {
        $qi = filter_var($qi, FILTER_VALIDATE_INT);
        if ($qi === false || $qi < 0 || $qi >= count($iss['q'])) {
            continue;
        }
        $l = trivia_learn_link($iss['q'][$qi]);
        if ($l) {
            $out[(string)$qi] = $l;
        }
    }
    poll_json(['ok' => true, 'issue' => (int)$issue, 'links' => (object)$out]);
}

if ($action === 'missed') {
    $closed = (int)$issue !== $latest;
    $allowed = trivia_may_view_missed($pdo, (int)$issue, $latest, $ipHash);
    if (!$allowed) {
        poll_json(['ok' => true, 'issue' => (int)$issue, 'allowed' => false, 'closed' => false]);
    }
    $out = [
        'ok' => true,
        'issue' => (int)$issue,
        'allowed' => true,
        'closed' => $closed,
        'ready' => false,
        'plays' => 0,
        'min_plays' => TRIVIA_MIN_MISSED_PLAYS,
        'items' => [],
    ];
    if ($pdo) {
        try {
            trivia_ensure_schema($pdo);
            $out = array_merge($out, trivia_missed_breakdown($pdo, (int)$issue, $iss));
        } catch (Throwable $e) {
            // List stays empty; the page shows a friendly note.
        }
    }
    poll_json($out);
}

if ($action === 'score' || $action === 'stats') {
    $stats = null;
    if ($pdo) {
        try {
            if ($action === 'score' && (int)$issue === $latest) {
                $s = filter_var($in['score'] ?? null, FILTER_VALIDATE_INT);
                if ($s !== false && $s >= 0 && $s <= 5) {
                    $missed = null;
                    try {
                        $missed = trivia_parse_missed($in['missed'] ?? null, (int)$s);
                    } catch (InvalidArgumentException $e) {
                        poll_json(['ok' => false, 'error' => $e->getMessage()], 400);
                    }
                    trivia_ensure_schema($pdo);
                    $pdo->prepare('INSERT IGNORE INTO trivia_scores (issue, ip_hash, score, missed) VALUES (?, ?, ?, ?)')
                        ->execute([(int)$issue, $ipHash, (int)$s, $missed]);
                }
            }
            $stats = trivia_db_stats($pdo, (int)$issue);
        } catch (Throwable $e) {
            $stats = null;
        }
    }
    poll_json(['ok' => true, 'issue' => (int)$issue, 'stats' => $stats]);
}

poll_json(['ok' => false, 'error' => 'Unknown action.'], 400);
