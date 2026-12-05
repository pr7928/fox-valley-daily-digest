<?php
/**
 * Geocode cache for live reader-submitted events (Events Map pins).
 * GET returns {updated, items:{id:{lat,lng,approx,town}}} for published events only.
 * Looks up any missing addresses (Nominatim, cached) and falls back to a town-center pin.
 * Read-only from the caller's point of view; no input is stored.
 */
declare(strict_types=1);
require_once __DIR__ . '/submit-lib.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$path = submit_json_path();
$payload = is_file($path) ? json_decode((string)file_get_contents($path), true) : null;
$items = is_array($payload['items'] ?? null) ? $payload['items'] : [];
$events = [];
foreach ($items as $it) {
    if (is_array($it) && ($it['kind'] ?? '') === 'event') {
        $events[] = $it;
    }
}
try {
    submit_attach_geo($events, true);
} catch (Throwable $e) {
    // Still return whatever is already cached.
}
$cache = submit_load_geo();
$out = [];
foreach ($events as $it) {
    $id = (string)($it['id'] ?? '');
    if ($id === '') {
        continue;
    }
    $hit = $cache[$id] ?? null;
    if (!is_array($hit) || ($hit['lat'] ?? null) === null) {
        continue;
    }
    $out[$id] = [
        'lat' => $hit['lat'],
        'lng' => $hit['lng'],
        'approx' => !empty($hit['approx']),
        'town' => (string)($hit['town'] ?? ''),
    ];
}
poll_json(['ok' => true, 'updated' => (new DateTimeImmutable('now', new DateTimeZone(POLL_TZ)))->format(DATE_ATOM), 'items' => $out]);
