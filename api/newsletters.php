<?php
/**
 * Public newsletter choices endpoint (/newsletters/).
 * GET  ?action=status        {live, newsletters[]}            (no personal data)
 * POST action=subscribe      email, newsletters[], legal_agree
 * POST action=manage_link    email                            (emails a private one-hour link, only to a known address)
 * POST action=load           token                            (current choices for that link's address)
 * POST action=save           token, newsletters[] or unsubscribe_all=1
 * Replies never reveal whether an address is already subscribed. See newsletters-lib.php for the trust model.
 */
declare(strict_types=1);
@include_once __DIR__ . '/ntfy-lib.php';
require_once __DIR__ . '/newsletters-lib.php';

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

function nl_reply(bool $ok, string $state, string $message, int $code = 200, array $extra = []): void {
    if (poll_wants_json()) {
        poll_json(['ok' => $ok, 'state' => $state, 'message' => $message] + $extra, $ok ? 200 : $code);
    }
    http_response_code($ok ? 200 : $code);
    header('Content-Type: text/html; charset=utf-8');
    $title = $ok ? 'Thank You!' : 'Please Check Your Choices';
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>' . nl_h($title) . ' · Fox Valley Daily Digest</title>'
        . '<link rel="icon" href="/images/favicon.svg" type="image/svg+xml"><link rel="stylesheet" href="/css/styles.css"></head>'
        . '<body class="submit-page"><main id="main" class="section section--cream section--first"><div class="wrap submit-result">'
        . '<p class="section__kicker">Newsletters</p><h1 class="today-title">' . nl_h($title) . '</h1>'
        . '<p class="submit-result__msg">' . nl_h($message) . '</p>'
        . '<p class="submit-result__links"><a class="btn btn--gold" href="/newsletters/">Back to Newsletters</a> <a href="/">Home</a></p>'
        . '</div></main></body></html>';
    exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
try {
    $pdo = nl_db();
    $catalog = nl_catalog();
} catch (Throwable $e) {
    error_log('newsletters: setup failed: ' . $e->getMessage());
    nl_reply(false, 'error', 'Newsletter choices are unavailable right now. Please try again soon.', 503);
}

if ($method === 'GET') {
    if (($_GET['action'] ?? 'status') !== 'status') {
        poll_json(['ok' => false, 'error' => 'Unknown action'], 400);
    }
    poll_json(['ok' => true, 'live' => nl_live($pdo), 'count' => count($catalog)]);
}
if ($method !== 'POST') {
    header('Allow: GET, POST');
    poll_json(['ok' => false, 'error' => 'Method not allowed'], 405);
}
if (!poll_origin_ok()) {
    nl_reply(false, 'error', 'Invalid request.', 403);
}

$action = strtolower(trim((string)($_POST['action'] ?? '')));
$ipHash = nl_ip_hash();
try {
    if (!poll_rate_limit($pdo, $ipHash, 12, 600)) {
        nl_reply(false, 'rate', 'Too many tries. Please wait a few minutes and try again.', 429);
    }
} catch (Throwable $e) {
    // A rate-limit table problem must not open the door; fail closed.
    nl_reply(false, 'error', 'Please try again in a moment.', 503);
}
if (!empty($_POST['website'])) {
    // Honeypot: look like success, do nothing.
    nl_reply(true, 'check-email', 'Thank you! Please check your inbox.');
}

const NL_CLOSED = 'Newsletter sign-ups on this page are opening very soon. You can already join the Weekend Newsletter on the Newsletter page.';
$live = nl_live($pdo);
$generic = 'Thank you! Please check your inbox for an email from us to confirm. If it does not arrive in a few minutes, check your spam folder.';

try {
    if ($action === 'subscribe') {
        $email = nl_email_clean((string)($_POST['email'] ?? ''));
        if ($email === null) {
            nl_reply(false, 'email', 'Please enter a valid email address.', 422);
        }
        $ids = nl_ids_from_input($_POST['newsletters'] ?? ($_POST['newsletters[]'] ?? null), $catalog);
        $ids = array_values(array_filter($ids, static fn ($i) => ($catalog[$i]['active'] ?? false) === true));
        if (!$ids) {
            nl_reply(false, 'pick', 'Please pick at least one newsletter.', 422);
        }
        if (!legal_consent_accepted()) {
            nl_reply(false, 'legal', LEGAL_AGREE_ERROR, 422);
        }
        if (!$live && !nl_is_test_email($email)) {
            nl_reply(false, 'closed', NL_CLOSED, 503);
        }
        legal_consent_record($pdo, 'newsletters', substr(nl_email_hash($email), 0, 16), $ipHash);
        if (nl_state($pdo, $email) !== null) {
            // Already in Reach: only a private emailed link may change anything.
            if (nl_tokens_last_hour($pdo, $email) < 3) {
                nl_send_manage_link($pdo, $email, $ids, $catalog);
            }
        } else {
            $st = $pdo->prepare("SELECT COUNT(*) FROM nl_queue WHERE email = ? AND created_at > DATE_SUB(NOW(), INTERVAL 1 DAY)");
            $st->execute([$email]);
            if ((int)$st->fetchColumn() < 3) {
                $pdo->prepare("INSERT INTO nl_queue (email, mode, ids, verified, ip_hash) VALUES (?, 'new', ?, 0, ?)")
                    ->execute([$email, implode(',', $ids), $ipHash]);
                if (function_exists('ntfy_submission')) { ntfy_submission('Newsletter sign-up', 'received', ['title_keys' => [], 'url' => '/newsletters/']); }
            }
        }
        nl_reply(true, 'check-email', $generic);
    }

    if ($action === 'manage_link') {
        $email = nl_email_clean((string)($_POST['email'] ?? ''));
        if ($email === null) {
            nl_reply(false, 'email', 'Please enter a valid email address.', 422);
        }
        if (!$live && !nl_is_test_email($email)) {
            nl_reply(false, 'closed', NL_CLOSED, 503);
        }
        if (nl_state($pdo, $email) !== null && nl_tokens_last_hour($pdo, $email) < 3) {
            nl_send_manage_link($pdo, $email, [], $catalog);
        }
        nl_reply(true, 'link-sent', 'If that address gets our emails, a private link is on its way. It works for one hour. Please check your spam folder if you do not see it.');
    }

    if ($action === 'load' || $action === 'save') {
        $row = nl_token_row($pdo, (string)($_POST['token'] ?? ''));
        if (!$row) {
            nl_reply(false, 'expired', 'This link has expired or is not valid. Please request a new one on the Newsletters page.', 410);
        }
        $email = (string)$row['email'];
        $state = nl_state($pdo, $email) ?? ['ids' => [], 'status' => ''];
        if ($action === 'load') {
            $pre = nl_ids_parse((string)$row['preselect'], $catalog);
            $have = array_values(array_intersect($state['ids'], array_keys($catalog)));
            $items = [];
            foreach ($catalog as $id => $n) {
                if (($n['active'] ?? false) !== true && !in_array($id, $have, true)) {
                    continue;
                }
                $items[] = ['id' => $id, 'name' => (string)$n['name'], 'schedule' => (string)$n['schedule'],
                            'description' => (string)$n['description'], 'checked' => in_array($id, $have, true) || in_array($id, $pre, true),
                            'requested' => in_array($id, $pre, true) && !in_array($id, $have, true)];
            }
            poll_json(['ok' => true, 'email' => nl_mask_email($email), 'status' => $state['status'], 'items' => $items]);
        }
        // save
        $unsubAll = in_array(strtolower((string)($_POST['unsubscribe_all'] ?? '')), ['1', 'yes', 'true', 'on'], true);
        $have = array_values(array_intersect($state['ids'], array_keys($catalog)));
        $ids = nl_ids_from_input($_POST['newsletters'] ?? ($_POST['newsletters[]'] ?? null), $catalog);
        // A reader may keep or drop what they have; only active newsletters can be newly added.
        $ids = array_values(array_filter($ids, static fn ($i) => in_array($i, $have, true) || ($catalog[$i]['active'] ?? false) === true));
        if (!$unsubAll && !$ids) {
            nl_reply(false, 'pick', 'Pick at least one newsletter, or choose Unsubscribe From Everything.', 422);
        }
        $mode = $unsubAll ? 'unsub_all' : 'set';
        $pdo->prepare('INSERT INTO nl_queue (email, mode, ids, verified, ip_hash) VALUES (?, ?, ?, 1, ?)')
            ->execute([$email, $mode, $unsubAll ? '' : implode(',', $ids), $ipHash]);
        // Show the new choices on a reload right away; the box confirms them from Reach on its next pass.
        $pdo->prepare("UPDATE nl_state SET ids = ?, status = ?, updated_at = NOW() WHERE email_hash = ?")
            ->execute([$unsubAll ? '' : implode(',', $ids), $unsubAll ? 'unsubscribed' : 'subscribed', nl_email_hash($email)]);
        nl_reply(true, 'saved', $unsubAll
            ? 'You are unsubscribed from everything. Changes take effect within about 15 minutes.'
            : 'Saved! Your choices take effect within about 15 minutes.');
    }

    nl_reply(false, 'error', 'Unknown request.', 400);
} catch (Throwable $e) {
    error_log('newsletters: ' . $e->getMessage());
    nl_reply(false, 'error', 'Something went wrong on our end. Please try again soon.', 500);
}
