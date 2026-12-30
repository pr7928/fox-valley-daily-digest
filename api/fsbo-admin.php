<?php
/**
 * Token-protected moderation + media hook for For Sale By Owner.
 * Used by fox-valley-digest/fsbo_queue.py (and its 15-minute backstop). Sends no email.
 * Actions: export, show, pending_media, media_fetch, media_put, media_result, media_reject,
 *          set_status, sweep, published, help_list, help_set, purge_test.
 * Fail closed: a listing only goes live from media_result verdict "ok" for EVERY photo and video,
 * or from Paul's explicit set_status published.
 */
declare(strict_types=1);
@include_once __DIR__ . '/ntfy-lib.php';
require __DIR__ . '/fsbo-lib.php';

$cfg = poll_config();
$token = (string)($cfg['pipeline_token'] ?? '');
$given = (string)($_SERVER['HTTP_X_PIPELINE_TOKEN'] ?? '');
if ($token === '' || !hash_equals($token, $given)) {
    poll_json(['ok' => false, 'error' => 'Unauthorized'], 403);
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    poll_json(['ok' => false, 'error' => 'POST required'], 405);
}
@set_time_limit(60);  // stability Dec 29, 2026 (was 600)

$raw = file_get_contents('php://input') ?: '';
$body = null;
$ctype = (string)($_SERVER['CONTENT_TYPE'] ?? '');
if (str_contains($ctype, 'json')) {
    $body = json_decode($raw, true);
}
if (!is_array($body)) {
    $body = $_POST;
}
$action = (string)($body['action'] ?? $_GET['action'] ?? '');

try {
    $pdo = fsbo_db();
} catch (Throwable $e) {
    poll_json(['ok' => false, 'error' => 'Database unavailable'], 500);
}

function fsbo_media_admin(array $m): array {
    return [
        'id' => (int)$m['id'], 'kind' => (string)$m['kind'], 'n' => (int)$m['sort_n'], 'status' => (string)$m['status'],
        'reason' => (string)($m['flag_reason'] ?? ''), 'type' => (string)$m['src_type'], 'bytes' => (int)$m['bytes'],
        'w' => (int)$m['width'], 'h' => (int)$m['height'], 'seconds' => $m['duration'] !== null ? (float)$m['duration'] : null,
        'web_ready' => (bool)$m['web_ready'],
    ];
}

function fsbo_listing_admin(PDO $pdo, array $l, bool $detail = false): array {
    $media = array_map('fsbo_media_admin', fsbo_media_rows($pdo, (int)$l['id']));
    $mc = $pdo->prepare('SELECT COUNT(*) FROM fsbo_messages WHERE listing_id = ?');
    $mc->execute([(int)$l['id']]);
    $out = [
        'id' => (int)$l['id'], 'ref' => (string)$l['ref'], 'status' => (string)$l['status'],
        'hold_reason' => (string)($l['hold_reason'] ?? ''), 'text_clean' => (bool)$l['text_clean'],
        'is_test' => (bool)$l['is_test'], 'city' => (string)$l['city'], 'headline' => (string)$l['headline'],
        'address' => (string)$l['address'], 'price' => (int)$l['price'], 'type' => (string)$l['property_type'],
        'beds' => $l['beds'], 'baths' => $l['baths'], 'sqft' => $l['sqft'],
        'created_at' => (string)$l['created_at'], 'submitted_at' => (string)($l['submitted_at'] ?? ''),
        'published_at' => (string)($l['published_at'] ?? ''), 'expires_at' => (string)$l['expires_at'],
        'contact_mode' => (string)$l['contact_mode'], 'messages' => (int)$mc->fetchColumn(),
        'reports' => (int)$l['report_count'], 'media' => $media,
        'url' => 'https://foxvalleydailydigest.com' . fsbo_listing_url($l),
    ];
    if ($detail) {
        $out['description'] = (string)$l['description'];
        $out['lot_size'] = (string)($l['lot_size'] ?? '');
        $out['seller_name'] = (string)$l['seller_name'];
        $out['manage_url'] = fsbo_manage_url($l);
        $out['seller_has_email'] = $l['seller_email'] !== '';
    }
    return $out;
}

if ($action === 'export') {
    $status = preg_replace('/[^a-z]/', '', (string)($body['status'] ?? 'queue')) ?: 'queue';
    $incTest = !empty($body['include_test']);
    $days = max(1, min(365, (int)($body['days'] ?? 30)));
    $where = $incTest ? '' : ' AND is_test = 0';
    if ($status === 'queue') {
        $stmt = $pdo->prepare("SELECT * FROM fsbo_listings WHERE status IN ('held','screening') $where ORDER BY created_at ASC LIMIT 300");
        $stmt->execute();
    } elseif ($status === 'recent') {
        $stmt = $pdo->prepare("SELECT * FROM fsbo_listings WHERE status <> 'draft' AND created_at >= (NOW() - INTERVAL ? DAY) $where ORDER BY created_at DESC LIMIT 300");
        $stmt->execute([$days]);
    } elseif ($status === 'all') {
        $stmt = $pdo->query("SELECT * FROM fsbo_listings WHERE 1=1 $where ORDER BY created_at DESC LIMIT 1000");
    } else {
        $stmt = $pdo->prepare("SELECT * FROM fsbo_listings WHERE status = ? $where ORDER BY created_at DESC LIMIT 500");
        $stmt->execute([$status]);
    }
    $items = array_map(fn($l) => fsbo_listing_admin($pdo, $l), $stmt->fetchAll());
    poll_json(['ok' => true, 'count' => count($items), 'items' => $items]);
}

if ($action === 'show') {
    $l = fsbo_listing_by_id($pdo, (int)($body['id'] ?? 0));
    if (!$l) {
        poll_json(['ok' => false, 'error' => 'Unknown listing'], 404);
    }
    poll_json(['ok' => true, 'item' => fsbo_listing_admin($pdo, $l, true)]);
}

if ($action === 'pending_media') {
    $incTest = !empty($body['include_test']);
    $sql = "SELECT m.*, l.status AS lstatus, l.is_test AS ltest FROM fsbo_media m JOIN fsbo_listings l ON l.id = m.listing_id
            WHERE m.status = 'new' AND l.status IN ('screening','held')" . ($incTest ? '' : ' AND l.is_test = 0') . ' ORDER BY m.id ASC LIMIT 400';
    $items = [];
    foreach ($pdo->query($sql)->fetchAll() as $m) {
        $items[] = fsbo_media_admin($m) + ['listing_id' => (int)$m['listing_id'], 'listing_status' => (string)$m['lstatus'], 'test' => (bool)$m['ltest']];
    }
    poll_json(['ok' => true, 'count' => count($items), 'items' => $items]);
}

function fsbo_need_media(PDO $pdo, array $body): array {
    $st = $pdo->prepare('SELECT * FROM fsbo_media WHERE id = ?');
    $st->execute([(int)($body['id'] ?? $_GET['id'] ?? 0)]);
    $m = $st->fetch();
    if (!$m) {
        poll_json(['ok' => false, 'error' => 'Unknown media'], 404);
    }
    return $m;
}

if ($action === 'media_fetch') {
    $m = fsbo_need_media($pdo, $body);
    $p = fsbo_media_paths((int)$m['listing_id'], (int)$m['id']);
    $part = (string)($body['part'] ?? ($m['kind'] === 'photo' ? 'jpg' : 'src'));
    $allowed = $m['kind'] === 'photo' ? ['jpg', 'webp', 'thumb'] : ['src', 'mp4', 'poster'];
    if (!in_array($part, $allowed, true) || !is_file($p[$part])) {
        poll_json(['ok' => false, 'error' => 'File missing'], 404);
    }
    header('Content-Type: application/octet-stream');
    header('Content-Length: ' . filesize($p[$part]));
    header('X-Fsbo-Kind: ' . $m['kind']);
    header('X-Fsbo-Type: ' . $m['src_type']);
    header('Cache-Control: no-store');
    readfile($p[$part]);
    exit;
}

if ($action === 'media_put') {
    $m = fsbo_need_media($pdo, $_GET + $body);
    if ($m['kind'] !== 'video') {
        poll_json(['ok' => false, 'error' => 'Only videos take uploads'], 400);
    }
    $part = (string)($_GET['part'] ?? '');
    if (!in_array($part, ['mp4', 'poster'], true)) {
        poll_json(['ok' => false, 'error' => 'Bad part'], 400);
    }
    if ($raw === '' || strlen($raw) > 120 * 1048576) {
        poll_json(['ok' => false, 'error' => 'Bad size'], 400);
    }
    $p = fsbo_media_paths((int)$m['listing_id'], (int)$m['id']);
    if ($part === 'mp4' && substr($raw, 4, 4) !== 'ftyp') {
        poll_json(['ok' => false, 'error' => 'Not an MP4'], 400);
    }
    if ($part === 'poster' && !(substr($raw, 0, 4) === 'RIFF' && substr($raw, 8, 4) === 'WEBP')) {
        poll_json(['ok' => false, 'error' => 'Poster must be WebP'], 400);
    }
    if (file_put_contents($p[$part], $raw, LOCK_EX) === false) {
        poll_json(['ok' => false, 'error' => 'Write failed'], 500);
    }
    @chmod($p[$part], 0640);
    poll_json(['ok' => true, 'bytes' => strlen($raw)]);
}

if ($action === 'media_result') {
    $m = fsbo_need_media($pdo, $body);
    $l = fsbo_listing_by_id($pdo, (int)$m['listing_id']);
    if (!$l) {
        poll_json(['ok' => false, 'error' => 'Unknown listing'], 404);
    }
    $verdict = (string)($body['verdict'] ?? '');
    $reason = mb_substr(submit_clean((string)($body['reason'] ?? ''), 280), 0, 280);
    $text = (string)($body['text'] ?? '');
    $p = fsbo_media_paths((int)$l['id'], (int)$m['id']);
    $new = 'flagged';
    if ($verdict === 'ok') {
        // Words read off the picture (OCR) or heard in the video are screened with the same rules as the listing text.
        $why = fsbo_screen_blob($text, '', true);
        if ($why) {
            $reason = 'words in ' . $m['kind'] . ': ' . implode(', ', $why);
        } elseif ($m['kind'] === 'photo' && (!is_file($p['webp']) || !is_file($p['thumb']))) {
            $reason = 'web copy missing';
        } elseif ($m['kind'] === 'video' && (!is_file($p['mp4']) || !is_file($p['poster']))) {
            $reason = 'web video missing';
        } else {
            $new = 'ok';
            $reason = '';
        }
    } elseif ($verdict === 'reject') {
        $new = 'rejected'; // unreadable / not a playable video / too long: the file goes, the listing text stays
    } elseif ($verdict !== 'flag') {
        poll_json(['ok' => false, 'error' => 'Bad verdict'], 400);
    }
    $dur = isset($body['duration']) ? max(0.0, min(3600.0, (float)$body['duration'])) : null;
    $w = isset($body['width']) ? max(0, min(20000, (int)$body['width'])) : (int)$m['width'];
    $h = isset($body['height']) ? max(0, min(20000, (int)$body['height'])) : (int)$m['height'];
    $pdo->prepare('UPDATE fsbo_media SET status = ?, flag_reason = ?, screen_text = ?, duration = COALESCE(?, duration), width = ?, height = ? WHERE id = ?')
        ->execute([$new, $reason !== '' ? $reason : null, mb_substr($text, 0, 16000), $dur, $w, $h, (int)$m['id']]);
    if ($new === 'rejected') {
        fsbo_delete_media_files((int)$l['id'], (int)$m['id']);
    } elseif ($m['kind'] === 'video' && is_file($p['src']) && $new !== 'flagged') {
        @unlink($p['src']); // the original is not needed once the web copy exists
    }
    $listingStatus = fsbo_reconcile($pdo, (int)$l['id']);
    if ($new === 'flagged' || $new === 'rejected') { if (function_exists('ntfy_submission')) { ntfy_submission('For Sale By Owner ' . ($m['kind'] === 'video' ? 'video' : 'photo'), $new, ['force_status' => $new === 'flagged' ? 'held' : 'rejected', 'town' => ntfy_town_label((string)($l['city'] ?? '')), 'url' => '/real-estate/']); } }
    poll_json(['ok' => true, 'media_status' => $new, 'reason' => $reason, 'listing_status' => $listingStatus]);
}

if ($action === 'media_reject') {
    $m = fsbo_need_media($pdo, $body);
    $l = fsbo_listing_by_id($pdo, (int)$m['listing_id']);
    fsbo_delete_media_files((int)$m['listing_id'], (int)$m['id']);
    $pdo->prepare("UPDATE fsbo_media SET status = 'rejected', web_ready = 0 WHERE id = ?")->execute([(int)$m['id']]);
    if ($l && $l['status'] === 'published') {
        fsbo_unpublish_files((string)$l['ref']);
        fsbo_publish_files($pdo, $l);
        fsbo_write_json($pdo);
    }
    poll_json(['ok' => true]);
}

if ($action === 'set_status') {
    $l = fsbo_listing_by_id($pdo, (int)($body['id'] ?? 0));
    if (!$l) {
        poll_json(['ok' => false, 'error' => 'Unknown listing'], 404);
    }
    $status = (string)($body['status'] ?? '');
    $reason = submit_clean((string)($body['reason'] ?? ''), 200);
    if ($status === 'published') {
        $pend = $pdo->prepare("SELECT COUNT(*) FROM fsbo_media WHERE listing_id = ? AND status = 'new'");
        $pend->execute([(int)$l['id']]);
        if ((int)$pend->fetchColumn() > 0) {
            poll_json(['ok' => false, 'error' => 'Photos or videos are still being checked. Run: fsbo_queue.py backstop, then approve again.'], 409);
        }
        if (in_array($l['status'], ['draft', 'rejected', 'removed'], true)) {
            poll_json(['ok' => false, 'error' => 'A ' . $l['status'] . ' listing cannot be approved'], 409);
        }
        // Paul looked at it: flagged media he did not reject is published too.
        $ok = fsbo_publish($pdo, $l, true);
        if (!$ok) {
            poll_json(['ok' => false, 'error' => 'No usable photo to publish'], 409);
        }
        poll_json(['ok' => true, 'status' => 'published', 'live' => fsbo_write_json($pdo)]);
    }
    if ($status === 'held') {
        fsbo_take_down($pdo, $l, 'held', $reason !== '' ? $reason : 'held by Paul');
    } elseif ($status === 'removed' || $status === 'rejected') {
        fsbo_unpublish_files((string)$l['ref']);
        foreach (fsbo_media_rows($pdo, (int)$l['id']) as $m) {
            fsbo_delete_media_files((int)$l['id'], (int)$m['id']);
        }
        $pdo->prepare('DELETE FROM fsbo_media WHERE listing_id = ?')->execute([(int)$l['id']]);
        fsbo_set_status($pdo, (int)$l['id'], $status, $reason !== '' ? $reason : $status . ' by Paul');
        fsbo_write_json($pdo);
    } else {
        poll_json(['ok' => false, 'error' => 'Bad status'], 400);
    }
    poll_json(['ok' => true, 'status' => $status, 'live' => fsbo_write_json($pdo)]);
}

if ($action === 'sweep') {
    poll_json(['ok' => true] + fsbo_sweep($pdo) + ['live' => fsbo_write_json($pdo)]);
}

if ($action === 'published') {
    $rows = [];
    $now = poll_now();
    $st = $pdo->prepare("SELECT * FROM fsbo_listings WHERE status = 'published' AND expires_at >= ? AND is_test = 0 ORDER BY published_at DESC");
    $st->execute([fsbo_ts($now)]);
    foreach ($st->fetchAll() as $l) {
        $row = fsbo_public_row($pdo, $l);
        if ($row['photos'] >= 1) {
            $row['description'] = mb_substr((string)$l['description'], 0, 600);
            $rows[] = $row;
        }
    }
    poll_json(['ok' => true, 'items' => $rows]);
}

if ($action === 'help_list') {
    $status = preg_replace('/[^a-z]/', '', (string)($body['status'] ?? 'new')) ?: 'new';
    $incTest = !empty($body['include_test']);
    $sql = 'SELECT * FROM fsbo_help WHERE ' . ($status === 'all' ? '1=1' : 'status = ?') . ($incTest ? '' : ' AND is_test = 0') . ' ORDER BY created_at ASC LIMIT 300';
    $st = $pdo->prepare($sql);
    $st->execute($status === 'all' ? [] : [$status]);
    $items = [];
    foreach ($st->fetchAll() as $r) {
        $items[] = [
            'id' => (int)$r['id'], 'status' => (string)$r['status'], 'name' => (string)$r['name'],
            'email' => (string)($r['email'] ?? ''), 'phone' => (string)($r['phone'] ?? ''),
            'town' => (string)(FSBO_CITIES[$r['city']] ?? $r['city']),
            'needs' => array_values(array_map(fn($n) => FSBO_NEEDS[$n] ?? $n, array_filter(explode(',', (string)$r['needs'])))),
            'preferred_dates' => (string)($r['preferred_dates'] ?? ''), 'notes' => (string)($r['notes'] ?? ''),
            'created_at' => (string)$r['created_at'], 'test' => (bool)$r['is_test'],
        ];
    }
    poll_json(['ok' => true, 'count' => count($items), 'items' => $items]);
}

if ($action === 'help_set') {
    $status = (string)($body['status'] ?? '');
    if (!in_array($status, ['new', 'quoted', 'booked', 'done', 'declined'], true)) {
        poll_json(['ok' => false, 'error' => 'Bad status'], 400);
    }
    $st = $pdo->prepare('UPDATE fsbo_help SET status = ? WHERE id = ?');
    $st->execute([$status, (int)($body['id'] ?? 0)]);
    poll_json(['ok' => true, 'updated' => $st->rowCount()]);
}

if ($action === 'purge_test') {
    $n = 0;
    foreach ($pdo->query('SELECT * FROM fsbo_listings WHERE is_test = 1')->fetchAll() as $l) {
        fsbo_purge_listing($pdo, $l);
        $n++;
    }
    $h = $pdo->exec("DELETE FROM fsbo_help WHERE is_test = 1 OR name LIKE 'test:%' OR name LIKE '[test]%' OR notes LIKE 'test:%' OR notes LIKE 'test request%'");
    poll_json(['ok' => true, 'removed' => $n, 'help_removed' => (int)$h, 'live' => fsbo_write_json($pdo)]);
}

poll_json(['ok' => false, 'error' => 'Unknown action'], 400);
