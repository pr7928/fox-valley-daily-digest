<?php
// Add to My Calendar: one event from data/events.json as a downloadable .ics file.
// Works with Apple Calendar (iOS and Mac), Outlook, and Google Calendar import.
// GET ?id=e0123456789  (read-only; no input is written anywhere)

function ics_escape($s) {
    $s = str_replace(["\r\n", "\r"], "\n", (string)$s);
    $s = str_replace(["\\", ";", ",", "\n"], ["\\\\", "\\;", "\\,", "\\n"], $s);
    return $s;
}
function ics_fold($line) {
    // Fold at 75 octets without splitting a UTF-8 character.
    $out = '';
    while (strlen($line) > 75) {
        $cut = 75;
        while ($cut > 0 && (ord($line[$cut]) & 0xC0) === 0x80) { $cut--; }
        $out .= substr($line, 0, $cut) . "\r\n ";
        $line = substr($line, $cut);
        // continuation lines carry a leading space, so they can hold 74 octets
        while (strlen($line) > 74) {
            $cut = 74;
            while ($cut > 0 && (ord($line[$cut]) & 0xC0) === 0x80) { $cut--; }
            $out .= substr($line, 0, $cut) . "\r\n ";
            $line = substr($line, $cut);
        }
    }
    return $out . $line . "\r\n";
}
function local_parts($iso) {
    // "2026-12-05T10:00:00-06:00" -> [Y,m,d,H,i] as written (America/Chicago wall time)
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})/', (string)$iso, $m)) { return null; }
    return [$m[1], $m[2], $m[3], $m[4], $m[5]];
}

$id = preg_replace('/[^a-z0-9]/i', '', (string)($_GET['id'] ?? ''));
$file = __DIR__ . '/../data/events.json';
$data = is_file($file) ? json_decode(file_get_contents($file), true) : null;
$ev = null;
if ($id === '') {
    header('Content-Type: text/plain; charset=utf-8');
    echo "Fox Valley Daily Digest event calendar. Use ?id=EVENT_ID from the Events Map and Calendar page.";
    exit;
}
if ($id !== '' && is_array($data) && isset($data['events'])) {
    foreach ($data['events'] as $e) { if (($e['id'] ?? '') === $id) { $ev = $e; break; } }
}
// Reader-submitted events (id c12) live in data/community.json, not events.json.
if (!$ev && preg_match('/^c([0-9]+)$/i', $id, $m)) {
    require_once __DIR__ . '/submit-lib.php';
    $cid = (int)$m[1];
    $cj = is_file(submit_json_path()) ? json_decode((string)file_get_contents(submit_json_path()), true) : null;
    $found = null;
    foreach (($cj['items'] ?? []) as $it) {
        if (is_array($it) && (int)($it['id'] ?? 0) === $cid && ($it['kind'] ?? '') === 'event') {
            $found = $it;
            break;
        }
    }
    if ($found) {
        if (!isset($found['lat'])) {
            $rows = submit_attach_geo([$found], false);
            $found = $rows[0] ?? $found;
        }
        $ev = submit_map_event($found);
    }
}
if (!$ev) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo "That event is no longer listed.";
    exit;
}

$s = local_parts($ev['start']);
$lines = [];
$lines[] = 'BEGIN:VCALENDAR';
$lines[] = 'VERSION:2.0';
$lines[] = 'PRODID:-//Fox Valley Daily Digest//Events Map and Calendar//EN';
$lines[] = 'CALSCALE:GREGORIAN';
$lines[] = 'METHOD:PUBLISH';
$lines[] = 'X-WR-TIMEZONE:America/Chicago';
foreach (['BEGIN:VTIMEZONE', 'TZID:America/Chicago',
          'BEGIN:DAYLIGHT', 'TZOFFSETFROM:-0600', 'TZOFFSETTO:-0500', 'TZNAME:CDT', 'DTSTART:19700308T020000', 'RRULE:FREQ=YEARLY;BYMONTH=3;BYDAY=2SU', 'END:DAYLIGHT',
          'BEGIN:STANDARD', 'TZOFFSETFROM:-0500', 'TZOFFSETTO:-0600', 'TZNAME:CST', 'DTSTART:19701101T020000', 'RRULE:FREQ=YEARLY;BYMONTH=11;BYDAY=1SU', 'END:STANDARD',
          'END:VTIMEZONE'] as $l) { $lines[] = $l; }
$lines[] = 'BEGIN:VEVENT';
$lines[] = 'UID:' . $ev['id'] . '@foxvalleydailydigest.com';
$lines[] = 'DTSTAMP:' . gmdate('Ymd\THis\Z');
$lines[] = 'SEQUENCE:0';
if (!empty($ev['all_day'])) {
    $d1 = $s[0] . $s[1] . $s[2];
    $endIso = $ev['end'] ?? null;
    $e = $endIso ? local_parts($endIso) : null;
    $d2src = $e ? ($e[0] . '-' . $e[1] . '-' . $e[2]) : ($s[0] . '-' . $s[1] . '-' . $s[2]);
    $d2 = date('Ymd', strtotime($d2src . ' +1 day'));   // DTEND is exclusive for all-day events
    $lines[] = 'DTSTART;VALUE=DATE:' . $d1;
    $lines[] = 'DTEND;VALUE=DATE:' . $d2;
} else {
    $lines[] = 'DTSTART;TZID=America/Chicago:' . $s[0] . $s[1] . $s[2] . 'T' . $s[3] . $s[4] . '00';
    $e = !empty($ev['end']) ? local_parts($ev['end']) : null;
    if ($e) {
        $lines[] = 'DTEND;TZID=America/Chicago:' . $e[0] . $e[1] . $e[2] . 'T' . $e[3] . $e[4] . '00';
    } else {
        $t = mktime((int)$s[3] + 1, (int)$s[4], 0, (int)$s[1], (int)$s[2], (int)$s[0]);   // no end listed: one hour
        $lines[] = 'DTEND;TZID=America/Chicago:' . date('Ymd\THis', $t);
    }
}
$lines[] = 'SUMMARY:' . ics_escape($ev['title']);
$loc = trim(($ev['venue'] ?? '') . (!empty($ev['address']) ? ', ' . $ev['address'] : ''));
if ($loc !== '') { $lines[] = 'LOCATION:' . ics_escape($loc); }
if (isset($ev['lat']) && $ev['lat'] !== null && isset($ev['lng']) && $ev['lng'] !== null) {
    $lines[] = 'GEO:' . number_format((float)$ev['lat'], 6, '.', '') . ';' . number_format((float)$ev['lng'], 6, '.', '');
}
$desc = trim((string)($ev['description'] ?? ''));
$desc .= ($desc !== '' ? "\n\n" : '') . 'Listed by the Fox Valley Daily Digest. Confirm details with the organizer before you go.';
if (!empty($ev['url'])) { $lines[] = 'URL:' . $ev['url']; $desc .= "\nDetails: " . $ev['url']; }
$lines[] = 'DESCRIPTION:' . ics_escape($desc);
if (!empty($ev['category'])) { $lines[] = 'CATEGORIES:' . ics_escape($ev['category']); }
$lines[] = 'END:VEVENT';
$lines[] = 'END:VCALENDAR';

$body = '';
foreach ($lines as $l) { $body .= ics_fold($l); }

$name = 'fox-valley-event-' . $ev['id'] . '.ics';
header('Content-Type: text/calendar; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $name . '"');
header('Cache-Control: no-cache, must-revalidate');
header('X-Content-Type-Options: nosniff');
echo $body;
