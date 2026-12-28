<?php
// Aggiorna i file dell'agenda da uno zip, oppure torna alla versione precedente. Non tocca config.php, .htaccess e i dati.
require __DIR__ . '/lib.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
const OKFILES = '/^(index\.html|privacy\.html|api\.php|lib\.php|cal\.php|update\.php|versione\.json|app\.webmanifest|manrope\.woff2|icona-[a-z0-9]{1,12}\.png)$/D';
function out($x) { echo json_encode($x, JSON_UNESCAPED_UNICODE); exit; }
function bad($m) { out(['error' => $m]); }
set_exception_handler(function ($e) { error_log('agenda: ' . $e->getMessage()); http_response_code(500); bad('Aggiornamento non riuscito. I file di prima sono ancora al loro posto o si ripristinano con "Torna alla versione precedente".'); });
function put($n, $d) {
  $t = __DIR__ . '/.nuovo-' . bin2hex(random_bytes(6));
  if (file_put_contents($t, $d) !== strlen($d) || !chmod($t, 0644) || !rename($t, __DIR__ . '/' . $n)) { @unlink($t); throw new Exception("scrittura $n"); }
  clearstatcache(); if (function_exists('opcache_invalidate')) @opcache_invalidate(__DIR__ . '/' . $n, true);
}
function restore() {
  foreach (q('SELECT name,data FROM ag_back')->fetchAll() as $r) if (preg_match(OKFILES, $r['name'])) {
    if ($r['data'] === '') @unlink(__DIR__ . '/' . $r['name']); else put($r['name'], base64_decode($r['data']));
  }
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['HTTP_X_AGENDA'] ?? '') !== '1') { http_response_code(400); bad('Richiesta non valida.'); }
$u = me(); if (!$u || !canupdate($u)) { http_response_code(403); bad('Non consentito.'); }
$ip = $_SERVER['REMOTE_ADDR'] ?? '';
q('DELETE FROM ag_fail WHERE ts<?', [time() - 900]);
if (empty($_POST['github']) && q('SELECT COUNT(*) FROM ag_fail WHERE ip=?', [$ip])->fetchColumn() >= 10) bad('Troppi tentativi. Riprova tra 15 minuti.');
// Da GitHub la fonte è fissa e verificata: basta essere un gestore collegato. Per zip e ritorno indietro serve la password
// Permesso monouso, 10 minuti, per rimettere da sola la versione di prima se la nuova non parte
$auto = false;
if (!empty($_POST['indietro']) && is_string($_POST['undo'] ?? null)) {
  $x = explode(':', (string)setting('undo'));
  $auto = count($x) === 2 && (int)$x[0] > time() && hash_equals($x[1], hash('sha256', $_POST['undo']));
}
if (!$auto && (empty($_POST['github']) || !empty($_POST['indietro']))) if (!is_string($_POST['pass'] ?? null) || !password_verify($_POST['pass'], $u['pass'])) { q('INSERT INTO ag_fail VALUES (?,?)', [$ip, time()]); bad('Password non corretta.'); }
if (!is_writable(__DIR__)) bad('Il server non permette di modificare i file da qui. Usa il File Manager.');
if (!empty($_POST['indietro'])) {
  if (!q('SELECT 1 FROM ag_back')->fetch()) bad('Non c\'è una versione precedente.');
  restore(); q('DELETE FROM ag_back'); q("DELETE FROM ag_set WHERE k='undo'"); out(['ok' => 'Versione precedente ripristinata.']);
}
$repo = null; $f = $_FILES['zip'] ?? null; $path = is_array($f) ? $f['tmp_name'] : '';
if (!empty($_POST['github'])) {
  $repo = REPO;
  $d = gh($repo, 'agenda.zip', 3000000);
  if ($d === false) bad('Non riesco a scaricare da GitHub. Riprova tra poco, oppure carica lo zip.');
  $path = tempnam(sys_get_temp_dir(), 'ag'); register_shutdown_function(function () use ($path) { @unlink($path); });
  file_put_contents($path, $d);
}
if ($repo === null && (!$f || !is_int($f['error']) || $f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($path))) bad('Scegli il file zip dell\'aggiornamento.');
if (!class_exists('ZipArchive')) bad('Il server non sa aprire gli zip. Usa il File Manager.');
$z = new ZipArchive(); if ($z->open($path) !== true) bad('Il file non è uno zip valido.');
$new = []; $tot = 0;
for ($i = 0; $i < $z->numFiles; $i++) {
  $s = $z->statIndex($i); $n = $s['name']; $tot += $s['size'];
  if ($i > 20 || $tot > 3000000 || !preg_match(OKFILES, $n)) bad('Questo zip non è un aggiornamento dell\'agenda.');
  $new[$n] = (string)$z->getFromIndex($i);
}
$v = json_decode($new['versione.json'] ?? '', true);
if (!is_array($v) || ($v['app'] ?? '') !== 'audiolight-agenda' || !is_array($v['file'] ?? null) || count($v['file']) !== count($new) - 1) bad('Questo zip non è un aggiornamento dell\'agenda.');
foreach ($new as $n => $d) {
  if ($n !== 'versione.json' && !hash_equals((string)($v['file'][$n] ?? ''), hash('sha256', $d))) bad('Il file è rovinato o modificato. Scaricalo di nuovo.');
  if (substr($n, -4) === '.php') try { token_get_all($d, TOKEN_PARSE); } catch (ParseError $e) { bad('L\'aggiornamento contiene un errore. Non ho cambiato nulla.'); }
}
if ($repo !== null) {
  $old = json_decode((string)@file_get_contents(__DIR__ . '/versione.json'), true);
  if (($old['file'] ?? null) === $v['file']) out(['ok' => 'Hai già l\'ultima versione.', 'uguale' => true]);
}
// Prima la copia dei file attuali, poi la sostituzione
db()->beginTransaction(); q('DELETE FROM ag_back');
foreach ($new as $n => $d) q('INSERT INTO ag_back VALUES (?,?)', [$n, is_file(__DIR__ . '/' . $n) ? base64_encode(file_get_contents(__DIR__ . '/' . $n)) : '']);
db()->commit();
try { foreach ($new as $n => $d) put($n, $d); } catch (Throwable $e) { restore(); throw $e; }
$undo = bin2hex(random_bytes(16)); q("DELETE FROM ag_set WHERE k='undo'"); q("INSERT INTO ag_set VALUES ('undo',?)", [(time() + 600) . ':' . hash('sha256', $undo)]);
q("DELETE FROM ag_news WHERE link='aggiorna'");
out(['ok' => 'Agenda aggiornata.', 'undo' => $undo, 'versione' => (string)($v['versione'] ?? '')]);
