<?php
/**
 * Community Board (/community/): Shout-Outs, Lost & Found Pets, Milestones.
 * Uses the poll database and config (outside public_html). Sends no email.
 *
 * Hold policy:
 *   Shout-Outs auto-publish when the text is clean (no vulgar, sexual, hateful or
 *   disrespectful language). A photo is held privately, checked for nudity on the box,
 *   then published automatically or left for review if it is flagged.
 *   Flagged Shout-Outs stay held (never public) and wake the screening routine.
 *   When a published Shout-Out is clearly aimed at Paul Allyn or at the website,
 *   a short public thank-you from Paul is stored on the post and shown under it.
 *   Held posts never get a reply until they are published. No email is sent.
 *   Milestones are always held for review. Milestone photos are held with the post.
 *   Lost & Found Pets publish at once when the screen is clean (they're urgent);
 *   a pet photo is always held and appears only after approval.
 * Pets expire after 30 days; a "Reunited" pet stays up 7 more days with a badge.
 * Contact for pets is the poster's choice: a relay through the Digest (default),
 * a phone number they opt to show, or an email revealed only on a click
 * (never printed in the page or the JSON feed).
 */
declare(strict_types=1);
require_once __DIR__ . '/submit-lib.php';
require_once __DIR__ . '/photo-lib.php';
require_once __DIR__ . '/deals-guard.php';
require_once __DIR__ . '/neighbors-video-lib.php';
require_once __DIR__ . '/shoutout-reply.php';

const NB_BOARDS = ['shoutout' => 'Shout-Out', 'pet' => 'Lost & Found Pet', 'milestone' => 'Milestone'];
const NB_CITIES = ['batavia' => 'Batavia', 'geneva' => 'Geneva', 'st-charles' => 'St. Charles'];
const NB_PET_KINDS = ['lost' => 'Lost', 'found' => 'Found'];
const NB_SPECIES = ['dog' => 'Dog', 'cat' => 'Cat', 'bird' => 'Bird', 'rabbit' => 'Rabbit', 'other' => 'Other'];
const NB_MILESTONES = [
    'birthday' => 'Birthday', 'anniversary' => 'Anniversary', 'graduation' => 'Graduation',
    'new-baby' => 'New Baby', 'eagle-scout' => 'Eagle Scout', 'other' => 'Other',
];
const NB_CONTACT_MODES = ['relay', 'phone', 'email'];
const NB_MSG_MAX = 500;
const NB_PET_DAYS = 30;
const NB_REUNITED_DAYS = 7;
const NB_POST_DAYS = 60;
const NB_DAILY_AUTOPUBLISH = 20;
const NB_PHOTO_MAX_BYTES = 8388608;
const NB_PHOTO_MIN_EDGE = 400;
// Shout-Out photos follow the Reader Photos rules (photo-lib.php): 10 MB, at least 600 px.
const NB_SHOUTOUT_PHOTO_MAX_BYTES = PHOTO_MAX_BYTES;
const NB_SHOUTOUT_PHOTO_MIN_EDGE = 600;
const NB_LOCAL_ZIPS = ['60510', '60134', '60174', '60175', '60119', '60539', '60185', '60184'];
const NB_BOUNDS = [41.78, -88.45, 42.00, -88.18];
const NB_TOWN_CENTERS = [
    'batavia' => [41.8500, -88.3126],
    'geneva' => [41.8875, -88.3054],
    'st-charles' => [41.9139, -88.3087],
];
const NB_GEO_UA = 'FoxValleyDailyDigest/1.0 (https://foxvalleydailydigest.com/community/; lost-pet map geocoding)';

function nb_init_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS neighbors_posts (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        board VARCHAR(12) NOT NULL,
        kind VARCHAR(16) NOT NULL DEFAULT '',
        species VARCHAR(12) NULL,
        title VARCHAR(140) NOT NULL,
        title_key VARCHAR(140) NOT NULL,
        city VARCHAR(16) NOT NULL,
        message VARCHAR(600) NOT NULL,
        from_name VARCHAR(80) NULL,
        seen_place VARCHAR(160) NULL,
        seen_date DATE NULL,
        lat DECIMAL(9,6) NULL,
        lng DECIMAL(9,6) NULL,
        geocode_status VARCHAR(20) NULL,
        contact_mode VARCHAR(8) NOT NULL DEFAULT 'relay',
        phone VARCHAR(20) NULL,
        email VARCHAR(254) NOT NULL,
        photo TEXT NULL,
        photo_status VARCHAR(12) NOT NULL DEFAULT 'none',
        owner_token CHAR(64) NULL,
        ip_hash CHAR(64) NOT NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'held',
        hold_reason VARCHAR(255) NULL,
        report_count INT UNSIGNED NOT NULL DEFAULT 0,
        reunited_at DATETIME NULL,
        expires_at DATETIME NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_nb_status (status, board, expires_at, created_at),
        KEY idx_nb_title (title_key),
        KEY idx_nb_ip (ip_hash, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS neighbors_messages (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        post_id INT UNSIGNED NOT NULL,
        sender_name VARCHAR(80) NOT NULL,
        sender_contact VARCHAR(254) NOT NULL,
        message VARCHAR(600) NOT NULL,
        ip_hash CHAR(64) NOT NULL,
        status VARCHAR(12) NOT NULL DEFAULT 'new',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_nbm_post (post_id, created_at),
        KEY idx_nbm_status (status, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS neighbors_geocode_cache (
        addr_key VARCHAR(191) NOT NULL PRIMARY KEY,
        lat DECIMAL(9,6) NOT NULL,
        lng DECIMAL(9,6) NOT NULL,
        display_name VARCHAR(255) NULL,
        source VARCHAR(20) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    static $migrated = false;
    if ($migrated) {
        return;
    }
    $migrated = true;
    try {
        if (function_exists('aal_has_column') && !aal_has_column($pdo, 'neighbors_posts', 'webhook_fired_at')) {
            $pdo->exec("ALTER TABLE neighbors_posts ADD COLUMN webhook_fired_at DATETIME NULL DEFAULT NULL");
        }
        if (function_exists('aal_has_column') && !aal_has_column($pdo, 'neighbors_posts', 'video_status')) {
            $pdo->exec("ALTER TABLE neighbors_posts ADD COLUMN video TEXT NULL, ADD COLUMN video_status VARCHAR(12) NOT NULL DEFAULT 'none'");
        }
        if (function_exists('aal_has_column') && !aal_has_column($pdo, 'neighbors_posts', 'editor_reply')) {
            $pdo->exec("ALTER TABLE neighbors_posts ADD COLUMN editor_reply TEXT NULL DEFAULT NULL, ADD COLUMN editor_reply_at DATETIME NULL DEFAULT NULL");
        }
    } catch (Throwable $e) {
        error_log('neighbors schema migration skipped');
    }
}

function nb_is_test(string $s): bool {
    return (bool)preg_match('/^\s*(test:|\[test\])/i', $s);
}

function nb_has_contact(string $s): bool {
    return (bool)(preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $s)
        || preg_match('/(?:\+?1[\s.\-]?)?(?:\(?\d{3}\)?[\s.\-]*)\d{3}[\s.\-]?\d{4}\b/', $s));
}

function nb_strip_contacts(string $s): string {
    $s = preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '', $s) ?? $s;
    $s = preg_replace('/(?:\+?1[\s.\-]?)?(?:\(?\d{3}\)?[\s.\-]*)\d{3}[\s.\-]?\d{4}\b/', '', $s) ?? $s;
    $s = preg_replace('/\s+/u', ' ', $s) ?? $s;
    return trim($s, " \t\n\r\0\x0B,;/|-");
}

function nb_normalize_phone(string $raw): ?string {
    $d = preg_replace('/\D/', '', $raw) ?? '';
    if (strlen($d) === 11 && str_starts_with($d, '1')) {
        $d = substr($d, 1);
    }
    if (strlen($d) !== 10) {
        return null;
    }
    return sprintf('(%s) %s-%s', substr($d, 0, 3), substr($d, 3, 3), substr($d, 6));
}

/* ---------------- geocoding (Census first, then Nominatim; like For Sale) ---------------- */

function nb_in_bounds(float $lat, float $lng): bool {
    return $lat >= NB_BOUNDS[0] && $lat <= NB_BOUNDS[2] && $lng >= NB_BOUNDS[1] && $lng <= NB_BOUNDS[3];
}

function nb_http_get(string $url, int $timeout = 8): ?string {
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3, CURLOPT_USERAGENT => NB_GEO_UA, CURLOPT_HTTPHEADER => ['Accept: application/json'],
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ($body === false || $code >= 400) ? null : (string)$body;
    }
    $ctx = stream_context_create(['http' => ['method' => 'GET', 'timeout' => $timeout,
        'header' => "Accept: application/json\r\nUser-Agent: " . NB_GEO_UA . "\r\n"]]);
    $body = @file_get_contents($url, false, $ctx);
    return $body === false ? null : $body;
}

function nb_geocode_lookup(string $place, string $city): ?array {
    $cityName = NB_CITIES[$city] ?? $city;
    $q = trim($place);
    if (!preg_match('/\b(Batavia|Geneva|St\.?\s*Charles|Saint\s+Charles)\b/i', $q)) {
        $q .= ', ' . $cityName . ', IL';
    } elseif (!preg_match('/\bIL\b|\bIllinois\b/i', $q)) {
        $q .= ', IL';
    }
    // Census handles street addresses; it can't do landmarks or corners, so Nominatim is the fallback.
    if (preg_match('/^\s*\d+\s+\S+/', $place)) {
        $body = nb_http_get('https://geocoding.geo.census.gov/geocoder/locations/onelineaddress?'
            . http_build_query(['address' => $q, 'benchmark' => 'Public_AR_Current', 'format' => 'json']), 8);
        if ($body) {
            $data = json_decode($body, true);
            $m = $data['result']['addressMatches'][0] ?? null;
            if (is_array($m)) {
                $lng = (float)($m['coordinates']['x'] ?? 0);
                $lat = (float)($m['coordinates']['y'] ?? 0);
                if ($lat && $lng && nb_in_bounds($lat, $lng)) {
                    return ['lat' => round($lat, 6), 'lng' => round($lng, 6), 'display' => (string)($m['matchedAddress'] ?? $q), 'source' => 'census'];
                }
            }
        }
    }
    $qq = str_replace(['&', ' and ', ' @ '], [' & ', ' & ', ' & '], $q);
    $body = nb_http_get('https://nominatim.openstreetmap.org/search?' . http_build_query([
        'q' => $qq, 'format' => 'json', 'limit' => 1, 'countrycodes' => 'us',
        'viewbox' => NB_BOUNDS[1] . ',' . NB_BOUNDS[2] . ',' . NB_BOUNDS[3] . ',' . NB_BOUNDS[0], 'bounded' => 1,
    ]), 8);
    if ($body) {
        $data = json_decode($body, true);
        $m = is_array($data) ? ($data[0] ?? null) : null;
        if (is_array($m)) {
            $lat = (float)($m['lat'] ?? 0);
            $lng = (float)($m['lon'] ?? 0);
            if ($lat && $lng && nb_in_bounds($lat, $lng)) {
                return ['lat' => round($lat, 6), 'lng' => round($lng, 6), 'display' => (string)($m['display_name'] ?? $q), 'source' => 'nominatim'];
            }
        }
    }
    return null;
}

function nb_geocode(PDO $pdo, string $place, string $city): ?array {
    $key = mb_substr(trim(preg_replace('/[^a-z0-9]+/', ' ', mb_strtolower($place . '|' . $city)) ?? ''), 0, 191);
    if ($key === '') {
        return null;
    }
    $st = $pdo->prepare('SELECT lat, lng, display_name, source FROM neighbors_geocode_cache WHERE addr_key = ?');
    $st->execute([$key]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        return ['lat' => (float)$row['lat'], 'lng' => (float)$row['lng'], 'display' => (string)$row['display_name'], 'source' => (string)$row['source']];
    }
    $hit = nb_geocode_lookup($place, $city);
    if ($hit) {
        try {
            $pdo->prepare('INSERT INTO neighbors_geocode_cache (addr_key, lat, lng, display_name, source) VALUES (?,?,?,?,?)')
                ->execute([$key, $hit['lat'], $hit['lng'], mb_substr((string)$hit['display'], 0, 255), $hit['source']]);
        } catch (Throwable $e) {
            // best effort
        }
    }
    return $hit;
}

function nb_town_pin(string $city, int $id): array {
    $c = NB_TOWN_CENTERS[$city] ?? NB_TOWN_CENTERS['geneva'];
    $seed = ($id * 1103515245 + 12345) & 0x7fffffff;
    $ang = ($seed % 360) * M_PI / 180;
    $dist = 0.0015 + (($seed >> 9) % 80) / 100000.0;
    return [round($c[0] + $dist * sin($ang), 5), round($c[1] + ($dist * cos($ang)) / max(0.2, cos(deg2rad($c[0]))), 5)];
}

/* ---------------- screening ---------------- */

/** Reasons to hold (empty = clean). */
function nb_screen(PDO $pdo, array $p): array {
    $why = [];
    $text = $p['title'] . ' ' . $p['message'] . ' ' . ($p['from_name'] ?? '') . ' ' . ($p['seen_place'] ?? '');
    $lower = ' ' . mb_strtolower($text) . ' ';
    foreach (SUBMIT_BANNED as $w) {
        if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($w, '/') . '(?![\p{L}\p{N}])/u', $lower)) {
            $why[] = 'banned word';
            break;
        }
    }
    foreach (['wire transfer', 'western union', 'gift card', 'reward money upfront', 'send payment', 'zelle first', 'cash app first', 'shipping fee', 'rehoming fee', 'adoption fee', 'for sale', 'puppies for', 'kittens for'] as $w) {
        if (str_contains($lower, $w)) {
            $why[] = 'scam or sale language';
            break;
        }
    }
    if (!empty($p['had_contact'])) {
        $why[] = 'contact info in public text';
    }
    if (submit_url_count($text) > 0) {
        $why[] = 'link in text';
    }
    foreach (SUBMIT_BAD_HOSTS as $h) {
        if (stripos($text, $h) !== false) {
            $why[] = 'blocked link';
            break;
        }
    }
    $titleNoTest = preg_replace('/^\s*(test:|\[test\])\s*/i', '', $p['title']) ?? $p['title'];
    if (submit_caps_ratio($titleNoTest) > 0.7 || submit_caps_ratio($p['message']) > 0.6) {
        $why[] = 'all caps';
    }
    if (preg_match('/(.)\1{5,}|[!?$]{4,}/u', $text)) {
        $why[] = 'repeated characters';
    }
    $letters = preg_replace('/[^\p{L}]/u', '', $text) ?? '';
    $latin = preg_replace('/[^\p{Latin}]/u', '', $letters) ?? '';
    if (mb_strlen($letters) > 20 && mb_strlen($latin) / max(1, mb_strlen($letters)) < 0.7) {
        $why[] = 'mostly non-Latin text';
    }
    if (preg_match('~tricitiescentral~i', $text)) {
        $why[] = 'competitor content';
    }
    $dup = $pdo->prepare("SELECT id FROM neighbors_posts WHERE board = ? AND title_key = ? AND status IN ('published','held') AND created_at >= (NOW() - INTERVAL 30 DAY) LIMIT 1");
    $dup->execute([$p['board'], $p['title_key']]);
    if ($dup->fetchColumn()) {
        $why[] = 'duplicate';
    }
    $flood = (int)$pdo->query("SELECT COUNT(*) FROM neighbors_posts WHERE status = 'published' AND created_at >= (NOW() - INTERVAL 1 DAY)")->fetchColumn();
    if ($flood >= NB_DAILY_AUTOPUBLISH) {
        $why[] = 'daily auto-publish limit';
    }
    return array_values(array_unique($why));
}


/** Whole-word insult / harassment / disrespect phrases for Shout-Outs. */
const NB_INSULT_PHRASES = [
    'idiot', 'idiots', 'moron', 'morons', 'imbecile', 'imbeciles',
    'loser', 'losers', 'pathetic', 'worthless', 'scumbag', 'scumbags',
    'stupid', 'dumb', 'shut up', 'shut your mouth', 'you suck', 'he sucks', 'she sucks', 'they suck',
    'i hate you', 'i hate him', 'i hate her', 'i hate them',
    'go die', 'drop dead', 'rot in hell', 'piece of trash', 'piece of garbage', 'piece of crap',
    'you are trash', 'you are garbage', 'you are a joke', 'nobody likes you', 'everyone hates you',
    'kill yourself', 'kys', 'eat shit', 'piss off', 'worst person',
];

/**
 * Content screen for Shout-Outs. Empty list = clean (auto-publish).
 * Reuses the Local Deals family-friendly guard for vulgar / sexual / hate language,
 * plus insult and disrespect phrases. Political and commercial "unsafe" deal
 * categories are not applied (Paul's rule is nude, vulgar, or disrespectful).
 * The matched word is never returned or stored.
 */
function nb_shoutout_screen(string $title, string $message, string $from = ''): array {
    $why = [];
    $strip = static function (string $s): string {
        $s = preg_replace('/^\s*(test:|\[test\])\s*/i', '', $s) ?? $s;
        return preg_replace('/\bFLAG-AUTO-PHOTO-BLOCK\b/i', ' ', $s) ?? $s;
    };
    $fields = ['honoree' => $strip($title), 'message' => $strip($message), 'from' => $strip($from)];
    foreach (deals_guard_text($fields) as $hit) {
        $cat = (string)($hit['category'] ?? '');
        if (in_array($cat, ['vulgar', 'sexual', 'hate'], true)) {
            $label = $cat === 'hate' ? 'hateful language' : ($cat === 'sexual' ? 'sexual language' : 'vulgar language');
            $why[] = $label;
        }
    }
    $blob = mb_strtolower(trim($fields['honoree'] . ' ' . $fields['message'] . ' ' . $fields['from']));
    $blob = preg_replace("/\s+/u", ' ', $blob) ?? $blob;
    foreach (NB_INSULT_PHRASES as $p) {
        $re = '/(?<![\p{L}\p{N}])' . preg_quote($p, '/') . '(?![\p{L}\p{N}])/u';
        if (preg_match($re, $blob)) {
            $why[] = 'disrespectful language';
            break;
        }
    }
    $public = $title . ' ' . $message . ' ' . $from;
    if (submit_url_count($public) > 0) {
        $why[] = 'link in text';
    }
    if (preg_match('~tricitiescentral~i', $public)) {
        $why[] = 'competitor content';
    }
    return array_values(array_unique($why));
}

/**
 * Queue a fire-and-forget wake for a Shout-Out that needs the box routine.
 * Events: shoutout.held (text flagged; never public) or shoutout.photo (text is live, photo held for the nudity check).
 * At most one POST per post (claimed in webhook_fired_at), never for TEST posts,
 * sent after the reader's response is finished, 3 second timeout. Never throws.
 */
function nb_queue_webhook(PDO $pdo, int $id, string $event): void {
    try {
        aal_webhook_boot();
        if ($id <= 0 || !in_array($event, ['shoutout.held', 'shoutout.photo'], true)) {
            return;
        }
        $st = $pdo->prepare('SELECT id, board, title, message, status, photo_status, video_status, hold_reason FROM neighbors_posts WHERE id = ?');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row || (string)$row['board'] !== 'shoutout') {
            return;
        }
        if (nb_is_test((string)$row['title']) || nb_is_test((string)$row['message'])) {
            return;
        }
        $claim = $pdo->prepare('UPDATE neighbors_posts SET webhook_fired_at = ? WHERE id = ? AND webhook_fired_at IS NULL');
        $claim->execute([poll_now()->format('Y-m-d H:i:s'), $id]);
        if ($claim->rowCount() < 1) {
            return;
        }
        if (!isset($GLOBALS['aal_pending_webhooks']) || !is_array($GLOBALS['aal_pending_webhooks'])) {
            $GLOBALS['aal_pending_webhooks'] = [];
        }
        $GLOBALS['aal_pending_webhooks'][] = [
            'event' => $event,
            'id' => $id,
            'board' => 'shoutout',
            'status' => (string)$row['status'],
            'photo_status' => (string)$row['photo_status'],
            'video_status' => (string)($row['video_status'] ?? 'none'),
            'reason' => (string)($row['hold_reason'] ?? ''),
        ];
    } catch (Throwable $e) {
        error_log('neighbors webhook queue failed');
    }
}

/* ---------------- public rows + JSON feed ---------------- */

function nb_public_row(array $r, DateTimeImmutable $now): array {
    $id = (int)$r['id'];
    $board = (string)$r['board'];
    $city = (string)$r['city'];
    $photo = null;
    if (($r['photo_status'] ?? '') === 'published' && !empty($r['photo'])) {
        $ph = json_decode((string)$r['photo'], true);
        if (is_array($ph) && str_starts_with((string)($ph['src'] ?? ''), '/images/neighbors/')) {
            $thumb = (string)($ph['thumb'] ?? $ph['src']);
            $photo = [
                'src' => (string)$ph['src'],
                'thumb' => str_starts_with($thumb, '/images/neighbors/') ? $thumb : (string)$ph['src'],
                'w' => (int)($ph['w'] ?? 0), 'h' => (int)($ph['h'] ?? 0),
                'alt' => mb_substr(trim(strip_tags((string)($ph['alt'] ?? ''))), 0, 160),
            ];
        }
    }
    $video = null;
    if (($r['video_status'] ?? '') === 'published' && !empty($r['video'])) {
        $vd = json_decode((string)$r['video'], true);
        if (is_array($vd) && preg_match('~^/images/neighbors/video/\d+\.mp4$~', (string)($vd['src'] ?? ''))
            && preg_match('~^/images/neighbors/video/\d+-poster\.jpg$~', (string)($vd['poster'] ?? ''))) {
            $video = [
                'src' => (string)$vd['src'], 'poster' => (string)$vd['poster'],
                'w' => (int)($vd['w'] ?? 0), 'h' => (int)($vd['h'] ?? 0),
                'duration' => (float)($vd['duration'] ?? 0),
                'alt' => mb_substr(trim(strip_tags((string)($vd['alt'] ?? ''))), 0, 160),
            ];
        }
    }
    $out = [
        'id' => $id,
        'board' => $board,
        'kind' => (string)$r['kind'],
        'title' => nb_strip_contacts((string)$r['title']),
        'city' => $city,
        'message' => nb_strip_contacts((string)$r['message']),
        'from' => nb_strip_contacts((string)($r['from_name'] ?? '')),
        'photo' => $photo,
        'video' => $video,
        'posted' => substr((string)$r['created_at'], 0, 10),
        'posted_at' => str_replace(' ', 'T', (string)$r['created_at']),
    ];
    if ($board === 'shoutout') {
        $reply = nb_editor_reply_public(isset($r['editor_reply']) ? (string)$r['editor_reply'] : null);
        if ($reply) {
            $out['reply'] = $reply;
        }
    }
    if ($board === 'pet') {
        $lat = $r['lat'] !== null && $r['lat'] !== '' ? (float)$r['lat'] : null;
        $lng = $r['lng'] !== null && $r['lng'] !== '' ? (float)$r['lng'] : null;
        $pin = 'place';
        if ($lat === null || $lng === null || !nb_in_bounds($lat, $lng)) {
            [$lat, $lng] = nb_town_pin($city, $id);
            $pin = 'town';
        }
        $mode = (string)$r['contact_mode'];
        $out += [
            'species' => (string)($r['species'] ?? ''),
            'seen_place' => nb_strip_contacts((string)($r['seen_place'] ?? '')),
            'seen_date' => substr((string)($r['seen_date'] ?? ''), 0, 10),
            'lat' => $lat,
            'lng' => $lng,
            'pin_kind' => $pin,
            'contact' => $mode,
            'phone' => $mode === 'phone' ? (string)($r['phone'] ?? '') : '',
            'reunited' => !empty($r['reunited_at']),
            'photo_pending' => ($r['photo_status'] ?? '') === 'held',
            'expires' => substr((string)$r['expires_at'], 0, 10),
        ];
    }
    return $out;
}

function nb_live_rows(PDO $pdo, DateTimeImmutable $now): array {
    $stmt = $pdo->prepare("SELECT * FROM neighbors_posts WHERE status = 'published' AND expires_at >= ? ORDER BY created_at DESC LIMIT 300");
    $stmt->execute([$now->format('Y-m-d H:i:s')]);
    $rows = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $rows[] = nb_public_row($r, $now);
    }
    return $rows;
}

function nb_site_base(): string {
    $doc = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    return $doc !== '' ? $doc : dirname(__DIR__);
}

function nb_maybe_attach_editor_reply(PDO $pdo, int $id): bool {
    $st = $pdo->prepare('SELECT id, board, status, title, message, from_name, editor_reply FROM neighbors_posts WHERE id = ?');
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) {
        return false;
    }
    if ((string)$r['board'] !== 'shoutout' || (string)$r['status'] !== 'published') {
        return false;
    }
    if (trim((string)($r['editor_reply'] ?? '')) !== '') {
        return false;
    }
    if (!nb_is_editor_shoutout((string)$r['title'], (string)$r['message'])) {
        return false;
    }
    $parts = nb_editor_reply_text((string)($r['from_name'] ?? ''), $id);
    $blob = json_encode($parts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $upd = $pdo->prepare('UPDATE neighbors_posts SET editor_reply = ?, editor_reply_at = NOW() WHERE id = ? AND (editor_reply IS NULL OR editor_reply = \'\')');
    $upd->execute([$blob, $id]);
    return $upd->rowCount() > 0;
}

/** Attach missing thank-you replies on already-published Shout-Outs. */
function nb_backfill_editor_replies(PDO $pdo): array {
    $ids = $pdo->query("SELECT id FROM neighbors_posts WHERE board = 'shoutout' AND status = 'published' AND (editor_reply IS NULL OR editor_reply = '')")->fetchAll(PDO::FETCH_COLUMN);
    $attached = [];
    foreach ($ids as $id) {
        if (nb_maybe_attach_editor_reply($pdo, (int)$id)) {
            $attached[] = (int)$id;
        }
    }
    $live = 0;
    if ($attached) {
        $live = nb_write_json($pdo);
    }
    return ['scanned' => count($ids), 'attached' => count($attached), 'ids' => $attached, 'live' => $live];
}

function nb_write_json(PDO $pdo): int {
    $now = poll_now();
    $rows = nb_live_rows($pdo, $now);
    $payload = json_encode(['updated' => $now->format(DATE_ATOM), 'items' => $rows],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
    $path = nb_site_base() . '/data/neighbors.json';
    if (!is_dir(dirname($path))) {
        @mkdir(dirname($path), 0755, true);
    }
    $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (file_put_contents($tmp, (string)$payload, LOCK_EX) === false || !rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('could not write neighbors.json');
    }
    @chmod($path, 0644);
    return count($rows);
}

/** Pets past their date (or reunited more than 7 days ago) are marked expired. */
function nb_expire(PDO $pdo): int {
    $now = poll_now()->format('Y-m-d H:i:s');
    $st = $pdo->prepare("UPDATE neighbors_posts SET status = 'expired' WHERE status = 'published' AND expires_at < ?");
    $st->execute([$now]);
    return $st->rowCount();
}

/* ---------------- photos (re-encoded, EXIF stripped; private until approved) ---------------- */

function nb_private_dir(): string {
    $doc = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    $candidates = [];
    if ($doc !== '') {
        $candidates[] = dirname($doc) . '/fvdd-neighbors-photos';
    }
    $candidates[] = __DIR__ . '/../private-uploads/neighbors-photos';
    foreach ($candidates as $dir) {
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        if (is_dir($dir) && is_writable($dir)) {
            if (!is_file($dir . '/.htaccess')) {
                @file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\nOptions -Indexes -ExecCGI\nRemoveHandler .php .phtml .php3 .php4 .php5 .php7 .php8 .phar\n");
            }
            if (!is_file($dir . '/index.html')) {
                @file_put_contents($dir . '/index.html', '');
            }
            return $dir;
        }
    }
    throw new RuntimeException('no writable neighbors photo store');
}

function nb_public_dir(): string {
    $dir = nb_site_base() . '/images/neighbors';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    if (!is_file($dir . '/.htaccess')) {
        @file_put_contents($dir . '/.htaccess', "Options -Indexes -ExecCGI\nRemoveHandler .php .phtml .php3 .php4 .php5 .php7 .php8 .phar\nRemoveType .php .phtml .phar\n");
    }
    if (!is_file($dir . '/index.html')) {
        @file_put_contents($dir . '/index.html', '');
    }
    if (!is_dir($dir) || !is_writable($dir)) {
        throw new RuntimeException('no writable public photo dir');
    }
    return $dir;
}

/** Returns [tmpWeb, tmpThumb, w, h]; throws RuntimeException with a short code. */
function nb_reencode_upload(string $tmpPath, int $size, int $maxBytes = NB_PHOTO_MAX_BYTES, int $minEdge = NB_PHOTO_MIN_EDGE): array {
    if ($size <= 0 || $size > $maxBytes) {
        throw new RuntimeException('photo too large');
    }
    $type = photo_sniff_type($tmpPath);
    if ($type === null || !photo_finfo_ok($tmpPath, $type)) {
        throw new RuntimeException('photo type not allowed');
    }
    if ($type === 'heic' && !photo_heic_supported()) {
        throw new RuntimeException('heic unsupported');
    }
    $tmpWeb = $tmpPath . '.web.jpg';
    $tmpThumb = $tmpPath . '.thumb.jpg';
    $dims = photo_reencode($tmpPath, $type, $tmpWeb, $tmpThumb);
    $w = (int)($dims[0] ?? 0);
    $h = (int)($dims[1] ?? 0);
    if ($w < $minEdge && $h < $minEdge) {
        @unlink($tmpWeb);
        @unlink($tmpThumb);
        throw new RuntimeException('photo too small');
    }
    return [$tmpWeb, $tmpThumb, $w, $h];
}

function nb_store_private(int $id, string $tmpWeb, string $tmpThumb): void {
    $dir = nb_private_dir();
    foreach ([[$tmpWeb, "$dir/$id.jpg"], [$tmpThumb, "$dir/$id-thumb.jpg"]] as [$from, $to]) {
        if (!@rename($from, $to)) {
            if (!@copy($from, $to)) {
                throw new RuntimeException('could not store photo');
            }
            @unlink($from);
        }
        @chmod($to, 0640);
    }
}

function nb_write_webp(string $jpeg, string $webp): bool {
    if (class_exists('Imagick')) {
        try {
            $im = new Imagick($jpeg);
            $im->setImageFormat('webp');
            $im->setImageCompressionQuality(80);
            $im->stripImage();
            $ok = $im->writeImage($webp);
            $im->clear();
            return $ok && is_file($webp);
        } catch (Throwable $e) {
            // fall through to GD
        }
    }
    if (function_exists('imagecreatefromjpeg') && function_exists('imagewebp')) {
        $im = @imagecreatefromjpeg($jpeg);
        if (!$im) {
            return false;
        }
        $ok = @imagewebp($im, $webp, 80);
        imagedestroy($im);
        return $ok && is_file($webp);
    }
    return false;
}

/** Copy an approved photo to /images/neighbors/. Returns the photo meta or null. */
function nb_publish_photo(int $id, array $meta): ?array {
    $priv = nb_private_dir();
    $pub = nb_public_dir();
    $src = "$priv/$id.jpg";
    if (!is_file($src)) {
        return null;
    }
    $th = is_file("$priv/$id-thumb.jpg") ? "$priv/$id-thumb.jpg" : $src;
    $out = ['w' => (int)($meta['w'] ?? 0), 'h' => (int)($meta['h'] ?? 0)];
    if (!empty($meta['alt'])) {
        $out['alt'] = mb_substr(trim(strip_tags((string)$meta['alt'])), 0, 160);
    }
    foreach ([['src', $src, "$id"], ['thumb', $th, "$id-thumb"]] as [$k, $from, $name]) {
        if (nb_write_webp($from, "$pub/$name.webp")) {
            $out[$k] = "/images/neighbors/$name.webp";
            @chmod("$pub/$name.webp", 0644);
        } else {
            @copy($from, "$pub/$name.jpg");
            @chmod("$pub/$name.jpg", 0644);
            $out[$k] = "/images/neighbors/$name.jpg";
        }
    }
    return $out;
}

function nb_unpublish_photo(int $id): void {
    try {
        foreach (glob(nb_public_dir() . '/' . $id . '{.,-thumb.}*', GLOB_BRACE) ?: [] as $p) {
            @unlink($p);
        }
    } catch (Throwable $e) {
        // continue
    }
}

function nb_delete_photo(int $id): void {
    nb_unpublish_photo($id);
    try {
        foreach (glob(nb_private_dir() . '/' . $id . '{.,-thumb.}*', GLOB_BRACE) ?: [] as $p) {
            @unlink($p);
        }
    } catch (Throwable $e) {
        // continue
    }
}

/** Screening failed: delete both stored copies (private and public) and keep a metadata-only row. */
function nb_reject_photo(PDO $pdo, int $id, string $reason): int {
    $before = 0;
    foreach (glob(nb_private_dir() . '/' . $id . '{.,-thumb.}*', GLOB_BRACE) ?: [] as $p) {
        $before++;
    }
    nb_delete_photo($id);
    $reason = mb_substr(preg_replace('/[^a-z0-9 _-]/i', '', $reason) ?? '', 0, 40);
    $pdo->prepare("UPDATE neighbors_posts SET photo = NULL, photo_status = 'rejected', hold_reason = ? WHERE id = ? AND photo_status IN ('held','published','flagged')")
        ->execute([mb_substr('photo rejected' . ($reason !== '' ? ': ' . $reason : ''), 0, 250), $id]);
    return $before;
}

function nb_incoming_photo(): ?array {
    $f = $_FILES['photo'] ?? null;
    if (!is_array($f) || is_array($f['error'] ?? null)) {
        return null;
    }
    $err = (int)($f['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    return ['tmp_name' => (string)($f['tmp_name'] ?? ''), 'size' => (int)($f['size'] ?? 0), 'error' => $err];
}
