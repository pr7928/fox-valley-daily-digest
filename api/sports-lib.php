<?php
/**
 * Fox Valley School Sports: fan-reported scores and in-game updates (text only).
 *
 * PRIVATE PREVIEW (Paul, pt1019u, Dec 7, 2026; go-live only after he approves). While SPORTS_PREVIEW_ONLY is true:
 *   - sports-scores.php only accepts a POST, and only serves the feed, with the preview key (an HMAC of the pipeline token
 *     that only the private preview page carries), so nobody can write or read rows by hitting the endpoint directly;
 *   - every row is stamped is_preview = 1 (purge with the CLI `sports_hub.py purge-preview`);
 *   - no routine webhook and no ntfy push fire.
 * Go-live = set SPORTS_PREVIEW_ONLY false (webhook + ntfy constants are already true), see reports/sports-go-live.md.
 *
 * Statuses: published (shown at once, labeled "Fan reported"), held (word screen / unlisted game / odd score; NEVER shown until
 * someone publishes it), hidden (taken down), rejected. Official results from the schools always override fan reports (the page does it).
 * Never public: IP hash, flags, hold reason, admin notes.
 */
declare(strict_types=1);

require_once __DIR__ . '/profiles-lib.php';   // volunteer-lib (poll db, vl_* text helpers, webhook plumbing) + gtk_flags

const SPORTS_PREVIEW_ONLY = true;
const SPORTS_WEBHOOK_ENABLED = true;   // event sportsscore.held, once per held row; never for TEST or preview rows
const SPORTS_NTFY_ENABLED = true;      // push Paul a notification (posted = default, held = high); never TEST or preview
const SPORTS_STATUSES = ['published', 'held', 'hidden', 'rejected'];
const SPORTS_PERIODS = ['Pregame', '1st Quarter', '2nd Quarter', 'Halftime', '3rd Quarter', '4th Quarter', '1st Half', '2nd Half',
    '1st Period', '2nd Period', '3rd Period', 'Overtime', 'Set 1', 'Set 2', 'Set 3', 'Early Innings', 'Middle Innings', 'Late Innings',
    'In Progress', 'Final'];
const SPORTS_NOTE_MAX = 140;
const SPORTS_NAME_MAX = 30;
const SPORTS_SCORE_MAX = 199;
const SPORTS_PER_DAY = 40;            // per connection per day
const SPORTS_BURST_MAX = 12;          // per connection per 10 minutes
const SPORTS_BURST_WINDOW = 600;
const SPORTS_SAME_GAME_SECONDS = 45;  // one update per game per connection every 45 s
const SPORTS_FEED_HOURS = 48;

function sports_init_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS sports_reports (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        status VARCHAR(12) NOT NULL DEFAULT 'published',
        game_id VARCHAR(24) NOT NULL DEFAULT '',
        game_label VARCHAR(160) NOT NULL DEFAULT '',
        game_date DATE NULL,
        town VARCHAR(16) NULL,
        home_name VARCHAR(80) NULL,
        away_name VARCHAR(80) NULL,
        home_score SMALLINT NOT NULL DEFAULT 0,
        away_score SMALLINT NOT NULL DEFAULT 0,
        period VARCHAR(20) NOT NULL DEFAULT '',
        note VARCHAR(140) NULL,
        display_name VARCHAR(30) NULL,
        flags VARCHAR(400) NULL,
        hold_reason VARCHAR(200) NULL,
        admin_note VARCHAR(240) NULL,
        corrected TINYINT(1) NOT NULL DEFAULT 0,
        ip_hash CHAR(64) NULL,
        is_test TINYINT(1) NOT NULL DEFAULT 0,
        is_preview TINYINT(1) NOT NULL DEFAULT 0,
        webhook_fired_at DATETIME NULL,
        created_ts INT UNSIGNED NOT NULL DEFAULT 0,
        updated_ts INT UNSIGNED NOT NULL DEFAULT 0,
        KEY idx_status_ts (status, created_ts), KEY idx_game (game_id), KEY idx_ip (ip_hash, created_ts)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function sports_preview_key(): string {
    $t = (string)(poll_config()['pipeline_token'] ?? '');
    return $t === '' ? '' : substr(hash_hmac('sha256', 'sports-preview-v1', $t), 0, 32);
}
function sports_preview_key_ok(string $given): bool {
    $k = sports_preview_key();
    return $k !== '' && hash_equals($k, $given);
}

/** Games a fan can report: written by fox-valley-digest/sports_hub.py (id => d, l, h, a, sp, t). */
function sports_games(): array {
    static $g = null;
    if ($g !== null) return $g;
    $p = dirname(__DIR__) . '/data/sports-games.json';
    $raw = is_readable($p) ? file_get_contents($p) : '';
    $j = $raw ? json_decode($raw, true) : null;
    $g = is_array($j['games'] ?? null) ? $j['games'] : [];
    return $g;
}

/** Word screen: the shared family-friendly screen (vulgar, adult, violent, political, disrespectful, contact details) plus links, handles and taunts. */
function sports_flags(array $texts): array {
    $out = gtk_flags($texts);
    $all = implode("\n", array_filter($texts, static fn($t) => (string)$t !== ''));
    if (preg_match('~https?://|www\.|\.(com|net|org|ly|io)\b~i', $all)) $out[] = 'contains a link';
    if (preg_match('/(^|\s)@[A-Za-z0-9_]{2,}/', $all)) $out[] = 'contains a social handle';
    if (preg_match('/\b(?:suck|sucks|loser|losers|trash|garbage|choke[ds]?|cheat(?:ed|ing|ers?)?|rigged|ref(?:s|eree|erees)? (?:is|are) (?:blind|terrible|awful)|refs? suck|fat|ugly|stupid|idiot|dumb|clown|pathetic|overrated|crybab(?:y|ies)|thug)\b/i', $all)) $out[] = 'possibly disrespectful (taunt)';
    if (preg_match('/\b(?:vote|election|trump|biden|harris|maga|democrat|republican|liberal|conservative)\b/i', $all)) $out[] = 'possibly political';
    if (preg_match('/\b(?:fight|brawl|injur(?:y|ed)|ambulance|hurt|concussion|police|arrest)\b/i', $all)) $out[] = 'mentions an injury or incident (check before showing)';
    return array_values(array_unique($out));
}

function sports_public_row(array $r): array {
    $tz = new DateTimeZone('America/Chicago');
    $at = (new DateTimeImmutable('@' . (int)$r['created_ts']))->setTimezone($tz);
    return [
        'id' => (int)$r['id'], 'game_id' => (string)$r['game_id'], 'label' => (string)$r['game_label'],
        'h' => (int)$r['home_score'], 'a' => (int)$r['away_score'], 'hn' => (string)($r['home_name'] ?? ''), 'an' => (string)($r['away_name'] ?? ''),
        'period' => (string)$r['period'], 'note' => (string)($r['note'] ?? ''), 'name' => (string)($r['display_name'] ?? ''),
        'at' => $at->format(DATE_ATOM), 'corrected' => (int)$r['corrected'] === 1,
    ];
}

function sports_admin_row(array $r): array {
    return sports_public_row($r) + [
        'status' => (string)$r['status'], 'game_label' => (string)$r['game_label'], 'home_score' => (int)$r['home_score'], 'away_score' => (int)$r['away_score'],
        'display_name' => $r['display_name'], 'flags' => $r['flags'], 'hold_reason' => $r['hold_reason'], 'admin_note' => $r['admin_note'],
        'is_test' => (int)$r['is_test'], 'is_preview' => (int)$r['is_preview'], 'ip8' => substr((string)$r['ip_hash'], 0, 8),
        'created_at' => (new DateTimeImmutable('@' . (int)$r['created_ts']))->setTimezone(new DateTimeZone('America/Chicago'))->format('Y-m-d H:i:s T'),
    ];
}

/** Fire-and-forget wake (event sportsscore.held), once per held row, never for TEST or preview rows. */
function sports_queue_webhook(PDO $pdo, int $id): void {
    if (!SPORTS_WEBHOOK_ENABLED || SPORTS_PREVIEW_ONLY) return;
    try {
        aal_webhook_boot();
        $st = $pdo->prepare('SELECT is_test, is_preview, status FROM sports_reports WHERE id = ?');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row || (int)$row['is_test'] === 1 || (int)$row['is_preview'] === 1 || $row['status'] !== 'held') return;
        $claim = $pdo->prepare('UPDATE sports_reports SET webhook_fired_at = ? WHERE id = ? AND webhook_fired_at IS NULL');
        $claim->execute([poll_now()->format('Y-m-d H:i:s'), $id]);
        if ($claim->rowCount() < 1) return;
        $GLOBALS['aal_pending_webhooks'] = (array)($GLOBALS['aal_pending_webhooks'] ?? []);
        $GLOBALS['aal_pending_webhooks'][] = ['event' => 'sportsscore.held', 'id' => $id, 'status' => 'held'];
    } catch (Throwable $e) {
        error_log('sports webhook queue failed');
    }
}
