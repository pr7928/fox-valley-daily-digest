<?php
/**
 * Instant alerts for the owner when someone submits something on the site.
 *
 * Since Dec 9, 2026 (Paul pt1211u) every alert goes out by E-MAIL to submit@foxvalleydailydigest.com (hard-coded,
 * forwarded by Hostinger to Paul's Gmail), and to the phone through Pushover once pushover.json is installed
 * outside public_html. ntfy is kept only as a fallback until then. See "Alert channels" at the bottom.
 *
 * Called by every public submission endpoint right after a submission is stored (see ntfy_submission()).
 *
 * Privacy: ntfy.sh is a public server, so an alert carries ONLY the kind of submission, the town if known, the
 * status (posted automatically / HELD for review / reported / rejected) and, for items that were posted
 * automatically, a short title with e-mail addresses, phone numbers, links, handles and street addresses removed.
 * Held, reported and rejected items never include any submitted text. Names, e-mails, phone numbers, addresses and
 * uploaded images are never sent.
 *
 * The topic (a long random string that acts as the password for the alert feed) lives in ntfy-topic.txt beside
 * polls-config.php, outside public_html. It is never in any public file. Without that file this library does nothing.
 *
 * Safety: the alert is sent AFTER the visitor's response has been delivered (fastcgi_finish_request /
 * litespeed_finish_request), with short timeouts. Every error is swallowed and logged with error_log().
 * Nothing in here can throw into, delay, or change a form submission.
 *
 * Flood control: more than NTFY_BURST_MAX alerts in NTFY_BURST_WINDOW seconds are collapsed into one summary
 * alert; the next alert after the burst is preceded by a "N more arrived" summary. Identical alerts inside
 * NTFY_DEDUPE_SECONDS are dropped.
 */
declare(strict_types=1);

const NTFY_SITE = 'https://foxvalleydailydigest.com';
const NTFY_DEFAULT_BASE = 'https://ntfy.sh';
const NTFY_BURST_MAX = 10;
const NTFY_BURST_WINDOW = 300;
const NTFY_DEDUPE_SECONDS = 60;
const NTFY_CONNECT_TIMEOUT_MS = 1500;
const NTFY_TIMEOUT_MS = 3000;
const NTFY_TOWNS = ['batavia' => 'Batavia', 'geneva' => 'Geneva', 'st-charles' => 'St. Charles'];

/** Candidate locations of a file that sits beside polls-config.php, never inside the web root. */
function ntfy_outside_paths(string $filename): array {
    $doc = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    $paths = [];
    if ($doc !== '') {
        $parent = dirname($doc);
        if ($parent !== '' && $parent !== '/' && $parent !== $doc) {
            $paths[] = $parent . '/' . $filename;
            $paths[] = $parent . '/private/' . $filename;
        }
    }
    $paths[] = '/home/box/.polls-secrets/' . $filename; // build box only, never deployed
    return $paths;
}

/** The secret topic, or '' when alerts are not set up (then everything below is a no-op). */
function ntfy_topic(): string {
    static $topic = null;
    if ($topic !== null) {
        return $topic;
    }
    $topic = '';
    foreach (ntfy_outside_paths('ntfy-topic.txt') as $path) {
        if (is_readable($path)) {
            $t = trim((string)@file_get_contents($path));
            if (preg_match('/^[A-Za-z0-9_-]{16,64}$/', $t)) {
                $topic = $t;
                break;
            }
        }
    }
    return $topic;
}

function ntfy_base(): string {
    $b = (string)(getenv('FVDD_NTFY_BASE') ?: '');   // test hook; never set on the web server
    return $b !== '' ? rtrim($b, '/') : NTFY_DEFAULT_BASE;
}

function ntfy_state_path(): string {
    foreach (ntfy_outside_paths('ntfy-topic.txt') as $path) {
        if (is_readable($path)) {
            $dir = dirname($path);
            if (is_writable($dir)) {
                return $dir . '/ntfy-state.json';
            }
        }
    }
    return rtrim(sys_get_temp_dir(), '/') . '/fvdd-ntfy-state.json';
}

function ntfy_log(string $msg): void {
    error_log('ntfy: ' . $msg);
}

/** Short, safe text for the public ntfy server: no e-mails, links, phone numbers, handles or street addresses. */
function ntfy_safe_text(string $s, int $max = 60): string {
    $s = strip_tags($s);
    $s = preg_replace('~https?://\S+|www\.\S+|\b[\w.+-]+@[\w-]+(\.[\w-]+)+\b~iu', ' ', $s) ?? '';
    $s = preg_replace('/(?<!\w)@\w+/u', ' ', $s) ?? '';
    $s = preg_replace('/\+?\(?\d[\d\s().-]{6,}\d/', ' ', $s) ?? '';
    $s = preg_replace('/\b\d{1,6}\s+(?:[NSEW]\.?\s+)?[A-Za-z0-9.\']+(?:\s+[A-Za-z0-9.\']+){0,2}\s+(?:st|street|ave|avenue|rd|road|blvd|boulevard|dr|drive|ln|lane|ct|court|way|pkwy|parkway|pl|place|cir|circle|trl|trail)\b\.?/iu', ' ', $s) ?? '';
    $s = preg_replace('/\(\s*\)/u', ' ', $s) ?? '';
    $s = trim((string)preg_replace('/[\x00-\x1F\x7F\s]+/u', ' ', $s));
    $s = trim((string)preg_replace('/\s+([,.;:])/u', '$1', $s), " ,;:-–");
    if (mb_strlen($s) > $max) {
        $s = rtrim(mb_substr($s, 0, $max - 1)) . '…';
    }
    return $s;
}

function ntfy_town_label(string $raw): string {
    $r = strtolower(trim($raw));
    if ($r === '') {
        return '';
    }
    if (preg_match('/st\.?[\s-]*charles/', $r)) {
        return 'St. Charles';
    }
    if (str_contains($r, 'batavia')) {
        return 'Batavia';
    }
    if (str_contains($r, 'geneva')) {
        return 'Geneva';
    }
    return '';
}

/** First recognisable town found in the POST fields named in $keys. */
function ntfy_post_town(array $keys): string {
    foreach ($keys as $k) {
        $v = $_POST[$k] ?? '';
        if (is_array($v)) {
            $v = implode(' ', array_map('strval', $v));
        }
        $t = ntfy_town_label((string)$v);
        if ($t !== '') {
            return $t;
        }
    }
    return '';
}

function ntfy_post_title(array $keys, int $max = 60): string {
    foreach ($keys as $k) {
        $v = $_POST[$k] ?? '';
        if (is_string($v) && trim($v) !== '') {
            $t = ntfy_safe_text($v, $max);
            if ($t !== '') {
                return $t;
            }
        }
    }
    return '';
}

/** Map an endpoint's state word to one of: posted, held, reported, received, rejected, or '' (do not alert). */
function ntfy_map_state(string $state): string {
    $s = strtolower($state);
    return match (true) {
        in_array($s, ['published', 'posted', 'approved', 'live'], true) => 'posted',
        in_array($s, ['held', 'screening', 'flagged', 'hold'], true) => 'held',
        in_array($s, ['reported', 'concern'], true) => 'reported',
        in_array($s, ['rejected', 'declined', 'blocked'], true) => 'rejected',
        in_array($s, ['received', 'relayed', 'joined', 'claimed', 'new', 'queued', 'sent', 'ok', 'pending', 'subscribed'], true) => 'received',
        default => '',
    };
}

/** True when the request looks like a bot (honeypot filled or posted faster than a person can type). */
function ntfy_is_bot_post(): bool {
    foreach (['website', 'website_url', '_honey', 'hp_web', 'fax'] as $hp) {
        if (isset($_POST[$hp]) && is_string($_POST[$hp]) && trim($_POST[$hp]) !== '') {
            return true;
        }
    }
    $started = (int)($_POST['started'] ?? 0);
    return $started > 0 && (time() * 1000 - $started) < 3000;
}

/**
 * True for the site's own test submissions ("TEST:" / "[test]" text, or an @example.test style address): the
 * endpoints already treat these as is_test rows that never wake anything, so they do not buzz the owner's phone
 * either. The owner's verification script can force an alert by sending X-Ntfy-Verify (sha256 of the topic).
 */
function ntfy_is_test_post(): bool {
    $verify = (string)($_SERVER['HTTP_X_NTFY_VERIFY'] ?? '');
    if ($verify !== '' && ntfy_topic() !== '' && hash_equals(hash('sha256', ntfy_topic()), $verify)) {
        return false;
    }
    foreach ($_POST as $k => $v) {
        if (!is_string($v)) {
            continue;
        }
        if (preg_match('/^\s*(test:|\[test\])/i', $v)) {
            return true;
        }
        if (stripos((string)$k, 'email') !== false && preg_match('/@[^@\s]*\.test\s*$/i', trim($v))) {
            return true;
        }
    }
    return false;
}

/**
 * Queue one alert for a stored submission.
 *
 * @param string $kind   what was submitted, e.g. 'Shout-Out' or 'Local Deal'
 * @param string $state  the endpoint's own state word (published, held, received, reported, ...)
 * @param array  $o      optional: town (label), title (already chosen), title_keys (POST keys to read), town_keys,
 *                       url (site path or full URL the tap opens), force_status (posted|held|reported|received|rejected)
 */
function ntfy_submission(string $kind, string $state, array $o = []): void {
    try {
        // Dec 9, 2026: no longer depends on the ntfy topic; the e-mail channel (submit@) always runs.
        if (ntfy_is_bot_post() || ntfy_is_test_post()) {
            return;
        }
        $status = (string)($o['force_status'] ?? ntfy_map_state($state));
        if ($status === '') {
            return;
        }
        $town = (string)($o['town'] ?? '');
        if ($town === '') {
            $town = ntfy_post_town((array)($o['town_keys'] ?? ['city', 'town', 'towns']));
        }
        $title = '';
        if ($status === 'posted' || ($status === 'received' && !empty($o['title_on_received']))) {
            $title = isset($o['title']) ? ntfy_safe_text((string)$o['title']) : ntfy_post_title((array)($o['title_keys'] ?? ['title']));
        }
        ntfy_queue([
            'kind' => $kind, 'status' => $status, 'town' => $town, 'title' => $title,
            'url' => (string)($o['url'] ?? '/'),
        ]);
    } catch (Throwable $e) {
        ntfy_log('submission hook failed: ' . get_class($e));
    }
}

function ntfy_queue(array $alert): void {
    static $registered = false;
    $GLOBALS['ntfy_pending'][] = $alert;
    if (!$registered) {
        $registered = true;
        register_shutdown_function('ntfy_flush');
    }
}

/** Runs after the visitor has their response. Sends every queued alert, swallowing all errors. */
function ntfy_flush(): void {
    $queue = $GLOBALS['ntfy_pending'] ?? [];
    $GLOBALS['ntfy_pending'] = [];
    if (!$queue) {
        return;
    }
    try {
        @ignore_user_abort(true);
        @set_time_limit(20);
        if (function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            @litespeed_finish_request();
        }
        foreach ($queue as $alert) {
            ntfy_dispatch($alert);
        }
    } catch (Throwable $e) {
        ntfy_log('flush failed: ' . get_class($e));
    }
}

/** Turn an alert into the message ntfy shows. */
function ntfy_render(array $a): array {
    $kind = (string)$a['kind'];
    $town = (string)($a['town'] ?? '');
    $where = $town !== '' ? ' · ' . $town : '';
    $title = (string)($a['title'] ?? '');
    $url = (string)($a['url'] ?? '/');
    $click = preg_match('~^https?://~', $url) ? $url : NTFY_SITE . '/' . ltrim($url, '/');
    switch ($a['status']) {
        case 'held':
            return ['title' => 'Needs your review: ' . $kind . $where, 'priority' => 4, 'tags' => ['warning'], 'click' => $click,
                'message' => 'HELD for review. This ' . $kind . ($town !== '' ? ' from ' . $town : '') . ' is not live until you approve it.'];
        case 'reported':
            return ['title' => 'Needs your review: reader report on ' . $kind . $where, 'priority' => 4, 'tags' => ['warning'], 'click' => $click,
                'message' => 'A reader reported this ' . $kind . ' item. Please take a look.'];
        case 'rejected':
            return ['title' => $kind . ' rejected' . $where, 'priority' => 3, 'tags' => ['no_entry_sign'], 'click' => $click,
                'message' => 'Rejected automatically under the site rules. Nothing was posted.'];
        case 'received':
            return ['title' => 'New ' . $kind . $where, 'priority' => 3, 'tags' => ['inbox_tray'], 'click' => $click,
                'message' => 'Received' . ($title !== '' ? ': ' . $title : '') . '.'];
        default:
            return ['title' => 'New ' . $kind . ' posted' . $where, 'priority' => 3, 'tags' => ['white_check_mark'], 'click' => $click,
                'message' => 'Posted automatically' . ($title !== '' ? ': “' . $title . '”' : '') . '.'];
    }
}

/**
 * Rate-limit and dedupe, then publish. Runs under an exclusive lock on the state file so two simultaneous
 * submissions cannot both slip past the burst limit.
 */
function ntfy_dispatch(array $alert): void {
    $now = time();
    $path = ntfy_state_path();
    $fh = @fopen($path, 'c+');
    if ($fh === false) {
        alert_send_channels(ntfy_render($alert)); // no state file: send plainly
        return;
    }
    $outgoing = [];
    try {
        if (!@flock($fh, LOCK_EX)) {
            alert_send_channels(ntfy_render($alert));
            return;
        }
        $st = json_decode((string)stream_get_contents($fh), true);
        if (!is_array($st)) {
            $st = [];
        }
        $win = array_values(array_filter((array)($st['win'] ?? []), static fn($t) => is_int($t) && $t > $now - NTFY_BURST_WINDOW));
        $seen = array_filter((array)($st['seen'] ?? []), static fn($t) => is_int($t) && $t > $now - NTFY_DEDUPE_SECONDS);
        $sup = (int)($st['sup'] ?? 0);
        $supHeld = (int)($st['sup_held'] ?? 0);
        $summarySent = !empty($st['summary_sent']);
        $held = in_array($alert['status'], ['held', 'reported'], true);

        $key = sha1($alert['kind'] . '|' . $alert['status'] . '|' . ($alert['town'] ?? '') . '|' . ($alert['title'] ?? ''));
        if (!$held && isset($seen[$key])) {
            $alert = null;
        } elseif (count($win) >= NTFY_BURST_MAX) {
            $sup++;
            $supHeld += $held ? 1 : 0;
            if (!$summarySent) {
                $summarySent = true;
                $outgoing[] = ['title' => 'Busy: lots of submissions', 'priority' => $held ? 4 : 3, 'tags' => ['bell'],
                    'click' => NTFY_SITE . '/', 'message' => 'More than ' . NTFY_BURST_MAX . ' submissions in 5 minutes. Further alerts are being combined into one summary.'];
            }
            $alert = null;
        } else {
            if ($sup > 0) {
                $outgoing[] = ['title' => $supHeld > 0 ? 'Needs your review: ' . $supHeld . ' held item' . ($supHeld === 1 ? '' : 's') : 'Busy spell summary',
                    'priority' => $supHeld > 0 ? 4 : 3, 'tags' => [$supHeld > 0 ? 'warning' : 'bell'], 'click' => NTFY_SITE . '/',
                    'message' => $sup . ' more submission' . ($sup === 1 ? '' : 's') . ' arrived during a busy spell'
                        . ($supHeld > 0 ? ', ' . $supHeld . ' of them held for review.' : '.')];
                $sup = 0;
                $supHeld = 0;
            }
            $summarySent = false;
            $win[] = $now;
            if (!$held) {
                $seen[$key] = $now;
            }
            $outgoing[] = ntfy_render($alert);
        }
        $new = json_encode(['win' => $win, 'seen' => $seen, 'sup' => $sup, 'sup_held' => $supHeld, 'summary_sent' => $summarySent]);
        @ftruncate($fh, 0);
        @rewind($fh);
        @fwrite($fh, (string)$new);
        @fflush($fh);
        @flock($fh, LOCK_UN);
    } catch (Throwable $e) {
        ntfy_log('state error: ' . get_class($e));
    } finally {
        @fclose($fh);
    }
    foreach ($outgoing as $msg) {
        alert_send_channels($msg);
    }
}

/** POST one message (JSON publish, so UTF-8 titles are fine). Returns true when ntfy accepted it. Never throws. */
function ntfy_publish(array $msg): bool {
    try {
        $topic = ntfy_topic();
        if ($topic === '') {
            return false;
        }
        $body = json_encode([
            'topic' => $topic,
            'title' => mb_substr((string)$msg['title'], 0, 120),
            'message' => mb_substr((string)$msg['message'], 0, 400),
            'priority' => (int)($msg['priority'] ?? 3),
            'tags' => array_values((array)($msg['tags'] ?? [])),
            'click' => (string)($msg['click'] ?? NTFY_SITE . '/'),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $url = ntfy_base() . '/';
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT_MS => NTFY_CONNECT_TIMEOUT_MS,
                CURLOPT_TIMEOUT_MS => NTFY_TIMEOUT_MS,
                CURLOPT_NOSIGNAL => true,
            ]);
            curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $err = curl_errno($ch);
            curl_close($ch);
        } else {
            $ctx = stream_context_create(['http' => [
                'method' => 'POST', 'header' => "Content-Type: application/json\r\n", 'content' => $body,
                'timeout' => NTFY_TIMEOUT_MS / 1000, 'ignore_errors' => true,
            ]]);
            @file_get_contents($url, false, $ctx);
            $code = 0;
            foreach ($http_response_header ?? [] as $h) {
                if (preg_match('~^HTTP/\S+\s+(\d{3})~', $h, $m)) {
                    $code = (int)$m[1];
                }
            }
            $err = $code === 0 ? 1 : 0;
        }
        if ($err !== 0 || $code < 200 || $code >= 300) {
            ntfy_log('publish failed (http ' . $code . ', curl ' . $err . ')');
            return false;
        }
        return true;
    } catch (Throwable $e) {
        ntfy_log('publish error: ' . get_class($e));
        return false;
    }
}

/* ---------------------------------------------------------------------------------------------------------
 * Alert channels (Dec 9, 2026, Paul pt1211u)
 *
 * Every submission alert that the shared library renders above is handed to alert_send_channels(), which fans it
 * out to:
 *   1. E-mail to submit@foxvalleydailydigest.com (hard-coded; the recipient can never come from a request).
 *      Sent with PHP mail(), the site's existing server-side mail method, from noreply@ (an alias of feedback@).
 *   2. Phone: Pushover (https://api.pushover.net/1/messages.json) when pushover.json exists beside
 *      polls-config.php / ntfy-topic.txt (outside public_html). Format:
 *          {"user_key": "<your Pushover user key>", "app_token": "<your Pushover application token>"}
 *      Until that file exists, the old ntfy push is the fallback (ntfy currently refuses with HTTP 429
 *      "daily message quota reached" on Hostinger's shared IP, so in practice no phone push is delivered).
 *      Once Pushover is configured, ntfy is no longer called.
 * Each channel is independent: a failure in one is logged with error_log('alerts: …') and never affects the
 * other channel or the form submission. All of this runs after the visitor's response (ntfy_flush()).
 * The e-mail carries exactly what the phone alert carries: kind, town, posted/held status, the short sanitized
 * title for auto-posted items, and the link. No names, e-mails, phone numbers or addresses.
 * ------------------------------------------------------------------------------------------------------- */

const ALERT_EMAIL_TO = 'submit@foxvalleydailydigest.com';
const ALERT_EMAIL_FROM_NAME = 'Fox Valley Daily Digest';
const PUSHOVER_API = 'https://api.pushover.net/1/messages.json';

/**
 * Fan one rendered alert out to e-mail and the phone channel. Never throws.
 * Returns a per-channel result (used by the admin test action): ['email' => bool, 'phone' => 'pushover'|'ntfy',
 * 'phone_ok' => bool, 'pushover_status' => ?int, 'pushover_request' => ?string].
 */
function alert_send_channels(array $msg): array {
    $res = ['email' => false, 'phone' => null, 'phone_ok' => false, 'pushover_status' => null, 'pushover_request' => null];
    try {
        $res['email'] = alert_email_send($msg, !empty($msg['test']));
    } catch (Throwable $e) {
        error_log('alerts: email channel error: ' . get_class($e));
    }
    try {
        if (pushover_config() !== null) {
            $res['phone'] = 'pushover';
            $p = pushover_publish($msg);
            $res['phone_ok'] = $p['ok'];
            $res['pushover_status'] = $p['status'];
            $res['pushover_request'] = $p['request'];
        } else {
            $res['phone'] = 'ntfy';
            $res['phone_ok'] = ntfy_publish($msg); // legacy fallback until Pushover credentials are installed
        }
    } catch (Throwable $e) {
        error_log('alerts: phone channel error: ' . get_class($e));
    }
    return $res;
}

/** Plain-text e-mail body for a rendered alert. */
function alert_email_body(array $msg): string {
    $click = (string)($msg['click'] ?? NTFY_SITE . '/');
    return (string)$msg['message'] . "\n\n"
        . 'Open: ' . $click . "\n\n"
        . "--\nAutomatic submission alert from foxvalleydailydigest.com.\n";
}

const ALERT_SMTP_HOST = 'smtp.hostinger.com';
const ALERT_SMTP_PORT = 465;          // implicit SSL
const ALERT_SMTP_USER = 'submit@foxvalleydailydigest.com';
const ALERT_SMTP_TIMEOUT = 8;         // seconds per socket read/write (runs after the visitor's response)

/** submit@ SMTP password from submit-smtp.json outside the web root, or '' when not installed. */
function alert_smtp_password(): string {
    static $pw = null;
    if ($pw !== null) {
        return $pw;
    }
    $pw = '';
    foreach (ntfy_outside_paths('submit-smtp.json') as $path) {
        if (!is_readable($path)) {
            continue;
        }
        $j = json_decode((string)@file_get_contents($path), true);
        if (is_array($j) && trim((string)($j['password'] ?? '')) !== '') {
            $pw = trim((string)$j['password']);
            break;
        }
    }
    return $pw;
}

/** Read one (possibly multi-line) SMTP reply. Returns [code, text]. */
function alert_smtp_read($fp): array {
    $text = '';
    while (($line = fgets($fp, 1024)) !== false) {
        $text .= $line;
        if (strlen($line) < 4 || $line[3] === ' ') {
            break;
        }
    }
    return [(int)substr($text, 0, 3), trim($text)];
}

/**
 * Send one raw message through authenticated SMTP (SSL, port 465) logged in as submit@.
 * Envelope sender is submit@, single envelope recipient is the hard-coded ALERT_EMAIL_TO (submit@).
 * $probe = true stops after AUTH (no MAIL FROM), to check connectivity/login without sending anything.
 * Returns ['ok' => bool, 'stage' => string, 'code' => int]. Never throws, never logs the password.
 */
function alert_smtp_send(string $rawMessage, bool $probe = false): array {
    $pw = alert_smtp_password();
    if ($pw === '') {
        return ['ok' => false, 'stage' => 'config', 'code' => 0];
    }
    $fp = null;
    $stage = 'connect';
    try {
        $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => ALERT_SMTP_HOST]]);
        $fp = @stream_socket_client('ssl://' . ALERT_SMTP_HOST . ':' . ALERT_SMTP_PORT, $errno, $errstr, ALERT_SMTP_TIMEOUT,
                                    STREAM_CLIENT_CONNECT, $ctx);
        if ($fp === false) {
            error_log('alerts: smtp connect failed (' . (int)$errno . ')');
            return ['ok' => false, 'stage' => 'connect', 'code' => 0];
        }
        stream_set_timeout($fp, ALERT_SMTP_TIMEOUT);
        $expect = static function (array $r, array $codes, string $stage): void {
            if (!in_array($r[0], $codes, true)) {
                throw new RuntimeException($stage . ':' . $r[0]);
            }
        };
        $cmd = static function ($fp, string $c) {
            fwrite($fp, $c . "\r\n");
            return alert_smtp_read($fp);
        };
        $stage = 'greeting';
        $expect(alert_smtp_read($fp), [220], $stage);
        $stage = 'ehlo';
        $expect($cmd($fp, 'EHLO foxvalleydailydigest.com'), [250], $stage);
        $stage = 'auth';
        $expect($cmd($fp, 'AUTH LOGIN'), [334], $stage);
        $expect($cmd($fp, base64_encode(ALERT_SMTP_USER)), [334], $stage);
        $expect($cmd($fp, base64_encode($pw)), [235], $stage);
        if ($probe) {
            @$cmd($fp, 'QUIT');
            return ['ok' => true, 'stage' => 'auth', 'code' => 235];
        }
        $stage = 'mail-from';
        $expect($cmd($fp, 'MAIL FROM:<' . ALERT_SMTP_USER . '>'), [250], $stage);
        $stage = 'rcpt-to';
        $expect($cmd($fp, 'RCPT TO:<' . ALERT_EMAIL_TO . '>'), [250, 251], $stage);
        $stage = 'data';
        $expect($cmd($fp, 'DATA'), [354], $stage);
        // Normalize line endings and dot-stuff.
        $data = str_replace(["\r\n", "\r"], "\n", $rawMessage);
        $data = str_replace("\n", "\r\n", $data);
        $data = preg_replace('/^\./m', '..', $data) ?? $data;
        fwrite($fp, rtrim($data, "\r\n") . "\r\n.\r\n");
        $r = alert_smtp_read($fp);
        $expect($r, [250], 'data-end');
        @$cmd($fp, 'QUIT');
        return ['ok' => true, 'stage' => 'sent', 'code' => $r[0]];
    } catch (Throwable $e) {
        $m = $e->getMessage();
        error_log('alerts: smtp send failed at ' . (preg_match('/^[a-z-]+:\d+$/', $m) ? $m : $stage . ':' . get_class($e)));
        if (is_resource($fp)) {
            @fwrite($fp, "QUIT\r\n");
        }
        $code = preg_match('/:(\d+)$/', $m, $mm) ? (int)$mm[1] : 0;
        return ['ok' => false, 'stage' => $stage, 'code' => $code];
    } finally {
        if (is_resource($fp)) {
            @fclose($fp);
        }
    }
}

/**
 * Send one alert e-mail from submit@ to submit@ only, via authenticated SMTP. $test prefixes the subject with "TEST:".
 * (Dec 9, 2026: replaced PHP mail() from noreply@, whose envelope sender was the server hostname
 * noreply@srv1679.main-hosting.eu, so the forward to Gmail was blocked by MailChannels with 550 5.7.1.)
 * Returns true when the SMTP server accepted the message. Never throws.
 */
function alert_email_send(array $msg, bool $test = false): bool {
    try {
        $subject = ($test ? 'TEST: ' : '') . (string)$msg['title'];
        $subject = trim((string)preg_replace('/[\r\n]+/', ' ', $subject));
        $subject = mb_substr($subject, 0, 150);
        // Paul's rule (Dec 10, 2026): every e-mail starts with the fox emoji and a space (idempotent).
        $subject = (strncmp($subject, "\u{1F98A}", 4) === 0) ? $subject : "\u{1F98A} " . $subject;
        $headers = [
            'Date: ' . date('r'),
            'From: ' . ALERT_EMAIL_FROM_NAME . ' <' . ALERT_SMTP_USER . '>',
            'To: <' . ALERT_EMAIL_TO . '>',
            'Subject: ' . mb_encode_mimeheader($subject, 'UTF-8', 'B'),
            'Message-ID: <alert-' . bin2hex(random_bytes(8)) . '@foxvalleydailydigest.com>',
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: 8bit',
            'Auto-Submitted: auto-generated',
            'X-Auto-Response-Suppress: All',
            'X-FVDD-Alert: ' . ($test ? 'test' : 'submission'),
        ];
        $raw = implode("\r\n", $headers) . "\r\n\r\n" . alert_email_body($msg);
        $r = alert_smtp_send($raw);
        if (!$r['ok']) {
            error_log('alerts: email to submit@ failed (smtp ' . $r['stage'] . ' ' . $r['code'] . ')');
        }
        return (bool)$r['ok'];
    } catch (Throwable $e) {
        error_log('alerts: email error: ' . get_class($e));
        return false;
    }
}

/** Pushover credentials from pushover.json outside the web root, or null when not installed. */
function pushover_config(): ?array {
    static $cfg = false;
    if ($cfg !== false) {
        return $cfg;
    }
    $cfg = null;
    foreach (ntfy_outside_paths('pushover.json') as $path) {
        if (!is_readable($path)) {
            continue;
        }
        $j = json_decode((string)@file_get_contents($path), true);
        if (!is_array($j)) {
            continue;
        }
        $user = trim((string)($j['user_key'] ?? ''));
        $token = trim((string)($j['app_token'] ?? ''));
        if (preg_match('/^[A-Za-z0-9]{30}$/', $user) && preg_match('/^[A-Za-z0-9]{30}$/', $token)) {
            $cfg = ['user_key' => $user, 'app_token' => $token];
            break;
        }
        error_log('alerts: pushover.json found but user_key/app_token are missing or not 30 letters/digits');
    }
    return $cfg;
}

/**
 * POST one alert to Pushover. Returns ['ok' => bool, 'status' => ?int, 'request' => ?string]; ok when Pushover
 * accepted it (HTTP 2xx and status 1). Never throws. Never logs the credentials.
 */
function pushover_publish(array $msg): array {
    $out = ['ok' => false, 'status' => null, 'request' => null];
    try {
        $cfg = pushover_config();
        if ($cfg === null) {
            return $out;
        }
        $priority = (int)($msg['priority'] ?? 3) >= 4 ? 1 : 0;   // held/reported -> Pushover high priority
        $fields = http_build_query([
            'token' => $cfg['app_token'],
            'user' => $cfg['user_key'],
            'title' => mb_substr((string)$msg['title'], 0, 250),
            'message' => mb_substr((string)$msg['message'], 0, 1024),
            'url' => (string)($msg['click'] ?? NTFY_SITE . '/'),
            'url_title' => 'Open on foxvalleydailydigest.com',
            'priority' => $priority,
        ]);
        $url = (string)(getenv('FVDD_PUSHOVER_API') ?: PUSHOVER_API);   // test hook; never set on the web server
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $fields,
                CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT_MS => NTFY_CONNECT_TIMEOUT_MS,
                CURLOPT_TIMEOUT_MS => NTFY_TIMEOUT_MS,
                CURLOPT_NOSIGNAL => true,
            ]);
            $resp = (string)curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
        } else {
            $ctx = stream_context_create(['http' => [
                'method' => 'POST', 'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
                'content' => $fields, 'timeout' => NTFY_TIMEOUT_MS / 1000, 'ignore_errors' => true,
            ]]);
            $resp = (string)@file_get_contents($url, false, $ctx);
            $code = 0;
            foreach ($http_response_header ?? [] as $h) {
                if (preg_match('~^HTTP/\S+\s+(\d{3})~', $h, $m)) {
                    $code = (int)$m[1];
                }
            }
        }
        $j = json_decode($resp, true);
        if (is_array($j)) {
            $out['status'] = isset($j['status']) ? (int)$j['status'] : null;
            $req = (string)($j['request'] ?? '');
            $out['request'] = preg_match('/^[A-Za-z0-9-]{8,64}$/', $req) ? $req : null;
        }
        $out['ok'] = $code >= 200 && $code < 300 && $out['status'] === 1;
        if (!$out['ok']) {
            error_log('alerts: pushover publish failed (http ' . $code . ', status ' . var_export($out['status'], true) . ')');
        }
        return $out;
    } catch (Throwable $e) {
        error_log('alerts: pushover error: ' . get_class($e));
        return $out;
    }
}

/**
 * Validate the installed Pushover credentials with https://api.pushover.net/1/users/validate.json (sends no push).
 * Returns ['ok' => bool, 'status' => ?int, 'request' => ?string, 'devices' => int, 'licensed_ios' => ?bool].
 */
function pushover_validate(): array {
    $out = ['ok' => false, 'status' => null, 'request' => null, 'devices' => 0, 'licensed_ios' => null];
    try {
        $cfg = pushover_config();
        if ($cfg === null) {
            return $out;
        }
        $fields = http_build_query(['token' => $cfg['app_token'], 'user' => $cfg['user_key']]);
        $ch = curl_init('https://api.pushover.net/1/users/validate.json');
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $fields, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT_MS => NTFY_CONNECT_TIMEOUT_MS, CURLOPT_TIMEOUT_MS => 8000, CURLOPT_NOSIGNAL => true,
        ]);
        $resp = (string)curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $j = json_decode($resp, true);
        if (is_array($j)) {
            $out['status'] = isset($j['status']) ? (int)$j['status'] : null;
            $req = (string)($j['request'] ?? '');
            $out['request'] = preg_match('/^[A-Za-z0-9-]{8,64}$/', $req) ? $req : null;
            $out['devices'] = is_array($j['devices'] ?? null) ? count($j['devices']) : 0;
            if (is_array($j['licenses'] ?? null)) {
                $out['licensed_ios'] = in_array('i', array_map('strval', $j['licenses']), true) || in_array('ios', array_map('strval', $j['licenses']), true);
            }
        }
        $out['ok'] = $code >= 200 && $code < 300 && $out['status'] === 1;
    } catch (Throwable $e) {
        error_log('alerts: pushover validate error: ' . get_class($e));
    }
    return $out;
}
