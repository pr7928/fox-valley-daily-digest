<?php
/**
 * Shop Local (private preview, Paul pt1202u): shared helpers for the free independent-shop directory.
 * Mirrors Local Contractors (contractors-lib.php) but uses its OWN tables (shop_posts) and its own private logo folder,
 * so nothing here reads or writes contractor or restaurant data. Contractor helpers are reused read-only
 * (URL cleaning, phrase screening); ctr_init_schema() / ctr_write_json() are never called from here.
 *
 * Preview rule: every submission is HELD for Paul (SHOP_AUTOPUBLISH = false). Paul approves with
 * `fox-valley-digest/shops.py list`, then `approve ID` / `remove ID`, then `shops.py build` re-bakes the page.
 * Privacy: owner/contact name and email are private and never shown. Sends no email.
 */
declare(strict_types=1);
require_once __DIR__ . '/contractors-lib.php';

const SHOP_AUTOPUBLISH = false;   // preview: hold everything for Paul
const SHOP_NTFY = false;          // preview: no phone push for test traffic
const SHOP_CITIES = ['batavia' => 'Batavia', 'geneva' => 'Geneva', 'st-charles' => 'St. Charles'];
const SHOP_CATEGORIES = [
    'boutiques-clothing' => 'Boutiques & Clothing',
    'gifts-specialty' => 'Gifts & Specialty',
    'antiques-resale' => 'Antiques & Resale',
    'home-decor-furniture' => 'Home Decor & Furniture',
    'books-music-games' => 'Books, Music & Games',
    'art-crafts' => 'Art & Crafts',
    'florists-garden' => 'Florists & Garden',
    'specialty-food-wine' => 'Specialty Food & Wine',
    'jewelry' => 'Jewelry',
    'pets' => 'Pets',
    'sporting-goods-bikes' => 'Sporting Goods & Bikes',
    'toys-baby' => 'Toys & Baby',
    'health-beauty' => 'Health & Beauty',
    'hardware' => 'Hardware',
    'other' => 'Other Shops',
];
const SHOP_DESC_MIN = 20;
const SHOP_DESC_MAX = 300;
const SHOP_HOURS_MAX = 160;
const SHOP_ADDR_MAX = 140;
const SHOP_LOGO_MAX = 2097152; // 2 MB
const SHOP_ZIPS = ['60510', '60134', '60174', '60175'];

/** National chains and franchises (independent shops only). Any hit holds the listing. */
const SHOP_CHAIN_PHRASES = [
    'walmart', 'kohl\'s', 'kohls', 'tj maxx', 'tjmaxx', 'marshalls', 'homegoods', 'home goods', 'ross dress',
    'old navy', 'macy\'s', 'jcpenney', 'nordstrom', 'barnes & noble', 'barnes and noble', 'michaels', 'hobby lobby',
    'joann', 'petsmart', 'petco', 'dick\'s sporting', 'ulta', 'sephora', 'bath & body works', 'bath and body works',
    'apricot lane', 'lowe\'s', 'home depot', 'menards', 'ace hardware', 'walgreens', 'cvs', 'goodwill', 'kay jewelers',
    'zales', 'pandora', 'franchise', 'franchisee', 'nationwide', 'national chain', 'corporate office', 'locations across',
];

function shop_init_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS shop_posts (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        shop_name VARCHAR(120) NOT NULL,
        name_key VARCHAR(140) NOT NULL,
        city VARCHAR(16) NOT NULL,
        category VARCHAR(40) NOT NULL,
        address VARCHAR(160) NOT NULL,
        phone VARCHAR(20) NULL,
        website VARCHAR(400) NULL,
        facebook_url VARCHAR(400) NULL,
        instagram_url VARCHAR(400) NULL,
        description VARCHAR(400) NOT NULL,
        hours VARCHAR(200) NULL,
        contact_name VARCHAR(80) NOT NULL,
        email VARCHAR(254) NOT NULL,
        owner_confirmed TINYINT NOT NULL DEFAULT 0,
        logo_ref VARCHAR(32) NULL,
        logo_type VARCHAR(8) NULL,
        ip_hash CHAR(64) NOT NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'held',
        hold_reason VARCHAR(255) NULL,
        report_count INT UNSIGNED NOT NULL DEFAULT 0,
        is_test TINYINT NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_shop_status (status, city, created_at),
        KEY idx_shop_name (name_key, city),
        KEY idx_shop_ip (ip_hash, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/* ---------------- logos (private until Paul approves; shops.py copies approved logos into the page) ---------------- */

function shop_logo_dir(): string {
    $doc = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    $candidates = [];
    if ($doc !== '') {
        $candidates[] = dirname($doc) . '/fvdd-shop-logos';
    }
    $candidates[] = sys_get_temp_dir() . '/fvdd-shop-logos';
    foreach ($candidates as $dir) {
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        if (is_dir($dir) && is_writable($dir)) {
            $ht = $dir . '/.htaccess';
            if (!is_file($ht)) {
                @file_put_contents($ht, "Require all denied\nDeny from all\nOptions -Indexes -ExecCGI\n");
            }
            return $dir;
        }
    }
    throw new RuntimeException('no logo dir');
}

function shop_logo_path(string $ref, string $type): string {
    $ext = ['png' => 'png', 'jpg' => 'jpg', 'webp' => 'webp'][$type] ?? 'bin';
    if (!preg_match('/^[a-f0-9]{16}$/', $ref)) {
        throw new RuntimeException('bad logo ref');
    }
    return shop_logo_dir() . '/' . $ref . '.' . $ext;
}

/** @return array{0:string,1:string}|null [ref, type] or null when no file was sent. Throws RuntimeException with a reader-safe message. */
function shop_store_logo(?array $file): ?array {
    if ($file === null) {
        return null;
    }
    $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err === UPLOAD_ERR_NO_FILE || ($err === UPLOAD_ERR_OK && (int)($file['size'] ?? 0) === 0)) {
        return null;
    }
    $msg = 'Please upload a logo or photo under 2 MB, as a JPG, PNG, or WebP file.';
    if ($err !== UPLOAD_ERR_OK || (int)($file['size'] ?? 0) > SHOP_LOGO_MAX || !is_uploaded_file((string)($file['tmp_name'] ?? ''))) {
        throw new RuntimeException($msg);
    }
    $tmp = (string)$file['tmp_name'];
    $info = @getimagesize($tmp);
    $type = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_WEBP => 'webp'][$info[2] ?? 0] ?? null;
    if ($type === null || (int)($info[0] ?? 0) < 64 || (int)($info[1] ?? 0) < 64) {
        throw new RuntimeException($msg);
    }
    $ref = bin2hex(random_bytes(8));
    $dest = shop_logo_path($ref, $type);
    if (!@move_uploaded_file($tmp, $dest)) {
        throw new RuntimeException('The logo could not be saved just now. Please try again shortly.');
    }
    @chmod($dest, 0640);
    return [$ref, $type];
}

function shop_delete_logo(?string $ref, ?string $type): void {
    if (!$ref || !$type) {
        return;
    }
    try {
        $p = shop_logo_path($ref, $type);
        if (is_file($p)) {
            @unlink($p);
        }
    } catch (Throwable $e) {
    }
}

/* ---------------- validation ---------------- */

/** Facebook / Instagram profile links only. @return array{0:string|null,1:string|null} */
function shop_validate_social(string $raw, string $kind): array {
    if (trim($raw) === '') {
        return ['', null];
    }
    $u = ctr_clean_url($raw);
    $host = $u === null ? '' : ctr_host($u);
    $ok = $kind === 'facebook'
        ? in_array($host, ['facebook.com', 'www.facebook.com', 'm.facebook.com', 'fb.com'], true)
        : in_array($host, ['instagram.com', 'www.instagram.com'], true);
    if ($u === null || !$ok) {
        return [null, $kind === 'facebook' ? 'Please enter a facebook.com link, or leave it blank.' : 'Please enter an instagram.com link, or leave it blank.'];
    }
    return [$u, null];
}

/* ---------------- screening (same strict family-friendly checks as Local Contractors) ---------------- */

/** Reasons a human should look closer. Fails closed. In preview everything is held anyway; reasons help Paul review. */
function shop_screen(PDO $pdo, array $p): array {
    $why = [];
    try {
        $clean = [];
        foreach ([(string)$p['shop_name'], (string)$p['description'], (string)$p['hours']] as $f) {
            $clean[] = preg_replace('/^\s*(test:|\[test\])\s*/i', '', $f) ?? $f;
        }
        $blob = implode(' ', $clean);
        foreach (deals_guard_text(['name' => $clean[0], 'description' => $clean[1], 'hours' => $clean[2]]) as $hit) {
            $cat = (string)($hit['category'] ?? '');
            $why[] = [
                'vulgar' => 'vulgar language', 'sexual' => 'sexual language', 'hate' => 'hateful language',
                'political' => 'political content', 'unsafe' => 'unsafe or spam content',
            ][$cat] ?? 'flagged language';
        }
        if (ctr_phrase_hit($blob, NB_INSULT_PHRASES)) $why[] = 'disrespectful language';
        if (ctr_phrase_hit($blob, CTR_UNPROFESSIONAL)) $why[] = 'violent or unprofessional language';
        if (submit_url_count($blob) > 0) $why[] = 'link in text';
        $lower = ' ' . mb_strtolower($blob) . ' ';
        foreach (SUBMIT_BANNED as $w) {
            if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($w, '/') . '(?![\p{L}\p{N}])/u', $lower)) {
                $why[] = 'banned word';
                break;
            }
        }
        if (ctr_phrase_hit($clean[0] . ' ' . $clean[1], SHOP_CHAIN_PHRASES)) $why[] = 'possible chain or franchise';
        if (!empty($p['had_contact'])) $why[] = 'contact info in public text';
        if (submit_caps_ratio($clean[0]) > 0.8 || submit_caps_ratio($clean[1]) > 0.6) $why[] = 'all caps';
        if (preg_match('/(.)\1{5,}|[!?]{3,}/u', $blob)) $why[] = 'repeated characters';
        if (preg_match('~tricitiescentral~i', $blob . ' ' . (string)($p['website'] ?? ''))) $why[] = 'competitor content';
        if (!preg_match('/\b(' . implode('|', SHOP_ZIPS) . ')\b/', (string)$p['address'])) $why[] = 'no local ZIP in address (check town)';
        $dup = $pdo->prepare("SELECT id FROM shop_posts WHERE name_key = ? AND city = ? AND status IN ('published','held') AND created_at >= (NOW() - INTERVAL 180 DAY) LIMIT 1");
        $dup->execute([$p['name_key'], $p['city']]);
        if ($dup->fetchColumn()) $why[] = 'possible duplicate listing';
    } catch (Throwable $e) {
        error_log('shops screen error: ' . get_class($e));
        return ['screening error'];
    }
    return array_values(array_unique($why));
}

/* ---------------- rows ---------------- */

function shop_public_row(array $r): array {
    return [
        'id' => (int)$r['id'],
        'name' => nb_strip_contacts((string)$r['shop_name']),
        'city' => (string)$r['city'],
        'category' => isset(SHOP_CATEGORIES[(string)$r['category']]) ? (string)$r['category'] : 'other',
        'address' => (string)$r['address'],
        'phone' => (string)($r['phone'] ?? ''),
        'website' => (string)($r['website'] ?? ''),
        'facebook' => (string)($r['facebook_url'] ?? ''),
        'instagram' => (string)($r['instagram_url'] ?? ''),
        'description' => nb_strip_contacts((string)$r['description']),
        'hours' => (string)($r['hours'] ?? ''),
        'has_logo' => !empty($r['logo_ref']),
        'posted' => substr((string)$r['created_at'], 0, 10),
    ];
}
