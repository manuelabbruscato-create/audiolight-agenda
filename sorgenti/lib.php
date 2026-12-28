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
    "ag_push (id VARCHAR(64) PRIMARY KEY, uid INT NOT NULL, endpoint TEXT NOT NULL, p256dh VARCHAR(100) NOT NULL, auth VARCHAR(40) NOT NULL)",
    "ag_news (id $id, uid INT NOT NULL, ts INT NOT NULL, title VARCHAR(120) NOT NULL, body VARCHAR(400) NOT NULL, link VARCHAR(10) NOT NULL, seen INT NOT NULL)",
    "ag_fail (ip VARCHAR(45) NOT NULL, ts INT NOT NULL)",
  ] as $t) $d->exec("CREATE TABLE IF NOT EXISTS $t$end");
  return $d;
}
function q($sql, $p = []) { $s = db()->prepare($sql); $s->execute($p); return $s; }
// ---- Notifiche push (standard Web Push: VAPID e cifratura aes128gcm) ----
function b64($x) { return rtrim(strtr(base64_encode($x), '+/', '-_'), '='); }
function unb64($x) { return (string)base64_decode(strtr($x, '-_', '+/')); }
function ecpriv($d, $pub) { return "-----BEGIN EC PRIVATE KEY-----\n" . chunk_split(base64_encode(hex2bin('30770201010420') . $d . hex2bin('a00a06082a8648ce3d030107a144034200') . $pub), 64, "\n") . '-----END EC PRIVATE KEY-----'; }
function ecpub($pub) { return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode(hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $pub), 64, "\n") . '-----END PUBLIC KEY-----'; }
function eckey() {
  $k = openssl_pkey_get_details(openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]))['ec'];
  $p = fn($x) => str_pad($x, 32, "\0", STR_PAD_LEFT);
  return [$p($k['d']), "\x04" . $p($k['x']) . $p($k['y'])];
}
// Chiavi del sito, create una volta sola
function vapid() {
  $v = setting('vapid');
  if (!$v) { [$d, $p] = eckey(); $v = b64($d) . ':' . b64($p); q("INSERT INTO ag_set VALUES ('vapid',?)", [$v]); }
  return explode(':', $v);
}
function pushok($u) {
  if (!empty(cfg()['prova_push']) && strpos($u, 'http://localhost:8096/') === 0) return true;
  $x = parse_url($u); $h = strtolower($x['host'] ?? '');
  return ($x['scheme'] ?? '') === 'https' && !isset($x['port']) && !isset($x['user']) && preg_match('/^(fcm\.googleapis\.com|([a-z0-9-]+\.)*push\.apple\.com|updates\.push\.services\.mozilla\.com|([a-z0-9-]+\.)+notify\.windows\.com)$/D', $h) === 1;
}
function sealed($text, $p256dh, $auth) {
  [$d, $pub] = eckey(); $ua = unb64($p256dh); $salt = random_bytes(16);
  $sec = openssl_pkey_derive(openssl_pkey_get_public(ecpub($ua)), openssl_pkey_get_private(ecpriv($d, $pub)), 32);
  $ikm = hash_hkdf('sha256', $sec, 32, "WebPush: info\0" . $ua . $pub, unb64($auth));
  $c = openssl_encrypt($text . "\x02", 'aes-128-gcm', hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt), OPENSSL_RAW_DATA, hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt), $tag);
  return $salt . pack('N', 4096) . chr(65) . $pub . $c . $tag;
}
function pushreq($sub, $text) {
  [$d, $pub] = vapid(); $x = parse_url($sub['endpoint']);
  $aud = $x['scheme'] . '://' . $x['host'] . (isset($x['port']) ? ':' . $x['port'] : '');
  $j = b64('{"typ":"JWT","alg":"ES256"}') . '.' . b64(json_encode(['aud' => $aud, 'exp' => time() + 43200, 'sub' => 'https://audiolight.it/gestione/'], JSON_UNESCAPED_SLASHES));
  openssl_sign($j, $der, ecpriv(unb64($d), unb64($pub)), OPENSSL_ALGO_SHA256);
  $rl = ord($der[3]); $R = substr($der, 4, $rl); $S = substr($der, 6 + $rl, ord($der[5 + $rl]));
  $f = fn($n) => str_pad(ltrim($n, "\0"), 32, "\0", STR_PAD_LEFT);
  $c = curl_init($sub['endpoint']);
  curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => sealed($text, $sub['p256dh'], $sub['auth']), CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 12, CURLOPT_CONNECTTIMEOUT => 6, CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_HTTPHEADER => ['Content-Type: application/octet-stream', 'Content-Encoding: aes128gcm', 'TTL: 86400', 'Urgency: high', 'Expect:', "Authorization: vapid t=$j." . b64($f($R) . $f($S)) . ", k=$pub"]]);
  return $c;
}
// Invia a tutti i dispositivi di queste persone. Restituisce [riusciti, provati]
function pushnow($ids, $title, $body) {
  $ids = array_values(array_unique(array_map('intval', $ids))); if (!$ids || !function_exists('curl_multi_init') || !function_exists('openssl_pkey_derive')) return [0, 0];
  $text = json_encode(['t' => mb_strimwidth($title, 0, 80, '…'), 'b' => mb_strimwidth($body, 0, 240, '…')], JSON_UNESCAPED_UNICODE);
  $m = curl_multi_init(); $all = []; $ok = 0;
  foreach (q('SELECT * FROM ag_push WHERE uid IN (' . implode(',', $ids) . ')')->fetchAll() as $s) if (pushok($s['endpoint'])) { $c = pushreq($s, $text); curl_multi_add_handle($m, $c); $all[] = [$c, $s['id']]; }
  do { $st = curl_multi_exec($m, $run); if ($run) curl_multi_select($m, 1); } while ($run && $st === CURLM_OK);
  foreach ($all as [$c, $id]) {
    $h = curl_getinfo($c, CURLINFO_RESPONSE_CODE);
    if ($h >= 200 && $h < 300) $ok++; elseif ($h === 404 || $h === 410) q('DELETE FROM ag_push WHERE id=?', [$id]); else error_log("agenda: notifica non inviata ($h)");
  }
  return [$ok, count($all)];
}
// Come sopra, ma dopo aver risposto alla persona, così l'agenda non rallenta
// $link: il giorno da aprire, 'persone' oppure niente. Ogni avviso resta nell'elenco Notifiche per 60 giorni
function notify($ids, $title, $body, $link = '') {
  q('DELETE FROM ag_news WHERE ts<?', [time() - 60 * 86400]);
  foreach (array_unique(array_map('intval', $ids)) as $i) q('INSERT INTO ag_news (uid,ts,title,body,link,seen) VALUES (?,?,?,?,?,0)', [$i, time(), mb_substr($title, 0, 120), mb_substr($body, 0, 400), $link]);
  register_shutdown_function(function () use ($ids, $title, $body) {
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
    try { pushnow($ids, $title, $body); } catch (Throwable $e) { error_log('agenda: ' . $e->getMessage()); }
  });
}
// Persona collegata, dal cookie di accesso
function me($active = 1) {
  $t = $_COOKIE['agenda'] ?? ''; if (!is_string($t) || $t === '') return null;
  return q('SELECT u.* FROM ag_sess s JOIN ag_users u ON u.id=s.uid WHERE s.hash=? AND s.exp>? AND u.active=?', [hash('sha256', $t), time(), $active])->fetch() ?: null;
}
// L'unico dipendente che può sbloccare le funzioni master, scelto da un master in Persone (0 = nessuno)
function switcher() { return (int)setting('switcher'); }
// true se la persona può usare ora le funzioni master
function boss($u, $reset = false) {
  static $b = []; if ($reset) $b = [];
  $id = (int)$u['id'];
  return $u['role'] === 'master' || ($b[$id] ??= switcher() === $id && setting('boost') === '1');
}
// Aggiornamenti: solo l'amministratore scelto in Persone. Finché non c'è, li può fare un master
function canupdate($u) { $s = switcher(); return $s ? $s === (int)$u['id'] : $u['role'] === 'master'; }
// Unico posto da cui il sito scarica gli aggiornamenti
const REPO = 'manuelabbruscato-create/audiolight-agenda';
// Scarica un file da GitHub. false se non riesce
function gh($repo, $file, $max) {
  $url = (cfg()['prova_github'] ?? 'https://raw.githubusercontent.com') . "/$repo/main/$file?t=" . time();
  if (function_exists('curl_init')) {
    $d = ''; $c = curl_init($url);
    curl_setopt_array($c, [CURLOPT_TIMEOUT => 25, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_FOLLOWLOCATION => false, CURLOPT_USERAGENT => 'audiolight-agenda',
      CURLOPT_WRITEFUNCTION => function ($c, $x) use (&$d, $max) { $d .= $x; return strlen($d) > $max ? 0 : strlen($x); }]);
    $ok = curl_exec($c); return $ok && curl_getinfo($c, CURLINFO_RESPONSE_CODE) === 200 ? $d : false;
  }
  if (!ini_get('allow_url_fopen')) return false;
  $d = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 25, 'follow_location' => 0, 'user_agent' => 'audiolight-agenda']]), 0, $max + 1);
  return $d === false || strlen($d) > $max ? false : $d;
}
// Guarda se su GitHub c'è una versione più nuova e avvisa, una volta sola, chi può installarla. Lavora dopo la risposta
function checknew($every = 600) {
  if ((int)setting('chk') > time() - $every) return;
  q("DELETE FROM ag_set WHERE k='chk'"); q("INSERT INTO ag_set VALUES ('chk',?)", [(string)time()]);
  register_shutdown_function(function () {
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
    try {
      $n = json_decode((string)gh(REPO, 'sorgenti/versione.json', 20000), true); $v = is_array($n) && is_string($n['versione'] ?? null) ? $n['versione'] : '';
      $mine = json_decode((string)@file_get_contents(__DIR__ . '/versione.json'), true)['versione'] ?? '0';
      if (!preg_match('/^[0-9.-]{6,20}$/D', $v) || version_compare($v, $mine, '<=') || setting('avviso') === $v) return;
      q("DELETE FROM ag_set WHERE k='avviso'"); q("INSERT INTO ag_set VALUES ('avviso',?)", [$v]);
      q("DELETE FROM ag_news WHERE link='aggiorna'");
      $to = switcher() ? [switcher()] : q("SELECT id FROM ag_users WHERE active=1 AND role='master'")->fetchAll(PDO::FETCH_COLUMN);
      notify($to, 'Nuovo aggiornamento', (is_string($n['note'] ?? null) && $n['note'] !== '' ? $n['note'] : 'È pronta una nuova versione dell\'agenda.') . " Versione $v.", 'aggiorna');
    } catch (Throwable $e) { error_log('agenda: ' . $e->getMessage()); }
  });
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
