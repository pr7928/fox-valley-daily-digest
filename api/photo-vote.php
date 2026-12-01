<?php
/**
 * Reader Photo of the Day voting and Picture of the Week (/photo/).
 * Week = Monday 00:00 through Sunday 23:59:59 America/Chicago.
 * Only photos featured during the current week can receive votes. The photo
 * with the most votes is crowned Picture of the Week after the week closes
 * (the Monday 4:15 AM CT build records the winner).
 *
 * Tie-break: most votes; then whoever reached that total first (earliest
 * timestamp of their last vote in the week); then the earlier feature date.
 *
 * POST (JSON or form):
 *   {action:"tally", client?}
 *   {action:"vote", photo:"YYYY-MM-DD" or "YYYY-MM-DD-N" (a photo key), client?, t? or t0?, website?}
 * Token (X-Pipeline-Token) only:
 *   {action:"results", week:"YYYY-MM-DD"}
 *   {action:"purge_test"}
 *
 * One vote per photo per voter per week, keyed by hashed network (IPv6 /64)
 * and, when present, a hashed browser id. Raw IPs are never stored.
 * Rate limit 30/hour. Honeypot + 2-second time trap. No email is sent.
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

$data = @include __DIR__ . '/photo-vote-data.php';
$photos = (is_array($data) && isset($data['photos']) && is_array($data['photos'])) ? $data['photos'] : [];

function pv_week(?DateTimeImmutable $d = null): string {
    $d = $d ?? poll_now();
    $dow = (int)$d->format('N');
    return $d->modify('-' . ($dow - 1) . ' days')->format('Y-m-d');
}

function pv_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS photo_votes (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        photo VARCHAR(24) NOT NULL,
        week CHAR(10) NOT NULL,
        ip_hash CHAR(64) NOT NULL,
        client_hash CHAR(64) NOT NULL,
        created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
        UNIQUE KEY uniq_photo_ip (photo, week, ip_hash),
        UNIQUE KEY uniq_photo_client (photo, week, client_hash),
        KEY idx_week (week, photo)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function pv_counts(PDO $pdo, string $week): array {
    $st = $pdo->prepare('SELECT photo, COUNT(*) AS n, MAX(created_at) AS last_at, MAX(id) AS last_id
                         FROM photo_votes WHERE week = ? GROUP BY photo');
    $st->execute([$week]);
    $out = [];
    foreach ($st as $r) {
        $out[(string)$r['photo']] = [
            'n' => (int)$r['n'],
            'last' => (string)$r['last_at'],
            'last_id' => (int)$r['last_id'],
        ];
    }
    return $out;
}

function pv_leader(array $counts): ?string {
    $best = null;
    foreach ($counts as $p => $c) {
        if ($c['n'] < 1) {
            continue;
        }
        if ($best === null) {
            $best = $p;
            continue;
        }
        $b = $counts[$best];
        $better = $c['n'] > $b['n']
            || ($c['n'] === $b['n'] && $c['last'] < $b['last'])
            || ($c['n'] === $b['n'] && $c['last'] === $b['last'] && $c['last_id'] < $b['last_id'])
            || ($c['n'] === $b['n'] && $c['last'] === $b['last'] && $c['last_id'] === $b['last_id'] && strcmp((string)$p, (string)$best) < 0);
        if ($better) {
            $best = $p;
        }
    }
    return $best;
}

function pv_form_redirect(array $payload, int $code): void {
    if (poll_wants_json()) {
        poll_json($payload, $code);
    }
    $ok = !empty($payload['ok']);
    $to = '/photo/?voted=1';
    $ref = (string)($_SERVER['HTTP_REFERER'] ?? '');
    if ($ref !== '' && poll_origin_ok()) {
        $parts = parse_url($ref);
        $path = $parts['path'] ?? '/photo/';
        if (!is_string($path) || $path === '') {
            $path = '/photo/';
        }
        $q = $ok ? 'voted=1' : 'vote_error=1';
        $to = $path . (str_contains($path, '?') ? '&' : '?') . $q;
        if (!empty($payload['photo'])) {
            $to .= '#photo-' . rawurlencode((string)$payload['photo']);
        }
    }
    header('Location: ' . $to, true, 303);
    exit;
}

try {
    $pdo = photo_db();
    pv_schema($pdo);
} catch (Throwable $e) {
    $payload = ['ok' => false, 'error' => 'Voting is unavailable right now.'];
    if ($action === 'vote' && !poll_wants_json() && !$isPipe) {
        pv_form_redirect($payload, 503);
    }
    poll_json($payload, 503);
}

if ($isPipe && $action === 'results') {
    $week = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($in['week'] ?? '')) ? (string)$in['week'] : '';
    if ($week === '') {
        poll_json(['ok' => false, 'error' => 'week required'], 400);
    }
    $c = pv_counts($pdo, $week);
    poll_json(['ok' => true, 'week' => $week, 'counts' => $c, 'winner' => pv_leader($c)]);
}
if ($isPipe && $action === 'purge_test') {
    $n = $pdo->exec("DELETE FROM photo_votes WHERE photo LIKE 'test-%'");
    poll_json(['ok' => true, 'deleted' => (int)$n]);
}

if (!poll_origin_ok() && !$isPipe) {
    poll_json(['ok' => false, 'error' => 'Bad origin.'], 403);
}

$week = pv_week();
$ipHash = poll_hmac(photo_ip_key(), 'photo-vote|' . $week);
$client = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($in['client'] ?? '')) ?? '';
$clientHash = strlen($client) >= 12 ? poll_hmac($client, 'photo-vote-client') : $ipHash;

$valid = function (string $p) use ($photos, $week, $isPipe): bool {
    if ($isPipe && preg_match('/^test-[a-z0-9-]{1,19}$/', $p)) {
        return true;
    }
    return isset($photos[$p]) && (string)$photos[$p] === $week;
};

function pv_mine(PDO $pdo, string $week, string $ipHash, string $clientHash): array {
    $st = $pdo->prepare('SELECT DISTINCT photo FROM photo_votes WHERE week = ? AND (ip_hash = ? OR client_hash = ?)');
    $st->execute([$week, $ipHash, $clientHash]);
    return array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));
}

function pv_payload(PDO $pdo, string $week, string $ipHash, string $clientHash, array $extra = []): array {
    $c = pv_counts($pdo, $week);
    $counts = [];
    foreach ($c as $p => $v) {
        $counts[$p] = $v['n'];
    }
    return array_merge([
        'ok' => true,
        'week' => $week,
        'counts' => (object)$counts,
        'leader' => pv_leader($c),
        'mine' => pv_mine($pdo, $week, $ipHash, $clientHash),
    ], $extra);
}

function pv_done(PDO $pdo, string $week, string $ipHash, string $clientHash, array $extra = [], int $code = 200): void {
    $asForm = ($extra['as_form'] ?? false) === true;
    unset($extra['as_form']);
    $payload = pv_payload($pdo, $week, $ipHash, $clientHash, $extra);
    if ($asForm) {
        pv_form_redirect($payload, $code);
    }
    poll_json($payload, $code);
}

if ($action === 'tally') {
    pv_done($pdo, $week, $ipHash, $clientHash);
}

if ($action === 'vote') {
    $asForm = !poll_wants_json();
    if (trim((string)($in['website'] ?? '')) !== '') {
        // Honeypot: pretend it worked, do not record a vote.
        pv_done($pdo, $week, $ipHash, $clientHash, ['message' => 'Thanks for voting.', 'as_form' => $asForm, 'photo' => (string)($in['photo'] ?? '')]);
    }
    $elapsed = 0;
    if (isset($in['t']) && $in['t'] !== '') {
        $elapsed = (int)$in['t'];
    } elseif (isset($in['t0']) && ctype_digit((string)$in['t0'])) {
        $elapsed = (int)round(microtime(true) * 1000) - (int)$in['t0'];
    }
    if (!$isPipe && $elapsed >= 0 && $elapsed < 2000) {
        $payload = ['ok' => false, 'error' => 'Please take a look at the photos first, then vote.'];
        if ($asForm) {
            pv_form_redirect($payload, 400);
        }
        poll_json($payload, 400);
    }
    $photo = (string)($in['photo'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}(-\d{1,3})?$/', $photo) && !($isPipe && preg_match('/^test-[a-z0-9-]{1,19}$/', $photo))) {
        $payload = ['ok' => false, 'error' => 'Unknown photo.'];
        if ($asForm) {
            pv_form_redirect($payload, 400);
        }
        poll_json($payload, 400);
    }
    if (!$valid($photo)) {
        $payload = ['ok' => false, 'error' => 'Voting for that photo is closed. Only this week’s photos can get votes.'];
        if ($asForm) {
            pv_form_redirect($payload, 400);
        }
        poll_json($payload, 400);
    }
    if (!poll_rate_limit($pdo, poll_hmac(photo_ip_key(), 'photo-vote-rate'), 30, 3600)) {
        $payload = ['ok' => false, 'error' => 'Too many votes from your network. Please try again later.'];
        if ($asForm) {
            pv_form_redirect($payload, 429);
        }
        poll_json($payload, 429);
    }
    try {
        $pdo->prepare('INSERT INTO photo_votes (photo, week, ip_hash, client_hash) VALUES (?, ?, ?, ?)')
            ->execute([$photo, $week, $ipHash, $clientHash]);
    } catch (PDOException $e) {
        if ((int)($e->errorInfo[1] ?? 0) === 1062) {
            pv_done($pdo, $week, $ipHash, $clientHash, [
                'already' => true,
                'message' => 'You already voted for this photo this week.',
                'photo' => $photo,
                'as_form' => $asForm,
            ]);
        }
        $payload = ['ok' => false, 'error' => 'Your vote could not be saved. Please try again.'];
        if ($asForm) {
            pv_form_redirect($payload, 500);
        }
        poll_json($payload, 500);
    }
    pv_done($pdo, $week, $ipHash, $clientHash, [
        'message' => 'Thanks for voting!',
        'photo' => $photo,
        'as_form' => $asForm,
    ]);
}

poll_json(['ok' => false, 'error' => 'Unknown action.'], 400);
