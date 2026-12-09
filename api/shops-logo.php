<?php
declare(strict_types=1);
/**
 * Public logo for a PUBLISHED Shop Local listing: /api/shops-logo.php?id=N
 * Logos live privately outside public_html (fvdd-shop-logos). This serves one only while its listing is published,
 * so held / removed listings' logos are never public. 404 otherwise.
 */
require __DIR__ . '/shops-lib.php';

function shop_logo_404(): void {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex, nofollow');
    echo 'Not found';
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    shop_logo_404();
}
$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) {
    shop_logo_404();
}
try {
    $pdo = poll_db();
    shop_init_schema($pdo);
    $st = $pdo->prepare("SELECT logo_ref, logo_type FROM shop_posts WHERE id = ? AND status = 'published'");
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    shop_logo_404();
}
if (!$r || empty($r['logo_ref'])) {
    shop_logo_404();
}
try {
    $p = shop_logo_path((string)$r['logo_ref'], (string)$r['logo_type']);
} catch (Throwable $e) {
    shop_logo_404();
}
if (!is_file($p)) {
    shop_logo_404();
}
$mime = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'webp' => 'image/webp'][(string)$r['logo_type']] ?? null;
if ($mime === null) {
    shop_logo_404();
}
header('Content-Type: ' . $mime);
header('Content-Length: ' . (string)filesize($p));
header('Cache-Control: public, max-age=300');
header('X-Content-Type-Options: nosniff');
readfile($p);
