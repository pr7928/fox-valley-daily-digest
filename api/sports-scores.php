<?php
/**
 * Fox Valley School Sports fan scores. See sports-lib.php.
 *   GET  ?feed=1[&since=ID][&pk=KEY]   published reports from the last 48 hours (JSON)
 *   POST game_id|other_game, home_score, away_score, period, note?, display_name?, agree, website (honeypot), started, pk
 * Clean reports publish at once (labeled "Fan reported" on the page); flagged ones and TEST reports are held and never shown on the public feed.
 */
declare(strict_types=1);
@include_once __DIR__ . '/ntfy-lib.php';
require_once __DIR__ . '/sports-lib.php';

header('X-Robots-Tag: noindex, nofollow');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'GET') {
    if (SPORTS_PREVIEW_ONLY && !sports_preview_key_ok((string)($_GET['pk'] ?? ''))) poll_json(['ok' => false, 'error' => 'Preview only'], 403);
    try {
        $pdo = poll_db();
        sports_init_schema($pdo);
        $since = max(0, (int)($_GET['since'] ?? 0));
        $st = $pdo->prepare("SELECT * FROM sports_reports WHERE status = 'published' AND is_test = 0 AND id > ? AND created_ts >= ? AND is_preview = ? ORDER BY id DESC LIMIT 400");
        $st->execute([$since, time() - SPORTS_FEED_HOURS * 3600, SPORTS_PREVIEW_ONLY ? 1 : 0]);
        $rows = array_map('sports_public_row', $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
        // ids still published (so a hidden report disappears from open pages on the next refresh)
        $live = $pdo->prepare("SELECT id FROM sports_reports WHERE status = 'published' AND is_test = 0 AND created_ts >= ? AND is_preview = ?");
        $live->execute([time() - SPORTS_FEED_HOURS * 3600, SPORTS_PREVIEW_ONLY ? 1 : 0]);
        poll_json(['ok' => true, 'now' => (new DateTimeImmutable('now', new DateTimeZone('America/Chicago')))->format(DATE_ATOM),
            'reports' => $rows, 'live_ids' => array_map('intval', $live->fetchAll(PDO::FETCH_COLUMN) ?: [])]);
    } catch (Throwable $e) {
        error_log('sports feed failed: ' . $e->getMessage());
        poll_json(['ok' => false, 'error' => 'Feed unavailable'], 500);
    }
}

function sp_done(bool $ok, string $state, string $message, int $code = 200, ?array $row = null): void {
    if ($ok && in_array($state, ['published', 'held'], true) && SPORTS_NTFY_ENABLED && !SPORTS_PREVIEW_ONLY && function_exists('ntfy_submission') && !((int)($row['is_test'] ?? 0))) {
        ntfy_submission('Sports score', $state === 'published' ? 'posted' : 'held',
            ['title' => $state === 'published' && $row ? ($row['game_label'] . ' ' . $row['home_score'] . '-' . $row['away_score'] . ' ' . $row['period']) : '',
             'town' => $row ? (string)(NTFY_TOWNS[$row['town'] ?? ''] ?? '') : '', 'url' => '/sports/']);
    }
    poll_json(['ok' => $ok, 'state' => $state === 'quiet' ? 'published' : $state, 'message' => $message] + ($row && $ok && $state !== 'held' ? ['report' => $row['public'] ?? null] : []), $ok ? 200 : $code);
}

if ($method !== 'POST') { header('Allow: GET, POST'); poll_json(['ok' => false, 'error' => 'GET or POST'], 405); }
if (SPORTS_PREVIEW_ONLY && !sports_preview_key_ok((string)($_POST['pk'] ?? ''))) poll_json(['ok' => false, 'error' => 'Preview only'], 403);
if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 8192) sp_done(false, 'error', 'That update is too large.', 413);
if (!poll_origin_ok()) sp_done(false, 'error', 'Invalid request.', 403);
const SP_THANKS = 'Thanks! Your score is posted, labeled “Fan reported.”';
const SP_HELD = 'Thanks! Your update was received. It will show after a quick check.';
if (trim((string)($_POST['website'] ?? '')) !== '') sp_done(true, 'quiet', SP_THANKS);
$started = (int)($_POST['started'] ?? 0);
if ($started > 0 && (time() * 1000 - $started) < 2500) sp_done(true, 'quiet', SP_THANKS);
if (!in_array(strtolower((string)($_POST['agree'] ?? '')), ['1', 'on', 'yes', 'true'], true)) sp_done(false, 'error', 'Please check the box to confirm the score is real and family friendly.', 400);

$games = sports_games();
$gid = preg_replace('/[^a-f0-9]/', '', (string)($_POST['game_id'] ?? '')) ?? '';
$other = vl_clean((string)($_POST['other_game'] ?? ''), 120);
$hold = [];
$game = null;
if ($gid !== '' && isset($games[$gid])) {
    $game = $games[$gid];
    $today = new DateTimeImmutable('today', new DateTimeZone('America/Chicago'));
    $gd = DateTimeImmutable::createFromFormat('!Y-m-d', (string)$game['d'], new DateTimeZone('America/Chicago'));
    $diff = $gd ? (int)$today->diff($gd)->format('%r%a') : 99;
    if ($diff > 0) sp_done(false, 'error', 'That game hasn’t started yet. Please post scores on game day.', 400);
    if ($diff < -3) sp_done(false, 'error', 'That game is too old to report here.', 400);
    $label = (string)$game['l'];
} elseif (($_POST['game_id'] ?? '') === 'other') {
    if (mb_strlen($other) < 6) sp_done(false, 'error', 'Please tell us which game, for example “Holy Cross vs St. Peter, 8th grade boys basketball.”', 400);
    $label = 'Not listed: ' . $other;
    $hold[] = 'game not on the schedule (check it is real and local)';
} else {
    sp_done(false, 'error', 'Please pick the game from the list.', 400);
}
$hs = trim((string)($_POST['home_score'] ?? ''));
$as = trim((string)($_POST['away_score'] ?? ''));
if (!preg_match('/^\d{1,3}$/', $hs) || !preg_match('/^\d{1,3}$/', $as)) sp_done(false, 'error', 'Please enter both scores as numbers (0 is fine).', 400);
$h = (int)$hs; $a = (int)$as;
if ($h > SPORTS_SCORE_MAX || $a > SPORTS_SCORE_MAX) sp_done(false, 'error', 'That score looks too high. Please check it.', 400);
$period = (string)($_POST['period'] ?? '');
if (!in_array($period, SPORTS_PERIODS, true)) sp_done(false, 'error', 'Please choose the game status (quarter, half, final…).', 400);
$note = vl_clean((string)($_POST['note'] ?? ''), SPORTS_NOTE_MAX);
$name = vl_clean((string)($_POST['display_name'] ?? ''), SPORTS_NAME_MAX);
$flags = array_merge(sports_flags([$note, $name, $other]), $hold);
$isTest = vl_is_test([$note, $name, $other]) ? 1 : 0;

try {
    $pdo = poll_db();
    sports_init_schema($pdo);
    $ip = poll_hmac(poll_client_ip(), 'sports');
    if (!poll_rate_limit($pdo, poll_hmac(poll_client_ip(), 'sports-rate'), SPORTS_BURST_MAX, SPORTS_BURST_WINDOW)) sp_done(false, 'error', 'You’re posting very fast. Please wait a few minutes.', 429);
    $c = $pdo->prepare('SELECT COUNT(*) FROM sports_reports WHERE ip_hash = ? AND created_ts >= ?');
    $c->execute([$ip, time() - 86400]);
    if ((int)$c->fetchColumn() >= SPORTS_PER_DAY) sp_done(false, 'error', 'That’s the daily limit for score updates from this connection. Thank you for keeping everyone posted!', 429);
    // device cookie (random, no personal data): a second throttle that also works when a phone's IP keeps changing
    $dev = preg_replace('/[^a-f0-9]/', '', (string)($_COOKIE['fvdd_sp'] ?? '')) ?? '';
    if (strlen($dev) !== 32) {
        $dev = bin2hex(random_bytes(16));
        setcookie('fvdd_sp', $dev, ['expires' => time() + 86400 * 365, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax']);
    }
    if (!poll_rate_limit($pdo, poll_hmac($dev, 'sports-dev'), SPORTS_BURST_MAX, SPORTS_BURST_WINDOW)) sp_done(false, 'error', 'You’re posting very fast. Please wait a few minutes.', 429);
    if ($game && !poll_rate_limit($pdo, poll_hmac($dev . '|' . $gid, 'sports-dev-game'), 1, SPORTS_SAME_GAME_SECONDS)) sp_done(false, 'error', 'You just posted this game. Give it a minute before the next update.', 429);
    if ($game) {
        $g = $pdo->prepare('SELECT home_score, away_score, period, created_ts FROM sports_reports WHERE ip_hash = ? AND game_id = ? ORDER BY id DESC LIMIT 1');
        $g->execute([$ip, $gid]);
        $last = $g->fetch(PDO::FETCH_ASSOC);
        if ($last && time() - (int)$last['created_ts'] < SPORTS_SAME_GAME_SECONDS) sp_done(false, 'error', 'You just posted this game. Give it a minute before the next update.', 429);
        // a score that goes DOWN from the last published one is odd: hold it for a look
        $p = $pdo->prepare("SELECT home_score, away_score FROM sports_reports WHERE game_id = ? AND status = 'published' AND is_test = 0 AND is_preview = ? ORDER BY id DESC LIMIT 1");
        $p->execute([$gid, SPORTS_PREVIEW_ONLY ? 1 : 0]);
        $prev = $p->fetch(PDO::FETCH_ASSOC);
        if ($prev && ($h + 8 < (int)$prev['home_score'] || $a + 8 < (int)$prev['away_score'])) $flags[] = 'score lower than the last fan report';
    }
    if ($isTest) $flags[] = 'test report';
    $status = ($flags || $isTest) ? 'held' : 'published';
    $flagStr = $flags ? implode('; ', array_unique($flags)) : null;
    $ins = $pdo->prepare('INSERT INTO sports_reports (status, game_id, game_label, game_date, town, home_name, away_name, home_score, away_score, period, note, display_name, flags, hold_reason, ip_hash, is_test, is_preview, created_ts, updated_ts)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $ins->execute([$status, $game ? $gid : 'other', mb_substr($label, 0, 160), $game ? $game['d'] : null, $game['t'] ?? null,
        $game ? mb_substr((string)$game['h'], 0, 80) : null, $game ? mb_substr((string)$game['a'], 0, 80) : null, $h, $a, $period,
        $note ?: null, $name ?: null, $flagStr, $flagStr ? 'flagged: ' . $flagStr : null,
        $ip, $isTest, SPORTS_PREVIEW_ONLY ? 1 : 0, time(), time()]);
    $id = (int)$pdo->lastInsertId();
    sports_queue_webhook($pdo, $id);
    $r = $pdo->prepare('SELECT * FROM sports_reports WHERE id = ?');
    $r->execute([$id]);
    $row = $r->fetch(PDO::FETCH_ASSOC);
    $row['public'] = sports_public_row($row);
} catch (Throwable $e) {
    error_log('sports post failed: ' . $e->getMessage());
    sp_done(false, 'error', 'Your score could not be saved just now. Please try again.', 500);
}
if ($isTest) sp_done(true, 'held', SP_HELD, 200, $row);
sp_done(true, $status, $status === 'held' ? SP_HELD : SP_THANKS, 200, $row);
