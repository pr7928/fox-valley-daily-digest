<?php
/**
 * Token-protected queue hook for "Meet a Local Business Owner". Used by fox-valley-digest/bizqa_features.py. Sends no email.
 * Actions: export (status held|published|rejected|closed|all), get, set_status (published|held|rejected|closed, note, drop_media, force),
 * edit, delete, purge_test, purge_preview, refresh, stats, photo_fetch + photo_result (box nudity check), video_fetch + video_done
 * (the box downloads an uploaded interview video; once Paul has posted it to YouTube the server copy is deleted).
 * While BIZQA_PREVIEW_ONLY nothing can be published (set_status published -> 409) and no public feed or image is written.
 */
declare(strict_types=1);
require_once __DIR__ . '/bizqa-lib.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') poll_json(['ok' => false, 'error' => 'POST required'], 405);
$token = (string)(poll_config()['pipeline_token'] ?? '');
if ($token === '' || !hash_equals($token, (string)($_SERVER['HTTP_X_PIPELINE_TOKEN'] ?? ''))) poll_json(['ok' => false, 'error' => 'Unauthorized'], 403);
$body = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($body)) $body = $_POST;
$action = (string)($body['action'] ?? '');
try {
    $pdo = poll_db();
    bizqa_init_schema($pdo);
} catch (Throwable $e) {
    poll_json(['ok' => false, 'error' => 'Database unavailable'], 500);
}
$id = (int)($body['id'] ?? 0);
$get = static function (PDO $pdo, int $id): ?array {
    $st = $pdo->prepare('SELECT * FROM bizqa_features WHERE id = ?');
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
};
$refresh = static function (PDO $pdo): int {
    try { return bizqa_write_json($pdo); } catch (Throwable $e) { error_log('bizqa json: ' . $e->getMessage()); return -2; }
};
$addFlag = static function (PDO $pdo, int $id, string $flag): void {
    $r = $pdo->prepare('SELECT flags FROM bizqa_features WHERE id = ?');
    $r->execute([$id]);
    $cur = (string)$r->fetchColumn();
    if ($cur !== '' && str_contains($cur, $flag)) return;
    $pdo->prepare('UPDATE bizqa_features SET flags = ? WHERE id = ?')->execute([mb_substr(($cur !== '' ? $cur . '; ' : '') . $flag, 0, 400), $id]);
};

if ($action === 'stats') {
    $o = ['preview_only' => BIZQA_PREVIEW_ONLY, 'webhook_enabled' => BIZQA_WEBHOOK_ENABLED, 'ntfy_enabled' => BIZQA_NTFY_ENABLED, 'feed_enabled' => BIZQA_FEED_ENABLED];
    foreach ($pdo->query('SELECT status, COUNT(*) c FROM bizqa_features GROUP BY status')->fetchAll(PDO::FETCH_ASSOC) as $r) $o['status_' . $r['status']] = (int)$r['c'];
    $o['preview_rows'] = (int)$pdo->query('SELECT COUNT(*) FROM bizqa_features WHERE is_preview = 1')->fetchColumn();
    $o['test_rows'] = (int)$pdo->query('SELECT COUNT(*) FROM bizqa_features WHERE is_test = 1')->fetchColumn();
    poll_json(['ok' => true] + $o);
}
if ($action === 'export') {
    $status = preg_replace('/[^a-z_]/', '', (string)($body['status'] ?? 'held')) ?: 'held';
    if ($status === 'all') {
        $st = $pdo->query('SELECT * FROM bizqa_features ORDER BY id DESC LIMIT 2000');
        $rows = $st ? $st->fetchAll(PDO::FETCH_ASSOC) : [];
    } else {
        $st = $pdo->prepare('SELECT * FROM bizqa_features WHERE status = ? ORDER BY id ASC LIMIT 1000');
        $st->execute([$status]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
    $items = array_map('bizqa_admin_row', $rows);
    poll_json(['ok' => true, 'count' => count($items), 'posts' => $items]);
}
if ($action === 'get') {
    $r = $get($pdo, $id);
    if (!$r) poll_json(['ok' => false, 'error' => 'Not found'], 404);
    poll_json(['ok' => true, 'post' => bizqa_admin_row($r)]);
}
if ($action === 'published') {
    poll_json(['ok' => true, 'items' => array_map('bizqa_public_row', bizqa_live_rows($pdo))]);
}
if ($action === 'set_status') {
    $status = (string)($body['status'] ?? '');
    if (!in_array($status, ['published', 'held', 'rejected', 'closed'], true)) poll_json(['ok' => false, 'error' => 'Bad status'], 400);
    $r = $get($pdo, $id);
    if (!$r) poll_json(['ok' => false, 'error' => 'Not found'], 404);
    $cur = (string)$r['status'];
    $note = vl_clean((string)($body['note'] ?? ''), 240) ?: null;
    $drop = !empty($body['drop_media']);
    $force = !empty($body['force']);
    if ($status === 'published') {
        if (BIZQA_PREVIEW_ONLY) poll_json(['ok' => false, 'error' => 'private preview: nothing can be published until the feature is switched on (BIZQA_PREVIEW_ONLY)'], 409);
        if ((string)$r['kind'] !== 'owner') poll_json(['ok' => false, 'error' => 'a nomination is a lead, not a feature; it is never published (use close)'], 409);
        if (!in_array($cur, ['held', 'published'], true)) poll_json(['ok' => false, 'error' => "a feature that is '$cur' cannot be approved (only held ones)"], 409);
        if ((int)$r['is_test'] === 1 && !$force) poll_json(['ok' => false, 'error' => 'this is a TEST row; it cannot be published'], 409);
        if (trim((string)$r['business_name']) === '' || trim((string)$r['answers']) === '' || trim((string)$r['owner_name']) === '') poll_json(['ok' => false, 'error' => 'feature is not finished'], 409);
        if ($drop) {
            bizqa_media_delete($id, true, false);
            $pdo->prepare("UPDATE bizqa_features SET photo_status = 'none', photo_meta = NULL WHERE id = ?")->execute([$id]);
            $r = $get($pdo, $id);
        }
        if ((string)$r['photo_status'] === 'flagged' && !$force) poll_json(['ok' => false, 'error' => 'the photo was flagged; approve with --drop-media (or --force after you have looked at it)'], 409);
        if ((string)$r['video_status'] === 'raw') poll_json(['ok' => false, 'error' => 'an uploaded video is still waiting to be moved to YouTube; move it to YouTube and run video-done first'], 409);
        if ((string)$r['video_status'] === 'posted' || (string)$r['video_status'] === 'link') { /* a YouTube link: nothing to host */ }
        $meta = bizqa_publish_photo($id, $r, 'Photo shared by ' . (string)$r['business_name'] . ' for Meet a Local Business Owner');
        $pdo->prepare("UPDATE bizqa_features SET status = 'published', published_at = NOW(), hold_reason = NULL, photo_meta = COALESCE(?, photo_meta),
            verify_note = COALESCE(?, verify_note) WHERE id = ?")->execute([$meta ? json_encode($meta) : null, $note, $id]);
        if ($meta) $pdo->prepare("UPDATE bizqa_features SET photo_status = 'published' WHERE id = ?")->execute([$id]);
    } else {
        $pdo->prepare('UPDATE bizqa_features SET status = ?, hold_reason = ?' . ($cur === 'published' ? ', published_at = NULL' : '') . ' WHERE id = ?')
            ->execute([$status, $note ?? ($status === 'held' ? 'on hold' : null), $id]);
        if ($cur === 'published') {
            foreach (bizqa_public_files($id) as $p) if (is_file($p)) @unlink($p);
        }
        if ($status === 'rejected') {
            bizqa_media_delete($id);
            $pdo->prepare("UPDATE bizqa_features SET photo_status = 'none', photo_meta = NULL, video_status = IF(video_status = 'raw', 'none', video_status) WHERE id = ?")->execute([$id]);
        }
    }
    $n = $refresh($pdo);
    poll_json(['ok' => true, 'id' => $id, 'status' => (string)$get($pdo, $id)['status'], 'live_count' => $n]);
}
if ($action === 'edit') {
    $r = $get($pdo, $id);
    if (!$r) poll_json(['ok' => false, 'error' => 'Not found'], 404);
    $set = []; $args = [];
    $map = ['business' => ['business_name', BIZQA_NAME_MAX], 'owner' => ['owner_name', BIZQA_PERSON_MAX], 'type' => ['business_type', BIZQA_TYPE_MAX], 'address' => ['address', BIZQA_ADDR_MAX]];
    foreach ($map as $k => [$col, $max]) if (array_key_exists($k, $body)) { $set[] = "$col = ?"; $args[] = vl_clean((string)$body[$k], $max) ?: null; }
    if (isset($body['town'])) {
        $t = (string)$body['town'];
        if (!isset(BIZQA_TOWNS[$t])) poll_json(['ok' => false, 'error' => 'bad town'], 400);
        $set[] = 'town = ?'; $args[] = $t;
    }
    if (isset($body['website'])) {
        $w = trim((string)$body['website']);
        $u = $w === '' ? null : vl_safe_url($w);
        if ($w !== '' && $u === null) poll_json(['ok' => false, 'error' => 'bad website'], 400);
        $set[] = 'website = ?'; $args[] = $u;
    }
    if (isset($body['video_url'])) {
        $yt = bizqa_youtube_id((string)$body['video_url']);
        if ($yt === null) poll_json(['ok' => false, 'error' => 'not a YouTube link'], 400);
        $set[] = 'video_url = ?'; $args[] = 'https://www.youtube.com/watch?v=' . $yt;
        $set[] = "video_status = 'link'";
    }
    if (isset($body['answers']) && is_array($body['answers'])) {
        $cur = json_decode((string)($r['answers'] ?? ''), true) ?: [];
        foreach ($body['answers'] as $key => $val) {
            if (!isset(BIZQA_QUESTIONS[$key])) continue;
            $a = gtk_clean_text((string)$val, BIZQA_ANSWER_MAX);
            if ($a === '') unset($cur[$key]); else $cur[$key] = $a;
        }
        $set[] = 'answers = ?'; $args[] = json_encode($cur, JSON_UNESCAPED_UNICODE);
    }
    if (!$set) poll_json(['ok' => false, 'error' => 'nothing to change'], 400);
    $args[] = $id;
    $pdo->prepare('UPDATE bizqa_features SET ' . implode(', ', $set) . ' WHERE id = ?')->execute($args);
    poll_json(['ok' => true, 'id' => $id, 'live_count' => $refresh($pdo)]);
}
if ($action === 'delete') {
    $r = $get($pdo, $id);
    if ($r) { bizqa_media_delete($id); $pdo->prepare('DELETE FROM bizqa_features WHERE id = ?')->execute([$id]); }
    poll_json(['ok' => true, 'deleted' => $r ? 1 : 0, 'live_count' => $refresh($pdo)]);
}
if ($action === 'purge_test' || $action === 'purge_preview') {
    $col = $action === 'purge_test' ? 'is_test' : 'is_preview';
    $rows = $pdo->query("SELECT id FROM bizqa_features WHERE $col = 1")->fetchAll(PDO::FETCH_COLUMN) ?: [];
    foreach ($rows as $rid) { bizqa_media_delete((int)$rid); $pdo->prepare('DELETE FROM bizqa_features WHERE id = ?')->execute([(int)$rid]); }
    poll_json(['ok' => true, 'deleted' => count($rows), 'live_count' => $refresh($pdo)]);
}
if ($action === 'refresh') {
    poll_json(['ok' => true, 'count' => $refresh($pdo), 'feed_enabled' => !BIZQA_PREVIEW_ONLY && BIZQA_FEED_ENABLED]);
}
if ($action === 'photo_fetch') {
    $r = $get($pdo, $id);
    $f = bizqa_private_dir() . "/p$id.jpg";
    if (!$r || !in_array((string)$r['photo_status'], ['held', 'ok', 'flagged'], true) || !is_file($f)) poll_json(['ok' => false, 'error' => 'no photo on file'], 404);
    poll_json(['ok' => true, 'id' => $id, 'jpg_b64' => base64_encode((string)file_get_contents($f))]);
}
if ($action === 'photo_result') {
    $r = $get($pdo, $id);
    $v = (string)($body['verdict'] ?? '');
    $reason = mb_substr(preg_replace('/[^a-z0-9 ,;:()._-]/i', '', (string)($body['reason'] ?? '')) ?? '', 0, 100);
    if (!$r || !in_array((string)$r['photo_status'], ['held', 'ok', 'flagged'], true)) poll_json(['ok' => false, 'error' => 'no photo waiting'], 409);
    if ($v === 'ok') {
        $pdo->prepare("UPDATE bizqa_features SET photo_status = 'ok' WHERE id = ?")->execute([$id]);
    } elseif ($v === 'flag') {
        $pdo->prepare("UPDATE bizqa_features SET photo_status = 'flagged' WHERE id = ?")->execute([$id]);
        $addFlag($pdo, $id, 'photo flagged' . ($reason !== '' ? ': ' . $reason : ''));
    } else {
        poll_json(['ok' => false, 'error' => 'verdict must be ok or flag'], 400);
    }
    poll_json(['ok' => true, 'id' => $id, 'photo_status' => (string)$get($pdo, $id)['photo_status']]);
}
if ($action === 'video_fetch') {
    $r = $get($pdo, $id);
    $files = $r ? (glob(bizqa_private_dir() . "/v$id.raw.*") ?: []) : [];
    if (!$r || (string)$r['video_status'] !== 'raw' || !$files) poll_json(['ok' => false, 'error' => 'no uploaded video waiting'], 404);
    header('Content-Type: application/octet-stream');
    header('Content-Length: ' . (string)filesize($files[0]));
    header('Cache-Control: no-store');
    readfile($files[0]);
    exit;
}
if ($action === 'video_done') {
    // Paul posted the interview to the Digest YouTube channel: store its link and delete the server copy (disk is precious).
    $r = $get($pdo, $id);
    if (!$r) poll_json(['ok' => false, 'error' => 'Not found'], 404);
    $yt = bizqa_youtube_id((string)($body['url'] ?? ''));
    if ($yt === null) poll_json(['ok' => false, 'error' => 'not a YouTube link'], 400);
    foreach (glob(bizqa_private_dir() . "/v$id.raw.*") ?: [] as $raw) @unlink($raw);
    $pdo->prepare("UPDATE bizqa_features SET video_status = 'posted', video_url = ?, video_meta = NULL WHERE id = ?")->execute(['https://www.youtube.com/watch?v=' . $yt, $id]);
    poll_json(['ok' => true, 'id' => $id, 'video_status' => 'posted', 'live_count' => $refresh($pdo)]);
}
poll_json(['ok' => false, 'error' => 'Unknown action'], 400);
