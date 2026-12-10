<?php
/**
 * Token-protected moderation hook for Ask a Local (/visit/).
 * Used by fox-valley-digest/askalocal_queue.py. Sends no email.
 * Actions: export, set_status, purge_test, published, unanswered, install_bot_key, install_webhook.
 */
declare(strict_types=1);
require_once __DIR__ . '/askalocal-lib.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    poll_json(['ok' => false, 'error' => 'POST required'], 405);
}
$cfg = poll_config();
$token = (string)($cfg['pipeline_token'] ?? '');
$given = (string)($_SERVER['HTTP_X_PIPELINE_TOKEN'] ?? '');
if ($token === '' || !hash_equals($token, $given)) {
    poll_json(['ok' => false, 'error' => 'Unauthorized'], 403);
}
$body = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($body)) {
    $body = $_POST;
}
$action = (string)($body['action'] ?? '');

try {
    $pdo = poll_db();
    aal_init_schema($pdo);
} catch (Throwable $e) {
    poll_json(['ok' => false, 'error' => 'Database unavailable'], 500);
}

function aal_export_sql(PDO $pdo, string $table, string $kind, string $status, int $days): array {
    if ($status === 'queue') {
        $st = $pdo->prepare("SELECT * FROM {$table} WHERE status IN ('held','hidden') OR created_at >= (NOW() - INTERVAL ? DAY) ORDER BY created_at DESC LIMIT 500");
        $st->execute([$days]);
    } elseif ($status === 'all') {
        $st = $pdo->query("SELECT * FROM {$table} ORDER BY created_at DESC LIMIT 2000");
    } elseif ($status === 'held') {
        $st = $pdo->query("SELECT * FROM {$table} WHERE status IN ('held','hidden') ORDER BY created_at DESC LIMIT 500");
    } else {
        $st = $pdo->prepare("SELECT * FROM {$table} WHERE status = ? ORDER BY created_at DESC LIMIT 1000");
        $st->execute([$status]);
    }
    return array_map(static fn($r) => aal_admin_row($r, $kind), $st->fetchAll(PDO::FETCH_ASSOC));
}

if ($action === 'export') {
    $status = preg_replace('/[^a-z-]/', '', (string)($body['status'] ?? 'queue')) ?: 'queue';
    $days = max(1, min(365, (int)($body['days'] ?? 30)));
    $kind = preg_replace('/[^a-z-]/', '', (string)($body['kind'] ?? 'all')) ?: 'all';
    $items = [];
    if ($kind === 'all' || $kind === 'question') {
        $items = array_merge($items, aal_export_sql($pdo, 'askalocal_questions', 'question', $status, $days));
    }
    if ($kind === 'all' || $kind === 'answer') {
        $items = array_merge($items, aal_export_sql($pdo, 'askalocal_answers', 'answer', $status, $days));
    }
    usort($items, static fn($a, $b) => strcmp((string)$b['created_at'], (string)$a['created_at']));
    poll_json(['ok' => true, 'count' => count($items), 'items' => $items]);
}

if ($action === 'published') {
    poll_json(['ok' => true, 'threads' => aal_live_threads($pdo)]);
}

if ($action === 'unanswered') {
    poll_json(['ok' => true, 'questions' => aal_unanswered($pdo)]);
}

if ($action === 'install_bot_key') {
    $key = (string)($body['key'] ?? '');
    $result = aal_install_bot_key($key);
    if (empty($result['ok'])) {
        poll_json(['ok' => false, 'error' => (string)($result['error'] ?? 'Install failed')], 500);
    }
    poll_json(['ok' => true, 'installed' => true]);
}

if ($action === 'install_webhook') {
    $url = trim((string)($body['url'] ?? ''));
    $secret = trim((string)($body['secret'] ?? ''));
    $urlOk = $url !== '' && strlen($url) <= 500 && !preg_match('/\s/', $url) && str_starts_with(strtolower($url), 'https://');
    if (!$urlOk) {
        poll_json(['ok' => false, 'error' => 'The webhook URL is invalid.'], 400);
    }
    $rUrl = aal_install_outside_webroot('askalocal-routine-webhook-url.txt', $url, 16);
    $rSecret = aal_install_outside_webroot('askalocal-routine-webhook-secret.txt', $secret, 16);
    if (empty($rUrl['ok']) || empty($rSecret['ok'])) {
        $err = (string)(($rUrl['error'] ?? '') ?: ($rSecret['error'] ?? 'Install failed'));
        poll_json(['ok' => false, 'error' => $err], 500);
    }
    poll_json(['ok' => true, 'installed' => true]);
}

/* Phone alerts (ntfy): store the secret topic beside polls-config.php, and send the one-time test push. */
if ($action === 'install_ntfy') {
    $topic = trim((string)($body['topic'] ?? ''));
    if (!preg_match('/^[A-Za-z0-9_-]{16,64}$/', $topic)) {
        poll_json(['ok' => false, 'error' => 'The topic is invalid.'], 400);
    }
    $r = aal_install_outside_webroot('ntfy-topic.txt', $topic, 16);
    if (empty($r['ok'])) {
        poll_json(['ok' => false, 'error' => (string)($r['error'] ?? 'Install failed')], 500);
    }
    poll_json(['ok' => true, 'installed' => true]);
}

if ($action === 'ntfy_test') {
    @include_once __DIR__ . '/ntfy-lib.php';
    $configured = function_exists('ntfy_topic') && ntfy_topic() !== '';
    $sent = $configured && ntfy_publish([
        'title' => 'Fox Valley Daily Digest alerts are set up ✓',
        'message' => 'You will get a push like this for every form, comment and upload on foxvalleydailydigest.com. Items that need your review arrive as high priority.',
        'priority' => 3, 'tags' => ['white_check_mark'], 'click' => NTFY_SITE . '/',
    ]);
    poll_json(['ok' => $sent, 'configured' => $configured]);
}

/* Submission alert e-mail (Dec 9, 2026, Paul pt1211u): send ONE test alert e-mail, clearly labeled TEST, to
 * submit@foxvalleydailydigest.com only (hard-coded in ntfy-lib.php). E-mail channel only: no phone push. */
/* Authenticated SMTP for alert e-mails (Dec 9, 2026): store the submit@ mailbox password in submit-smtp.json
 * beside polls-config.php, outside public_html. Never returns the password. */
if ($action === 'install_submit_smtp') {
    $pw = (string)($body['password'] ?? '');
    if (strlen(trim($pw)) < 8) {
        poll_json(['ok' => false, 'error' => 'password missing'], 400);
    }
    $r = aal_install_outside_webroot('submit-smtp.json', json_encode(['username' => 'submit@foxvalleydailydigest.com', 'password' => trim($pw)], JSON_UNESCAPED_SLASHES), 8);
    if (empty($r['ok'])) {
        poll_json(['ok' => false, 'error' => (string)($r['error'] ?? 'Install failed')], 500);
    }
    poll_json(['ok' => true, 'installed' => true]);
}

/* Connect to smtp.hostinger.com:465 and log in as submit@, then QUIT. Sends no e-mail. */
if ($action === 'alert_smtp_probe') {
    @include_once __DIR__ . '/ntfy-lib.php';
    $r = alert_smtp_send('', true);
    poll_json(['ok' => (bool)$r['ok'], 'stage' => $r['stage'], 'code' => $r['code'], 'configured' => alert_smtp_password() !== '']);
}

if ($action === 'alert_email_test') {
    @include_once __DIR__ . '/ntfy-lib.php';
    if (!function_exists('alert_email_send')) {
        poll_json(['ok' => false, 'error' => 'alert library missing'], 500);
    }
    $msg = ntfy_render(['kind' => 'Shop Local listing', 'status' => 'posted', 'town' => 'Geneva',
        'title' => 'TEST alert, no real submission', 'url' => '/shop-local/']);
    $msg['message'] = 'TEST ONLY. ' . $msg['message'] . ' This checks that submission alerts reach submit@ by e-mail.';
    $sent = alert_email_send($msg, true);
    poll_json(['ok' => $sent, 'channel' => 'email', 'to' => ALERT_EMAIL_TO,
        'pushover_configured' => pushover_config() !== null]);
}

/* Pushover phone alerts (Dec 10, 2026, Paul pt1278u). Install pushover.json beside polls-config.php, outside
 * public_html. Never returns or logs the user key or app token. */
if ($action === 'install_pushover') {
    $user = trim((string)($body['user_key'] ?? ''));
    $tok = trim((string)($body['app_token'] ?? ''));
    if (!preg_match('/^[A-Za-z0-9]{30}$/', $user) || !preg_match('/^[A-Za-z0-9]{30}$/', $tok)) {
        poll_json(['ok' => false, 'error' => 'user_key and app_token must each be 30 letters/digits'], 400);
    }
    $r = aal_install_outside_webroot('pushover.json', json_encode(['user_key' => $user, 'app_token' => $tok], JSON_UNESCAPED_SLASHES), 8);
    if (empty($r['ok'])) {
        poll_json(['ok' => false, 'error' => (string)($r['error'] ?? 'Install failed')], 500);
    }
    @include_once __DIR__ . '/ntfy-lib.php';
    poll_json(['ok' => true, 'installed' => true, 'readable_by_library' => function_exists('pushover_config') && pushover_config() !== null]);
}

/* Validate the installed Pushover credentials (no push sent). */
if ($action === 'pushover_validate') {
    @include_once __DIR__ . '/ntfy-lib.php';
    $v = pushover_validate();
    poll_json(['ok' => $v['ok'], 'configured' => pushover_config() !== null] + $v);
}

/* ONE test through the real alert path (alert_send_channels): e-mail to submit@ and the phone channel. */
if ($action === 'alert_channels_test') {
    @include_once __DIR__ . '/ntfy-lib.php';
    $msg = [
        'title' => "\u{1F98A} Fox Valley Daily Digest: test alert",
        'message' => 'TEST ONLY. Phone alerts for site submissions are working. No real submission was made.',
        'priority' => 3,
        'click' => NTFY_SITE . '/',
    ];
    $r = alert_send_channels($msg);
    poll_json(['ok' => $r['email'] && $r['phone_ok'], 'email_to' => ALERT_EMAIL_TO] + $r);
}

if ($action === 'set_status') {
    $id = (int)($body['id'] ?? 0);
    $kind = (string)($body['kind'] ?? '');
    $status = (string)($body['status'] ?? '');
    $table = aal_table_for($kind);
    if ($id <= 0 || !$table || !in_array($status, ['published', 'held', 'hidden', 'removed'], true)) {
        poll_json(['ok' => false, 'error' => 'id, kind (question|answer) and status (published|held|hidden|removed) required'], 400);
    }
    $st = $pdo->prepare("SELECT id FROM {$table} WHERE id = ?");
    $st->execute([$id]);
    if (!$st->fetchColumn()) {
        poll_json(['ok' => false, 'error' => 'not found', 'id' => $id, 'kind' => $kind], 404);
    }
    $pdo->prepare("UPDATE {$table} SET status = ?, hold_reason = IF(? = 'published', NULL, hold_reason) WHERE id = ?")
        ->execute([$status, $status, $id]);
    if ($kind === 'question' && $status === 'published') {
        aal_queue_question_webhook($pdo, $id);
    }
    $liveQ = (int)$pdo->query("SELECT COUNT(*) FROM askalocal_questions WHERE status = 'published'")->fetchColumn();
    $liveA = (int)$pdo->query("SELECT COUNT(*) FROM askalocal_answers WHERE status = 'published'")->fetchColumn();
    poll_json(['ok' => true, 'id' => $id, 'kind' => $kind, 'status' => $status, 'live_questions' => $liveQ, 'live_answers' => $liveA]);
}

if ($action === 'purge_test') {
    $qSql = "display_name LIKE 'TEST:%' OR display_name LIKE 'TEST :%'
        OR body LIKE 'TEST:%' OR body LIKE 'TEST :%'
        OR LOWER(display_name) LIKE 'test:%' OR LOWER(body) LIKE 'test:%'
        OR LOWER(display_name) LIKE '[test]%' OR LOWER(body) LIKE '[test]%'
        OR visiting_from LIKE 'TEST:%' OR LOWER(visiting_from) LIKE 'test:%' OR LOWER(visiting_from) LIKE '[test]%'";
    $aSql = "display_name LIKE 'TEST:%' OR display_name LIKE 'TEST :%'
        OR body LIKE 'TEST:%' OR body LIKE 'TEST :%'
        OR LOWER(display_name) LIKE 'test:%' OR LOWER(body) LIKE 'test:%'
        OR LOWER(display_name) LIKE '[test]%' OR LOWER(body) LIKE '[test]%'";
    $qIds = $pdo->query("SELECT id FROM askalocal_questions WHERE $qSql")->fetchAll(PDO::FETCH_COLUMN) ?: [];
    $aIds = $pdo->query("SELECT id FROM askalocal_answers WHERE $aSql")->fetchAll(PDO::FETCH_COLUMN) ?: [];
    // Also drop answers that belong to test questions.
    if ($qIds) {
        $in = implode(',', array_map('intval', $qIds));
        $extra = $pdo->query("SELECT id FROM askalocal_answers WHERE question_id IN ($in)")->fetchAll(PDO::FETCH_COLUMN) ?: [];
        $aIds = array_values(array_unique(array_merge(array_map('intval', $aIds), array_map('intval', $extra))));
    }
    $removedA = 0;
    $removedQ = 0;
    if ($aIds) {
        $in = implode(',', array_map('intval', $aIds));
        $pdo->exec("DELETE FROM askalocal_votes WHERE answer_id IN ($in)");
        $pdo->exec("DELETE FROM askalocal_reports WHERE target_type = 'answer' AND target_id IN ($in)");
        $removedA = (int)$pdo->exec("DELETE FROM askalocal_answers WHERE id IN ($in)");
    }
    if ($qIds) {
        $in = implode(',', array_map('intval', $qIds));
        $pdo->exec("DELETE FROM askalocal_reports WHERE target_type = 'question' AND target_id IN ($in)");
        $removedQ = (int)$pdo->exec("DELETE FROM askalocal_questions WHERE id IN ($in)");
    }
    poll_json(['ok' => true, 'removed' => $removedQ + $removedA, 'removed_questions' => $removedQ, 'removed_answers' => $removedA]);
}

poll_json(['ok' => false, 'error' => 'Unknown action'], 400);
