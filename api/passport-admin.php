<?php
/**
 * Token-protected admin hook for the Fox Valley Passport. Used by fox-valley-digest/passport_admin.py.
 * Header X-Pipeline-Token (same token as the other admin hooks). Sends no email.
 * Actions: partners, add_partner, set_partner, codes, set_prize, entries, add_mail_entry, inquiries,
 *          set_inquiry, draw, winners, forfeit, purge_test.
 */
declare(strict_types=1);
require_once __DIR__ . '/passport-lib.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    poll_json(['ok' => false, 'error' => 'POST required'], 405);
}
$cfg = poll_config();
$token = (string)($cfg['pipeline_token'] ?? '');
$given = (string)($_SERVER['HTTP_X_PIPELINE_TOKEN'] ?? '');
if ($token === '' || !hash_equals($token, $given)) {
    poll_json(['ok' => false, 'error' => 'Unauthorized'], 403);
}
$b = json_decode(file_get_contents('php://input') ?: '', true);
$b = is_array($b) ? $b : [];
$action = (string)($b['action'] ?? '');
try {
    $pdo = poll_db();
    pp_init_schema($pdo);
} catch (Throwable $e) {
    poll_json(['ok' => false, 'error' => 'Database unavailable'], 500);
}
$month = (string)($b['month'] ?? pp_month());
if (!pp_valid_month($month)) {
    poll_json(['ok' => false, 'error' => 'month must be YYYY-MM'], 400);
}

function pp_partner_row(PDO $pdo, string $slug): ?array {
    $st = $pdo->prepare('SELECT * FROM passport_partners WHERE slug = ?');
    $st->execute([$slug]);
    return $st->fetch() ?: null;
}

if ($action === 'partners' || $action === 'codes') {
    $rows = $pdo->query('SELECT * FROM passport_partners ORDER BY FIELD(town, "batavia", "geneva", "st-charles"), name')->fetchAll() ?: [];
    $out = [];
    foreach ($rows as $p) {
        $out[] = pp_public_partner($p) + ['id' => (int)$p['id'], 'active' => (bool)$p['active'], 'isTest' => (bool)$p['is_test'],
                                         'code' => pp_code((string)$p['slug'], $month)];
    }
    poll_json(['ok' => true, 'month' => $month, 'partners' => $out]);
}

if ($action === 'add_partner') {
    $slug = strtolower(preg_replace('/[^a-z0-9-]/i', '', (string)($b['slug'] ?? '')) ?? '');
    $name = pp_clean((string)($b['name'] ?? ''), 120);
    $town = (string)($b['town'] ?? '');
    $site = trim((string)($b['website'] ?? ''));
    if ($slug === '' || $name === '' || !isset(PP_TOWNS[$town]) || ($site !== '' && !preg_match('#^https://#', $site))) {
        poll_json(['ok' => false, 'error' => 'slug, name, town (batavia|geneva|st-charles) required; website must be https://'], 400);
    }
    $lat = isset($b['lat']) && $b['lat'] !== null ? (float)$b['lat'] : null;
    $lng = isset($b['lng']) && $b['lng'] !== null ? (float)$b['lng'] : null;
    try {
        $pdo->prepare('INSERT INTO passport_partners (slug, name, town, address, website, blurb, lat, lng, is_test, created_at) VALUES (?,?,?,?,?,?,?,?,?,?)')
            ->execute([$slug, $name, $town, pp_clean((string)($b['address'] ?? ''), 200), $site,
                       pp_clean((string)($b['blurb'] ?? ''), 200), $lat, $lng, !empty($b['is_test']) ? 1 : 0, poll_now()->format('Y-m-d H:i:s')]);
    } catch (PDOException $e) {
        poll_json(['ok' => false, 'error' => 'A partner with that slug already exists'], 409);
    }
    poll_json(['ok' => true, 'slug' => $slug, 'code' => pp_code($slug, $month)]);
}

if ($action === 'set_partner') {
    $p = pp_partner_row($pdo, (string)($b['slug'] ?? ''));
    if (!$p) {
        poll_json(['ok' => false, 'error' => 'No such partner'], 404);
    }
    $fields = [];
    $vals = [];
    foreach (['name' => 120, 'address' => 200, 'blurb' => 200, 'website' => 300] as $f => $max) {
        if (array_key_exists($f, $b)) {
            $fields[] = "$f = ?";
            $vals[] = pp_clean((string)$b[$f], $max);
        }
    }
    foreach (['lat', 'lng'] as $f) {
        if (array_key_exists($f, $b)) {
            $fields[] = "$f = ?";
            $vals[] = $b[$f] === null ? null : (float)$b[$f];
        }
    }
    if (array_key_exists('active', $b)) {
        $fields[] = 'active = ?';
        $vals[] = $b['active'] ? 1 : 0;
    }
    if ($fields) {
        $vals[] = $p['id'];
        $pdo->prepare('UPDATE passport_partners SET ' . implode(', ', $fields) . ' WHERE id = ?')->execute($vals);
    }
    poll_json(['ok' => true, 'updated' => count($fields)]);
}

if ($action === 'set_prize') {
    $p = pp_partner_row($pdo, (string)($b['slug'] ?? ''));
    $desc = pp_clean((string)($b['description'] ?? ''), 200);
    if (!$p || $desc === '') {
        poll_json(['ok' => false, 'error' => 'slug of an existing partner and a description are required'], 400);
    }
    $pdo->prepare('INSERT INTO passport_prizes (month, partner_id, description) VALUES (?,?,?)
                   ON DUPLICATE KEY UPDATE partner_id = VALUES(partner_id), description = VALUES(description)')
        ->execute([$month, $p['id'], $desc]);
    poll_json(['ok' => true, 'prize' => pp_prize($pdo, $month)]);
}

if ($action === 'entries') {
    $full = !empty($b['full_email']);
    $st = $pdo->prepare('SELECT c.id, c.day, c.method, c.email, c.first_name, c.is_test, c.created_at, IFNULL(p.name, "") AS shop
        FROM passport_checkins c LEFT JOIN passport_partners p ON p.id = c.partner_id WHERE c.month = ? ORDER BY c.id');
    $st->execute([$month]);
    $rows = [];
    $people = [];
    foreach ($st->fetchAll() ?: [] as $r) {
        $people[$r['email']] = ($people[$r['email']] ?? 0) + ($r['is_test'] ? 0 : 1);
        $rows[] = ['id' => (int)$r['id'], 'day' => $r['day'], 'method' => $r['method'], 'shop' => $r['shop'] ?: '(free / mail-in)',
                   'first' => $r['first_name'], 'email' => $full ? $r['email'] : pp_mask_email($r['email']),
                   'test' => (bool)$r['is_test'], 'at' => $r['created_at']];
    }
    $real = array_filter($rows, fn($r) => !$r['test']);
    poll_json(['ok' => true, 'month' => $month, 'entries' => $rows, 'total' => count($real),
               'people' => count(array_filter($people))]);
}

if ($action === 'add_mail_entry') {
    $email = strtolower(trim((string)($b['email'] ?? '')));
    $first = pp_clean((string)($b['first_name'] ?? ''), 40);
    $day = (string)($b['day'] ?? poll_now()->format('Y-m-d'));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $first === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
        poll_json(['ok' => false, 'error' => 'email, first_name and day (YYYY-MM-DD received) are required'], 400);
    }
    try {
        $pdo->prepare("INSERT INTO passport_checkins (month, day, partner_id, method, email, email_hash, first_name, created_at) VALUES (?,?,0,'mail',?,?,?,?)")
            ->execute([substr($day, 0, 7), $day, $email, pp_email_hash($email), $first, poll_now()->format('Y-m-d H:i:s')]);
    } catch (PDOException $e) {
        poll_json(['ok' => false, 'error' => 'This person already has a free or mail-in entry for that day'], 409);
    }
    poll_json(['ok' => true, 'id' => (int)$pdo->lastInsertId()]);
}

if ($action === 'inquiries') {
    $rows = $pdo->query('SELECT id, shop_name, contact_name, contact, town, message, status, created_at FROM passport_inquiries ORDER BY id DESC LIMIT 500')->fetchAll() ?: [];
    poll_json(['ok' => true, 'inquiries' => $rows]);
}

if ($action === 'set_inquiry') {
    $status = (string)($b['status'] ?? '');
    if (!in_array($status, ['new', 'contacted', 'joined', 'declined'], true)) {
        poll_json(['ok' => false, 'error' => 'status: new|contacted|joined|declined'], 400);
    }
    $pdo->prepare('UPDATE passport_inquiries SET status = ? WHERE id = ?')->execute([$status, (int)($b['id'] ?? 0)]);
    poll_json(['ok' => true]);
}

if ($action === 'draw') {
    if ($month >= pp_month() && empty($b['force'])) {
        poll_json(['ok' => false, 'error' => "$month is still open; draw on or after the 1st of the next month"], 400);
    }
    $pending = $pdo->prepare("SELECT COUNT(*) FROM passport_winners WHERE month = ? AND status IN ('pending','claimed')");
    $pending->execute([$month]);
    if ((int)$pending->fetchColumn() > 0) {
        poll_json(['ok' => false, 'error' => 'This month already has a pending or claimed winner. Use forfeit first to redraw.'], 409);
    }
    // Everyone who already won this month (a forfeited winner) is left out of a redraw.
    $where = "c.month = ? AND c.is_test = 0 AND c.email_hash NOT IN (SELECT email_hash FROM passport_winners WHERE month = ?)";
    $cnt = $pdo->prepare("SELECT COUNT(*) FROM passport_checkins c WHERE $where");
    $cnt->execute([$month, $month]);
    $n = (int)$cnt->fetchColumn();
    if ($n === 0) {
        poll_json(['ok' => false, 'error' => 'No eligible entries for ' . $month], 404);
    }
    // One row per entry, so a person with more check-ins has proportionally better odds.
    $pick = random_int(0, $n - 1);
    $st = $pdo->prepare("SELECT c.* FROM passport_checkins c WHERE $where ORDER BY c.id LIMIT 1 OFFSET $pick");
    $st->execute([$month, $month]);
    $row = $st->fetch();
    $tok = bin2hex(random_bytes(16));
    $now = poll_now();
    $pdo->prepare('INSERT INTO passport_winners (month, checkin_id, email_hash, token_hash, drawn_at, expires_at) VALUES (?,?,?,?,?,?)')
        ->execute([$month, $row['id'], $row['email_hash'], hash('sha256', $tok), $now->format('Y-m-d H:i:s'),
                   $now->modify('+' . PP_CLAIM_DAYS . ' days')->format('Y-m-d H:i:s')]);
    $cnt2 = $pdo->prepare('SELECT COUNT(*) FROM passport_checkins WHERE month = ? AND email_hash = ? AND is_test = 0');
    $cnt2->execute([$month, $row['email_hash']]);
    poll_json(['ok' => true, 'month' => $month, 'eligibleEntries' => $n, 'winner' => [
        'first' => $row['first_name'], 'email' => $row['email'], 'entries' => (int)$cnt2->fetchColumn()],
        'claimUrl' => 'https://foxvalleydailydigest.com/passport/claim/?t=' . $tok,
        'expires' => $now->modify('+' . PP_CLAIM_DAYS . ' days')->format('Y-m-d H:i'), 'prize' => pp_prize($pdo, $month)]);
}

if ($action === 'winners') {
    $rows = $pdo->query('SELECT w.id, w.month, w.status, w.claim_code, w.drawn_at, w.expires_at, w.claimed_at, c.first_name, c.email
        FROM passport_winners w JOIN passport_checkins c ON c.id = w.checkin_id ORDER BY w.id DESC LIMIT 100')->fetchAll() ?: [];
    foreach ($rows as &$r) {
        $r['email'] = pp_mask_email((string)$r['email']);
    }
    poll_json(['ok' => true, 'winners' => $rows]);
}

if ($action === 'forfeit') {
    $pdo->prepare("UPDATE passport_winners SET status = 'forfeited' WHERE month = ? AND status = 'pending'")->execute([$month]);
    poll_json(['ok' => true]);
}

if ($action === 'purge_test') {
    $ids = $pdo->query('SELECT id FROM passport_partners WHERE is_test = 1')->fetchAll(PDO::FETCH_COLUMN) ?: [];
    $d = 0;
    if ($ids) {
        $in = implode(',', array_map('intval', $ids));
        $d += (int)$pdo->exec("DELETE FROM passport_checkins WHERE partner_id IN ($in) OR is_test = 1");
        $pdo->exec("DELETE FROM passport_prizes WHERE partner_id IN ($in)");
        $pdo->exec("DELETE FROM passport_partners WHERE id IN ($in)");
    }
    $d += (int)$pdo->exec("DELETE FROM passport_checkins WHERE LOWER(first_name) LIKE 'test%' OR email LIKE '%@example.com'");
    $d += (int)$pdo->exec("DELETE FROM passport_inquiries WHERE LOWER(shop_name) LIKE 'test%'");
    $pdo->exec("DELETE FROM passport_winners WHERE checkin_id NOT IN (SELECT id FROM passport_checkins)");
    poll_json(['ok' => true, 'deleted' => $d, 'partners' => count($ids)]);
}

if ($action === 'ip_check') {  // diagnostics for rate limiting: what the server sees for THIS admin request
    $ip = poll_client_ip();
    $h = pp_ip_key('passport');
    $st = $pdo->prepare('SELECT window_start, hits FROM vote_hits WHERE ip_hash = ? ORDER BY window_start DESC LIMIT 3');
    $st->execute([$h]);
    poll_json(['ok' => true, 'remote' => (string)($_SERVER['REMOTE_ADDR'] ?? ''), 'xff' => (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''),
               'real' => (string)($_SERVER['HTTP_X_REAL_IP'] ?? ''), 'cf' => (string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''),
               'chosen' => $ip, 'hits' => $st->fetchAll()]);
}

poll_json(['ok' => false, 'error' => 'Unknown action'], 400);
