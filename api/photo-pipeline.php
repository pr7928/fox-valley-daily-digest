<?php
/**
 * Token-protected Reader Photo screening hook for the box pipeline.
 * Same token as api/pipeline.php (config file outside public_html).
 * Actions: photo_caps, photo_export, photo_fetch, photo_status, photo_purge_test.
 * Statuses: new (unscreened) -> published | rejected (reason; files deleted). Legacy: shortlisted, featured, declined.
 */
declare(strict_types=1);
@include_once __DIR__ . '/ntfy-lib.php';
require __DIR__ . '/photo-lib.php';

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

if ($action === 'photo_caps') {
    $dir = null;
    $private = false;
    try {
        $dir = photo_store_dir();
        $private = photo_store_is_private($dir);
    } catch (Throwable $e) {
        $dir = null;
    }
    poll_json([
        'ok' => true,
        'gd' => function_exists('imagecreatefromjpeg'),
        'imagick' => class_exists('Imagick'),
        'heic' => photo_heic_supported(),
        'exif' => function_exists('exif_read_data'),
        'finfo' => function_exists('finfo_open'),
        'upload_max_filesize' => ini_get('upload_max_filesize'),
        'post_max_size' => ini_get('post_max_size'),
        'store_ok' => $dir !== null,
        'store_private' => $private,
    ]);
}

try {
    $pdo = photo_db();
} catch (Throwable $e) {
    poll_json(['ok' => false, 'error' => 'Database unavailable'], 500);
}

function photo_row(array $row, bool $withThumb): array {
    $out = [
        'id' => (int)$row['id'],
        'ref' => (string)$row['ref'],
        'caption' => (string)$row['caption'],
        'city' => (string)$row['city'],
        'spot' => (string)($row['spot'] ?? ''),
        'credit' => (string)$row['credit_name'],
        'handle' => (string)($row['handle'] ?? ''),
        'email' => (string)$row['email'],
        'width' => (int)$row['width'],
        'height' => (int)$row['height'],
        'src_type' => (string)$row['src_type'],
        'status' => (string)$row['status'],
        'is_test' => (bool)$row['is_test'],
        'category' => (string)($row['category'] ?? ''),
        'people_consent' => (bool)($row['people_consent'] ?? false),
        'created_at' => (string)$row['created_at'],
        'reject_reason' => (string)($row['reject_reason'] ?? ''),
    ];
    if ($withThumb) {
        [, $thumb] = photo_paths((string)$row['ref']);
        $out['thumb_b64'] = is_file($thumb) ? base64_encode((string)file_get_contents($thumb)) : '';
    }
    return $out;
}

if ($action === 'photo_export') {
    $status = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($body['status'] ?? 'new')) ?: 'new';
    $thumbs = !isset($body['thumbs']) || (bool)$body['thumbs'];
    if ($status === 'all') {
        $rows = $pdo->query('SELECT * FROM photo_submissions ORDER BY created_at ASC LIMIT 500')->fetchAll();
    } else {
        $stmt = $pdo->prepare('SELECT * FROM photo_submissions WHERE status = ? ORDER BY created_at ASC LIMIT 200');
        $stmt->execute([$status]);
        $rows = $stmt->fetchAll();
    }
    $out = array_map(fn($r) => photo_row($r, $thumbs), $rows);
    poll_json(['ok' => true, 'count' => count($out), 'photos' => $out]);
}

if ($action === 'photo_fetch') {
    $id = (int)($body['id'] ?? 0);
    $stmt = $pdo->prepare('SELECT * FROM photo_submissions WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) {
        poll_json(['ok' => false, 'error' => 'Unknown photo'], 404);
    }
    [$web] = photo_paths((string)$row['ref']);
    if (!is_file($web)) {
        poll_json(['ok' => false, 'error' => 'File missing'], 404);
    }
    $out = photo_row($row, false);
    $out['jpeg_b64'] = base64_encode((string)file_get_contents($web));
    poll_json(['ok' => true, 'photo' => $out]);
}

if ($action === 'photo_status') {
    $id = (int)($body['id'] ?? 0);
    $status = (string)($body['status'] ?? '');
    if (!in_array($status, ['new', 'shortlisted', 'featured', 'declined', 'published', 'rejected'], true)) {
        poll_json(['ok' => false, 'error' => 'Bad status'], 400);
    }
    $cur = $pdo->prepare('SELECT * FROM photo_submissions WHERE id = ?');
    $cur->execute([$id]);
    $row = $cur->fetch();
    if (!$row) {
        poll_json(['ok' => false, 'error' => 'Unknown photo'], 404);
    }
    $was = (string)$row['status'];
    if ($status === 'rejected') {
        $reason = (string)($body['reason'] ?? '');
        if (!in_array($reason, ['nudity', 'sexual', 'violence', 'political', 'other'], true)) {
            poll_json(['ok' => false, 'error' => 'Bad reason'], 400);
        }
        if ($was === 'published' || $was === 'featured') {
            poll_json(['ok' => false, 'error' => 'Already published'], 409);
        }
        // Rejected photos are removed privately: delete both stored files, keep a metadata-only row.
        $removed = 0;
        foreach (photo_paths((string)$row['ref']) as $path) {
            if (is_file($path) && @unlink($path)) {
                $removed++;
            }
        }
        $stmt = $pdo->prepare("UPDATE photo_submissions SET status = 'rejected', reject_reason = ? WHERE id = ?");
        $stmt->execute([$reason, $id]);
        if (function_exists('ntfy_submission')) { ntfy_submission('Photo upload', 'rejected', ['force_status' => 'rejected', 'town' => ntfy_town_label((string)($row['city'] ?? '')), 'url' => '/photos/']); }
        poll_json(['ok' => true, 'updated' => $stmt->rowCount(), 'files_removed' => $removed, 'was' => $was]);
    }
    if ($status === 'published') {
        if ($was === 'rejected') {
            poll_json(['ok' => false, 'error' => 'Already rejected'], 409);
        }
        $stmt = $pdo->prepare("UPDATE photo_submissions SET status = 'published', published_at = COALESCE(published_at, ?) WHERE id = ?");
        $stmt->execute([poll_now()->format('Y-m-d H:i:s'), $id]);
        if ($was !== 'published' && $was !== 'featured' && !(int)($row['is_test'] ?? 0)) { if (function_exists('ntfy_submission')) { ntfy_submission('Photo upload', 'published', ['force_status' => 'posted', 'town' => ntfy_town_label((string)($row['city'] ?? '')), 'url' => '/photos/']); } }
        poll_json(['ok' => true, 'updated' => $stmt->rowCount(), 'was' => $was]);
    }
    $stmt = $pdo->prepare('UPDATE photo_submissions SET status = ? WHERE id = ?');
    $stmt->execute([$status, $id]);
    poll_json(['ok' => true, 'updated' => $stmt->rowCount(), 'was' => $was]);
}

if ($action === 'photo_purge_test') {
    $rows = $pdo->query('SELECT id, ref FROM photo_submissions WHERE is_test = 1')->fetchAll();
    $files = 0;
    foreach ($rows as $row) {
        foreach (photo_paths((string)$row['ref']) as $p) {
            if (is_file($p) && @unlink($p)) {
                $files++;
            }
        }
    }
    $del = $pdo->prepare('DELETE FROM photo_submissions WHERE is_test = 1');
    $del->execute();
    poll_json(['ok' => true, 'removed' => $del->rowCount(), 'files_removed' => $files]);
}

poll_json(['ok' => false, 'error' => 'Unknown action'], 400);
