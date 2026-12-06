<?php
/**
 * Photo of the Month contest (/photos/).
 * Month = first day 00:00 through last day 23:59:59 America/Chicago.
 * Only reader photos published during the current month can receive votes
 * (editorial photos are never eligible; photo-contest-data.php lists the eligible keys).
 *
 * Three categories (Landscapes & Places, Pets, People & Community; Paul, Dec 6, 2026).
 * One vote per device (browser) per category per month, and up to 4 votes per household
 * (hashed IPv6 /64 or IPv4) per category per month. A vote in one category never blocks or
 * replaces a vote in another. A photo's category comes from photo-contest-data.php. A device is recognised by a hashed browser id
 * (HttpOnly cookie, falling back to a localStorage token). Raw IPs are never stored.
 *
 * Winner (per category): most votes; ties go to the earlier submission (published_at, then pipeline id).
 * Month-end rollup (fewer than 3 entries in a category) is applied by photo.py finalize_closed_months.
 *
 * Live Top 4 counts for the gallery are served by GET /api/photo-contest-status.php
 * (cached to one database read per minute). A successful vote drops that snapshot.
 *
 * POST (JSON or form):
 *   {action:"tally", client?}                         -> counts, mine {category: photo|null}, household per category, daysLeft, tk
 *   {action:"vote", photo, tk, client?, website?}     -> records one vote
 * X-Pipeline-Token only:
 *   {action:"results", month:"YYYY-MM"}               -> counts + winner for a month
 *   {action:"purge_test", minutes?:N}                 -> deletes test-* votes, and (test cleanup) every vote from the last N minutes
 *   {action:"export_month", month:"YYYY-MM"}          -> all vote rows for that month, plus today's vote_hits (backup)
 *   {action:"reset_month", month:"YYYY-MM", confirm:"reset"} -> deletes that month's votes, today's vote_hits, and the live tally snapshot
 *   (the token holder may also pass month:"YYYY-MM" to vote/tally in a test month for test-* photos,
 *    and category:KEY to place a test-* photo in a category)
 *
 * Anti-abuse: same-site Origin check, honeypot field, a signed token that must be 2 seconds to
 * 6 hours old (so a vote cannot be scripted without first loading the page and waiting),
 * rate limit of 24 attempts/hour per network, unique on (month, category, browser),
 * and a cap of 4 votes per (month, category, hashed network).
 */
declare(strict_types=1);
define('FVDD_PHOTOVOTE', true);
require __DIR__ . '/photo-contest-lib.php';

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
    $byCat = [];
    foreach (array_keys(PC_CATEGORIES) as $cat) {
        $byCat[$cat] = pc_winner($c, $photos, $month, $cat);
    }
    poll_json(['ok' => true, 'month' => $month, 'counts' => (object)$c, 'winner' => pc_winner($c, $photos, $month),
        'winners' => (object)$byCat]);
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

function pc_hits_cutoff(): int {
    return (new DateTimeImmutable('today', new DateTimeZone('America/Chicago')))->getTimestamp();
}

if ($isPipe && $action === 'export_month') {
    $month = preg_match('/^\d{4}-\d{2}$/', (string)($in['month'] ?? '')) ? (string)$in['month'] : '';
    if ($month === '') {
        pc_fail('month required', 400);
    }
    $st = $pdo->prepare('SELECT id, photo, month, category, ip_hash, client_hash, created_at FROM photo_contest_votes WHERE month = ? ORDER BY id');
    $st->execute([$month]);
    $votes = $st->fetchAll();
    $counts = [];
    foreach ($votes as $row) {
        $k = (string)$row['photo'];
        $counts[$k] = ($counts[$k] ?? 0) + 1;
    }
    $cutoff = pc_hits_cutoff();
    $hitsSt = $pdo->prepare('SELECT ip_hash, window_start, hits FROM vote_hits WHERE window_start >= ? ORDER BY window_start, ip_hash');
    $hitsSt->execute([$cutoff]);
    $hits = $hitsSt->fetchAll();
    $otherSt = $pdo->query('SELECT month, COUNT(*) AS n FROM photo_contest_votes WHERE month <> ' . $pdo->quote($month) . ' GROUP BY month');
    $other = [];
    foreach ($otherSt as $r) {
        $other[(string)$r['month']] = (int)$r['n'];
    }
    poll_json([
        'ok' => true,
        'month' => $month,
        'exported_at' => poll_now()->format(DateTimeInterface::ATOM),
        'votes' => $votes,
        'counts' => (object)$counts,
        'total' => count($votes),
        'vote_hits' => $hits,
        'vote_hits_cutoff' => $cutoff,
        'other_months' => (object)$other,
    ]);
}

if ($isPipe && $action === 'reset_month') {
    $month = preg_match('/^\d{4}-\d{2}$/', (string)($in['month'] ?? '')) ? (string)$in['month'] : '';
    if ($month === '') {
        pc_fail('month required', 400);
    }
    if ((string)($in['confirm'] ?? '') !== 'reset') {
        pc_fail('confirm=reset required', 400);
    }
    $countSt = $pdo->prepare('SELECT photo, COUNT(*) AS n FROM photo_contest_votes WHERE month = ? GROUP BY photo');
    $countSt->execute([$month]);
    $before = [];
    foreach ($countSt as $r) {
        $before[(string)$r['photo']] = (int)$r['n'];
    }
    $del = $pdo->prepare('DELETE FROM photo_contest_votes WHERE month = ?');
    $del->execute([$month]);
    $deletedVotes = $del->rowCount();
    $cutoff = pc_hits_cutoff();
    $hitsDel = $pdo->prepare('DELETE FROM vote_hits WHERE window_start >= ?');
    $hitsDel->execute([$cutoff]);
    $deletedHits = $hitsDel->rowCount();
    $cacheFile = pc_cache_file($month);
    $cacheDropped = false;
    if ($cacheFile !== null && is_file($cacheFile)) {
        $cacheDropped = @unlink($cacheFile);
    }
    $leftSt = $pdo->prepare('SELECT COUNT(*) FROM photo_contest_votes WHERE month = ?');
    $leftSt->execute([$month]);
    $left = (int)$leftSt->fetchColumn();
    poll_json([
        'ok' => true,
        'month' => $month,
        'deleted_votes' => $deletedVotes,
        'deleted_by_photo' => (object)$before,
        'deleted_vote_hits' => $deletedHits,
        'votes_remaining' => $left,
        'cache_dropped' => $cacheDropped,
    ]);
}

if (!poll_origin_ok() && !$isPipe) {
    pc_fail('Bad origin.', 403);
}

$month = pc_month();
if ($isPipe && preg_match('/^\d{4}-\d{2}$/', (string)($in['month'] ?? ''))) {
    $month = (string)$in['month'];  // test months for test-* photos only
}
$ipHash = poll_hmac(photo_ip_key(), 'photo-contest|' . $month);
if ($isPipe && preg_match('/^[a-z0-9-]{4,32}$/', (string)($in['network'] ?? ''))) {
    // Test hook: let pipeline tests share one fake household network without changing live votes.
    $ipHash = poll_hmac('test-network|' . $in['network'], 'photo-contest|' . $month);
}

// Browser id: HttpOnly cookie first, localStorage token second. Both are hashed.
$cookieId = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($_COOKIE['fvdd_pc'] ?? '')) ?? '';
$localId = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($in['client'] ?? '')) ?? '';
if (strlen($cookieId) < 16) {
    // No cookie yet (or it was cleared): reuse this browser's localStorage id so the device keeps its votes.
    $cookieId = strlen($localId) >= 16 ? substr($localId, 0, 64) : bin2hex(random_bytes(16));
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

/** @return array<string,?string> this device's pick in each category this month (null = not voted yet). */
function pc_mine_all(PDO $pdo, string $month, string $cookieHash, string $localHash): array {
    // Per device only; a second device on the same network must be able to vote.
    $second = $localHash === '' ? $cookieHash : $localHash;
    $out = array_fill_keys(array_keys(PC_CATEGORIES), null);
    $st = $pdo->prepare('SELECT category, photo FROM photo_contest_votes WHERE month = ? AND (client_hash = ? OR client_hash = ?) ORDER BY id');
    $st->execute([$month, $cookieHash, $second]);
    foreach ($st as $r) {
        $c = (string)$r['category'];
        if (array_key_exists($c, $out) && $out[$c] === null) {
            $out[$c] = (string)$r['photo'];
        }
    }
    return $out;
}

function pc_payload(PDO $pdo, string $month, string $ipHash, string $cookieHash, string $localHash, array $photos, array $extra = []): array {
    $c = pc_counts($pdo, $month);
    $hh = pc_household_counts($pdo, $month, $ipHash);
    $full = array_map(static fn(int $n): bool => $n >= PC_HOUSEHOLD_CAP, $hh);
    $leaders = [];
    foreach (array_keys(PC_CATEGORIES) as $cat) {
        $leaders[$cat] = pc_winner($c, $photos, $month, $cat);
    }
    return array_merge([
        'ok' => true,
        'month' => $month,
        'categories' => PC_CATEGORIES,
        'counts' => (object)$c,
        'total' => array_sum($c),
        'leader' => pc_winner($c, $photos, $month),
        'leaders' => (object)$leaders,
        'mine' => (object)pc_mine_all($pdo, $month, $cookieHash, $localHash),
        'householdCount' => (object)$hh,
        'householdCap' => PC_HOUSEHOLD_CAP,
        'householdFull' => (object)$full,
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
    if (!poll_rate_limit($pdo, poll_hmac(photo_ip_key(), 'photo-contest-rate'), 24, 3600)) {
        pc_fail('Too many tries from your network. Please try again later.', 429);
    }
    $category = pc_category_of($photos, $photo);
    if ($isTest && isset(PC_CATEGORIES[(string)($in['category'] ?? '')])) {
        $category = (string)$in['category'];
    }
    $catName = PC_CATEGORIES[$category];
    $already = pc_mine_all($pdo, $month, $cookieHash, $localHash)[$category];
    $alreadyMsg = "You've already voted in {$catName} this month.";
    if ($already !== null) {
        poll_json(pc_payload($pdo, $month, $ipHash, $cookieHash, $localHash, $photos, [
            'already' => true, 'category' => $category, 'message' => $alreadyMsg,
        ]));
    }
    try {
        $pdo->beginTransaction();
        $lock = $pdo->prepare('SELECT id FROM photo_contest_votes WHERE month = ? AND category = ? AND ip_hash = ? FOR UPDATE');
        $lock->execute([$month, $category, $ipHash]);
        $hh = pc_household_count($pdo, $month, $category, $ipHash);
        if ($hh >= PC_HOUSEHOLD_CAP) {
            $pdo->rollBack();
            poll_json(pc_payload($pdo, $month, $ipHash, $cookieHash, $localHash, $photos, [
                'household_full' => true, 'category' => $category,
                'message' => "This household has reached its 4 {$catName} votes this month. You can still vote in the other categories.",
            ]));
        }
        $pdo->prepare('INSERT INTO photo_contest_votes (photo, month, category, ip_hash, client_hash) VALUES (?, ?, ?, ?, ?)')
            ->execute([$photo, $month, $category, $ipHash, $clientHash]);
        $pdo->commit();
        pc_cache_nudge($month);
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ((int)($e->errorInfo[1] ?? 0) === 1062) {
            poll_json(pc_payload($pdo, $month, $ipHash, $cookieHash, $localHash, $photos, [
                'already' => true, 'category' => $category, 'message' => $alreadyMsg,
            ]));
        }
        pc_fail('Your vote could not be saved. Please try again.', 500);
    }
    poll_json(pc_payload($pdo, $month, $ipHash, $cookieHash, $localHash, $photos,
        ['message' => 'Thanks for voting!', 'voted' => $photo, 'category' => $category]));
}

pc_fail('Unknown action.', 400);
