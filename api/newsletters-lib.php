<?php
/**
 * Newsletter choices (/newsletters/): shared helpers.
 * Uses the poll database and config (outside public_html). The newsletter list itself comes from
 * data/newsletters.json, which the digest generator writes from data/newsletters.yaml (one config for everything).
 *
 * How a reader's choice reaches Hostinger Reach (the only place subscriptions live):
 *   - The web server never holds a Reach token and never changes a subscription itself. It records a request in
 *     nl_queue; the box worker (newsletters_queue.py) applies it through the signed-in Reach connection.
 *   - A brand-new address is added to Reach as a PENDING contact with the chosen tags. Reach's own double opt-in email
 *     is the ownership check; nothing is sent to them until they confirm.
 *   - An address already in Reach (nl_state) can only be changed through a private, expiring link that is emailed to
 *     that address (nl_tokens). Nobody can change another person's choices without reading that inbox.
 *   - nl_state keeps only a keyed hash of each address plus which newsletters it has, so the Manage page can show
 *     current choices. The box refreshes it from Reach.
 * Master switch: nl_meta 'live'. While it is 0, no email of any kind is sent and public requests are declined
 * (only reserved test addresses such as qa@example.test are accepted, and they are only logged, never mailed).
 */
declare(strict_types=1);
require_once __DIR__ . '/poll-lib.php';
require_once __DIR__ . '/legal-consent.php';

const NL_TOKEN_TTL = 3600;
const NL_MAIL_FROM = 'weekend@foxvalleydailydigest.com';
const NL_MAIL_NAME = 'Fox Valley Daily Digest';
const NL_SITE = 'https://foxvalleydailydigest.com';

function nl_init_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS nl_meta (
        k VARCHAR(40) NOT NULL PRIMARY KEY,
        v VARCHAR(255) NOT NULL DEFAULT ''
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS nl_tokens (
        token_hash CHAR(64) NOT NULL PRIMARY KEY,
        email VARCHAR(254) NOT NULL,
        preselect VARCHAR(255) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        expires_at DATETIME NOT NULL,
        KEY idx_nlt_email (email, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS nl_queue (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        email VARCHAR(254) NOT NULL,
        mode VARCHAR(12) NOT NULL,
        ids VARCHAR(255) NOT NULL DEFAULT '',
        verified TINYINT NOT NULL DEFAULT 0,
        status VARCHAR(16) NOT NULL DEFAULT 'queued',
        note VARCHAR(255) NULL,
        ip_hash CHAR(64) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        done_at DATETIME NULL,
        KEY idx_nlq_status (status, id),
        KEY idx_nlq_email (email, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS nl_state (
        email_hash CHAR(64) NOT NULL PRIMARY KEY,
        ids VARCHAR(255) NOT NULL DEFAULT '',
        status VARCHAR(16) NOT NULL DEFAULT '',
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS nl_mail_log (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        email VARCHAR(254) NOT NULL,
        subject VARCHAR(200) NOT NULL,
        body TEXT NULL,
        sent TINYINT NOT NULL DEFAULT 0,
        note VARCHAR(120) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function nl_db(): PDO {
    $pdo = poll_db();
    static $done = false;
    if (!$done) {
        nl_init_schema($pdo);
        $done = true;
    }
    return $pdo;
}

function nl_meta_get(PDO $pdo, string $k, string $default = ''): string {
    $st = $pdo->prepare('SELECT v FROM nl_meta WHERE k = ?');
    $st->execute([$k]);
    $v = $st->fetchColumn();
    return $v === false ? $default : (string)$v;
}

function nl_meta_set(PDO $pdo, string $k, string $v): void {
    $pdo->prepare('INSERT INTO nl_meta (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)')->execute([$k, $v]);
}

function nl_live(PDO $pdo): bool {
    return nl_meta_get($pdo, 'live', '0') === '1';
}

/** id => ['id','name','schedule','description','active'] from data/newsletters.json. */
function nl_catalog(): array {
    $path = dirname(__DIR__) . '/data/newsletters.json';
    $raw = is_readable($path) ? json_decode((string)file_get_contents($path), true) : null;
    $out = [];
    foreach (is_array($raw['newsletters'] ?? null) ? $raw['newsletters'] : [] as $n) {
        if (is_array($n) && preg_match('/^[a-z0-9][a-z0-9-]{0,23}$/', (string)($n['id'] ?? ''))) {
            $out[(string)$n['id']] = $n;
        }
    }
    return $out;
}

function nl_email_clean(string $raw): ?string {
    $e = strtolower(trim($raw));
    if ($e === '' || strlen($e) > 254 || preg_match('/[\x00-\x1F\x7F\s,;<>]/', $e)) {
        return null;
    }
    return filter_var($e, FILTER_VALIDATE_EMAIL) ? $e : null;
}

/** Reserved test addresses (RFC 2606): accepted while the switch is off, and never actually mailed. */
function nl_is_test_email(string $email): bool {
    $d = substr(strrchr($email, '@') ?: '', 1);
    return (bool)preg_match('/(^|\.)(test|invalid|example|localhost)$/', $d)
        || in_array($d, ['example.com', 'example.org', 'example.net'], true);
}

function nl_email_hash(string $email): string {
    $secret = (string)(poll_config()['hmac_secret'] ?? '');
    if ($secret === '') {
        throw new RuntimeException('hmac secret missing');
    }
    return hash_hmac('sha256', 'nl|' . strtolower($email), $secret);
}

function nl_ip_hash(): string {
    $secret = (string)(poll_config()['hmac_secret'] ?? '');
    return hash_hmac('sha256', 'nl-ip|' . poll_client_ip(), $secret !== '' ? $secret : 'x');
}

function nl_mask_email(string $email): string {
    [$u, $d] = array_pad(explode('@', $email, 2), 2, '');
    $keep = max(1, min(2, strlen($u) - 1));
    return substr($u, 0, $keep) . str_repeat('*', max(2, strlen($u) - $keep)) . '@' . $d;
}

/** Comma list -> sanitized id list (only ids that exist in the catalog). */
function nl_ids_parse(string $csv, array $catalog): array {
    $out = [];
    foreach (explode(',', $csv) as $id) {
        $id = trim($id);
        if ($id !== '' && isset($catalog[$id]) && !in_array($id, $out, true)) {
            $out[] = $id;
        }
    }
    return $out;
}

function nl_ids_from_input($raw, array $catalog): array {
    $list = is_array($raw) ? $raw : ($raw === null || $raw === '' ? [] : explode(',', (string)$raw));
    $out = [];
    foreach ($list as $id) {
        $id = trim((string)$id);
        if (isset($catalog[$id]) && !in_array($id, $out, true)) {
            $out[] = $id;
        }
    }
    return $out;
}

/** The known state of an address (set by the box from Reach), or null when it is not in Reach. */
function nl_state(PDO $pdo, string $email): ?array {
    $st = $pdo->prepare('SELECT ids, status FROM nl_state WHERE email_hash = ?');
    $st->execute([nl_email_hash($email)]);
    $row = $st->fetch();
    return $row ? ['ids' => $row['ids'] === '' ? [] : explode(',', (string)$row['ids']), 'status' => (string)$row['status']] : null;
}

/** New private link token for a known address. Only its hash is stored. */
function nl_issue_token(PDO $pdo, string $email, array $preselect): string {
    $token = bin2hex(random_bytes(32));
    $pdo->prepare('INSERT INTO nl_tokens (token_hash, email, preselect, expires_at) VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL ' . NL_TOKEN_TTL . ' SECOND))')
        ->execute([hash('sha256', $token), $email, implode(',', $preselect)]);
    if (random_int(1, 25) === 1) {
        $pdo->exec('DELETE FROM nl_tokens WHERE expires_at < DATE_SUB(NOW(), INTERVAL 1 DAY)');
        $pdo->exec('DELETE FROM nl_mail_log WHERE created_at < DATE_SUB(NOW(), INTERVAL 30 DAY)');
    }
    return $token;
}

function nl_token_row(PDO $pdo, string $token): ?array {
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
        return null;
    }
    $st = $pdo->prepare('SELECT email, preselect FROM nl_tokens WHERE token_hash = ? AND expires_at > NOW()');
    $st->execute([hash('sha256', $token)]);
    $row = $st->fetch();
    return $row ?: null;
}

function nl_tokens_last_hour(PDO $pdo, string $email): int {
    $st = $pdo->prepare('SELECT COUNT(*) FROM nl_tokens WHERE email = ? AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)');
    $st->execute([$email]);
    return (int)$st->fetchColumn();
}

/**
 * Paul's rule (Dec 10, 2026): every e-mail the site sends starts its subject with the fox emoji and a space.
 * Idempotent: a subject that already starts with the fox is returned unchanged.
 */
if (!function_exists('fvdd_fox_subject')) {
    function fvdd_fox_subject(string $subject): string {
        $subject = ltrim($subject);
        if (strncmp($subject, "\u{1F98A}", 4) === 0) {
            return $subject;
        }
        return "\u{1F98A} " . $subject;
    }
}

/**
 * Send (or, with the switch off / a test address, only log) one plain email. Returns true when handed to the mail system.
 * The body of a mail that was really sent is not kept (it holds a private link).
 */
function nl_send_mail(PDO $pdo, string $to, string $subject, string $text): bool {
    $live = nl_live($pdo) && !nl_is_test_email($to);
    $sent = false;
    $note = $live ? '' : (nl_is_test_email($to) ? 'test address: logged only' : 'switch off: logged only');
    if ($live) {
        $headers = [
            'From: ' . NL_MAIL_NAME . ' <' . NL_MAIL_FROM . '>',
            'Reply-To: ' . NL_MAIL_FROM,
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: 8bit',
            'Auto-Submitted: auto-generated',
            'X-Auto-Response-Suppress: All',
        ];
        $sent = @mail($to, mb_encode_mimeheader(fvdd_fox_subject($subject), 'UTF-8', 'B'), str_replace("\n", "\r\n", $text),
                      implode("\r\n", $headers), '-f' . NL_MAIL_FROM);
        if (!$sent) {
            $note = 'mail() returned false';
            error_log('newsletters: mail() failed');
        }
    }
    $pdo->prepare('INSERT INTO nl_mail_log (email, subject, body, sent, note) VALUES (?, ?, ?, ?, ?)')
        ->execute([$to, mb_substr($subject, 0, 200), $sent ? null : $text, $sent ? 1 : 0, $note]);
    return $sent;
}

function nl_send_manage_link(PDO $pdo, string $email, array $preselect, array $catalog): bool {
    $token = nl_issue_token($pdo, $email, $preselect);
    $url = NL_SITE . '/newsletters/manage/?t=' . $token;
    $names = [];
    foreach ($preselect as $id) {
        if (isset($catalog[$id])) {
            $names[] = (string)$catalog[$id]['name'];
        }
    }
    $ask = $names ? "You asked to get: " . implode(', ', $names) . ".\nOpen the link and tap Save My Choices to confirm.\n\n" : '';
    $text = "Hello,\n\n"
        . "Someone, hopefully you, asked to change the Fox Valley Daily Digest newsletters sent to this email address.\n\n"
        . $ask
        . "Use this private link to review and save your choices. It works for one hour:\n\n"
        . $url . "\n\n"
        . "If you did not ask for this, ignore this message. Nothing changes unless the link is used.\n\n"
        . "Fox Valley Daily Digest\nBatavia · Geneva · St. Charles\n" . NL_SITE . "/\n";
    return nl_send_mail($pdo, $email, 'Your Fox Valley Daily Digest newsletter choices', $text);
}

function nl_h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
