<?php
/**
 * Photo of the Month contest (/photos/).
 * Month = first day 00:00 through last day 23:59:59 America/Chicago.
 * Only reader photos published during the current month can receive votes
 * (editorial photos are never eligible; photo-contest-data.php lists the eligible keys).
 *
 * One vote per visitor per month. A visitor is recognised by BOTH a hashed network
 * (IPv6 /64) and a browser id (HttpOnly cookie, falling back to a localStorage token).
 * Raw IPs are never stored.
 *
 * Winner: most votes; ties go to the earlier submission (published_at, then pipeline id).
 *
 * POST (JSON or form):
 *   {action:"tally", client?}                         -> counts, mine, daysLeft, tk (signed timer token)
 *   {action:"vote", photo, tk, client?, website?}     -> records one vote
 * X-Pipeline-Token only:
 *   {action:"results", month:"YYYY-MM"}               -> counts + winner for a month
 *   {action:"purge_test", minutes?:N}                 -> deletes test-* votes, and (test cleanup) every vote from the last N minutes
 *   (the token holder may also pass month:"YYYY-MM" to vote/tally in a test month for test-* photos)
 *
 * Anti-abuse: same-site Origin check, honeypot field, a signed token that must be 2 seconds to
 * 6 hours old (so a vote cannot be scripted without first loading the page and waiting),
 * rate limit of 12 attempts/hour per network, unique keys on (month, ip) and (month, browser).
 */
declare(strict_types=1);
define('FVDD_PHOTOVOTE', true);
require __DIR__ . '/photo-lib.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    poll_json(['ok' => false, 'error' => 'Use POST.'], 405);
}
$in = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($in)) {
    $in = $_POST;
}
$action = (string)($in['action'] ?? 'tally');
$cfg = poll_config();
$token = (string)($cfg['pipeline_token'] ?? '');
$given = (string)($_SERVER['HTTP_X_PIPELINE_TOKEN'] ?? '');
$isPipe = $token !== '' && $given !== '' && hash_equals($token, $given);

$data = @include __DIR__ . '/photo-contest-data.php';
$photos = (is_array($data) && isset($data['photos']) && is_array($data['photos'])) ? $data['photos'] : [];

function pc_month(?DateTimeImmutable $d = null): string {
    return ($d ?? poll_now())->format('Y-m');
}

function pc_days_left(): int {
    $now = poll_now();
    $last = (int)$now->format('t');
    return $last - (int)$now->format('j') + 1;
}

function pc_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS photo_contest_votes (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        photo VARCHAR(24) NOT NULL,
        month CHAR(7) NOT NULL,
        ip_hash CHAR(64) NOT NULL,
        client_hash CHAR(64) NOT NULL,
        created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
        UNIQUE KEY uniq_month_ip (month, ip_hash),
        UNIQUE KEY uniq_month_client (month, client_hash),
        KEY idx_month (month, photo)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function pc_counts(PDO $pdo, string $month): array {
    $st = $pdo->prepare('SELECT photo, COUNT(*) AS n FROM photo_contest_votes WHERE month = ? GROUP BY photo');
    $st->execute([$month]);
    $out = [];
    foreach ($st as $r) {
        $out[(string)$r['photo']] = (int)$r['n'];
    }
    return $out;
}

/** Most votes; ties go to the earlier submission, then the lower pipeline id, then the key. */
function pc_winner(array $counts, array $photos, string $month): ?string {
    $best = null;
    $rank = function (string $p) use ($photos, $counts): array {
        $meta = $photos[$p] ?? [];
        return [-($counts[$p] ?? 0), (string)($meta['at'] ?? '9999-12-31 00:00:00'), (int)($meta['id'] ?? PHP_INT_MAX), $p];
    };
    foreach ($counts as $p => $n) {
        $p = (string)$p;
        $test = str_starts_with($p, 'test-');
        if ($n < 1 || (!$test && (!isset($photos[$p]) || (string)($photos[$p]['month'] ?? '') !== $month))) {
            continue;
        }
        if ($best === null || $rank($p) < $rank($best)) {
            $best = $p;
        }
    }
    return $best;
}

function pc_sign(int $ts): string {
    return $ts . '.' . substr(poll_hmac((string)$ts, 'photo-contest-token'), 0, 32);
}

function pc_token_age(string $tk): ?int {
    if (!preg_match('/^(\d{9,11})\.([a-f0-9]{32})$/', $tk, $m)) {
        return null;
    }
    if (!hash_equals(pc_sign((int)$m[1]), $tk)) {
        return null;
    }
    return time() - (int)$m[1];
}

function pc_fail(string $msg, int $code): void {
    poll_json(['ok' => false, 'error' => $msg], $code);
}

try {
    $pdo = photo_db();
    pc_schema($pdo);
} catch (Throwable $e) {
    pc_fail('Voting is unavailable right now.', 503);
}

if ($isPipe && $action === 'results') {
    $month = preg_match('/^\d{4}-\d{2}$/', (string)($in['month'] ?? '')) ? (string)$in['month'] : '';
    if ($month === '') {
        pc_fail('month required', 400);
    }
    $c = pc_counts($pdo, $month);
    poll_json(['ok' => true, 'month' => $month, 'counts' => (object)$c, 'winner' => pc_winner($c, $photos, $month)]);
}
if ($isPipe && $action === 'purge_test') {
    $n = (int)$pdo->exec("DELETE FROM photo_contest_votes WHERE photo LIKE 'test-%'");
    $mins = (int)($in['minutes'] ?? 0);
    if ($mins > 0 && $mins <= 240) {
        // Test cleanup: also drop every vote cast in the last N minutes (by the database clock).
        $n += (int)$pdo->exec('DELETE FROM photo_contest_votes WHERE created_at >= (NOW(3) - INTERVAL ' . $mins . ' MINUTE)');
        $pdo->exec('DELETE FROM vote_hits WHERE window_start >= ' . (time() - 7200));  // rate-limit counters from the same test window
    }
    poll_json(['ok' => true, 'deleted' => $n]);
}

if (!poll_origin_ok() && !$isPipe) {
    pc_fail('Bad origin.', 403);
}

$month = pc_month();
if ($isPipe && preg_match('/^\d{4}-\d{2}$/', (string)($in['month'] ?? ''))) {
    $month = (string)$in['month'];  // test months for test-* photos only
}
$ipHash = poll_hmac(photo_ip_key(), 'photo-contest|' . $month);

// Browser id: HttpOnly cookie first, localStorage token second. Both are hashed.
$cookieId = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($_COOKIE['fvdd_pc'] ?? '')) ?? '';
$localId = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($in['client'] ?? '')) ?? '';
if (strlen($cookieId) < 16) {
    $cookieId = bin2hex(random_bytes(16));
    if (!headers_sent()) {
        setcookie('fvdd_pc', $cookieId, [
            'expires' => time() + 60 * 86400, 'path' => '/', 'secure' => true,
            'httponly' => true, 'samesite' => 'Lax',
        ]);
    }
}
$cookieHash = poll_hmac($cookieId, 'photo-contest-client|' . $month);
$localHash = strlen($localId) >= 12 ? poll_hmac($localId, 'photo-contest-client|' . $month) : '';
$clientHash = $cookieHash;

function pc_mine(PDO $pdo, string $month, string $ipHash, string $cookieHash, string $localHash): ?string {
    $st = $pdo->prepare('SELECT photo FROM photo_contest_votes WHERE month = ? AND (ip_hash = ? OR client_hash = ? OR client_hash = ?) LIMIT 1');
    $st->execute([$month, $ipHash, $cookieHash, $localHash === '' ? $cookieHash : $localHash]);
    $p = $st->fetchColumn();
    return $p === false ? null : (string)$p;
}

function pc_payload(PDO $pdo, string $month, string $ipHash, string $cookieHash, string $localHash, array $photos, array $extra = []): array {
    $c = pc_counts($pdo, $month);
    return array_merge([
        'ok' => true,
        'month' => $month,
        'counts' => (object)$c,
        'total' => array_sum($c),
        'leader' => pc_winner($c, $photos, $month),
        'mine' => pc_mine($pdo, $month, $ipHash, $cookieHash, $localHash),
        'daysLeft' => pc_days_left(),
        'tk' => pc_sign(time()),
    ], $extra);
}

if ($action === 'tally') {
    poll_json(pc_payload($pdo, $month, $ipHash, $cookieHash, $localHash, $photos));
}

if ($action === 'vote') {
    if (trim((string)($in['website'] ?? '')) !== '') {
        // Honeypot: pretend it worked, record nothing.
        poll_json(pc_payload($pdo, $month, $ipHash, $cookieHash, $localHash, $photos, ['message' => 'Thanks for voting!']));
    }
    if (!$isPipe) {
        $age = pc_token_age((string)($in['tk'] ?? ''));
        if ($age === null || $age > 6 * 3600) {
            pc_fail('Please reload the page and try again.', 400);
        }
        if ($age < 2) {
            pc_fail('Please take a look at the photos first, then vote.', 400);
        }
    }
    $photo = (string)($in['photo'] ?? '');
    $isTest = $isPipe && preg_match('/^test-[a-z0-9-]{1,19}$/', $photo);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}(-\d{1,3})?$/', $photo) && !$isTest) {
        pc_fail('Unknown photo.', 400);
    }
    if (!$isTest && (!isset($photos[$photo]) || (string)($photos[$photo]['month'] ?? '') !== $month)) {
        pc_fail('Voting for that photo is closed. Only this month’s reader photos can get votes.', 400);
    }
    if (!poll_rate_limit($pdo, poll_hmac(photo_ip_key(), 'photo-contest-rate'), 12, 3600)) {
        pc_fail('Too many tries from your network. Please try again later.', 429);
    }
    $already = pc_mine($pdo, $month, $ipHash, $cookieHash, $localHash);
    if ($already !== null) {
        poll_json(pc_payload($pdo, $month, $ipHash, $cookieHash, $localHash, $photos, [
            'already' => true,
            'message' => 'You already voted this month. One vote per visitor each month.',
        ]));
    }
    try {
        $pdo->prepare('INSERT INTO photo_contest_votes (photo, month, ip_hash, client_hash) VALUES (?, ?, ?, ?)')
            ->execute([$photo, $month, $ipHash, $clientHash]);
    } catch (PDOException $e) {
        if ((int)($e->errorInfo[1] ?? 0) === 1062) {
            poll_json(pc_payload($pdo, $month, $ipHash, $cookieHash, $localHash, $photos, [
                'already' => true,
                'message' => 'You already voted this month. One vote per visitor each month.',
            ]));
        }
        pc_fail('Your vote could not be saved. Please try again.', 500);
    }
    poll_json(pc_payload($pdo, $month, $ipHash, $cookieHash, $localHash, $photos, ['message' => 'Thanks for voting!', 'voted' => $photo]));
}

pc_fail('Unknown action.', 400);
