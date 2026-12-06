<?php
/**
 * Token-protected review hook for Nominate a Business (/spotlight/#nominate).
 * Used by fox-valley-digest/spotlight_queue.py. Sends no email.
 * Actions: export, set_status, purge_test, and for the optional photo / video vignette:
 *   media_list (status=flagged|held|published|rejected|all, no contact details), media_fetch (streams the private file for the box check),
 *   media_put (raw body: the box's H.264 web copy or poster; POST ?action=media_put&id=ID&part=video|poster),
 *   media_result (verdict ok | flag | reject from the box check), media_approve (Paul's override), media_reject (takedown),
 *   expire (idempotent: drop a featured spotlight's pages and associated media after its month is up).
 * Statuses: new -> reviewed | queued | declined | archived.
 */
declare(strict_types=1);
@include_once __DIR__ . '/ntfy-lib.php';
require_once __DIR__ . '/spotlight-lib.php';


/** Raw-body upload from the box: the transcoded web copy (part=video) or its poster (part=poster). Token already checked. */
function spl_media_put_endpoint(): void {
    $id = (int)($_GET['id'] ?? 0);
    $part = (string)($_GET['part'] ?? '');
    if ($id <= 0 || !in_array($part, ['video', 'poster'], true)) {
        poll_json(['ok' => false, 'error' => 'id and part (video|poster) required'], 400);
    }
    try {
        $pdo = poll_db();
        spl_init_schema($pdo);
        $row = spl_media_row($pdo, $id);
    } catch (Throwable $e) {
        poll_json(['ok' => false, 'error' => 'Database unavailable'], 500);
    }
    if (!$row || $row['kind'] !== 'video' || !in_array((string)$row['status'], ['held', 'flagged'], true)) {
        poll_json(['ok' => false, 'error' => 'not a video waiting for its web copy'], 409);
    }
    $dir = spl_media_private_dir();
    $tmp = "$dir/$id.part." . bin2hex(random_bytes(4));
    $in = fopen('php://input', 'rb');
    $out = fopen($tmp, 'wb');
    if (!$in || !$out) {
        poll_json(['ok' => false, 'error' => 'cannot write'], 500);
    }
    $limit = $part === 'video' ? SPL_VIDEO_OUT_MAX_BYTES : 4 * 1024 * 1024;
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
    $okType = false;
    if ($part === 'video') {
        $okType = spl_video_sniff($tmp) === 'mp4' && spl_video_finfo_ok($tmp, 'mp4');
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
if ((string)($_GET['action'] ?? '') === 'media_put') {
    spl_media_put_endpoint();
}
$body = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($body)) {
    $body = $_POST;
}
$action = (string)($body['action'] ?? '');

try {
    $pdo = poll_db();
    spl_init_schema($pdo);
} catch (Throwable $e) {
    poll_json(['ok' => false, 'error' => 'Database unavailable'], 500);
}

if ($action === 'export') {
    $status = preg_replace('/[^a-z-]/', '', (string)($body['status'] ?? 'new')) ?: 'new';
    if ($status === 'all') {
        $st = $pdo->query("SELECT * FROM spotlight_nominations ORDER BY created_at DESC, id DESC LIMIT 2000");
        $rows = $st ? $st->fetchAll(PDO::FETCH_ASSOC) : [];
    } else {
        $st = $pdo->prepare("SELECT * FROM spotlight_nominations WHERE status = ? ORDER BY created_at ASC, id ASC LIMIT 1000");
        $st->execute([$status]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
    $items = array_map('spl_admin_row', $rows);
    if ($items) {
        $ids = implode(',', array_map(static fn($i) => (int)$i['id'], $items));
        $mst = $pdo->query("SELECT id, nomination_id, kind, status, reason FROM spotlight_media WHERE nomination_id IN ($ids) ORDER BY id");
        $byNom = [];
        foreach ($mst ? $mst->fetchAll(PDO::FETCH_ASSOC) : [] as $m) {
            $byNom[(int)$m['nomination_id']][] = ['id' => (int)$m['id'], 'kind' => (string)$m['kind'], 'status' => (string)$m['status'], 'reason' => (string)($m['reason'] ?? '')];
        }
        foreach ($items as &$it) {
            $it['media'] = $byNom[$it['id']] ?? [];
        }
        unset($it);
    }
    poll_json(['ok' => true, 'count' => count($items), 'nominations' => $items]);
}

if ($action === 'set_status') {
    $id = (int)($body['id'] ?? 0);
    $status = strtolower(trim((string)($body['status'] ?? '')));
    $note = spl_clean((string)($body['note'] ?? ''), 240);
    if ($id <= 0) {
        poll_json(['ok' => false, 'error' => 'Missing id'], 400);
    }
    if (!in_array($status, SPL_STATUSES, true)) {
        poll_json(['ok' => false, 'error' => 'Status must be one of: ' . implode(', ', SPL_STATUSES)], 400);
    }
    $st = $pdo->prepare('SELECT * FROM spotlight_nominations WHERE id = ?');
    $st->execute([$id]);
    if (!$st->fetch(PDO::FETCH_ASSOC)) {
        poll_json(['ok' => false, 'error' => 'Nomination not found'], 404);
    }
    $up = $pdo->prepare('UPDATE spotlight_nominations SET status = ?, note = ? WHERE id = ?');
    $up->execute([$status, $note !== '' ? $note : null, $id]);
    $st->execute([$id]);
    poll_json(['ok' => true, 'nomination' => spl_admin_row($st->fetch(PDO::FETCH_ASSOC))]);
}


/* ---- optional photo / short video vignette: box-side screening hooks ---- */
if (str_starts_with($action, 'media_')) {
    if ($action === 'media_list') {
        $status = preg_replace('/[^a-z]/', '', (string)($body['status'] ?? 'flagged')) ?: 'flagged';
        $sql = "SELECT m.*, n.business_name, n.town, n.nominator_name, n.is_test FROM spotlight_media m JOIN spotlight_nominations n ON n.id = m.nomination_id";
        if ($status === 'all') {
            $st = $pdo->query($sql . ' ORDER BY m.created_at DESC, m.id DESC LIMIT 500');
        } else {
            $st = $pdo->prepare($sql . ' WHERE m.status = ? ORDER BY m.created_at ASC, m.id ASC LIMIT 500');
            $st->execute([$status]);
        }
        $items = array_map('spl_media_admin_row', $st->fetchAll(PDO::FETCH_ASSOC));
        poll_json(['ok' => true, 'count' => count($items), 'items' => $items]);
    }

    $id = (int)($body['id'] ?? 0);
    $row = $id > 0 ? spl_media_row($pdo, $id) : null;
    if (!$row) {
        poll_json(['ok' => false, 'error' => 'not found', 'id' => $id], 404);
    }
    $ms = (string)$row['status'];
    $kind = (string)$row['kind'];
    $dir = spl_media_private_dir();
    $live = static fn () => spl_media_write_json($pdo);

    if ($action === 'media_fetch') {
        if ($ms === 'rejected') {
            poll_json(['ok' => false, 'error' => 'media was rejected', 'status' => $ms], 404);
        }
        $meta = spl_media_meta($row);
        $file = $kind === 'photo' ? "$dir/$id.jpg" : ((glob("$dir/$id.raw.*") ?: [null])[0]);
        if ($kind === 'video' && !empty($body['part']) && $body['part'] === 'web') {
            $file = "$dir/$id.mp4";
        }
        if (!$file || !is_file($file)) {
            poll_json(['ok' => false, 'error' => 'no file', 'status' => $ms], 404);
        }
        header('Content-Type: application/octet-stream');
        header('Content-Length: ' . filesize($file));
        header('X-Spl-Kind: ' . $kind);
        header('X-Spl-Status: ' . $ms);
        header('X-Spl-Business: ' . rawurlencode((string)$row['business_name']));
        header('Cache-Control: no-store');
        readfile($file);
        exit;
    }

    if ($action === 'media_result') {
        $verdict = (string)($body['verdict'] ?? '');
        $reason = mb_substr(trim(preg_replace('/[^\p{L}\p{N} ,:;()\/_.%\'-]/u', '', (string)($body['reason'] ?? '')) ?? ''), 0, 180);
        if (!in_array($verdict, ['ok', 'flag', 'reject'], true)) {
            poll_json(['ok' => false, 'error' => 'verdict must be ok, flag or reject'], 400);
        }
        if (!in_array($ms, ['held', 'flagged'], true)) {
            poll_json(['ok' => true, 'id' => $id, 'status' => $ms, 'note' => 'already ' . $ms]); // idempotent
        }
        $meta = spl_media_meta($row);
        foreach (['w', 'h', 'duration'] as $k) {
            if (isset($body['meta'][$k]) && is_numeric($body['meta'][$k])) {
                $meta[$k] = $k === 'duration' ? round((float)$body['meta'][$k], 1) : (int)$body['meta'][$k];
            }
        }
        $pdo->prepare('UPDATE spotlight_media SET meta = ? WHERE id = ?')->execute([json_encode($meta), $id]);
        $row['meta'] = json_encode($meta);
        if ($verdict === 'ok' && (!array_key_exists('ocr_text', $body) || !array_key_exists('transcript', $body) || !is_string($body['ocr_text']) || !is_string($body['transcript']))) {
            poll_json(['ok' => false, 'error' => 'an ok verdict must include ocr_text and transcript (nothing is published without the text check)'], 400);
        }
        if ($verdict === 'ok') {
            $heard = mb_substr((string)($body['ocr_text'] ?? ''), 0, 20000) . ' . ' . mb_substr((string)($body['transcript'] ?? ''), 0, 20000);
            $textFlags = spl_text_flags($heard, 'in the ' . ($kind === 'video' ? 'video' : 'photo'));
            // The reader's own title and caption may have been fixed by an earlier flag; re-check them too.
            $nm = $pdo->prepare('SELECT nominator_name FROM spotlight_nominations WHERE id = ?');
            $nm->execute([(int)$row['nomination_id']]);
            $textFlags = array_merge($textFlags, spl_text_flags((string)$row['business_name'] . ' . ' . (string)($row['caption'] ?? '') . ' . ' . (string)$nm->fetchColumn(), 'in the title or caption'));
            if ($textFlags) {
                $verdict = 'flag';
                $reason = implode('; ', array_unique($textFlags));
            }
        }
        if ($verdict === 'ok') {
            $new = spl_media_publish($pdo, $id) ? 'published' : 'held';
            if ($new === 'held') {
                $reason = 'web copy not ready';
            }
        } elseif ($verdict === 'flag') {
            spl_media_unpublish_files($id);
            $pdo->prepare("UPDATE spotlight_media SET status = 'flagged', reason = ? WHERE id = ?")->execute([$reason !== '' ? $reason : 'needs review', $id]);
            $new = 'flagged';
        } else {
            spl_media_delete_files($id);
            $pdo->prepare("UPDATE spotlight_media SET status = 'rejected', reason = ? WHERE id = ?")->execute([$reason !== '' ? $reason : 'rejected', $id]);
            $new = 'rejected';
        }
        if ($new === 'flagged' || $new === 'rejected') { if (function_exists('ntfy_submission')) { ntfy_submission('Spotlight ' . ($kind === 'video' ? 'video' : 'photo'), $new, ['force_status' => $new === 'flagged' ? 'held' : 'rejected', 'url' => '/spotlight/']); } }
        poll_json(['ok' => true, 'id' => $id, 'status' => $new, 'reason' => $reason, 'live' => $live()]);
    }

    if ($action === 'media_approve') {
        if (!in_array($ms, ['held', 'flagged', 'published'], true)) {
            poll_json(['ok' => false, 'error' => 'media is ' . $ms], 409);
        }
        if (!spl_media_publish($pdo, $id)) {
            poll_json(['ok' => false, 'error' => 'web copy is not ready (the box has not transcoded this video yet)'], 409);
        }
        poll_json(['ok' => true, 'id' => $id, 'status' => 'published', 'live' => $live()]);
    }

    if ($action === 'media_reject') {
        $reason = mb_substr(trim(preg_replace('/[^\p{L}\p{N} ,:;()\/_.-]/u', '', (string)($body['reason'] ?? 'rejected')) ?? ''), 0, 120);
        $n = spl_media_delete_files($id);
        $pdo->prepare("UPDATE spotlight_media SET status = 'rejected', reason = ? WHERE id = ?")->execute(['rejected: ' . ($reason !== '' ? $reason : 'other'), $id]);
        poll_json(['ok' => true, 'id' => $id, 'files_removed' => $n, 'live' => $live()]);
    }
    poll_json(['ok' => false, 'error' => 'Unknown action'], 400);
}

if ($action === 'expire') {
    $dry = !empty($body['dry']);
    $spotlights = $body['spotlights'] ?? [];
    if (!is_array($spotlights)) {
        poll_json(['ok' => false, 'error' => 'spotlights must be a list'], 400);
    }
    try {
        $pdo = poll_db();
        spl_init_schema($pdo);
    } catch (Throwable $e) {
        poll_json(['ok' => false, 'error' => 'Database unavailable'], 500);
    }
    $allMedia = $pdo->query("SELECT m.id, m.kind, m.status, n.business_name, n.town
        FROM spotlight_media m JOIN spotlight_nominations n ON n.id = m.nomination_id")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $items = [];
    $changed = false;
    foreach ($spotlights as $sp) {
        if (!is_array($sp)) {
            continue;
        }
        $sid = strtolower(trim((string)($sp['id'] ?? '')));
        if (!preg_match('/^[a-z0-9-]+$/', $sid) || $sid === 'index') {
            continue;
        }
        $name = (string)($sp['name'] ?? '');
        $townLabel = (string)($sp['town'] ?? '');
        $keys = array_values(array_unique(array_filter([spl_name_key($name), spl_name_key(str_replace('-', '', $sid))])));
        $townSlug = '';
        foreach (SPL_TOWNS as $slug => $label) {
            if (strcasecmp($label, $townLabel) === 0 || $slug === strtolower($townLabel)) {
                $townSlug = $slug;
                break;
            }
        }
        $mediaIds = [];
        $files = [];
        foreach ($allMedia as $r) {
            $k = spl_name_key((string)$r['business_name']);
            if ($k === '' || !in_array($k, $keys, true)) {
                continue;
            }
            if ($townSlug !== '' && (string)$r['town'] !== $townSlug) {
                continue;
            }
            $mid = (int)$r['id'];
            $mediaIds[] = $mid;
            $files = array_merge($files, spl_expire_media_file_names($mid));
            if (!$dry) {
                spl_media_delete_files($mid);
                $pdo->prepare("UPDATE spotlight_media SET status = 'expired', reason = ? WHERE id = ? AND status <> 'expired'")
                    ->execute(['expired with spotlight ' . $sid, $mid]);
                $changed = true;
            }
        }
        $pageFiles = spl_expire_list_existing(spl_expire_page_paths($sid));
        $files = array_values(array_unique(array_merge($files, $pageFiles)));
        if (!$dry) {
            $base = rtrim(connect_site_base(), '/');
            $kept = [];
            foreach ($pageFiles as $rel) {
                $full = $base . '/' . $rel;
                if (is_file($full) && @unlink($full)) {
                    $kept[] = $rel;
                    $dir = dirname($full);
                    if (basename($dir) === $sid && is_dir($dir)) {
                        @rmdir($dir); // remove empty permalink folder only
                    }
                }
            }
            // on apply, report what this run actually removed plus media names already collected
            $files = array_values(array_unique(array_merge(
                array_filter($files, static fn($f) => str_starts_with($f, 'images/spotlight-media/') || str_starts_with($f, 'fvdd-spotlight-media/')),
                $kept
            )));
        }
        $items[] = [
            'id' => $sid,
            'media_ids' => $mediaIds,
            'files' => $files,
        ];
    }
    $live = 0;
    if (!$dry && $changed) {
        $live = spl_media_write_json($pdo);
    }
    poll_json(['ok' => true, 'dry' => $dry, 'items' => $items, 'live' => $live]);
}

if ($action === 'purge_test') {
    $st = $pdo->query("SELECT id FROM spotlight_nominations WHERE is_test = 1
        OR LOWER(LTRIM(business_name)) = 'test'
        OR LOWER(LTRIM(business_name)) LIKE 'test:%'
        OR LOWER(LTRIM(business_name)) LIKE 'test :%'
        OR LOWER(LTRIM(business_name)) LIKE '[test]%'
        OR LOWER(LTRIM(why)) LIKE 'test:%'
        OR LOWER(LTRIM(why)) LIKE '[test]%'");
    $ids = array_map(static fn($r) => (int)$r['id'], $st ? $st->fetchAll(PDO::FETCH_ASSOC) : []);
    $deleted = 0;
    $mediaDeleted = 0;
    if ($ids) {
        $list = implode(',', $ids);
        $mst = $pdo->query("SELECT id FROM spotlight_media WHERE nomination_id IN ($list)");
        foreach ($mst ? $mst->fetchAll(PDO::FETCH_COLUMN) : [] as $mid) {
            spl_media_delete_files((int)$mid);
            $mediaDeleted++;
        }
        $pdo->exec("DELETE FROM spotlight_media WHERE nomination_id IN ($list)");
        $deleted = (int)$pdo->exec('DELETE FROM spotlight_nominations WHERE id IN (' . $list . ')');
    }
    poll_json(['ok' => true, 'deleted' => $deleted, 'ids' => $ids, 'media_deleted' => $mediaDeleted, 'live' => spl_media_write_json($pdo)]);
}

poll_json(['ok' => false, 'error' => 'Unknown action'], 400);

