<?php
/**
 * Picture of the Week voting is retired (Dec. 1, 2026).
 *
 * Historical votes remain in the photo_votes table. Eligible-photo keys remain
 * in photo-vote-data.php. Weekly-winner records, if any, remain in
 * data/photo_winners.yaml on the build host. Nothing here is deleted.
 *
 * Vote for Photo of the Month at /photos/ (/api/photo-contest.php).
 */
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
http_response_code(410);
echo json_encode([
    'ok' => false,
    'error' => 'Picture of the Week voting has ended. Vote for Photo of the Month in the Photo Gallery at /photos/.',
], JSON_UNESCAPED_SLASHES);
