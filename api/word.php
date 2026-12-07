<?php
/**
 * Fox Valley Word of the Day (/games/word/).
 * GET  → {ok, date, n, label, next_at}  (never the answer)
 * POST → {ok, valid, tiles, win, done} and, once the game is over, answer + blurb + url.
 * Answers live in word-data.php (encoded) and are not printed in the page source.
 */
declare(strict_types=1);
define('FVDD_WORD', true);
require __DIR__ . '/poll-lib.php';
require __DIR__ . '/word-lib.php';

if (!poll_origin_ok()) {
    poll_json(['ok' => false, 'error' => 'Bad origin.'], 403);
}

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$bank = require __DIR__ . '/word-data.php';
$guesses = require __DIR__ . '/word-guesses.php';
if (!is_array($bank) || empty($bank['words']) || !is_array($guesses)) {
    poll_json(['ok' => false, 'error' => 'The daily word isn’t available.'], 503);
}

$today = fvdd_word_today();
if ($method === 'GET') {
    $p = fvdd_word_for_date($bank, $today);
    if ($p === null) {
        poll_json(['ok' => false, 'error' => 'The daily word isn’t available.'], 503);
    }
    poll_json([
        'ok' => true,
        'date' => $today,
        'n' => $p['n'],
        'label' => $p['label'],
        'next_at' => fvdd_word_next_at($today),
    ]);
}

if ($method !== 'POST') {
    poll_json(['ok' => false, 'error' => 'Use GET or POST.'], 405);
}

$raw = (string)file_get_contents('php://input');
$in = json_decode($raw, true);
if (!is_array($in)) {
    $in = $_POST;
}
$day = (string)($in['date'] ?? '');
if ($day !== $today) {
    poll_json(['ok' => false, 'error' => 'That day’s word isn’t available.'], 404);
}
$p = fvdd_word_for_date($bank, $today);
if ($p === null) {
    poll_json(['ok' => false, 'error' => 'The daily word isn’t available.'], 503);
}
$guess = strtoupper(preg_replace('/[^A-Za-z]/', '', (string)($in['guess'] ?? '')));
if (strlen($guess) !== 5) {
    poll_json(['ok' => false, 'valid' => false, 'error' => 'Not enough letters.']);
}
if (!fvdd_word_is_guess($guesses, $guess)) {
    poll_json(['ok' => true, 'valid' => false, 'error' => 'Not in the word list.']);
}
$tiles = fvdd_word_score($guess, $p['word']);
$win = ($guess === $p['word']);
$done = $win; // client tracks guess count; reveal only on a hit here, or if they send guesses=6
$prior = $in['guesses'] ?? null;
$guessCount = is_array($prior) ? count($prior) + 1 : 0;
if (!$win && $guessCount >= 6) {
    $done = true;
}
$out = [
    'ok' => true,
    'valid' => true,
    'tiles' => $tiles,
    'win' => $win,
    'done' => $done || $win,
];
// Reveal the answer only after a win. A loss reveal is sent when the client
// reports this was the sixth guess (guesses = the five prior words).
if ($win || $done) {
    $out['answer'] = $p['word'];
    $out['title'] = $p['title'];
    $out['blurb'] = $p['blurb'];
    $out['url'] = $p['url'];
}
poll_json($out);
