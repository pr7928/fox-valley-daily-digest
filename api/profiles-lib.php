<?php
/**
 * Shared helpers for "Get to Know Your Neighbors" (/get-to-know/).
 *
 * Two ways in: "Tell Your Story" (a resident writes their own profile) and "Nominate a Neighbor" (someone gives the
 * nominee's name and email; the nominee gets ONE emailed consent link and must say yes AND fill in or approve the
 * profile themselves). Nothing about a nominee is ever public without that consent.
 *
 * Statuses:
 *   awaiting_consent = nomination sent, the nominee has not answered; PRIVATE, expires after 14 days
 *   held             = a finished profile (self or nominee-approved) waiting for Paul; PRIVATE. EVERY profile is held.
 *   published        = Paul approved it (neighbor_profiles.py approve); the only public status
 *   rejected         = Paul said no; media deleted
 *   declined         = the nominee said no thanks; the nominee's name, email and the nomination note are erased
 *   expired          = the nominee never answered; the same erasure
 * Never public: email addresses, nominator details, IP hashes, consent tokens, last names when the poster chose
 * "first name and last initial". Wakes the reader-submissions routine (event neighborprofile.submitted) once per
 * finished profile. Reuses the Volunteer/New in Town helpers (clean text, word screen, safe URL, TEST detection)
 * and the Shout-Out photo and video checks (30 s, 1080p, re-encode, private storage).
 */
declare(strict_types=1);

require_once __DIR__ . '/volunteer-lib.php';
require_once __DIR__ . '/newsletters-lib.php';
require_once __DIR__ . '/neighbors-lib.php';   // photo re-encode + private/public photo dirs, nb_write_webp, video checks
require_once __DIR__ . '/legal-consent.php';

const GTK_TOWNS = ['batavia' => 'Batavia', 'geneva' => 'Geneva', 'st-charles' => 'St. Charles'];
const GTK_STATUSES = ['awaiting_consent', 'held', 'published', 'rejected', 'declined', 'expired'];
const GTK_NAME_MAX = 40;
const GTK_HEADLINE_MAX = 90;
const GTK_STORY_MAX = 1000;
const GTK_STORY_MIN = 40;
const GTK_YEARS_MAX = 40;
const GTK_SPOT_MAX = 100;
const GTK_ADVICE_MAX = 500;
const GTK_NOTE_MAX = 300;
const GTK_LINKS_MAX = 3;
const GTK_PER_DAY = 3;
const GTK_BURST_MAX = 6;
const GTK_BURST_WINDOW = 3600;
const GTK_CONSENT_DAYS = 14;
const GTK_FEATURE_DAYS = 10;
const GTK_PREVIEW_DAYS = 7;
const GTK_PHOTO_MIN_EDGE = 400;
const GTK_VIDEO_PENDING_MAX = 8;
const GTK_THANKS_SELF = "Thank you! Your story was received. Every profile is read by a person before it goes up, so it won't appear right away. If we have a question, we'll write to the email you gave.";
const GTK_THANKS_NOMINATE = "Thank you! We emailed your neighbor an invitation. Nothing about them is published unless they say yes and approve their own profile. You don't need to do anything else.";
const GTK_DISRESPECT = ['stupid', 'idiot', 'idiots', 'moron', 'ugly', 'loser', 'losers', 'dumb', 'hate', 'hates', 'hated', 'jerk', 'scam', 'scammer', 'fraud', 'creep', 'pathetic', 'worthless', 'trash', 'garbage'];

function gtk_init_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS neighbor_profiles (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        kind VARCHAR(10) NOT NULL DEFAULT 'self',
        status VARCHAR(20) NOT NULL DEFAULT 'held',
        first_name VARCHAR(40) NOT NULL DEFAULT '',
        last_name VARCHAR(40) NOT NULL DEFAULT '',
        show_initial TINYINT(1) NOT NULL DEFAULT 1,
        display_name VARCHAR(60) NOT NULL DEFAULT '',
        town VARCHAR(16) NOT NULL DEFAULT 'batavia',
        headline VARCHAR(90) NOT NULL DEFAULT '',
        story VARCHAR(1000) NOT NULL DEFAULT '',
        years_here VARCHAR(40) NULL,
        fav_spot VARCHAR(100) NULL,
        advice VARCHAR(500) NULL,
        links TEXT NULL,
        contact_email VARCHAR(120) NOT NULL DEFAULT '',
        email_hash CHAR(64) NOT NULL DEFAULT '',
        nominator_name VARCHAR(60) NULL,
        nominator_email VARCHAR(120) NULL,
        nominator_note VARCHAR(300) NULL,
        token_hash CHAR(64) NULL,
        consent_expires DATETIME NULL,
        consented_at DATETIME NULL,
        photo_status VARCHAR(10) NOT NULL DEFAULT 'none',
        photo_meta TEXT NULL,
        video_status VARCHAR(10) NOT NULL DEFAULT 'none',
        video_meta TEXT NULL,
        flags VARCHAR(400) NULL,
        hold_reason VARCHAR(240) NULL,
        verify_note VARCHAR(400) NULL,
        featured TINYINT(1) NOT NULL DEFAULT 0,
        featured_at DATETIME NULL DEFAULT NULL,
        ip_hash CHAR(64) NOT NULL DEFAULT '',
        is_test TINYINT(1) NOT NULL DEFAULT 0,
        webhook_fired_at DATETIME NULL DEFAULT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        submitted_at DATETIME NULL DEFAULT NULL,
        published_at DATETIME NULL DEFAULT NULL,
        KEY idx_gtk_status (status, created_at),
        KEY idx_gtk_ip (ip_hash, created_at),
        KEY idx_gtk_token (token_hash),
        KEY idx_gtk_email (email_hash)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS neighbor_profile_optout (
        email_hash CHAR(64) NOT NULL PRIMARY KEY,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    try { nl_init_schema($pdo); } catch (Throwable $e) { /* mail log table may already exist */ }
}

function gtk_h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Multi-line clean: tags and control characters out, paragraph breaks kept (one blank line), length-capped. */
function gtk_clean_text(string $v, int $max): string {
    $v = strip_tags($v);
    $v = str_replace(["\r\n", "\r"], "\n", $v);
    $v = preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/u', ' ', $v) ?? '';
    $v = preg_replace('/[ \t]+/u', ' ', $v) ?? '';
    $v = preg_replace('/ ?\n ?/u', "\n", $v) ?? '';
    $v = trim(preg_replace('/\n{3,}/u', "\n\n", $v) ?? '');
    return mb_strlen($v) > $max ? mb_substr($v, 0, $max) : $v;
}

function gtk_email(string $raw): ?string {
    return nl_email_clean($raw);
}

function gtk_email_hash(string $email): string {
    return nl_email_hash(strtolower(trim($email)));
}

function gtk_display_name(string $first, string $last, bool $initialOnly): string {
    $first = trim($first);
    $last = trim($last);
    if ($last === '') return $first;
    if ($initialOnly) return $first . ' ' . mb_strtoupper(mb_substr($last, 0, 1)) . '.';
    return $first . ' ' . $last;
}

/** Reasons a reviewer should look twice (vulgar, nude/adult, violent, political, disrespectful, private contact details). */
function gtk_flags(array $texts): array {
    $all = implode("\n", array_filter($texts, static fn($t) => (string)$t !== ''));
    $out = [];
    $r = vl_screen($all);
    if ($r !== null) $out[] = $r;
    if (vl_word_hit($all, GTK_DISRESPECT)) $out[] = 'possibly disrespectful wording';
    if (preg_match('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', $all)) $out[] = 'contains an email address';
    if (preg_match('/(?<!\d)(\+?1[ .-]?)?\(?\d{3}\)?[ .-]\d{3}[ .-]\d{4}(?!\d)/', $all)) $out[] = 'contains a phone number';
    return array_values(array_unique($out));
}

function gtk_links_parse($raw): array {
    $list = is_array($raw) ? $raw : preg_split('/[\r\n]+/', (string)$raw);
    $out = [];
    foreach ($list as $line) {
        $line = vl_clean((string)$line, 300);
        if ($line === '') continue;
        $u = vl_safe_url($line);
        if ($u === null) return ['__bad' => $line];
        if (!in_array($u, $out, true)) $out[] = $u;
        if (count($out) >= GTK_LINKS_MAX) break;
    }
    return $out;
}

function gtk_site_base(): string {
    return nb_site_base();
}

function gtk_private_dir(): string {
    $doc = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    $cands = [];
    if ($doc !== '') $cands[] = dirname($doc) . '/fvdd-profiles-media';
    $cands[] = __DIR__ . '/../private-uploads/profiles-media';
    foreach ($cands as $dir) {
        if (!is_dir($dir)) @mkdir($dir, 0750, true);
        if (is_dir($dir) && is_writable($dir)) {
            if (!is_file($dir . '/.htaccess')) {
                @file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\nOptions -Indexes -ExecCGI\nRemoveHandler .php .phtml .php3 .php4 .php5 .php7 .php8 .phar\n");
            }
            if (!is_file($dir . '/index.html')) @file_put_contents($dir . '/index.html', '');
            return $dir;
        }
    }
    throw new RuntimeException('no writable profile media store');
}

function gtk_public_dir(): string {
    $dir = gtk_site_base() . '/images/profiles';
    foreach ([$dir, $dir . '/video'] as $d) {
        if (!is_dir($d)) @mkdir($d, 0755, true);
        if (!is_file($d . '/.htaccess')) {
            @file_put_contents($d . '/.htaccess', "Options -Indexes -ExecCGI\nRemoveHandler .php .phtml .php3 .php4 .php5 .php7 .php8 .phar\nRemoveType .php .phtml .phar\n");
        }
        if (!is_file($d . '/index.html')) @file_put_contents($d . '/index.html', '');
    }
    if (!is_dir($dir) || !is_writable($dir)) throw new RuntimeException('no writable public profile dir');
    return $dir;
}

/**
 * Check the optional photo and video BEFORE anything is stored. Returns ['photo' => [tmpWeb, tmpThumb, w, h]|null,
 * 'video' => ['tmp', 'info']|null]. Throws RuntimeException(message, httpCode) with a visitor-facing message after
 * deleting every temporary file (a video over 30 s or over 1080p is deleted right here, never stored).
 */
function gtk_intake_media(): array {
    $photo = null;
    $video = null;
    $pin = nb_incoming_photo();
    $vin = nbv_incoming();
    $discard = static function () use (&$photo, &$vin): void {
        if ($photo) { @unlink($photo[0]); @unlink($photo[1]); }
        if ($vin && $vin['tmp_name'] !== '' && is_file($vin['tmp_name'])) @unlink($vin['tmp_name']);
    };
    if ($pin) {
        $pe = (int)$pin['error'];
        if ($pe === UPLOAD_ERR_INI_SIZE || $pe === UPLOAD_ERR_FORM_SIZE || $pin['size'] > NB_PHOTO_MAX_BYTES) {
            $discard();
            throw new RuntimeException('That photo is too large. Please send one under 8 MB, or leave the photo out.', 413);
        }
        if ($pe !== UPLOAD_ERR_OK || !is_uploaded_file($pin['tmp_name'])) {
            $discard();
            throw new RuntimeException('The photo could not be uploaded. Please try again, or leave the photo out.', 400);
        }
        try {
            $enc = nb_reencode_upload($pin['tmp_name'], $pin['size'], NB_PHOTO_MAX_BYTES, GTK_PHOTO_MIN_EDGE);
            $photo = $enc;
        } catch (Throwable $ex) {
            $m = $ex->getMessage();
            $discard();
            if ($m === 'photo too small') throw new RuntimeException('That photo is too small. Please use one at least ' . GTK_PHOTO_MIN_EDGE . ' pixels on the long edge.', 400);
            if ($m === 'photo too large') throw new RuntimeException('That photo is too large. Please send one under 8 MB, or leave the photo out.', 413);
            if ($m === 'photo type not allowed') throw new RuntimeException('That file does not look like a photo. Please send a JPEG, PNG, WebP, or HEIC image.', 415);
            if ($m === 'heic unsupported') throw new RuntimeException('We could not read that HEIC photo. Please send a JPEG or PNG.', 415);
            throw new RuntimeException('We couldn’t read that image. Please try a different JPEG, PNG, or WebP.', 400);
        }
    }
    if ($vin) {
        $ve = (int)$vin['error'];
        if ($ve === UPLOAD_ERR_INI_SIZE || $ve === UPLOAD_ERR_FORM_SIZE || $vin['size'] > NBV_MAX_BYTES) {
            $discard();
            throw new RuntimeException(NBV_MSG_SIZE, 413);
        }
        if ($ve !== UPLOAD_ERR_OK || !is_uploaded_file($vin['tmp_name'])) {
            $discard();
            throw new RuntimeException('The video could not be uploaded. Please try again, or leave the video out.', 400);
        }
        try {
            $info = nbv_validate($vin['tmp_name'], $vin['size']);
        } catch (Throwable $ex) {
            $discard();   // too long, too big or not a video: deleted right now
            throw new RuntimeException($ex->getMessage(), 415);
        }
        $video = ['tmp' => $vin['tmp_name'], 'info' => $info];
    }
    return ['photo' => $photo, 'video' => $video];
}

function gtk_media_discard(array $media): void {
    if (!empty($media['photo'])) { @unlink($media['photo'][0]); @unlink($media['photo'][1]); }
    if (!empty($media['video']['tmp']) && is_file($media['video']['tmp'])) @unlink($media['video']['tmp']);
}

/** Move checked media into the PRIVATE store for profile $id. Returns [photo_status, photo_meta|null, video_status, video_meta|null]. */
function gtk_media_store(int $id, array $media): array {
    $ps = 'none'; $pm = null; $vs = 'none'; $vm = null;
    if (!empty($media['photo'])) {
        [$tw, $tt, $w, $h] = $media['photo'];
        $dir = gtk_private_dir();
        $ok = true;
        foreach ([[$tw, "$dir/p$id.jpg"], [$tt, "$dir/p$id-thumb.jpg"]] as [$from, $to]) {
            if (!@rename($from, $to) && !@copy($from, $to)) { $ok = false; }
            @unlink($from);
            @chmod($to, 0640);
        }
        if ($ok) { $ps = 'held'; $pm = json_encode(['w' => $w, 'h' => $h]); }
    }
    if (!empty($media['video'])) {
        $type = (string)$media['video']['info']['type'];
        $dest = gtk_private_dir() . "/v$id.raw.$type";
        if (@move_uploaded_file($media['video']['tmp'], $dest) || @rename($media['video']['tmp'], $dest)) {
            @chmod($dest, 0640);
            $vs = 'raw';
            $i = $media['video']['info'];
            $vm = json_encode(['type' => $i['type'], 'seconds' => $i['seconds'], 'w' => $i['w'], 'h' => $i['h'], 'raw_bytes' => $i['bytes']]);
        } else {
            @unlink($media['video']['tmp']);
        }
    }
    return [$ps, $pm, $vs, $vm];
}

function gtk_private_files(int $id): array {
    $dir = gtk_private_dir();
    return array_merge(["$dir/p$id.jpg", "$dir/p$id-thumb.jpg", "$dir/v$id.mp4", "$dir/v$id.poster.jpg"],
        glob("$dir/v$id.raw.*") ?: [], glob("$dir/v$id.part.*") ?: []);
}

function gtk_public_files(int $id): array {
    $dir = gtk_public_dir();
    return array_merge(glob("$dir/p$id.*") ?: [], glob("$dir/p$id-thumb.*") ?: [], ["$dir/video/p$id.mp4", "$dir/video/p$id-poster.jpg"]);
}

/** Delete every copy of a profile's photo and video (private and public). Returns files removed. */
function gtk_media_delete(int $id, bool $photo = true, bool $video = true): int {
    $n = 0;
    try {
        foreach (array_merge(gtk_private_files($id), gtk_public_files($id)) as $p) {
            $isVideo = (bool)preg_match('~/(v\d+\.|video/)~', $p);
            if (($isVideo && !$video) || (!$isVideo && !$photo)) continue;
            if (is_file($p) && @unlink($p)) $n++;
        }
    } catch (Throwable $e) { /* continue */ }
    return $n;
}

/** Take a profile off the public site (files go back to nothing; the private copies stay for re-approval). */
function gtk_unpublish_media(int $id): void {
    try {
        foreach (gtk_public_files($id) as $p) {
            if (!is_file($p)) continue;
            if (str_contains($p, '/video/')) {
                $to = gtk_private_dir() . '/' . (str_ends_with($p, '.mp4') ? "v$id.mp4" : "v$id.poster.jpg");
                if (!is_file($to)) @rename($p, $to);
            }
            if (is_file($p)) @unlink($p);
        }
    } catch (Throwable $e) { /* continue */ }
}

/** Copy approved media to the public folder. Returns ['photo' => meta|null, 'video' => meta|null]. */
function gtk_publish_media(int $id, array $row, string $alt): array {
    $priv = gtk_private_dir();
    $pub = gtk_public_dir();
    $out = ['photo' => null, 'video' => null];
    if (in_array((string)$row['photo_status'], ['held', 'ok', 'published'], true) && is_file("$priv/p$id.jpg")) {
        $pm = json_decode((string)($row['photo_meta'] ?? ''), true) ?: [];
        $meta = ['w' => (int)($pm['w'] ?? 0), 'h' => (int)($pm['h'] ?? 0), 'alt' => mb_substr($alt, 0, 160)];
        $th = is_file("$priv/p$id-thumb.jpg") ? "$priv/p$id-thumb.jpg" : "$priv/p$id.jpg";
        foreach ([['src', "$priv/p$id.jpg", "p$id"], ['thumb', $th, "p$id-thumb"]] as [$k, $from, $name]) {
            if (nb_write_webp($from, "$pub/$name.webp")) {
                $meta[$k] = "/images/profiles/$name.webp";
                @chmod("$pub/$name.webp", 0644);
            } else {
                @copy($from, "$pub/$name.jpg");
                @chmod("$pub/$name.jpg", 0644);
                $meta[$k] = "/images/profiles/$name.jpg";
            }
        }
        $out['photo'] = $meta;
    }
    if ((string)$row['video_status'] === 'ready' && is_file("$priv/v$id.mp4") && is_file("$priv/v$id.poster.jpg")) {
        $vm = json_decode((string)($row['video_meta'] ?? ''), true) ?: [];
        $tmpV = "$pub/video/p$id.mp4.tmp";
        $tmpP = "$pub/video/p$id-poster.jpg.tmp";
        if (@copy("$priv/v$id.mp4", $tmpV) && @copy("$priv/v$id.poster.jpg", $tmpP)) {
            @chmod($tmpV, 0644); @chmod($tmpP, 0644);
            if (@rename($tmpP, "$pub/video/p$id-poster.jpg") && @rename($tmpV, "$pub/video/p$id.mp4")) {
                @unlink("$priv/v$id.mp4"); @unlink("$priv/v$id.poster.jpg");
                $out['video'] = [
                    'src' => "/images/profiles/video/p$id.mp4", 'poster' => "/images/profiles/video/p$id-poster.jpg",
                    'w' => (int)($vm['out_w'] ?? $vm['w'] ?? 0), 'h' => (int)($vm['out_h'] ?? $vm['h'] ?? 0),
                    'duration' => round((float)($vm['out_seconds'] ?? $vm['seconds'] ?? 0), 1),
                    'alt' => mb_substr('Video shared with the profile of ' . $alt, 0, 160),
                ];
            } else { @unlink($tmpV); @unlink($tmpP); }
        }
    }
    return $out;
}

/* ---------------- public / admin rows ---------------- */

function gtk_public_row(array $r): array {
    $links = json_decode((string)($r['links'] ?? ''), true);
    $pm = json_decode((string)($r['photo_meta'] ?? ''), true) ?: [];
    $vm = json_decode((string)($r['video_meta'] ?? ''), true) ?: [];
    return [
        'id' => 'p' . (int)$r['id'],
        'name' => (string)$r['display_name'],
        'town' => (string)$r['town'],
        'headline' => (string)$r['headline'],
        'story' => (string)$r['story'],
        'years' => (string)($r['years_here'] ?? ''),
        'spot' => (string)($r['fav_spot'] ?? ''),
        'advice' => (string)($r['advice'] ?? ''),
        'links' => is_array($links) ? array_values($links) : [],
        'photo' => (string)$r['photo_status'] === 'published' && !empty($pm['src']) ? $pm : null,
        'video' => (string)$r['video_status'] === 'published' && !empty($vm['src']) ? $vm : null,
        'published' => substr((string)($r['published_at'] ?? ''), 0, 10),
    ];
}

function gtk_live_rows(PDO $pdo): array {
    $st = $pdo->query("SELECT * FROM neighbor_profiles WHERE status = 'published' AND is_test = 0 ORDER BY published_at DESC, id DESC LIMIT 500");
    return $st ? ($st->fetchAll(PDO::FETCH_ASSOC) ?: []) : [];
}

function gtk_admin_row(array $r): array {
    $exp = time() + GTK_PREVIEW_DAYS * 86400;
    return [
        'num' => (int)$r['id'], 'kind' => (string)$r['kind'], 'status' => (string)$r['status'],
        'name' => (string)$r['display_name'], 'first_name' => (string)$r['first_name'], 'last_name' => (string)$r['last_name'],
        'show_initial' => (int)$r['show_initial'] === 1,
        'town' => (string)$r['town'], 'headline' => (string)$r['headline'], 'story' => (string)$r['story'],
        'years' => (string)($r['years_here'] ?? ''), 'spot' => (string)($r['fav_spot'] ?? ''), 'advice' => (string)($r['advice'] ?? ''),
        'links' => json_decode((string)($r['links'] ?? ''), true) ?: [],
        'photo_status' => (string)$r['photo_status'], 'video_status' => (string)$r['video_status'],
        'video_meta' => json_decode((string)($r['video_meta'] ?? ''), true) ?: null,
        'flags' => (string)($r['flags'] ?? ''), 'hold_reason' => (string)($r['hold_reason'] ?? ''),
        'verify_note' => (string)($r['verify_note'] ?? ''),
        'contact_email' => (string)$r['contact_email'],
        'nominator_name' => (string)($r['nominator_name'] ?? ''), 'nominator_email' => (string)($r['nominator_email'] ?? ''),
        'nominator_note' => (string)($r['nominator_note'] ?? ''),
        'featured' => (int)$r['featured'] === 1, 'featured_at' => (string)($r['featured_at'] ?? ''),
        'is_test' => (int)$r['is_test'] === 1,
        'created_at' => (string)$r['created_at'], 'submitted_at' => (string)($r['submitted_at'] ?? ''),
        'consent_expires' => (string)($r['consent_expires'] ?? ''), 'consented_at' => (string)($r['consented_at'] ?? ''),
        'preview_url' => NL_SITE . '/api/profile-preview.php?id=' . (int)$r['id'] . '&e=' . $exp . '&s=' . gtk_preview_sig((int)$r['id'], $exp),
    ];
}

function gtk_preview_sig(int $id, int $exp): string {
    return substr(poll_hmac($id . '|' . $exp, 'gtk-preview'), 0, 32);
}

function gtk_json_path(): string {
    return dirname(__DIR__) . '/data/neighbor-profiles.json';
}

/** The feature (Neighbor of the Week) in force, as [id, featured_at, until] or null. At most GTK_FEATURE_DAYS days. */
function gtk_current_feature(PDO $pdo): ?array {
    $st = $pdo->query("SELECT id, featured_at FROM neighbor_profiles WHERE featured = 1 AND status = 'published' AND is_test = 0 AND featured_at IS NOT NULL ORDER BY featured_at DESC LIMIT 1");
    $r = $st ? $st->fetch(PDO::FETCH_ASSOC) : null;
    if (!$r) return null;
    $at = new DateTimeImmutable((string)$r['featured_at'], new DateTimeZone('America/Chicago'));
    $until = $at->modify('+' . GTK_FEATURE_DAYS . ' days')->format('Y-m-d');
    if ($until <= poll_now()->format('Y-m-d')) return null;
    return ['id' => 'p' . (int)$r['id'], 'featured_at' => $at->format('Y-m-d'), 'until' => $until];
}

function gtk_write_json(PDO $pdo): int {
    $rows = array_map('gtk_public_row', gtk_live_rows($pdo));
    $feat = gtk_current_feature($pdo);
    $payload = json_encode([
        'updated' => poll_now()->format(DATE_ATOM),
        'featured_id' => $feat['id'] ?? null, 'featured_at' => $feat['featured_at'] ?? null, 'featured_until' => $feat['until'] ?? null,
        'items' => $rows,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
    $path = gtk_json_path();
    if (!is_dir(dirname($path))) @mkdir(dirname($path), 0755, true);
    $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (file_put_contents($tmp, (string)$payload, LOCK_EX) === false || !rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('could not write neighbor-profiles.json');
    }
    @chmod($path, 0644);
    return count($rows);
}

/* ---------------- consent tokens and mail ---------------- */

function gtk_token_new(): string {
    return bin2hex(random_bytes(32));
}

function gtk_token_row(PDO $pdo, string $token): ?array {
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) return null;
    $st = $pdo->prepare('SELECT * FROM neighbor_profiles WHERE token_hash = ? LIMIT 1');
    $st->execute([hash('sha256', $token)]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}

function gtk_consent_url(string $token): string {
    return NL_SITE . '/api/profile-nominee.php?t=' . $token;
}

/** Erase a nominee's personal details (decline or expiry). Their email survives only as a one-way hash so nobody can re-invite them. */
function gtk_erase_nominee(PDO $pdo, int $id, string $status, bool $optout): void {
    $st = $pdo->prepare('SELECT email_hash FROM neighbor_profiles WHERE id = ?');
    $st->execute([$id]);
    $h = (string)$st->fetchColumn();
    if ($optout && $h !== '') {
        $pdo->prepare('INSERT IGNORE INTO neighbor_profile_optout (email_hash) VALUES (?)')->execute([$h]);
    }
    $pdo->prepare("UPDATE neighbor_profiles SET status = ?, first_name = '', last_name = '', display_name = '', contact_email = '',
        nominator_name = NULL, nominator_email = NULL, nominator_note = NULL, token_hash = NULL, consent_expires = NULL WHERE id = ?")
        ->execute([$status, $id]);
    gtk_media_delete($id);
}

/** Expire nominations nobody answered in 14 days. Returns how many. */
function gtk_expire_stale(PDO $pdo): int {
    $st = $pdo->query("SELECT id FROM neighbor_profiles WHERE status = 'awaiting_consent' AND consent_expires IS NOT NULL AND consent_expires < NOW()");
    $ids = $st ? ($st->fetchAll(PDO::FETCH_COLUMN) ?: []) : [];
    foreach ($ids as $id) gtk_erase_nominee($pdo, (int)$id, 'expired', false);
    return count($ids);
}

function gtk_send_consent_email(PDO $pdo, string $to, string $nomineeFirst, string $nominator, string $token): bool {
    $url = gtk_consent_url($token);
    $text = "Hello {$nomineeFirst},\n\n"
        . "{$nominator} nominated you for \"Get to Know Your Neighbors,\" a friendly page on Fox Valley Daily Digest that shares the stories and talents of people in Batavia, Geneva and St. Charles.\n\n"
        . "NOTHING about you is published unless you say yes. If you'd like to be featured, use this private link to say yes, then write (or approve) your own short profile. A person at the Digest reads every profile before it goes live:\n\n"
        . $url . "\n\n"
        . "If you'd rather not, you can say no on that same page, or simply ignore this email. The link stops working in " . GTK_CONSENT_DAYS . " days, and we erase your name and email if you decline or don't answer.\n\n"
        . "Fox Valley Daily Digest\nBatavia · Geneva · St. Charles\n" . NL_SITE . "/get-to-know/\n";
    return nl_send_mail($pdo, $to, 'A neighbor nominated you for Get to Know Your Neighbors', $text);
}

/** Fire-and-forget wake (event neighborprofile.submitted); once per finished profile, never for TEST rows. */
function gtk_queue_webhook(PDO $pdo, int $id): void {
    try {
        aal_webhook_boot();
        $st = $pdo->prepare('SELECT is_test, status FROM neighbor_profiles WHERE id = ?');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row || (int)$row['is_test'] === 1) return;
        $claim = $pdo->prepare('UPDATE neighbor_profiles SET webhook_fired_at = ? WHERE id = ? AND webhook_fired_at IS NULL');
        $claim->execute([poll_now()->format('Y-m-d H:i:s'), $id]);
        if ($claim->rowCount() < 1) return;
        $GLOBALS['aal_pending_webhooks'] = (array)($GLOBALS['aal_pending_webhooks'] ?? []);
        $GLOBALS['aal_pending_webhooks'][] = ['event' => 'neighborprofile.submitted', 'id' => $id, 'status' => (string)$row['status']];
    } catch (Throwable $e) {
        error_log('neighborprofile webhook queue failed');
    }
}

function gtk_rate_ok(PDO $pdo, string $ipHash): bool {
    $st = $pdo->prepare("SELECT COUNT(*) FROM neighbor_profiles WHERE ip_hash = ? AND created_at >= (NOW() - INTERVAL 1 DAY)");
    $st->execute([$ipHash]);
    return (int)$st->fetchColumn() < GTK_PER_DAY;
}

/** The profile question fields (shared by the nominee page; the static page has the same fields). $v = current values. */
function gtk_fields_html(array $v, string $idp, bool $withName = true): string {
    $val = static fn(string $k): string => gtk_h((string)($v[$k] ?? ''));
    $towns = '';
    foreach (GTK_TOWNS as $k => $label) {
        $towns .= '<option value="' . $k . '"' . (($v['town'] ?? '') === $k ? ' selected' : '') . '>' . gtk_h($label) . '</option>';
    }
    $h = '';
    if ($withName) {
        $h .= '<div class="nb-row"><div class="field"><label for="' . $idp . '-first">First Name</label>'
            . '<input id="' . $idp . '-first" name="first_name" maxlength="40" required autocomplete="given-name" value="' . $val('first_name') . '"></div>'
            . '<div class="field"><label for="' . $idp . '-last">Last Name</label>'
            . '<input id="' . $idp . '-last" name="last_name" maxlength="40" required autocomplete="family-name" value="' . $val('last_name') . '"></div></div>'
            . '<label class="gtk-check"><input type="checkbox" name="show_initial" value="1"' . (($v['show_initial'] ?? '1') !== '0' ? ' checked' : '') . '> '
            . '<span>Show only my first name and last initial (for example, “Jane D.”)</span></label>';
    }
    $h .= '<div class="field"><label for="' . $idp . '-town">Town</label><select id="' . $idp . '-town" name="town" required><option value="">Choose a town</option>' . $towns . '</select></div>'
        . '<div class="field"><label for="' . $idp . '-headline">Headline</label>'
        . '<input id="' . $idp . '-headline" name="headline" maxlength="90" required placeholder="A short line, like “Retired teacher, now a beekeeper”" value="' . $val('headline') . '"></div>'
        . '<div class="field"><label for="' . $idp . '-story">What makes your story or talent special?</label>'
        . '<textarea id="' . $idp . '-story" name="story" rows="6" minlength="40" maxlength="1000" required>' . $val('story') . '</textarea>'
        . '<p class="nb-hint">Up to 1,000 characters. Please leave phone numbers, email addresses and street addresses out.</p></div>'
        . '<div class="nb-row"><div class="field"><label for="' . $idp . '-years">How long have you lived here? <span class="nb-opt">(optional)</span></label>'
        . '<input id="' . $idp . '-years" name="years_here" maxlength="40" placeholder="For example, 25 years" value="' . $val('years_here') . '"></div>'
        . '<div class="field"><label for="' . $idp . '-spot">A favorite local spot <span class="nb-opt">(optional)</span></label>'
        . '<input id="' . $idp . '-spot" name="fav_spot" maxlength="100" value="' . $val('fav_spot') . '"></div></div>'
        . '<div class="field"><label for="' . $idp . '-advice">Advice, or what you’d like neighbors to know <span class="nb-opt">(optional)</span></label>'
        . '<textarea id="' . $idp . '-advice" name="advice" rows="3" maxlength="500">' . $val('advice') . '</textarea></div>'
        . '<div class="field"><label for="' . $idp . '-links">Links <span class="nb-opt">(optional, up to 3, one per line)</span></label>'
        . '<textarea id="' . $idp . '-links" name="links" rows="3" maxlength="900" placeholder="https://" inputmode="url">' . $val('links') . '</textarea>'
        . '<p class="nb-hint">A website, shop or page about your talent. Each link starts with https://.</p></div>'
        . '<div class="field"><label for="' . $idp . '-photo">A photo <span class="nb-opt">(optional)</span></label>'
        . '<input id="' . $idp . '-photo" name="photo" type="file" accept="image/jpeg,image/png,image/webp,image/heic,image/heif">'
        . '<p class="nb-hint">A photo of you or your craft. We resize and compress it for you. Please use your own photo.</p></div>'
        . '<div class="field"><label for="' . $idp . '-video">A short video <span class="nb-opt">(optional)</span></label>'
        . '<input id="' . $idp . '-video" name="video" type="file" accept="video/mp4,video/quicktime,video/webm,.mp4,.mov,.webm">'
        . '<p class="nb-hint">30 seconds or shorter, 1080p or smaller (MP4, MOV or WebM). A video that is longer is rejected and deleted.</p></div>';
    return $h;
}

function gtk_legal_boxes_html(string $idp): string {
    $link = '<a href="/legal/" target="_blank" rel="noopener">Legal Statements</a>';
    return '<div class="legal-agree"><label class="legal-agree__label" for="' . $idp . '-adult">'
        . '<input class="legal-agree__input" type="checkbox" id="' . $idp . '-adult" name="adult_ok" value="1" required>'
        . '<span class="legal-agree__text">I am 18 or older, or I am the parent or guardian of the person in this profile.</span></label></div>'
        . '<div class="legal-agree"><label class="legal-agree__label" for="' . $idp . '-legal">'
        . '<input class="legal-agree__input" type="checkbox" id="' . $idp . '-legal" name="legal_agree" value="1" required>'
        . '<span class="legal-agree__text">I have read and agree to the ' . $link . '.</span></label></div>';
}

/** Validate the profile question fields from $_POST. Returns [values, error|null]. */
function gtk_read_fields(bool $withName = true): array {
    $v = [];
    $first = vl_clean((string)($_POST['first_name'] ?? ''), GTK_NAME_MAX);
    $last = vl_clean((string)($_POST['last_name'] ?? ''), GTK_NAME_MAX);
    $town = strtolower(trim((string)($_POST['town'] ?? '')));
    $head = vl_clean((string)($_POST['headline'] ?? ''), GTK_HEADLINE_MAX);
    $story = gtk_clean_text((string)($_POST['story'] ?? ''), GTK_STORY_MAX);
    $v = [
        'first_name' => $first, 'last_name' => $last,
        'show_initial' => ((string)($_POST['show_initial'] ?? '') === '1') ? '1' : '0',
        'town' => $town, 'headline' => $head, 'story' => $story,
        'years_here' => vl_clean((string)($_POST['years_here'] ?? ''), GTK_YEARS_MAX),
        'fav_spot' => vl_clean((string)($_POST['fav_spot'] ?? ''), GTK_SPOT_MAX),
        'advice' => gtk_clean_text((string)($_POST['advice'] ?? ''), GTK_ADVICE_MAX),
        'links' => (string)($_POST['links'] ?? ''),
    ];
    if ($withName && (mb_strlen($first) < 1 || mb_strlen($last) < 1)) return [$v, 'Please enter your first and last name.'];
    if (!isset(GTK_TOWNS[$town])) return [$v, 'Please choose a town: Batavia, Geneva or St. Charles.'];
    if (mb_strlen($head) < 8) return [$v, 'Please add a short headline (at least 8 characters).'];
    if (mb_strlen($story) < GTK_STORY_MIN) return [$v, 'Please tell us a little more about what makes your story or talent special (at least ' . GTK_STORY_MIN . ' characters).'];
    $links = gtk_links_parse($v['links']);
    if (isset($links['__bad'])) return [$v, 'One of the links is not usable. Please enter links starting with https://, or leave them blank.'];
    $v['links_list'] = $links;
    $adult = (string)($_POST['adult_ok'] ?? '');
    if (!in_array(strtolower($adult), ['1', 'yes', 'on', 'true'], true)) return [$v, 'Please confirm that you are 18 or older, or the parent or guardian of the person in this profile.'];
    if (!legal_consent_accepted()) return [$v, LEGAL_AGREE_ERROR];
    return [$v, null];
}

function gtk_flag_texts(array $v): array {
    return [$v['first_name'] ?? '', $v['last_name'] ?? '', $v['headline'] ?? '', $v['story'] ?? '', $v['years_here'] ?? '',
        $v['fav_spot'] ?? '', $v['advice'] ?? '', implode(' ', $v['links_list'] ?? [])];
}
