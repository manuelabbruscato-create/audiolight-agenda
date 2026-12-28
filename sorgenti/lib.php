<?php
date_default_timezone_set('Europe/Rome');
ini_set('display_errors', '0');
function cfg() {
  static $c; if ($c) return $c;
  $c = require __DIR__ . '/config.php';
  if (empty($c['db_name']) && empty($c['sqlite'])) foreach ([dirname(__DIR__), dirname(__DIR__, 2)] as $d) {
    if (!@is_readable("$d/wp-config.php")) continue;
    // Legge solo i quattro valori, senza eseguire il file di WordPress
    $t = token_get_all(file_get_contents("$d/wp-config.php")); $s = [];
    foreach ($t as $x) if (is_array($x)) {
      if ($x[0] === T_STRING && strtolower($x[1]) === 'define') $s = ['define'];
      elseif ($x[0] === T_CONSTANT_ENCAPSED_STRING && $s) {
        $q = $x[1][0]; $v = substr($x[1], 1, -1);
        $s[] = $q === "'" ? strtr($v, ['\\\\' => '\\', "\\'" => "'"]) : stripcslashes($v);
        if (count($s) === 3) { $k = ['DB_HOST' => 'db_host', 'DB_NAME' => 'db_name', 'DB_USER' => 'db_user', 'DB_PASSWORD' => 'db_pass'][$s[1]] ?? null; if ($k) $c[$k] = $s[2]; $s = []; }
      }
    }
    break;
  }
  return $c;
}
function setting($k) { return q('SELECT v FROM ag_set WHERE k=?', [$k])->fetchColumn(); }
function dsn($c) {
  $h = $c['db_host']; $x = '';
  if (preg_match('/^(.*?):(\d+)$/', $h, $m)) { $h = $m[1]; $x = ";port=$m[2]"; }
  elseif (preg_match('/^[^:]*:(\/.*)$/', $h, $m)) return "mysql:unix_socket=$m[1];dbname={$c['db_name']};charset=utf8mb4";
  return "mysql:host=$h$x;dbname={$c['db_name']};charset=utf8mb4";
}
function db() {
  static $d; if ($d) return $d;
  $c = cfg();
  $lite = !empty($c['sqlite']); // usato solo per le prove
  $d = $lite ? new PDO('sqlite:' . $c['sqlite'])
             : new PDO(dsn($c), $c['db_user'], $c['db_pass']);
  $d->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
  $d->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
  $d->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
  $id = $lite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'INT AUTO_INCREMENT PRIMARY KEY';
  $end = $lite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
  foreach ([
    "ag_users (id $id, name VARCHAR(60) NOT NULL, email VARCHAR(190) NOT NULL UNIQUE, pass VARCHAR(255) NOT NULL, role VARCHAR(10) NOT NULL, active INT NOT NULL, cal VARCHAR(64) NOT NULL UNIQUE)",
    "ag_events (id $id, company INT NOT NULL, owner INT NOT NULL, kind VARCHAR(5) NOT NULL, title VARCHAR(80) NOT NULL, day VARCHAR(10) NOT NULL, tfrom VARCHAR(5) NOT NULL, tto VARCHAR(5) NOT NULL, place VARCHAR(80) NOT NULL, note VARCHAR(400) NOT NULL, vis VARCHAR(6) NOT NULL, who TEXT NOT NULL)",
    "ag_sess (hash VARCHAR(64) PRIMARY KEY, uid INT NOT NULL, exp INT NOT NULL)",
    "ag_set (k VARCHAR(20) PRIMARY KEY, v VARCHAR(255) NOT NULL)",
    "ag_back (name VARCHAR(40) PRIMARY KEY, data " . ($lite ? 'TEXT' : 'MEDIUMTEXT') . " NOT NULL)",
    "ag_read (uid INT NOT NULL, ver VARCHAR(10) NOT NULL, ts INT NOT NULL)",
    "ag_fail (ip VARCHAR(45) NOT NULL, ts INT NOT NULL)",
  ] as $t) $d->exec("CREATE TABLE IF NOT EXISTS $t$end");
  return $d;
}
function q($sql, $p = []) { $s = db()->prepare($sql); $s->execute($p); return $s; }
// Email di servizio. Un invio non riuscito non blocca mai l'agenda
function post($to, $subj, $text) {
  if (!function_exists('mail') || !filter_var($to, FILTER_VALIDATE_EMAIL)) return false;
  $from = 'info@audiolight.it';
  $text .= "\n\nApri l'agenda: https://audiolight.it/gestione/\n\nMessaggio automatico dell'agenda Audiolight.";
  $h = "From: Agenda Audiolight <$from>\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\nAuto-Submitted: auto-generated";
  try { $ok = @mail($to, '=?UTF-8?B?' . base64_encode($subj) . '?=', chunk_split(base64_encode($text)), $h, "-f$from"); }
  catch (Throwable $e) { $ok = false; }
  if (!$ok) error_log('agenda: email non inviata');
  return $ok;
}
// Persona collegata, dal cookie di accesso
function me() {
  $t = $_COOKIE['agenda'] ?? ''; if (!is_string($t) || $t === '') return null;
  return q('SELECT u.* FROM ag_sess s JOIN ag_users u ON u.id=s.uid WHERE s.hash=? AND s.exp>? AND u.active=1', [hash('sha256', $t), time()])->fetch() ?: null;
}
// L'unico dipendente che può sbloccare le funzioni master, scelto da un master in Persone (0 = nessuno)
function switcher() { return (int)setting('switcher'); }
// true se la persona può usare ora le funzioni master
function boss($u, $reset = false) {
  static $b = []; if ($reset) $b = [];
  $id = (int)$u['id'];
  return $u['role'] === 'master' || ($b[$id] ??= switcher() === $id && setting('boost') === '1');
}
// Cosa vede la persona $u dell'impegno $e: 'full', 'busy' oppure null (niente)
function sees($e, $u) {
  $who = json_decode($e['who'], true);
  if ($e['kind'] !== 'ev' || $e['vis'] === 'all') return 'full';
  if ($e['company']) {
    if (boss($u) || in_array(0, $who, true) || in_array((int)$u['id'], $who, true)) return 'full';
    return $e['vis'] === 'busy' ? 'busy' : null;
  }
  if ((int)$e['owner'] === (int)$u['id']) return 'full';
  // 'gest' = chi gestisce l'agenda (master e amministratore). 'master' = voci vecchie, promesse ai soli master
  if ($e['vis'] === 'gest' && boss($u)) return 'full';
  return $e['vis'] === 'master' && $u['role'] === 'master' ? 'full' : 'busy';
}
