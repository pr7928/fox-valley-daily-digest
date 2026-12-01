<?php
/**
 * Message of the Day admin API.
 * Auth: X-Pipeline-Token (CLI / daily build) OR a logged-in /motivation/admin/ session.
 * Cookie sessions require a CSRF token on anything that writes. Sends no email.
 *
 * Pipeline or session: state, day, messages, add/edit/remove/schedule/queue_message,
 *                      pin, unpin, export, set_status, purge_test, upcoming
 * Pipeline only:       set_admin_hash
 * Public (rate limited): login, logout, session (status)
 */
declare(strict_types=1);
require_once __DIR__ . '/motivation-lib.php';

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if ($method !== 'POST') {
    poll_json(['ok' => false, 'error' => 'POST required'], 405);
}

$raw = file_get_contents('php://input') ?: '';
$body = json_decode($raw, true);
if (!is_array($body)) {
    $body = $_POST;
}
$action = (string)($body['action'] ?? $_GET['action'] ?? '');

try {
    $pdo = poll_db();
    mot_init_schema($pdo);
} catch (Throwable $e) {
    poll_json(['ok' => false, 'error' => 'Database unavailable'], 500);
}

/* ---------- public: login / logout / session ---------- */
if ($action === 'session') {
    $sess = mot_session($pdo);
    if ($sess) {
        poll_json(['ok' => true, 'logged_in' => true, 'csrf' => (string)$sess['csrf']]);
    }
    poll_json(['ok' => true, 'logged_in' => false]);
}

if ($action === 'logout') {
    $sess = mot_session($pdo);
    if ($sess) {
        $pdo->prepare('DELETE FROM motivation_sessions WHERE id = ?')->execute([(int)$sess['id']]);
    }
    mot_clear_session_cookie();
    poll_json(['ok' => true, 'logged_in' => false]);
}

if ($action === 'login') {
    $ipHash = poll_hmac(poll_client_ip(), 'mot-login');
    if (!poll_rate_limit($pdo, $ipHash, MOT_LOGIN_MAX, MOT_LOGIN_WINDOW)) {
        poll_json(['ok' => false, 'error' => 'Too many sign-in tries. Please wait a few minutes and try again.'], 429);
    }
    $password = (string)($body['password'] ?? '');
    $hash = mot_setting($pdo, 'admin_password_hash');
    // Dummy hash so a missing config still takes a constant-time check.
    $dummy = '$2y$10$usesomesillystringfore7hnbRJHxMlhPL2u.DUMMYHASH12';
    $ok = $hash !== '' && password_verify($password, $hash);
    if (!$ok) {
        // Still run a verify against the dummy when no hash is set.
        if ($hash === '') {
            password_verify($password, $dummy);
        }
        poll_json(['ok' => false, 'error' => 'That password didn’t work. Please try again.'], 401);
    }
    if (password_needs_rehash($hash, PASSWORD_DEFAULT)) {
        mot_set_setting($pdo, 'admin_password_hash', password_hash($password, PASSWORD_DEFAULT));
    }
    $token = mot_new_token();
    $csrf = mot_new_token();
    $pdo->prepare('INSERT INTO motivation_sessions (token_hash, csrf, ip_hash) VALUES (?, ?, ?)')
        ->execute([mot_hash_token($token), $csrf, $ipHash]);
    mot_set_session_cookie($token);
    poll_json(['ok' => true, 'logged_in' => true, 'csrf' => $csrf]);
}

/* ---------- pipeline-only: store the password hash ---------- */
if ($action === 'set_admin_hash') {
    if (!mot_pipeline_ok()) {
        poll_json(['ok' => false, 'error' => 'Unauthorized'], 403);
    }
    $hash = (string)($body['hash'] ?? '');
    if (!preg_match('/^\$2[ayb]\$\d{2}\$/', $hash) && !preg_match('/^\$argon2/', $hash)) {
        poll_json(['ok' => false, 'error' => 'invalid hash'], 400);
    }
    mot_set_setting($pdo, 'admin_password_hash', $hash);
    poll_json(['ok' => true]);
}

/* Everything else needs a pipeline token or a session. Writes need CSRF when via session. */
$readActions = ['state', 'day', 'messages', 'export', 'upcoming', 'published'];
$writeActions = [
    'add_message', 'edit_message', 'remove_message', 'schedule_message', 'queue_message',
    'pin', 'unpin', 'set_status', 'purge_test',
];
if (!in_array($action, array_merge($readActions, $writeActions), true)) {
    poll_json(['ok' => false, 'error' => 'Unknown action'], 400);
}
$auth = mot_require_auth($pdo, in_array($action, $writeActions, true), $body);

if ($action === 'state' || $action === 'upcoming') {
    $days = max(1, min(60, (int)($body['days'] ?? 21)));
    $start = mot_day_string((string)($body['day'] ?? mot_today()));
    $msgs = $pdo->query("SELECT * FROM motivation_messages WHERE status <> 'removed' ORDER BY status, scheduled_date, sort_order, id")
        ->fetchAll(PDO::FETCH_ASSOC);
    $pins = [];
    foreach ($pdo->query('SELECT day, quote_id FROM motivation_pins') as $p) {
        $pins[(string)$p['day']] = (string)$p['quote_id'];
    }
    poll_json([
        'ok' => true,
        'today' => mot_today(),
        'quote' => mot_quote_for($pdo, $start, $start === mot_today()),
        'upcoming' => mot_upcoming($pdo, $start, $days),
        'messages' => array_map('mot_message_row', $msgs),
        'pins' => $pins,
        'held' => array_map('mot_admin_row', $pdo->query(
            "SELECT * FROM motivation_posts WHERE status IN ('held','hidden') ORDER BY created_at DESC LIMIT 200"
        )->fetchAll(PDO::FETCH_ASSOC)),
        'csrf' => $auth['csrf'] ?? '',
    ]);
}

if ($action === 'day') {
    $day = mot_day_string((string)($body['day'] ?? mot_today()));
    $assign = !empty($body['assign']) && $day === mot_today();
    poll_json([
        'ok' => true,
        'day' => $day,
        'today' => mot_today(),
        'quote' => mot_quote_for($pdo, $day, $assign),
        'posts' => mot_live_posts($pdo, $day),
        'archive' => mot_archive($pdo, mot_today(), 30),
        'upcoming' => mot_upcoming($pdo, mot_today(), 21),
    ]);
}

if ($action === 'published') {
    $day = mot_day_string((string)($body['day'] ?? mot_today()));
    poll_json(['ok' => true, 'items' => mot_live_posts($pdo, $day), 'quote' => mot_quote_for($pdo, $day, false)]);
}

if ($action === 'messages') {
    $rows = $pdo->query("SELECT * FROM motivation_messages WHERE status <> 'removed' OR updated_at >= (NOW() - INTERVAL 14 DAY) ORDER BY id DESC LIMIT 500")
        ->fetchAll(PDO::FETCH_ASSOC);
    poll_json(['ok' => true, 'items' => array_map('mot_message_row', $rows)]);
}

if ($action === 'add_message') {
    $text = submit_clean((string)($body['body'] ?? $body['text'] ?? ''), 800);
    if (mb_strlen($text) < 8) {
        poll_json(['ok' => false, 'error' => 'Message is too short'], 400);
    }
    $mode = strtolower((string)($body['author_mode'] ?? 'default'));
    if (!in_array($mode, ['default', 'custom', 'none'], true)) {
        $mode = 'default';
    }
    $author = submit_clean((string)($body['author'] ?? ''), 160);
    if ($mode === 'default' || ($mode !== 'none' && $author === '')) {
        $mode = 'default';
        $author = MOT_DEFAULT_AUTHOR;
    }
    if ($mode === 'none') {
        $author = '';
    }
    $scheduled = trim((string)($body['scheduled_date'] ?? ''));
    $status = strtolower((string)($body['status'] ?? ''));
    if ($scheduled !== '') {
        $scheduled = mot_day_string($scheduled);
        $status = 'scheduled';
        $exists = $pdo->prepare("SELECT id FROM motivation_messages WHERE scheduled_date = ? AND status <> 'removed'");
        $exists->execute([$scheduled]);
        if ($exists->fetchColumn()) {
            poll_json(['ok' => false, 'error' => 'That date already has a scheduled message'], 409);
        }
    } else {
        $scheduled = null;
        $status = 'queued';
    }
    $pdo->prepare('INSERT INTO motivation_messages (body, author, author_mode, status, scheduled_date) VALUES (?,?,?,?,?)')
        ->execute([$text, $author, $mode, $status, $scheduled]);
    $id = (int)$pdo->lastInsertId();
    $st = $pdo->prepare('SELECT * FROM motivation_messages WHERE id = ?');
    $st->execute([$id]);
    $msg = mot_message_row($st->fetch(PDO::FETCH_ASSOC));
    poll_json(['ok' => true, 'message' => $msg, 'quote' => $scheduled ? mot_quote_for($pdo, $scheduled, false) : null]);
}

if ($action === 'edit_message') {
    $id = (int)($body['id'] ?? 0);
    $st = $pdo->prepare('SELECT * FROM motivation_messages WHERE id = ?');
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        poll_json(['ok' => false, 'error' => 'not found'], 404);
    }
    $text = array_key_exists('body', $body) || array_key_exists('text', $body)
        ? submit_clean((string)($body['body'] ?? $body['text'] ?? ''), 800)
        : (string)$row['body'];
    if (mb_strlen($text) < 8) {
        poll_json(['ok' => false, 'error' => 'Message is too short'], 400);
    }
    $mode = array_key_exists('author_mode', $body) ? strtolower((string)$body['author_mode']) : (string)$row['author_mode'];
    if (!in_array($mode, ['default', 'custom', 'none'], true)) {
        $mode = 'default';
    }
    $author = array_key_exists('author', $body) ? submit_clean((string)$body['author'], 160) : (string)$row['author'];
    if ($mode === 'default') {
        $author = MOT_DEFAULT_AUTHOR;
    } elseif ($mode === 'none') {
        $author = '';
    }
    $pdo->prepare('UPDATE motivation_messages SET body = ?, author = ?, author_mode = ? WHERE id = ?')
        ->execute([$text, $author, $mode, $id]);
    $st->execute([$id]);
    poll_json(['ok' => true, 'message' => mot_message_row($st->fetch(PDO::FETCH_ASSOC))]);
}

if ($action === 'remove_message') {
    $id = (int)($body['id'] ?? 0);
    $pdo->prepare("UPDATE motivation_messages SET status = 'removed', scheduled_date = NULL, used_date = NULL WHERE id = ?")->execute([$id]);
    poll_json(['ok' => true, 'id' => $id]);
}

if ($action === 'schedule_message') {
    $id = (int)($body['id'] ?? 0);
    $day = mot_day_string((string)($body['scheduled_date'] ?? $body['date'] ?? ''));
    $exists = $pdo->prepare("SELECT id FROM motivation_messages WHERE scheduled_date = ? AND status <> 'removed' AND id <> ?");
    $exists->execute([$day, $id]);
    if ($exists->fetchColumn()) {
        poll_json(['ok' => false, 'error' => 'That date already has a scheduled message'], 409);
    }
    $st = $pdo->prepare("UPDATE motivation_messages SET status = 'scheduled', scheduled_date = ?, used_date = NULL WHERE id = ? AND status <> 'removed'");
    $st->execute([$day, $id]);
    if ($st->rowCount() < 1) {
        poll_json(['ok' => false, 'error' => 'not found'], 404);
    }
    poll_json(['ok' => true, 'id' => $id, 'quote' => mot_quote_for($pdo, $day, false)]);
}

if ($action === 'queue_message') {
    $id = (int)($body['id'] ?? 0);
    $st = $pdo->prepare("UPDATE motivation_messages SET status = 'queued', scheduled_date = NULL, used_date = NULL WHERE id = ? AND status <> 'removed'");
    $st->execute([$id]);
    if ($st->rowCount() < 1) {
        poll_json(['ok' => false, 'error' => 'not found'], 404);
    }
    poll_json(['ok' => true, 'id' => $id]);
}

if ($action === 'pin') {
    $day = mot_day_string((string)($body['day'] ?? ''));
    $qid = preg_replace('/[^a-z0-9-]/', '', strtolower((string)($body['quote_id'] ?? ''))) ?? '';
    if ($qid === '') {
        poll_json(['ok' => false, 'error' => 'quote_id required'], 400);
    }
    $pdo->prepare('INSERT INTO motivation_pins (day, quote_id) VALUES (?, ?) ON DUPLICATE KEY UPDATE quote_id = VALUES(quote_id)')
        ->execute([$day, $qid]);
    poll_json(['ok' => true, 'day' => $day, 'quote' => mot_quote_for($pdo, $day, false)]);
}

if ($action === 'unpin') {
    $day = mot_day_string((string)($body['day'] ?? ''));
    $pdo->prepare('DELETE FROM motivation_pins WHERE day = ?')->execute([$day]);
    poll_json(['ok' => true, 'day' => $day, 'quote' => mot_quote_for($pdo, $day, false)]);
}

if ($action === 'export') {
    $status = preg_replace('/[^a-z-]/', '', (string)($body['status'] ?? 'queue')) ?: 'queue';
    $days = max(1, min(365, (int)($body['days'] ?? 30)));
    if ($status === 'queue') {
        $st = $pdo->prepare("SELECT * FROM motivation_posts WHERE status IN ('held','hidden') OR created_at >= (NOW() - INTERVAL ? DAY) ORDER BY created_at DESC LIMIT 500");
        $st->execute([$days]);
    } elseif ($status === 'all') {
        $st = $pdo->query('SELECT * FROM motivation_posts ORDER BY created_at DESC LIMIT 2000');
    } elseif ($status === 'held') {
        $st = $pdo->query("SELECT * FROM motivation_posts WHERE status IN ('held','hidden') ORDER BY created_at DESC LIMIT 500");
    } else {
        $st = $pdo->prepare('SELECT * FROM motivation_posts WHERE status = ? ORDER BY created_at DESC LIMIT 1000');
        $st->execute([$status]);
    }
    poll_json(['ok' => true, 'count' => $st->rowCount(), 'items' => array_map('mot_admin_row', $st->fetchAll(PDO::FETCH_ASSOC))]);
}

if ($action === 'set_status') {
    $id = (int)($body['id'] ?? 0);
    $status = (string)($body['status'] ?? '');
    if ($id <= 0 || !in_array($status, ['published', 'held', 'hidden', 'removed'], true)) {
        poll_json(['ok' => false, 'error' => 'id and status (published|held|hidden|removed) required'], 400);
    }
    $st = $pdo->prepare('SELECT id FROM motivation_posts WHERE id = ?');
    $st->execute([$id]);
    if (!$st->fetchColumn()) {
        poll_json(['ok' => false, 'error' => 'not found', 'id' => $id], 404);
    }
    try {
        if ($status === 'published') {
            $pdo->prepare('UPDATE motivation_posts SET status = ?, hold_reason = NULL WHERE id = ?')->execute([$status, $id]);
        } else {
            $pdo->prepare('UPDATE motivation_posts SET status = ? WHERE id = ?')->execute([$status, $id]);
        }
    } catch (Throwable $e) {
        error_log('motivation set_status failed: ' . $e->getMessage());
        poll_json(['ok' => false, 'error' => 'Could not update that note'], 500);
    }
    $live = (int)$pdo->query("SELECT COUNT(*) FROM motivation_posts WHERE status = 'published'")->fetchColumn();
    poll_json(['ok' => true, 'id' => $id, 'status' => $status, 'live' => $live]);
}

if ($action === 'purge_test') {
    $st = $pdo->query("SELECT id FROM motivation_posts
        WHERE display_name LIKE 'TEST:%' OR display_name LIKE 'TEST :%'
           OR body LIKE 'TEST:%' OR body LIKE 'TEST :%'
           OR LOWER(display_name) LIKE 'test:%' OR LOWER(body) LIKE 'test:%'
           OR LOWER(display_name) LIKE '[test]%' OR LOWER(body) LIKE '[test]%'");
    $ids = $st ? $st->fetchAll(PDO::FETCH_COLUMN) : [];
    $removed = 0;
    if ($ids) {
        $in = implode(',', array_map('intval', $ids));
        $pdo->exec("DELETE FROM motivation_reports WHERE post_id IN ($in)");
        $removed = (int)$pdo->exec("DELETE FROM motivation_posts WHERE id IN ($in)");
    }
    $removedMsgs = (int)$pdo->exec("DELETE FROM motivation_messages
        WHERE body LIKE 'TEST:%' OR body LIKE 'TEST :%' OR LOWER(body) LIKE 'test:%'
           OR LOWER(body) LIKE '[test]%'");
    poll_json(['ok' => true, 'removed' => $removed, 'removed_messages' => $removedMsgs]);
}

poll_json(['ok' => false, 'error' => 'Unhandled action'], 400);
