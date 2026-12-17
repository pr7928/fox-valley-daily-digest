<?php
/**
 * Fox Valley Quiz Bowl: shared helpers (Batavia vs. Geneva vs. St. Charles).
 * Scoring is server-side: the answer key (quiz-bowl-data.php, written by
 * fox-valley-digest/quiz_bowl.py) never reaches the browser until a week closes.
 * Storage is the site's MySQL database (polls-config.php), table quiz_bowl_scores.
 * Only a first name or nickname, a school and a score are stored. No email, no last names.
 */
declare(strict_types=1);

require_once __DIR__ . '/poll-lib.php';
require_once __DIR__ . '/legal-consent.php';
require_once __DIR__ . '/deals-guard.php';

const QB_COOKIE = 'fvdd_qb_dev';
const QB_MIN_SECONDS = 15;          // 10 questions answered faster than this is not a person
const QB_MAX_SECONDS = 10800;       // a quiz started more than 3 hours ago has to be reloaded
const QB_GRACE_SECONDS = 600;       // finish a quiz that started before the week closed
const QB_IP_WEEK_CAP = 150;         // shared school Wi-Fi: many students, but not unlimited

/** school code => [label, team key] */
const QB_SCHOOLS = [
    'batavia'  => ['Batavia High School', 'batavia'],
    'geneva'   => ['Geneva High School', 'geneva'],
    'stc-east' => ['St. Charles East High School', 'stcharles'],
    'stc-north' => ['St. Charles North High School', 'stcharles'],
];
/** school code => short label for compact standings */
const QB_SCHOOL_SHORT = [
    'batavia' => 'Batavia',
    'geneva' => 'Geneva',
    'stc-east' => 'East',
    'stc-north' => 'North',
];
/** team key => [display name, color] */
const QB_TEAMS = [
    'batavia'   => ['Batavia', '#0B6E6B'],
    'geneva'    => ['Geneva', '#8B3044'],
    'stcharles' => ['St. Charles', '#1B4F91'],
];

/** Extra family-friendly blocks on top of the shared deals guard. */
const QB_NAME_CONTAINS = [
    'retard', 'hitler', 'idiot', 'stupid', 'loser', 'moron', 'trump', 'kamala', 'administrator', 'moderator',
    'digest', 'quizbowl', 'teacher', 'principal', 'anonymous',
];
/** Blocked only when the whole name is the word (so real names like Killian or Nazia still work). */
const QB_NAME_EXACT = [
    'die', 'hate', 'kill', 'nazi', 'maga', 'null', 'undefined', 'test', 'admin', 'dumb', 'spaz', 'official',
];

function qb_now(): DateTimeImmutable {
    if (defined('QB_TEST_NOW')) {
        return new DateTimeImmutable((string)constant('QB_TEST_NOW'), new DateTimeZone(POLL_TZ));
    }
    return poll_now();
}

function qb_key(): array {
    static $key = null;
    if ($key === null) {
        if (!defined('FVDD_QUIZBOWL')) {
            define('FVDD_QUIZBOWL', true);
        }
        $loaded = is_readable(__DIR__ . '/quiz-bowl-data.php') ? require __DIR__ . '/quiz-bowl-data.php' : null;
        $key = is_array($loaded) && !empty($loaded['weeks']) ? $loaded : ['weeks' => []];
    }
    return $key;
}

function qb_json(array $payload, int $code = 200, int $cache = 0): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: ' . ($cache > 0 ? 'public, max-age=' . $cache : 'no-store'));
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** Week record with parsed times and a status of upcoming, open or closed. */
function qb_week_info(array $w, ?DateTimeImmutable $now = null): array {
    $tz = new DateTimeZone(POLL_TZ);
    $now = $now ?? qb_now();
    $opens = qb_parse_when((string)$w['opens'], $tz);
    $closes = qb_parse_when((string)$w['closes'], $tz);
    $status = $now < $opens ? 'upcoming' : ($now < $closes ? 'open' : 'closed');
    return [
        'n' => (int)$w['n'], 'title' => (string)($w['title'] ?? ''), 'status' => $status,
        'opens' => $opens, 'closes' => $closes,
        'label' => qb_range_label($opens, $closes->modify('-1 day')),
        'closesLabel' => qb_closes_label($closes),
        'nextLabel' => qb_short_date($closes),
    ];
}

/** A bank time: a plain date means 12:00 AM Central; "YYYY-MM-DDTHH:MM:SS" is that Central time
 *  (since Week 2, weeks open and close Sundays at 4:00 AM, the weekly poll changeover). */
function qb_parse_when(string $v, DateTimeZone $tz): DateTimeImmutable {
    $v = trim(str_replace('T', ' ', $v));
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
        $v .= ' 00:00:00';
    }
    return new DateTimeImmutable($v, $tz);
}

/** "Closes ..." text. A midnight close reads as 11:59 PM the evening before (Week 1 style);
 *  any other close time is shown as it is, e.g. "Sun., Dec. 27, 4:00 AM CT". */
function qb_closes_label(DateTimeImmutable $closes): string {
    if ($closes->format('H:i:s') === '00:00:00') {
        $d = $closes->modify('-1 day');
        return $d->format('D') . '., ' . qb_short_date($d) . ', 11:59 PM CT';
    }
    return $closes->format('D') . '., ' . qb_short_date($closes) . ', ' . $closes->format('g:i A') . ' CT';
}

function qb_short_date(DateTimeInterface $d): string {
    $months = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
    $m = $months[(int)$d->format('n') - 1];
    $abbr = strlen($m) > 5 ? substr($m, 0, 3) . '.' : $m;
    return $abbr . ' ' . $d->format('j');
}

function qb_range_label(DateTimeInterface $a, DateTimeInterface $b): string {
    $sa = qb_short_date($a);
    if ($a->format('Y-m') === $b->format('Y-m')) {
        return $sa . ' – ' . $b->format('j');
    }
    return $sa . ' – ' . qb_short_date($b);
}

/** @return array<int,array> all weeks that have opened, oldest first, with status */
function qb_weeks_started(): array {
    $now = qb_now();
    $out = [];
    foreach (qb_key()['weeks'] as $w) {
        $info = qb_week_info($w, $now);
        if ($info['status'] !== 'upcoming') {
            $info['raw'] = $w;
            $out[$info['n']] = $info;
        }
    }
    ksort($out);
    return $out;
}

function qb_current_week(): ?array {
    foreach (array_reverse(qb_weeks_started(), true) as $info) {
        if ($info['status'] === 'open') {
            return $info;
        }
    }
    return null;
}

/** The next week that has not opened yet (for the "next quiz" line), or null. */
function qb_next_open_label(): ?string {
    $now = qb_now();
    $best = null;
    foreach (qb_key()['weeks'] as $w) {
        $info = qb_week_info($w, $now);
        if ($info['status'] === 'upcoming' && ($best === null || $info['opens'] < $best['opens'])) {
            $best = $info;
        }
    }
    return $best ? qb_short_date($best['opens']) : null;
}

function qb_db(): PDO {
    if (defined('QB_TEST_PDO')) {
        $pdo = constant('QB_TEST_PDO');
        qb_schema($pdo);
        return $pdo;
    }
    $pdo = poll_db();
    qb_schema($pdo);
    return $pdo;
}

function qb_schema(PDO $pdo): void {
    static $done = [];
    $id = spl_object_id($pdo);
    if (isset($done[$id])) {
        return;
    }
    $sqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    if ($sqlite) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS quiz_bowl_scores (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            week INTEGER NOT NULL, school TEXT NOT NULL, team TEXT NOT NULL, nickname TEXT NOT NULL,
            score INTEGER NOT NULL, total INTEGER NOT NULL, seconds INTEGER NOT NULL DEFAULT 0,
            device_hash TEXT NOT NULL, ip_hash TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'ok',
            note TEXT NULL, created_at TEXT NOT NULL,
            UNIQUE (week, device_hash))");
    } else {
        $pdo->exec("CREATE TABLE IF NOT EXISTS quiz_bowl_scores (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            week SMALLINT UNSIGNED NOT NULL,
            school VARCHAR(16) NOT NULL,
            team VARCHAR(16) NOT NULL,
            nickname VARCHAR(24) NOT NULL,
            score TINYINT UNSIGNED NOT NULL,
            total TINYINT UNSIGNED NOT NULL,
            seconds SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            device_hash CHAR(64) NOT NULL,
            ip_hash CHAR(64) NOT NULL,
            status VARCHAR(12) NOT NULL DEFAULT 'ok',
            note VARCHAR(120) NULL,
            created_at DATETIME NOT NULL,
            UNIQUE KEY uniq_week_device (week, device_hash),
            KEY idx_week_status (week, status),
            KEY idx_week_ip (week, ip_hash)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
    $done[$id] = true;
}

/** Device token: a random cookie, only ever stored hashed. */
function qb_device_token(bool $create): string {
    $tok = (string)($_COOKIE[QB_COOKIE] ?? '');
    if (preg_match('/^[a-f0-9]{32}$/', $tok)) {
        return $tok;
    }
    if (!$create) {
        return '';
    }
    $tok = bin2hex(random_bytes(16));
    if (!headers_sent()) {
        setcookie(QB_COOKIE, $tok, [
            'expires' => time() + 60 * 60 * 24 * 400,
            'path' => '/',
            'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
    $_COOKIE[QB_COOKIE] = $tok;
    return $tok;
}

function qb_device_hash(string $token): string {
    return poll_hmac($token, 'qb-device');
}

function qb_sign(int $week, int $start, string $deviceHash): string {
    return poll_hmac($week . '|' . $start . '|' . $deviceHash, 'qb-start');
}

/** Returns [nickname, errorMessage]. One word, letters only, family friendly. */
function qb_clean_nickname(string $raw): array {
    $generic = 'Please pick a different name. Use a first name or a friendly nickname, with letters only.';
    $nick = trim(preg_replace('/\s+/u', ' ', $raw) ?? '');
    if ($nick === '') {
        return [null, 'Please enter a first name or nickname.'];
    }
    if (function_exists('mb_strlen') && mb_strlen($nick, 'UTF-8') > 14) {
        return [null, 'Please keep your name to 14 letters or fewer.'];
    }
    if (str_contains($nick, ' ')) {
        return [null, 'Please use one word only: a first name or a nickname, with no last name.'];
    }
    if (!preg_match('/^\p{L}[\p{L}\x27\x{2019}\-]{1,13}$/u', $nick)) {
        return [null, 'Please use letters only (2 to 14), with no numbers, symbols or spaces.'];
    }
    $nick = str_replace("\u{2019}", "'", $nick);
    if (preg_match('/(.)\1{3,}/iu', $nick)) {
        return [null, $generic];
    }
    if (deals_guard_text(['nickname' => $nick])) {
        return [null, $generic];
    }
    $flat = preg_replace('/[^a-z]/', '', strtolower(deals_guard_ascii($nick))) ?? '';
    if ($flat !== '' && in_array($flat, QB_NAME_EXACT, true)) {
        return [null, $generic];
    }
    foreach (QB_NAME_CONTAINS as $bad) {
        if ($flat !== '' && str_contains($flat, $bad)) {
            return [null, $generic];
        }
    }
    // A name is stored as typed, with the first letter capitalized.
    $first = mb_strtoupper(mb_substr($nick, 0, 1, 'UTF-8'), 'UTF-8');
    $nick = $first . mb_substr($nick, 1, null, 'UTF-8');
    return [$nick, null];
}

function qb_previous(PDO $pdo, int $week, string $deviceHash): ?array {
    $st = $pdo->prepare("SELECT nickname, school, team, score, total FROM quiz_bowl_scores WHERE week = ? AND device_hash = ? AND status = 'ok'");
    $st->execute([$week, $deviceHash]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return null;
    }
    return [
        'nickname' => $row['nickname'], 'school' => QB_SCHOOLS[$row['school']][0] ?? $row['school'],
        'team' => $row['team'], 'score' => (int)$row['score'], 'total' => (int)$row['total'],
    ];
}

/** Public questions (no answers) for a week, in the order and choice order the answer key was built with. */
function qb_public_questions(array $raw): array {
    $out = [];
    foreach ($raw['q'] as $q) {
        $out[] = ['q' => $q['t'], 'subject' => $q['s'], 'options' => $q['o']];
    }
    return $out;
}

/** Team metrics from rows: players (distinct devices), plays, total, best. */
function qb_metrics(array $rows): array {
    $devices = [];
    $total = 0;
    $best = 0;
    foreach ($rows as $r) {
        $devices[$r['device_hash']] = true;
        $total += (int)$r['score'];
        $best = max($best, (int)$r['score']);
    }
    $plays = count($rows);
    return [
        'players' => count($devices), 'plays' => $plays, 'total' => $total,
        'avg' => $plays > 0 ? round($total / $plays, 1) : null, 'best' => $plays > 0 ? $best : null,
    ];
}

function qb_rank_teams(array &$teams, string $slot): void {
    $order = array_keys($teams);
    usort($order, function ($a, $b) use ($teams, $slot) {
        $x = $teams[$a][$slot];
        $y = $teams[$b][$slot];
        if (($x['plays'] > 0) !== ($y['plays'] > 0)) {
            return $x['plays'] > 0 ? -1 : 1;
        }
        return [$y['avg'] ?? 0, $y['total'], $y['players']] <=> [$x['avg'] ?? 0, $x['total'], $x['players']];
    });
    $rank = 0;
    $prev = null;
    foreach ($order as $i => $k) {
        $m = $teams[$k][$slot];
        if ($m['plays'] === 0) {
            $teams[$k][$slot]['rank'] = null;
            continue;
        }
        $sig = [$m['avg'], $m['total'], $m['players']];
        if ($sig !== $prev) {
            $rank = $i + 1;
        }
        $prev = $sig;
        $teams[$k][$slot]['rank'] = $rank;
    }
}

/** The full public leaderboard document. */
function qb_board(PDO $pdo): array {
    $started = qb_weeks_started();
    $cur = qb_current_week();
    $focus = $cur ? $cur['n'] : ($started ? array_key_last($started) : null);

    $st = $pdo->query("SELECT id, week, school, team, nickname, score, total, seconds, device_hash FROM quiz_bowl_scores WHERE status = 'ok' ORDER BY id ASC LIMIT 60000");
    $rows = $st ? $st->fetchAll(PDO::FETCH_ASSOC) : [];

    $byTeam = array_fill_keys(array_keys(QB_TEAMS), []);
    $byTeamWeek = [];
    foreach ($rows as $r) {
        if (!isset($byTeam[$r['team']])) {
            continue;
        }
        $byTeam[$r['team']][] = $r;
        $byTeamWeek[$r['week']][$r['team']][] = $r;
    }

    $teams = [];
    foreach (QB_TEAMS as $key => [$name, $color]) {
        $weekRows = $focus !== null ? ($byTeamWeek[$focus][$key] ?? []) : [];
        $sub = [];
        if ($key === 'stcharles') {
            foreach (['stc-east', 'stc-north'] as $code) {
                $sub[$code] = [
                    'name' => QB_SCHOOLS[$code][0],
                    'season' => count(array_unique(array_column(array_filter($byTeam[$key], fn($r) => $r['school'] === $code), 'device_hash'))),
                    'week' => count(array_unique(array_column(array_filter($weekRows, fn($r) => $r['school'] === $code), 'device_hash'))),
                ];
            }
        }
        $teams[$key] = [
            'key' => $key, 'name' => $name, 'color' => $color,
            'season' => qb_metrics($byTeam[$key]),
            'week' => qb_metrics($weekRows),
            'sub' => $sub,
        ];
    }
    $schools = [];
    foreach (QB_SCHOOLS as $code => [$name, $team]) {
        $seasonRows = array_values(array_filter($rows, fn($r) => $r['school'] === $code));
        $weekRowsS = $focus !== null
            ? array_values(array_filter($rows, fn($r) => $r['school'] === $code && (int)$r['week'] === $focus))
            : [];
        $schools[$code] = [
            'code' => $code,
            'name' => $name,
            'short' => QB_SCHOOL_SHORT[$code] ?? $name,
            'team' => $team,
            'season' => qb_metrics($seasonRows),
            'week' => qb_metrics($weekRowsS),
        ];
    }
    qb_rank_teams($schools, 'season');
    qb_rank_teams($schools, 'week');

    qb_rank_teams($teams, 'season');
    qb_rank_teams($teams, 'week');

    $weeksOut = [];
    foreach (array_reverse($started, true) as $n => $info) {
        $per = [];
        $winner = null;
        $bestSig = null;
        foreach (QB_TEAMS as $key => $_) {
            $m = qb_metrics($byTeamWeek[$n][$key] ?? []);
            $per[$key] = ['players' => $m['players'], 'plays' => $m['plays'], 'total' => $m['total'], 'avg' => $m['avg']];
            if ($m['plays'] > 0) {
                $sig = [$m['avg'], $m['total'], $m['players']];
                if ($bestSig === null || $sig > $bestSig) {
                    $bestSig = $sig;
                    $winner = $key;
                } elseif ($sig === $bestSig) {
                    $winner = 'tie';
                }
            }
        }
        $weeksOut[] = [
            'n' => $n, 'title' => $info['title'], 'label' => $info['label'], 'status' => $info['status'],
            'teams' => $per, 'winner' => $info['status'] === 'closed' ? $winner : null, 'leader' => $info['status'] === 'open' ? $winner : null,
        ];
    }

    $topWeek = [];
    if ($focus !== null) {
        $wr = array_filter($rows, fn($r) => (int)$r['week'] === $focus);
        usort($wr, fn($a, $b) => [$b['score'], $a['seconds'], $a['id']] <=> [$a['score'], $b['seconds'], $b['id']]);
        foreach (array_slice($wr, 0, 10) as $r) {
            $topWeek[] = ['nickname' => $r['nickname'], 'team' => $r['team'], 'school' => QB_SCHOOLS[$r['school']][0] ?? '', 'score' => (int)$r['score'], 'total' => (int)$r['total'], 'seconds' => (int)$r['seconds']];
        }
    }
    $dev = [];
    foreach ($rows as $r) {
        $d = $r['device_hash'];
        if (!isset($dev[$d])) {
            $dev[$d] = ['points' => 0, 'weeks' => 0, 'seconds' => 0];
        }
        $dev[$d]['points'] += (int)$r['score'];
        $dev[$d]['weeks'] += 1;
        $dev[$d]['seconds'] += (int)$r['seconds'];
        $dev[$d]['nickname'] = $r['nickname'];
        $dev[$d]['team'] = $r['team'];
        $dev[$d]['school'] = QB_SCHOOLS[$r['school']][0] ?? '';
    }
    $devs = array_values($dev);
    usort($devs, fn($a, $b) => [$b['points'], $a['seconds']] <=> [$a['points'], $b['seconds']]);
    $topSeason = [];
    foreach (array_slice($devs, 0, 10) as $d) {
        $topSeason[] = ['nickname' => $d['nickname'], 'team' => $d['team'], 'school' => $d['school'], 'points' => $d['points'], 'weeks' => $d['weeks']];
    }

    return [
        'ok' => true,
        'generated' => qb_now()->format('c'),
        'focusWeek' => $focus,
        'perQuiz' => $started ? count(reset($started)['raw']['q']) : 10,
        'current' => $cur ? ['n' => $cur['n'], 'title' => $cur['title'], 'label' => $cur['label'], 'closesLabel' => $cur['closesLabel'], 'closesAt' => $cur['closes']->format('c')] : null,
        'nextOpens' => $cur ? null : qb_next_open_label(),
        'teams' => array_values($teams),
        'schools' => array_values($schools),
        'weeks' => $weeksOut,
        'top' => ['week' => $topWeek, 'season' => $topSeason],
        'totals' => ['plays' => count($rows), 'players' => count($dev)],
    ];
}

function qb_client_ip_hash(): string {
    return poll_hmac(poll_client_ip(), 'quiz-bowl');
}
