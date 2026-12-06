<?php
/**
 * Friday Fox Valley Trivia answer checker (/trivia/).
 * POST JSON:
 *   {action:"check", issue, q (0-4), choice (0-3)} -> right/wrong, correct index, answer text, fun fact, source
 *   {action:"learn", issue, qs:[0..4]}              -> post-game "Learn more" links for the missed questions (only requested indexes that have one)
 *   {action:"score", issue, score (0-5)}           -> records one score per IP per issue (current issue only), returns average
 *   {action:"stats", issue}                         -> average score for an issue
 * The answer key (trivia-data.php) is written by trivia.py and holds only the
 * current and past issues. MySQL via polls-config.php; hashed-IP rate limit.
 * No email is sent.
 */
declare(strict_types=1);
define('FVDD_TRIVIA', true);
require __DIR__ . '/poll-lib.php';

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

function trivia_db_stats(PDO $pdo, int $issue): array {
    $pdo->exec("CREATE TABLE IF NOT EXISTS trivia_scores (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        issue INT UNSIGNED NOT NULL,
        ip_hash CHAR(64) NOT NULL,
        score TINYINT UNSIGNED NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_issue_ip (issue, ip_hash),
        KEY idx_issue (issue)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $st = $pdo->prepare('SELECT COUNT(*) AS n, AVG(score) AS a FROM trivia_scores WHERE issue = ?');
    $st->execute([$issue]);
    $row = $st->fetch() ?: ['n' => 0, 'a' => null];
    $n = (int)$row['n'];
    return ['plays' => $n, 'avg' => $n > 0 ? round((float)$row['a'], 1) : null];
}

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
        $l = $iss['q'][$qi]['l'] ?? null;
        if (is_array($l) && !empty($l['u']) && !empty($l['t']) && preg_match('#^https?://#i', (string)$l['u'])) {
            $out[(string)$qi] = ['url' => (string)$l['u'], 'label' => (string)$l['t']];
        }
    }
    poll_json(['ok' => true, 'issue' => (int)$issue, 'links' => (object)$out]);
}

if ($action === 'score' || $action === 'stats') {
    $stats = null;
    if ($pdo) {
        try {
            if ($action === 'score' && (int)$issue === $latest) {
                $s = filter_var($in['score'] ?? null, FILTER_VALIDATE_INT);
                if ($s !== false && $s >= 0 && $s <= 5) {
                    trivia_db_stats($pdo, (int)$issue);
                    $pdo->prepare('INSERT IGNORE INTO trivia_scores (issue, ip_hash, score) VALUES (?, ?, ?)')
                        ->execute([(int)$issue, $ipHash, (int)$s]);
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
