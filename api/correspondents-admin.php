<?php
/**
 * Token-protected moderation hook for Neighborhood Correspondents (GB-60).
 * Used by fox-valley-digest/correspondents_queue.py and the daily build. Sends no email.
 * Actions: export, published, vol_status, issue_code, dispatch_status, dispatch_edit,
 *          retire, refresh, purge_test.
 */
declare(strict_types=1);
require __DIR__ . '/correspondents-lib.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    poll_json(['ok' => false, 'error' => 'POST required'], 405);
}
set_exception_handler(function (Throwable $e): void {
    error_log('correspondents-admin: ' . get_class($e) . ' ' . $e->getMessage());
    poll_json(['ok' => false, 'error' => get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 200)], 500);
});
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
    cr_init_schema($pdo);
} catch (Throwable $e) {
    poll_json(['ok' => false, 'error' => 'Database unavailable'], 500);
}

function cr_admin_vol(array $r): array {
    return [
        'id' => (int)$r['id'], 'byline' => (string)$r['byline'], 'email' => (string)$r['email'],
        'town' => (string)$r['town'], 'beat_type' => (string)$r['beat_type'], 'beat_name' => (string)$r['beat_name'],
        'bio' => (string)$r['bio'], 'why' => (string)$r['why'], 'frequency' => (string)$r['frequency'],
        'status' => (string)$r['status'], 'flags' => (string)($r['flags'] ?? ''),
        'has_code' => !empty($r['code_hash']), 'code_issued_at' => (string)($r['code_issued_at'] ?? ''),
        'approved_at' => (string)($r['approved_at'] ?? ''), 'retired_at' => (string)($r['retired_at'] ?? ''),
        'created_at' => (string)$r['created_at'],
        'is_kid' => !empty($r['is_kid']), 'grade' => cr_grade_label($r['grade'] ?? null),
        'parent_name' => (string)($r['parent_name'] ?? ''), 'relationship' => (string)($r['relationship'] ?? ''),
    ];
}

function cr_admin_dispatch(array $r): array {
    return [
        'id' => (int)$r['id'], 'volunteer_id' => (int)$r['volunteer_id'],
        'byline' => (string)($r['byline'] ?? ''), 'beat' => (string)($r['beat_name'] ?? ''), 'town' => (string)($r['town'] ?? ''),
        'headline' => (string)($r['headline'] ?? ''), 'text' => (string)$r['body'], 'caption' => (string)($r['caption'] ?? ''),
        'photo_status' => (string)$r['photo_status'], 'status' => (string)$r['status'], 'flags' => (string)($r['flags'] ?? ''),
        'edited' => (bool)$r['edited'], 'words' => cr_word_count((string)$r['body']),
        'is_kid' => !empty($r['is_kid']), 'grade' => cr_grade_label($r['grade'] ?? null),
        'parent_email' => !empty($r['is_kid']) ? (string)($r['email'] ?? '') : '',
        'published_at' => (string)($r['published_at'] ?? ''), 'created_at' => (string)$r['created_at'],
    ];
}

function cr_sync_photo(PDO $pdo, int $id, bool $publish): void {
    $st = $pdo->prepare('SELECT photo, photo_status FROM corr_dispatches WHERE id = ?');
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row || ($row['photo_status'] ?? 'none') === 'none') {
        return;
    }
    $meta = json_decode((string)($row['photo'] ?? ''), true) ?: [];
    if ($publish) {
        $pub = cr_publish_photo($id, $meta);
        if ($pub) {
            $pdo->prepare("UPDATE corr_dispatches SET photo = ?, photo_status = 'published' WHERE id = ?")
                ->execute([json_encode($pub, JSON_UNESCAPED_SLASHES), $id]);
        }
    } else {
        cr_unpublish_photo($id);
        $pdo->prepare("UPDATE corr_dispatches SET photo_status = 'held' WHERE id = ? AND photo_status = 'published'")->execute([$id]);
    }
}

$id = (int)($body['id'] ?? 0);
$nowLocal = poll_now()->format('Y-m-d H:i:s');  // America/Chicago (the DB clock is UTC)

if ($action === 'export') {
    $what = (string)($body['what'] ?? 'volunteers');
    $status = preg_replace('/[^a-z]/', '', (string)($body['status'] ?? '')) ?? '';
    $kidsOnly = !empty($body['kids']);
    if ($what === 'dispatches') {
        $sql = 'SELECT d.*, v.byline, v.beat_name, v.town, v.is_kid, v.grade, v.email FROM corr_dispatches d LEFT JOIN corr_volunteers v ON v.id = d.volunteer_id';
        $kidSql = $kidsOnly ? ' AND v.is_kid = 1' : '';
        if ($status !== '' && $status !== 'all') {
            $st = $pdo->prepare("$sql WHERE d.status = ?$kidSql ORDER BY d.created_at DESC LIMIT 1000");
            $st->execute([$status]);
        } else {
            $st = $pdo->query("$sql WHERE 1=1$kidSql ORDER BY d.created_at DESC LIMIT 1000");
        }
        $rows = array_map('cr_admin_dispatch', $st->fetchAll(PDO::FETCH_ASSOC));
    } else {
        $kidSql = $kidsOnly ? ' AND is_kid = 1' : '';
        if ($status !== '' && $status !== 'all') {
            $st = $pdo->prepare("SELECT * FROM corr_volunteers WHERE status = ?$kidSql ORDER BY created_at DESC LIMIT 1000");
            $st->execute([$status]);
        } else {
            $st = $pdo->query("SELECT * FROM corr_volunteers WHERE 1=1$kidSql ORDER BY created_at DESC LIMIT 1000");
        }
        $rows = array_map('cr_admin_vol', $st->fetchAll(PDO::FETCH_ASSOC));
    }
    poll_json(['ok' => true, 'count' => count($rows), 'items' => $rows]);
}

if ($action === 'published') {
    poll_json(['ok' => true] + cr_live($pdo));
}

/* Volunteers: approve (also issues a code), decline, retire, or reissue a code. */
if ($action === 'vol_status' || $action === 'issue_code' || $action === 'retire') {
    $st = $pdo->prepare('SELECT * FROM corr_volunteers WHERE id = ?');
    $st->execute([$id]);
    $vol = $st->fetch(PDO::FETCH_ASSOC);
    if (!$vol) {
        poll_json(['ok' => false, 'error' => 'not found', 'id' => $id], 404);
    }
    $status = $action === 'retire' ? 'retired' : ($action === 'issue_code' ? 'approved' : (string)($body['status'] ?? ''));
    if (!in_array($status, ['approved', 'declined', 'pending', 'retired'], true)) {
        poll_json(['ok' => false, 'error' => 'status must be approved|declined|pending|retired'], 400);
    }
    $code = null;
    if ($status === 'approved' && ($action === 'issue_code' || empty($vol['code_hash']) || $vol['status'] !== 'approved')) {
        $code = cr_new_code();
        $pdo->prepare('UPDATE corr_volunteers SET status = ?, code_hash = ?, code_issued_at = ?, approved_at = COALESCE(approved_at, ?), retired_at = NULL WHERE id = ?')
            ->execute(['approved', cr_code_hash($code), $nowLocal, $nowLocal, $id]);
    } elseif ($status === 'retired') {
        $pdo->prepare("UPDATE corr_volunteers SET status = 'retired', code_hash = NULL, retired_at = ? WHERE id = ?")->execute([$nowLocal, $id]);
    } else {
        if ($status === 'approved') {
            $pdo->prepare('UPDATE corr_volunteers SET status = ? WHERE id = ?')->execute([$status, $id]);
        } else {
            $pdo->prepare('UPDATE corr_volunteers SET status = ?, code_hash = NULL WHERE id = ?')->execute([$status, $id]);
        }
    }
    poll_json(['ok' => true, 'id' => $id, 'status' => $status, 'byline' => (string)$vol['byline'],
        'email' => (string)$vol['email'], 'code' => $code, 'is_kid' => !empty($vol['is_kid']),
        'parent_name' => (string)($vol['parent_name'] ?? ''), 'grade' => cr_grade_label($vol['grade'] ?? null),
        'live' => cr_write_json($pdo)]);
}

if ($action === 'dispatch_status') {
    $status = (string)($body['status'] ?? '');
    if ($id <= 0 || !in_array($status, ['published', 'held', 'removed'], true)) {
        poll_json(['ok' => false, 'error' => 'id and status (published|held|removed) required'], 400);
    }
    $st = $pdo->prepare('SELECT d.id, v.status AS vstatus FROM corr_dispatches d LEFT JOIN corr_volunteers v ON v.id = d.volunteer_id WHERE d.id = ?');
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        poll_json(['ok' => false, 'error' => 'not found', 'id' => $id], 404);
    }
    if ($status === 'published' && !in_array((string)$row['vstatus'], ['approved', 'retired'], true)) {
        poll_json(['ok' => false, 'error' => 'correspondent is not approved'], 409);
    }
    if ($status === 'published') {
        $pdo->prepare('UPDATE corr_dispatches SET status = ?, published_at = COALESCE(published_at, ?) WHERE id = ?')
            ->execute([$status, $nowLocal, $id]);
    } else {
        $pdo->prepare('UPDATE corr_dispatches SET status = ? WHERE id = ?')->execute([$status, $id]);
    }
    try {
        cr_sync_photo($pdo, $id, $status === 'published' && empty($body['keep_photo_held']));
    } catch (Throwable $e) {
        error_log('correspondents photo sync failed: ' . $e->getMessage());
    }
    if ($status === 'removed') {
        cr_unpublish_photo($id);
    }
    poll_json(['ok' => true, 'id' => $id, 'status' => $status, 'live' => cr_write_json($pdo)]);
}

if ($action === 'dispatch_edit') {
    $st = $pdo->prepare('SELECT * FROM corr_dispatches WHERE id = ?');
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        poll_json(['ok' => false, 'error' => 'not found', 'id' => $id], 404);
    }
    $sets = [];
    $vals = [];
    if (array_key_exists('headline', $body)) {
        $h = submit_clean((string)$body['headline'], 100);
        $sets[] = 'headline = ?';
        $vals[] = $h !== '' ? $h : null;
    }
    if (array_key_exists('text', $body)) {
        $t = cr_clean_text((string)$body['text'], CR_TEXT_MAX_CHARS + 400);
        if (mb_strlen($t) < 10) {
            poll_json(['ok' => false, 'error' => 'text too short'], 400);
        }
        $sets[] = 'body = ?';
        $vals[] = $t;
    }
    if (array_key_exists('caption', $body)) {
        $c = submit_clean((string)$body['caption'], CR_CAPTION_MAX);
        $sets[] = 'caption = ?';
        $vals[] = $c !== '' ? $c : null;
    }
    if (!$sets) {
        poll_json(['ok' => false, 'error' => 'nothing to edit (headline, text, caption)'], 400);
    }
    $vals[] = $id;
    $pdo->prepare('UPDATE corr_dispatches SET ' . implode(', ', $sets) . ', edited = 1 WHERE id = ?')->execute($vals);
    poll_json(['ok' => true, 'id' => $id, 'live' => cr_write_json($pdo)]);
}

if ($action === 'refresh') {
    poll_json(['ok' => true, 'live' => cr_write_json($pdo)]);
}

if ($action === 'purge_test') {
    $volIds = array_map('intval', $pdo->query("SELECT id FROM corr_volunteers WHERE byline LIKE 'TEST:%' OR byline LIKE '[test]%' OR bio LIKE 'TEST:%' OR bio LIKE '[test]%'")->fetchAll(PDO::FETCH_COLUMN));
    $where = "headline LIKE 'TEST:%' OR headline LIKE '[test]%' OR body LIKE 'TEST:%' OR body LIKE '[test]%'";
    if ($volIds) {
        $where .= ' OR volunteer_id IN (' . implode(',', $volIds) . ')';
    }
    $dIds = array_map('intval', $pdo->query("SELECT id FROM corr_dispatches WHERE $where")->fetchAll(PDO::FETCH_COLUMN));
    foreach ($dIds as $d) {
        cr_delete_photo($d);
    }
    $removedD = $dIds ? $pdo->exec('DELETE FROM corr_dispatches WHERE id IN (' . implode(',', $dIds) . ')') : 0;
    $removedV = $volIds ? $pdo->exec('DELETE FROM corr_volunteers WHERE id IN (' . implode(',', $volIds) . ')') : 0;
    poll_json(['ok' => true, 'removed_volunteers' => (int)$removedV, 'removed_dispatches' => (int)$removedD, 'live' => cr_write_json($pdo)]);
}

poll_json(['ok' => false, 'error' => 'Unknown action'], 400);
