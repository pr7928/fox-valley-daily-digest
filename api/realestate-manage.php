<?php
/**
 * Private manage page for Current Listings, Open Houses and Local Agent entries.
 * URL: /real-estate/manage/?key=<l|o|a>_<32 hex>   (the key is the only credential; only its hash is stored).
 * Listing: renew (+60 days from today), mark sold, remove.  Open house: remove.  Agent: renew (+1 year), remove.
 * Sends no email. Never indexed, never cached, no referrer.
 */
declare(strict_types=1);
require_once __DIR__ . '/realestate-extras-lib.php';

header('X-Robots-Tag: noindex, nofollow, noarchive');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');

function rm_h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function rm_page(string $title, string $body, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex, nofollow"><meta name="referrer" content="no-referrer"><title>' . rm_h($title) . ' · Fox Valley Daily Digest</title>'
        . '<link rel="icon" href="/images/favicon.svg" type="image/svg+xml"><link rel="stylesheet" href="/css/styles.css"></head>'
        . '<body class="submit-page"><main id="main" class="section section--cream section--first"><div class="wrap submit-result">'
        . '<p class="section__kicker">Fox Valley Daily Digest · Real Estate</p><h1 class="today-title">' . rm_h($title) . '</h1>' . $body
        . '<p class="submit-result__links"><a class="btn btn--gold" href="/real-estate/">Back to Real Estate</a></p></div></main></body></html>';
    exit;
}

function rm_date(string $dt): string {
    $t = strtotime($dt);
    return $t ? date('F j, Y', $t) : '';
}

$key = trim((string)($_GET['key'] ?? $_POST['key'] ?? ''));
if (!preg_match('/^([loa])_[0-9a-f]{32}$/', $key, $m)) {
    rm_page('Your private link', '<p class="submit-result__msg">Open the private link you were given when you posted your listing, open house or directory entry. It lets you renew, mark sold, or remove it. If you copied it, check that you got the whole link.</p>', $key === '' ? 200 : 404);
}
$kind = $m[1];
$table = ['l' => 'realestate_posts', 'o' => 'realestate_openhouses', 'a' => 'realestate_agents'][$kind];
try {
    $pdo = poll_db();
    realestate_init_schema($pdo);
    rex_init_schema($pdo);
    if (!poll_rate_limit($pdo, poll_hmac(poll_client_ip(), 'realestate-manage'), 30, 3600)) {
        rm_page('Please wait a moment', '<p class="submit-result__msg">Too many tries. Please wait a little and reload.</p>', 429);
    }
    $st = $pdo->prepare("SELECT * FROM {$table} WHERE manage_hash = ? LIMIT 1");
    $st->execute([rex_key_hash($key)]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('realestate manage failed: ' . get_class($e));
    rm_page('Try again shortly', '<p class="submit-result__msg">This page could not load just now.</p>', 500);
}
if (!$row) {
    rm_page('Link not recognized', '<p class="submit-result__msg">That private link is not valid, or the entry was already deleted.</p>', 404);
}

$now = poll_now();
$msg = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!poll_origin_ok()) {
        rm_page('Invalid request', '<p class="submit-result__msg">Please reload the page and try again.</p>', 403);
    }
    $do = (string)($_POST['do'] ?? '');
    $id = (int)$row['id'];
    $status = (string)$row['status'];
    if ($do === 'remove' && $status !== 'removed') {
        $pdo->prepare("UPDATE {$table} SET status = 'removed' WHERE id = ?")->execute([$id]);
        if ($kind === 'l') {
            try { realestate_unpublish_photos($id); } catch (Throwable $e) { error_log('re unpublish'); }
        }
        $msg = 'Removed. It is no longer shown on the site.';
    } elseif ($do === 'sold' && $kind === 'l' && in_array($status, ['published', 'held'], true)) {
        $pdo->prepare("UPDATE realestate_posts SET status = 'sold', sold_at = ? WHERE id = ?")->execute([$now->format('Y-m-d H:i:s'), $id]);
        try { realestate_unpublish_photos($id); } catch (Throwable $e) { error_log('re unpublish'); }
        $msg = 'Marked sold. Congratulations! It is no longer shown as available.';
    } elseif ($do === 'renew' && $kind !== 'o') {
        $expires = strtotime((string)$row['expires_at']) ?: 0;
        $graceOk = $expires >= $now->modify('-' . RE_RENEW_GRACE_DAYS . ' days')->getTimestamp();
        if ($status === 'published' && $graceOk) {
            $days = $kind === 'l' ? RE_EXPIRE_DAYS : REX_AGENT_EXPIRE_DAYS;
            $new = $now->modify('+' . $days . ' days')->format('Y-m-d H:i:s');
            if ($kind === 'l') {
                $pdo->prepare('UPDATE realestate_posts SET expires_at = ?, renewed_at = ?, renew_count = renew_count + 1 WHERE id = ?')->execute([$new, $now->format('Y-m-d H:i:s'), $id]);
            } else {
                $pdo->prepare('UPDATE realestate_agents SET expires_at = ? WHERE id = ?')->execute([$new, $id]);
            }
            $msg = 'Renewed through ' . rm_date($new) . '.';
        } elseif ($status === 'held') {
            $msg = 'This entry is waiting for review, so it can’t be renewed yet.';
        } else {
            $msg = 'This one can no longer be renewed. Please post it again.';
        }
    }
    rex_rewrite_all($pdo);
    $st->execute([rex_key_hash($key)]);
    $row = $st->fetch(PDO::FETCH_ASSOC) ?: $row;
}

$status = (string)$row['status'];
if ($kind === 'o') {
    $label = (string)$row['address'] . ', ' . (RE_CITIES[$row['city']] ?? '') . ' — ' . rm_date((string)$row['starts_at']);
    $ended = strtotime((string)$row['ends_at']) < $now->getTimestamp();
    $state = $status === 'published' ? ($ended ? 'Ended (no longer shown)' : 'Showing on the Open Houses list') : ($status === 'held' ? 'Waiting for review' : ucfirst($status));
    $title = 'Manage your open house';
} elseif ($kind === 'a') {
    $label = (string)$row['name'] . ', ' . (string)$row['brokerage'];
    $exp = strtotime((string)$row['expires_at']) ?: 0;
    $state = $status === 'published' ? ($exp >= $now->getTimestamp() ? 'Listed in the Local Agent directory through ' . rm_date((string)$row['expires_at']) : 'Expired') : ($status === 'held' ? 'Waiting for review' : ucfirst($status));
    $title = 'Manage your directory entry';
} else {
    $label = (string)$row['title'] . ' — ' . (string)$row['address'];
    $exp = strtotime((string)$row['expires_at']) ?: 0;
    $state = $status === 'published' ? ($exp >= $now->getTimestamp() ? 'Showing on Current Listings through ' . rm_date((string)$row['expires_at']) : 'Expired on ' . rm_date((string)$row['expires_at'])) : ($status === 'held' ? 'Waiting for review' : ($status === 'sold' ? 'Marked sold' : ucfirst($status)));
    $title = 'Manage your listing';
}
$btns = '';
$form = static function (string $do, string $text, bool $gold = false) use ($key): string {
    return '<form method="post" action="/real-estate/manage/" style="display:inline-block;margin:0 .5rem .5rem 0"><input type="hidden" name="key" value="' . rm_h($key) . '"><input type="hidden" name="do" value="' . rm_h($do) . '"><button class="btn' . ($gold ? ' btn--gold' : '') . '" type="submit">' . rm_h($text) . '</button></form>';
};
if (!in_array($status, ['removed', 'sold', 'rejected'], true)) {
    if ($kind !== 'o') {
        $btns .= $form('renew', $kind === 'l' ? 'Renew for ' . RE_EXPIRE_DAYS . ' more days' : 'Renew for a year', true);
    }
    if ($kind === 'l') {
        $btns .= $form('sold', 'Mark as sold');
    }
    $btns .= $form('remove', $kind === 'o' ? 'Remove this open house' : ($kind === 'a' ? 'Remove my entry' : 'Remove this listing'));
}
rm_page($title, ($msg !== '' ? '<p class="submit-result__msg"><strong>' . rm_h($msg) . '</strong></p>' : '')
    . '<p class="submit-result__msg">' . rm_h($label) . '</p><p class="submit-result__msg">Status: <strong>' . rm_h($state) . '</strong></p>'
    . ($btns !== '' ? '<p>' . $btns . '</p>' : '') . '<p class="submit-result__hint">Keep this link private. Anyone who has it can change this entry. Your email address is never shown on the site.</p>');
