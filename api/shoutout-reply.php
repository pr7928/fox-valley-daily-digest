<?php
/**
 * Public thank-you replies from Paul on Community Board Shout-Outs
 * aimed at him (Paul Allyn) or at Fox Valley Daily Digest / the website.
 * No email is sent. Held posts never get a reply until they are published.
 */
declare(strict_types=1);

const NB_EDITOR_REPLY_BY = 'Paul, Fox Valley Daily Digest';

const NB_EDITOR_REPLY_TEMPLATES = [
    'Thanks so much%s — that made my day. I\'m glad the Digest is useful to you.',
    'I really appreciate the kind words%s. Thank you for being part of this community.',
    'Thank you%s for the Shout-Out. Notes like this keep me going, and I\'m grateful you stopped by.',
    'What a kind message%s. Thank you for reading, and for taking a moment to share this.',
    'Thanks%s for thinking of us. It means a lot to know the Digest is hitting home.',
];

/** @var list<string> */
const NB_SO_NAME_BLOCKLIST = [
    'a', 'the', 'my', 'our', 'your', 'anonymous', 'anon', 'neighbor', 'reader',
    'guest', 'test', 'testing', 'admin', 'user', 'someone', 'anybody', 'n/a', 'na',
];

function nb_so_norm(string $s): string {
    $s = strtr($s, [
        "\u{2018}" => "'", "\u{2019}" => "'", "\u{201C}" => '"', "\u{201D}" => '"',
        "\u{2013}" => '-', "\u{2014}" => '-', "\u{00A0}" => ' ',
    ]);
    $s = preg_replace('/\s+/u', ' ', $s) ?? $s;
    return mb_strtolower(trim($s), 'UTF-8');
}

function nb_so_is_test(string $s): bool {
    return (bool)preg_match('/^\s*(test:|\[test\])/i', $s);
}

function nb_so_other_person(string $title, string $message): bool {
    $norm = nb_so_norm($title . ' ' . $message);
    if (preg_match('/\b(coach|pastor|father|fr\.?|rev\.?|officer|teacher|principal|doctor|dr\.?|uncle|aunt|grandpa|grandma|classmate|teammate|captain)\s+paul\b/u', $norm)) {
        return true;
    }
    if (preg_match('/\bmy\s+(husband|wife|son|daughter|dad|mom|brother|sister|friend|boss|neighbor|grandson|granddaughter|uncle|aunt)\s+paul\b/u', $norm)) {
        return true;
    }
    if (preg_match('/\bneighbor\s+paul\b/u', $norm)) {
        return true;
    }
    // "Paul at the bakery" / "Paul at Jewel" — not Paul at the Digest or the site.
    if (preg_match('/\bpaul\s+at\s+(?!the\s+(fox\s+valley|digest|daily\s+digest|site|website|web\s*site)\b)/u', $norm)) {
        return true;
    }
    // "Paul Smith" in the honoree or message; ignore ordinary words like "thanks".
    $ok = ['allyn', 'rogers', 'the', 'our', 'your', 'a', 'an', 'and', 'or', 'at', 'in', 'on', 'of', 'for', 'from', 'who', 'that', 'this', 'with', 'about', 'as', 'is', 'editor', 'developer', 'webmaster'];
    foreach ([$title, $message] as $original) {
        if (preg_match_all("/\bPaul\s+([A-Za-z][A-Za-z'\\-]+)/u", $original, $ms, PREG_SET_ORDER)) {
            foreach ($ms as $m) {
                $next = strtolower($m[1]);
                if (!in_array($next, $ok, true)) {
                    return true;
                }
            }
        }
    }
    return false;
}

function nb_so_title_is_target(string $titleNorm): bool {
    $t = trim($titleNorm, " \t\n\r.,!?:;");
    $t = preg_replace('/^(the|our|your|this)\s+/u', '', $t) ?? $t;
    $t = trim($t, " \t\n\r.,!?:;");
    $exact = [
        'paul allyn', 'mr allyn', 'mr. allyn', 'paul rogers',
        'editor', 'developer', 'webmaster',
        "site's developer", "website's developer", 'site developer', 'website developer',
        'site', 'website', 'web site',
        'digest', 'daily digest', 'fox valley digest', 'fox valley daily digest',
        'foxvalleydailydigest', 'foxvalleydailydigest.com', 'fvdd',
        'paul, the editor', 'paul the editor', 'paul, the developer', 'paul the developer',
        'paul allyn, editor', 'paul allyn, the editor', 'paul, editor',
        'the site', 'the website', // after stripping a leading "the", these won't appear; kept for safety
    ];
    if (in_array($t, $exact, true)) {
        return true;
    }
    if (preg_match('/\bpaul\s+allyn\b/u', $titleNorm)) {
        return true;
    }
    if (preg_match('/\bmr\.?\s+allyn\b/u', $titleNorm)) {
        return true;
    }
    if (preg_match('/\bpaul\s+rogers\b/u', $titleNorm)) {
        return true;
    }
    if (preg_match('/\bfox\s+valley\s+(daily\s+)?digest\b/u', $titleNorm)) {
        return true;
    }
    if (preg_match('/\bfoxvalleydailydigest(\.com)?\b/u', $titleNorm)) {
        return true;
    }
    return false;
}

function nb_so_text_has_clear_target(string $norm): bool {
    if (preg_match('/\bpaul\s+allyn\b/u', $norm)) {
        return true;
    }
    if (preg_match('/\bmr\.?\s+allyn\b/u', $norm)) {
        return true;
    }
    if (preg_match('/\bpaul\s+rogers\b/u', $norm)) {
        return true;
    }
    if (preg_match('/\bfox\s+valley\s+(daily\s+)?digest\b/u', $norm)) {
        return true;
    }
    if (preg_match('/\bfoxvalleydailydigest(\.com)?\b/u', $norm)) {
        return true;
    }
    if (preg_match('/\b(this|the|your|our)\s+(daily\s+)?digest\b/u', $norm)) {
        return true;
    }
    // Allow a short adjective: "this wonderful website", "your local digest".
    if (preg_match('/\b(this|the|your|our)\s+(?:\w+\s+){0,2}website\b/u', $norm)) {
        return true;
    }
    if (preg_match('/\b(this|the|your|our)\s+(?:\w+\s+){0,2}web\s*site\b/u', $norm)) {
        return true;
    }
    if (preg_match('/\b(the|our|your)\s+editor\b/u', $norm)) {
        return true;
    }
    return false;
}

function nb_so_is_thanks(string $norm): bool {
    return (bool)preg_match(
        '/\b(thank(?:s| you)?|thankful|grateful|appreciate|appreciation|kind words|shout-?out|kudos|hat tip|made my day|so helpful|great (?:work|job|site|website|digest)|well done|wonderful|fantastic|terrific|love (?:this|the|your))\b/u',
        $norm
    );
}

function nb_so_title_is_bare_paul(string $titleNorm): bool {
    $t = trim($titleNorm, " \t\n\r.,!?:;");
    return $t === 'paul' || $t === 'paul!';
}

/**
 * Conservative detector: true only when the Shout-Out clearly thanks or praises
 * Paul Allyn, the editor/developer, or Fox Valley Daily Digest / the website.
 */
function nb_is_editor_shoutout(string $title, string $message): bool {
    if (nb_so_is_test($title) || nb_so_is_test($message)) {
        return false;
    }
    $titleNorm = nb_so_norm($title);
    $msgNorm = nb_so_norm($message);
    $blob = trim($titleNorm . ' ' . $msgNorm);

    if (nb_so_title_is_target($titleNorm)) {
        return !nb_so_other_person($title, $message);
    }

    // Honoree is just "Paul" — only if the message clearly points at the site or editor.
    if (nb_so_title_is_bare_paul($titleNorm)) {
        return nb_so_text_has_clear_target($msgNorm) && nb_so_is_thanks($msgNorm) && !nb_so_other_person($title, $message);
    }

    // Honoree is someone else or unclear: require a clear target and thanks in the text,
    // and that the title is not clearly a different person or business.
    if (nb_so_other_person($title, $message)) {
        return false;
    }
    if (nb_so_text_has_clear_target($blob) && nb_so_is_thanks($blob)) {
        // If the honoree field names a different person or business, skip.
        if ($titleNorm !== '' && !nb_so_title_is_target($titleNorm) && !nb_so_title_is_bare_paul($titleNorm)
            && !nb_so_text_has_clear_target($titleNorm)
            && preg_match('/\b(school|bakery|restaurant|church|coach|fire|police|library|park|parks|department|business|shop|store|salon)\b/u', $titleNorm)) {
            return false;
        }
        return true;
    }
    return false;
}

/** First name from a public "from" field, or empty if it is missing or unusable. */
function nb_so_first_name(string $fromName): string {
    $fromName = trim($fromName);
    if ($fromName === '') {
        return '';
    }
    if (str_contains($fromName, '@') || preg_match('/\d/', $fromName)) {
        return '';
    }
    if (!preg_match('/^[\p{L}][\p{L}\'\-]{1,29}/u', $fromName, $m)) {
        return '';
    }
    $first = $m[0];
    $lower = mb_strtolower($first, 'UTF-8');
    if (in_array($lower, NB_SO_NAME_BLOCKLIST, true)) {
        return '';
    }
    if ($first === mb_strtoupper($first, 'UTF-8')) {
        $first = mb_convert_case(mb_strtolower($first, 'UTF-8'), MB_CASE_TITLE, 'UTF-8');
    }
    return $first;
}

/**
 * @return array{text: string, by: string}
 */
function nb_editor_reply_text(string $fromName, int $id): array {
    $first = nb_so_first_name($fromName);
    $nameBit = $first !== '' ? (', ' . $first) : '';
    $templates = NB_EDITOR_REPLY_TEMPLATES;
    $n = count($templates);
    $idx = $n > 0 ? (($id % $n) + $n) % $n : 0;
    $text = sprintf($templates[$idx], $nameBit);
    return ['text' => $text, 'by' => NB_EDITOR_REPLY_BY];
}

/**
 * Decode a stored editor_reply value into public fields, or null.
 * @return array{text: string, by: string}|null
 */
function nb_editor_reply_public(?string $stored): ?array {
    if ($stored === null || trim($stored) === '') {
        return null;
    }
    $text = '';
    $decoded = json_decode($stored, true);
    if (is_array($decoded)) {
        $text = trim(strip_tags((string)($decoded['text'] ?? '')));
    } else {
        $text = trim(strip_tags($stored));
    }
    if ($text === '') {
        return null;
    }
    if (function_exists('mb_substr')) {
        $text = mb_substr($text, 0, 400, 'UTF-8');
    } else {
        $text = substr($text, 0, 400);
    }
    return ['text' => $text, 'by' => NB_EDITOR_REPLY_BY];
}

function nb_so_self_test(): int {
    $match = [
        ['Paul Allyn', 'Thanks for all you do for our towns.'],
        ['paul allyn', 'We love reading the daily updates.'],
        ['Mr. Allyn', 'Thank you for the Community Board.'],
        ['Mr Allyn', 'Grateful for this local news.'],
        ['Paul Rogers', 'Thank you for building this for us.'],
        ['the editor', 'Just wanted to say thanks.'],
        ['our editor', 'Appreciate your work.'],
        ['the developer', 'Great job on the new pages.'],
        ['Fox Valley Daily Digest', 'We read it every morning. Thank you!'],
        ['the Fox Valley Daily Digest', 'Love this.'],
        ['the Digest', 'Thanks for keeping us informed.'],
        ['this website', 'So helpful. Thank you.'],
        ['the website', 'Thanks for a wonderful local site.'],
        ['this site', 'Thank you for covering our events.'],
        ['the site', 'Appreciate the coverage.'],
        ['your website', 'Kudos on a job well done.'],
        ['foxvalleydailydigest.com', 'Thanks for the news.'],
        ['Paul, the editor', 'Thank you.'],
        ['Paul Allyn at Fox Valley Daily Digest', 'You made my day.'],
        ['A kind note', 'Thank you Paul Allyn for building this website.'],
        ['Paul', 'Thanks for this wonderful website.'],
        ['Everyone', 'I love the Fox Valley Daily Digest. Thank you for all you do.'],
    ];
    $skip = [
        ['Paul', 'Thanks for always helping at the grocery store.'],
        ['Paul at the bakery', 'Best cinnamon rolls in town. Thank you!'],
        ['Coach Paul', 'Thanks for a great season.'],
        ['my neighbor Paul', 'He shoveled our driveway. Thank you!'],
        ['Paul Smith', 'Thanks for fixing our fence.'],
        ['Pastor Paul', 'Wonderful sermon this week.'],
        ['Mrs. Alvarez at Fabyan School', 'Thank you for teaching our kids.'],
        ['the Batavia Fire Department', 'Thank you for your service.'],
        ['Downtown Batavia', 'The lights look wonderful this year.'],
        ['Parks Department', 'The new playground on this site is wonderful, thank you.'],
        ['A walk downtown', 'Saw Paul at the farmers market today, what a nice guy.'],
        ['Paul', 'You\'re the best.'],
        ['TEST: Paul Allyn', 'Thanks for the website.'],
        ['[test] the website', 'Thank you.'],
        ['Jewel-Osco', 'Thanks to the staff.'],
        ['', 'Thanks to Paul at the bakery for the cookies.'],
    ];
    $failed = 0;
    foreach ($match as [$t, $m]) {
        if (!nb_is_editor_shoutout($t, $m)) {
            fwrite(STDERR, "EXPECTED MATCH: title=" . json_encode($t) . " msg=" . json_encode($m) . "\n");
            $failed++;
        }
    }
    foreach ($skip as [$t, $m]) {
        if (nb_is_editor_shoutout($t, $m)) {
            fwrite(STDERR, "EXPECTED SKIP: title=" . json_encode($t) . " msg=" . json_encode($m) . "\n");
            $failed++;
        }
    }
    $r = nb_editor_reply_text('Sarah Jane', 1);
    if (!str_contains($r['text'], 'Sarah') || !str_ends_with($r['by'], 'Fox Valley Daily Digest')) {
        fwrite(STDERR, "TEMPLATE NAME FAIL: " . json_encode($r) . "\n");
        $failed++;
    }
    if (str_contains(strtolower($r['text'] . $r['by']), 'simple') || str_contains(strtolower($r['text'] . $r['by']), 'basic')
        || str_contains(strtolower($r['text'] . $r['by']), 'tri-cities')) {
        fwrite(STDERR, "FORBIDDEN WORD IN REPLY\n");
        $failed++;
    }
    $r2 = nb_editor_reply_text('Anonymous', 2);
    if (str_contains($r2['text'], 'Anonymous')) {
        fwrite(STDERR, "BLOCKLIST NAME USED\n");
        $failed++;
    }
    $r3 = nb_editor_reply_text('', 0);
    $r4 = nb_editor_reply_text('', 1);
    if ($r3['text'] === $r4['text']) {
        fwrite(STDERR, "TEMPLATES DID NOT VARY BY ID\n");
        $failed++;
    }
    foreach (NB_EDITOR_REPLY_TEMPLATES as $i => $tpl) {
        $out = nb_editor_reply_text('Mia', 5 + $i); // 5 % 5 == 0, then 1,2,3,4
        // just ensure a name bit can be applied and signature is stable
        if ($out['by'] !== NB_EDITOR_REPLY_BY || str_contains(strtolower($out['text']), 'simple')) {
            fwrite(STDERR, "TEMPLATE $i FAIL\n");
            $failed++;
        }
    }
    $pub = nb_editor_reply_public(json_encode(['text' => 'Thanks, Mia.', 'by' => 'spoofed'], JSON_UNESCAPED_UNICODE));
    if (!$pub || $pub['by'] !== NB_EDITOR_REPLY_BY || $pub['text'] !== 'Thanks, Mia.') {
        fwrite(STDERR, "PUBLIC DECODE FAIL\n");
        $failed++;
    }
    if ($failed === 0) {
        fwrite(STDOUT, "shoutout-reply self-test: ok (" . count($match) . " match, " . count($skip) . " skip)\n");
    } else {
        fwrite(STDERR, "shoutout-reply self-test: $failed failed\n");
    }
    return $failed === 0 ? 0 : 1;
}

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === realpath(__FILE__)) {
    exit(nb_so_self_test());
}
