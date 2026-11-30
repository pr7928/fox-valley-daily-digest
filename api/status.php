<?php
declare(strict_types=1);
require __DIR__ . '/poll-lib.php';

header('Cache-Control: no-store');

$polls = poll_queue();
$requested = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($_GET['poll'] ?? '')) ?? '';
$current = null;
$previous = null;
foreach ($polls as $poll) {
    $st = poll_window_status($poll);
    if ($requested !== '' && $poll['id'] === $requested) {
        $current = $poll;
        $current['_status'] = $st;
        continue;
    }
    if ($requested === '') {
        if ($st === 'open') {
            $current = $poll;
            $current['_status'] = 'open';
            break;
        }
        if ($current === null && $st === 'teaser') {
            $current = $poll;
            $current['_status'] = 'teaser';
            // keep looking for an open one
        }
        if ($st === 'closed') {
            $previous = $poll;
        }
    }
}
if ($requested !== '' && $current === null) {
    poll_json(['ok' => false, 'error' => 'Unknown poll'], 404);
}

function public_poll(?array $poll, bool $includeResults): array {
    if (!$poll) {
        return [];
    }
    $out = [
        'id' => $poll['id'],
        'question' => $poll['question'] ?? '',
        'city' => $poll['city'] ?? '',
        'opens' => $poll['opens'] ?? '',
        'closes' => $poll['closes'] ?? '',
        'status' => $poll['_status'] ?? poll_window_status($poll),
        'options' => $poll['options'] ?? [],
        'note' => $poll['note'] ?? '',
    ];
    $cookie = $_COOKIE[poll_cookie_name($poll['id'])] ?? '';
    if ($cookie !== '') {
        $out['your_choice'] = $cookie;
    }
    if ($includeResults && $out['status'] === 'closed') {
        try {
            $counts = poll_counts(poll_db(), $poll['id'], $poll);
            $out['results'] = $counts;
        } catch (Throwable $e) {
            // Results snapshots are served from the static page; live counts are optional.
        }
    }
    return $out;
}

// Public status never includes live percentages while a poll is open.
$payload = [
    'ok' => true,
    'poll' => public_poll($current, false),
];
// Only confirm the voter's own choice; no tallies until the poll is closed
// and official results have been published on the static pages.
poll_json($payload);
