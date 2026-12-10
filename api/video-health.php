<?php
/**
 * Words to Live By: what real visitors' YouTube players report (/words-to-live-by/).
 * POST (public, same-origin, from js/watchlearn.js via sendBeacon): one failure report
 *   {kind, video, lesson, code, domain, page, extra, ref, ua}
 *   kind: error | no_response | no_response_fallback | recovered_on_youtube_domain
 *   code: the player's own error code (100/101/150/152/153 ...), 0 when none
 * POST with X-Pipeline-Token (morning check, words_video_guard.py): {"action":"export","hours":48}
 * Stores no name, email or raw IP (a salted hash only, for rate limiting). Sends no email.
 */
declare(strict_types=1);
require_once __DIR__ . '/poll-lib.php';

function wlh_init(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS wl_video_reports (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        kind VARCHAR(40) NOT NULL,
        video_id CHAR(11) NOT NULL,
        lesson_id VARCHAR(120) NOT NULL DEFAULT '',
        code SMALLINT NOT NULL DEFAULT 0,
        domain VARCHAR(12) NOT NULL DEFAULT '',
        page VARCHAR(160) NOT NULL DEFAULT '',
        extra VARCHAR(60) NOT NULL DEFAULT '',
        had_referrer CHAR(3) NOT NULL DEFAULT '',
        ua VARCHAR(200) NOT NULL DEFAULT '',
        ip_hash CHAR(64) NOT NULL DEFAULT '',
        KEY idx_created (created_at),
        KEY idx_video (video_id, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    poll_json(['ok' => false, 'error' => 'POST required'], 405);
}
$raw = file_get_contents('php://input') ?: '';
if (strlen($raw) > 4000) {
    poll_json(['ok' => false, 'error' => 'Too large'], 413);
}
$body = json_decode($raw, true);
if (!is_array($body)) {
    poll_json(['ok' => false, 'error' => 'Bad request'], 400);
}

try {
    $pdo = poll_db();
    wlh_init($pdo);
} catch (Throwable $e) {
    poll_json(['ok' => false, 'error' => 'Database unavailable'], 500);
}

// Admin export for the morning check.
if (($body['action'] ?? '') === 'export') {
    $cfg = poll_config();
    $token = (string)($cfg['pipeline_token'] ?? '');
    $given = (string)($_SERVER['HTTP_X_PIPELINE_TOKEN'] ?? '');
    if ($token === '' || !hash_equals($token, $given)) {
        poll_json(['ok' => false, 'error' => 'Unauthorized'], 403);
    }
    $hours = max(1, min(240, (int)($body['hours'] ?? 48)));
    $st = $pdo->prepare("SELECT id, created_at, kind, video_id, lesson_id, code, domain, page, extra, had_referrer, ua,
            LEFT(ip_hash, 10) AS visitor
        FROM wl_video_reports WHERE created_at >= (NOW() - INTERVAL {$hours} HOUR) ORDER BY id DESC LIMIT 2000");
    $st->execute();
    poll_json(['ok' => true, 'hours' => $hours, 'now' => date('c'), 'rows' => $st->fetchAll(PDO::FETCH_ASSOC)]);
}

// Public report.
if (!poll_origin_ok()) {
    poll_json(['ok' => false, 'error' => 'Invalid request'], 403);
}
$kind = (string)($body['kind'] ?? '');
if (!in_array($kind, ['error', 'no_response', 'no_response_fallback', 'recovered_on_youtube_domain'], true)) {
    poll_json(['ok' => false, 'error' => 'Bad kind'], 400);
}
$video = (string)($body['video'] ?? '');
if (!preg_match('/^[A-Za-z0-9_-]{11}$/', $video)) {
    poll_json(['ok' => false, 'error' => 'Bad video'], 400);
}
$lesson = preg_replace('/[^a-z0-9-]/', '', strtolower((string)($body['lesson'] ?? ''))) ?? '';
$code = max(0, min(999, (int)($body['code'] ?? 0)));
$domain = in_array(($body['domain'] ?? ''), ['nocookie', 'youtube'], true) ? (string)$body['domain'] : '';
$page = substr((string)preg_replace('/[^A-Za-z0-9\/_.-]/', '', (string)($body['page'] ?? '')), 0, 160);
$extra = substr((string)preg_replace('/[^A-Za-z0-9_ .:-]/', '', (string)($body['extra'] ?? '')), 0, 60);
$ref = ($body['ref'] ?? '') === 'yes' ? 'yes' : (($body['ref'] ?? '') === 'no' ? 'no' : '');
$ua = substr((string)preg_replace('/[\x00-\x1f]/', '', (string)($body['ua'] ?? '')), 0, 200);

try {
    $ipHash = poll_hmac(poll_client_ip(), 'wl-video-health');
    $n = $pdo->prepare('SELECT COUNT(*) FROM wl_video_reports WHERE ip_hash = ? AND created_at >= (NOW() - INTERVAL 1 HOUR)');
    $n->execute([$ipHash]);
    if ((int)$n->fetchColumn() >= 30) {
        poll_json(['ok' => true, 'limited' => true]);
    }
    $pdo->prepare('INSERT INTO wl_video_reports (kind, video_id, lesson_id, code, domain, page, extra, had_referrer, ua, ip_hash)
        VALUES (?,?,?,?,?,?,?,?,?,?)')->execute([$kind, $video, $lesson, $code, $domain, $page, $extra, $ref, $ua, $ipHash]);
    if (random_int(1, 40) === 1) {
        $pdo->exec('DELETE FROM wl_video_reports WHERE created_at < (NOW() - INTERVAL 30 DAY)');
    }
} catch (Throwable $e) {
    error_log('video-health failed: ' . $e->getMessage());
    poll_json(['ok' => false], 500);
}
poll_json(['ok' => true]);
