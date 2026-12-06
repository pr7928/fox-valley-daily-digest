<?php
/**
 * Shared Photo of the Month helpers for /api/photo-contest.php and
 * /api/photo-contest-status.php. Live tallies are cached the same way as
 * weekly poll results: one database read per month per live_cache_ttl
 * seconds (default 60), with a stale snapshot served if the database hiccups.
 */
declare(strict_types=1);
if (!defined('FVDD_PHOTOVOTE')) {
    define('FVDD_PHOTOVOTE', true);
}
require_once __DIR__ . '/photo-lib.php';

function pc_month(?DateTimeImmutable $d = null): string {
    return ($d ?? poll_now())->format('Y-m');
}

function pc_days_left(): int {
    $now = poll_now();
    $last = (int)$now->format('t');
    return $last - (int)$now->format('j') + 1;
}

/** Photo of the Month categories (Paul, Dec 6, 2026, t878u-t888u). Keys are stored on every vote. */
const PC_CATEGORIES = ['landscapes' => 'Landscapes & Places', 'pets' => 'Pets', 'people' => 'People & Community'];
const PC_DEFAULT_CATEGORY = 'landscapes';

function pc_category_of(array $photos, string $photo): string {
    $c = (string)($photos[$photo]['category'] ?? PC_DEFAULT_CATEGORY);
    return isset(PC_CATEGORIES[$c]) ? $c : PC_DEFAULT_CATEGORY;
}

function pc_schema(PDO $pdo): void {
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    $pdo->exec("CREATE TABLE IF NOT EXISTS photo_contest_votes (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        photo VARCHAR(24) NOT NULL,
        month CHAR(7) NOT NULL,
        category VARCHAR(16) NOT NULL DEFAULT 'landscapes',
        ip_hash CHAR(64) NOT NULL,
        client_hash CHAR(64) NOT NULL,
        created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
        UNIQUE KEY uniq_month_cat_client (month, category, client_hash),
        KEY idx_month (month, photo),
        KEY idx_month_cat_ip (month, category, ip_hash)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // Migrations for existing installs. Paul (Dec 6, 2026): one vote per device and up to 4 per
    // household (hashed IP) each month IN EACH CATEGORY. Votes cast before categories existed were all
    // for Landscapes & Places photos, so the column default puts them there unchanged.
    try {
        $col = $pdo->query("SHOW COLUMNS FROM photo_contest_votes LIKE 'category'");
        if (!$col || !$col->fetch()) {
            $pdo->exec("ALTER TABLE photo_contest_votes ADD COLUMN category VARCHAR(16) NOT NULL DEFAULT 'landscapes' AFTER month");
        }
        $has = static function (string $name) use ($pdo): bool {
            $idx = $pdo->query("SHOW INDEX FROM photo_contest_votes WHERE Key_name = " . $pdo->quote($name));
            return (bool)($idx && $idx->fetch());
        };
        if (!$has('uniq_month_cat_client')) {
            $pdo->exec('ALTER TABLE photo_contest_votes ADD UNIQUE KEY uniq_month_cat_client (month, category, client_hash)');
        }
        if (!$has('idx_month_cat_ip')) {
            $pdo->exec('ALTER TABLE photo_contest_votes ADD KEY idx_month_cat_ip (month, category, ip_hash)');
        }
        foreach (['uniq_month_ip', 'uniq_month_client', 'idx_month_ip'] as $old) {
            if ($has($old)) {
                $pdo->exec('ALTER TABLE photo_contest_votes DROP INDEX ' . $old);
            }
        }
    } catch (Throwable $e) {
        error_log('photo contest schema update skipped');
    }
}

const PC_HOUSEHOLD_CAP = 4;

/** Votes this household (hashed network) has cast this month in one category. */
function pc_household_count(PDO $pdo, string $month, string $category, string $ipHash): int {
    $st = $pdo->prepare('SELECT COUNT(*) FROM photo_contest_votes WHERE month = ? AND category = ? AND ip_hash = ?');
    $st->execute([$month, $category, $ipHash]);
    return (int)$st->fetchColumn();
}

/** @return array<string,int> household votes per category this month (every category present). */
function pc_household_counts(PDO $pdo, string $month, string $ipHash): array {
    $out = array_fill_keys(array_keys(PC_CATEGORIES), 0);
    $st = $pdo->prepare('SELECT category, COUNT(*) AS n FROM photo_contest_votes WHERE month = ? AND ip_hash = ? GROUP BY category');
    $st->execute([$month, $ipHash]);
    foreach ($st as $r) {
        $c = (string)$r['category'];
        if (isset($out[$c])) {
            $out[$c] = (int)$r['n'];
        }
    }
    return $out;
}

function pc_counts(PDO $pdo, string $month): array {
    $st = $pdo->prepare('SELECT photo, COUNT(*) AS n FROM photo_contest_votes WHERE month = ? GROUP BY photo');
    $st->execute([$month]);
    $out = [];
    foreach ($st as $r) {
        $out[(string)$r['photo']] = (int)$r['n'];
    }
    return $out;
}

/** Most votes; ties go to the earlier submission, then the lower pipeline id, then the key. */
function pc_winner(array $counts, array $photos, string $month, ?string $category = null): ?string {
    $ranked = pc_rank_photos($counts, $photos, $month, true, $category);
    return $ranked[0] ?? null;
}

/**
 * Eligible photo keys, highest votes first. Ties go to earlier `at`, then lower id, then the key.
 * When $requireVotes is true, photos with no votes are omitted (used to pick a winner).
 *
 * @return list<string>
 */
function pc_rank_photos(array $counts, array $photos, string $month, bool $requireVotes = false, ?string $category = null): array {
    $keys = [];
    foreach ($photos as $p => $meta) {
        $p = (string)$p;
        if ($category !== null && pc_category_of($photos, $p) !== $category) {
            continue;
        }
        $test = str_starts_with($p, 'test-');
        if (!$test && (string)($meta['month'] ?? '') !== $month) {
            continue;
        }
        $n = (int)($counts[$p] ?? 0);
        if ($requireVotes && $n < 1) {
            continue;
        }
        $keys[] = $p;
    }
    usort($keys, static function (string $a, string $b) use ($counts, $photos): int {
        $na = (int)($counts[$a] ?? 0);
        $nb = (int)($counts[$b] ?? 0);
        if ($na !== $nb) {
            return $nb <=> $na;
        }
        $metaA = $photos[$a] ?? [];
        $metaB = $photos[$b] ?? [];
        $atA = (string)($metaA['at'] ?? '9999-12-31 00:00:00');
        $atB = (string)($metaB['at'] ?? '9999-12-31 00:00:00');
        if ($atA !== $atB) {
            return $atA <=> $atB;
        }
        $idA = (int)($metaA['id'] ?? PHP_INT_MAX);
        $idB = (int)($metaB['id'] ?? PHP_INT_MAX);
        if ($idA !== $idB) {
            return $idA <=> $idB;
        }
        return $a <=> $b;
    });
    return $keys;
}

function pc_cache_file(string $month): ?string {
    if (!preg_match('/^\d{4}-\d{2}$/', $month)) {
        return null;
    }
    $dir = poll_cache_dir();
    if ($dir === null) {
        return null;
    }
    return $dir . '/live-photo-contest-' . $month . '.json';
}

/** A vote just landed: drop the snapshot, but at most once every 15 seconds so a vote storm cannot hammer the DB. */
function pc_cache_nudge(string $month): void {
    $file = pc_cache_file($month);
    if ($file !== null && is_file($file) && (time() - (int)@filemtime($file)) >= 15) {
        @unlink($file);
    }
}

/**
 * Public live tallies for a contest month: counts, total, leader, and the current Top 4.
 * Never includes voter identity. Cheap: one DB query per month per live_cache_ttl seconds
 * (default 60). A stale snapshot is served if the database hiccups.
 *
 * @return array<string, mixed>|null
 */
function pc_live_status(PDO $pdo, string $month, array $photos): ?array {
    $ttl = max(5, (int)(poll_config()['live_cache_ttl'] ?? 60));
    $file = pc_cache_file($month);
    $cached = null;
    if ($file !== null && is_readable($file)) {
        $decoded = json_decode((string)@file_get_contents($file), true);
        if (is_array($decoded) && isset($decoded['counts'], $decoded['total'])) {
            $cached = $decoded;
            if ((time() - (int)@filemtime($file)) < $ttl) {
                return $cached;
            }
        }
    }
    try {
        pc_schema($pdo);
        $counts = pc_counts($pdo, $month);
    } catch (Throwable $e) {
        error_log('photo contest live status failed');
        return $cached;
    }
    $ranked = pc_rank_photos($counts, $photos, $month, false);
    $top = [];
    foreach (array_slice($ranked, 0, 4) as $i => $p) {
        $top[] = [
            'rank' => $i + 1,
            'photo' => $p,
            'votes' => (int)($counts[$p] ?? 0),
        ];
    }
    $payload = [
        'month' => $month,
        'counts' => $counts,
        'total' => (int)array_sum($counts),
        'leader' => pc_winner($counts, $photos, $month),
        'leaders' => (object)array_map(static fn(string $c): ?string => pc_winner($counts, $photos, $month, $c),
            array_combine(array_keys(PC_CATEGORIES), array_keys(PC_CATEGORIES))),
        'top' => $top,
        'updated' => time(),
    ];
    if ($file !== null) {
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, json_encode($payload, JSON_UNESCAPED_UNICODE)) !== false) {
            @rename($tmp, $file);
        } else {
            @unlink($tmp);
        }
    }
    return $payload;
}
