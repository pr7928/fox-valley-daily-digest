<?php
/**
 * Helpers for Fox Valley Word of the Day. Safe to include from CLI tests.
 */
declare(strict_types=1);

function fvdd_word_today(?DateTimeInterface $now = null): string {
    $tz = new DateTimeZone('America/Chicago');
    $d = $now ? DateTimeImmutable::createFromInterface($now)->setTimezone($tz)
              : new DateTimeImmutable('now', $tz);
    return $d->format('Y-m-d');
}

function fvdd_word_label(string $iso): string {
    $d = DateTimeImmutable::createFromFormat('Y-m-d', $iso, new DateTimeZone('America/Chicago'));
    if (!$d) {
        return $iso;
    }
    return $d->format('l, F j, Y');
}

function fvdd_word_next_at(string $iso): string {
    $tz = new DateTimeZone('America/Chicago');
    $d = DateTimeImmutable::createFromFormat('Y-m-d', $iso, $tz);
    if (!$d) {
        $d = new DateTimeImmutable('today', $tz);
    }
    return $d->modify('+1 day')->setTime(0, 0, 0)->format('c');
}

function fvdd_word_decode(string $blob, string $key): string {
    $raw = base64_decode($blob, true);
    if ($raw === false || $key === '') {
        return '';
    }
    $out = '';
    $klen = strlen($key);
    $rlen = strlen($raw);
    for ($i = 0; $i < $rlen; $i++) {
        $out .= chr(ord($raw[$i]) ^ ord($key[$i % $klen]));
    }
    return $out;
}

/**
 * @return array{n:int,label:string,word:string,title:string,blurb:string,url:string}|null
 */
function fvdd_word_for_date(array $bank, string $iso): ?array {
    $start = (string)($bank['start'] ?? '');
    $words = $bank['words'] ?? [];
    $key = (string)($bank['key'] ?? '');
    if ($start === '' || !is_array($words) || $words === []) {
        return null;
    }
    $a = DateTimeImmutable::createFromFormat('Y-m-d', $start);
    $b = DateTimeImmutable::createFromFormat('Y-m-d', $iso);
    if (!$a || !$b) {
        return null;
    }
    $idx = (int)$a->diff($b)->format('%r%a');
    if ($idx < 0) {
        return null;
    }
    $n = $idx + 1;
    $entry = $words[$idx % count($words)];
    if (!is_string($entry)) {
        return null;
    }
    $plain = fvdd_word_decode($entry, $key);
    $parts = explode("\n", $plain, 4);
    if (count($parts) < 4) {
        return null;
    }
    return [
        'n' => $n,
        'label' => fvdd_word_label($iso),
        'word' => strtoupper($parts[0]),
        'title' => $parts[1],
        'blurb' => $parts[2],
        'url' => $parts[3],
    ];
}

/** Standard Wordle scoring with duplicate-letter handling. */
function fvdd_word_score(string $guess, string $answer): array {
    $guess = strtoupper($guess);
    $answer = strtoupper($answer);
    $tiles = array_fill(0, 5, 'absent');
    $left = str_split($answer);
    for ($i = 0; $i < 5; $i++) {
        if (($guess[$i] ?? '') === ($answer[$i] ?? '')) {
            $tiles[$i] = 'correct';
            $left[$i] = '';
        }
    }
    for ($i = 0; $i < 5; $i++) {
        if ($tiles[$i] === 'correct') {
            continue;
        }
        $ch = $guess[$i] ?? '';
        $pos = array_search($ch, $left, true);
        if ($pos !== false) {
            $tiles[$i] = 'present';
            $left[$pos] = '';
        }
    }
    return $tiles;
}

function fvdd_word_is_guess(array $packed, string $word): bool {
    $word = strtolower($word);
    if (!preg_match('/^[a-z]{5}$/', $word)) {
        return false;
    }
    $blob = strtolower((string)($packed['blob'] ?? ''));
    if ($blob === '') {
        return in_array($word, $packed['extra'] ?? [], true);
    }
    $len = strlen($blob);
    for ($i = 0; $i < $len; $i += 5) {
        if (substr($blob, $i, 5) === $word) {
            return true;
        }
    }
    return false;
}
