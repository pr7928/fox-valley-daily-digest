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

function pc_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS photo_contest_votes (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        photo VARCHAR(24) NOT NULL,
        month CHAR(7) NOT NULL,
        ip_hash CHAR(64) NOT NULL,
        client_hash CHAR(64) NOT NULL,
        created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
        UNIQUE KEY uniq_month_client (month, client_hash),
        KEY idx_month (month, photo),
        KEY idx_month_ip (month, ip_hash)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // Existing installs had UNIQUE(month, ip_hash), which blocked a second device on the same network.
    // Paul (Dec 6, 2026): one vote per device, up to 4 per household (hashed IP) each month.
    try {
        $idx = $pdo->query("SHOW INDEX FROM photo_contest_votes WHERE Key_name = 'uniq_month_ip'");
        if ($idx && $idx->fetch()) {
            $pdo->exec('ALTER TABLE photo_contest_votes DROP INDEX uniq_month_ip');
        }
        $idx = $pdo->query("SHOW INDEX FROM photo_contest_votes WHERE Key_name = 'idx_month_ip'");
        if (!$idx || !$idx->fetch()) {
            $pdo->exec('ALTER TABLE photo_contest_votes ADD KEY idx_month_ip (month, ip_hash)');
        }
    } catch (Throwable $e) {
        error_log('photo contest schema update skipped');
    }
}

const PC_HOUSEHOLD_CAP = 4;

function pc_household_count(PDO $pdo, string $month, string $ipHash): int {
    $st = $pdo->prepare('SELECT COUNT(*) FROM photo_contest_votes WHERE month = ? AND ip_hash = ?');
    $st->execute([$month, $ipHash]);
    return (int)$st->fetchColumn();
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
function pc_winner(array $counts, array $photos, string $month): ?string {
    $ranked = pc_rank_photos($counts, $photos, $month, true);
    return $ranked[0] ?? null;
}

/**
 * Eligible photo keys, highest votes first. Ties go to earlier `at`, then lower id, then the key.
 * When $requireVotes is true, photos with no votes are omitted (used to pick a winner).
 *
 * @return list<string>
 */
function pc_rank_photos(array $counts, array $photos, string $month, bool $requireVotes = false): array {
    $keys = [];
    foreach ($photos as $p => $meta) {
        $p = (string)$p;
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
