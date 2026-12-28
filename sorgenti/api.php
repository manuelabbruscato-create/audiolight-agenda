<?php
require __DIR__ . '/lib.php';
if (isset($_GET['sw'])) { // riceve le notifiche sul telefono anche ad agenda chiusa
  header('Content-Type: application/javascript; charset=utf-8'); header('Cache-Control: no-cache'); ?>
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', e => e.waitUntil(self.clients.claim()));
self.addEventListener('push', e => {
  let d = {}; try { d = e.data.json(); } catch {}
  e.waitUntil(self.registration.showNotification(d.t || 'Agenda Audiolight', { body: d.b || 'Ci sono novità in agenda', icon: 'icona-192.png', badge: 'icona-192.png' }));
});
self.addEventListener('notificationclick', e => {
  e.notification.close();
  e.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(l => { const w = l.find(c => c.url.startsWith(self.registration.scope)); if (w) { w.postMessage('novita'); return w.focus(); } return self.clients.openWindow('./#novita'); }));
});
<?php exit;
}
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
function out($x) { echo json_encode($x, JSON_UNESCAPED_UNICODE); exit; }
function bad($m) { out(['error' => $m]); }
set_exception_handler(function ($e) { error_log('agenda: ' . $e->getMessage()); http_response_code(500); bad('Errore del server. Controlla i dati del database.'); });

$local = in_array(explode(':', $_SERVER['HTTP_HOST'] ?? '')[0], ['localhost', '127.0.0.1'], true);
function cookie($v, $exp) { global $local; setcookie('agenda', $v, ['expires' => $exp, 'path' => rtrim(dirname($_SERVER['SCRIPT_NAME']), '/') . '/', 'secure' => !$local, 'httponly' => true, 'samesite' => 'Strict']); }
// Versione dell'informativa: cambiandola, tutti la rivedono al primo accesso
const INFO = '2026-12-26';
function waiting($u) { return ['wait' => true, 'name' => $u['name']]; }
function managers() { return q("SELECT id FROM ag_users WHERE active=1 AND (role='master' OR id=?)", [switcher()])->fetchAll(PDO::FETCH_COLUMN); }
// Avvisa chi è assegnato a un lavoro nuovo, cambiato o annullato. Niente avvisi per i giorni passati o per chi ha fatto la modifica
function jobnews($old, $new, $by) {
  $all = array_map('intval', q('SELECT id FROM ag_users WHERE active=1')->fetchAll(PDO::FETCH_COLUMN));
  $who = function ($e) use ($all) { if (!$e || !$e['company'] || $e['day'] < date('Y-m-d')) return []; $w = json_decode($e['who'], true); return in_array(0, $w, true) ? $all : array_intersect($w, $all); };
  $txt = function ($e) { $t = strtotime($e['day']); return $e['title'] . ', ' . ['dom', 'lun', 'mar', 'mer', 'gio', 'ven', 'sab'][date('w', $t)] . date(' j/n', $t) . " {$e['tfrom']}-{$e['tto']}" . ($e['place'] !== '' ? ", {$e['place']}" : ''); };
  $a = array_diff($who($old), [(int)$by]); $b = array_diff($who($new), [(int)$by]);
  if ($x = array_diff($b, $a)) notify($x, 'Nuovo lavoro assegnato', $txt($new), $new['day']);
  if ($x = array_diff($a, $b)) notify($x, $new ? 'Non sei più assegnato' : 'Lavoro annullato', $txt($old));
  $k = ['title', 'day', 'tfrom', 'tto', 'place', 'note'];
  if ($old && $new && ($x = array_intersect($a, $b)) && array_intersect_key($old, array_flip($k)) != array_intersect_key($new, array_flip($k))) notify($x, 'Lavoro modificato', $txt($new), $new['day']);
}
function readit($id) { if (!q('SELECT 1 FROM ag_read WHERE uid=? AND ver=?', [$id, INFO])->fetch()) q('INSERT INTO ag_read VALUES (?,?,?)', [$id, INFO, time()]); }
function state($u) {
  $m = boss($u); $ev = [];
  foreach (q('SELECT * FROM ag_events ORDER BY day,tfrom') as $e) {
    $v = sees($e, $u); if (!$v) continue;
    $can = $e['company'] ? $m : (int)$e['owner'] === (int)$u['id'];
    $x = ['id' => (int)$e['id'], 'company' => (int)$e['company'], 'kind' => $e['kind'], 'date' => $e['day'], 'from' => $e['tfrom'], 'to' => $e['tto'], 'who' => json_decode($e['who']), 'view' => $v, 'edit' => $can];
    if ($v === 'full') $x += ['title' => $e['title'], 'place' => $e['place'], 'note' => $e['note']];
    if ($can) $x['vis'] = $e['vis'];
    $ev[] = $x;
  }
  $int = fn($r) => ['id' => (int)$r['id']] + $r;
  $r = ['me' => ['id' => (int)$u['id'], 'name' => $u['name'], 'role' => $u['role'], 'cal' => $u['cal'], 'read' => (bool)q('SELECT 1 FROM ag_read WHERE uid=? AND ver=?', [$u['id'], INFO])->fetch(), 'master' => $m, 'can' => $u['role'] === 'dip' && switcher() === (int)$u['id']],
    'people' => array_map($int, q("SELECT id,name,role FROM ag_users WHERE active=1 ORDER BY role,name")->fetchAll()), 'events' => $ev];
  $r['owner'] = $m ? switcher() : 0;
  if (!$m) foreach ($r['people'] as &$p) unset($p['role']); // i dipendenti non ricevono i ruoli
  unset($p);
  $r['news'] = array_map(fn($n) => ['id' => (int)$n['id'], 'ts' => (int)$n['ts'], 'seen' => (int)$n['seen']] + $n, q('SELECT id,ts,title,body,link,seen FROM ag_news WHERE uid=? ORDER BY id DESC LIMIT 50', [$u['id']])->fetchAll());
  $r['upd'] = canupdate($u);
  if ($m) $r['ver'] = json_decode((string)@file_get_contents(__DIR__ . '/versione.json'), true)['versione'] ?? '';
  if ($m) $r['users'] = array_map($int, q('SELECT id,name,email,role,active FROM ag_users ORDER BY active,role DESC,name')->fetchAll());
  return $r;
}

if (isset($_GET['novita'])) { checknew(60); out(['ok' => true]); } // lo chiama GitHub dopo un caricamento: fa solo controllare
if (isset($_GET['backup'])) {
  $u = me(); if (!$u || !boss($u)) { http_response_code(403); bad('Non consentito.'); }
  header('Content-Disposition: attachment; filename="agenda-' . date('Y-m-d') . '.json"');
  out(['data' => date('c'), 'account' => q('SELECT id,name,email,role,active FROM ag_users')->fetchAll(), 'impegni' => q('SELECT * FROM ag_events')->fetchAll()]);
}
// L'intestazione personalizzata blocca le richieste inviate da altri siti
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['HTTP_X_AGENDA'] ?? '') !== '1') { http_response_code(400); bad('Richiesta non valida.'); }
$in = json_decode(file_get_contents('php://input'), true);
if (!is_array($in)) bad('Richiesta non valida.');
$s = fn($k, $n = 200) => is_string($in[$k] ?? null) ? mb_substr(trim($in[$k]), 0, $n) : '';
$pw = is_string($in['pass'] ?? null) ? $in['pass'] : '';
$a = $s('a'); $id = (int)($in['id'] ?? 0); $ip = $_SERVER['REMOTE_ADDR'] ?? '';

const KEEP = 400 * 86400; // durata massima ammessa dai browser, si rinnova usando l'agenda
function codes($d, $m) {
  if (mb_strlen($d) < 8 || mb_strlen($m) < 8) bad('I codici devono avere almeno 8 caratteri.');
  if (hash_equals($d, $m)) bad('I due codici devono essere diversi.');
  foreach (['dip' => $d, 'master' => $m] as $k => $v) { q('DELETE FROM ag_set WHERE k=?', [$k]); q('INSERT INTO ag_set VALUES (?,?)', [$k, password_hash($v, PASSWORD_DEFAULT)]); }
}
$ready = (bool)setting('master');
if (!$ready && $a !== 'setup') out(['setup' => true]);
if ($ready && $a === 'setup') bad('L\'agenda è già configurata.');
if (in_array($a, ['login', 'register', 'setup'], true)) {
  q('DELETE FROM ag_fail WHERE ts<?', [time() - 900]);
  if (q('SELECT COUNT(*) FROM ag_fail WHERE ip=?', [$ip])->fetchColumn() >= 10) bad('Troppi tentativi. Riprova tra 15 minuti.');
  $miss = function ($m) use ($ip) { q('INSERT INTO ag_fail VALUES (?,?)', [$ip, time()]); bad($m); };
  $mail = mb_strtolower($s('email', 190));
  if ($a !== 'login') {
    $code = $s('code'); $name = $s('name', 60);
    if ($a === 'setup') {
      $key = (string)(cfg()['chiave_installazione'] ?? '');
      if (strlen($key) < 8 || !hash_equals($key, $code)) $miss('Chiave di installazione non valida.');
      $role = 'master';
    } else {
      $role = password_verify($code, setting('master')) ? 'master' : (password_verify($code, setting('dip')) ? 'dip' : null);
      if (!$role) $miss('Codice di accesso non valido.');
    }
    if (empty($in['pr'])) bad('Leggi l\'informativa e metti la spunta per continuare.');
    if ($name === '') bad('Scrivi nome e cognome.');
    if (!filter_var($mail, FILTER_VALIDATE_EMAIL)) bad('Controlla l\'indirizzo email.');
    if (strlen($pw) < 8 || strlen($pw) > 72) bad('La password deve avere tra 8 e 72 caratteri.');
    if (q('SELECT 1 FROM ag_users WHERE email=?', [$mail])->fetch()) bad('Questa email è già registrata.');
    if ($a === 'setup') codes($s('codeD', 60), $s('codeM', 60));
    // Il primo master non ha nessuno che possa approvarlo: entra subito
    $first = $a === 'setup';
    q('INSERT INTO ag_users (name,email,pass,role,active,cal) VALUES (?,?,?,?,?,?)', [$name, $mail, password_hash($pw, PASSWORD_DEFAULT), $role, $first ? 1 : 0, bin2hex(random_bytes(24))]);
    readit((int)q('SELECT id FROM ag_users WHERE email=?', [$mail])->fetchColumn());
    if (!$first) notify(managers(), 'Account da approvare', $name . ' chiede di entrare come ' . ($role === 'master' ? 'MASTER' : 'dipendente') . '.', 'persone');
    // Resta collegato in attesa: appena approvato entra da solo
  }
  $u = q('SELECT * FROM ag_users WHERE email=?', [$mail])->fetch();
  $ok = password_verify($pw, $u['pass'] ?? '$2y$10$wH8yT8Yk0q8m1dH0m2l2uO0m0m0m0m0m0m0m0m0m0m0m0m0m0m0m0');
  if (!$u || !$ok) $miss('Email o password non corretti.');
  $t = bin2hex(random_bytes(32)); $exp = time() + KEEP;
  q('DELETE FROM ag_sess WHERE exp<?', [time()]);
  q('INSERT INTO ag_sess VALUES (?,?,?)', [hash('sha256', $t), $u['id'], $exp]);
  cookie($t, $exp);
  if (!$u['active']) out(waiting($u));
  out(state($u));
}
$u = me();
if (!$u) { // account non ancora approvato: può solo aspettare, attivare le notifiche o uscire
  $u = me(0); if (!$u) out(['login' => true]);
  if (!in_array($a, ['pushkey', 'pushon', 'pushoff', 'pushtest', 'logout'], true)) out(waiting($u));
}
$m = boss($u);
switch ($a) {
  case 'state':
    checknew();
    // Rinnova l'accesso al massimo una volta al giorno
    $h = hash('sha256', $_COOKIE['agenda']); $exp = time() + KEEP;
    if (q('UPDATE ag_sess SET exp=? WHERE hash=? AND exp<?', [$exp, $h, $exp - 86400])->rowCount()) cookie($_COOKIE['agenda'], $exp);
    break;
  case 'logout':
    q('DELETE FROM ag_sess WHERE hash=?', [hash('sha256', $_COOKIE['agenda'])]); cookie('', 1); out(['login' => true]);
  case 'read': readit((int)$u['id']); break;
  case 'boost':
    if ($u['role'] !== 'dip' || switcher() !== (int)$u['id']) bad('Non consentito.');
    q("DELETE FROM ag_set WHERE k='boost'");
    if (!empty($in['on'])) q("INSERT INTO ag_set VALUES ('boost','1')");
    break;
  case 'save': case 'del':
    $old = $id ? q('SELECT * FROM ag_events WHERE id=?', [$id])->fetch() : null;
    if (($id || $a === 'del') && (!$old || ($old['company'] ? !$m : (int)$old['owner'] !== (int)$u['id']))) bad('Non puoi modificare questo impegno.');
    if ($a === 'del') { q('DELETE FROM ag_events WHERE id=?', [$id]); jobnews($old, null, $u['id']); break; }
    $co = $old ? (bool)$old['company'] : $m; // un impegno personale resta personale anche dopo il cambio di ruolo
    $kind = $co ? 'ev' : $s('kind'); $vis = $kind === 'ev' ? $s('vis') : 'all'; $day = $s('date');
    if (!in_array($kind, ['ev', 'avail', 'off'], true) || !in_array($vis, $co ? ['all', 'busy', 'hidden'] : ['all', 'gest', 'busy'], true)) bad('Scelta non valida.');
    if (!preg_match('/^(\d{4})-(\d\d)-(\d\d)$/', $day, $d) || !checkdate($d[2], $d[3], $d[1])) bad('Giorno non valido.');
    foreach (['from', 'to'] as $k) if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $s($k))) bad('Orario non valido.');
    $title = $kind === 'ev' ? $s('title', 80) : ''; if ($kind === 'ev' && $title === '') bad('Scrivi un titolo.');
    $who = [(int)$u['id']];
    if ($co) {
      $who = array_values(array_unique(array_map('intval', is_array($in['who'] ?? null) ? array_filter($in['who'], 'is_scalar') : [])));
      if (in_array(0, $who, true)) $who = [0]; // 0 = tutti
      else $who = array_values(array_intersect($who, array_map('intval', q("SELECT id FROM ag_users WHERE active=1")->fetchAll(PDO::FETCH_COLUMN))));
      if (!$who) bad('Scegli almeno una persona.');
    }
    $v = [$kind, $title, $day, $s('from'), $s('to'), $kind === 'ev' ? $s('place', 80) : '', $s('note', 400), $vis, json_encode($who)];
    if ($old) q('UPDATE ag_events SET kind=?,title=?,day=?,tfrom=?,tto=?,place=?,note=?,vis=?,who=? WHERE id=?', [...$v, $id]);
    else q('INSERT INTO ag_events (kind,title,day,tfrom,tto,place,note,vis,who,company,owner) VALUES (?,?,?,?,?,?,?,?,?,?,?)', [...$v, $co ? 1 : 0, $u['id']]);
    jobnews($old, array_combine(['kind', 'title', 'day', 'tfrom', 'tto', 'place', 'note', 'vis', 'who'], $v) + ['company' => $co ? 1 : 0], $u['id']);
    break;
  case 'codes':
    if (!$m) bad('Solo un master può farlo.');
    codes($s('codeD', 60), $s('codeM', 60)); break;
  case 'switcher':
    if (!$m) bad('Solo un master può farlo.');
    if ($id && !q("SELECT 1 FROM ag_users WHERE id=? AND active=1 AND role='dip'", [$id])->fetch()) bad('Account non trovato.');
    q("DELETE FROM ag_set WHERE k IN ('switcher','boost')");
    if ($id) q('INSERT INTO ag_set VALUES (?,?)', ['switcher', $id]);
    break;
  case 'seen': q('UPDATE ag_news SET seen=1 WHERE uid=? AND id<=?', [$u['id'], $id]); break;
  case 'newsdel': $id ? q('DELETE FROM ag_news WHERE uid=? AND id=?', [$u['id'], $id]) : q('DELETE FROM ag_news WHERE uid=?', [$u['id']]); break;
  case 'pushon':
    $k = $s('p256dh', 100); $h = $s('auth', 40); $e = $s('endpoint', 1000);
    if (!pushok($e) || strlen(unb64($k)) !== 65 || unb64($k)[0] !== "\x04" || strlen(unb64($h)) !== 16) bad('Questo browser non supporta le notifiche.');
    q('DELETE FROM ag_push WHERE id=?', [hash('sha256', $e)]);
    if (q('SELECT COUNT(*) FROM ag_push WHERE uid=?', [$u['id']])->fetchColumn() >= 10) bad('Hai già attivato le notifiche su troppi dispositivi.');
    q('INSERT INTO ag_push VALUES (?,?,?,?,?)', [hash('sha256', $e), $u['id'], $e, $k, $h]); out(['ok' => true]);
  case 'pushoff': q('DELETE FROM ag_push WHERE id=? AND uid=?', [hash('sha256', $s('endpoint', 1000)), $u['id']]); out(['ok' => true]);
  case 'pushkey': out(['key' => vapid()[1]]);
  case 'pushtest':
    if ((int)setting('pt' . $u['id']) > time() - 10) bad('Aspetta qualche secondo.');
    q('DELETE FROM ag_set WHERE k=?', ['pt' . $u['id']]); q('INSERT INTO ag_set VALUES (?,?)', ['pt' . $u['id'], (string)time()]);
    [$ok, $n] = pushnow([$u['id']], 'Agenda Audiolight', 'Le notifiche funzionano.');
    if (!$ok) bad($n ? 'Il server non riesce a inviare la notifica.' : 'Attiva prima le notifiche su questo telefono.');
    out(['ok' => true]);
  case 'approve': case 'remove':  case 'approve': case 'remove':
    if (!$m) bad('Solo un master può farlo.');
    if ($a === 'approve') {
      if (q('UPDATE ag_users SET active=1 WHERE id=? AND active=0', [$id])->rowCount()) notify([$id], 'Account approvato', 'Benvenuto! Apri l\'agenda per vedere i tuoi lavori.');
      break;
    }
    if ($id === (int)$u['id']) bad('Non puoi eliminare il tuo account.');
    if (q("SELECT 1 FROM ag_users WHERE id=? AND role='master' AND active=1", [$id])->fetch() && !q("SELECT 1 FROM ag_users WHERE id<>? AND role='master' AND active=1", [$id])->fetch()) bad('Deve restare almeno un master.');
    db()->beginTransaction();
    q('DELETE FROM ag_sess WHERE uid=?', [$id]);
    q('DELETE FROM ag_read WHERE uid=?', [$id]);
    q('DELETE FROM ag_push WHERE uid=?', [$id]);
    q('DELETE FROM ag_news WHERE uid=?', [$id]);
    q('DELETE FROM ag_events WHERE company=0 AND owner=?', [$id]);
    foreach (q('SELECT id,who FROM ag_events WHERE company=1')->fetchAll() as $e) {
      $w = json_decode($e['who'], true);
      if ($id && in_array($id, $w, true)) q('UPDATE ag_events SET who=? WHERE id=?', [json_encode(array_values(array_diff($w, [$id]))), $e['id']]);
    }
    if (switcher() === $id) q("DELETE FROM ag_set WHERE k IN ('switcher','boost')");
    q('DELETE FROM ag_users WHERE id=?', [$id]);
    db()->commit(); break;
  default: bad('Richiesta non valida.');
}
boss($u, true);
out(state($u));
