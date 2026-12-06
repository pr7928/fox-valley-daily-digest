<?php
/**
 * Token-protected queue hook for "Get to Know Your Neighbors". Used by fox-valley-digest/neighbor_profiles.py. Sends no email.
 * Actions: export (status held|awaiting_consent|published|rejected|declined|expired|all), get, published, set_status
 * (published|held|rejected, note, drop_media, force), edit, feature, unfeature, delete, purge_test, purge_expired, refresh,
 * photo_fetch + photo_result (box nudity check), video_fetch + ?action=video_put + video_result (box 30 s / nudity / language check).
 * Nothing is public until `set_status published` (Paul's approval relayed by the routine).
 */
declare(strict_types=1);
require_once __DIR__ . '/profiles-lib.php';

function gtka_put_endpoint(): void {
    $id = (int)($_GET['id'] ?? 0);
    $part = (string)($_GET['part'] ?? '');
    if ($id < 1 || !in_array($part, ['video', 'poster'], true)) poll_json(['ok' => false, 'error' => 'bad request'], 400);
    try {
        $pdo = poll_db();
        gtk_init_schema($pdo);
        $st = $pdo->prepare('SELECT video_status FROM neighbor_profiles WHERE id = ?');
        $st->execute([$id]);
        $vs = $st->fetchColumn();
    } catch (Throwable $e) {
        poll_json(['ok' => false, 'error' => 'Database unavailable'], 500);
    }
    if ($vs === false || !in_array((string)$vs, ['raw', 'flagged'], true)) poll_json(['ok' => false, 'error' => 'not a video waiting for its web copy'], 409);
    $dir = gtk_private_dir();
    $tmp = "$dir/v$id.part." . bin2hex(random_bytes(4));
    $in = fopen('php://input', 'rb');
    $out = fopen($tmp, 'wb');
    if (!$in || !$out) poll_json(['ok' => false, 'error' => 'cannot write'], 500);
    $limit = $part === 'video' ? NBV_OUT_MAX_BYTES : 2 * 1024 * 1024;
    $n = 0;
    while (!feof($in)) {
        $chunk = fread($in, 1048576);
        if ($chunk === false || $chunk === '') break;
        $n += strlen($chunk);
        if ($n > $limit) { fclose($in); fclose($out); @unlink($tmp); poll_json(['ok' => false, 'error' => 'too large'], 413); }
        fwrite($out, $chunk);
    }
    fclose($in);
    fclose($out);
    if ($part === 'video') {
        $okType = nbv_sniff($tmp) === 'mp4' && nbv_finfo_ok($tmp, 'mp4');
        if ($okType) {
            try { nbv_validate($tmp, $n); } catch (Throwable $e) { $okType = false; }
        }
    } else {
        $okType = photo_sniff_type($tmp) === 'jpeg' && @getimagesize($tmp) !== false;
    }
    if (!$okType || $n < 1024) { @unlink($tmp); poll_json(['ok' => false, 'error' => 'not an acceptable ' . $part . ' file'], 415); }
    $dest = $part === 'video' ? "$dir/v$id.mp4" : "$dir/v$id.poster.jpg";
    if (!@rename($tmp, $dest)) { @unlink($tmp); poll_json(['ok' => false, 'error' => 'cannot store'], 500); }
    @chmod($dest, 0640);
    poll_json(['ok' => true, 'id' => $id, 'part' => $part, 'bytes' => $n]);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') poll_json(['ok' => false, 'error' => 'POST required'], 405);
$token = (string)(poll_config()['pipeline_token'] ?? '');
if ($token === '' || !hash_equals($token, (string)($_SERVER['HTTP_X_PIPELINE_TOKEN'] ?? ''))) {
    poll_json(['ok' => false, 'error' => 'Unauthorized'], 403);
}
if ((string)($_GET['action'] ?? '') === 'video_put') gtka_put_endpoint();
$body = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($body)) $body = $_POST;
$action = (string)($body['action'] ?? '');
try {
    $pdo = poll_db();
    gtk_init_schema($pdo);
} catch (Throwable $e) {
    poll_json(['ok' => false, 'error' => 'Database unavailable'], 500);
}
$id = (int)($body['id'] ?? 0);
$get = static function (PDO $pdo, int $id): ?array {
    $st = $pdo->prepare('SELECT * FROM neighbor_profiles WHERE id = ?');
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
};
$refresh = static function (PDO $pdo): int {
    try { return gtk_write_json($pdo); } catch (Throwable $e) { error_log('profiles json: ' . $e->getMessage()); return -1; }
};
$addFlag = static function (PDO $pdo, int $id, string $flag): void {
    $r = $pdo->prepare('SELECT flags FROM neighbor_profiles WHERE id = ?');
    $r->execute([$id]);
    $cur = (string)$r->fetchColumn();
    if ($cur !== '' && str_contains($cur, $flag)) return;
    $pdo->prepare('UPDATE neighbor_profiles SET flags = ? WHERE id = ?')->execute([mb_substr(($cur !== '' ? $cur . '; ' : '') . $flag, 0, 400), $id]);
};

gtk_expire_stale($pdo);

if ($action === 'export') {
    $status = preg_replace('/[^a-z_]/', '', (string)($body['status'] ?? 'held')) ?: 'held';
    if ($status === 'all') {
        $st = $pdo->query('SELECT * FROM neighbor_profiles ORDER BY id DESC LIMIT 2000');
        $rows = $st ? $st->fetchAll(PDO::FETCH_ASSOC) : [];
    } else {
        $st = $pdo->prepare('SELECT * FROM neighbor_profiles WHERE status = ? ORDER BY id ASC LIMIT 1000');
        $st->execute([$status]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
    $items = array_map('gtk_admin_row', $rows);
    poll_json(['ok' => true, 'count' => count($items), 'posts' => $items]);
}
if ($action === 'get') {
    $r = $get($pdo, $id);
    if (!$r) poll_json(['ok' => false, 'error' => 'Not found'], 404);
    poll_json(['ok' => true, 'post' => gtk_admin_row($r)]);
}
if ($action === 'published') {
    $feat = gtk_current_feature($pdo);
    poll_json(['ok' => true, 'items' => array_map('gtk_public_row', gtk_live_rows($pdo)),
        'featured_id' => $feat['id'] ?? null, 'featured_at' => $feat['featured_at'] ?? null, 'featured_until' => $feat['until'] ?? null]);
}
if ($action === 'set_status') {
    $status = (string)($body['status'] ?? '');
    if (!in_array($status, ['published', 'held', 'rejected'], true)) poll_json(['ok' => false, 'error' => 'Bad status'], 400);
    $r = $get($pdo, $id);
    if (!$r) poll_json(['ok' => false, 'error' => 'Not found'], 404);
    $cur = (string)$r['status'];
    $note = vl_clean((string)($body['note'] ?? ''), 240) ?: null;
    $drop = !empty($body['drop_media']);
    $force = !empty($body['force']);
    if ($status === 'published') {
        if (!in_array($cur, ['held', 'published'], true)) {
            poll_json(['ok' => false, 'error' => "a profile that is '$cur' cannot be approved (only finished profiles that are held)"], 409);
        }
        if (trim((string)$r['headline']) === '' || trim((string)$r['story']) === '' || trim((string)$r['display_name']) === '') {
            poll_json(['ok' => false, 'error' => 'profile is not finished'], 409);
        }
        if ($drop) {
            gtk_media_delete($id);
            $pdo->prepare("UPDATE neighbor_profiles SET photo_status = 'none', photo_meta = NULL, video_status = 'none', video_meta = NULL WHERE id = ?")->execute([$id]);
            $r = $get($pdo, $id);
        }
        $ps = (string)$r['photo_status'];
        $vs = (string)$r['video_status'];
        if ($ps === 'flagged' && !$force) poll_json(['ok' => false, 'error' => 'the photo was flagged; approve with --drop-media (or --force after you have looked at it)'], 409);
        if ($vs === 'flagged' && !$force) poll_json(['ok' => false, 'error' => 'the video was flagged; approve with --drop-media (or --force after you have looked at it)'], 409);
        if ($vs === 'raw') poll_json(['ok' => false, 'error' => 'the video has not been checked yet; run process-media first (or --drop-media)'], 409);
        if ($ps === 'flagged' && $force) $r['photo_status'] = 'held';
        if ($vs === 'flagged' && $force) $r['video_status'] = 'ready';
        $alt = 'Photo shared by ' . (string)$r['display_name'] . ' for Get to Know Your Neighbors';
        $pub = gtk_publish_media($id, $r, (string)$r['display_name']);
        $pdo->prepare("UPDATE neighbor_profiles SET status = 'published', published_at = NOW(), hold_reason = NULL, verify_note = COALESCE(?, verify_note),
            photo_status = ?, photo_meta = ?, video_status = ?, video_meta = ? WHERE id = ?")
            ->execute([$note, $pub['photo'] ? 'published' : ($ps === 'flagged' || $ps === 'held' || $ps === 'ok' ? 'rejected' : $ps),
                $pub['photo'] ? json_encode($pub['photo'], JSON_UNESCAPED_SLASHES) : $r['photo_meta'],
                $pub['video'] ? 'published' : ($vs === 'ready' || $vs === 'flagged' ? 'rejected' : $vs),
                $pub['video'] ? json_encode($pub['video'], JSON_UNESCAPED_SLASHES) : $r['video_meta'], $id]);
    } else {
        if (!in_array($cur, ['held', 'published', 'rejected'], true)) {
            poll_json(['ok' => false, 'error' => "a profile that is '$cur' cannot be changed here"], 409);
        }
        if ($cur === 'published') {
            gtk_unpublish_media($id);
            $pdo->prepare("UPDATE neighbor_profiles SET photo_status = IF(photo_status = 'published', 'held', photo_status), video_status = IF(video_status = 'published', 'ready', video_status), featured = 0 WHERE id = ?")->execute([$id]);
        }
        if ($status === 'rejected') {
            gtk_media_delete($id);
            $pdo->prepare("UPDATE neighbor_profiles SET photo_status = IF(photo_status = 'none', 'none', 'rejected'), video_status = IF(video_status = 'none', 'none', 'rejected'), featured = 0 WHERE id = ?")->execute([$id]);
        }
        $pdo->prepare('UPDATE neighbor_profiles SET status = ?, published_at = NULL, hold_reason = ? WHERE id = ?')->execute([$status, $note, $id]);
    }
    $refresh($pdo);
    poll_json(['ok' => true, 'post' => gtk_admin_row($get($pdo, $id))]);
}
if ($action === 'edit') {
    $r = $get($pdo, $id);
    if (!$r) poll_json(['ok' => false, 'error' => 'Not found'], 404);
    if (!in_array((string)$r['status'], ['held', 'published'], true)) poll_json(['ok' => false, 'error' => 'only held or published profiles can be edited'], 409);
    $set = [];
    $args = [];
    $first = array_key_exists('first_name', $body) ? vl_clean((string)$body['first_name'], GTK_NAME_MAX) : (string)$r['first_name'];
    $last = array_key_exists('last_name', $body) ? vl_clean((string)$body['last_name'], GTK_NAME_MAX) : (string)$r['last_name'];
    $initial = array_key_exists('show_initial', $body) ? (int)!empty($body['show_initial']) : (int)$r['show_initial'];
    $map = ['headline' => [GTK_HEADLINE_MAX, false], 'story' => [GTK_STORY_MAX, true], 'years_here' => [GTK_YEARS_MAX, false],
        'fav_spot' => [GTK_SPOT_MAX, false], 'advice' => [GTK_ADVICE_MAX, true], 'town' => [16, false]];
    foreach ($map as $k => [$max, $multi]) {
        if (!array_key_exists($k, $body)) continue;
        $val = $multi ? gtk_clean_text((string)$body[$k], $max) : vl_clean((string)$body[$k], $max);
        if ($k === 'town' && !isset(GTK_TOWNS[$val])) poll_json(['ok' => false, 'error' => 'Bad town'], 400);
        if (in_array($k, ['headline', 'story'], true) && $val === '') poll_json(['ok' => false, 'error' => "$k cannot be empty"], 400);
        $set[] = "$k = ?";
        $args[] = $val !== '' ? $val : null;
    }
    $set[] = 'first_name = ?'; $args[] = $first;
    $set[] = 'last_name = ?'; $args[] = $last;
    $set[] = 'show_initial = ?'; $args[] = $initial;
    $set[] = 'display_name = ?'; $args[] = gtk_display_name($first, $last, $initial === 1);
    $args[] = $id;
    $pdo->prepare('UPDATE neighbor_profiles SET ' . implode(', ', $set) . ' WHERE id = ?')->execute($args);
    $refresh($pdo);
    poll_json(['ok' => true, 'post' => gtk_admin_row($get($pdo, $id))]);
}
if ($action === 'feature' || $action === 'unfeature') {
    $r = $get($pdo, $id);
    if (!$r) poll_json(['ok' => false, 'error' => 'Not found'], 404);
    if ($action === 'feature') {
        if ((string)$r['status'] !== 'published') poll_json(['ok' => false, 'error' => 'only a published profile can be Neighbor of the Week; approve it first'], 409);
        $pdo->exec('UPDATE neighbor_profiles SET featured = 0');
        $pdo->prepare('UPDATE neighbor_profiles SET featured = 1, featured_at = NOW() WHERE id = ?')->execute([$id]);
    } else {
        $pdo->prepare('UPDATE neighbor_profiles SET featured = 0 WHERE id = ?')->execute([$id]);
    }
    $refresh($pdo);
    poll_json(['ok' => true, 'post' => gtk_admin_row($get($pdo, $id)), 'feature' => gtk_current_feature($pdo)]);
}
if ($action === 'delete') {
    gtk_media_delete($id);
    $st = $pdo->prepare('DELETE FROM neighbor_profiles WHERE id = ?');
    $st->execute([$id]);
    $refresh($pdo);
    poll_json(['ok' => true, 'deleted' => $st->rowCount()]);
}
if ($action === 'purge_test') {
    $ids = $pdo->query('SELECT id FROM neighbor_profiles WHERE is_test = 1')->fetchAll(PDO::FETCH_COLUMN) ?: [];
    foreach ($ids as $tid) gtk_media_delete((int)$tid);
    $n = (int)$pdo->exec('DELETE FROM neighbor_profiles WHERE is_test = 1');
    $pdo->exec("DELETE o FROM neighbor_profile_optout o WHERE o.email_hash IN (SELECT email_hash FROM (SELECT email_hash FROM neighbor_profiles WHERE is_test = 1) t)");
    $refresh($pdo);
    poll_json(['ok' => true, 'deleted' => $n]);
}
if ($action === 'purge_optout_test') {
    $email = nl_email_clean((string)($body['email'] ?? ''));
    if ($email === null || !nl_is_test_email($email)) poll_json(['ok' => false, 'error' => 'only reserved test addresses'], 400);
    $st = $pdo->prepare('DELETE FROM neighbor_profile_optout WHERE email_hash = ?');
    $st->execute([gtk_email_hash($email)]);
    poll_json(['ok' => true, 'deleted' => $st->rowCount()]);
}
if ($action === 'purge_expired') {
    poll_json(['ok' => true, 'expired' => gtk_expire_stale($pdo)]);
}
if ($action === 'refresh') {
    try { poll_json(['ok' => true, 'count' => gtk_write_json($pdo)]); } catch (Throwable $e) { poll_json(['ok' => false, 'error' => 'write failed'], 500); }
}
if ($action === 'photo_fetch') {
    $r = $get($pdo, $id);
    $f = gtk_private_dir() . "/p$id.jpg";
    if (!$r || !in_array((string)$r['photo_status'], ['held', 'ok', 'flagged'], true) || !is_file($f)) poll_json(['ok' => false, 'error' => 'no photo on file'], 404);
    poll_json(['ok' => true, 'id' => $id, 'jpg_b64' => base64_encode((string)file_get_contents($f))]);
}
if ($action === 'photo_result') {
    $r = $get($pdo, $id);
    $v = (string)($body['verdict'] ?? '');
    $reason = mb_substr(preg_replace('/[^a-z0-9 ,;:()._-]/i', '', (string)($body['reason'] ?? '')) ?? '', 0, 100);
    if (!$r || !in_array((string)$r['photo_status'], ['held', 'ok', 'flagged'], true)) poll_json(['ok' => false, 'error' => 'no photo waiting'], 409);
    if ($v === 'ok') {
        $pdo->prepare("UPDATE neighbor_profiles SET photo_status = 'ok' WHERE id = ?")->execute([$id]);
    } elseif ($v === 'flag') {
        $pdo->prepare("UPDATE neighbor_profiles SET photo_status = 'flagged' WHERE id = ?")->execute([$id]);
        $addFlag($pdo, $id, 'photo flagged' . ($reason !== '' ? ': ' . $reason : ''));
    } elseif ($v === 'reject') {
        gtk_media_delete($id, true, false);
        $pdo->prepare("UPDATE neighbor_profiles SET photo_status = 'rejected', photo_meta = NULL WHERE id = ?")->execute([$id]);
        $addFlag($pdo, $id, 'photo rejected' . ($reason !== '' ? ': ' . $reason : ''));
    } else {
        poll_json(['ok' => false, 'error' => 'verdict must be ok, flag or reject'], 400);
    }
    poll_json(['ok' => true, 'id' => $id, 'photo_status' => (string)$get($pdo, $id)['photo_status']]);
}
if ($action === 'video_fetch') {
    $r = $get($pdo, $id);
    if (!$r || !in_array((string)$r['video_status'], ['raw', 'ready', 'flagged'], true)) poll_json(['ok' => false, 'error' => 'no video on file'], 404);
    $dir = gtk_private_dir();
    $part = (string)($body['part'] ?? '');
    $file = $part === 'web' ? "$dir/v$id.mp4" : ($part === 'poster' ? "$dir/v$id.poster.jpg" : ((glob("$dir/v$id.raw.*") ?: [null])[0]));
    if (!$file || !is_file($file)) poll_json(['ok' => false, 'error' => 'no file'], 404);
    header('Content-Type: application/octet-stream');
    header('Content-Length: ' . filesize($file));
    header('Cache-Control: no-store');
    readfile($file);
    exit;
}
if ($action === 'video_result') {
    $r = $get($pdo, $id);
    $v = (string)($body['verdict'] ?? '');
    if (!$r) poll_json(['ok' => false, 'error' => 'not found'], 404);
    if (!in_array((string)$r['video_status'], ['raw', 'flagged'], true)) poll_json(['ok' => false, 'error' => 'no video waiting', 'video_status' => (string)$r['video_status']], 409);
    $reason = mb_substr(preg_replace('/[^a-z0-9 ,;:()._-]/i', '', (string)($body['reason'] ?? '')) ?? '', 0, 120);
    $meta = json_decode((string)($r['video_meta'] ?? ''), true) ?: [];
    foreach (['out_w', 'out_h', 'out_seconds', 'measured_seconds', 'out_bytes'] as $k) {
        if (isset($body[$k]) && is_numeric($body[$k])) $meta[$k] = (float)$body[$k];
    }
    $text = trim((string)($body['ocr'] ?? '') . ' ' . (string)($body['transcript'] ?? ''));
    $vnote = mb_substr(preg_replace('/[^a-z0-9 ,;:()._-]/i', '', (string)($body['note'] ?? '')) ?? '', 0, 120);
    if ($vnote !== '') $addFlag($pdo, $id, 'video: ' . $vnote . ' (watch it)');
    if ($v === 'ok') {
        $measured = (float)($meta['measured_seconds'] ?? 0);
        if ($measured <= 0) { $v = 'flag'; $reason = 'no measured length from the box'; }
        elseif ($measured > NBV_MAX_SECONDS + NBV_TOLERANCE_SECONDS) { $v = 'reject'; $reason = 'longer than 30 seconds'; }
        elseif ($text !== '' && gtk_flags([$text])) { $v = 'flag'; $reason = 'language in the video: ' . implode(', ', gtk_flags([$text])); }
        elseif (!is_file(gtk_private_dir() . "/v$id.mp4") || !is_file(gtk_private_dir() . "/v$id.poster.jpg")) { $v = 'flag'; $reason = 'web copy missing'; }
    }
    if ($v === 'reject') {
        $n = gtk_media_delete($id, false, true);
        $pdo->prepare("UPDATE neighbor_profiles SET video_meta = NULL, video_status = 'rejected' WHERE id = ?")->execute([$id]);
        $addFlag($pdo, $id, 'video rejected' . ($reason !== '' ? ': ' . $reason : ''));
        poll_json(['ok' => true, 'id' => $id, 'video_status' => 'rejected', 'files_removed' => $n]);
    }
    if ($v === 'flag') {
        foreach (glob(gtk_private_dir() . "/v$id.raw.*") ?: [] as $raw) @unlink($raw);
        $pdo->prepare("UPDATE neighbor_profiles SET video_meta = ?, video_status = 'flagged' WHERE id = ?")->execute([json_encode($meta), $id]);
        $addFlag($pdo, $id, 'video flagged' . ($reason !== '' ? ': ' . $reason : ''));
        poll_json(['ok' => true, 'id' => $id, 'video_status' => 'flagged', 'reason' => $reason]);
    }
    if ($v !== 'ok') poll_json(['ok' => false, 'error' => 'verdict must be ok, flag or reject'], 400);
    foreach (glob(gtk_private_dir() . "/v$id.raw.*") ?: [] as $raw) @unlink($raw);   // the original is not kept
    $pdo->prepare("UPDATE neighbor_profiles SET video_meta = ?, video_status = 'ready' WHERE id = ?")->execute([json_encode($meta), $id]);
    poll_json(['ok' => true, 'id' => $id, 'video_status' => 'ready', 'seconds' => $meta['out_seconds'] ?? null]);
}
poll_json(['ok' => false, 'error' => 'Unknown action'], 400);
