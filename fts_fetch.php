<?php
/* fts_fetch.php - downloads the FTS file from Elements 360 on the server (the browser cannot: CORS) and KEEPS it.
   Source: https://abwildfire.elements360.aem.eco/public/output/Ftsfile.csv  (public, no login)

   Kept in fts_data/:  Ftsfile_latest.csv  + one copy per day Ftsfile_YYYY-MM-DD.csv (last download of that day, 62 days)
   A new download is made only if the kept copy is older than 5 minutes.

   For the page (JSON):
     fts_fetch.php?json=1        fetch (or the kept copy if under 5 min old)
     fts_fetch.php?saved=1       kept copy only - never calls Elements 360
   For you (open in the browser):
     fts_fetch.php?test=1        short report    (add &nocache=1 to force a new download)
*/
date_default_timezone_set('Etc/GMT+6');            // GMT-6
@set_time_limit(180);
const FTS_URL   = 'https://abwildfire.elements360.aem.eco/public/output/Ftsfile.csv';
const DATA_DIR  = __DIR__ . '/fts_data';
const LATEST    = DATA_DIR . '/Ftsfile_latest.csv';
const REUSE     = 300;
const KEEP_DAYS = 62;

$saved = !empty($_GET['saved']);
$test  = !empty($_GET['test']);

function kept($note = '') {
  if (!is_file(LATEST)) return ['ok' => false, 'code' => 0, 'from' => 'none', 'error' => $note ?: 'nothing kept on the server yet', 'text' => '', 'saved_at' => null, 'secs' => 0];
  return ['ok' => true, 'code' => 200, 'from' => 'server', 'error' => $note, 'text' => file_get_contents(LATEST),
          'saved_at' => date('Y-m-d H:i', filemtime(LATEST)), 'secs' => 0];
}
function fetch_fts() {
  if (empty($_GET['nocache']) && is_file(LATEST) && time() - filemtime(LATEST) < REUSE) return kept();
  if (!function_exists('curl_init')) return kept('PHP curl is not available');
  $t0 = microtime(true);
  $ch = curl_init(FTS_URL);
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_CONNECTTIMEOUT => 20,
                          CURLOPT_TIMEOUT => 120, CURLOPT_USERAGENT => 'orangecore-fts-fetch/1.0']);
  $body = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
  $secs = round(microtime(true) - $t0, 1);
  if ($code === 200 && $body !== false && substr_count($body, "\n") >= 1) {
    if (!is_dir(DATA_DIR)) @mkdir(DATA_DIR, 0755, true);
    if (@file_put_contents(LATEST . '.part', $body) !== false) @rename(LATEST . '.part', LATEST);
    @copy(LATEST, DATA_DIR . '/Ftsfile_' . date('Y-m-d') . '.csv');
    foreach (glob(DATA_DIR . '/Ftsfile_????-??-??.csv') as $f)
      if (preg_match('/(\d{4}-\d{2}-\d{2})\.csv$/', $f, $m) && $m[1] < date('Y-m-d', strtotime('-' . KEEP_DAYS . ' day'))) @unlink($f);
    clearstatcache();
    $r = kept(); $r['from'] = 'elements360'; $r['secs'] = $secs; return $r;
  }
  $r = kept("Elements 360 HTTP $code $err" . (is_file(LATEST) ? ' - kept copy used' : ''));
  $r['secs'] = $secs; if (!$r['ok']) $r['code'] = $code;
  return $r;
}
$r = $saved ? kept() : fetch_fts();
$lines = preg_split('/\r\n|\n|\r/', trim($r['text'])); $st = [];
foreach ($lines as $i => $l) { if ($l === '') continue; $c = preg_split('/[,\t]/', $l, 2); $id = trim($c[0]); if ($id !== '' && !preg_match('/^(stn|name|station)/i', $id)) $st[$id] = 1; }
$r['rows'] = $r['ok'] ? count(array_filter($lines, 'strlen')) : 0;
$r['stations'] = count($st);

if ($test) {
  header('Content-Type: text/plain; charset=utf-8'); header('Cache-Control: no-store');
  echo "FTS fetch test   " . date('Y-m-d H:i') . " GMT-6\n" . str_repeat('-', 60) . "\n";
  echo ($r['ok'] ? 'OK' : 'FAILED') . "  from {$r['from']}  {$r['secs']} s  {$r['rows']} lines  {$r['stations']} stations" . ($r['saved_at'] ? "  (kept copy saved {$r['saved_at']})" : '') . "\n";
  if ($r['error']) echo "note: {$r['error']}\n";
  echo "first lines:\n"; foreach (array_slice($lines, 0, 4) as $l) echo "   " . substr($l, 0, 150) . "\n";
  echo "last line:\n   " . substr(end($lines), 0, 150) . "\n";
  exit;
}
header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
echo json_encode($r);
