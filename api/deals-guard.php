<?php
/**
 * Local Deals family-friendly text guard.
 * Pure functions, no database. Used when a deal is submitted (auto-post or decline)
 * and by the daily backstop through api/deals-admin.php (action guard_scan).
 *
 * deals_guard_text(array $fields): list of ['field' => name, 'category' => vulgar|sexual|hate|political|unsafe]
 * An empty list means the text is clean. The matched word is never returned or stored.
 */
declare(strict_types=1);

/** Whole-word phrases removed before scanning (real local names and harmless phrases). */
const DEALS_GUARD_EXEMPT = [
    "dick's sporting goods", 'dicks sporting goods', 'naked cake', 'naked cakes', 'naked juice',
    'scunthorpe', 'spic and span', 'cockatiel', 'cockatoo', 'peacock', 'hancock', 'shiitake',
];

/** Matched anywhere inside a word. [category => words]. */
const DEALS_GUARD_ANY = [
    'vulgar' => [
        'fuck', 'fuk', 'fuq', 'fck', 'phuck', 'motherfuck', 'mutherfuck', 'shit', 'bullshit', 'horseshit',
        'bitch', 'cunt', 'cocksuck', 'asshole', 'arsehole', 'dumbass', 'smartass', 'badass', 'kickass',
        'jackass', 'dickhead', 'shithead', 'bastard', 'slut', 'whore', 'twat', 'wanker', 'bollock',
        'douchebag', 'jerkoff', 'jackoff', 'goddamn', 'dammit',
    ],
    'sexual' => [
        'porn', 'masturbat', 'blowjob', 'handjob', 'dildo', 'jizz', 'cumshot', 'hentai', 'onlyfans', 'bdsm',
        'erotic', 'nudity', 'nudes', 'sexting', 'sexual', 'sexy', 'milf', 'horny', 'fetish',
        'prostitut', 'striptease', 'molest',
    ],
    'hate' => [
        'nigger', 'nigga', 'faggot', 'tranny', 'wetback', 'towelhead', 'beaner',
        'libtard',
    ],
    'unsafe' => [
        'cocaine', 'methamphetamine', 'marijuana', 'cannabis', 'dispensary',
        'viagra', 'cialis', 'sportsbook',
    ],
    'political' => [
        'democrat', 'republican', 'reelect', 'impeach', 'prolife', 'prochoice', 'abortion',
        'gopcandidate', 'politic', 'partisan', 'lobbyist', 'congressman', 'congresswoman',
        'congressional', 'senator', 'biden', 'obama', 'pritzker', 'desantis', 'pelosi',
       
       
       
    ],
];

/** Matched only as whole words (optional plural). Phrases may contain spaces or hyphens. */
const DEALS_GUARD_WORD = [
    'vulgar' => [
        'ass', 'arse', 'damn', 'crap', 'crappy', 'piss', 'pissed', 'dick', 'cock', 'prick', 'pussy', 'wtf', 'stfu',
        'sht', 'btch', 'cnt', 'shitty', 'screw you', 'suck it', 'what the hell', 'go to hell', 'hell yeah',
        'hella', 'hellish',
    ],
    'sexual' => [
        'sex', 'sexes', 'orgy', 'nude', 'naked', 'topless', 'nsfw', 'xxx', 'porno', 'cum', 'anal', 'penis', 'vagina',
        'boob', 'boobs', 'tits', 'titties', 'nipple', 'nipples', 'escort service', 'escorts', 'strip club',
        'adult entertainment', 'adult video', 'lap dance', 'rape', 'raped', 'kinky', 'slutty', 'sexxy',
    ],
    'hate' => [
        'fag', 'fags', 'biatch', 'pron', 'white power', 'white supremacist', 'heil hitler', 'neo nazi', 'spics', 'retard', 'retarded', 'chink', 'spic', 'kike', 'gook', 'coon', 'dyke', 'nazi', 'nazis',
        'kkk', 'kys', 'paki',
    ],
    'unsafe' => [
        'meth', 'crystal meth', 'heroin', 'kill yourself', 'crypto invest', 'seo backlink', 'guest post', 'casino', 'kill yourself',
    ],
    'political' => [
        'gop', 'trump', 'make america great', 'gun control', 'gun rights', 'second amendment', 'open borders', 'build the wall', 'border wall', 'illegal alien', 'illegal aliens', 'left wing', 'right wing', 'alt right', 'super pac', 'kamala harris', 'black lives matter', 'blue lives matter', 'all lives matter', 'rapist', 'antifa', 'rnc', 'dnc', 'election', 'elections', 'elect', 'electoral', 'ballot', 'ballots', 'referendum',
        'candidate', 'candidates', 'nominee', 'incumbent', 'voter', 'voters', 'vote yes', 'vote no',
        'vote against', 'vote republican', 'vote democrat', 'get out the vote', 'polling place',
        'straight ticket', 'campaign for', 'campaign sign', 'campaign signs', 'campaign rally',
        'campaign donation', 'campaign contribution', 'campaign fund', 'political campaign',
        'election campaign', 'presidential campaign', 'run for office', 'running for office',
        'for mayor', 'for senate', 'for senator', 'for congress', 'for governor', 'for alderman',
        'for alderwoman', 'for sheriff', 'for judge', 'for trustee', 'for county board', 'for school board',
        'for city council', 'for state representative', 'for state senate', 'for park board', 'for state rep', 'city council race', 'school board race',
        'liberals', 'conservatives', 'leftist', 'leftists', 'far left', 'far right', 'socialist', 'socialists',
        'socialism', 'communist', 'communists', 'communism', 'marxist', 'marxists', 'fascist', 'fascists',
        'maga', 'blm', 'tea party', 'green party', 'libertarian party', 'defund', 'pro life', 'pro choice',
        'gun rights', 'bernie sanders', 'paid for by', 'committee to elect',
    ],
];

/** Squashed (letters only, spaces removed) stems that catch "f u ck" style spacing. */
const DEALS_GUARD_SQUASHED = [
    'vulgar' => ['fuck', 'motherfuck', 'cocksuck'],
    'hate' => ['nigger', 'faggot'],
];

function deals_guard_ascii(string $s): string {
    $s = html_entity_decode(rawurldecode($s), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $s = preg_replace('/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}\x{FEFF}\x{00AD}\x{034F}]/u', '', $s) ?? $s;
    $s = mb_strtolower($s, 'UTF-8');
    // Look-alike letters from other scripts.
    $s = strtr($s, [
        'а' => 'a', 'е' => 'e', 'о' => 'o', 'р' => 'p', 'с' => 'c', 'х' => 'x', 'у' => 'y', 'і' => 'i', 'ѕ' => 's',
        'ј' => 'j', 'ԁ' => 'd', 'һ' => 'h', 'к' => 'k', 'м' => 'm', 'н' => 'h', 'т' => 't', 'в' => 'b',
        'α' => 'a', 'ε' => 'e', 'ο' => 'o', 'ι' => 'i', 'κ' => 'k', 'ν' => 'v', 'ρ' => 'p', 'τ' => 't', 'υ' => 'u',
        'ı' => 'i', 'ø' => 'o', 'ß' => 'ss', 'æ' => 'ae', 'œ' => 'oe', 'ð' => 'd', 'þ' => 'th', 'ł' => 'l',
    ]);
    if (class_exists('Normalizer')) {
        $n = Normalizer::normalize($s, Normalizer::FORM_KD);
        if (is_string($n)) {
            $s = $n;
        }
    }
    $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
    if (is_string($t) && $t !== '') {
        $s = $t;
    }
    $s = preg_replace('/[^\x20-\x7e\s]/', ' ', $s) ?? $s;
    return $s;
}

/** Join runs of three or more single-letter tokens ("f u c k", "s.h.i.t" after splitting). */
function deals_guard_join_singles(string $s): string {
    $tokens = preg_split('/\s+/', trim($s)) ?: [];
    $out = [];
    $run = [];
    $flush = static function () use (&$out, &$run): void {
        if (count($run) >= 3) {
            $out[] = implode('', $run);
        } else {
            foreach ($run as $r) {
                $out[] = $r;
            }
        }
        $run = [];
    };
    foreach ($tokens as $t) {
        if (preg_match('/^[a-z?]$/', $t)) {
            $run[] = $t;
            continue;
        }
        $flush();
        $out[] = $t;
    }
    $flush();
    return implode(' ', $out);
}

/** Two views: symbols as spaces (V1), and leetspeak decoded inside words (V2). */
function deals_guard_views(string $raw): array {
    $s = deals_guard_ascii($raw);
    foreach (DEALS_GUARD_EXEMPT as $e) {
        $s = str_replace($e, ' ', $s);
    }
    $v1 = preg_replace('/[^a-z0-9]+/', ' ', $s) ?? $s;
    $tokens = preg_split('/\s+/', trim($s)) ?: [];
    $map = ['0' => 'o', '1' => 'i', '3' => 'e', '4' => 'a', '5' => 's', '7' => 't', '@' => 'a', '$' => 's',
        '!' => 'i', '|' => 'i', '+' => 't', '(' => 'c', '*' => '?', '#' => '?', '%' => '?', '8' => 'b', '9' => 'g'];
    $out = [];
    foreach ($tokens as $t) {
        if ($t === '') {
            continue;
        }
        if (preg_match('/[a-z]/', $t)) {
            $t = strtr($t, $map);
            // Punctuation that is not a decoded symbol splits the word.
            $t = preg_replace('/[^a-z?]+/', ' ', $t) ?? $t;
        } else {
            $t = preg_replace('/[^a-z0-9]+/', ' ', $t) ?? $t;
        }
        $out[] = $t;
    }
    $v2 = implode(' ', $out);
    return [deals_guard_join_singles(trim($v1)), deals_guard_join_singles(trim($v2)), $v2];
}

function deals_guard_pattern(string $w, bool $wordBound): string {
    $cls = ['a' => '[a?]', 'e' => '[e?]', 'i' => '[i?]', 'o' => '[o?]', 'u' => '[uv?]', 'c' => '[ck]', 'k' => '[kqc]', 's' => '[sz]'];
    $chars = str_split($w);
    $n = count($chars);
    $body = '';
    $prevLetter = false;
    $i = 0;
    while ($i < $n) {
        $ch = $chars[$i];
        if (!preg_match('/[a-z]/', $ch)) {
            $body .= '[^a-z0-9?]{0,3}';
            $prevLetter = false;
            $i++;
            continue;
        }
        $j = $i;
        while ($j < $n && $chars[$j] === $ch) {
            $j++;
        }
        $count = $j - $i;
        $atom = ($cls[$ch] ?? $ch) . ($count >= 2 ? '{' . $count . ',}' : '+');
        // Punctuation may sit between letters of one word: f.u.c.k, f-u-c-k, f_u_c_k.
        $body .= ($prevLetter ? '[^a-z0-9?\\s]{0,2}' : '') . $atom;
        $prevLetter = true;
        $i = $j;
    }
    if ($wordBound) {
        return '/(?<![a-z?])' . $body . '(?:s|es)?(?![a-z])/';
    }
    return '/' . $body . '/';
}

function deals_guard_compiled(): array {
    static $c = null;
    if ($c !== null) {
        return $c;
    }
    $c = ['any' => [], 'word' => [], 'squash' => []];
    foreach (DEALS_GUARD_ANY as $cat => $words) {
        foreach ($words as $w) {
            $c['any'][] = [$cat, deals_guard_pattern(strtolower($w), false)];
        }
    }
    foreach (DEALS_GUARD_WORD as $cat => $words) {
        foreach ($words as $w) {
            $c['word'][] = [$cat, deals_guard_pattern(strtolower($w), true)];
        }
    }
    foreach (DEALS_GUARD_SQUASHED as $cat => $words) {
        foreach ($words as $w) {
            $c['squash'][] = [$cat, '/' . preg_quote($w, '/') . '/'];
        }
    }
    return $c;
}

/** Category of the first problem found in one piece of text, or null if clean. */
function deals_guard_one(string $text): ?string {
    if (trim($text) === '') {
        return null;
    }
    [$v1, $v2, $v2raw] = deals_guard_views($text);
    $c = deals_guard_compiled();
    foreach ([$v1, $v2] as $view) {
        foreach ($c['any'] as [$cat, $re]) {
            if (preg_match($re, $view)) {
                return $cat;
            }
        }
        foreach ($c['word'] as [$cat, $re]) {
            if (preg_match($re, $view)) {
                return $cat;
            }
        }
    }
    $squashed = preg_replace('/[^a-z]+/', '', $v2raw) ?? '';
    foreach ($c['squash'] as [$cat, $re]) {
        if (preg_match($re, $squashed)) {
            return $cat;
        }
    }
    return null;
}

/** @param array<string,string> $fields field name => text */
function deals_guard_text(array $fields): array {
    $found = [];
    foreach ($fields as $name => $text) {
        $cat = deals_guard_one((string)$text);
        if ($cat !== null) {
            $found[] = ['field' => (string)$name, 'category' => $cat];
        }
    }
    return $found;
}

/** Short audit note for the deals.flag column, e.g. "auto-declined: vulgar (offer_headline)". */
function deals_guard_note(array $found, string $prefix = 'auto-declined'): string {
    $bits = [];
    foreach ($found as $f) {
        $bits[] = $f['category'] . ' (' . $f['field'] . ')';
    }
    return mb_substr($prefix . ': ' . implode(', ', $bits), 0, 250);
}

/** Visible text of an SVG logo (text nodes, title, desc) for the guard. */
function deals_guard_svg_text(string $svg): string {
    return html_entity_decode(strip_tags(preg_replace('/<style\b[\s\S]*?<\/style>/i', ' ', $svg) ?? $svg), ENT_QUOTES, 'UTF-8');
}
