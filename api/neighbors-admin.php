<?php
/**
 * Token-protected moderation hook for the Community Board.
 * Used by fox-valley-digest/neighbors_queue.py and the daily build. Sends no email.
 * Actions: export, messages, message_status, published, set_status, backfill_replies (optional alt for a photo), photo_fetch,
 *          reject_photo, flag_photo, publish_photo, reunited, refresh, purge_test.
 * Shout-Out videos: env_probe, video_fetch, video_put (raw body), video_result (ok|flag|reject), video_approve, video_reject.
 */
declare(strict_types=1);
@include_once __DIR__ . '/ntfy-lib.php';
require __DIR__ . '/neighbors-lib.php';

/** Raw-body upload from the box: the transcoded web copy (part=video) or its poster (part=poster). Token already checked. */
function nbv_put_endpoint(): void {
    $id = (int)($_GET['id'] ?? 0);
    $part = (string)($_GET['part'] ?? '');
    if ($id <= 0 || !in_array($part, ['video', 'poster'], true)) {
        poll_json(['ok' => false, 'error' => 'id and part (video|poster) required'], 400);
    }
    try {
        $pdo = poll_db();
        nb_init_schema($pdo);
        $st = $pdo->prepare('SELECT video_status FROM neighbors_posts WHERE id = ?');
        $st->execute([$id]);
        $vs = $st->fetchColumn();
    } catch (Throwable $e) {
        poll_json(['ok' => false, 'error' => 'Database unavailable'], 500);
    }
    if ($vs === false || !in_array((string)$vs, ['held', 'flagged'], true)) {
        poll_json(['ok' => false, 'error' => 'not a video waiting for its web copy'], 409);
    }
    $dir = nbv_private_dir();
    $tmp = "$dir/$id.part." . bin2hex(random_bytes(4));
    $in = fopen('php://input', 'rb');
    $out = fopen($tmp, 'wb');
    if (!$in || !$out) {
        poll_json(['ok' => false, 'error' => 'cannot write'], 500);
    }
    $limit = $part === 'video' ? NBV_OUT_MAX_BYTES : 2 * 1024 * 1024;
    $n = 0;
    while (!feof($in)) {
        $chunk = fread($in, 1048576);
        if ($chunk === false || $chunk === '') {
            break;
        }
        $n += strlen($chunk);
        if ($n > $limit) {
            fclose($in);
            fclose($out);
            @unlink($tmp);
            poll_json(['ok' => false, 'error' => 'too large'], 413);
        }
        fwrite($out, $chunk);
    }
    fclose($in);
    fclose($out);
    if ($part === 'video') {
        $okType = nbv_sniff($tmp) === 'mp4' && nbv_finfo_ok($tmp, 'mp4');
        if ($okType) {
            // The server's own header check, again, on the box's output.
            try {
                nbv_validate($tmp, $n);
            } catch (Throwable $e) {
                $okType = false;
            }
        }
    } else {
        $okType = photo_sniff_type($tmp) === 'jpeg' && @getimagesize($tmp) !== false;
    }
    if (!$okType || $n < 1024) {
        @unlink($tmp);
        poll_json(['ok' => false, 'error' => 'not an acceptable ' . $part . ' file'], 415);
    }
    $dest = $part === 'video' ? "$dir/$id.mp4" : "$dir/$id.poster.jpg";
    if (!@rename($tmp, $dest)) {
        @unlink($tmp);
        poll_json(['ok' => false, 'error' => 'cannot store'], 500);
    }
    @chmod($dest, 0640);
    poll_json(['ok' => true, 'id' => $id, 'part' => $part, 'bytes' => $n]);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    poll_json(['ok' => false, 'error' => 'POST required'], 405);
}
$cfg = poll_config();
$token = (string)($cfg['pipeline_token'] ?? '');
$given = (string)($_SERVER['HTTP_X_PIPELINE_TOKEN'] ?? '');
if ($token === '' || !hash_equals($token, $given)) {
    poll_json(['ok' => false, 'error' => 'Unauthorized'], 403);
}
if ((string)($_GET['action'] ?? '') === 'video_put') {
    nbv_put_endpoint();
}
$body = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($body)) {
    $body = $_POST;
}
$action = (string)($body['action'] ?? '');

try {
    $pdo = poll_db();
    nb_init_schema($pdo);
} catch (Throwable $e) {
    poll_json(['ok' => false, 'error' => 'Database unavailable'], 500);
}

function nb_admin_row(array $r): array {
    $pub = nb_public_row($r, poll_now());
    return $pub + [
        'status' => (string)$r['status'],
        'hold_reason' => (string)($r['hold_reason'] ?? ''),
        'photo_status' => (string)($r['photo_status'] ?? 'none'),
        'video_status' => (string)($r['video_status'] ?? 'none'),
        'video_meta' => json_decode((string)($r['video'] ?? ''), true) ?: null,
        'contact_mode' => (string)($r['contact_mode'] ?? ''),
        'phone_private' => (string)($r['phone'] ?? ''),
        'email' => (string)$r['email'],
        'report_count' => (int)$r['report_count'],
        'geocode_status' => (string)($r['geocode_status'] ?? ''),
        'created_at' => (string)$r['created_at'],
        'expires_at' => (string)$r['expires_at'],
    ];
}

function nb_sync_photo(PDO $pdo, int $id, bool $publish, string $alt = ''): void {
    $st = $pdo->prepare('SELECT board, title, status, photo, photo_status FROM neighbors_posts WHERE id = ?');
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row || ($row['photo_status'] ?? 'none') === 'none') {
        return;
    }
    $meta = json_decode((string)($row['photo'] ?? ''), true) ?: [];
    if ($alt === '' && (string)($row['board'] ?? '') === 'shoutout') {
        $name = trim((string)($row['title'] ?? ''));
        $alt = 'Photo shared with the Shout-Out for ' . ($name !== '' ? $name : 'this post');
    }
    if ($alt !== '') {
        $meta['alt'] = mb_substr(trim(strip_tags($alt)), 0, 160);
    }
    if ($publish) {
        $pub = nb_publish_photo($id, $meta);
        if ($pub) {
            if ((string)$row['status'] === 'published') {
                $pdo->prepare("UPDATE neighbors_posts SET photo = ?, photo_status = 'published', hold_reason = NULL WHERE id = ?")
                    ->execute([json_encode($pub, JSON_UNESCAPED_SLASHES), $id]);
            } else {
                $pdo->prepare("UPDATE neighbors_posts SET photo = ?, photo_status = 'published' WHERE id = ?")
                    ->execute([json_encode($pub, JSON_UNESCAPED_SLASHES), $id]);
            }
        }
    } else {
        nb_unpublish_photo($id);
        $pdo->prepare("UPDATE neighbors_posts SET photo_status = 'held' WHERE id = ? AND photo_status = 'published'")->execute([$id]);
    }
}

nb_expire($pdo);

if ($action === 'export') {
    $status = preg_replace('/[^a-z-]/', '', (string)($body['status'] ?? 'queue')) ?: 'queue';
    $days = max(1, min(365, (int)($body['days'] ?? 30)));
    if ($status === 'queue') {
        $st = $pdo->prepare("SELECT * FROM neighbors_posts WHERE status = 'held' OR photo_status = 'held' OR created_at >= (NOW() - INTERVAL ? DAY) ORDER BY created_at DESC LIMIT 500");
        $st->execute([$days]);
    } elseif ($status === 'all') {
        $st = $pdo->query('SELECT * FROM neighbors_posts ORDER BY created_at DESC LIMIT 2000');
    } else {
        $st = $pdo->prepare('SELECT * FROM neighbors_posts WHERE status = ? ORDER BY created_at DESC LIMIT 1000');
        $st->execute([$status]);
    }
    $rows = array_map('nb_admin_row', $st->fetchAll(PDO::FETCH_ASSOC));
    poll_json(['ok' => true, 'count' => count($rows), 'items' => $rows]);
}

if ($action === 'messages') {
    $st = $pdo->query("SELECT m.*, p.title AS post_title, p.email AS owner_email, p.phone AS owner_phone FROM neighbors_messages m LEFT JOIN neighbors_posts p ON p.id = m.post_id WHERE m.status = 'new' OR m.created_at >= (NOW() - INTERVAL 14 DAY) ORDER BY m.created_at DESC LIMIT 500");
    poll_json(['ok' => true, 'items' => $st->fetchAll(PDO::FETCH_ASSOC)]);
}

if ($action === 'message_status') {
    $id = (int)($body['id'] ?? 0);
    $status = (string)($body['status'] ?? '');
    if ($id <= 0 || !in_array($status, ['new', 'passed', 'spam'], true)) {
        poll_json(['ok' => false, 'error' => 'id and status (new|passed|spam) required'], 400);
    }
    $pdo->prepare('UPDATE neighbors_messages SET status = ? WHERE id = ?')->execute([$status, $id]);
    poll_json(['ok' => true, 'id' => $id, 'status' => $status]);
}

if ($action === 'published') {
    poll_json(['ok' => true, 'items' => nb_live_rows($pdo, poll_now())]);
}

if ($action === 'set_status') {
    $id = (int)($body['id'] ?? 0);
    $status = (string)($body['status'] ?? '');
    if ($id <= 0 || !in_array($status, ['published', 'held', 'removed'], true)) {
        poll_json(['ok' => false, 'error' => 'id and status (published|held|removed) required'], 400);
    }
    $st = $pdo->prepare('SELECT id FROM neighbors_posts WHERE id = ?');
    $st->execute([$id]);
    if (!$st->fetchColumn()) {
        poll_json(['ok' => false, 'error' => 'not found', 'id' => $id], 404);
    }
    try {
        // Decide in PHP: comparing a bound parameter to a literal in SQL fails with "Illegal mix of collations" on this server.
        if ($status === 'published') {
            $pdo->prepare('UPDATE neighbors_posts SET status = ?, hold_reason = NULL WHERE id = ?')->execute([$status, $id]);
        } else {
            $pdo->prepare('UPDATE neighbors_posts SET status = ? WHERE id = ?')->execute([$status, $id]);
        }
    } catch (Throwable $e) {
        error_log('neighbors set_status failed: ' . $e->getMessage());
        poll_json(['ok' => false, 'error' => 'database update failed: ' . ($e instanceof PDOException ? (string)($e->errorInfo[2] ?? $e->getCode()) : get_class($e))], 500);
    }
    if ($status !== 'published') {
        // A post that is held or removed must not keep a public video.
        nbv_unpublish($id);
        if ($status === 'removed') {
            nbv_delete_files($id);
            $pdo->prepare("UPDATE neighbors_posts SET video_status = IF(video_status = 'none', 'none', 'rejected'), video = NULL WHERE id = ?")->execute([$id]);
        } else {
            $pdo->prepare("UPDATE neighbors_posts SET video_status = IF(video_status = 'published', 'flagged', video_status) WHERE id = ?")->execute([$id]);
        }
    }
    try {
        nb_sync_photo($pdo, $id, $status === 'published' && empty($body['keep_photo_held']), (string)($body['alt'] ?? ''));
    } catch (Throwable $e) {
        error_log('neighbors photo sync failed: ' . $e->getMessage());
    }
    $replyAttached = false;
    if ($status === 'published') {
        try {
            $replyAttached = nb_maybe_attach_editor_reply($pdo, $id);
        } catch (Throwable $e) {
            error_log('neighbors editor reply failed: ' . $e->getMessage());
        }
    }
    poll_json(['ok' => true, 'id' => $id, 'status' => $status, 'reply_attached' => $replyAttached, 'live' => nb_write_json($pdo)]);
}

/* Screening copy of a held photo (private web-size JPEG, base64) so the reviewer can look at it. */
if ($action === 'photo_fetch') {
    $id = (int)($body['id'] ?? 0);
    $st = $pdo->prepare('SELECT photo_status FROM neighbors_posts WHERE id = ?');
    $st->execute([$id]);
    $ps = $st->fetchColumn();
    if ($ps === false) {
        poll_json(['ok' => false, 'error' => 'not found', 'id' => $id], 404);
    }
    if (!in_array((string)$ps, ['held', 'flagged', 'published'], true)) {
        poll_json(['ok' => false, 'error' => 'no photo on file', 'photo_status' => (string)$ps], 404);
    }
    $file = nb_private_dir() . '/' . $id . '.jpg';
    if (!is_file($file)) {
        poll_json(['ok' => false, 'error' => 'no photo on file', 'photo_status' => (string)$ps], 404);
    }
    poll_json(['ok' => true, 'id' => $id, 'photo_status' => (string)$ps, 'jpg_b64' => base64_encode((string)file_get_contents($file))]);
}

/* Photo failed screening: delete its files and keep the post (the text is still reviewed on its own). */
if ($action === 'reject_photo') {
    $id = (int)($body['id'] ?? 0);
    $st = $pdo->prepare('SELECT photo_status FROM neighbors_posts WHERE id = ?');
    $st->execute([$id]);
    $ps = $st->fetchColumn();
    if ($ps === false) {
        poll_json(['ok' => false, 'error' => 'not found', 'id' => $id], 404);
    }
    if (!in_array($ps, ['held', 'published', 'flagged'], true)) {
        poll_json(['ok' => false, 'error' => 'no photo to reject', 'photo_status' => (string)$ps], 409);
    }
    $removed = nb_reject_photo($pdo, $id, (string)($body['reason'] ?? 'other'));
    poll_json(['ok' => true, 'id' => $id, 'files_removed' => $removed, 'live' => nb_write_json($pdo)]);
}


/* Mark a held photo as flagged (nudity/explicit). Files stay private; the post text is unchanged. */
if ($action === 'flag_photo') {
    $id = (int)($body['id'] ?? 0);
    $reason = preg_replace('/[^a-z0-9 _-]/i', '', (string)($body['reason'] ?? 'nudity')) ?: 'nudity';
    $reason = mb_substr($reason, 0, 40);
    $st = $pdo->prepare('SELECT photo_status, status FROM neighbors_posts WHERE id = ?');
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        poll_json(['ok' => false, 'error' => 'not found', 'id' => $id], 404);
    }
    if (!in_array((string)$row['photo_status'], ['held', 'flagged'], true)) {
        poll_json(['ok' => false, 'error' => 'no held photo to flag', 'photo_status' => (string)$row['photo_status']], 409);
    }
    $note = mb_substr('photo flagged: ' . $reason, 0, 250);
    $pdo->prepare("UPDATE neighbors_posts SET photo_status = 'flagged', hold_reason = ? WHERE id = ?")
        ->execute([$note, $id]);
    if (function_exists('ntfy_submission')) { ntfy_submission('Community Board photo', 'held', ['force_status' => 'held', 'url' => '/community/']); }
    poll_json(['ok' => true, 'id' => $id, 'photo_status' => 'flagged', 'reason' => $reason, 'live' => nb_write_json($pdo)]);
}

/* Publish a held or flagged photo on an already-published post (after screening). */
if ($action === 'publish_photo') {
    $id = (int)($body['id'] ?? 0);
    $st = $pdo->prepare('SELECT status, photo_status FROM neighbors_posts WHERE id = ?');
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        poll_json(['ok' => false, 'error' => 'not found', 'id' => $id], 404);
    }
    if ((string)$row['status'] !== 'published') {
        poll_json(['ok' => false, 'error' => 'post is not published', 'status' => (string)$row['status']], 409);
    }
    if (!in_array((string)$row['photo_status'], ['held', 'flagged'], true)) {
        poll_json(['ok' => false, 'error' => 'no photo to publish', 'photo_status' => (string)$row['photo_status']], 409);
    }
    try {
        nb_sync_photo($pdo, $id, true, (string)($body['alt'] ?? ''));
    } catch (Throwable $e) {
        error_log('neighbors publish_photo failed: ' . $e->getMessage());
        poll_json(['ok' => false, 'error' => 'photo publish failed'], 500);
    }
    poll_json(['ok' => true, 'id' => $id, 'live' => nb_write_json($pdo)]);
}


/* What the web host can do (read-only; no secrets). */
if ($action === 'env_probe') {
    $dis = array_map('trim', explode(',', (string)ini_get('disable_functions')));
    poll_json(['ok' => true, 'php' => PHP_VERSION, 'exec_enabled' => function_exists('exec') && !in_array('exec', $dis, true),
        'ffprobe_on_host' => nbv_ffprobe_seconds(__FILE__) !== null || is_executable('/usr/bin/ffprobe'),
        'upload_max_filesize' => (string)ini_get('upload_max_filesize'), 'post_max_size' => (string)ini_get('post_max_size'),
        'max_execution_time' => (string)ini_get('max_execution_time'), 'memory_limit' => (string)ini_get('memory_limit'),
        'finfo' => function_exists('finfo_open'), 'private_dir_ok' => (bool)nbv_private_dir(), 'pending_videos' => nbv_pending($pdo),
        'private_video_files' => array_values(array_filter(array_map('basename', glob(nbv_private_dir() . '/*') ?: []), static fn ($n) => $n !== 'index.html')),
        'public_video_files' => array_values(array_filter(array_map('basename', glob(nbv_public_dir() . '/*') ?: []), static fn ($n) => $n !== 'index.html'))]);
}

/* Original upload for the box check (streamed). part=web streams the transcoded copy for a human look. */
if ($action === 'video_fetch') {
    $id = (int)($body['id'] ?? 0);
    $st = $pdo->prepare('SELECT video_status FROM neighbors_posts WHERE id = ?');
    $st->execute([$id]);
    $vs = $st->fetchColumn();
    if ($vs === false || !in_array((string)$vs, ['held', 'flagged', 'published'], true)) {
        poll_json(['ok' => false, 'error' => 'no video on file', 'video_status' => $vs === false ? null : (string)$vs], 404);
    }
    $dir = nbv_private_dir();
    $file = ($body['part'] ?? '') === 'web' ? "$dir/$id.mp4" : (($body['part'] ?? '') === 'poster' ? "$dir/$id.poster.jpg" : ((glob("$dir/$id.raw.*") ?: [null])[0]));
    if (!$file || !is_file($file)) {
        poll_json(['ok' => false, 'error' => 'no file', 'video_status' => (string)$vs], 404);
    }
    header('Content-Type: application/octet-stream');
    header('Content-Length: ' . filesize($file));
    header('Cache-Control: no-store');
    readfile($file);
    exit;
}

/*
 * Verdict from the box check. verdict: ok | flag | reject. The box sends the measured decoded length, what it
 * read on screen (ocr) and heard (transcript); the server runs that text through the Shout-Out language screen.
 * Anything doubtful stays out of public view; publishing needs a clean verdict AND a published post.
 */
if ($action === 'video_result') {
    $id = (int)($body['id'] ?? 0);
    $verdict = (string)($body['verdict'] ?? '');
    $st = $pdo->prepare('SELECT status, video, video_status FROM neighbors_posts WHERE id = ?');
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        poll_json(['ok' => false, 'error' => 'not found', 'id' => $id], 404);
    }
    if (!in_array((string)$row['video_status'], ['held', 'flagged'], true)) {
        poll_json(['ok' => false, 'error' => 'no video waiting', 'video_status' => (string)$row['video_status']], 409);
    }
    $reason = mb_substr(preg_replace('/[^a-z0-9 ,;:()._-]/i', '', (string)($body['reason'] ?? '')) ?? '', 0, 120);
    $meta = json_decode((string)($row['video'] ?? ''), true) ?: [];
    foreach (['out_w', 'out_h', 'out_seconds', 'measured_seconds', 'out_bytes'] as $k) {
        if (isset($body[$k]) && is_numeric($body[$k])) {
            $meta[$k] = (float)$body[$k];
        }
    }
    $text = trim((string)($body['ocr'] ?? '') . ' ' . (string)($body['transcript'] ?? ''));
    if ($verdict === 'ok') {
        $measured = (float)($meta['measured_seconds'] ?? 0);
        if ($measured <= 0) {
            $verdict = 'flag';
            $reason = 'no measured length from the box';
        } elseif ($measured > NBV_MAX_SECONDS + NBV_TOLERANCE_SECONDS) {
            $verdict = 'reject';
            $reason = 'longer than 30 seconds';
        } elseif ($text !== '' && nb_shoutout_screen('', $text)) {
            $verdict = 'flag';
            $reason = 'language in the video';
        }
    }
    if ($verdict === 'reject') {
        $n = nbv_delete_files($id);
        $pdo->prepare("UPDATE neighbors_posts SET video = NULL, video_status = 'rejected', hold_reason = ? WHERE id = ?")
            ->execute([mb_substr('video rejected' . ($reason !== '' ? ': ' . $reason : ''), 0, 250), $id]);
        if (function_exists('ntfy_submission')) { ntfy_submission('Shout-Out video', 'rejected', ['force_status' => 'rejected', 'url' => '/community/']); }
        poll_json(['ok' => true, 'id' => $id, 'video_status' => 'rejected', 'files_removed' => $n, 'live' => nb_write_json($pdo)]);
    }
    if ($verdict === 'flag') {
        nbv_unpublish($id);
        foreach (glob(nbv_private_dir() . "/$id.raw.*") ?: [] as $raw) {
            @unlink($raw); // the original is not kept; Paul reviews the small web copy
        }
        $pdo->prepare("UPDATE neighbors_posts SET video = ?, video_status = 'flagged', hold_reason = ? WHERE id = ?")
            ->execute([json_encode($meta), mb_substr('video flagged' . ($reason !== '' ? ': ' . $reason : ''), 0, 250), $id]);
        if (function_exists('ntfy_submission')) { ntfy_submission('Shout-Out video', 'held', ['force_status' => 'held', 'url' => '/community/']); }
        poll_json(['ok' => true, 'id' => $id, 'video_status' => 'flagged', 'reason' => $reason, 'live' => nb_write_json($pdo)]);
    }
    if ($verdict !== 'ok') {
        poll_json(['ok' => false, 'error' => 'verdict must be ok, flag or reject'], 400);
    }
    if ((string)$row['status'] !== 'published') {
        poll_json(['ok' => false, 'error' => 'post is not published; the video stays held', 'status' => (string)$row['status']], 409);
    }
    $name = trim((string)($pdo->query('SELECT title FROM neighbors_posts WHERE id = ' . (int)$id)->fetchColumn() ?: ''));
    $meta['alt'] = 'Video shared with the Shout-Out for ' . ($name !== '' ? $name : 'this post');
    $pub = nbv_publish($id, $meta);
    if (!$pub) {
        poll_json(['ok' => false, 'error' => 'web copy missing; the video stays held'], 409);
    }
    foreach (glob(nbv_private_dir() . "/$id.raw.*") ?: [] as $raw) {
        @unlink($raw);
    }
    $pdo->prepare("UPDATE neighbors_posts SET video = ?, video_status = 'published', hold_reason = NULL WHERE id = ?")
        ->execute([json_encode($pub, JSON_UNESCAPED_SLASHES), $id]);
    poll_json(['ok' => true, 'id' => $id, 'video_status' => 'published', 'bytes' => $pub['bytes'], 'live' => nb_write_json($pdo)]);
}

/* Paul's override for a flagged video that has its web copy; or a takedown. */
if ($action === 'video_approve' || $action === 'video_reject') {
    $id = (int)($body['id'] ?? 0);
    $st = $pdo->prepare('SELECT status, title, video, video_status FROM neighbors_posts WHERE id = ?');
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row || (string)$row['video_status'] === 'none') {
        poll_json(['ok' => false, 'error' => 'no video on that post'], 404);
    }
    if ($action === 'video_reject') {
        $n = nbv_delete_files($id);
        $pdo->prepare("UPDATE neighbors_posts SET video = NULL, video_status = 'rejected', hold_reason = ? WHERE id = ?")
            ->execute([mb_substr('video rejected: ' . (preg_replace('/[^a-z0-9 _-]/i', '', (string)($body['reason'] ?? 'other')) ?: 'other'), 0, 250), $id]);
        poll_json(['ok' => true, 'id' => $id, 'files_removed' => $n, 'live' => nb_write_json($pdo)]);
    }
    if ((string)$row['status'] !== 'published' || !in_array((string)$row['video_status'], ['held', 'flagged'], true)) {
        poll_json(['ok' => false, 'error' => 'post must be published and the video held or flagged'], 409);
    }
    $meta = json_decode((string)($row['video'] ?? ''), true) ?: [];
    if (empty($meta['measured_seconds']) || (float)$meta['measured_seconds'] > NBV_MAX_SECONDS + NBV_TOLERANCE_SECONDS) {
        poll_json(['ok' => false, 'error' => 'the box has not measured this video at 30 seconds or less'], 409);
    }
    $meta['alt'] = 'Video shared with the Shout-Out for ' . trim((string)$row['title']);
    $pub = nbv_publish($id, $meta);
    if (!$pub) {
        poll_json(['ok' => false, 'error' => 'web copy missing'], 409);
    }
    $pdo->prepare("UPDATE neighbors_posts SET video = ?, video_status = 'published', hold_reason = NULL WHERE id = ?")
        ->execute([json_encode($pub, JSON_UNESCAPED_SLASHES), $id]);
    poll_json(['ok' => true, 'id' => $id, 'live' => nb_write_json($pdo)]);
}

if ($action === 'reunited') {
    $id = (int)($body['id'] ?? 0);
    $exp = poll_now()->modify('+' . NB_REUNITED_DAYS . ' days')->format('Y-m-d H:i:s');
    $st = $pdo->prepare("UPDATE neighbors_posts SET reunited_at = NOW(), expires_at = ? WHERE id = ? AND board = 'pet'");
    $st->execute([$exp, $id]);
    if ($st->rowCount() < 1) {
        poll_json(['ok' => false, 'error' => 'not a pet post'], 404);
    }
    poll_json(['ok' => true, 'id' => $id, 'live' => nb_write_json($pdo)]);
}

if ($action === 'refresh') {
    poll_json(['ok' => true, 'live' => nb_write_json($pdo)]);
}

if ($action === 'backfill_replies') {
    poll_json(['ok' => true] + nb_backfill_editor_replies($pdo));
}

if ($action === 'purge_test') {
    $where = "title LIKE 'TEST:%' OR title LIKE '[test]%' OR message LIKE 'TEST:%' OR message LIKE '[test]%'";
    $ids = array_map('intval', $pdo->query("SELECT id FROM neighbors_posts WHERE $where")->fetchAll(PDO::FETCH_COLUMN));
    foreach ($ids as $id) {
        nb_delete_photo($id);
        nbv_delete_files($id);
    }
    if ($ids) {
        $in = implode(',', $ids);
        $pdo->exec("DELETE FROM neighbors_messages WHERE post_id IN ($in)");
    }
    $pdo->exec("DELETE FROM neighbors_messages WHERE message LIKE 'TEST:%' OR message LIKE '[test]%'");
    $del = $pdo->prepare("DELETE FROM neighbors_posts WHERE $where");
    $del->execute();
    poll_json(['ok' => true, 'removed' => $del->rowCount(), 'live' => nb_write_json($pdo)]);
}

poll_json(['ok' => false, 'error' => 'Unknown action'], 400);
