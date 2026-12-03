<?php
/**
 * Ask the Digest live Q&A helpers (official + reader answers).
 * Reuses Ask a Local markdown, bot-key, and webhook plumbing.
 */
declare(strict_types=1);

require_once __DIR__ . '/askalocal-lib.php';

const ASK_MAX_LEN = 300;
const ASK_CITIES = ['batavia' => 'Batavia', 'geneva' => 'Geneva', 'st-charles' => 'St. Charles'];
const ASK_THANKS_PUBLISHED = 'Thanks. Your question is in. Answers usually arrive within minutes and appear on the Ask the Digest page.';
const ASK_THANKS_HELD = 'Thanks. We received your question. It needs a quick review before it appears on the page.';
const ASK_EVENT = 'ask.question';
const ASK_CATEGORIES_FILE = __DIR__ . '/../data/ask-categories.json';

/** Known published questions, mapped by hand from the real question text. */
const ASK_CATEGORY_BACKFILL = [
    2 => 'restaurants-food',           // Texas Roadhouse being built
    4 => 'traffic-roads-transit',      // Rt 38 construction in Geneva
    5 => 'taxes-fees',                 // Geneva property tax due dates / payment
    6 => 'education-schools',          // Batavia High School winter break
];

function ask_categories(): array {
    static $list = null;
    if ($list !== null) {
        return $list;
    }
    $list = [];
    $raw = @file_get_contents(ASK_CATEGORIES_FILE);
    if ($raw !== false) {
        $data = json_decode($raw, true);
        if (is_array($data) && isset($data['categories']) && is_array($data['categories'])) {
            foreach ($data['categories'] as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $slug = strtolower(trim((string)($row['slug'] ?? '')));
                $label = trim((string)($row['label'] ?? ''));
                if ($slug !== '' && $label !== '') {
                    $list[$slug] = $label;
                }
            }
        }
    }
    return $list;
}

function ask_category_ok(string $slug): bool {
    return $slug !== '' && isset(ask_categories()[$slug]);
}

function ask_category_label(string $slug): string {
    $all = ask_categories();
    return $all[$slug] ?? '';
}


function ask_init_schema(PDO $pdo): void {
    poll_init_schema($pdo);
    try {
        if (!aal_has_column($pdo, 'ask_questions', 'webhook_fired_at')) {
            $pdo->exec('ALTER TABLE ask_questions ADD COLUMN webhook_fired_at DATETIME NULL DEFAULT NULL');
        }
    } catch (Throwable $e) {
        error_log('ask schema webhook_fired_at skipped');
    }
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS ask_answers (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            question_id INT UNSIGNED NOT NULL,
            display_name VARCHAR(80) NOT NULL,
            city VARCHAR(40) NOT NULL DEFAULT '',
            body TEXT NOT NULL,
            ip_hash CHAR(64) NOT NULL DEFAULT '',
            status VARCHAR(20) NOT NULL DEFAULT 'published',
            hold_reason VARCHAR(120) DEFAULT NULL,
            report_count INT UNSIGNED NOT NULL DEFAULT 0,
            upvotes INT UNSIGNED NOT NULL DEFAULT 0,
            is_official TINYINT(1) NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX ask_answers_question (question_id, status, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) {
        error_log('ask schema ask_answers skipped');
        return;
    }
    try {
        if (aal_has_column($pdo, 'ask_answers', 'body')) {
            $pdo->exec('ALTER TABLE ask_answers MODIFY body TEXT NOT NULL');
        }
    } catch (Throwable $e) {
        // Leave the existing column type if this host rejects the change.
    }
    try {
        if (!aal_has_column($pdo, 'ask_answers', 'is_official')) {
            $pdo->exec('ALTER TABLE ask_answers ADD COLUMN is_official TINYINT(1) NOT NULL DEFAULT 0');
        }
    } catch (Throwable $e) {
        error_log('ask schema is_official skipped');
    }
    try {
        if (!aal_has_column($pdo, 'ask_answers', 'official_of')) {
            $pdo->exec("ALTER TABLE ask_answers ADD COLUMN official_of INT UNSIGNED
                GENERATED ALWAYS AS (IF(is_official = 1, question_id, NULL)) VIRTUAL");
        }
        if (aal_has_column($pdo, 'ask_answers', 'official_of') && !aal_has_index($pdo, 'ask_answers', 'ask_answers_official_of')) {
            $pdo->exec('ALTER TABLE ask_answers ADD UNIQUE KEY ask_answers_official_of (official_of)');
        }
    } catch (Throwable $e) {
        error_log('ask schema official_of skipped');
    }
    try {
        if (!aal_has_column($pdo, 'ask_questions', 'category')) {
            $pdo->exec("ALTER TABLE ask_questions ADD COLUMN category VARCHAR(64) NOT NULL DEFAULT ''");
        }
        ask_backfill_categories($pdo);
    } catch (Throwable $e) {
        error_log('ask schema category skipped');
    }
}

function ask_backfill_categories(PDO $pdo): void {
    if (!aal_has_column($pdo, 'ask_questions', 'category')) {
        return;
    }
    $st = $pdo->prepare("UPDATE ask_questions SET category = ? WHERE id = ? AND (category IS NULL OR category = '')");
    foreach (ASK_CATEGORY_BACKFILL as $id => $slug) {
        if (ask_category_ok($slug)) {
            $st->execute([$slug, $id]);
        }
    }
}


function ask_public_datetime(string $raw): string {
    $raw = trim($raw);
    if ($raw === '') {
        return '';
    }
    if (preg_match('/[zZ]|[+-]\d{2}:\d{2}$/', $raw)) {
        return $raw;
    }
    try {
        $dt = new DateTimeImmutable($raw, new DateTimeZone('UTC'));
        return $dt->format('c');
    } catch (Throwable $e) {
        return $raw;
    }
}

function ask_city_ok(string $city): bool {
    return isset(ASK_CITIES[$city]);
}

function ask_city_label(string $city): string {
    return ASK_CITIES[$city] ?? $city;
}

function ask_is_test(string $question, string $name = ''): bool {
    foreach ([$question, $name] as $raw) {
        $v = mb_strtolower(ltrim((string)$raw));
        if (str_starts_with($v, 'test:') || str_starts_with($v, 'test :') || str_starts_with($v, '[test]')) {
            return true;
        }
    }
    return false;
}

function ask_is_test_row(array $r): bool {
    return ask_is_test((string)($r['question'] ?? ''), (string)($r['display_name'] ?? ''));
}

function ask_public_question(array $r): array {
    $city = (string)$r['city'];
    $category = strtolower(trim((string)($r['category'] ?? '')));
    if ($category !== '' && !ask_category_ok($category)) {
        $category = '';
    }
    return [
        'id' => (int)$r['id'],
        'display_name' => (string)($r['display_name'] ?? ''),
        'city' => $city,
        'town' => $city,
        'town_label' => ask_city_label($city),
        'category' => $category,
        'category_label' => $category !== '' ? ask_category_label($category) : '',
        'body' => (string)$r['question'],
        'created_at' => ask_public_datetime((string)($r['created_at'] ?? '')),
    ];
}

function ask_public_answer(array $r): array {
    $official = !empty($r['is_official']);
    $body = (string)$r['body'];
    if ($official) {
        $body = aal_polish_official_html($body);
    }
    $city = (string)($r['city'] ?? '');
    return [
        'id' => (int)$r['id'],
        'question_id' => (int)$r['question_id'],
        'display_name' => (string)$r['display_name'],
        'city' => $city,
        'town' => $city,
        'town_label' => ask_city_label($city),
        'body' => $body,
        'body_format' => $official ? 'html' : 'text',
        'is_official' => $official,
        'upvotes' => (int)($r['upvotes'] ?? 0),
        'created_at' => ask_public_datetime((string)($r['created_at'] ?? '')),
    ];
}

/** @return list<array{question:array,answers:list<array>}> */
function ask_live_threads(PDO $pdo): array {
    $qs = $pdo->query("SELECT * FROM ask_questions WHERE status = 'published' ORDER BY created_at DESC, id DESC LIMIT 200")
        ->fetchAll(PDO::FETCH_ASSOC);
    if (!$qs) {
        return [];
    }
    $ids = array_map(static fn($r) => (int)$r['id'], $qs);
    $in = implode(',', array_map('intval', $ids));
    $order = aal_has_column($pdo, 'ask_answers', 'is_official')
        ? 'is_official DESC, upvotes DESC, created_at ASC, id ASC'
        : 'upvotes DESC, created_at ASC, id ASC';
    $ans = $pdo->query("SELECT * FROM ask_answers WHERE status = 'published' AND question_id IN ($in) ORDER BY $order")
        ->fetchAll(PDO::FETCH_ASSOC);
    $byQ = [];
    foreach ($ans as $a) {
        $byQ[(int)$a['question_id']][] = ask_public_answer($a);
    }
    $threads = [];
    foreach ($qs as $q) {
        if (ask_is_test_row($q)) {
            continue;
        }
        $threads[] = [
            'question' => ask_public_question($q),
            'answers' => $byQ[(int)$q['id']] ?? [],
        ];
    }
    return $threads;
}

/**
 * Published or inbox questions with no official answer.
 * TEST posts are never returned. Emails are never included.
 * @return list<array{id:int,text:string,town:string,city:string,created:string,status:string}>
 */
function ask_unanswered(PDO $pdo): array {
    ask_init_schema($pdo);
    $hasOfficial = aal_has_column($pdo, 'ask_answers', 'is_official');
    if ($hasOfficial) {
        $sql = "SELECT q.id, q.question, q.city, q.display_name, q.status, q.created_at
            FROM ask_questions q
            LEFT JOIN ask_answers a
              ON a.question_id = q.id AND a.is_official = 1 AND a.status = 'published'
            WHERE q.status IN ('new', 'published')
              AND a.id IS NULL
            ORDER BY q.created_at ASC, q.id ASC";
    } else {
        $sql = "SELECT q.id, q.question, q.city, q.display_name, q.status, q.created_at
            FROM ask_questions q
            WHERE q.status IN ('new', 'published')
            ORDER BY q.created_at ASC, q.id ASC";
    }
    $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $r) {
        if (ask_is_test_row($r)) {
            continue;
        }
        $city = (string)$r['city'];
        $out[] = [
            'id' => (int)$r['id'],
            'text' => (string)$r['question'],
            'town' => $city,
            'city' => $city,
            'created' => (string)$r['created_at'],
            'status' => (string)$r['status'],
        ];
    }
    return $out;
}

function ask_queue_question_webhook(PDO $pdo, int $id): void {
    try {
        aal_webhook_boot();
        if ($id <= 0) {
            return;
        }
        $st = $pdo->prepare("SELECT * FROM ask_questions WHERE id = ? AND status = 'published'");
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row || ask_is_test_row($row)) {
            return;
        }
        if (aal_has_column($pdo, 'ask_questions', 'webhook_fired_at')) {
            $claim = $pdo->prepare("UPDATE ask_questions SET webhook_fired_at = ? WHERE id = ? AND status = 'published' AND webhook_fired_at IS NULL");
            $claim->execute([poll_now()->format('Y-m-d H:i:s'), $id]);
            if ($claim->rowCount() < 1) {
                return;
            }
        } else {
            static $fired = [];
            if (isset($fired[$id])) {
                return;
            }
            $fired[$id] = true;
        }
        if (!isset($GLOBALS['aal_pending_webhooks']) || !is_array($GLOBALS['aal_pending_webhooks'])) {
            $GLOBALS['aal_pending_webhooks'] = [];
        }
        $GLOBALS['aal_pending_webhooks'][] = [
            'event' => ASK_EVENT,
            'id' => (int)$row['id'],
        ];
    } catch (Throwable $e) {
        error_log('ask webhook queue failed');
    }
}

function ask_set_status(PDO $pdo, int $id, string $status): array {
    $allowed = ['new', 'answered', 'rejected', 'published', 'held'];
    if ($id <= 0 || !in_array($status, $allowed, true)) {
        return ['ok' => false, 'error' => 'id and status (new|answered|rejected|published|held) required'];
    }
    ask_init_schema($pdo);
    $exists = $pdo->prepare('SELECT * FROM ask_questions WHERE id = ? LIMIT 1');
    $exists->execute([$id]);
    $row = $exists->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return ['ok' => false, 'error' => 'not found'];
    }
    $stmt = $pdo->prepare('UPDATE ask_questions SET status = ? WHERE id = ?');
    $stmt->execute([$status, $id]);
    if ($status === 'published' && !ask_is_test_row($row)) {
        ask_queue_question_webhook($pdo, $id);
    }
    return ['ok' => true, 'id' => $id, 'status' => $status];
}

function ask_purge_test(PDO $pdo): int {
    ask_init_schema($pdo);
    $ids = $pdo->query("SELECT id FROM ask_questions
        WHERE question LIKE 'TEST:%' OR question LIKE 'TEST :%' OR question LIKE '[test]%'
           OR question LIKE '[TEST]%'
           OR display_name LIKE 'TEST:%' OR display_name LIKE 'TEST :%'
           OR display_name LIKE '[test]%' OR display_name LIKE '[TEST]%'")
        ->fetchAll(PDO::FETCH_COLUMN);
    $n = 0;
    if ($ids) {
        $in = implode(',', array_map('intval', $ids));
        try {
            $n += (int)$pdo->exec("DELETE FROM ask_answers WHERE question_id IN ($in)");
        } catch (Throwable $e) {
            // Table may not exist on a fresh host.
        }
        $n += (int)$pdo->exec("DELETE FROM ask_questions WHERE id IN ($in)");
    }
    return $n;
}

function ask_post_official(PDO $pdo, int $questionId, string $markdown): array {
    if ($questionId <= 0) {
        return ['ok' => false, 'error' => 'Please choose a question to answer.'];
    }
    $markdown = trim(str_replace("\0", '', $markdown));
    if ($markdown === '') {
        return ['ok' => false, 'error' => 'Please write an official answer.'];
    }
    if (mb_strlen($markdown) > AAL_OFFICIAL_MD_MAX) {
        return ['ok' => false, 'error' => 'Please keep the official answer under 2,500 characters.'];
    }
    $html = aal_official_html($markdown);
    if ($html === '' || mb_strlen(trim(html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8'))) < 10) {
        return ['ok' => false, 'error' => 'The answer was empty after formatting.'];
    }
    if (mb_strlen($html) > AAL_OFFICIAL_HTML_MAX) {
        return ['ok' => false, 'error' => 'The formatted answer is too long.'];
    }
    $plain = $html . ' ' . $markdown;
    if (aal_banned_hit(AAL_OFFICIAL_NAME . ' ' . strip_tags($html) . ' ' . $markdown)) {
        return ['ok' => false, 'error' => 'The answer did not pass the content screen.'];
    }
    if (preg_match('~tricitiescentral~i', $plain)) {
        return ['ok' => false, 'error' => 'Competitor content is not allowed.'];
    }
    ask_init_schema($pdo);
    $st = $pdo->prepare("SELECT * FROM ask_questions WHERE id = ? AND status IN ('new', 'published', 'answered', 'held')");
    $st->execute([$questionId]);
    $q = $st->fetch(PDO::FETCH_ASSOC);
    if (!$q) {
        return ['ok' => false, 'error' => 'That question is not available.'];
    }
    if (ask_is_test_row($q)) {
        return ['ok' => false, 'error' => 'Test questions are not answered on the live page.'];
    }
    $existing = $pdo->prepare("SELECT * FROM ask_answers
        WHERE question_id = ? AND is_official = 1 AND status = 'published' LIMIT 1");
    $existing->execute([$questionId]);
    $row = $existing->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        return ['ok' => true, 'already' => true, 'question_id' => $questionId, 'answer' => ask_public_answer($row)];
    }
    $city = (string)$q['city'];
    if (!ask_city_ok($city)) {
        $city = 'batavia';
    }
    $ipHash = poll_hmac('ask-bot', 'ask-official');
    $pdo->beginTransaction();
    try {
        $ins = $pdo->prepare('INSERT INTO ask_answers
            (question_id, display_name, city, body, ip_hash, status, hold_reason, is_official)
            VALUES (?,?,?,?,?,?,?,1)');
        $ins->execute([$questionId, AAL_OFFICIAL_NAME, $city, $html, $ipHash, 'published', null]);
        $id = (int)$pdo->lastInsertId();
        if ((string)$q['status'] !== 'published') {
            $up = $pdo->prepare("UPDATE ask_questions SET status = 'published' WHERE id = ?");
            $up->execute([$questionId]);
        }
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $existing->execute([$questionId]);
        $row = $existing->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            return ['ok' => true, 'already' => true, 'question_id' => $questionId, 'answer' => ask_public_answer($row)];
        }
        throw $e;
    }
    // Official answers themselves never fire the webhook. If this post
    // published a previously held/new question, wake the routine only if
    // it has never been fired — but the official answer is already here,
    // so skip the wake (no second official post needed).
    $row = [
        'id' => $id,
        'question_id' => $questionId,
        'display_name' => AAL_OFFICIAL_NAME,
        'city' => $city,
        'body' => $html,
        'upvotes' => 0,
        'created_at' => poll_now()->format('Y-m-d H:i:s'),
        'is_official' => 1,
    ];
    return ['ok' => true, 'already' => false, 'question_id' => $questionId, 'answer' => ask_public_answer($row)];
}
