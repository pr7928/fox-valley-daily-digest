<?php
/**
 * Help a Neighbor (/community/#help-a-neighbor): shared helpers.
 * A free, volunteer-run board on the Community Board. Neighbors post a request for simple help
 * (small home fixes, yard cleanup) or offer to help (volunteers, retired tradespeople). Everything is FREE:
 * no paid work, no selling services.
 *
 * Privacy: emails, phone numbers and street addresses are NEVER public. Public rows carry only first name,
 * town, category/skills, availability and a short description. People reach each other through the site:
 * a message is screened, then relayed by email (newsletters-lib nl_send_mail, which honors the site's mail switch)
 * to the other person, who sees the sender's contact in that private email only.
 *
 * Moderation: clean posts publish at once (same family-friendly screen as Shout-Outs, plus a paid/commercial screen);
 * anything flagged, or any screening error, is held for Paul. Posts expire after 30 days.
 *
 * Confirmation: the relay email to a requester carries a private "Confirm You Were Helped" link. The requester can also
 * confirm from the private manage link shown when they posted. A confirmation marks the request Completed, records the
 * date plus the volunteer's first name and town (privately), feeds the public "Neighbors Helped" counter (confirmed jobs
 * only) and appends a private per-volunteer log (outside the public web root, never served).
 */
declare(strict_types=1);
require_once __DIR__ . '/neighbors-lib.php';
require_once __DIR__ . '/newsletters-lib.php';

const HN_CITIES = NB_CITIES;
const HN_CATS = ['home-fix' => 'Small Home Fix', 'yard' => 'Yard Cleanup', 'other' => 'Other'];
const HN_KINDS = ['request' => 'Request Help', 'offer' => 'Offer to Help'];
const HN_DAYS = 30;
const HN_DONE_DAYS = 7;
const HN_MSG_MAX = 500;
const HN_DAILY_AUTOPUBLISH = 20;
const HN_SITE = 'https://foxvalleydailydigest.com';
const HN_TERMS_EFFECTIVE = '2026-12-03';
const HN_TERMS_AGREE_ERROR = 'Please confirm you have read and agree to the Help a Neighbor Terms, and that you understand Fox Valley Daily Digest is not responsible for any volunteer, the work done, or its outcome.';


function hn_init_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS help_posts (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        kind VARCHAR(8) NOT NULL,
        first_name VARCHAR(40) NOT NULL,
        city VARCHAR(16) NOT NULL,
        category VARCHAR(12) NULL,
        skills VARCHAR(140) NULL,
        availability VARCHAR(140) NULL,
        message VARCHAR(600) NOT NULL,
        email VARCHAR(254) NOT NULL,
        phone VARCHAR(20) NULL,
        title_key VARCHAR(140) NOT NULL,
        owner_token CHAR(64) NOT NULL,
        ip_hash CHAR(64) NOT NULL,
        status VARCHAR(12) NOT NULL DEFAULT 'held',
        help_status VARCHAR(10) NOT NULL DEFAULT 'open',
        hold_reason VARCHAR(255) NULL,
        report_count INT UNSIGNED NOT NULL DEFAULT 0,
        is_test TINYINT NOT NULL DEFAULT 0,
        completed_at DATETIME NULL,
        hn_terms_agreed_at DATETIME NULL,
        hn_terms_version VARCHAR(10) NULL,
        expires_at DATETIME NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_hp_status (status, kind, expires_at, created_at),
        KEY idx_hp_ip (ip_hash, created_at),
        KEY idx_hp_title (title_key)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS help_messages (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        post_id INT UNSIGNED NOT NULL,
        direction VARCHAR(14) NOT NULL,
        sender_name VARCHAR(60) NOT NULL,
        sender_city VARCHAR(16) NOT NULL,
        sender_contact VARCHAR(254) NOT NULL,
        message VARCHAR(600) NOT NULL,
        helper_name VARCHAR(60) NOT NULL DEFAULT '',
        helper_city VARCHAR(16) NOT NULL DEFAULT '',
        helper_contact VARCHAR(254) NOT NULL DEFAULT '',
        requester_name VARCHAR(60) NOT NULL DEFAULT '',
        requester_city VARCHAR(16) NOT NULL DEFAULT '',
        job_label VARCHAR(160) NOT NULL DEFAULT '',
        confirm_hash CHAR(64) NOT NULL DEFAULT '',
        relay_status VARCHAR(10) NOT NULL DEFAULT 'queued',
        hold_reason VARCHAR(255) NULL,
        is_test TINYINT NOT NULL DEFAULT 0,
        confirmed_at DATETIME NULL,
        hn_terms_agreed_at DATETIME NULL,
        hn_terms_version VARCHAR(10) NULL,
        ip_hash CHAR(64) NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_hm_post (post_id, created_at),
        KEY idx_hm_conf (confirmed_at),
        KEY idx_hm_relay (relay_status, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    hn_ensure_terms_columns($pdo);
}

function hn_ensure_terms_columns(PDO $pdo): void {
    foreach (['help_posts', 'help_messages'] as $t) {
        try {
            $cols = $pdo->query('SHOW COLUMNS FROM ' . $t)->fetchAll(PDO::FETCH_COLUMN) ?: [];
            $have = array_map('strtolower', $cols);
            if (!in_array('hn_terms_agreed_at', $have, true)) {
                $pdo->exec("ALTER TABLE {$t} ADD COLUMN hn_terms_agreed_at DATETIME NULL");
            }
            if (!in_array('hn_terms_version', $have, true)) {
                $pdo->exec("ALTER TABLE {$t} ADD COLUMN hn_terms_version VARCHAR(10) NULL");
            }
        } catch (Throwable $e) {
            error_log('help-neighbor terms columns: ' . get_class($e));
        }
    }
}

function hn_terms_accepted(): bool {
    $raw = $_POST['hn_terms_agree'] ?? $_POST['hnTermsAgree'] ?? '';
    if (is_array($raw)) {
        $raw = reset($raw);
    }
    $v = strtolower(trim((string)$raw));
    return in_array($v, ['1', 'yes', 'on', 'true', 'agreed'], true);
}

function hn_terms_stamp(): array {
    return [
        'agreed_at' => poll_now()->format('Y-m-d H:i:s'),
        'version' => HN_TERMS_EFFECTIVE,
    ];
}

/** Record the Help a Neighbor Terms acknowledgment on the row and in legal_agreements. Never throws. */
function hn_record_terms(PDO $pdo, string $table, int $id, string $ipHash, string $source): void {
    try {
        $st = hn_terms_stamp();
        $pdo->prepare("UPDATE {$table} SET hn_terms_agreed_at = ?, hn_terms_version = ? WHERE id = ?")
            ->execute([$st['agreed_at'], $st['version'], $id]);
        legal_consent_ensure($pdo);
        $pdo->prepare('INSERT INTO legal_agreements (source, record_id, agreed_at, legal_effective, ip_hash) VALUES (?,?,?,?,?)')
            ->execute([$source, (string)$id, $st['agreed_at'], $st['version'], $ipHash]);
    } catch (Throwable $e) {
        error_log('help-neighbor terms record failed: ' . get_class($e));
    }
}

function hn_is_test(string $s): bool {
    return nb_is_test($s);
}

/* ---------------- screening ---------------- */

/** Paid / commercial / sales language. Matches are never stored or echoed; the post is held. */
const HN_COMMERCIAL_PHRASES = [
    'hire me', 'hire us', 'hire my', 'for hire', 'my rates', 'our rates', 'hourly rate', 'per hour', 'an hour', 'per job',
    'free estimate', 'free quote', 'get a quote', 'request a quote', 'discount', 'coupon', 'promo', 'special offer', 'limited time',
    'call now', 'book now', 'book today', 'visit our', 'visit my', 'our company', 'my company', 'my business', 'our business',
    'llc', 'licensed and insured', 'fully insured', 'bonded', 'paid', 'payment', 'will pay', 'can pay', 'pay you', 'pay me',
    'venmo', 'paypal', 'cashapp', 'cash app', 'zelle', 'bitcoin', 'crypto', 'gift card', 'wire transfer', 'cheap', 'affordable',
    'low price', 'best price', 'dollars', 'bucks', 'for a fee', 'fee', 'tip me', 'donation', 'donate', 'sponsor',
    'we offer', 'services offered', 'satisfaction guaranteed', 'commission',
];

function hn_street_address(string $s): bool {
    return (bool)preg_match('/\b\d{1,6}\s+(?:[NSEW]\.?\s+)?(?:[A-Za-z0-9.\']+\s+){0,3}(?:st|street|ave|avenue|rd|road|dr|drive|ln|lane|ct|court|blvd|boulevard|way|pl|place|cir|circle|pkwy|parkway|ter|terrace|trl|trail)\b\.?/i', $s)
        || (bool)preg_match('/\b60(?:510|134|174|175|119)\b/', $s);
}

function hn_commercial(string $s): bool {
    if (preg_match('/[$€£¢]|\d\s*(?:dollars?|bucks|usd)\b|\b(?:usd|us\$)\b/i', $s)) {
        return true;
    }
    $blob = mb_strtolower($s);
    foreach (HN_COMMERCIAL_PHRASES as $p) {
        $re = '/(?<![\p{L}\p{N}])' . preg_quote($p, '/') . '(?![\p{L}\p{N}])/u';
        if (preg_match($re, $blob)) {
            return true;
        }
    }
    return false;
}

/**
 * Screen every public (or relayed) text field. Empty list = clean. Fails closed: any error means a hold.
 * @param string[] $fields
 */
function hn_screen(array $fields, bool $publicText = true): array {
    try {
        $why = [];
        $clean = [];
        foreach ($fields as $f) {
            $f = preg_replace('/^\s*(test:|\[test\])\s*/i', '', (string)$f) ?? (string)$f;
            $clean[] = preg_replace('/\bFLAG-AUTO-PHOTO-BLOCK\b/i', ' ', $f) ?? $f;
        }
        $why = nb_shoutout_screen($clean[0] ?? '', implode(' ', array_slice($clean, 1)), '');
        $blob = implode(' ', $clean);
        if (hn_commercial($blob)) {
            $why[] = 'paid or commercial language';
        }
        if ($publicText && nb_has_contact($blob)) {
            $why[] = 'contact info in public text';
        }
        if (hn_street_address($blob)) {
            $why[] = 'street address in text';
        }
        if (submit_caps_ratio($blob) > 0.6) {
            $why[] = 'all caps';
        }
        if (preg_match('/(.)\1{5,}|[!?]{4,}/u', $blob)) {
            $why[] = 'repeated characters';
        }
        $letters = preg_replace('/[^\p{L}]/u', '', $blob) ?? '';
        $latin = preg_replace('/[^\p{Latin}]/u', '', $letters) ?? '';
        if (mb_strlen($letters) > 20 && mb_strlen($latin) / max(1, mb_strlen($letters)) < 0.7) {
            $why[] = 'mostly non-Latin text';
        }
        return array_values(array_unique($why));
    } catch (Throwable $e) {
        error_log('help-neighbor screen error: ' . get_class($e));
        return ['screening error'];
    }
}

/* ---------------- public rows + feed ---------------- */

function hn_label(array $r): string {
    return (string)$r['kind'] === 'request'
        ? (HN_CATS[(string)($r['category'] ?? '')] ?? 'Other')
        : (string)($r['skills'] ?? '');
}

function hn_public_row(array $r): array {
    $done = (string)$r['help_status'] === 'completed';
    return [
        'id' => (int)$r['id'],
        'kind' => (string)$r['kind'],
        'first' => nb_strip_contacts((string)$r['first_name']),
        'city' => (string)$r['city'],
        'category' => (string)$r['kind'] === 'request' ? (string)($r['category'] ?? 'other') : '',
        'skills' => (string)$r['kind'] === 'offer' ? nb_strip_contacts((string)($r['skills'] ?? '')) : '',
        'availability' => (string)$r['kind'] === 'offer' ? nb_strip_contacts((string)($r['availability'] ?? '')) : '',
        'message' => nb_strip_contacts((string)$r['message']),
        'status' => $done ? 'completed' : ((string)$r['help_status'] === 'matched' ? 'matched' : 'open'),
        'posted' => substr((string)$r['created_at'], 0, 10),
        'posted_at' => str_replace(' ', 'T', (string)$r['created_at']),
    ];
}

function hn_live_rows(PDO $pdo): array {
    $st = $pdo->prepare("SELECT * FROM help_posts WHERE status = 'published' AND expires_at >= ? ORDER BY created_at DESC LIMIT 300");
    $st->execute([poll_now()->format('Y-m-d H:i:s')]);
    return array_map('hn_public_row', $st->fetchAll(PDO::FETCH_ASSOC));
}

/** Confirmed helps only; synthetic TEST rows never count. */
function hn_helped_count(PDO $pdo): int {
    return (int)$pdo->query('SELECT COUNT(*) FROM help_messages WHERE confirmed_at IS NOT NULL AND is_test = 0')->fetchColumn();
}

function hn_write_json(PDO $pdo): int {
    $rows = hn_live_rows($pdo);
    $payload = json_encode(['updated' => poll_now()->format(DATE_ATOM), 'helped' => hn_helped_count($pdo), 'items' => $rows],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
    $path = nb_site_base() . '/data/help-neighbor.json';
    if (!is_dir(dirname($path))) {
        @mkdir(dirname($path), 0755, true);
    }
    $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (file_put_contents($tmp, (string)$payload, LOCK_EX) === false || !rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('could not write help-neighbor.json');
    }
    @chmod($path, 0644);
    return count($rows);
}

function hn_expire(PDO $pdo): int {
    $st = $pdo->prepare("UPDATE help_posts SET status = 'expired' WHERE status = 'published' AND expires_at < ?");
    $st->execute([poll_now()->format('Y-m-d H:i:s')]);
    return $st->rowCount();
}

/* ---------------- private completed-jobs log (never served) ---------------- */

function hn_private_dir(): string {
    $doc = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    $candidates = [];
    if ($doc !== '') {
        $candidates[] = dirname($doc) . '/fvdd-help-private';
    }
    $candidates[] = __DIR__ . '/../private-uploads/help-neighbor';
    foreach ($candidates as $dir) {
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        if (is_dir($dir) && is_writable($dir)) {
            if (!is_file($dir . '/.htaccess')) {
                @file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\nOptions -Indexes -ExecCGI\n");
            }
            if (!is_file($dir . '/index.html')) {
                @file_put_contents($dir . '/index.html', '');
            }
            return $dir;
        }
    }
    throw new RuntimeException('no writable private help log dir');
}

function hn_csv_cell(string $v): string {
    return preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v;
}

const HN_LOG_HEADER = ['completed_at', 'request_id', 'job', 'volunteer_first', 'volunteer_town', 'volunteer_contact', 'requester_first', 'requester_town', 'test'];

function hn_log_append(array $m): void {
    $file = hn_private_dir() . '/help-completed.csv';
    $new = !is_file($file);
    $fh = fopen($file, 'ab');
    if (!$fh) {
        throw new RuntimeException('cannot open help log');
    }
    flock($fh, LOCK_EX);
    if ($new) {
        fputcsv($fh, HN_LOG_HEADER, ',', '"', '');
    }
    fputcsv($fh, [
        poll_now()->format('Y-m-d H:i:s'), (int)$m['post_id'], hn_csv_cell((string)$m['job_label']),
        hn_csv_cell((string)$m['helper_name']), (NB_CITIES[(string)$m['helper_city']] ?? (string)$m['helper_city']),
        hn_csv_cell((string)$m['helper_contact']), hn_csv_cell((string)$m['requester_name']),
        (NB_CITIES[(string)$m['requester_city']] ?? (string)$m['requester_city']), (int)$m['is_test'],
    ], ',', '"', '');
    flock($fh, LOCK_UN);
    fclose($fh);
    @chmod($file, 0640);
}

/** Drop synthetic TEST rows from the private CSV. */
function hn_log_purge_tests(): void {
    $file = hn_private_dir() . '/help-completed.csv';
    if (!is_file($file)) {
        return;
    }
    $rows = [];
    $fh = fopen($file, 'rb');
    while (($r = fgetcsv($fh, 0, ',', '"', '')) !== false) {
        if ($r !== [null] && (($r[8] ?? '0') !== '1')) {
            $rows[] = $r;
        }
    }
    fclose($fh);
    $fh = fopen($file, 'wb');
    foreach ($rows as $r) {
        fputcsv($fh, $r, ',', '"', '');
    }
    fclose($fh);
}

/** Per-volunteer totals from the database (private; used by the box tool). */
function hn_completed_by_volunteer(PDO $pdo, bool $includeTest = false): array {
    $st = $pdo->query('SELECT helper_name, helper_city, helper_contact, confirmed_at, post_id, job_label FROM help_messages WHERE confirmed_at IS NOT NULL' . ($includeTest ? '' : ' AND is_test = 0') . ' ORDER BY confirmed_at');
    $by = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $c = strtolower(trim((string)$r['helper_contact']));
        $digits = preg_replace('/\D/', '', $c) ?? '';
        $key = (strpos($c, '@') === false && strlen($digits) >= 10) ? 'tel:' . substr($digits, -10) : $c;
        if (!isset($by[$key])) {
            $by[$key] = ['volunteer_first' => (string)$r['helper_name'], 'volunteer_town' => NB_CITIES[(string)$r['helper_city']] ?? (string)$r['helper_city'],
                'contact' => (string)$r['helper_contact'], 'jobs_completed' => 0, 'jobs' => []];
        }
        $by[$key]['jobs_completed']++;
        $by[$key]['jobs'][] = ['date' => substr((string)$r['confirmed_at'], 0, 10), 'request_id' => (int)$r['post_id'], 'job' => (string)$r['job_label']];
    }
    $out = array_values($by);
    usort($out, static fn($a, $b) => $b['jobs_completed'] <=> $a['jobs_completed']);
    return $out;
}

/* ---------------- email relay ---------------- */

function hn_confirm_url(int $msgId, string $token): string {
    return HN_SITE . '/api/help-neighbor.php?action=confirm&m=' . $msgId . '&t=' . $token;
}

const HN_SAFETY_TEXT = "Help a Neighbor is free and volunteer-run. Meet in daylight, bring a friend if you like, and never pay anyone or share financial information. "
    . "Fox Valley Daily Digest connects neighbors but doesn't vet volunteers. For anything beyond simple fixes, please call a licensed professional.";

/**
 * Relay one stored message by email to the other person. Returns the new relay_status: sent | logged.
 * 'logged' means the site's mail switch is off (or mail() failed); the message waits in help_messages for the box tool to resend.
 * A fresh private confirm token is issued each time, so the plaintext token only ever lives in the email or the sender's screen.
 */
function hn_deliver(PDO $pdo, array $m, ?string $token = null): array {
    $token = $token ?: bin2hex(random_bytes(16));
    $pdo->prepare('UPDATE help_messages SET confirm_hash = ? WHERE id = ?')->execute([hash('sha256', $token), (int)$m['id']]);
    $st = $pdo->prepare('SELECT * FROM help_posts WHERE id = ?');
    $st->execute([(int)$m['post_id']]);
    $post = $st->fetch(PDO::FETCH_ASSOC);
    if (!$post) {
        return ['status' => 'failed', 'token' => $token];
    }
    $city = NB_CITIES[(string)$m['sender_city']] ?? (string)$m['sender_city'];
    $name = (string)$m['sender_name'];
    if ((string)$m['direction'] === 'request_offer') {
        $subject = 'A neighbor would like to help with your request';
        $text = "Hello " . $post['first_name'] . ",\n\n"
            . "$name from $city would like to help with your Help a Neighbor request (" . hn_label($post) . ").\n\n"
            . "Their message:\n\"" . $m['message'] . "\"\n\n"
            . "How to reach them: " . $m['sender_contact'] . "\n\n"
            . "Your request now shows as Matched on the Community Board. This is private: your contact details were never shown publicly.\n\n"
            . "Once you have been helped, please tap this private link so we can mark your request Completed. It only takes a moment, and it helps us see that neighbors are really helping neighbors:\n\n"
            . hn_confirm_url((int)$m['id'], $token) . "\n\n"
            . HN_SAFETY_TEXT . "\n\nFox Valley Daily Digest\nBatavia · Geneva · St. Charles\n" . HN_SITE . "/community/#help-a-neighbor\n";
    } else {
        $subject = 'A neighbor asked for your help';
        $text = "Hello " . $post['first_name'] . ",\n\n"
            . "$name from $city saw your Help a Neighbor offer (" . hn_label($post) . ") and would like your help.\n\n"
            . "Their message:\n\"" . $m['message'] . "\"\n\n"
            . "How to reach them: " . $m['sender_contact'] . "\n\n"
            . "Thank you for being a good neighbor. Help a Neighbor is always free, so there is nothing to charge or collect. Reply to them directly to set things up.\n\n"
            . HN_SAFETY_TEXT . "\n\nFox Valley Daily Digest\nBatavia · Geneva · St. Charles\n" . HN_SITE . "/community/#help-a-neighbor\n";
    }
    $to = (string)$post['email'];
    $ok = false;
    try {
        nl_init_schema($pdo);
        $ok = nl_send_mail($pdo, $to, $subject, $text);
    } catch (Throwable $e) {
        error_log('help-neighbor relay mail failed: ' . get_class($e));
    }
    return ['status' => $ok ? 'sent' : 'logged', 'token' => $token];
}

/** Confirm one connection as helped. Returns [ok(bool), state(done|already|missing), message row|null]. */
function hn_confirm(PDO $pdo, int $msgId): array {
    $st = $pdo->prepare('SELECT * FROM help_messages WHERE id = ?');
    $st->execute([$msgId]);
    $m = $st->fetch(PDO::FETCH_ASSOC);
    if (!$m || !in_array((string)$m['relay_status'], ['sent', 'logged'], true)) {
        return [false, 'missing', null];
    }
    if (!empty($m['confirmed_at'])) {
        return [true, 'already', $m];
    }
    if ((string)$m['direction'] === 'request_offer') {
        $c = $pdo->prepare('SELECT COUNT(*) FROM help_messages WHERE post_id = ? AND confirmed_at IS NOT NULL');
        $c->execute([(int)$m['post_id']]);
        if ((int)$c->fetchColumn() > 0) {
            return [true, 'already', $m]; // one completion per request
        }
    }
    $up = $pdo->prepare('UPDATE help_messages SET confirmed_at = NOW() WHERE id = ? AND confirmed_at IS NULL');
    $up->execute([$msgId]);
    if ($up->rowCount() < 1) {
        return [true, 'already', $m];
    }
    if ((string)$m['direction'] === 'request_offer') {
        $exp = poll_now()->modify('+' . HN_DONE_DAYS . ' days')->format('Y-m-d H:i:s');
        $pdo->prepare("UPDATE help_posts SET help_status = 'completed', completed_at = NOW(), expires_at = ? WHERE id = ?")
            ->execute([$exp, (int)$m['post_id']]);
    }
    try {
        hn_log_append($m);
    } catch (Throwable $e) {
        error_log('help-neighbor private log write failed: ' . get_class($e));
    }
    try {
        hn_write_json($pdo);
    } catch (Throwable $e) {
        error_log('help-neighbor json write failed');
    }
    return [true, 'done', $m];
}
