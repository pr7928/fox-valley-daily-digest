<?php
/**
 * Public Need a Babysitter endpoint (/community/#need-a-babysitter). Paul, Dec. 4, 2026 (t635u).
 * post    : a parent/guardian (18+) lists their teen sitter (12-17). Every listing is HELD for Paul's review.
 * relay   : a family contacts the PARENT privately by email (never the minor).
 * manage  : the parent's private link: edit (goes back to review), renew (+90 days), remove (deleted).
 * report  : a reader flags a listing (back on hold at once). concern: "Report a Concern" form (stored for Paul).
 */
declare(strict_types=1);
@include_once __DIR__ . '/ntfy-lib.php';
require __DIR__ . '/babysitter-lib.php';
require_once __DIR__ . '/legal-consent.php';

function bs_h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function bs_page(string $title, string $bodyHtml, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>' . bs_h($title) . ' · Fox Valley Daily Digest</title>'
        . '<link rel="icon" href="/images/favicon.svg" type="image/svg+xml"><link rel="stylesheet" href="/css/styles.css?v=' . (int)@filemtime(dirname(__DIR__) . '/css/styles.css') . '">'
        . '<link rel="stylesheet" href="/css/babysitter.css?v=' . (int)@filemtime(dirname(__DIR__) . '/css/babysitter.css') . '"></head>'
        . '<body class="submit-page"><main id="main" class="section section--cream section--first"><div class="wrap submit-result bs-result">'
        . '<p class="section__kicker">Need a Babysitter or Nanny?</p><h1 class="today-title">' . bs_h($title) . '</h1>' . $bodyHtml
        . '<p class="submit-result__links"><a class="btn btn--gold" href="/community/#need-a-babysitter">Back to Babysitters &amp; Nannies</a> <a href="/">Home</a></p></div></main></body></html>';
    exit;
}

function bs_done(bool $ok, string $state, string $message, int $code = 200, array $extra = []): void {
    if ($ok) { if (function_exists('ntfy_submission')) { ntfy_submission(isset($_POST['relay_id']) ? 'Babysitter message' : (isset($_POST['concern']) ? 'Babysitter safety concern' : 'Babysitter listing'), $state, ['title_keys' => [], 'town_keys' => ['city'], 'url' => '/community/#need-a-babysitter']); } }
    if (poll_wants_json()) {
        poll_json(['ok' => $ok, 'state' => $state, 'message' => $message] + $extra, $ok ? 200 : $code);
    }
    $x = '';
    if (!empty($extra['manage_url'])) {
        $x = '<p class="submit-result__msg">Save this private link. It is the only way to edit, renew or remove your listing:<br><a href="'
            . bs_h((string)$extra['manage_url']) . '">' . bs_h((string)$extra['manage_url']) . '</a></p>';
    }
    bs_page($ok ? 'Thank You!' : 'Please Check Your Form', '<p class="submit-result__msg">' . bs_h($message) . '</p>' . $x
        . ($ok ? '' : '<p class="submit-result__hint">Tip: use your browser’s Back button to keep what you typed.</p>'), $ok ? 200 : $code);
}

function bs_token(string $raw): string {
    return preg_replace('/[^a-f0-9]/', '', strtolower($raw)) ?? '';
}

function bs_letters(string $raw, int $max): string {
    $v = submit_clean($raw, $max);
    return trim(preg_replace('/[^\p{L}\p{M}\s\'’.-]/u', '', $v) ?? '');
}

/** Validate the sitter detail fields shared by new posts and edits. Returns [fields, error|null]. */
function bs_read_details(): array {
    $avail = bs_pick('availability', BS_AVAIL);
    $certs = bs_pick('certs', BS_CERTS);
    $exp = submit_clean((string)($_POST['experience'] ?? ''), BS_MSG_MAX + 50);
    if (!$avail) return [[], 'Please choose at least one time the sitter is generally available.'];
    if (mb_strlen($exp) < 20 || mb_strlen($exp) > BS_MSG_MAX) return [[], 'Please describe the sitter’s experience in 20 to 500 characters.'];
    return [['availability' => implode(',', $avail), 'certs' => implode(',', $certs), 'experience' => $exp], null];
}

$method = $_SERVER['REQUEST_METHOD'] ?? '';
$action = (string)($_POST['action'] ?? $_GET['action'] ?? 'post');

try {
    $pdo = poll_db();
    bs_init_schema($pdo);
} catch (Throwable $e) {
    bs_done(false, 'error', 'This is unavailable right now. Please try again shortly.', 503);
}

/* ---------------- manage (parent's private link) ---------------- */
if ($action === 'manage') {
    $id = (int)($_REQUEST['id'] ?? 0);
    $tok = bs_token((string)($_REQUEST['t'] ?? ''));
    $st = $pdo->prepare('SELECT * FROM babysitter_listings WHERE id = ?');
    $st->execute([$id]);
    $l = $st->fetch(PDO::FETCH_ASSOC);
    if (!$l || $tok === '' || !hash_equals((string)$l['owner_token'], hash('sha256', $tok))) {
        bs_page('That Link Is Not Valid', '<p class="submit-result__msg">This private link is not valid, or the listing was already removed. If you need help, email the Digest and we’ll take care of it.</p>', 403);
    }
    $note = '';
    if ($method === 'POST') {
        if (!poll_origin_ok()) bs_done(false, 'error', 'Invalid request.', 403);
        $op = (string)($_POST['op'] ?? '');
        try {
            if ($op === 'remove') {
                bs_delete_listing($pdo, $id);
                bs_write_json($pdo);
                bs_page('Listing Removed', '<p class="submit-result__msg">Your listing and the messages sent about it have been deleted. Thank you.</p>');
            } elseif ($op === 'renew' && in_array((string)$l['status'], ['published', 'held', 'expired'], true)) {
                $exp = bs_ts(poll_now()->modify('+' . BS_DAYS . ' days'));
                $next = (string)$l['status'] === 'expired' ? 'held' : (string)$l['status'];
                $pdo->prepare('UPDATE babysitter_listings SET expires_at = ?, status = ? WHERE id = ?')->execute([$exp, $next, $id]);
                bs_write_json($pdo);
                $note = 'Renewed. Your listing now runs until ' . date('F j, Y', strtotime($exp)) . ($next === 'held' ? ', after a quick review.' : '.');
            } elseif ($op === 'edit') {
                [$f, $err] = bs_read_details();
                if ($err) {
                    $note = $err;
                } else {
                    $why = bs_screen([(string)$l['sitter_first'], $f['experience']]);
                    $pdo->prepare("UPDATE babysitter_listings SET availability = ?, certs = ?, experience = ?, status = 'held', hold_reason = ? WHERE id = ?")
                        ->execute([$f['availability'], $f['certs'], $f['experience'], mb_substr('edited by parent' . ($why ? ': ' . implode(', ', $why) : ''), 0, 250), $id]);
                    bs_write_json($pdo);
                    $note = 'Saved. Your changes will appear after a quick review.';
                }
            }
        } catch (Throwable $e) {
            error_log('babysitter manage failed: ' . get_class($e));
            $note = 'That could not be saved just now. Please try again shortly.';
        }
        $st->execute([$id]);
        $l = $st->fetch(PDO::FETCH_ASSOC) ?: $l;
    }
    $hidden = '<input type="hidden" name="action" value="manage"><input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="t" value="' . bs_h($tok) . '">';
    $statusTxt = ['published' => 'live on the Community Board', 'held' => 'waiting for a quick review by the editor', 'expired' => 'expired'][(string)$l['status']] ?? bs_h((string)$l['status']);
    $html = ($note !== '' ? '<p class="submit-result__msg"><strong>' . bs_h($note) . '</strong></p>' : '')
        . '<p class="submit-result__msg">Your listing for <strong>' . bs_h(bs_sitter_label($l)) . '</strong> (' . (int)$l['sitter_age'] . ', '
        . bs_h(NB_CITIES[(string)$l['city']] ?? '') . ') is ' . $statusTxt . '. It runs until ' . bs_h(date('F j, Y', strtotime((string)$l['expires_at']))) . '.</p>';
    $have = array_flip(explode(',', (string)$l['availability']));
    $haveC = array_flip(explode(',', (string)$l['certs']));
    $av = '';
    foreach (BS_AVAIL as $k => $v) {
        $av .= '<label class="bs-check"><input type="checkbox" name="availability[]" value="' . $k . '"' . (isset($have[$k]) ? ' checked' : '') . '> ' . bs_h($v) . '</label>';
    }
    $ce = '';
    foreach (BS_CERTS as $k => $v) {
        $ce .= '<label class="bs-check"><input type="checkbox" name="certs[]" value="' . $k . '"' . (isset($haveC[$k]) ? ' checked' : '') . '> ' . bs_h($v) . '</label>';
    }
    $html .= '<h2>Edit Your Listing</h2><form method="post" action="/api/babysitter.php" class="nb-form">' . $hidden . '<input type="hidden" name="op" value="edit">'
        . '<fieldset class="bs-fieldset"><legend>General Availability</legend><div class="bs-checks">' . $av . '</div></fieldset>'
        . '<fieldset class="bs-fieldset"><legend>Courses and Certifications (Optional)</legend><div class="bs-checks">' . $ce . '</div></fieldset>'
        . '<div class="field"><label for="bs-edit-exp">Experience</label><textarea id="bs-edit-exp" name="experience" rows="4" maxlength="500" required>' . bs_h((string)$l['experience']) . '</textarea></div>'
        . '<button class="btn btn--gold" type="submit">Save Changes</button></form>'
        . '<h2>Renew or Remove</h2>'
        . '<form method="post" action="/api/babysitter.php" style="margin:.6rem 0">' . $hidden . '<input type="hidden" name="op" value="renew"><button class="btn" type="submit">Renew for 90 Days</button></form>'
        . '<form method="post" action="/api/babysitter.php" style="margin:.6rem 0" onsubmit="return confirm(\'Delete this listing and its messages?\')">' . $hidden . '<input type="hidden" name="op" value="remove"><button class="btn" type="submit">Remove My Listing</button></form>';
    bs_page('Manage Your Babysitter Listing', $html);
}

/* ---------------- everything below is a POST ---------------- */
if ($method !== 'POST') {
    if (poll_wants_json()) poll_json(['ok' => false, 'error' => 'POST required'], 405);
    header('Location: /community/#need-a-babysitter', true, 303);
    exit;
}
if (!poll_origin_ok()) bs_done(false, 'error', 'Invalid request.', 403);

/* Report a listing: back on hold right away. */
$reportId = (int)($_POST['report_id'] ?? 0);
if ($reportId > 0) {
    try {
        if (!poll_rate_limit($pdo, poll_hmac(poll_client_ip(), 'bs-report'), 8, 3600)) {
            bs_done(false, 'error', 'You’ve sent several reports in a short time. Please wait a bit and try again.', 429);
        }
        $pdo->prepare("UPDATE babysitter_listings SET report_count = report_count + 1, status = 'held', hold_reason = 'reported by a reader' WHERE id = ? AND status = 'published'")->execute([$reportId]);
        bs_write_json($pdo);
    } catch (Throwable $e) {
        error_log('babysitter report failed: ' . get_class($e));
    }
    bs_done(true, 'reported', 'Thanks. This listing is hidden while we review it.');
}

/* Report a Concern (general). Stored for Paul; never published. */
if ($action === 'concern') {
    if (trim((string)($_POST['website'] ?? '')) !== '') bs_done(true, 'concern', 'Thank you. We received your concern.');
    if (!legal_consent_accepted()) bs_done(false, 'error', LEGAL_AGREE_ERROR, 400);
    $concern = submit_clean((string)($_POST['concern'] ?? ''), 1200);
    if (mb_strlen($concern) < 10) bs_done(false, 'error', 'Please describe your concern in a sentence or two.', 400);
    $lid = (int)($_POST['listing_id'] ?? 0);
    try {
        $ipHash = poll_hmac(poll_client_ip(), 'bs-concern');
        if (!poll_rate_limit($pdo, $ipHash, 6, 3600)) bs_done(false, 'error', 'Please wait a bit and try again.', 429);
        $name = bs_letters((string)($_POST['name'] ?? ''), 60);
        $contact = submit_clean((string)($_POST['contact'] ?? ''), 254);
        $pdo->prepare('INSERT INTO babysitter_concerns (listing_id, reporter_name, reporter_contact, concern, is_test, ip_hash) VALUES (?,?,?,?,?,?)')
            ->execute([$lid > 0 ? $lid : null, $name, $contact, $concern, bs_is_test($concern) ? 1 : 0, $ipHash]);
        if ($lid > 0) {
            $pdo->prepare("UPDATE babysitter_listings SET status = 'held', hold_reason = 'concern reported' WHERE id = ? AND status = 'published'")->execute([$lid]);
            bs_write_json($pdo);
        }
        if (!bs_is_test($concern)) {
            if (!function_exists('aal_webhook_boot')) {
                require_once __DIR__ . '/askalocal-lib.php';
            }
            aal_webhook_boot();
            $GLOBALS['aal_pending_webhooks'][] = ['event' => 'babysitter.concern', 'id' => (int)$pdo->lastInsertId()];
        }
    } catch (Throwable $e) {
        error_log('babysitter concern failed: ' . get_class($e));
        bs_done(false, 'error', 'That could not be sent just now. Please email us instead.', 500);
    }
    bs_done(true, 'concern', 'Thank you. The editor will review your concern promptly. If anyone is in danger, call 911 now.');
}

/* ---------------- relay: a family contacts the sitter's PARENT ---------------- */
$relayId = (int)($_POST['relay_id'] ?? 0);
if ($relayId > 0) {
    if (trim((string)($_POST['website'] ?? '')) !== '') bs_done(true, 'relayed', 'Thanks! Your message was received.');
    if (!legal_consent_accepted()) bs_done(false, 'error', LEGAL_AGREE_ERROR, 400);
    if (!bs_checked('bs_family_ack')) bs_done(false, 'error', BS_RELAY_ACK_ERROR, 400);
    $name = bs_letters((string)($_POST['name'] ?? ''), 60);
    $city = strtolower(trim((string)($_POST['city'] ?? '')));
    $contact = submit_clean((string)($_POST['contact'] ?? ''), 254);
    $msg = submit_clean((string)($_POST['message'] ?? ''), BS_MSG_MAX);
    if (mb_strlen($name) < 2) bs_done(false, 'error', 'Please enter your name.', 400);
    if (!isset(BS_CITIES[$city])) bs_done(false, 'error', 'Please choose your town: Batavia, Geneva, or St. Charles.', 400);
    $isEmail = (bool)filter_var($contact, FILTER_VALIDATE_EMAIL);
    if (mb_strlen($contact) < 7 || (!$isEmail && nb_normalize_phone($contact) === null) || preg_match('/[\r\n]/', $contact)) {
        bs_done(false, 'error', 'Please enter an email address or 10-digit phone number so the parent can reach you. It is shared only with them.', 400);
    }
    if (mb_strlen($msg) < 10) bs_done(false, 'error', 'Please write a short message to the parent.', 400);
    try {
        $ipHash = poll_hmac(poll_client_ip(), 'bs-relay');
        if (!poll_rate_limit($pdo, $ipHash, 6, 3600)) bs_done(false, 'error', 'You’ve sent several messages in a short time. Please wait a bit and try again.', 429);
        $st = $pdo->prepare("SELECT * FROM babysitter_listings WHERE id = ? AND status = 'published' AND expires_at >= ?");
        $st->execute([$relayId, bs_ts()]);
        if (!$st->fetch(PDO::FETCH_ASSOC)) bs_done(false, 'error', 'That listing is no longer on the board.', 404);
        $cnt = $pdo->prepare('SELECT COUNT(*) FROM babysitter_messages WHERE listing_id = ? AND created_at >= (NOW() - INTERVAL 1 DAY)');
        $cnt->execute([$relayId]);
        if ((int)$cnt->fetchColumn() >= 5) bs_done(false, 'error', 'This family has received several messages today. Please try again tomorrow.', 429);
        $why = hn_screen([$name, $msg], false);
        $test = bs_is_test($msg) || bs_is_test($name) ? 1 : 0;
        $pdo->prepare('INSERT INTO babysitter_messages (listing_id, sender_name, sender_city, sender_contact, message, relay_status, hold_reason, is_test, ip_hash) VALUES (?,?,?,?,?,?,?,?,?)')
            ->execute([$relayId, $name, $city, $contact, $msg, $why ? 'held' : 'queued', $why ? mb_substr(implode(', ', $why), 0, 250) : null, $test, $ipHash]);
        $mid = (int)$pdo->lastInsertId();
        legal_consent_record($pdo, 'babysitter_relay', (string)$mid, $ipHash);
        bs_record_terms($pdo, 'babysitter_messages', $mid, $ipHash, 'babysitter_terms_relay');
        if ($why) bs_done(true, 'held', 'Thanks! We’ll take a quick look at your message before passing it along to the parent.');
        $st = $pdo->prepare('SELECT * FROM babysitter_messages WHERE id = ?');
        $st->execute([$mid]);
        $status = bs_deliver($pdo, $st->fetch(PDO::FETCH_ASSOC));
        $pdo->prepare('UPDATE babysitter_messages SET relay_status = ? WHERE id = ?')->execute([$status, $mid]);
    } catch (Throwable $e) {
        error_log('babysitter relay failed: ' . get_class($e));
        bs_done(false, 'error', 'Your message could not be sent just now. Please try again shortly.', 500);
    }
    bs_done(true, 'relayed', 'Your message was sent privately to the sitter’s parent or guardian, who will reach out to you if it’s a good fit. Please meet the parent first.');
}

/* ---------------- new listing (always held for review) ---------------- */
if (trim((string)($_POST['website'] ?? '')) !== '') bs_done(true, 'held', BS_HELD_MSG);
if (!legal_consent_accepted()) bs_done(false, 'error', LEGAL_AGREE_ERROR, 400);
if (!bs_acks_ok()) bs_done(false, 'error', BS_ACK_ERROR, 400);
$err = function (string $m): void { bs_done(false, 'error', $m, 400); };

$parent = bs_letters((string)($_POST['parent_name'] ?? ''), 80);
if (mb_strlen($parent) < 3) $err('Please enter your full name (parent or guardian).');
$email = trim((string)($_POST['parent_email'] ?? ''));
if ($email === '' || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) $err('Please enter a valid email address. It stays private.');
$phone = nb_normalize_phone((string)($_POST['parent_phone'] ?? ''));
if ($phone === null) $err('Please enter a 10-digit phone number. It stays private.');
$rel = strtolower(trim((string)($_POST['relationship'] ?? '')));
if (!isset(BS_RELATIONSHIPS[$rel])) $err('Please choose your relationship to the sitter: Parent or Legal Guardian.');
$first = bs_letters((string)($_POST['sitter_first'] ?? ''), 30);
$first = preg_split('/\s+/u', $first)[0] ?? '';
if (mb_strlen($first) < 2) $err('Please enter the sitter’s first name only (letters only).');
$initial = strtoupper(preg_replace('/[^A-Za-z]/', '', (string)($_POST['sitter_initial'] ?? '')) ?? '');
if (strlen($initial) !== 1) $err('Please enter the first letter of the sitter’s last name only.');
$ageRaw = trim((string)($_POST['sitter_age'] ?? ''));
if (!preg_match('/^\d{1,2}$/', $ageRaw)) $err('Please enter the sitter’s age as a number.');
$age = (int)$ageRaw;
if ($age < BS_MIN_AGE) $err('Sitters must be at least 12 years old to be listed. Thank you for understanding.');
if ($age > BS_MAX_AGE) $err('This board is for teen sitters ages 12 to 17, listed by a parent or guardian.');
$city = strtolower(trim((string)($_POST['city'] ?? '')));
if (!isset(BS_CITIES[$city])) $err('Please choose a town: Batavia, Geneva, or St. Charles.');
[$f, $detailErr] = bs_read_details();
if ($detailErr) $err($detailErr);
$started = (int)($_POST['started'] ?? 0);
$tooFast = $started > 0 && (time() * 1000 - $started) < 3000;

try {
    $ip = poll_client_ip();
    $ipHash = poll_hmac($ip, 'babysitter');
    if (!poll_rate_limit($pdo, poll_hmac($ip, 'babysitter-rate'), 4, 3600)) {
        bs_done(false, 'error', 'You’ve sent several listings in a short time. Please wait a bit and try again.', 429);
    }
    $test = bs_is_test($f['experience']) || bs_is_test($parent) ? 1 : 0;
    $hadContact = nb_has_contact($f['experience']);
    $why = bs_screen([$first, $f['experience']]);
    if ($hadContact && !in_array('contact info in public text', $why, true)) $why[] = 'contact info in public text';
    if ($tooFast) $why[] = 'sent too fast';
    $reason = 'new listing (minor: always reviewed)' . ($why ? ': ' . implode(', ', array_unique($why)) : '');
    $token = bin2hex(random_bytes(16));
    $acks = implode(',', array_keys(BS_ACKS));
    $pdo->prepare('INSERT INTO babysitter_listings (parent_name, parent_email, parent_phone, relationship, sitter_first, sitter_initial, sitter_age, city, availability, experience, certs, owner_token, ip_hash, status, hold_reason, is_test, acks, terms_version, expires_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$parent, $email, $phone, $rel, $first, $initial, $age, $city, $f['availability'], $f['experience'], $f['certs'],
            hash('sha256', $token), $ipHash, 'held', mb_substr($reason, 0, 250), $test, $acks, BS_TERMS_EFFECTIVE, bs_ts(poll_now()->modify('+' . BS_DAYS . ' days'))]);
    $id = (int)$pdo->lastInsertId();
    legal_consent_record($pdo, 'babysitter', (string)$id, $ipHash);
    bs_record_terms($pdo, 'babysitter_listings', $id, $ipHash, 'babysitter_terms');
    if (!$test) bs_queue_webhook($pdo, $id, $city);
    bs_done(true, 'held', BS_HELD_MSG, 200, ['id' => $id, 'manage_url' => BS_SITE . '/api/babysitter.php?action=manage&id=' . $id . '&t=' . $token]);
} catch (Throwable $e) {
    error_log('babysitter post failed: ' . get_class($e) . ' ' . $e->getMessage());
    bs_done(false, 'error', 'Your listing could not be saved just now. Please try again shortly.', 500);
}
