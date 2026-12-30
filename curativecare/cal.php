<?php
/* A calendar file with a daily exercise reminder, for phones that cannot take notifications.
   It knows only times and a last day: nothing about who asked for it. */
$t = isset($_GET['t']) && is_string($_GET['t']) ? array_slice(array_unique(explode('-', $_GET['t'])), 0, 3) : array();
$t = array_values(array_filter($t, function ($x) { return (bool) preg_match('/^([01]\d|2[0-3])[0-5]\d$/', $x); }));
$u = isset($_GET['u']) && is_string($_GET['u']) && preg_match('/^(20\d\d)(\d\d)(\d\d)$/', $_GET['u'], $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $_GET['u'] : '';
if (!$t || $u === '') { http_response_code(400); exit; }
$words = array(
    'en' => array('Physiotherapy exercises', 'Open your plan'),
    'hi' => array('फ़िज़ियोथेरेपी के व्यायाम', 'अपना प्लान खोलें'),
    'mr' => array('फिजिओथेरपीचे व्यायाम', 'तुमचा प्लॅन उघडा'),
);
$l = isset($_GET['l']) && is_string($_GET['l']) && isset($words[$_GET['l']]) ? $_GET['l'] : 'en';
$now = new DateTime('now', new DateTimeZone('Asia/Kolkata'));
$link = 'https://one8finserv.com/curativecare/?me';
$rows = array('BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Curative Care//Exercise reminders//EN', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH');
foreach ($t as $i => $x) {
    $d = clone $now;
    if ($now->format('Hi') >= $x) $d->modify('+1 day');
    $rows = array_merge($rows, array('BEGIN:VEVENT', 'UID:exercise-' . ($i + 1) . '@curativecare', 'SEQUENCE:' . (time() - 1700000000), 'DTSTAMP:' . gmdate('Ymd\THis\Z'),
        'DTSTART:' . $d->format('Ymd') . 'T' . $x . '00', 'DURATION:PT20M', 'RRULE:FREQ=DAILY;UNTIL=' . $u . 'T235959',
        'SUMMARY:' . $words[$l][0], 'DESCRIPTION:' . $words[$l][1] . ': ' . $link, 'URL:' . $link, 'TRANSP:TRANSPARENT',
        'BEGIN:VALARM', 'ACTION:DISPLAY', 'DESCRIPTION:' . $words[$l][0], 'TRIGGER:PT0M', 'END:VALARM', 'END:VEVENT'));
}
$rows[] = 'END:VCALENDAR';
$out = '';
foreach ($rows as $r) {
    // a line may hold 75 bytes at most, and must not be cut inside a letter
    $line = '';
    foreach (preg_split('//u', $r, -1, PREG_SPLIT_NO_EMPTY) as $c) {
        if (strlen($line) + strlen($c) > 74) { $out .= $line . "\r\n"; $line = ' '; }
        $line .= $c;
    }
    $out .= $line . "\r\n";
}
header('Content-Type: text/calendar; charset=utf-8');
header('Content-Disposition: inline; filename="exercise-reminders.ics"');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
echo $out;
