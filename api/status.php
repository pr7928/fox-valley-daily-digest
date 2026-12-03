<?php
declare(strict_types=1);
require __DIR__ . '/poll-lib.php';

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    poll_json(['ok' => false, 'error' => 'GET required'], 405);
}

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
if ($requested === 'internal-test' && $current === null) {
    // Hidden smoke-test poll: only exists when the server config sets allow_test; never in the queue or on a page.
    $test = poll_by_id($requested);
    if ($test) {
        $current = $test;
        $current['_status'] = poll_window_status($test);
    }
}
if ($requested !== '' && $current === null) {
    poll_json(['ok' => false, 'error' => 'Unknown poll'], 404);
}

function public_poll(?array $poll, bool $includeResults): array {
    if (!$poll) {
        return [];
    }
    $options = [];
    foreach (($poll['options'] ?? []) as $o) {
        $options[] = ['id' => $o['id'] ?? '', 'label' => $o['label'] ?? '', 'logo' => $o['logo'] ?? ''];
    }
    $out = [
        'id' => $poll['id'],
        'question' => $poll['question'] ?? '',
        'city' => $poll['city'] ?? '',
        'opens' => $poll['opens'] ?? '',
        'closes' => $poll['closes'] ?? '',
        'status' => $poll['_status'] ?? poll_window_status($poll),
        'options' => $options,
        'note' => $poll['note'] ?? '',
    ];
    $cookie = $_COOKIE[poll_cookie_name($poll['id'])] ?? '';
    if ($cookie !== '') {
        $out['your_choice'] = $cookie;
    }
    // Live tallies while the poll is open (Paul, Dec. 3, 2026): total, each choice's percent, Top 3.
    // Never voter data. Teaser polls have no results; the cache keeps this to one query a minute.
    if ($includeResults && $out['status'] === 'open') {
        $live = poll_live_results($poll);
        if ($live !== null) {
            $out['results'] = $live;
        }
    }
    return $out;
}

$payload = [
    'ok' => true,
    'poll' => public_poll($current, true),
];
poll_json($payload);
