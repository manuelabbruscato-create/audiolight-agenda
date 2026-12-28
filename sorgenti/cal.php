<?php
// Calendario in sola lettura per iPhone e Google Calendar, con link segreto personale
require __DIR__ . '/lib.php';
$t = $_GET['t'] ?? '';
$u = is_string($t) && preg_match('/^[0-9a-f]{48}$/', $t) ? q('SELECT * FROM ag_users WHERE cal=? AND active=1', [$t])->fetch() : null;
if (!$u) { http_response_code(404); exit; }
checknew();
header('Content-Type: text/calendar; charset=utf-8'); header('Cache-Control: no-store');
$esc = fn($s) => str_replace(["\\", ";", ",", "\r\n", "\n", "\r"], ["\\\\", "\\;", "\\,", "\\n", "\\n", ''], $s);
$L = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Agenda aziendale//IT', 'X-WR-CALNAME:Agenda aziendale', 'REFRESH-INTERVAL;VALUE=DURATION:PT1H', 'X-PUBLISHED-TTL:PT1H'];
$utc = fn($d) => $d->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z');
$names = array_column(q('SELECT id,name FROM ag_users')->fetchAll(), 'name', 'id');
foreach (q('SELECT * FROM ag_events ORDER BY day,tfrom') as $e) {
  $who = json_decode($e['who'], true); $v = sees($e, $u);
  // Il dipendente riceve i propri impegni e quelli assegnati a lui, il master tutti
  if (!$v || (!boss($u) && !in_array(0, $who, true) && !in_array((int)$u['id'], $who, true))) continue;
  $a = new DateTimeImmutable("{$e['day']} {$e['tfrom']}"); $b = new DateTimeImmutable("{$e['day']} {$e['tto']}");
  if ($b <= $a) $b = $b->modify('+1 day');
  $n = $e['kind'] === 'avail' ? 'Disponibile' : ($e['kind'] === 'off' ? 'Non disponibile' : ($v === 'busy' ? 'Occupato' : $e['title']));
  if (boss($u) && !$e['company']) $n = ($names[$e['owner']] ?? '') . ': ' . $n;
  array_push($L, 'BEGIN:VEVENT', "UID:agenda-{$e['id']}@" . ($_SERVER['SERVER_NAME'] ?? 'agenda'), 'DTSTAMP:' . gmdate('Ymd\THis\Z'), 'DTSTART:' . $utc($a), 'DTEND:' . $utc($b), 'SUMMARY:' . $esc($n));
  if ($v === 'full' && $e['place'] !== '') $L[] = 'LOCATION:' . $esc($e['place']);
  if ($v === 'full' && $e['note'] !== '') $L[] = 'DESCRIPTION:' . $esc($e['note']);
  if ($e['kind'] === 'avail') $L[] = 'TRANSP:TRANSPARENT';
  $L[] = 'END:VEVENT';
}
$L[] = 'END:VCALENDAR';
// Righe di massimo 75 byte senza spezzare le lettere accentate
foreach ($L as $l) { while (strlen($l) > 73) { $p = mb_strcut($l, 0, 73, 'UTF-8'); echo $p, "\r\n"; $l = ' ' . substr($l, strlen($p)); } echo $l, "\r\n"; }
