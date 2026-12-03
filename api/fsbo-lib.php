<?php
/**
 * For Sale By Owner (FSBO): shared helpers.
 *
 * Flow: a seller creates a DRAFT (text), uploads photos and videos one file at a time (each file is
 * validated and re-encoded/stored PRIVATELY), then FINISHES. Clean text -> status "screening"; flagged
 * text -> "held". The box (fsbo_queue.py backstop, every ~15 min, or woken by the fsbo.submitted webhook)
 * checks every photo (NudeNet + OCR) and video (frames, OCR, audio, web MP4) and reports back with
 * media_result. When everything is clean a "screening" listing auto-posts. Anything flagged (nudity,
 * vulgar or political words, Fair Housing red flags, scam or link language) stays "held" for Paul
 * (fsbo_queue.py list/approve/reject).
 *
 * Sends NO email. The seller's private manage link is shown on the confirmation page and stored here;
 * emailing it needs Paul's approval. The seller's email is never published or put in any JSON feed.
 */
declare(strict_types=1);
require_once __DIR__ . '/submit-lib.php';
require_once __DIR__ . '/photo-lib.php';
require_once __DIR__ . '/realestate-lib.php';
require_once __DIR__ . '/deals-guard.php';
require_once __DIR__ . '/legal-consent.php';

const FSBO_CITIES = [
    'batavia' => 'Batavia',
    'geneva' => 'Geneva',
    'st-charles' => 'St. Charles',
];
const FSBO_TYPES = [
    'single-family' => 'Single-Family Home',
    'townhome-condo' => 'Townhome or Condo',
    'multi-family' => 'Multi-Family',
    'land' => 'Land or Lot',
];
const FSBO_CONTACT_MODES = [
    'form' => 'Contact form (my email stays hidden)',
    'phone' => 'Show my phone number',
    'email' => 'Show my email address',
];
const FSBO_NEEDS = [
    'photos' => 'Photos',
    'video' => 'Video Walkthrough',
    'drone' => 'Drone Photos or Video (Where Allowed)',
];
const FSBO_MAX_PHOTOS = 20;
const FSBO_MAX_VIDEOS = 2;
const FSBO_PHOTO_MAX_BYTES = 26214400;   // 25 MB per original (phones, HEIC)
const FSBO_PHOTO_MIN_EDGE = 400;
const FSBO_VIDEO_MAX_BYTES = 104857600;  // 100 MB per video
const FSBO_VIDEO_MAX_SECONDS = 150;      // checked on the box
const FSBO_EXPIRE_DAYS = 90;
const FSBO_DRAFT_HOURS = 24;
const FSBO_DAILY_AUTOPUBLISH = 15;
const FSBO_HEADLINE_MAX = 90;
const FSBO_DESC_MIN = 40;
const FSBO_DESC_MAX = 3000;
const FSBO_TOKEN_MIN_AGE = 4;            // seconds a real person needs to fill in the form
const FSBO_TOKEN_MAX_AGE = 7200;
const FSBO_STATUSES = ['draft', 'screening', 'held', 'published', 'sold', 'removed', 'rejected', 'expired'];

function fsbo_init_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS fsbo_listings (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        ref CHAR(12) NOT NULL,
        manage_key CHAR(32) NOT NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'draft',
        hold_reason VARCHAR(400) NULL,
        text_clean TINYINT(1) NOT NULL DEFAULT 1,
        city VARCHAR(16) NOT NULL,
        address VARCHAR(160) NOT NULL,
        zip VARCHAR(10) NULL,
        show_address TINYINT(1) NOT NULL DEFAULT 0,
        property_type VARCHAR(24) NOT NULL,
        price INT UNSIGNED NOT NULL,
        beds DECIMAL(4,1) NULL,
        baths DECIMAL(4,1) NULL,
        sqft INT UNSIGNED NULL,
        lot_size VARCHAR(40) NULL,
        year_built SMALLINT UNSIGNED NULL,
        headline VARCHAR(120) NOT NULL,
        description TEXT NOT NULL,
        contact_mode VARCHAR(8) NOT NULL DEFAULT 'form',
        seller_name VARCHAR(80) NOT NULL,
        seller_email VARCHAR(254) NOT NULL,
        seller_phone VARCHAR(20) NULL,
        owner_attested TINYINT(1) NOT NULL DEFAULT 0,
        is_test TINYINT(1) NOT NULL DEFAULT 0,
        report_count INT UNSIGNED NOT NULL DEFAULT 0,
        renewed_count INT UNSIGNED NOT NULL DEFAULT 0,
        webhook_fired_at DATETIME NULL DEFAULT NULL,
        ip_hash CHAR(64) NOT NULL,
        created_at DATETIME NOT NULL,
        submitted_at DATETIME NULL DEFAULT NULL,
        published_at DATETIME NULL DEFAULT NULL,
        expires_at DATETIME NOT NULL,
        updated_at DATETIME NOT NULL,
        UNIQUE KEY uniq_fsbo_ref (ref),
        UNIQUE KEY uniq_fsbo_key (manage_key),
        KEY idx_fsbo_status (status, expires_at),
        KEY idx_fsbo_ip (ip_hash, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS fsbo_media (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        listing_id INT UNSIGNED NOT NULL,
        kind VARCHAR(8) NOT NULL,
        sort_n SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        status VARCHAR(10) NOT NULL DEFAULT 'new',
        flag_reason VARCHAR(300) NULL,
        src_type VARCHAR(12) NOT NULL,
        bytes INT UNSIGNED NOT NULL DEFAULT 0,
        width INT UNSIGNED NOT NULL DEFAULT 0,
        height INT UNSIGNED NOT NULL DEFAULT 0,
        duration DECIMAL(7,2) NULL,
        web_ready TINYINT(1) NOT NULL DEFAULT 0,
        screen_text MEDIUMTEXT NULL,
        created_at DATETIME NOT NULL,
        KEY idx_fm_listing (listing_id, kind, sort_n),
        KEY idx_fm_status (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS fsbo_messages (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        listing_id INT UNSIGNED NOT NULL,
        buyer_name VARCHAR(80) NOT NULL,
        buyer_email VARCHAR(254) NOT NULL,
        buyer_phone VARCHAR(20) NULL,
        body VARCHAR(1200) NOT NULL,
        ip_hash CHAR(64) NOT NULL,
        seen_at DATETIME NULL DEFAULT NULL,
        created_at DATETIME NOT NULL,
        KEY idx_fmsg_listing (listing_id, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS fsbo_reports (
        listing_id INT UNSIGNED NOT NULL,
        ip_hash CHAR(64) NOT NULL,
        created_at DATETIME NOT NULL,
        PRIMARY KEY (listing_id, ip_hash)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS fsbo_help (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(80) NOT NULL,
        email VARCHAR(254) NULL,
        phone VARCHAR(20) NULL,
        city VARCHAR(16) NOT NULL,
        needs VARCHAR(80) NOT NULL,
        preferred_dates VARCHAR(160) NULL,
        notes VARCHAR(600) NULL,
        status VARCHAR(10) NOT NULL DEFAULT 'new',
        is_test TINYINT(1) NOT NULL DEFAULT 0,
        webhook_fired_at DATETIME NULL DEFAULT NULL,
        ip_hash CHAR(64) NOT NULL,
        created_at DATETIME NOT NULL,
        KEY idx_fh_status (status, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function fsbo_db(): PDO {
    $pdo = poll_db();
    fsbo_init_schema($pdo);
    return $pdo;
}

function fsbo_ts(?DateTimeImmutable $d = null): string {
    return ($d ?? poll_now())->format('Y-m-d H:i:s');
}

/** Multi-line text: strips tags and control characters, keeps paragraph breaks. */
function fsbo_clean_multiline(string $v, int $max): string {
    $v = strip_tags($v);
    $v = str_replace("\r", '', $v);
    $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $v) ?? '';
    $v = preg_replace('/[ \t]+/u', ' ', $v) ?? $v;
    $v = preg_replace("/ *\n */u", "\n", $v) ?? $v;
    $v = preg_replace("/\n{3,}/", "\n\n", $v) ?? $v;
    $v = trim($v);
    return mb_strlen($v) > $max ? mb_substr($v, 0, $max) : $v;
}

function fsbo_h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function fsbo_money(int $n): string {
    return '$' . number_format($n);
}

// ---------------------------------------------------------------- paths
function fsbo_doc_root(): string {
    $doc = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    return $doc !== '' ? $doc : dirname(__DIR__);
}

function fsbo_private_dir(): string {
    $doc = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    $candidates = [];
    if ($doc !== '') {
        $candidates[] = dirname($doc) . '/fvdd-fsbo';
    }
    $candidates[] = __DIR__ . '/../private-uploads/fsbo';
    foreach ($candidates as $dir) {
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        if (is_dir($dir) && is_writable($dir)) {
            $ht = $dir . '/.htaccess';
            if (!is_file($ht)) {
                @file_put_contents($ht, "Require all denied\nDeny from all\nOptions -Indexes -ExecCGI\n<IfModule mod_php.c>\nphp_flag engine off\n</IfModule>\nRemoveHandler .php .phtml .php3 .php4 .php5 .php7 .php8 .phar\nRemoveType .php .phtml .phar\n");
            }
            if (!is_file($dir . '/index.html')) {
                @file_put_contents($dir . '/index.html', '');
            }
            return $dir;
        }
    }
    throw new RuntimeException('no writable fsbo store');
}

function fsbo_public_dir(string $ref): string {
    $base = fsbo_doc_root() . '/images/fsbo';
    if (!is_dir($base)) {
        @mkdir($base, 0755, true);
    }
    $ht = $base . '/.htaccess';
    if (!is_file($ht)) {
        @file_put_contents($ht, "Options -Indexes -ExecCGI\n<IfModule mod_php.c>\nphp_flag engine off\n</IfModule>\nRemoveHandler .php .phtml .php3 .php4 .php5 .php7 .php8 .phar\nRemoveType .php .phtml .phar\n");
    }
    if (!is_file($base . '/index.html')) {
        @file_put_contents($base . '/index.html', '');
    }
    $dir = $base . '/' . $ref;
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    if (!is_dir($dir) || !is_writable($dir)) {
        throw new RuntimeException('no writable public fsbo dir');
    }
    return $dir;
}

/** Private files for one media row. */
function fsbo_media_paths(int $listingId, int $mediaId): array {
    $dir = fsbo_private_dir() . '/' . $listingId;
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
    $b = $dir . '/' . $mediaId;
    return [
        'jpg' => $b . '.jpg',          // photo: screening copy (<=1600 px)
        'webp' => $b . '.webp',        // photo: public copy
        'thumb' => $b . '-t.webp',     // photo: card/gallery thumb
        'src' => $b . '.src',          // video: original upload (box transcodes, then it is deleted)
        'mp4' => $b . '.mp4',          // video: web MP4 from the box
        'poster' => $b . '-poster.webp',
    ];
}

function fsbo_delete_media_files(int $listingId, int $mediaId): int {
    $n = 0;
    foreach (fsbo_media_paths($listingId, $mediaId) as $p) {
        if (is_file($p) && @unlink($p)) {
            $n++;
        }
    }
    return $n;
}

function fsbo_unpublish_files(string $ref): void {
    $base = fsbo_doc_root() . '/images/fsbo/' . $ref;
    if (!is_dir($base)) {
        return;
    }
    foreach (glob($base . '/*') ?: [] as $p) {
        @unlink($p);
    }
    @rmdir($base);
}

// ---------------------------------------------------------------- parsing helpers
/** Remove emails and phone numbers but keep paragraph breaks. */
function fsbo_strip_contacts_keep_lines(string $s): string {
    $s = preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '', $s) ?? $s;
    $s = preg_replace('/(?:\+?1[ \t.\-]?)?(?:\(?\d{3}\)?[ \t.\-]*)\d{3}[ \t.\-]?\d{4}\b/', '', $s) ?? $s;
    return preg_replace('/[ \t]{2,}/', ' ', $s) ?? $s;
}

function fsbo_parse_price(string $raw): ?int {
    $n = realestate_parse_price($raw);
    return $n;
}

function fsbo_int_or_null(string $raw, int $min, int $max): ?int {
    $s = preg_replace('/[,\s]/', '', trim($raw)) ?? '';
    if ($s === '' || !preg_match('/^\d+$/', $s)) {
        return null;
    }
    $n = (int)$s;
    return ($n < $min || $n > $max) ? null : $n;
}

function fsbo_ref(): string {
    return substr(bin2hex(random_bytes(8)), 0, 12);
}

// ---------------------------------------------------------------- bot protection
function fsbo_form_token(): string {
    $t = (string)time();
    return $t . '.' . substr(poll_hmac($t, 'fsbo-form-token'), 0, 24);
}

/** Valid, signed, not too fresh (bots), not stale. Returns an error string or ''. */
function fsbo_check_token(string $token): string {
    if (!preg_match('/^(\d{9,12})\.([0-9a-f]{24})$/', $token, $m)) {
        return 'Please reload the page and try again.';
    }
    if (!hash_equals(substr(poll_hmac($m[1], 'fsbo-form-token'), 0, 24), $m[2])) {
        return 'Please reload the page and try again.';
    }
    $age = time() - (int)$m[1];
    if ($age < FSBO_TOKEN_MIN_AGE) {
        return 'That was very fast. Please take a moment, then try again.';
    }
    if ($age > FSBO_TOKEN_MAX_AGE) {
        return 'This form timed out. Please reload the page and try again.';
    }
    return '';
}

// ---------------------------------------------------------------- text screening
const FSBO_FH_PHRASES = [
    'familial status' => [
        'no kids', 'no children', 'no child', 'children not allowed', 'adults only', 'adult only', 'adult community',
        'no families', 'no minors', 'singles only', 'couples only', 'empty nester', 'empty-nester', 'mature couple',
        'mature adults', 'retirees only', 'young professionals', 'young professional', 'young family', 'young couple',
        'newlyweds', 'not suitable for children', 'not for children', 'no teenagers', 'no teens',
    ],
    'religion' => [
        'christian only', 'christians only', 'christian family', 'christian neighborhood', 'christian owner', 'jewish only',
        'muslim only', 'no muslims', 'no jews', 'no christians', 'catholic only', 'catholics only', 'catholic neighborhood',
        'church going', 'church-going', 'churchgoing', 'god fearing', 'god-fearing', 'jewish neighborhood', 'muslim neighborhood',
    ],
    'race, color or national origin' => [
        'white neighborhood', 'black neighborhood', 'no minorities', 'whites only', 'white only', 'caucasian only', 'english speaking only',
        'english-speaking only', 'english speakers only', 'must speak english', 'americans only', 'american born', 'us citizens only',
        'u.s. citizens only', 'citizens only', 'no immigrants', 'no illegals', 'no illegal', 'no foreigners', 'legal residents only',
        'no mexicans', 'no hispanics', 'no blacks', 'no asians', 'ethnic neighborhood', 'changing neighborhood', 'exclusive neighborhood',
        'restricted neighborhood', 'restricted community', 'white family', 'white families',
    ],
    'disability' => [
        'no wheelchairs', 'no wheelchair', 'not wheelchair', 'able-bodied', 'able bodied', 'no handicapped', 'no disabled',
        'no disability', 'healthy tenants', 'no mentally', 'no mental', 'sane tenants', 'no service animals', 'no emotional support',
        'no blind', 'no deaf',
    ],
    'sex' => [
        'male only', 'males only', 'female only', 'females only', 'men only', 'women only', 'ladies only', 'gentlemen only',
        'no men', 'no women', 'no single women', 'no single men', 'single male preferred', 'single female preferred',
        'no lgbt', 'no gays', 'no gay', 'no lesbians', 'straight only', 'no same sex', 'no same-sex',
    ],
    'source of income' => [
        'no section 8', 'no section eight', 'no vouchers', 'no housing vouchers', 'no hud', 'no hcv', 'no public assistance', 'no welfare',
    ],
];

function fsbo_screen_text(array $p): array {
    // Every text field the seller typed is screened, public or not (fail closed on the whole listing).
    $blob = trim(($p['headline'] ?? '') . ' ' . ($p['description'] ?? '') . ' ' . ($p['lot_size'] ?? '') . ' ' . ($p['seller_name'] ?? '') . ' ' . ($p['address'] ?? ''));
    return fsbo_screen_blob($blob, (string)($p['address'] ?? ''));
}

/** Reasons to hold a piece of public text (listing text, or OCR/transcript from media). Empty = clean. */
function fsbo_screen_blob(string $blob, string $address = '', bool $fromMedia = false): array {
    $why = [];
    $lower = ' ' . mb_strtolower(preg_replace('/\s+/u', ' ', $blob) ?? $blob) . ' ';
    $lowerNoPunct = ' ' . trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($blob)) ?? '') . ' ';
    foreach (deals_guard_text(['text' => $blob]) as $hit) {
        $why[] = (string)($hit['category'] ?? 'text') . ' language';
    }
    foreach (SUBMIT_BANNED as $w) {
        if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($w, '/') . '(?![\p{L}\p{N}])/u', $lower)) {
            $why[] = 'banned word';
            break;
        }
    }
    // Fair Housing Act red flags (existing Real Estate check, plus the FSBO phrase list)
    foreach (realestate_fair_housing_reasons($lower, $blob) as $r) {
        $why[] = $r;
    }
    $senior = realestate_is_senior_housing($blob);
    foreach (FSBO_FH_PHRASES as $label => $phrases) {
        if ($senior && $label === 'familial status') {
            continue;
        }
        foreach ($phrases as $ph) {
            $needle = ' ' . trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $ph) ?? $ph) . ' ';
            if (str_contains($lowerNoPunct, $needle)) {
                $why[] = 'fair housing: ' . $label;
                break;
            }
        }
    }
    if (preg_match('/\b(prefer|preferred|ideal for|perfect for|suited? for|best for|looking for)\s+(a\s+)?(young|older|elderly|retired|mature|white|black|asian|hispanic|latino|christian|jewish|muslim|catholic|single|married|male|female)\b/i', $blob)) {
        $why[] = 'fair housing: preference language';
    }
    foreach (realestate_scam_reasons($lower) as $r) {
        $why[] = $r;
    }
    if (preg_match('~tricitiescentral~i', $blob)) {
        $why[] = 'competitor content';
    }
    if (submit_url_count($blob) > 0) {
        $why[] = 'link in text';
    }
    if (!$fromMedia && submit_caps_ratio($blob) > 0.7) {
        $why[] = 'mostly capital letters';
    }
    if ($address !== '') {
        foreach (realestate_area_reasons($address, '') as $r) {
            $why[] = $r;
        }
    }
    return array_values(array_unique($why));
}

function fsbo_screen_listing(PDO $pdo, array $p, ?int $ownId = null): array {
    $why = fsbo_screen_text($p);
    foreach (realestate_price_reasons((int)$p['price'], 'sale', (string)$p['property_type']) as $r) {
        $why[] = $r;
    }
    if (!empty($p['sqft']) && $p['property_type'] !== 'land' && ((int)$p['sqft'] < 200 || (int)$p['sqft'] > 30000)) {
        $why[] = 'implausible square footage';
    }
    if (!empty($p['zip']) && !in_array($p['zip'], RE_LOCAL_ZIPS, true)) {
        $why[] = 'out-of-area zip code';
    }
    $key = submit_title_key($p['address'] . ' ' . $p['city']);
    $st = $pdo->prepare("SELECT id FROM fsbo_listings WHERE status IN ('published','held','screening') AND id <> ? AND LOWER(CONCAT(address, ' ', city)) = ? AND created_at >= (NOW() - INTERVAL 120 DAY) LIMIT 1");
    $st->execute([(int)$ownId, mb_strtolower($p['address'] . ' ' . $p['city'])]);
    if ($st->fetchColumn()) {
        $why[] = 'duplicate address';
    }
    $flood = $pdo->prepare("SELECT COUNT(*) FROM fsbo_listings WHERE status = 'published' AND published_at >= ?");
    $flood->execute([fsbo_ts(poll_now()->modify('-1 day'))]);
    if ((int)$flood->fetchColumn() >= FSBO_DAILY_AUTOPUBLISH) {
        $why[] = 'daily auto-post limit';
    }
    if (!empty($p['had_contact']) && ($p['contact_mode'] ?? 'form') === 'form') {
        // contact details were typed into the public text and were removed; nothing to hold
    }
    return array_values(array_unique($why));
}

// ---------------------------------------------------------------- rows
function fsbo_listing_by_ref(PDO $pdo, string $ref): ?array {
    if (!preg_match('/^[0-9a-f]{12}$/', $ref)) {
        return null;
    }
    $st = $pdo->prepare('SELECT * FROM fsbo_listings WHERE ref = ?');
    $st->execute([$ref]);
    $r = $st->fetch();
    return $r ?: null;
}

function fsbo_listing_by_key(PDO $pdo, string $key): ?array {
    if (!preg_match('/^[0-9a-f]{32}$/', $key)) {
        return null;
    }
    $st = $pdo->prepare('SELECT * FROM fsbo_listings WHERE manage_key = ?');
    $st->execute([$key]);
    $r = $st->fetch();
    return $r ?: null;
}

function fsbo_listing_by_id(PDO $pdo, int $id): ?array {
    $st = $pdo->prepare('SELECT * FROM fsbo_listings WHERE id = ?');
    $st->execute([$id]);
    $r = $st->fetch();
    return $r ?: null;
}

function fsbo_media_rows(PDO $pdo, int $listingId, ?string $kind = null, bool $publicOnly = false): array {
    $sql = 'SELECT * FROM fsbo_media WHERE listing_id = ?';
    $args = [$listingId];
    if ($kind !== null) {
        $sql .= ' AND kind = ?';
        $args[] = $kind;
    }
    if ($publicOnly) {
        $sql .= " AND status = 'ok' AND web_ready = 1";
    }
    $sql .= ' ORDER BY sort_n ASC, id ASC';
    $st = $pdo->prepare($sql);
    $st->execute($args);
    return $st->fetchAll();
}

function fsbo_is_live(array $l, ?DateTimeImmutable $now = null): bool {
    $now = $now ?? poll_now();
    return $l['status'] === 'published' && (string)$l['expires_at'] >= fsbo_ts($now);
}

function fsbo_listing_url(array $l): string {
    return '/real-estate/for-sale-by-owner/listing/?ref=' . $l['ref'];
}

function fsbo_manage_url(array $l): string {
    return 'https://foxvalleydailydigest.com/real-estate/for-sale-by-owner/manage/?key=' . $l['manage_key'];
}

function fsbo_media_urls(array $l, array $m): array {
    $base = '/images/fsbo/' . $l['ref'] . '/' . (int)$m['id'];
    if ($m['kind'] === 'photo') {
        return ['src' => $base . '.webp', 'thumb' => $base . '-t.webp', 'w' => (int)$m['width'], 'h' => (int)$m['height']];
    }
    return ['src' => $base . '.mp4', 'poster' => $base . '-poster.webp', 'w' => (int)$m['width'], 'h' => (int)$m['height'], 'seconds' => (float)$m['duration']];
}

/** Public card fields only. Never the seller's email, phone, or street address. */
function fsbo_public_row(PDO $pdo, array $l): array {
    $photos = fsbo_media_rows($pdo, (int)$l['id'], 'photo', true);
    $videos = fsbo_media_rows($pdo, (int)$l['id'], 'video', true);
    $main = $photos ? fsbo_media_urls($l, $photos[0]) : null;
    return [
        'ref' => (string)$l['ref'],
        'url' => fsbo_listing_url($l),
        'headline' => (string)$l['headline'],
        'city' => (string)$l['city'],
        'property_type' => (string)$l['property_type'],
        'price' => (int)$l['price'],
        'price_label' => fsbo_money((int)$l['price']),
        'beds' => $l['beds'] !== null && $l['beds'] !== '' ? (float)$l['beds'] : null,
        'baths' => $l['baths'] !== null && $l['baths'] !== '' ? (float)$l['baths'] : null,
        'sqft' => $l['sqft'] !== null && $l['sqft'] !== '' ? (int)$l['sqft'] : null,
        'photo' => $main ? $main['thumb'] : '',
        'photo_w' => $main ? 480 : 0,
        'photo_alt' => $main ? ('Main photo of ' . $l['headline']) : '',
        'photos' => count($photos),
        'videos' => count($videos),
        'posted' => substr((string)($l['published_at'] ?: $l['created_at']), 0, 10),
        'expires' => substr((string)$l['expires_at'], 0, 10),
    ];
}

function fsbo_live_rows(PDO $pdo, DateTimeImmutable $now): array {
    $st = $pdo->prepare("SELECT * FROM fsbo_listings WHERE status = 'published' AND expires_at >= ? ORDER BY published_at DESC, id DESC LIMIT 300");
    $st->execute([fsbo_ts($now)]);
    $out = [];
    foreach ($st->fetchAll() as $l) {
        $row = fsbo_public_row($pdo, $l);
        if ($row['photos'] < 1) {
            continue; // never show a card without a main photo
        }
        $out[] = $row;
    }
    return $out;
}

function fsbo_json_path(): string {
    return fsbo_doc_root() . '/data/fsbo.json';
}

function fsbo_write_json(PDO $pdo): int {
    $now = poll_now();
    $rows = fsbo_live_rows($pdo, $now);
    $payload = json_encode(['updated' => $now->format(DATE_ATOM), 'items' => $rows], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
    $path = fsbo_json_path();
    if (!is_dir(dirname($path))) {
        @mkdir(dirname($path), 0755, true);
    }
    $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (file_put_contents($tmp, (string)$payload, LOCK_EX) === false || !rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('could not write fsbo.json');
    }
    @chmod($path, 0644);
    return count($rows);
}

// ---------------------------------------------------------------- publishing
/** Copy the private web files to the public folder. Returns the number of public media files. */
function fsbo_publish_files(PDO $pdo, array $l, bool $includeFlagged = false): int {
    $dir = fsbo_public_dir((string)$l['ref']);
    $n = 0;
    $statuses = $includeFlagged ? "('ok','flagged')" : "('ok')";
    $st = $pdo->prepare("SELECT * FROM fsbo_media WHERE listing_id = ? AND status IN $statuses ORDER BY sort_n, id");
    $st->execute([(int)$l['id']]);
    foreach ($st->fetchAll() as $m) {
        $p = fsbo_media_paths((int)$l['id'], (int)$m['id']);
        $pairs = $m['kind'] === 'photo'
            ? [[$p['webp'], $dir . '/' . $m['id'] . '.webp'], [$p['thumb'], $dir . '/' . $m['id'] . '-t.webp']]
            : [[$p['mp4'], $dir . '/' . $m['id'] . '.mp4'], [$p['poster'], $dir . '/' . $m['id'] . '-poster.webp']];
        $ok = true;
        foreach ($pairs as [$from, $to]) {
            if (!is_file($from) || !@copy($from, $to)) {
                $ok = false;
                break;
            }
            @chmod($to, 0644);
        }
        if ($ok) {
            $pdo->prepare("UPDATE fsbo_media SET status = 'ok', web_ready = 1 WHERE id = ?")->execute([(int)$m['id']]);
            $n++;
        }
    }
    return $n;
}

function fsbo_set_status(PDO $pdo, int $id, string $status, ?string $reason = null): void {
    $pdo->prepare('UPDATE fsbo_listings SET status = ?, hold_reason = ?, updated_at = ? WHERE id = ?')
        ->execute([$status, $reason !== null ? mb_substr($reason, 0, 400) : null, fsbo_ts(), $id]);
}

/** Publish a listing (clean auto-post or Paul's approve). */
function fsbo_publish(PDO $pdo, array $l, bool $includeFlagged = false): bool {
    $n = fsbo_publish_files($pdo, $l, $includeFlagged);
    if ($n < 1) {
        return false;
    }
    $has = $pdo->prepare("SELECT COUNT(*) FROM fsbo_media WHERE listing_id = ? AND kind = 'photo' AND status = 'ok' AND web_ready = 1");
    $has->execute([(int)$l['id']]);
    if ((int)$has->fetchColumn() < 1) {
        fsbo_unpublish_files((string)$l['ref']);
        return false;
    }
    $now = poll_now();
    $pdo->prepare("UPDATE fsbo_listings SET status = 'published', hold_reason = NULL, published_at = COALESCE(published_at, ?), expires_at = ?, updated_at = ? WHERE id = ?")
        ->execute([fsbo_ts($now), fsbo_ts($now->modify('+' . FSBO_EXPIRE_DAYS . ' days')), fsbo_ts($now), (int)$l['id']]);
    fsbo_write_json($pdo);
    return true;
}

function fsbo_take_down(PDO $pdo, array $l, string $status, ?string $reason = null): void {
    fsbo_unpublish_files((string)$l['ref']);
    fsbo_set_status($pdo, (int)$l['id'], $status, $reason);
    $pdo->prepare("UPDATE fsbo_media SET web_ready = 0 WHERE listing_id = ?")->execute([(int)$l['id']]);
    fsbo_write_json($pdo);
}

/** Delete every private file and DB row of a listing (used for rejects, test cleanup, abandoned drafts). */
function fsbo_purge_listing(PDO $pdo, array $l): int {
    $files = 0;
    foreach (fsbo_media_rows($pdo, (int)$l['id']) as $m) {
        $files += fsbo_delete_media_files((int)$l['id'], (int)$m['id']);
    }
    fsbo_unpublish_files((string)$l['ref']);
    @rmdir(fsbo_private_dir() . '/' . (int)$l['id']);
    $pdo->prepare('DELETE FROM fsbo_media WHERE listing_id = ?')->execute([(int)$l['id']]);
    $pdo->prepare('DELETE FROM fsbo_messages WHERE listing_id = ?')->execute([(int)$l['id']]);
    $pdo->prepare('DELETE FROM fsbo_reports WHERE listing_id = ?')->execute([(int)$l['id']]);
    $pdo->prepare('DELETE FROM fsbo_listings WHERE id = ?')->execute([(int)$l['id']]);
    return $files;
}

/**
 * After a media result: auto-post a clean "screening" listing, or hold it.
 * Returns the listing's new status.
 */
function fsbo_reconcile(PDO $pdo, int $listingId): string {
    $l = fsbo_listing_by_id($pdo, $listingId);
    if (!$l) {
        return 'missing';
    }
    if ($l['status'] !== 'screening') {
        return (string)$l['status'];
    }
    $rows = fsbo_media_rows($pdo, $listingId);
    $new = 0;
    $flagged = [];
    $okPhotos = 0;
    foreach ($rows as $m) {
        if ($m['status'] === 'new') {
            $new++;
        } elseif ($m['status'] === 'flagged') {
            $flagged[] = ($m['kind'] === 'photo' ? 'photo' : 'video') . ' ' . (int)$m['sort_n'] . ': ' . (string)$m['flag_reason'];
        } elseif ($m['status'] === 'ok' && $m['kind'] === 'photo') {
            $okPhotos++;
        }
    }
    if ($new > 0) {
        return 'screening';
    }
    if ($flagged) {
        fsbo_set_status($pdo, $listingId, 'held', implode('; ', $flagged));
        return 'held';
    }
    if ($okPhotos < 1) {
        fsbo_set_status($pdo, $listingId, 'held', 'no usable photos');
        return 'held';
    }
    return fsbo_publish($pdo, $l) ? 'published' : 'held';
}

// ---------------------------------------------------------------- uploads
function fsbo_video_sniff(string $path): ?string {
    $fh = @fopen($path, 'rb');
    if (!$fh) {
        return null;
    }
    $head = (string)fread($fh, 32);
    fclose($fh);
    if (substr($head, 4, 4) === 'ftyp') {
        $brand = substr($head, 8, 4);
        if ($brand === 'qt  ') {
            return 'mov';
        }
        if (in_array($brand, ['heic', 'heix', 'hevc', 'hevx', 'heim', 'heis', 'mif1', 'msf1', 'avif', 'avis'], true)) {
            return null;
        }
        return 'mp4';
    }
    if (strncmp($head, "\x1A\x45\xDF\xA3", 4) === 0) {
        return 'webm';
    }
    return null;
}

/** Validate + store one uploaded photo. Returns the new fsbo_media row id. Throws RuntimeException(user message). */
function fsbo_store_photo(PDO $pdo, array $l, string $tmp, int $size, int $sortN): int {
    if ($size <= 0 || $size > FSBO_PHOTO_MAX_BYTES) {
        throw new RuntimeException('Each photo must be 25 MB or smaller.');
    }
    $type = photo_sniff_type($tmp);
    if ($type === null || !photo_finfo_ok($tmp, $type)) {
        throw new RuntimeException('Photos must be JPEG, PNG, WebP, or HEIC files.');
    }
    if ($type === 'heic' && !photo_heic_supported()) {
        throw new RuntimeException('That HEIC photo could not be read here. Please upload a JPEG or PNG instead.');
    }
    $tmpWeb = $tmp . '.web.jpg';
    $tmpThumb = $tmp . '.thumb.jpg';
    try {
        $dims = photo_reencode($tmp, $type, $tmpWeb, $tmpThumb); // strips EXIF/GPS, auto-orients, resizes
    } catch (Throwable $e) {
        @unlink($tmpWeb);
        @unlink($tmpThumb);
        throw new RuntimeException('One photo could not be read. Please try a JPEG or PNG version.');
    }
    [$w, $h] = [(int)$dims[0], (int)$dims[1]];
    if ($w < FSBO_PHOTO_MIN_EDGE && $h < FSBO_PHOTO_MIN_EDGE) {
        @unlink($tmpWeb);
        @unlink($tmpThumb);
        throw new RuntimeException('Please use photos at least 400 pixels on the long edge.');
    }
    $pdo->prepare("INSERT INTO fsbo_media (listing_id, kind, sort_n, status, src_type, bytes, width, height, created_at) VALUES (?, 'photo', ?, 'new', ?, ?, ?, ?, ?)")
        ->execute([(int)$l['id'], $sortN, $type, $size, $w, $h, fsbo_ts()]);
    $mid = (int)$pdo->lastInsertId();
    $p = fsbo_media_paths((int)$l['id'], $mid);
    $okFiles = @rename($tmpWeb, $p['jpg']);
    if (!$okFiles) {
        $okFiles = @copy($tmpWeb, $p['jpg']);
        @unlink($tmpWeb);
    }
    $webpOk = $okFiles && realestate_write_webp($p['jpg'], $p['webp']);
    // thumb (480 px) as WebP from the thumb JPEG
    $thumbOk = $webpOk && realestate_write_webp($tmpThumb, $p['thumb']);
    @unlink($tmpThumb);
    if (!$okFiles || !$webpOk || !$thumbOk) {
        fsbo_delete_media_files((int)$l['id'], $mid);
        $pdo->prepare('DELETE FROM fsbo_media WHERE id = ?')->execute([$mid]);
        throw new RuntimeException('That photo could not be processed. Please try a different file.');
    }
    @chmod($p['jpg'], 0640);
    @chmod($p['webp'], 0640);
    @chmod($p['thumb'], 0640);
    return $mid;
}

function fsbo_store_video(PDO $pdo, array $l, string $tmp, int $size, int $sortN): int {
    if ($size <= 0 || $size > FSBO_VIDEO_MAX_BYTES) {
        throw new RuntimeException('Each video must be 100 MB or smaller. Try a shorter clip or lower quality setting.');
    }
    $type = fsbo_video_sniff($tmp);
    if ($type === null) {
        throw new RuntimeException('Videos must be MP4, MOV, or WebM files.');
    }
    $pdo->prepare("INSERT INTO fsbo_media (listing_id, kind, sort_n, status, src_type, bytes, created_at) VALUES (?, 'video', ?, 'new', ?, ?, ?)")
        ->execute([(int)$l['id'], $sortN, $type, $size, fsbo_ts()]);
    $mid = (int)$pdo->lastInsertId();
    $p = fsbo_media_paths((int)$l['id'], $mid);
    if (!@move_uploaded_file($tmp, $p['src'])) {
        if (!@copy($tmp, $p['src'])) {
            $pdo->prepare('DELETE FROM fsbo_media WHERE id = ?')->execute([$mid]);
            throw new RuntimeException('That video could not be saved. Please try again.');
        }
    }
    @chmod($p['src'], 0640);
    return $mid;
}

// ---------------------------------------------------------------- webhook (existing alerts mechanism)
function fsbo_queue_webhook(PDO $pdo, string $event, int $id, string $table, array $extra = []): void {
    try {
        aal_webhook_boot();
        $claim = $pdo->prepare("UPDATE {$table} SET webhook_fired_at = ? WHERE id = ? AND webhook_fired_at IS NULL");
        $claim->execute([fsbo_ts(), $id]);
        if ($claim->rowCount() < 1) {
            return;
        }
        if (!isset($GLOBALS['aal_pending_webhooks']) || !is_array($GLOBALS['aal_pending_webhooks'])) {
            $GLOBALS['aal_pending_webhooks'] = [];
        }
        $GLOBALS['aal_pending_webhooks'][] = ['event' => $event, 'id' => $id] + $extra;
    } catch (Throwable $e) {
        error_log('fsbo webhook queue failed');
    }
}

// ---------------------------------------------------------------- housekeeping
/** Expire old listings, drop abandoned drafts. Returns counts. */
function fsbo_sweep(PDO $pdo): array {
    $now = poll_now();
    $out = ['expired' => 0, 'drafts_removed' => 0];
    $st = $pdo->prepare("SELECT * FROM fsbo_listings WHERE status IN ('published','sold') AND expires_at < ?");
    $st->execute([fsbo_ts($now)]);
    foreach ($st->fetchAll() as $l) {
        fsbo_unpublish_files((string)$l['ref']);
        fsbo_set_status($pdo, (int)$l['id'], 'expired', 'expired after ' . FSBO_EXPIRE_DAYS . ' days');
        $pdo->prepare('UPDATE fsbo_media SET web_ready = 0 WHERE listing_id = ?')->execute([(int)$l['id']]);
        $out['expired']++;
    }
    $dr = $pdo->prepare("SELECT * FROM fsbo_listings WHERE status = 'draft' AND created_at < ?");
    $dr->execute([fsbo_ts($now->modify('-' . FSBO_DRAFT_HOURS . ' hours'))]);
    foreach ($dr->fetchAll() as $l) {
        fsbo_purge_listing($pdo, $l);
        $out['drafts_removed']++;
    }
    fsbo_write_json($pdo);
    return $out;
}
