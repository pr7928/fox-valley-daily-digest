<?php
/**
 * Private review page for ONE "Get to Know Your Neighbors" profile (link comes from `neighbor_profiles.py list`).
 * ?id=N&e=EXPIRES&s=SIGNATURE  (signed, expires in 7 days). Shows the profile the way it would appear, plus the
 * screening flags and the private photo/video (streamed from private storage). noindex, no-store. Shows no email addresses.
 */
declare(strict_types=1);
require_once __DIR__ . '/profiles-lib.php';

header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');

$id = (int)($_GET['id'] ?? 0);
$exp = (int)($_GET['e'] ?? 0);
$sig = (string)($_GET['s'] ?? '');
try {
    $okSig = $id > 0 && $exp > time() && hash_equals(gtk_preview_sig($id, $exp), $sig);
} catch (Throwable $e) {
    $okSig = false;
}
if (!$okSig) {
    http_response_code(403);
    echo '<!DOCTYPE html><meta charset="utf-8"><meta name="robots" content="noindex"><title>Link expired</title><p style="font:16px sans-serif;padding:2rem">This preview link is invalid or has expired. Run <code>neighbor_profiles.py list</code> for a fresh one.</p>';
    exit;
}
$pdo = poll_db();
gtk_init_schema($pdo);
$st = $pdo->prepare('SELECT * FROM neighbor_profiles WHERE id = ?');
$st->execute([$id]);
$r = $st->fetch(PDO::FETCH_ASSOC);
if (!$r) { http_response_code(404); echo 'Not found'; exit; }

$media = (string)($_GET['media'] ?? '');
if ($media !== '') {
    $dir = gtk_private_dir();
    $map = ['photo' => ["$dir/p$id.jpg", 'image/jpeg'], 'poster' => ["$dir/v$id.poster.jpg", 'image/jpeg'], 'video' => ["$dir/v$id.mp4", 'video/mp4']];
    if (!isset($map[$media])) { http_response_code(404); exit; }
    [$f, $ct] = $map[$media];
    if ($media === 'photo' && !is_file($f)) { $pub = glob(gtk_public_dir() . "/p$id.*"); $f = $pub[0] ?? $f; $ct = str_ends_with($f, '.webp') ? 'image/webp' : $ct; }
    if ($media === 'poster' && !is_file($f)) { $f = gtk_public_dir() . "/video/p$id-poster.jpg"; }
    if ($media === 'video' && !is_file($f)) { $f = gtk_public_dir() . "/video/p$id.mp4"; }
    if (!is_file($f)) { http_response_code(404); exit; }
    header('Content-Type: ' . $ct);
    header('Content-Length: ' . filesize($f));
    readfile($f);
    exit;
}

$q = '?id=' . $id . '&e=' . $exp . '&s=' . rawurlencode($sig);
$links = json_decode((string)($r['links'] ?? ''), true) ?: [];
$town = GTK_TOWNS[(string)$r['town']] ?? '';
$hasPhoto = in_array((string)$r['photo_status'], ['held', 'ok', 'flagged', 'published'], true);
$hasVideo = in_array((string)$r['video_status'], ['ready', 'flagged', 'published'], true);
header('Content-Type: text/html; charset=utf-8');
echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex,nofollow">'
    . '<title>Profile review #' . $id . '</title><link rel="stylesheet" href="/css/styles.css"><link rel="stylesheet" href="/css/neighbors.css"><link rel="stylesheet" href="/css/get-to-know.css"></head>'
    . '<body class="submit-page gtk-nominee"><main class="section section--cream section--first"><div class="wrap gtk-nominee__wrap">'
    . '<p class="section__kicker">Private review · not public</p><h1 class="today-title">Profile #' . $id . ' · ' . gtk_h((string)$r['status']) . '</h1>';
$flags = trim((string)($r['flags'] ?? ''));
echo '<p class="' . ($flags !== '' ? 'nb-form__error' : 'gtk-reassure') . '"><strong>Screening:</strong> ' . ($flags !== '' ? 'FLAGGED. ' . gtk_h($flags) : 'no word-screen flags (still read it for tone).')
    . ' Photo: ' . gtk_h((string)$r['photo_status']) . '. Video: ' . gtk_h((string)$r['video_status']) . '.</p>';
echo '<article class="gtk-card gtk-card--open"><div class="gtk-card__body">';
if ($hasPhoto) echo '<img class="gtk-card__photo" src="/api/profile-preview.php' . $q . '&media=photo" alt="" style="max-width:100%;height:auto">';
echo '<p class="gtk-card__chips"><span class="nb-chip nb-chip--city">' . gtk_h($town) . '</span> <span class="nb-chip">' . ((string)$r['kind'] === 'nominated' ? 'Nominated, then approved by the nominee' : 'Self-submitted') . '</span></p>'
    . '<h2 class="gtk-card__name">' . gtk_h((string)$r['display_name']) . '</h2><p class="gtk-card__headline">' . gtk_h((string)$r['headline']) . '</p>'
    . '<div class="gtk-card__story">' . gtk_h((string)$r['story']) . '</div>';
if ((string)($r['years_here'] ?? '') !== '') echo '<p><strong>Lived here:</strong> ' . gtk_h((string)$r['years_here']) . '</p>';
if ((string)($r['fav_spot'] ?? '') !== '') echo '<p><strong>Favorite local spot:</strong> ' . gtk_h((string)$r['fav_spot']) . '</p>';
if ((string)($r['advice'] ?? '') !== '') echo '<p><strong>What they want neighbors to know:</strong> ' . gtk_h((string)$r['advice']) . '</p>';
foreach ($links as $l) echo '<p><a href="' . gtk_h((string)$l) . '" rel="noopener noreferrer nofollow" target="_blank">' . gtk_h((string)$l) . '</a></p>';
if ($hasVideo) echo '<video controls preload="metadata" playsinline style="max-width:100%" poster="/api/profile-preview.php' . $q . '&media=poster"><source src="/api/profile-preview.php' . $q . '&media=video" type="video/mp4"></video>';
echo '</div></article>';
if ($flags !== '') echo '<p class="nb-hint">First name and last name (private): ' . gtk_h((string)$r['first_name'] . ' ' . (string)$r['last_name']) . '</p>';
echo '<p class="nb-hint">Approve: <code>neighbor_profiles.py approve ' . $id . '</code> · Reject: <code>neighbor_profiles.py reject ' . $id . ' --note "why"</code></p>';
echo '</div></main></body></html>';
