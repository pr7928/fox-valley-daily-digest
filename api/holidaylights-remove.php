<?php
/**
 * Private removal link for a Holiday Lights listing. GET shows a confirmation page (so mail scanners that open links
 * cannot remove anything); POST takes the listing down at once (status removed, photo deleted, map data rewritten).
 */
declare(strict_types=1);
require_once __DIR__ . '/holidaylights-lib.php';

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');

function hl_rm_page(string $title, string $body, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex,nofollow"><title>' . htmlspecialchars($title) . ' · Fox Valley Daily Digest</title>'
        . '<link rel="stylesheet" href="/css/styles.css"></head><body class="submit-page"><main id="main" class="section section--cream section--first"><div class="wrap submit-result">'
        . '<p class="section__kicker">Holiday Lights</p><h1 class="today-title">' . htmlspecialchars($title) . '</h1>' . $body
        . '<p class="submit-result__links"><a class="btn btn--gold" href="/holiday-lights/">Back to Holiday Lights</a></p></div></main></body></html>';
    exit;
}

$token = (string)($_GET['t'] ?? $_POST['t'] ?? '');
if (!preg_match('/^[a-f0-9]{48}$/', $token)) hl_rm_page('Link Not Found', '<p class="submit-result__msg">That removal link is not valid. Please use the full link from your email.</p>', $token === '' ? 200 : 404);
try {
    $pdo = poll_db();
    hl_init_schema($pdo);
    $st = $pdo->prepare('SELECT * FROM holiday_lights WHERE removal_hash = ? LIMIT 1');
    $st->execute([hash('sha256', $token)]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    hl_rm_page('Please Try Again', '<p class="submit-result__msg">We could not look that up just now. Please try again shortly.</p>', 500);
}
if (!$row) hl_rm_page('Link Not Found', '<p class="submit-result__msg">That removal link is not valid.</p>', 404);
$h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$name = HL_HOLIDAYS[$row['holiday']] . ' display: ' . $row['label'] . ', ' . (HL_TOWNS[$row['town']] ?? '');
if ($row['status'] === 'removed') hl_rm_page('Already Removed', '<p class="submit-result__msg">Your listing (' . $h($name) . ') has been removed from the Holiday Lights map. Thank you!</p>');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!poll_origin_ok()) hl_rm_page('Invalid Request', '<p class="submit-result__msg">Invalid request.</p>', 403);
    try {
        hl_take_down($pdo, $row, 'removed', 'removed by submitter (private link)');
    } catch (Throwable $e) {
        error_log('holiday lights removal failed: ' . $e->getMessage());
        hl_rm_page('Please Try Again', '<p class="submit-result__msg">We could not remove it just now. Please try again shortly.</p>', 500);
    }
    hl_rm_page('Listing Removed', '<p class="submit-result__msg">Your listing (' . $h($name) . ') has been taken off the Holiday Lights map. Thank you for sharing the lights!</p>');
}
hl_rm_page('Remove Your Listing?',
    '<p class="submit-result__msg">' . $h($name) . '</p>'
    . '<p class="submit-result__msg">Taking it down removes it from the map and list right away. This cannot be undone, but you can always add it again.</p>'
    . '<form method="post" action="/api/holidaylights-remove.php"><input type="hidden" name="t" value="' . $h($token) . '">'
    . '<button class="btn btn--gold" type="submit">Yes, Remove My Listing</button></form><p></p>');
