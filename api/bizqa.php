<?php
/**
 * "Meet a Local Business Owner" intake (Q&A features on /get-to-know/). PRIVATE PREVIEW: see bizqa-lib.php.
 * POST kind=owner     the owner answers the standard questions (photo, YouTube link or short video optional). Stored `held`.
 * POST kind=nominate  a reader nominates a business. Stored `held` as a lead for Paul; nothing is sent to the business, nothing is published.
 * Honeypot, too-fast check, rate limits, required owner/legal checkboxes. Email and phone are private and never displayed.
 * While BIZQA_PREVIEW_ONLY, a post without the preview key is refused, and no routine webhook or push fires.
 */
declare(strict_types=1);
@include_once __DIR__ . '/ntfy-lib.php';
require_once __DIR__ . '/bizqa-lib.php';

function bq_done(bool $ok, string $state, string $message, int $code = 200): void {
    if ($ok && $state === 'held' && BIZQA_NTFY_ENABLED && !BIZQA_PREVIEW_ONLY && function_exists('ntfy_submission')) {
        ntfy_submission('Business Q&A', $state, ['title_keys' => [], 'town_keys' => ['town'], 'url' => '/get-to-know/']);
    }
    if (poll_wants_json()) {
        poll_json(['ok' => $ok, 'state' => $ok && $state === 'quiet' ? 'received' : $state, 'message' => $message], $ok ? 200 : $code);
    }
    http_response_code($ok ? 200 : $code);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex, nofollow');
    $title = $ok ? 'Thank You!' : 'Please Check Your Answers';
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex, nofollow"><title>' . gtk_h($title) . ' · Fox Valley Daily Digest</title>'
        . '<link rel="stylesheet" href="/css/styles.css"></head><body class="submit-page"><main id="main" class="section section--cream section--first"><div class="wrap submit-result">'
        . '<p class="section__kicker">Meet a Local Business Owner</p><h1 class="today-title">' . gtk_h($title) . '</h1><p class="submit-result__msg">' . gtk_h($message) . '</p>'
        . '<p class="submit-result__links"><a class="btn btn--gold" href="javascript:history.back()">Go back</a></p></div></main></body></html>';
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('X-Robots-Tag: noindex, nofollow');
    poll_json(['ok' => false, 'error' => 'POST required'], 405);
}
header('X-Robots-Tag: noindex, nofollow');
if (BIZQA_PREVIEW_ONLY && !bizqa_preview_key_ok((string)($_POST['pk'] ?? ''))) {
    poll_json(['ok' => false, 'error' => 'Not found'], 404);   // preview: only the private preview page may post
}
$bodyLen = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($bodyLen > BIZQA_VIDEO_MAX_BYTES + NB_PHOTO_MAX_BYTES + 262144 || ($bodyLen > 0 && empty($_POST) && empty($_FILES))) {
    bq_done(false, 'error', 'That upload is too large. Photos must be under 8 MB and videos under 60 MB (about 3 minutes). A YouTube link works for anything longer.', 413);
}
if (!poll_origin_ok()) bq_done(false, 'error', 'Invalid request.', 403);

$kind = (string)($_POST['kind'] ?? 'owner');
$quietMsg = $kind === 'nominate' ? BIZQA_THANKS_NOMINATE : BIZQA_THANKS_OWNER;
if (trim((string)($_POST['website'] ?? '')) !== '') bq_done(true, 'quiet', $quietMsg);          // honeypot
$started = (int)($_POST['started'] ?? 0);
if ($started > 0 && (time() * 1000 - $started) < 3000) bq_done(true, 'quiet', $quietMsg);       // too fast
if (!in_array($kind, ['owner', 'nominate'], true)) bq_done(false, 'error', 'Invalid request.', 400);
if (!legal_consent_accepted()) bq_done(false, 'error', LEGAL_AGREE_ERROR, 400);
$yes = static fn(string $k): bool => in_array(strtolower((string)($_POST[$k] ?? '')), ['1', 'yes', 'on', 'true'], true);

try {
    $pdo = poll_db();
    bizqa_init_schema($pdo);
    $ipHash = poll_hmac(poll_client_ip(), 'bizqa');
} catch (Throwable $e) {
    error_log('bizqa db failed: ' . $e->getMessage());
    bq_done(false, 'error', 'This could not be saved just now. Please try again shortly.', 500);
}
$preview = BIZQA_PREVIEW_ONLY ? 1 : 0;
$town = strtolower(trim((string)($_POST['town'] ?? '')));
if (!isset(BIZQA_TOWNS[$town])) bq_done(false, 'error', 'Please choose the business’s town: Batavia, Geneva or St. Charles.', 400);
$biz = vl_clean((string)($_POST['business_name'] ?? ''), BIZQA_NAME_MAX);
if (mb_strlen($biz) < 2) bq_done(false, 'error', 'Please enter the business name.', 400);
$addr = vl_clean((string)($_POST['address'] ?? ''), BIZQA_ADDR_MAX);
$siteRaw = vl_clean((string)($_POST['biz_url'] ?? ''), 300);
$site = null;
if ($siteRaw !== '') {
    if (!preg_match('~^https?://~i', $siteRaw)) $siteRaw = 'https://' . $siteRaw;
    $site = vl_safe_url($siteRaw);
    if ($site === null) bq_done(false, 'error', 'That website address does not look right. It should look like https://example.com.', 400);
}

/* ---------------------------------------------------------------- Nominate a business */
if ($kind === 'nominate') {
    $nrName = vl_clean((string)($_POST['nominator_name'] ?? ''), BIZQA_PERSON_MAX);
    $nrEmail = gtk_email((string)($_POST['nominator_email'] ?? ''));
    $owner = vl_clean((string)($_POST['owner_name'] ?? ''), BIZQA_PERSON_MAX);
    $why = gtk_clean_text((string)($_POST['why'] ?? ''), BIZQA_WHY_MAX);
    if (mb_strlen($nrName) < 2) bq_done(false, 'error', 'Please enter your name.', 400);
    if ($nrEmail === null) bq_done(false, 'error', 'Please enter your email so we can reach you if we have a question. It is never shown on the site.', 400);
    if (mb_strlen($why) < 20) bq_done(false, 'error', 'Please tell us in a sentence or two why this business should be featured.', 400);
    $flags = bizqa_flags([$nrName, $biz, $owner, $why, $addr]);
    $isTest = vl_is_test([$nrName, $biz, $owner, $why]) ? 1 : 0;
    try {
        if (!poll_rate_limit($pdo, poll_hmac(poll_client_ip(), 'bizqa-rate'), BIZQA_BURST_MAX, BIZQA_BURST_WINDOW)) bq_done(false, 'error', 'Please wait a bit and try again.', 429);
        if (!bizqa_rate_ok($pdo, $ipHash)) bq_done(false, 'error', 'You can send up to three submissions a day. Please come back tomorrow.', 429);
        $st = $pdo->prepare("INSERT INTO bizqa_features
            (kind, status, business_name, owner_name, town, address, website, why, contact_email, nominator_name, consented_at, flags, hold_reason, ip_hash, is_test, is_preview)
            VALUES ('nominate', 'held', ?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?, ?, ?, ?, ?)");
        $st->execute([$biz, $owner, $town, $addr ?: null, $site, $why, $nrEmail, $nrName, $flags ? implode('; ', $flags) : null,
            $flags ? 'flagged by the word screen' : 'a reader nomination: a lead for Paul, never published', $ipHash, $isTest, $preview]);
        $id = (int)$pdo->lastInsertId();
        legal_consent_record($pdo, 'bizqa-nominate', (string)$id, $ipHash);
    } catch (Throwable $e) {
        error_log('bizqa nominate failed: ' . $e->getMessage());
        bq_done(false, 'error', 'Your nomination could not be saved just now. Please try again shortly.' . (BIZQA_PREVIEW_ONLY ? ' [preview debug: ' . $e->getMessage() . ']' : ''), 500);
    }
    bq_done(true, 'nominated', BIZQA_THANKS_NOMINATE);
}

/* ---------------------------------------------------------------- Owner Q&A */
$owner = vl_clean((string)($_POST['owner_name'] ?? ''), BIZQA_PERSON_MAX);
$type = vl_clean((string)($_POST['business_type'] ?? ''), BIZQA_TYPE_MAX);
$email = gtk_email((string)($_POST['contact_email'] ?? ''));
$phoneRaw = (string)($_POST['contact_phone'] ?? '');
$phone = bizqa_phone($phoneRaw);
if (mb_strlen($owner) < 2) bq_done(false, 'error', 'Please enter the owner’s name.', 400);
if (mb_strlen($type) < 3) bq_done(false, 'error', 'Please tell us what kind of business it is, for example “Bakery” or “Plumbing.”', 400);
if ($addr === '' && $site === null) bq_done(false, 'error', 'Please give us the business’s street address or its website so we can find it.', 400);
if ($email === null) bq_done(false, 'error', 'Please enter your email so we can reach you. It is never shown on the site.', 400);
if (trim($phoneRaw) !== '' && $phone === null) bq_done(false, 'error', 'That phone number does not look right. Leave it blank, or use a 10-digit number. It is never shown on the site.', 400);
if (!$yes('owner_ok')) bq_done(false, 'error', 'Please confirm that you own or manage this business and may share these answers.', 400);
$answers = [];
foreach (BIZQA_QUESTIONS as $key => [$label, $required]) {
    $a = gtk_clean_text((string)($_POST[$key] ?? ''), BIZQA_ANSWER_MAX);
    if ($required && mb_strlen($a) < BIZQA_ANSWER_MIN) bq_done(false, 'error', 'Please answer: “' . $label . '” (a sentence or two is plenty).', 400);
    if ($a !== '') $answers[$key] = $a;
}
$ytRaw = vl_clean((string)($_POST['video_link'] ?? ''), 200);
$yt = null;
if ($ytRaw !== '') {
    $yt = bizqa_youtube_id($ytRaw);
    if ($yt === null) bq_done(false, 'error', 'That does not look like a YouTube link. Paste the link from YouTube’s Share button, or leave it blank.', 400);
}
$flagTexts = array_merge([$biz, $owner, $type, $addr], array_values($answers));
$flags = bizqa_flags($flagTexts);
$isTest = vl_is_test($flagTexts) ? 1 : 0;

try {
    $media = bizqa_intake_media($yt === null);
} catch (RuntimeException $ex) {
    $c = (int)$ex->getCode();
    bq_done(false, 'error', $ex->getMessage(), $c >= 400 && $c < 600 ? $c : 400);
}
try {
    if (!poll_rate_limit($pdo, poll_hmac(poll_client_ip(), 'bizqa-rate'), BIZQA_BURST_MAX, BIZQA_BURST_WINDOW)) {
        bizqa_media_discard($media);
        bq_done(false, 'error', 'Please wait a bit and try again.', 429);
    }
    if (!bizqa_rate_ok($pdo, $ipHash)) {
        bizqa_media_discard($media);
        bq_done(false, 'error', 'You can send up to three submissions a day. Please come back tomorrow.', 429);
    }
    if (!empty($media['video'])) {
        $pend = (int)$pdo->query("SELECT COUNT(*) FROM bizqa_features WHERE video_status = 'raw'")->fetchColumn();
        if ($pend >= BIZQA_VIDEO_PENDING_MAX) {
            bizqa_media_discard($media);
            bq_done(false, 'error', 'We have a lot of videos waiting right now. Please try again in a little while, or send a YouTube link instead.', 503);
        }
    }
    $st = $pdo->prepare("INSERT INTO bizqa_features
        (kind, status, business_name, business_type, owner_name, town, address, website, answers, contact_email, contact_phone, video_status, video_url,
         consented_at, flags, hold_reason, ip_hash, is_test, is_preview)
        VALUES ('owner', 'held', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?, ?, ?, ?, ?)");
    $st->execute([$biz, $type, $owner, $town, $addr ?: null, $site, json_encode($answers, JSON_UNESCAPED_UNICODE), $email, $phone,
        $yt !== null ? 'link' : 'none', $yt !== null ? 'https://www.youtube.com/watch?v=' . $yt : null,
        $flags ? implode('; ', $flags) : null, $flags ? 'flagged by the word screen' : 'waiting for review', $ipHash, $isTest, $preview]);
    $id = (int)$pdo->lastInsertId();
    legal_consent_record($pdo, 'bizqa-owner', (string)$id, $ipHash);
    [$ps, $pm, $vs, $vm] = bizqa_media_store($id, $media);
    $pdo->prepare('UPDATE bizqa_features SET photo_status = ?, photo_meta = ?, video_meta = ?' . ($vs === 'raw' ? ", video_status = 'raw'" : '') . ' WHERE id = ?')
        ->execute([$ps, $pm, $vm, $id]);
    bizqa_queue_webhook($pdo, $id);
} catch (Throwable $e) {
    bizqa_media_discard($media);
    error_log('bizqa post failed: ' . $e->getMessage());
    bq_done(false, 'error', 'Your answers could not be saved just now. Please try again shortly.' . (BIZQA_PREVIEW_ONLY ? ' [preview debug: ' . $e->getMessage() . ']' : ''), 500);
}
bq_done(true, $isTest ? 'quiet' : 'held', BIZQA_THANKS_OWNER);
