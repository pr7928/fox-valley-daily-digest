<?php
/**
 * Public For Sale By Owner endpoint (JSON). Sends no email.
 *   GET  ?action=token                        signed form token (bot check)
 *   POST action=create                        text + attestations -> draft + private manage key
 *   POST action=upload  (key, file, kind)     one photo or video at a time (private, re-encoded)
 *   POST action=finish  (key)                 screening (clean text) or held (flagged text)
 *   POST action=contact (ref, ...)            buyer message saved for the seller (no email is sent)
 *   POST action=help                          "Need Help With Photos or Video?" quote request
 *   POST action=report  (ref)                 reader report; two reports hold the listing
 *   POST action=manage  (key, do=sold|remove|renew|reopen)
 * Nothing posts here: a listing goes live only after the box check says every photo/video is clean.
 */
declare(strict_types=1);
@include_once __DIR__ . '/ntfy-lib.php';
require __DIR__ . '/fsbo-lib.php';

@set_time_limit(60);  // stability Dec 29, 2026 (was 300)
$method = $_SERVER['REQUEST_METHOD'] ?? '';
$action = (string)($_GET['action'] ?? $_POST['action'] ?? '');

function fsbo_fail(string $msg, int $code = 400): void {
    poll_json(['ok' => false, 'error' => $msg], $code);
}

if ($method === 'GET') {
    if ($action === 'token') {
        header('Cache-Control: no-store');
        poll_json(['ok' => true, 'token' => fsbo_form_token()]);
    }
    fsbo_fail('POST required', 405);
}
if ($method !== 'POST') {
    fsbo_fail('POST required', 405);
}
if (!poll_origin_ok()) {
    fsbo_fail('Invalid request.', 403);
}
// Honeypot: pretend success, store nothing.
if (trim((string)($_POST['website'] ?? '')) !== '') {
    poll_json(['ok' => true, 'ref' => str_repeat('0', 12), 'key' => str_repeat('0', 32), 'status' => 'held', 'message' => 'Thanks!']);
}

try {
    $pdo = fsbo_db();
    $ip = poll_client_ip();
    $ipHash = poll_hmac($ip, 'fsbo');
    $ipKey = poll_hmac(photo_ip_key(), 'fsbo-rate');
} catch (Throwable $e) {
    error_log('fsbo db: ' . get_class($e));
    fsbo_fail('This is temporarily unavailable. Please try again shortly.', 500);
}

function fsbo_need_listing_by_key(PDO $pdo): array {
    $l = fsbo_listing_by_key($pdo, strtolower(trim((string)($_POST['key'] ?? ''))));
    if (!$l) {
        fsbo_fail('That link is not valid.', 404);
    }
    return $l;
}

// ------------------------------------------------------------------ create
if ($action === 'create') {
    if (!legal_consent_accepted()) {
        fsbo_fail(LEGAL_AGREE_ERROR);
    }
    $tokErr = fsbo_check_token((string)($_POST['form_token'] ?? ''));
    if ($tokErr !== '') {
        fsbo_fail($tokErr);
    }
    if (!poll_rate_limit($pdo, $ipKey . 'c', 4, 3600)) {
        fsbo_fail('You’ve started several listings in a short time. Please wait a bit and try again.', 429);
    }
    $owner = (string)($_POST['owner_ok'] ?? '');
    if (!in_array(strtolower($owner), ['1', 'yes', 'on', 'true'], true)) {
        fsbo_fail('Please confirm that you are the owner or authorized to sell this property.');
    }
    $city = strtolower(trim((string)($_POST['city'] ?? '')));
    if (!isset(FSBO_CITIES[$city])) {
        fsbo_fail('Please choose a town: Batavia, Geneva, or St. Charles.');
    }
    $type = strtolower(trim((string)($_POST['property_type'] ?? '')));
    if (!isset(FSBO_TYPES[$type])) {
        fsbo_fail('Please choose a property type.');
    }
    $address = submit_clean((string)($_POST['address'] ?? ''), 160);
    if ($address === '' || mb_strlen($address) < 5) {
        fsbo_fail('Please enter the street address of the property.');
    }
    $zip = trim((string)($_POST['zip'] ?? ''));
    if ($zip !== '' && !preg_match('/^\d{5}$/', $zip)) {
        fsbo_fail('Please enter a 5-digit ZIP code, or leave it blank.');
    }
    $price = fsbo_parse_price((string)($_POST['price'] ?? ''));
    if ($price === null) {
        fsbo_fail('Please enter your asking price as a number.');
    }
    $residential = $type !== 'land';
    $beds = $baths = null;
    $bedsRaw = trim((string)($_POST['beds'] ?? ''));
    $bathsRaw = trim((string)($_POST['baths'] ?? ''));
    if ($residential) {
        $beds = realestate_parse_half($bedsRaw, 20);
        if ($beds === null) {
            fsbo_fail('Please enter bedrooms as a number (use 0 for a studio).');
        }
        $baths = realestate_parse_half($bathsRaw, 20);
        if ($baths === null || $baths <= 0) {
            fsbo_fail('Please enter bathrooms as a number, with an optional .5.');
        }
    }
    $sqftRaw = trim((string)($_POST['sqft'] ?? ''));
    $sqft = null;
    if ($sqftRaw !== '') {
        $sqft = fsbo_int_or_null($sqftRaw, 1, 1000000);
        if ($sqft === null) {
            fsbo_fail('Please enter square feet as a whole number, or leave it blank.');
        }
    }
    $yearRaw = trim((string)($_POST['year_built'] ?? ''));
    $year = null;
    if ($yearRaw !== '') {
        $year = fsbo_int_or_null($yearRaw, 1800, (int)poll_now()->format('Y') + 2);
        if ($year === null) {
            fsbo_fail('Please enter the year built as four digits, or leave it blank.');
        }
    }
    $lot = submit_clean((string)($_POST['lot_size'] ?? ''), 40);
    $headline = submit_clean((string)($_POST['headline'] ?? ''), FSBO_HEADLINE_MAX);
    if (mb_strlen($headline) < 8) {
        fsbo_fail('Please write a short headline of at least 8 characters.');
    }
    $desc = fsbo_clean_multiline((string)($_POST['description'] ?? ''), FSBO_DESC_MAX);
    if (mb_strlen($desc) < FSBO_DESC_MIN) {
        fsbo_fail('Please describe the home in at least ' . FSBO_DESC_MIN . ' characters.');
    }
    $mode = strtolower(trim((string)($_POST['contact_mode'] ?? 'form')));
    if (!isset(FSBO_CONTACT_MODES[$mode])) {
        fsbo_fail('Please choose how buyers should contact you.');
    }
    $sellerName = submit_clean((string)($_POST['seller_name'] ?? ''), 80);
    if ($sellerName === '') {
        fsbo_fail('Please enter your name.');
    }
    $email = trim((string)($_POST['seller_email'] ?? ''));
    if ($email === '' || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        fsbo_fail('Please enter a valid email address. It stays private unless you choose to show it.');
    }
    $phoneRaw = trim((string)($_POST['seller_phone'] ?? ''));
    $phone = null;
    if ($phoneRaw !== '') {
        $phone = realestate_normalize_phone($phoneRaw);
        if ($phone === null) {
            fsbo_fail('Please enter a 10-digit U.S. phone number, or leave it blank.');
        }
    }
    if ($mode === 'phone' && $phone === null) {
        fsbo_fail('Enter your phone number, or choose a different contact option.');
    }
    $showAddress = in_array(strtolower((string)($_POST['show_address'] ?? '')), ['1', 'yes', 'on', 'true'], true) ? 1 : 0;

    // Contact details typed into public text would sidestep the relay: remove them.
    $strippedContact = realestate_has_contact($headline . ' ' . $desc . ' ' . $lot);
    if ($strippedContact) {
        $headline = realestate_strip_contacts($headline);
        $desc = trim(fsbo_strip_contacts_keep_lines($desc));
        $lot = realestate_strip_contacts($lot);
        if (mb_strlen($headline) < 8 || mb_strlen($desc) < FSBO_DESC_MIN) {
            fsbo_fail('Please remove email addresses and phone numbers from the headline and description. Use the contact options instead.');
        }
    }
    $post = [
        'city' => $city, 'address' => $address, 'zip' => $zip, 'property_type' => $type, 'price' => $price,
        'beds' => $beds, 'baths' => $baths, 'sqft' => $sqft, 'headline' => $headline, 'description' => $desc,
        'lot_size' => $lot, 'seller_name' => $sellerName, 'contact_mode' => $mode, 'had_contact' => $strippedContact,
    ];
    $isTest = (bool)preg_match('/^\s*(test:|\[test\])/i', $headline) ? 1 : 0;
    try {
        $reasons = fsbo_screen_listing($pdo, $post);
        $now = poll_now();
        $ref = fsbo_ref();
        $key = bin2hex(random_bytes(16));
        $pdo->prepare('INSERT INTO fsbo_listings (ref, manage_key, status, hold_reason, text_clean, city, address, zip, show_address, property_type, price, beds, baths, sqft, lot_size, year_built, headline, description, contact_mode, seller_name, seller_email, seller_phone, owner_attested, is_test, ip_hash, created_at, expires_at, updated_at) VALUES (?,?,\'draft\',?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,1,?,?,?,?,?)')
            ->execute([
                $ref, $key, $reasons ? mb_substr(implode(', ', $reasons), 0, 390) : null, $reasons ? 0 : 1,
                $city, $address, $zip !== '' ? $zip : null, $showAddress, $type, $price, $beds, $baths, $sqft,
                $lot !== '' ? $lot : null, $year, $headline, $desc, $mode, $sellerName, $email, $phone, $isTest, $ipHash,
                fsbo_ts($now), fsbo_ts($now->modify('+' . FSBO_EXPIRE_DAYS . ' days')), fsbo_ts($now),
            ]);
        $id = (int)$pdo->lastInsertId();
        legal_consent_record($pdo, 'fsbo', (string)$id, $ipHash);
    } catch (Throwable $e) {
        error_log('fsbo create failed: ' . get_class($e) . ' ' . $e->getMessage());
        fsbo_fail('Your listing could not be saved just now. Please try again shortly.', 500);
    }
    poll_json(['ok' => true, 'ref' => $ref, 'key' => $key, 'stripped_contact' => $strippedContact]);
}

// ------------------------------------------------------------------ upload
if ($action === 'upload') {
    $l = fsbo_need_listing_by_key($pdo);
    if ($l['status'] !== 'draft') {
        fsbo_fail('This listing is no longer accepting files.', 409);
    }
    if (!poll_rate_limit($pdo, $ipKey . 'u', 150, 3600)) {
        fsbo_fail('Too many uploads in a short time. Please wait a bit and try again.', 429);
    }
    $kind = strtolower(trim((string)($_POST['kind'] ?? 'photo')));
    if (!in_array($kind, ['photo', 'video'], true)) {
        fsbo_fail('Unknown file type.');
    }
    $f = $_FILES['file'] ?? null;
    if (!is_array($f) || !isset($f['tmp_name']) || is_array($f['tmp_name'])) {
        fsbo_fail('No file received.');
    }
    $err = (int)($f['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
        fsbo_fail($kind === 'photo' ? 'Each photo must be 25 MB or smaller.' : 'Each video must be 100 MB or smaller.');
    }
    if ($err !== UPLOAD_ERR_OK || !is_uploaded_file((string)$f['tmp_name'])) {
        fsbo_fail('That file could not be uploaded. Please try again.');
    }
    $count = $pdo->prepare('SELECT COUNT(*) FROM fsbo_media WHERE listing_id = ? AND kind = ?');
    $count->execute([(int)$l['id'], $kind]);
    $have = (int)$count->fetchColumn();
    $max = $kind === 'photo' ? FSBO_MAX_PHOTOS : FSBO_MAX_VIDEOS;
    if ($have >= $max) {
        fsbo_fail($kind === 'photo' ? 'You can add up to 20 photos.' : 'You can add up to 2 videos.');
    }
    try {
        $mid = $kind === 'photo'
            ? fsbo_store_photo($pdo, $l, (string)$f['tmp_name'], (int)$f['size'], $have + 1)
            : fsbo_store_video($pdo, $l, (string)$f['tmp_name'], (int)$f['size'], $have + 1);
    } catch (RuntimeException $e) {
        fsbo_fail($e->getMessage());
    } catch (Throwable $e) {
        error_log('fsbo upload failed: ' . get_class($e) . ' ' . $e->getMessage());
        fsbo_fail('That file could not be saved. Please try again.', 500);
    }
    poll_json(['ok' => true, 'media_id' => $mid, 'kind' => $kind, 'n' => $have + 1]);
}

// ------------------------------------------------------------------ finish
if ($action === 'finish') {
    $l = fsbo_need_listing_by_key($pdo);
    if ($l['status'] !== 'draft') {
        poll_json(['ok' => true, 'ref' => $l['ref'], 'key' => $l['manage_key'], 'status' => $l['status'], 'manage_url' => fsbo_manage_url($l), 'message' => 'Already submitted.']);
    }
    $ph = $pdo->prepare("SELECT COUNT(*) FROM fsbo_media WHERE listing_id = ? AND kind = 'photo'");
    $ph->execute([(int)$l['id']]);
    if ((int)$ph->fetchColumn() < 1) {
        fsbo_fail('Please add at least one photo before you submit.');
    }
    $clean = (int)$l['text_clean'] === 1;
    $status = $clean ? 'screening' : 'held';
    $pdo->prepare('UPDATE fsbo_listings SET status = ?, submitted_at = ?, updated_at = ?, hold_reason = ? WHERE id = ?')
        ->execute([$status, fsbo_ts(), fsbo_ts(), $clean ? null : $l['hold_reason'], (int)$l['id']]);
    if (!(int)$l['is_test']) {
        fsbo_queue_webhook($pdo, 'fsbo.submitted', (int)$l['id'], 'fsbo_listings', ['held' => !$clean]);
    }
    if (function_exists('ntfy_submission')) { ntfy_submission('For Sale By Owner listing', $status, ['town' => ntfy_town_label((string)($l['city'] ?? '')), 'title_keys' => [], 'url' => '/real-estate/', 'force_status' => $clean ? 'received' : 'held']); }
    $msg = $clean
        ? 'Thank you! We’re checking your photos and videos now. If everything is clean, your listing posts automatically, usually within about 15 minutes.'
        : 'Thank you! Your listing needs a quick review before it appears. We’ll post it once it’s checked.';
    poll_json(['ok' => true, 'ref' => $l['ref'], 'key' => $l['manage_key'], 'status' => $status, 'manage_url' => fsbo_manage_url($l), 'message' => $msg]);
}

// ------------------------------------------------------------------ contact (relay: saved for the seller, no email)
if ($action === 'contact') {
    if (!legal_consent_accepted()) {
        fsbo_fail(LEGAL_AGREE_ERROR);
    }
    $tokErr = fsbo_check_token((string)($_POST['form_token'] ?? ''));
    if ($tokErr !== '') {
        fsbo_fail($tokErr);
    }
    if (!poll_rate_limit($pdo, $ipKey . 'm', 6, 3600)) {
        fsbo_fail('You’ve sent several messages in a short time. Please wait a bit and try again.', 429);
    }
    $l = fsbo_listing_by_ref($pdo, strtolower(trim((string)($_POST['ref'] ?? ''))));
    if (!$l || !fsbo_is_live($l) || $l['contact_mode'] !== 'form') {
        fsbo_fail('This listing is not taking messages right now.', 404);
    }
    $name = submit_clean((string)($_POST['name'] ?? ''), 80);
    $email = trim((string)($_POST['email'] ?? ''));
    $phoneRaw = trim((string)($_POST['phone'] ?? ''));
    $body = fsbo_clean_multiline((string)($_POST['message'] ?? ''), 1200);
    if ($name === '') {
        fsbo_fail('Please enter your name.');
    }
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        fsbo_fail('Please enter a valid email address so the seller can reply.');
    }
    $phone = $phoneRaw !== '' ? realestate_normalize_phone($phoneRaw) : null;
    if ($phoneRaw !== '' && $phone === null) {
        fsbo_fail('Please enter a 10-digit U.S. phone number, or leave it blank.');
    }
    if (mb_strlen($body) < 10) {
        fsbo_fail('Please write a short message (at least 10 characters).');
    }
    if (submit_url_count($body) > 0 || deals_guard_text(['n' => $name, 'm' => $body]) || realestate_scam_reasons(' ' . mb_strtolower($body) . ' ')) {
        fsbo_fail('That message could not be sent. Please remove links and keep it friendly.');
    }
    $cnt = $pdo->prepare('SELECT COUNT(*) FROM fsbo_messages WHERE listing_id = ?');
    $cnt->execute([(int)$l['id']]);
    if ((int)$cnt->fetchColumn() >= 60) {
        fsbo_fail('This seller has received a lot of messages. Please try again later.', 429);
    }
    $pdo->prepare('INSERT INTO fsbo_messages (listing_id, buyer_name, buyer_email, buyer_phone, body, ip_hash, created_at) VALUES (?,?,?,?,?,?,?)')
        ->execute([(int)$l['id'], $name, $email, $phone, $body, $ipHash, fsbo_ts()]);
    legal_consent_record($pdo, 'fsbo-contact', (string)$pdo->lastInsertId(), $ipHash);
    if (function_exists('ntfy_submission')) { ntfy_submission('For Sale By Owner buyer message', 'received', ['title_keys' => [], 'url' => '/real-estate/']); }
    poll_json(['ok' => true, 'message' => 'Thanks! Your message was saved for the seller. They’ll see it when they check their listing and can reply to you directly.']);
}

// ------------------------------------------------------------------ help (photo / video service quote request)
if ($action === 'help') {
    if (!legal_consent_accepted()) {
        fsbo_fail(LEGAL_AGREE_ERROR);
    }
    $tokErr = fsbo_check_token((string)($_POST['form_token'] ?? ''));
    if ($tokErr !== '') {
        fsbo_fail($tokErr);
    }
    if (!poll_rate_limit($pdo, $ipKey . 'h', 4, 3600)) {
        fsbo_fail('You’ve sent several requests in a short time. Please wait a bit and try again.', 429);
    }
    $name = submit_clean((string)($_POST['name'] ?? ''), 80);
    $contact = trim((string)($_POST['contact'] ?? ''));
    $city = strtolower(trim((string)($_POST['city'] ?? '')));
    $needsIn = $_POST['needs'] ?? [];
    $needsIn = is_array($needsIn) ? $needsIn : [$needsIn];
    $needs = [];
    foreach ($needsIn as $n) {
        $n = strtolower(trim((string)$n));
        if (isset(FSBO_NEEDS[$n]) && !in_array($n, $needs, true)) {
            $needs[] = $n;
        }
    }
    $dates = submit_clean((string)($_POST['preferred_dates'] ?? ''), 160);
    $notes = submit_clean((string)($_POST['notes'] ?? ''), 600);
    if ($name === '') {
        fsbo_fail('Please enter your name.');
    }
    $email = null;
    $phone = null;
    if (filter_var($contact, FILTER_VALIDATE_EMAIL) && strlen($contact) <= 254) {
        $email = $contact;
    } elseif (($ph = realestate_normalize_phone($contact)) !== null) {
        $phone = $ph;
    } else {
        fsbo_fail('Please enter a valid email address or a 10-digit phone number.');
    }
    if (!isset(FSBO_CITIES[$city])) {
        fsbo_fail('Please choose a town: Batavia, Geneva, or St. Charles.');
    }
    if (!$needs) {
        fsbo_fail('Please choose what you need help with.');
    }
    if (deals_guard_text(['n' => $name, 'd' => $dates, 'x' => $notes]) || submit_url_count($notes) > 0) {
        fsbo_fail('That request could not be sent. Please keep it friendly and remove any links.');
    }
    $isTest = preg_match('/^\s*(test:|\[test\])/i', $name . "\n" . $notes) || preg_match('/^\s*(test:|\[test\])/i', $notes) ? 1 : 0;
    $pdo->prepare('INSERT INTO fsbo_help (name, email, phone, city, needs, preferred_dates, notes, is_test, ip_hash, created_at) VALUES (?,?,?,?,?,?,?,?,?,?)')
        ->execute([$name, $email, $phone, $city, implode(',', $needs), $dates !== '' ? $dates : null, $notes !== '' ? $notes : null, $isTest, $ipHash, fsbo_ts()]);
    $hid = (int)$pdo->lastInsertId();
    legal_consent_record($pdo, 'fsbo-help', (string)$hid, $ipHash);
    if (function_exists('ntfy_submission')) { ntfy_submission('Photo/video help request', 'received', ['town' => ntfy_town_label((string)$city), 'title_keys' => [], 'url' => '/real-estate/']); }
    if (!$isTest) {
        fsbo_queue_webhook($pdo, 'fsbo.help_requested', $hid, 'fsbo_help', ['town' => $city]);
    }
    poll_json(['ok' => true, 'message' => 'Thanks! We got your request and will get back to you with a quote.']);
}

// ------------------------------------------------------------------ report
if ($action === 'report') {
    if (!poll_rate_limit($pdo, $ipKey . 'r', 8, 3600)) {
        fsbo_fail('You’ve sent several reports in a short time. Please wait a bit and try again.', 429);
    }
    $l = fsbo_listing_by_ref($pdo, strtolower(trim((string)($_POST['ref'] ?? ''))));
    if ($l && $l['status'] === 'published') {
        $pdo->prepare('INSERT IGNORE INTO fsbo_reports (listing_id, ip_hash, created_at) VALUES (?,?,?)')->execute([(int)$l['id'], $ipHash, fsbo_ts()]);
        $c = $pdo->prepare('SELECT COUNT(*) FROM fsbo_reports WHERE listing_id = ?');
        $c->execute([(int)$l['id']]);
        $n = (int)$c->fetchColumn();
        $pdo->prepare('UPDATE fsbo_listings SET report_count = ? WHERE id = ?')->execute([$n, (int)$l['id']]);
        if (function_exists('ntfy_submission')) { ntfy_submission('For Sale By Owner listing', 'reported', ['town' => ntfy_town_label((string)($l['city'] ?? '')), 'url' => '/real-estate/']); }
        if ($n >= 2) {
            fsbo_take_down($pdo, $l, 'held', 'reported by readers');
        }
    }
    poll_json(['ok' => true, 'message' => 'Thanks. We’ll review this listing and take it down if it doesn’t belong.']);
}

// ------------------------------------------------------------------ manage (secret link)
if ($action === 'manage') {
    $l = fsbo_need_listing_by_key($pdo);
    if (!poll_rate_limit($pdo, $ipKey . 'g', 60, 3600)) {
        fsbo_fail('Too many requests. Please wait a bit and try again.', 429);
    }
    $do = strtolower(trim((string)($_POST['do'] ?? '')));
    $st = (string)$l['status'];
    if ($do === 'sold') {
        if ($st !== 'published') {
            fsbo_fail('Only a live listing can be marked sold. You can remove it instead.', 409);
        }
        fsbo_take_down($pdo, $l, 'sold', 'marked sold by seller');
        poll_json(['ok' => true, 'status' => 'sold', 'message' => 'Congratulations! Your listing is marked Sold and is no longer on the board.']);
    }
    if ($do === 'remove') {
        if ($st === 'removed') {
            poll_json(['ok' => true, 'status' => 'removed', 'message' => 'Your listing is already removed.']);
        }
        fsbo_unpublish_files((string)$l['ref']);
        foreach (fsbo_media_rows($pdo, (int)$l['id']) as $m) {
            fsbo_delete_media_files((int)$l['id'], (int)$m['id']);
        }
        $pdo->prepare('DELETE FROM fsbo_media WHERE listing_id = ?')->execute([(int)$l['id']]);
        fsbo_set_status($pdo, (int)$l['id'], 'removed', 'removed by seller');
        fsbo_write_json($pdo);
        poll_json(['ok' => true, 'status' => 'removed', 'message' => 'Your listing was removed and its photos and videos were deleted.']);
    }
    if ($do === 'renew') {
        if ($st !== 'published') {
            fsbo_fail('Only a live listing can be renewed.', 409);
        }
        $now = poll_now();
        $pdo->prepare('UPDATE fsbo_listings SET expires_at = ?, renewed_count = renewed_count + 1, updated_at = ? WHERE id = ?')
            ->execute([fsbo_ts($now->modify('+' . FSBO_EXPIRE_DAYS . ' days')), fsbo_ts($now), (int)$l['id']]);
        fsbo_write_json($pdo);
        poll_json(['ok' => true, 'status' => 'published', 'message' => 'Renewed! Your listing now stays up for another ' . FSBO_EXPIRE_DAYS . ' days.']);
    }
    if ($do === 'reopen') {
        if ($st !== 'sold') {
            fsbo_fail('Only a listing marked Sold can be reopened.', 409);
        }
        if (!(int)$l['text_clean']) {
            fsbo_fail('This listing needs a review before it can go live again.', 409);
        }
        $ok = fsbo_publish($pdo, $l);
        if (!$ok) {
            fsbo_fail('This listing could not be reopened. Please contact us.', 409);
        }
        poll_json(['ok' => true, 'status' => 'published', 'message' => 'Your listing is back on the board.']);
    }
    fsbo_fail('Unknown action.');
}

fsbo_fail('Unknown action.');
