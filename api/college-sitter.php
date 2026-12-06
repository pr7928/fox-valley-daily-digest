<?php
/**
 * Public Home From College: Sitters Available endpoint (/community/#home-from-college). Paul, Dec. 6, 2026 (t813u).
 * post    : a college student (18+) lists THEMSELVES with services and availability windows. HELD for Paul's review.
 * relay   : a family contacts the student privately by email.
 * manage  : the student's private link: edit (goes back to review) or remove (deleted).
 * report  : a reader flags a listing (back on hold at once).
 */
declare(strict_types=1);
@include_once __DIR__ . '/ntfy-lib.php';
require __DIR__ . '/college-sitter-lib.php';
require_once __DIR__ . '/legal-consent.php';

function cs_h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function cs_page(string $title, string $bodyHtml, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>' . cs_h($title) . ' · Fox Valley Daily Digest</title>'
        . '<link rel="icon" href="/images/favicon.svg" type="image/svg+xml"><link rel="stylesheet" href="/css/styles.css?v=' . (int)@filemtime(dirname(__DIR__) . '/css/styles.css') . '">'
        . '<link rel="stylesheet" href="/css/babysitter.css?v=' . (int)@filemtime(dirname(__DIR__) . '/css/babysitter.css') . '"></head>'
        . '<body class="submit-page"><main id="main" class="section section--cream section--first"><div class="wrap submit-result bs-result">'
        . '<p class="section__kicker">Home From College</p><h1 class="today-title">' . cs_h($title) . '</h1>' . $bodyHtml
        . '<p class="submit-result__links"><a class="btn btn--gold" href="/community/#home-from-college">Back to Home From College</a> <a href="/">Home</a></p></div></main></body></html>';
    exit;
}

function cs_done(bool $ok, string $state, string $message, int $code = 200, array $extra = []): void {
    if ($ok) { if (function_exists('ntfy_submission')) { ntfy_submission(isset($_POST['relay_id']) ? 'College sitter message' : 'College sitter listing', $state, ['title_keys' => [], 'town_keys' => ['city'], 'url' => '/community/#home-from-college']); } }
    if (poll_wants_json()) {
        poll_json(['ok' => $ok, 'state' => $state, 'message' => $message] + $extra, $ok ? 200 : $code);
    }
    $x = '';
    if (!empty($extra['manage_url'])) {
        $x = '<p class="submit-result__msg">Save this private link. It is the only way to edit or remove your listing:<br><a href="'
            . cs_h((string)$extra['manage_url']) . '">' . cs_h((string)$extra['manage_url']) . '</a></p>';
    }
    cs_page($ok ? 'Thank You!' : 'Please Check Your Form', '<p class="submit-result__msg">' . cs_h($message) . '</p>' . $x
        . ($ok ? '' : '<p class="submit-result__hint">Tip: use your browser’s Back button to keep what you typed.</p>'), $ok ? 200 : $code);
}

function cs_token(string $raw): string {
    return preg_replace('/[^a-f0-9]/', '', strtolower($raw)) ?? '';
}

function cs_letters(string $raw, int $max): string {
    $v = submit_clean($raw, $max);
    return trim(preg_replace('/[^\p{L}\p{M}\s\'’.-]/u', '', $v) ?? '');
}

/** College name: letters, digits and a few separators only. */
function cs_college(string $raw): string {
    $v = submit_clean($raw, 90);
    return mb_substr(trim(preg_replace('/[^\p{L}\p{M}\p{N}\s\'’.,&()\-]/u', '', $v) ?? ''), 0, 80);
}

/** Fields shared by a new post and an edit. Returns [fields, error|null]. */
function cs_read_details(): array {
    $svc = cs_read_services();
    if (!$svc) return [[], 'Please choose at least one service: babysitting, nanny, pet sitting or dog walking.'];
    $blurb = submit_clean((string)($_POST['blurb'] ?? ''), CS_BLURB_MAX + 50);
    if (mb_strlen($blurb) < CS_BLURB_MIN || mb_strlen($blurb) > CS_BLURB_MAX) return [[], 'Please write a short blurb of ' . CS_BLURB_MIN . ' to ' . CS_BLURB_MAX . ' characters.'];
    [$win, $err] = cs_read_windows();
    if ($err) return [[], $err];
    return [['services' => implode(',', $svc), 'blurb' => $blurb, 'windows' => $win], null];
}

$method = $_SERVER['REQUEST_METHOD'] ?? '';
$action = (string)($_POST['action'] ?? $_GET['action'] ?? 'post');

try {
    $pdo = poll_db();
    cs_init_schema($pdo);
} catch (Throwable $e) {
    cs_done(false, 'error', 'This is unavailable right now. Please try again shortly.', 503);
}

/* ---------------- manage (the student's private link) ---------------- */
if ($action === 'manage') {
    $id = (int)($_REQUEST['id'] ?? 0);
    $tok = cs_token((string)($_REQUEST['t'] ?? ''));
    $st = $pdo->prepare('SELECT * FROM college_sitters WHERE id = ?');
    $st->execute([$id]);
    $l = $st->fetch(PDO::FETCH_ASSOC);
    if (!$l || $tok === '' || !hash_equals((string)$l['owner_token'], hash('sha256', $tok))) {
        cs_page('That Link Is Not Valid', '<p class="submit-result__msg">This private link is not valid, or the listing was already removed. If you need help, email the Digest and we’ll take care of it.</p>', 403);
    }
    $note = '';
    if ($method === 'POST') {
        if (!poll_origin_ok()) cs_done(false, 'error', 'Invalid request.', 403);
        $op = (string)($_POST['op'] ?? '');
        try {
            if ($op === 'remove') {
                cs_delete_listing($pdo, $id);
                cs_write_json($pdo);
                cs_page('Listing Removed', '<p class="submit-result__msg">Your listing and the messages sent about it have been deleted. Thank you.</p>');
            } elseif ($op === 'edit') {
                [$f, $err] = cs_read_details();
                if ($err) {
                    $note = $err;
                } else {
                    $why = cs_screen([(string)$l['first_name'], (string)$l['college'], $f['blurb']]);
                    $first = $f['windows'][0]['start'];
                    $last = max(array_column($f['windows'], 'end'));
                    $pdo->prepare("UPDATE college_sitters SET services = ?, blurb = ?, windows = ?, first_start = ?, last_end = ?, expires_at = ?, status = 'held', hold_reason = ? WHERE id = ?")
                        ->execute([$f['services'], $f['blurb'], json_encode($f['windows']), $first, $last, $last . ' 23:59:59', mb_substr('edited by student' . ($why ? ': ' . implode(', ', $why) : ''), 0, 250), $id]);
                    cs_write_json($pdo);
                    $note = 'Saved. Your changes will appear after a quick review.';
                }
            }
        } catch (Throwable $e) {
            error_log('college sitter manage failed: ' . get_class($e));
            $note = 'That could not be saved just now. Please try again shortly.';
        }
        $st->execute([$id]);
        $l = $st->fetch(PDO::FETCH_ASSOC) ?: $l;
    }
    $hidden = '<input type="hidden" name="action" value="manage"><input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="t" value="' . cs_h($tok) . '">';
    $statusTxt = ['published' => 'live on the Community Board', 'held' => 'waiting for a quick review by the editor', 'expired' => 'expired'][(string)$l['status']] ?? cs_h((string)$l['status']);
    $html = ($note !== '' ? '<p class="submit-result__msg"><strong>' . cs_h($note) . '</strong></p>' : '')
        . '<p class="submit-result__msg">Your listing (' . cs_h((string)$l['first_name']) . ', ' . cs_h(NB_CITIES[(string)$l['city']] ?? '') . ') is ' . $statusTxt . '. It stays up until your last availability window ends on '
        . cs_h(date('F j, Y', strtotime((string)$l['last_end']))) . '.</p>';
    $have = array_flip(explode(',', (string)$l['services']));
    $sv = '';
    foreach (CS_SERVICES as $k => $v) {
        $sv .= '<label class="bs-check"><input type="checkbox" name="services[]" value="' . $k . '"' . (isset($have[$k]) ? ' checked' : '') . '> ' . cs_h($v) . '</label>';
    }
    $wins = json_decode((string)$l['windows'], true);
    $wins = is_array($wins) && $wins ? $wins : [['start' => '', 'end' => '', 'label' => '']];
    $wins = array_slice($wins, 0, CS_MAX_WINDOWS);
    while (count($wins) < CS_MAX_WINDOWS && count($wins) < 3) { $wins[] = ['start' => '', 'end' => '', 'label' => '']; }
    $wr = '';
    foreach ($wins as $w) {
        $opts = '';
        foreach (CS_LABELS as $k => $v) { $opts .= '<option value="' . $k . '"' . (($w['label'] ?? '') === $k ? ' selected' : '') . '>' . ($v === '' ? 'No label' : $v) . '</option>'; }
        $wr .= '<div class="cs-win"><label><span>Break</span><select name="win_label[]">' . $opts . '</select></label>'
            . '<label><span>First Day</span><input type="date" name="win_start[]" value="' . cs_h((string)$w['start']) . '"></label>'
            . '<label><span>Last Day</span><input type="date" name="win_end[]" value="' . cs_h((string)$w['end']) . '"></label></div>';
    }
    $html .= '<h2>Edit Your Listing</h2><form method="post" action="/api/college-sitter.php" class="nb-form">' . $hidden . '<input type="hidden" name="op" value="edit">'
        . '<fieldset class="bs-fieldset"><legend>Services</legend><div class="bs-checks">' . $sv . '</div></fieldset>'
        . '<fieldset class="bs-fieldset"><legend>Availability Windows</legend><p class="nb-hint">Dates when you can be hired. Leave unused rows empty.</p><div class="cs-wins">' . $wr . '</div></fieldset>'
        . '<div class="field"><label for="cs-edit-blurb">Short Blurb</label><textarea id="cs-edit-blurb" name="blurb" rows="4" maxlength="300" required>' . cs_h((string)$l['blurb']) . '</textarea></div>'
        . '<button class="btn btn--gold" type="submit">Save Changes</button></form>'
        . '<h2>Remove Your Listing</h2>'
        . '<form method="post" action="/api/college-sitter.php" style="margin:.6rem 0" onsubmit="return confirm(\'Delete this listing and its messages?\')">' . $hidden . '<input type="hidden" name="op" value="remove"><button class="btn" type="submit">Remove My Listing</button></form>';
    cs_page('Manage Your Home From College Listing', $html);
}

/* ---------------- everything below is a POST ---------------- */
if ($method !== 'POST') {
    if (poll_wants_json()) poll_json(['ok' => false, 'error' => 'POST required'], 405);
    header('Location: /community/#home-from-college', true, 303);
    exit;
}
if (!poll_origin_ok()) cs_done(false, 'error', 'Invalid request.', 403);

/* Report a listing: back on hold right away. */
$reportId = (int)($_POST['report_id'] ?? 0);
if ($reportId > 0) {
    try {
        if (!poll_rate_limit($pdo, poll_hmac(poll_client_ip(), 'cs-report'), 8, 3600)) {
            cs_done(false, 'error', 'You’ve sent several reports in a short time. Please wait a bit and try again.', 429);
        }
        $pdo->prepare("UPDATE college_sitters SET report_count = report_count + 1, status = 'held', hold_reason = 'reported by a reader' WHERE id = ? AND status = 'published'")->execute([$reportId]);
        cs_write_json($pdo);
    } catch (Throwable $e) {
        error_log('college sitter report failed: ' . get_class($e));
    }
    cs_done(true, 'reported', 'Thanks. This listing is hidden while we review it.');
}

/* ---------------- relay: a family contacts the student ---------------- */
$relayId = (int)($_POST['relay_id'] ?? 0);
if ($relayId > 0) {
    if (trim((string)($_POST['website'] ?? '')) !== '') cs_done(true, 'relayed', 'Thanks! Your message was received.');
    if (!legal_consent_accepted()) cs_done(false, 'error', LEGAL_AGREE_ERROR, 400);
    $name = cs_letters((string)($_POST['name'] ?? ''), 60);
    $city = strtolower(trim((string)($_POST['city'] ?? '')));
    $contact = submit_clean((string)($_POST['contact'] ?? ''), 254);
    $msg = submit_clean((string)($_POST['message'] ?? ''), CS_MSG_MAX);
    if (mb_strlen($name) < 2) cs_done(false, 'error', 'Please enter your name.', 400);
    if (!isset(BS_CITIES[$city])) cs_done(false, 'error', 'Please choose your town: Batavia, Geneva, or St. Charles.', 400);
    $isEmail = (bool)filter_var($contact, FILTER_VALIDATE_EMAIL);
    if (mb_strlen($contact) < 7 || (!$isEmail && nb_normalize_phone($contact) === null) || preg_match('/[\r\n]/', $contact)) {
        cs_done(false, 'error', 'Please enter an email address or 10-digit phone number so the student can reach you. It is shared only with them.', 400);
    }
    if (mb_strlen($msg) < 10) cs_done(false, 'error', 'Please write a short message to the student.', 400);
    try {
        $ipHash = poll_hmac(poll_client_ip(), 'cs-relay');
        if (!poll_rate_limit($pdo, $ipHash, 6, 3600)) cs_done(false, 'error', 'You’ve sent several messages in a short time. Please wait a bit and try again.', 429);
        $st = $pdo->prepare("SELECT id FROM college_sitters WHERE id = ? AND status = 'published' AND last_end >= ?");
        $st->execute([$relayId, cs_today()]);
        if (!$st->fetchColumn()) cs_done(false, 'error', 'That listing is no longer on the board.', 404);
        $cnt = $pdo->prepare('SELECT COUNT(*) FROM college_messages WHERE listing_id = ? AND created_at >= (NOW() - INTERVAL 1 DAY)');
        $cnt->execute([$relayId]);
        if ((int)$cnt->fetchColumn() >= 5) cs_done(false, 'error', 'This student has received several messages today. Please try again tomorrow.', 429);
        $why = hn_screen([$name, $msg], false);
        $test = nb_is_test($msg) || nb_is_test($name) ? 1 : 0;
        $pdo->prepare('INSERT INTO college_messages (listing_id, sender_name, sender_city, sender_contact, message, relay_status, hold_reason, is_test, ip_hash) VALUES (?,?,?,?,?,?,?,?,?)')
            ->execute([$relayId, $name, $city, $contact, $msg, $why ? 'held' : 'queued', $why ? mb_substr(implode(', ', $why), 0, 250) : null, $test, $ipHash]);
        $mid = (int)$pdo->lastInsertId();
        legal_consent_record($pdo, 'college_sitter_relay', (string)$mid, $ipHash);
        cs_record_terms($pdo, 'college_messages', $mid, $ipHash, 'college_sitter_terms_relay');
        if ($why) cs_done(true, 'held', 'Thanks! We’ll take a quick look at your message before passing it along to the student.');
        $st = $pdo->prepare('SELECT * FROM college_messages WHERE id = ?');
        $st->execute([$mid]);
        $status = cs_deliver($pdo, $st->fetch(PDO::FETCH_ASSOC));
        $pdo->prepare('UPDATE college_messages SET relay_status = ? WHERE id = ?')->execute([$status, $mid]);
    } catch (Throwable $e) {
        error_log('college sitter relay failed: ' . get_class($e));
        cs_done(false, 'error', 'Your message could not be sent just now. Please try again shortly.', 500);
    }
    cs_done(true, 'relayed', 'Your message was sent privately to the student, who will reach out to you if it’s a good fit. Please check references and meet first.');
}

/* ---------------- new listing (always held for review) ---------------- */
if (trim((string)($_POST['website'] ?? '')) !== '') cs_done(true, 'held', CS_HELD_MSG);
if (!legal_consent_accepted()) cs_done(false, 'error', LEGAL_AGREE_ERROR, 400);
if (!bs_checked('ack_adult')) cs_done(false, 'error', 'Please confirm you are 18 or older. This board is for adult college students.', 400);
$err = function (string $m): void { cs_done(false, 'error', $m, 400); };

$first = cs_letters((string)($_POST['first_name'] ?? ''), 30);
$first = preg_split('/\s+/u', $first)[0] ?? '';
if (mb_strlen($first) < 2) $err('Please enter your first name only (letters only).');
$city = strtolower(trim((string)($_POST['city'] ?? '')));
if (!isset(BS_CITIES[$city])) $err('Please choose a town: Batavia, Geneva, or St. Charles.');
$college = cs_college((string)($_POST['college'] ?? ''));
$email = trim((string)($_POST['email'] ?? ''));
if ($email === '' || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) $err('Please enter a valid email address. It stays private, and families’ messages are sent to it.');
[$f, $detailErr] = cs_read_details();
if ($detailErr) $err($detailErr);
$started = (int)($_POST['started'] ?? 0);
$tooFast = $started > 0 && (time() * 1000 - $started) < 3000;

try {
    $ip = poll_client_ip();
    $ipHash = poll_hmac($ip, 'college-sitter');
    if (!poll_rate_limit($pdo, poll_hmac($ip, 'college-sitter-rate'), 4, 3600)) {
        cs_done(false, 'error', 'You’ve sent several listings in a short time. Please wait a bit and try again.', 429);
    }
    $test = nb_is_test($f['blurb']) || nb_is_test($first) ? 1 : 0;
    $hadContact = nb_has_contact($f['blurb'] . ' ' . $college);
    $why = cs_screen([$first, $college, $f['blurb']]);
    if ($hadContact && !in_array('contact info in public text', $why, true)) $why[] = 'contact info in public text';
    if ($tooFast) $why[] = 'sent too fast';
    $reason = 'new college-sitter listing (always reviewed)' . ($why ? ': ' . implode(', ', array_unique($why)) : '');
    $token = bin2hex(random_bytes(16));
    $firstStart = $f['windows'][0]['start'];
    $lastEnd = max(array_column($f['windows'], 'end'));
    $pdo->prepare('INSERT INTO college_sitters (first_name, city, college, blurb, services, windows, first_start, last_end, email, owner_token, ip_hash, status, hold_reason, is_test, adult_ack, terms_version, expires_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$first, $city, $college, $f['blurb'], $f['services'], json_encode($f['windows']), $firstStart, $lastEnd, $email,
            hash('sha256', $token), $ipHash, 'held', mb_substr($reason, 0, 250), $test, 1, CS_TERMS_EFFECTIVE, $lastEnd . ' 23:59:59']);
    $id = (int)$pdo->lastInsertId();
    legal_consent_record($pdo, 'college_sitter', (string)$id, $ipHash);
    cs_record_terms($pdo, 'college_sitters', $id, $ipHash, 'college_sitter_terms');
    if (!$test) cs_queue_webhook($pdo, $id, $city);
    cs_done(true, 'held', CS_HELD_MSG, 200, ['id' => $id, 'manage_url' => BS_SITE . '/api/college-sitter.php?action=manage&id=' . $id . '&t=' . $token]);
} catch (Throwable $e) {
    error_log('college sitter post failed: ' . get_class($e) . ' ' . $e->getMessage());
    cs_done(false, 'error', 'Your listing could not be saved just now. Please try again shortly.', 500);
}
