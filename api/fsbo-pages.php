<?php
/**
 * Server-rendered For Sale By Owner pages: the listing detail page and the seller's private manage page.
 * Each lives in a small index.php that calls fsbo_page_listing() / fsbo_page_manage().
 * The site header and footer come from a static shell.html next to it (rebuilt every morning with the rest of
 * the site), so nav changes reach these pages too. Sends no email.
 */
declare(strict_types=1);
require_once __DIR__ . '/fsbo-lib.php';

const FSBO_DISCLAIMER = 'Fox Valley Daily Digest is not a real estate broker or agent and does not verify listings, prices, or availability. Homes are listed by their owners. Buyers should do their own due diligence, such as inspections, title and records checks, and advice from qualified professionals.';

function fsbo_equal_housing_html(string $prefix): string {
    return '<p class="fsbo-eho"><img src="' . $prefix . 'images/equal-housing.svg" width="46" height="46" alt="Equal Housing Opportunity logo">'
        . '<span><strong>Equal Housing Opportunity.</strong> All listings are subject to the federal Fair Housing Act, which makes it illegal to advertise any preference or discrimination based on race, color, religion, sex, disability, familial status, or national origin.</span></p>';
}

function fsbo_shell(string $dir): string {
    $p = $dir . '/shell.html';
    $s = is_file($p) ? (string)file_get_contents($p) : '';
    if ($s === '') {
        $s = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><!--FSBO:HEAD--><link rel="stylesheet" href="../../../css/styles.css"></head><body><main id="main"><!--FSBO:MAIN--></main></body></html>';
    }
    return $s;
}

function fsbo_send_page(string $dir, string $title, string $desc, string $robots, string $main, string $canonical = '', string $extraHead = ''): void {
    $s = fsbo_shell($dir);
    $head = '<meta name="robots" content="' . fsbo_h($robots) . '">';
    $head .= '<meta name="referrer" content="no-referrer">';
    if ($desc !== '') {
        $head .= '<meta name="description" content="' . fsbo_h($desc) . '">';
    }
    if ($canonical !== '') {
        $head .= '<link rel="canonical" href="' . fsbo_h($canonical) . '">';
    }
    $head .= $extraHead;
    $s = preg_replace('~<meta name="robots"[^>]*data-fsbo-robots>~', '', $s) ?? $s;
    $s = preg_replace('~<title>.*?</title>~s', '<title>' . fsbo_h($title) . ' · Fox Valley Daily Digest</title>', $s, 1) ?? $s;
    $s = str_replace('<!--FSBO:HEAD-->', $head, $s);
    $s = str_replace('<!--FSBO:MAIN-->', $main, $s);
    http_response_code(200);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: ' . $robots);
    if ($robots !== 'index,follow') {
        header('Referrer-Policy: no-referrer');
    }
    echo $s;
    exit;
}

function fsbo_gone_page(string $dir, string $headline, string $message, int $code = 200): void {
    $main = '<section class="section section--cream section--first"><div class="wrap fsbo-wrap">'
        . '<p class="section__kicker">For Sale By Owner</p><h1 class="today-title">' . fsbo_h($headline) . '</h1>'
        . '<p class="submit-lead">' . fsbo_h($message) . '</p>'
        . '<p><a class="btn btn--gold" href="../">See Homes For Sale By Owner</a> <a class="btn" href="../../">Real Estate</a></p>'
        . '</div></section>';
    if ($code !== 200) {
        http_response_code($code);
    }
    $s = fsbo_shell($dir);
    $s = preg_replace('~<title>.*?</title>~s', '<title>' . fsbo_h($headline) . ' · Fox Valley Daily Digest</title>', $s, 1) ?? $s;
    $s = preg_replace('~<meta name="robots"[^>]*data-fsbo-robots>~', '', $s) ?? $s;
    $s = str_replace('<!--FSBO:HEAD-->', '<meta name="robots" content="noindex">', $s);
    $s = str_replace('<!--FSBO:MAIN-->', $main, $s);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    http_response_code($code);
    echo $s;
    exit;
}

function fsbo_fact(string $label, string $value): string {
    return $value === '' ? '' : '<div class="fsbo-fact"><dt>' . fsbo_h($label) . '</dt><dd>' . fsbo_h($value) . '</dd></div>';
}

function fsbo_num_text($v): string {
    if ($v === null || $v === '') {
        return '';
    }
    $f = (float)$v;
    return fmod($f, 1.0) === 0.0 ? (string)(int)$f : rtrim(rtrim(number_format($f, 1, '.', ''), '0'), '.');
}

function fsbo_page_listing(): void {
    if (trim((string)($_GET['ref'] ?? '')) === '') {
        header('Location: ../', true, 302);
        exit;
    }
    $dir = __DIR__ . '/../real-estate/for-sale-by-owner/listing';
    try {
        $pdo = fsbo_db();
        $l = fsbo_listing_by_ref($pdo, strtolower(trim((string)($_GET['ref'] ?? ''))));
    } catch (Throwable $e) {
        fsbo_gone_page($dir, 'Listing Unavailable', 'This listing is temporarily unavailable. Please try again shortly.', 503);
    }
    if (!$l || in_array($l['status'], ['draft', 'rejected', 'removed'], true)) {
        fsbo_gone_page($dir, 'Listing Not Found', 'We couldn’t find that listing. It may have been removed.', 404);
    }
    if ($l['status'] === 'sold') {
        fsbo_gone_page($dir, 'This Home Has Been Marked Sold', 'The owner marked this home as sold. Browse other homes for sale by owner.');
    }
    if (!fsbo_is_live($l)) {
        if ($l['status'] === 'published') {
            fsbo_gone_page($dir, 'This Listing Has Expired', 'This listing ran its 90 days. Browse other homes for sale by owner.');
        }
        fsbo_gone_page($dir, 'Listing Not Available', 'This listing is not available right now.', 404);
    }
    $photos = fsbo_media_rows($pdo, (int)$l['id'], 'photo', true);
    $videos = fsbo_media_rows($pdo, (int)$l['id'], 'video', true);
    if (!$photos) {
        fsbo_gone_page($dir, 'Listing Not Available', 'This listing is not available right now.', 404);
    }
    $town = FSBO_CITIES[$l['city']] ?? '';
    $type = FSBO_TYPES[$l['property_type']] ?? '';
    $head = (string)$l['headline'];
    $beds = fsbo_num_text($l['beds']);
    $baths = fsbo_num_text($l['baths']);

    $firstUrls = fsbo_media_urls($l, $photos[0]);
    $gallery = '<div class="fsbo-gallery" data-fsbo-gallery>';
    $gallery .= '<figure class="fsbo-gallery__main"><img id="fsbo-main" src="' . fsbo_h($firstUrls['src']) . '" width="' . (int)$firstUrls['w'] . '" height="' . (int)$firstUrls['h'] . '" alt="' . fsbo_h('Photo 1 of ' . count($photos) . ': ' . $head) . '"></figure>';
    if (count($photos) > 1) {
        $gallery .= '<ul class="fsbo-gallery__thumbs" aria-label="All photos">';
        foreach ($photos as $i => $m) {
            $u = fsbo_media_urls($l, $m);
            $gallery .= '<li><a href="' . fsbo_h($u['src']) . '" data-fsbo-thumb data-w="' . (int)$u['w'] . '" data-h="' . (int)$u['h'] . '" data-alt="' . fsbo_h('Photo ' . ($i + 1) . ' of ' . count($photos) . ': ' . $head) . '"' . ($i === 0 ? ' aria-current="true"' : '') . '>'
                . '<img src="' . fsbo_h($u['thumb']) . '" width="120" height="90" alt="' . fsbo_h('Photo ' . ($i + 1)) . '" loading="lazy"></a></li>';
        }
        $gallery .= '</ul>';
    }
    $gallery .= '</div>';

    $vids = '';
    if ($videos) {
        $vids = '<section class="fsbo-videos" aria-labelledby="fsbo-vid-h"><h2 id="fsbo-vid-h">' . (count($videos) > 1 ? 'Videos' : 'Video') . '</h2>';
        foreach ($videos as $i => $m) {
            $u = fsbo_media_urls($l, $m);
            $vids .= '<video class="fsbo-video" controls playsinline preload="metadata" poster="' . fsbo_h($u['poster']) . '"><source src="' . fsbo_h($u['src']) . '" type="video/mp4">Your browser can’t play this video.</video>';
        }
        $vids .= '</section>';
    }

    $facts = '<dl class="fsbo-facts">'
        . fsbo_fact('Town', $town) . fsbo_fact('Type', $type)
        . fsbo_fact('Bedrooms', $beds) . fsbo_fact('Bathrooms', $baths)
        . fsbo_fact('Square Feet', $l['sqft'] ? number_format((int)$l['sqft']) : '')
        . fsbo_fact('Lot Size', (string)($l['lot_size'] ?? ''))
        . fsbo_fact('Year Built', $l['year_built'] ? (string)(int)$l['year_built'] : '')
        . fsbo_fact('Street Address', ((int)$l['show_address'] === 1) ? ((string)$l['address'] . ($l['zip'] ? ', ' . $town . ' ' . $l['zip'] : ', ' . $town)) : '')
        . '</dl>';

    $paras = '';
    foreach (preg_split('/\n{2,}/', (string)$l['description']) ?: [] as $para) {
        $para = trim($para);
        if ($para !== '') {
            $paras .= '<p>' . nl2br(fsbo_h($para), false) . '</p>';
        }
    }

    $tok = fsbo_form_token();
    $mode = (string)$l['contact_mode'];
    if ($mode === 'phone' && $l['seller_phone']) {
        $tel = preg_replace('/\D/', '', (string)$l['seller_phone']);
        $contact = '<p>Call or text <strong>' . fsbo_h((string)$l['seller_name']) . '</strong> at <a class="fsbo-contact__link" href="tel:+1' . fsbo_h((string)$tel) . '">' . fsbo_h((string)$l['seller_phone']) . '</a>.</p>';
    } elseif ($mode === 'email') {
        $contact = '<p>Email <strong>' . fsbo_h((string)$l['seller_name']) . '</strong> at <a class="fsbo-contact__link" href="mailto:' . fsbo_h((string)$l['seller_email']) . '">' . fsbo_h((string)$l['seller_email']) . '</a>.</p>';
    } else {
        $contact = '<p class="fsbo-help-text">Send ' . fsbo_h((string)$l['seller_name']) . ' a message. Your note goes to the seller, and their email stays private.</p>'
            . '<form class="submit-form fsbo-contact-form" id="fsbo-contact" data-fsbo-form="contact" novalidate>'
            . '<p class="submit-error" role="alert" hidden></p>'
            . '<input type="hidden" name="action" value="contact"><input type="hidden" name="ref" value="' . fsbo_h((string)$l['ref']) . '"><input type="hidden" name="form_token" value="' . fsbo_h($tok) . '">'
            . '<div class="submit-grid">'
            . '<div class="sf"><label for="fc-name">Your Name</label><input id="fc-name" name="name" required maxlength="80" autocomplete="name"></div>'
            . '<div class="sf"><label for="fc-email">Your Email</label><input id="fc-email" name="email" type="email" required maxlength="254" autocomplete="email" inputmode="email"></div>'
            . '<div class="sf sf--wide"><label for="fc-phone">Your Phone <span class="sf-opt">(optional)</span></label><input id="fc-phone" name="phone" type="tel" maxlength="20" autocomplete="tel" inputmode="tel"></div>'
            . '<div class="sf sf--wide"><label for="fc-msg">Message</label><textarea id="fc-msg" name="message" rows="4" required minlength="10" maxlength="1200"></textarea></div>'
            . '</div>'
            . '<div class="ask-hp" aria-hidden="true"><label for="fc-web">Leave this field blank</label><input type="text" id="fc-web" name="website" tabindex="-1" autocomplete="off"></div>'
            . '<div class="legal-agree"><label class="legal-agree__label" for="legal-agree-fsbo-contact"><input class="legal-agree__input" type="checkbox" id="legal-agree-fsbo-contact" name="legal_agree" value="1" required><span class="legal-agree__text">I have read and agree to the <a href="/legal/" target="_blank" rel="noopener">Legal Statements</a>.</span></label>'
            . '<p class="legal-agree__error" hidden role="alert">Please confirm you have read and agree to the Legal Statements.</p></div>'
            . '<button class="btn btn--gold submit-btn" type="submit">Send Message</button></form>'
            . '<p class="submit-thanks fsbo-thanks" hidden tabindex="-1" data-fsbo-thanks></p>';
    }

    $report = '<form class="fsbo-report" data-fsbo-form="report"><input type="hidden" name="action" value="report"><input type="hidden" name="ref" value="' . fsbo_h((string)$l['ref']) . '">'
        . '<button class="fsbo-linkbtn" type="submit">Report This Listing</button> <span class="fsbo-report__msg" role="status"></span></form>';

    $main = '<section class="section section--cream section--first fsbo-detail"><div class="wrap fsbo-wrap">'
        . '<nav class="fsbo-crumbs" aria-label="Breadcrumb"><a href="../../">Real Estate</a> › <a href="../">For Sale By Owner</a> › <span>' . fsbo_h($town) . '</span></nav>'
        . '<p class="section__kicker">For Sale By Owner · ' . fsbo_h($town) . '</p>'
        . '<h1 class="today-title">' . fsbo_h($head) . '</h1>'
        . '<p class="fsbo-price">' . fsbo_h(fsbo_money((int)$l['price'])) . '</p>'
        . '<div class="fsbo-detail__grid"><div class="fsbo-detail__main">' . $gallery . $vids
        . '<section class="fsbo-about" aria-labelledby="fsbo-about-h"><h2 id="fsbo-about-h">About This Home</h2>' . $paras . '</section></div>'
        . '<aside class="fsbo-detail__side"><section class="fsbo-card" aria-labelledby="fsbo-facts-h"><h2 id="fsbo-facts-h">Home Facts</h2>' . $facts . '</section>'
        . '<section class="fsbo-card" aria-labelledby="fsbo-contact-h" id="contact"><h2 id="fsbo-contact-h">Contact the Seller</h2>' . $contact . '</section></aside></div>'
        . '<div class="fsbo-disclaimer"><p>' . fsbo_h(FSBO_DISCLAIMER) . '</p>' . fsbo_equal_housing_html('../../../') . $report . '</div>'
        . '<p class="fsbo-top"><a href="#top">Back to Top</a></p>'
        . '</div></section>'
        . '<link rel="stylesheet" href="../../../css/fsbo.css?v=' . (int)@filemtime(__DIR__ . '/../css/fsbo.css') . '"><script src="../../../js/fsbo.js?v=' . (int)@filemtime(__DIR__ . '/../js/fsbo.js') . '" defer></script>';
    $desc = mb_substr(trim(preg_replace('/\s+/u', ' ', (string)$l['description']) ?? ''), 0, 155);
    $ogImg = 'https://foxvalleydailydigest.com' . $firstUrls['src'];
    $extra = '<meta property="og:title" content="' . fsbo_h($head) . '"><meta property="og:type" content="website"><meta property="og:image" content="' . fsbo_h($ogImg) . '">';
    fsbo_send_page($dir, $head . ' — ' . $town, $desc, 'index,follow', $main, 'https://foxvalleydailydigest.com' . fsbo_listing_url($l), $extra);
}

function fsbo_page_manage(): void {
    if (trim((string)($_GET['key'] ?? '')) === '') {
        header('Location: ../', true, 302);
        exit;
    }
    $dir = __DIR__ . '/../real-estate/for-sale-by-owner/manage';
    try {
        $pdo = fsbo_db();
        $l = fsbo_listing_by_key($pdo, strtolower(trim((string)($_GET['key'] ?? ''))));
    } catch (Throwable $e) {
        fsbo_gone_page($dir, 'Temporarily Unavailable', 'Please try again shortly.', 503);
    }
    if (!$l || $l['status'] === 'draft') {
        fsbo_gone_page($dir, 'Link Not Found', 'That manage link isn’t valid. Check that you copied the whole link.', 404);
    }
    $labels = [
        'screening' => 'Being checked. It posts automatically when everything is clean.',
        'held' => 'Waiting for a quick review before it appears.',
        'published' => 'Live on the board.',
        'sold' => 'Marked Sold. It’s no longer on the board.',
        'removed' => 'Removed.',
        'rejected' => 'Not posted. It didn’t meet our family-friendly or Fair Housing guidelines.',
        'expired' => 'Expired after ' . FSBO_EXPIRE_DAYS . ' days.',
    ];
    $st = (string)$l['status'];
    $msgs = $pdo->prepare('SELECT * FROM fsbo_messages WHERE listing_id = ? ORDER BY created_at DESC LIMIT 100');
    $msgs->execute([(int)$l['id']]);
    $msgRows = $msgs->fetchAll();
    $msgHtml = '';
    foreach ($msgRows as $m) {
        $msgHtml .= '<li class="fsbo-msg"><p class="fsbo-msg__meta"><strong>' . fsbo_h((string)$m['buyer_name']) . '</strong> · <a href="mailto:' . fsbo_h((string)$m['buyer_email']) . '">' . fsbo_h((string)$m['buyer_email']) . '</a>'
            . ($m['buyer_phone'] ? ' · ' . fsbo_h((string)$m['buyer_phone']) : '') . ' · <span>' . fsbo_h(substr((string)$m['created_at'], 0, 16)) . ' CT</span></p><p>' . nl2br(fsbo_h((string)$m['body']), false) . '</p></li>';
    }
    if ($msgRows) {
        $pdo->prepare('UPDATE fsbo_messages SET seen_at = ? WHERE listing_id = ? AND seen_at IS NULL')->execute([fsbo_ts(), (int)$l['id']]);
    }
    $buttons = '';
    if ($st === 'published') {
        $buttons .= '<button class="btn btn--gold" type="button" data-fsbo-manage="renew">Renew For ' . FSBO_EXPIRE_DAYS . ' More Days</button> '
            . '<button class="btn" type="button" data-fsbo-manage="sold" data-confirm="Mark this home as sold? It will come off the board.">Mark As Sold</button> ';
    }
    if ($st === 'sold' && (int)$l['text_clean'] === 1) {
        $buttons .= '<button class="btn" type="button" data-fsbo-manage="reopen">Put It Back On The Board</button> ';
    }
    if (!in_array($st, ['removed', 'rejected'], true)) {
        $buttons .= '<button class="btn fsbo-btn--danger" type="button" data-fsbo-manage="remove" data-confirm="Remove this listing and delete its photos and videos? This can’t be undone.">Remove My Listing</button>';
    }
    $view = ($st === 'published') ? '<p><a href="../listing/?ref=' . fsbo_h((string)$l['ref']) . '">View your public listing</a></p>' : '';
    $main = '<section class="section section--cream section--first"><div class="wrap fsbo-wrap fsbo-manage" data-fsbo-key="' . fsbo_h((string)$l['manage_key']) . '">'
        . '<p class="section__kicker">For Sale By Owner</p><h1 class="today-title">Manage Your Listing</h1>'
        . '<p class="submit-lead"><strong>' . fsbo_h((string)$l['headline']) . '</strong> · ' . fsbo_h(FSBO_CITIES[$l['city']] ?? '') . ' · ' . fsbo_h(fsbo_money((int)$l['price'])) . '</p>'
        . '<p class="fsbo-status"><strong>Status:</strong> ' . fsbo_h($labels[$st] ?? $st) . '</p>'
        . ($st === 'published' ? '<p class="fsbo-status">Stays up through ' . fsbo_h(date('F j, Y', strtotime((string)$l['expires_at']))) . '.</p>' : '')
        . $view
        . '<p class="fsbo-manage__btns">' . $buttons . '</p><p class="fsbo-manage__msg" role="status" tabindex="-1" data-fsbo-manage-msg></p>'
        . '<h2>Messages From Buyers</h2>' . ($msgHtml ? '<ul class="fsbo-msgs">' . $msgHtml . '</ul>' : '<p>No messages yet. New ones show up here. Check back any time.</p>')
        . '<p class="submit-privacy"><strong>Keep this link private.</strong> Anyone who has it can manage this listing. We have not emailed it to you, so save or bookmark this page.</p>'
        . '</div></section>'
        . '<link rel="stylesheet" href="../../../css/fsbo.css?v=' . (int)@filemtime(__DIR__ . '/../css/fsbo.css') . '"><script src="../../../js/fsbo.js?v=' . (int)@filemtime(__DIR__ . '/../js/fsbo.js') . '" defer></script>';
    fsbo_send_page($dir, 'Manage Your Listing', '', 'noindex,nofollow', $main);
}
