<?php
/**
 * Public "Submit an event or tip" endpoint.
 * Clean submissions publish as a line item on the chosen section page;
 * anything that trips the spam screen is held for review. No email is sent.
 */
declare(strict_types=1);
@include_once __DIR__ . '/ntfy-lib.php';
require __DIR__ . '/submit-lib.php';
require_once __DIR__ . '/legal-consent.php';

function submit_h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Finish the request: JSON for the enhanced form, a small HTML page for no-JS posts. */
function submit_done(bool $ok, string $state, string $message, string $section = '', int $code = 200, array $extra = []): void {
    $page = ($section !== '' && isset(SUBMIT_SECTIONS[$section])) ? SUBMIT_SECTIONS[$section] : null;
    if ($ok) { if (function_exists('ntfy_submission')) { ntfy_submission('Event/Tip', $state, ['url' => $page[1] ?? '/submit/', 'title_keys' => ['title']]); } }
    $payload = array_merge([
        'ok' => $ok,
        'state' => $state,
        'message' => $message,
        'section' => $section,
        'section_title' => $page[0] ?? '',
        'section_url' => $page[1] ?? '',
    ], $extra);
    if (poll_wants_json()) {
        poll_json($payload, $ok ? 200 : $code);
    }
    http_response_code($ok ? 200 : $code);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    $title = $ok ? ($state === 'published' ? 'Posted — thank you!' : 'Received — thank you!') : 'Please check your submission';
    $links = '<a class="btn btn--gold" href="/submit/">' . ($ok ? 'Submit another' : 'Go back to the form') . '</a>';
    if ($ok && $state === 'published') {
        $see = '';
        if (!empty($extra['map_url'])) {
            $see .= '<a class="btn btn--gold" href="' . submit_h((string)$extra['map_url']) . '">See it on the Events Map</a> ';
        }
        if ($page) {
            $see .= '<a class="btn btn--gold" href="' . submit_h($page[1]) . '#community">See it on ' . submit_h($page[0]) . '</a> ';
        }
        $links = $see . $links;
    }
    $back = $ok ? '' : '<p class="submit-result__hint">Tip: use your browser’s Back button to keep what you typed.</p>';
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>' . submit_h($title) . ' · Fox Valley Daily Digest</title>'
        . '<link rel="icon" href="/images/favicon.svg" type="image/svg+xml"><link rel="stylesheet" href="/css/styles.css?v=' . (int)@filemtime(dirname(__DIR__) . '/css/styles.css') . '"></head>'
        . '<body class="submit-page"><main id="main" class="section section--cream section--first"><div class="wrap submit-result">'
        . '<p class="section__kicker">Fox Valley Daily Digest</p><h1 class="today-title">' . submit_h($title) . '</h1>'
        . '<p class="submit-result__msg">' . submit_h($message) . '</p>' . $back
        . '<p class="submit-result__links">' . $links . ' <a href="/">Home</a></p></div></main></body></html>';
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    if (poll_wants_json()) {
        poll_json(['ok' => false, 'error' => 'POST required'], 405);
    }
    header('Location: /submit/', true, 303);
    exit;
}
if (!poll_origin_ok()) {
    submit_done(false, 'error', 'Invalid request.', '', 403);
}

$heldMsg = 'Thanks! We received your submission. It needs a quick review before it appears on the site.';

// Honeypot: pretend success, store nothing.
if (trim((string)($_POST['website'] ?? '')) !== '') {
    submit_done(true, 'held', $heldMsg);
}

$kind = strtolower(trim((string)($_POST['kind'] ?? '')));
$section = strtolower(trim((string)($_POST['section'] ?? '')));
$city = strtolower(trim((string)($_POST['city'] ?? '')));
$title = submit_clean((string)($_POST['title'] ?? ''), 200);
$rawWhen = trim((string)($_POST['starts'] ?? ''));
$location = submit_clean((string)($_POST['location'] ?? ''), 200);
$desc = submit_clean((string)($_POST['description'] ?? ''), 2000);
$link = trim((string)($_POST['link'] ?? ''));
$org = submit_clean((string)($_POST['org'] ?? ''), 200);
$contact = submit_clean((string)($_POST['contact_name'] ?? ''), 200);
$email = trim((string)($_POST['email'] ?? ''));

$err = function (string $m) use ($section): void { submit_done(false, 'error', $m, $section, 400); };
if (!legal_consent_accepted()) $err(LEGAL_AGREE_ERROR);
if (!isset(SUBMIT_KINDS[$kind])) $err('Please choose Event, Fundraiser, or News tip.');
if (!isset(SUBMIT_SECTIONS[$section])) $err('Please choose where this should be posted.');
if (!isset(SUBMIT_CITIES[$city])) $err('Please choose a city.');
if (mb_strlen($title) < 4 || mb_strlen($title) > 120) $err('Please enter a title between 4 and 120 characters.');
if ($desc === '' || mb_strlen($desc) > SUBMIT_DESC_MAX) $err('Please enter a short description of 400 characters or fewer.');
if (mb_strlen($location) > 150) $err('Please keep the location under 150 characters.');
if ($org === '' || mb_strlen($org) > 100) $err('Please enter your organization or business name (100 characters or fewer).');
if ($contact === '' || mb_strlen($contact) > 80) $err('Please enter a contact name.');
if ($email === '' || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) $err('Please enter a valid email address. It stays private.');

$startsAt = null;
if ($rawWhen !== '') {
    $tz = new DateTimeZone(POLL_TZ);
    $startsAt = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $rawWhen, $tz)
        ?: DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', $rawWhen, $tz)
        ?: DateTimeImmutable::createFromFormat('!Y-m-d', $rawWhen, $tz);
    if (!$startsAt) $err('Please enter the date and time like 2026-12-12 7:00 PM.');
}
if ($startsAt === null && $kind !== 'tip') $err('Please enter the date and time of the ' . strtolower(SUBMIT_KINDS[$kind]) . '.');
if ($link !== '') {
    if (!preg_match('~^https?://~i', $link)) {
        $link = 'https://' . $link;
    }
    $scheme = strtolower((string)parse_url($link, PHP_URL_SCHEME));
    $host = (string)parse_url($link, PHP_URL_HOST);
    if (strlen($link) > 400 || !filter_var($link, FILTER_VALIDATE_URL) || !in_array($scheme, ['http', 'https'], true) || !str_contains($host, '.')) {
        $err('That link does not look like a web address. Leave it blank, or try again.');
    }
}

$post = [
    'kind' => $kind, 'section' => $section, 'city' => $city, 'title' => $title,
    'title_key' => submit_title_key($title), 'starts_at' => $startsAt, 'location' => $location,
    'description' => $desc, 'link' => $link, 'org' => $org,
];

try {
    $pdo = poll_db();
    submit_init_schema($pdo);
    $ip = poll_client_ip();
    $ipHash = poll_hmac($ip, 'submit');
    if (!poll_rate_limit($pdo, poll_hmac($ip, 'submit-rate'), 5, 3600)) {
        submit_done(false, 'error', 'You’ve sent several submissions in a short time. Please wait a bit and try again.', $section, 429);
    }
    $dup = $pdo->prepare('SELECT status FROM community_posts WHERE ip_hash = ? AND title_key = ? AND created_at >= (NOW() - INTERVAL 7 DAY) LIMIT 1');
    $dup->execute([$ipHash, $post['title_key']]);
    $prev = $dup->fetchColumn();
    if ($prev !== false) {
        // Same sender, same title: don't store twice.
        if ($prev === 'published') {
            $extra = [];
            $msg = 'Thanks! This one is already posted on ' . SUBMIT_SECTIONS[$section][0] . '.';
            if ($kind === 'event') {
                $extra['map_url'] = '/events/';
                $extra['map_title'] = 'the Events Map';
                $msg = 'Thanks! This one is already on the Events Map and on ' . SUBMIT_SECTIONS[$section][0] . '.';
            }
            submit_done(true, 'published', $msg, $section, 200, $extra);
        }
        submit_done(true, 'held', $heldMsg, $section);
    }
    $now = poll_now();
    $reasons = submit_screen($pdo, $post, $now);
    $status = $reasons ? 'held' : 'published';
    $stmt = $pdo->prepare('INSERT INTO community_posts (kind, section, city, title, title_key, starts_at, location, description, link, org, contact_name, email, ip_hash, status, hold_reason) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $stmt->execute([
        $kind, $section, $city, $title, $post['title_key'],
        $startsAt ? $startsAt->format('Y-m-d H:i:s') : null,
        $location !== '' ? $location : null, $desc, $link !== '' ? $link : null,
        $org, $contact, $email, $ipHash, $status, $reasons ? mb_substr(implode(', ', $reasons), 0, 250) : null,
    ]);
    legal_consent_record($pdo, 'submit', (string)$pdo->lastInsertId(), $ipHash);
    if ($status === 'published') {
        try {
            submit_write_json($pdo);
        } catch (Throwable $e) {
            error_log('community.json write failed');
        }
        $newId = (int)$pdo->lastInsertId();
        $extra = [];
        $msg = 'Thanks! Your ' . strtolower(SUBMIT_KINDS[$kind]) . ' is now posted on ' . SUBMIT_SECTIONS[$section][0] . '.';
        if ($kind === 'event') {
            $extra['event_id'] = 'c' . $newId;
            $extra['map_url'] = '/events/#ev-c' . $newId;
            $extra['map_title'] = 'the Events Map';
            $msg = 'Thanks! Your event is now on the Events Map and on ' . SUBMIT_SECTIONS[$section][0] . '.';
        }
        submit_done(true, 'published', $msg, $section, 200, $extra);
    }
    submit_done(true, 'held', $heldMsg, $section);
} catch (Throwable $e) {
    error_log('submit failed: ' . get_class($e));
    submit_done(false, 'error', 'Your submission could not be saved just now. Please try again shortly.', $section, 500);
}
