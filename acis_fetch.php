<?php
/* acis_fetch.php  -  downloads ACIS hourly FIRES files ("wget" data) on the server and KEEPS them there.
   The ACIS login stays in acis_config.php and is never sent to the browser.

   Files are kept in wget_data/Goesdata-YYYY-MM-DD.csv (62 days):
     - a day downloaded after 03:00 GMT-6 the next day is FINAL and is never downloaded again
     - today's file is reused for 5 minutes, then downloaded again
     - an older day that is not final yet is downloaded again (ACIS may have filled it in)

   For the page (JSON):
     acis_fetch.php?date=2026-11-30&json=1   fetch one day (from the saved file if it is still good)
     acis_fetch.php?saved=1&days=3           saved files only - never calls ACIS
   For you (open in the browser):
     acis_fetch.php?test=1&days=3            test report   (add &nocache=1 to force a new download)
     acis_fetch.php?days=3                   one combined CSV, header once, rows unchanged
*/
date_default_timezone_set('Etc/GMT+6');            // = GMT-6 (fire weather DST)
@set_time_limit(600);
const URL_TEMPLATE = 'https://acis.alberta.ca/rss/data?interval=HOURLY&date={DATE}&format=FIRES';
const MAX_DAYS     = 62;
const KEEP_DAYS    = 62;
const TIMEOUT      = 90;
const DATA_DIR     = __DIR__ . '/wget_data';
const TODAY_REUSE  = 300;                          // seconds
const FINAL_AFTER  = 3 * 3600;                     // a day is final when saved 3 h after it ended

$cfgFile = __DIR__ . '/acis_config.php';
if (!is_file($cfgFile)) { http_response_code(500); exit('acis_config.php not found next to acis_fetch.php'); }
$cfg = require $cfgFile;

$test  = !empty($_GET['test']);
$json  = !empty($_GET['json']) || !empty($_GET['saved']);
$saved = !empty($_GET['saved']);

// ---- which dates ----
$dates = [];
if (!empty($_GET['date'])) {
  if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['date'])) { http_response_code(400); exit('date must be YYYY-MM-DD'); }
  $dates[] = $_GET['date'];
} else {
  $days = max(1, min(MAX_DAYS, (int)($_GET['days'] ?? 1)));
  for ($i = $days - 1; $i >= 0; $i--) $dates[] = date('Y-m-d', strtotime("-$i day"));
}

function path_for($ds) { return DATA_DIR . "/Goesdata-$ds.csv"; }
function is_final($ds) {
  $p = path_for($ds);
  return is_file($p) && filemtime($p) >= strtotime("$ds +1 day") + FINAL_AFTER;
}
function info($ds, $code, $body, $from, $secs = 0, $err = '') {
  $p = path_for($ds);
  return ['date' => $ds, 'code' => $code, 'body' => $body, 'from' => $from, 'secs' => $secs, 'err' => $err,
          'saved_at' => is_file($p) ? date('Y-m-d H:i', filemtime($p)) : null, 'final' => is_final($ds)];
}
function saved_day($ds) {
  $p = path_for($ds);
  return is_file($p) ? info($ds, 200, file_get_contents($p), 'server') : info($ds, 0, '', 'none', 0, 'not saved on the server');
}
function fetch_day($ds, $cfg) {
  $p = path_for($ds);
  if (empty($_GET['nocache']) && is_file($p)) {
    $fresh = $ds === date('Y-m-d') && time() - filemtime($p) < TODAY_REUSE;
    if (is_final($ds) || $fresh || $ds > date('Y-m-d')) return saved_day($ds);
  }
  $t0 = microtime(true);
  $ch = curl_init(str_replace('{DATE}', $ds, URL_TEMPLATE));
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_HTTPAUTH => CURLAUTH_BASIC, CURLOPT_USERPWD => $cfg['user'] . ':' . $cfg['pass'],
    CURLOPT_CONNECTTIMEOUT => 20, CURLOPT_TIMEOUT => TIMEOUT, CURLOPT_USERAGENT => 'orangecore-acis-fetch/1.1',
  ]);
  $body = curl_exec($ch);
  $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
  $err  = curl_error($ch);
  curl_close($ch);
  $body = $body === false ? '' : $body;
  $secs = round(microtime(true) - $t0, 1);
  if ($code === 200 && substr_count($body, "\n") >= 1) {           // keep only good downloads
    if (!is_dir(DATA_DIR)) @mkdir(DATA_DIR, 0755, true);
    if (@file_put_contents($p . '.part', $body) !== false) @rename($p . '.part', $p);
    clearstatcache();
    return info($ds, 200, $body, 'acis', $secs);
  }
  // download failed: hand back the saved copy if there is one, and say so
  if (is_file($p)) { $r = saved_day($ds); $r['err'] = "ACIS HTTP $code $err - saved copy used"; $r['secs'] = $secs; return $r; }
  return info($ds, $code, $body, 'acis', $secs, $err);
}
function count_rows($body) {
  $lines = preg_split('/\r\n|\n|\r/', trim($body)); $stns = [];
  for ($i = 1; $i < count($lines); $i++) { $c = explode(',', $lines[$i], 2); if ($c[0] !== '') $stns[trim($c[0])] = 1; }
  return [max(0, count($lines) - 1), count($stns), $lines];
}
// remove files older than KEEP_DAYS
if (is_dir(DATA_DIR)) foreach (glob(DATA_DIR . '/Goesdata-*.csv') as $f) {
  if (preg_match('/(\d{4}-\d{2}-\d{2})\.csv$/', $f, $m) && $m[1] < date('Y-m-d', strtotime('-' . KEEP_DAYS . ' day'))) @unlink($f);
}

if (!$saved && !function_exists('curl_init')) { http_response_code(500); exit('PHP curl is not available on this server'); }

$results = [];
foreach ($dates as $ds) {
  $results[] = $saved ? saved_day($ds) : fetch_day($ds, $cfg);
  if (end($results)['code'] === 401) break;                        // wrong login: stop
}

// ================= JSON (for the page) =================
if ($json) {
  header('Content-Type: application/json; charset=utf-8');
  header('Cache-Control: no-store');
  $out = [];
  foreach ($results as $r) {
    [$rows, $nst] = count_rows($r['body']);
    $out[] = ['date' => $r['date'], 'ok' => $r['code'] === 200, 'code' => $r['code'], 'from' => $r['from'],
              'secs' => $r['secs'], 'error' => $r['err'], 'saved_at' => $r['saved_at'], 'final' => $r['final'],
              'rows' => $r['code'] === 200 ? $rows : 0, 'stations' => $r['code'] === 200 ? $nst : 0,
              'text' => $r['code'] === 200 ? $r['body'] : ''];
  }
  echo json_encode(['now' => date('Y-m-d H:i'), 'tz' => 'GMT-6', 'days' => $out]);
  exit;
}

// ================= TEST REPORT =================
if ($test) {
  header('Content-Type: text/plain; charset=utf-8');
  header('Cache-Control: no-store');
  echo "ACIS fetch test   " . date('Y-m-d H:i') . " GMT-6\n";
  echo "PHP " . PHP_VERSION . ", curl " . (curl_version()['version'] ?? '?') . "\n";
  echo str_repeat('-', 60) . "\n";
  foreach ($results as $r) {
    [$rows, $nst, $lines] = count_rows($r['body']);
    $how = $r['from'] === 'server' ? 'saved copy' : "from ACIS {$r['secs']} s";
    echo "{$r['date']}  HTTP {$r['code']}  $how  " . number_format(strlen($r['body'])) . " bytes  $rows rows  $nst stations" .
         ($r['saved_at'] ? "  (saved {$r['saved_at']}" . ($r['final'] ? ', final' : '') . ")" : '') . "\n";
    if ($r['err'])          echo "   note: {$r['err']}\n";
    if ($r['code'] === 401) echo "   wrong username or password - check acis_config.php\n";
    if ($r['code'] === 200) { echo "   first lines:\n"; foreach (array_slice($lines, 0, 3) as $l) echo "     " . substr($l, 0, 150) . "\n"; }
    elseif ($r['body'] !== '') echo "   reply: " . substr(strip_tags($r['body']), 0, 300) . "\n";
  }
  exit;
}

// ================= COMBINED CSV =================
$good = array_filter($results, fn($r) => $r['code'] === 200);
if (!$good) { http_response_code(502); header('Content-Type: text/plain'); $r = reset($results); exit("ACIS download failed: HTTP {$r['code']} {$r['err']}"); }
header('Content-Type: text/csv; charset=utf-8');
header('Cache-Control: no-store');
$headerDone = false;
foreach ($good as $r) {
  foreach (preg_split('/\r\n|\n|\r/', trim($r['body'])) as $i => $l) {
    if ($l === '') continue;
    if ($i === 0) { if ($headerDone) continue; $headerDone = true; }
    echo $l, "\n";
  }
}
