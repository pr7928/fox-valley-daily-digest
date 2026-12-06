<?php
/**
 * Reader Photos: shared helpers.
 * Uploads are re-encoded (EXIF/GPS stripped) and stored OUTSIDE public_html.
 * Nothing here publishes anything. A new upload stays status "new" (private) and wakes the
 * screening routine through the same webhook Ask a Local uses (event photo.submitted).
 * The box screens it, then publishes or rejects it with photo_queue.py.
 */
declare(strict_types=1);
require_once __DIR__ . '/poll-lib.php';
require_once __DIR__ . '/askalocal-lib.php'; // webhook plumbing (aal_webhook_boot, aal_webhook_post)

const PHOTO_MAX_BYTES = 10485760;      // 10 MB
const PHOTO_MAX_PIXELS = 60000000;     // 60 MP decode guard
const PHOTO_WEB_EDGE = 1600;
const PHOTO_THUMB_EDGE = 480;
const PHOTO_CITIES = ['batavia' => 'Batavia', 'geneva' => 'Geneva', 'st-charles' => 'St. Charles', 'outside' => 'Outside the Tri-Cities'];

function photo_init_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS photo_submissions (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        ref CHAR(16) NOT NULL,
        caption VARCHAR(240) NOT NULL,
        city VARCHAR(32) NOT NULL,
        spot VARCHAR(120) NULL,
        credit_name VARCHAR(80) NOT NULL,
        handle VARCHAR(120) NULL,
        email VARCHAR(254) NOT NULL,
        ip_hash CHAR(64) NOT NULL,
        file_sha CHAR(64) NOT NULL,
        src_type VARCHAR(20) NOT NULL,
        width INT UNSIGNED NOT NULL,
        height INT UNSIGNED NOT NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'new',
        is_test TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_ref (ref),
        KEY idx_photo_status (status, created_at),
        KEY idx_photo_ip (ip_hash, created_at),
        KEY idx_photo_sha (file_sha)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    static $migrated = false;
    if ($migrated) {
        return;
    }
    $migrated = true;
    try {
        foreach ([
            'webhook_fired_at' => 'DATETIME NULL DEFAULT NULL',
            'published_at' => 'DATETIME NULL DEFAULT NULL',
            'reject_reason' => 'VARCHAR(20) NULL DEFAULT NULL',
            'category' => "VARCHAR(16) NULL DEFAULT NULL",  // landscapes|pets|people (Paul, Dec 6, 2026)
            'people_consent' => 'TINYINT(1) NOT NULL DEFAULT 0',  // everyone pictured agreed (guardian for under 18)
        ] as $col => $def) {
            if (!aal_has_column($pdo, 'photo_submissions', $col)) {
                $pdo->exec("ALTER TABLE photo_submissions ADD COLUMN {$col} {$def}");
            }
        }
    } catch (Throwable $e) {
        error_log('photo schema migration skipped');
    }
}

/**
 * Queue one fire-and-forget wake for a new, unscreened photo (event photo.submitted).
 * At most one POST per photo (claimed in webhook_fired_at), never for TEST photos,
 * sent after the reader's response is finished, 3 second timeout. Never throws.
 */
function photo_queue_webhook(PDO $pdo, int $id): void {
    try {
        aal_webhook_boot();
        if ($id <= 0) {
            return;
        }
        $st = $pdo->prepare("SELECT id, is_test FROM photo_submissions WHERE id = ? AND status = 'new'");
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row || (int)$row['is_test'] === 1) {
            return;
        }
        $claim = $pdo->prepare("UPDATE photo_submissions SET webhook_fired_at = ? WHERE id = ? AND status = 'new' AND webhook_fired_at IS NULL");
        $claim->execute([poll_now()->format('Y-m-d H:i:s'), $id]);
        if ($claim->rowCount() < 1) {
            return;
        }
        if (!isset($GLOBALS['aal_pending_webhooks']) || !is_array($GLOBALS['aal_pending_webhooks'])) {
            $GLOBALS['aal_pending_webhooks'] = [];
        }
        $GLOBALS['aal_pending_webhooks'][] = ['event' => 'photo.submitted', 'id' => $id];
    } catch (Throwable $e) {
        error_log('photo webhook queue failed');
    }
}

function photo_db(): PDO {
    $pdo = poll_db();
    photo_init_schema($pdo);
    return $pdo;
}

/** Private storage directory, outside the web root when possible. */
function photo_store_dir(): string {
    $doc = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    $candidates = [];
    if ($doc !== '') {
        $candidates[] = dirname($doc) . '/fvdd-reader-photos';
    }
    $candidates[] = __DIR__ . '/../private-uploads/reader-photos';
    foreach ($candidates as $dir) {
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        if (is_dir($dir) && is_writable($dir)) {
            // Belt and braces if this ever ends up inside public_html.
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
    throw new RuntimeException('no writable photo store');
}

function photo_store_is_private(string $dir): bool {
    $doc = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    if ($doc === '') {
        return false;
    }
    $realDoc = realpath($doc) ?: $doc;
    $realDir = realpath($dir) ?: $dir;
    return !str_starts_with($realDir . '/', rtrim($realDoc, '/') . '/');
}

function photo_heic_supported(): bool {
    if (!class_exists('Imagick')) {
        return false;
    }
    try {
        return count(Imagick::queryFormats('HEIC')) > 0 || count(Imagick::queryFormats('HEIF')) > 0;
    } catch (Throwable $e) {
        return false;
    }
}

/** Sniff the real type from magic bytes (never trust the browser's Content-Type). */
function photo_sniff_type(string $path): ?string {
    $fh = @fopen($path, 'rb');
    if (!$fh) {
        return null;
    }
    $head = (string)fread($fh, 32);
    fclose($fh);
    if (strncmp($head, "\xFF\xD8\xFF", 3) === 0) {
        return 'jpeg';
    }
    if (strncmp($head, "\x89PNG\r\n\x1A\n", 8) === 0) {
        return 'png';
    }
    if (strncmp($head, 'RIFF', 4) === 0 && substr($head, 8, 4) === 'WEBP') {
        return 'webp';
    }
    if (substr($head, 4, 4) === 'ftyp') {
        $brand = substr($head, 8, 4);
        if (in_array($brand, ['heic', 'heix', 'hevc', 'hevx', 'heim', 'heis', 'mif1', 'msf1'], true)) {
            return 'heic';
        }
    }
    return null;
}

function photo_finfo_ok(string $path, string $type): bool {
    if (!function_exists('finfo_open')) {
        return true;
    }
    $fi = finfo_open(FILEINFO_MIME_TYPE);
    $mime = (string)finfo_file($fi, $path);
    finfo_close($fi);
    $allowed = [
        'jpeg' => ['image/jpeg', 'image/pjpeg'],
        'png' => ['image/png'],
        'webp' => ['image/webp'],
        'heic' => ['image/heic', 'image/heif', 'image/heic-sequence', 'image/heif-sequence', 'application/octet-stream'],
    ];
    return in_array($mime, $allowed[$type] ?? [], true);
}

/**
 * Decode, auto-orient, strip all metadata, and write web + thumb JPEGs.
 * Returns [width, height] of the web image. The original upload is never kept.
 */
function photo_reencode(string $src, string $type, string $webOut, string $thumbOut): array {
    if (class_exists('Imagick')) {
        try {
            return photo_reencode_imagick($src, $type, $webOut, $thumbOut);
        } catch (Throwable $e) {
            if ($type === 'heic') {
                throw $e;
            }
        }
    }
    if ($type === 'heic') {
        throw new RuntimeException('heic unsupported');
    }
    return photo_reencode_gd($src, $type, $webOut, $thumbOut);
}

function photo_reencode_imagick(string $src, string $type, string $webOut, string $thumbOut): array {
    $probe = new Imagick();
    $probe->pingImage($src);
    if ($probe->getImageWidth() * $probe->getImageHeight() > PHOTO_MAX_PIXELS) {
        throw new RuntimeException('too many pixels');
    }
    $probe->clear();
    $im = new Imagick();
    $im->readImage($src . '[0]');
    $im = $im->getImage();
    // Auto-orient from EXIF before the metadata is stripped.
    switch ($im->getImageOrientation()) {
        case Imagick::ORIENTATION_TOPRIGHT: $im->flopImage(); break;
        case Imagick::ORIENTATION_BOTTOMRIGHT: $im->rotateImage('#000', 180); break;
        case Imagick::ORIENTATION_BOTTOMLEFT: $im->flipImage(); break;
        case Imagick::ORIENTATION_LEFTTOP: $im->flopImage(); $im->rotateImage('#000', -90); break;
        case Imagick::ORIENTATION_RIGHTTOP: $im->rotateImage('#000', 90); break;
        case Imagick::ORIENTATION_RIGHTBOTTOM: $im->flopImage(); $im->rotateImage('#000', 90); break;
        case Imagick::ORIENTATION_LEFTBOTTOM: $im->rotateImage('#000', -90); break;
    }
    $im->setImageOrientation(Imagick::ORIENTATION_TOPLEFT);
    try {
        $im->transformImageColorspace(Imagick::COLORSPACE_SRGB);
    } catch (Throwable $e) {
        // keep going
    }
    if ($im->getImageAlphaChannel()) {
        $bg = new Imagick();
        $bg->newImage($im->getImageWidth(), $im->getImageHeight(), new ImagickPixel('#ffffff'));
        $bg->compositeImage($im, Imagick::COMPOSITE_OVER, 0, 0);
        $im = $bg;
    }
    $im->stripImage();
    $out = [];
    foreach ([[PHOTO_WEB_EDGE, $webOut, 84], [PHOTO_THUMB_EDGE, $thumbOut, 78]] as [$edge, $path, $q]) {
        $c = clone $im;
        if ($c->getImageWidth() > $edge || $c->getImageHeight() > $edge) {
            $c->resizeImage($edge, $edge, Imagick::FILTER_LANCZOS, 1, true);
        }
        $c->setImageFormat('jpeg');
        $c->setImageCompressionQuality($q);
        $c->setInterlaceScheme(Imagick::INTERLACE_PLANE);
        $c->stripImage();
        if (!$c->writeImage($path)) {
            throw new RuntimeException('write failed');
        }
        if (!$out) {
            $out = [$c->getImageWidth(), $c->getImageHeight()];
        }
        $c->clear();
    }
    $im->clear();
    return $out;
}

function photo_reencode_gd(string $src, string $type, string $webOut, string $thumbOut): array {
    $info = @getimagesize($src);
    if (!$info || $info[0] * $info[1] > PHOTO_MAX_PIXELS) {
        throw new RuntimeException('bad image');
    }
    $img = match ($type) {
        'jpeg' => @imagecreatefromjpeg($src),
        'png' => @imagecreatefrompng($src),
        'webp' => @imagecreatefromwebp($src),
        default => false,
    };
    if (!$img) {
        throw new RuntimeException('decode failed');
    }
    if ($type === 'jpeg' && function_exists('exif_read_data')) {
        $exif = @exif_read_data($src);
        $o = (int)($exif['Orientation'] ?? 1);
        if (in_array($o, [3, 6, 8], true)) {
            $img = imagerotate($img, $o === 3 ? 180 : ($o === 6 ? -90 : 90), 0);
        }
    }
    $w = imagesx($img);
    $h = imagesy($img);
    $out = [];
    foreach ([[PHOTO_WEB_EDGE, $webOut, 84], [PHOTO_THUMB_EDGE, $thumbOut, 78]] as [$edge, $path, $q]) {
        $scale = min(1, $edge / max($w, $h));
        $nw = max(1, (int)round($w * $scale));
        $nh = max(1, (int)round($h * $scale));
        $dst = imagecreatetruecolor($nw, $nh);
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
        imagecopyresampled($dst, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
        imageinterlace($dst, true);
        if (!imagejpeg($dst, $path, $q)) {
            throw new RuntimeException('write failed');
        }
        imagedestroy($dst);
        if (!$out) {
            $out = [$nw, $nh];
        }
    }
    imagedestroy($img);
    return $out;
}

/** Client key for rate limits: IPv6 is grouped by /64 so privacy-address rotation can't dodge limits. */
function photo_ip_key(): string {
    $ip = poll_client_ip();
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
        $bin = @inet_pton($ip);
        if ($bin !== false && strlen($bin) === 16) {
            return 'v6:' . bin2hex(substr($bin, 0, 8));
        }
    }
    return $ip;
}

function photo_paths(string $ref): array {
    $dir = photo_store_dir();
    return [$dir . '/' . $ref . '-1600.jpg', $dir . '/' . $ref . '-thumb.jpg'];
}
