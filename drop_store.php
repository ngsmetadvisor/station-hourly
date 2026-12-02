<?php
/* drop_store.php - keeps the CSV files dropped on stationvalidation.html on the server, so every computer loads them.
   Same folder as the page. Files live in drop_store/ (62 days). The same file name may be uploaded many times:
   each upload is kept separately with its own id and upload time.

     GET  drop_store.php?action=list               -> {files:[{id,name,uploaded_at,size}]}
     GET  drop_store.php?action=all                -> {files:[{id,name,uploaded_at,size,text}]}   (page open)
     POST drop_store.php?action=save&name=FILE.csv -> body = file text            -> {file:{id,...}}
     POST drop_store.php?action=delete&id=ID       -> {deleted:true}
     POST drop_store.php?action=delete_all         -> {deleted:N}
*/
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
date_default_timezone_set('Etc/GMT+6');                      // GMT-6
const DIR = __DIR__ . '/drop_store';
const KEEP_DAYS = 62;
const MAX_BYTES = 30 * 1024 * 1024;

function out($x, $code = 200) { http_response_code($code); echo json_encode($x); exit; }
function meta_of($f) {
  // file name: <id>__<safe original name>.txt ; id = YYYYmmddHHMMSS_microseconds (sorts in upload order)
  $b = basename($f, '.txt');
  if (!preg_match('/^(\d{14}_\d{6})__(.+)$/', $b, $m)) return null;
  $t = DateTime::createFromFormat('YmdHis', substr($m[1], 0, 14), new DateTimeZone('Etc/GMT+6'));
  return ['id' => $m[1], 'name' => $m[2], 'uploaded_at' => $t ? $t->format('Y-m-d H:i') : '', 'size' => filesize($f), 'path' => $f];
}
function all_files() {
  if (!is_dir(DIR)) return [];
  $o = [];
  foreach (glob(DIR . '/*.txt') as $f) {
    $m = meta_of($f); if (!$m) continue;
    if (filemtime($f) < time() - KEEP_DAYS * 86400) { @unlink($f); continue; }
    $o[] = $m;
  }
  usort($o, fn($a, $b) => strcmp($a['id'], $b['id']));       // oldest first -> newest wins on the same station + hour
  return $o;
}
function find_id($id) { foreach (all_files() as $m) if ($m['id'] === $id) return $m; return null; }

$a = $_GET['action'] ?? 'list';
if ($a === 'list' || $a === 'all') {
  $files = array_map(function ($m) use ($a) { $r = $m; unset($r['path']); if ($a === 'all') $r['text'] = file_get_contents($m['path']); return $r; }, all_files());
  out(['files' => $files]);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(['message' => 'use POST'], 405);

if ($a === 'save') {
  $name = preg_replace('/[^A-Za-z0-9._ -]/', '_', basename($_GET['name'] ?? 'file.csv'));
  $name = trim(substr($name, 0, 120)) ?: 'file.csv';
  if (!preg_match('/\.(csv|txt|tsv)$/i', $name)) out(['message' => 'only .csv / .txt / .tsv'], 400);
  $body = file_get_contents('php://input');
  if ($body === '' || strlen($body) > MAX_BYTES) out(['message' => 'empty or too large (max 30 MB)'], 400);
  if (!is_dir(DIR)) @mkdir(DIR, 0755, true);
  $id = date('YmdHis') . '_' . sprintf('%06d', (int)(fmod(microtime(true), 1) * 1e6));   // sortable: upload order
  $f = DIR . '/' . $id . '__' . $name . '.txt';
  if (@file_put_contents($f, $body) === false) out(['message' => 'cannot write'], 500);
  $m = meta_of($f); unset($m['path']);
  out(['file' => $m]);
}
if ($a === 'delete') {
  $m = find_id($_GET['id'] ?? '');
  if (!$m) out(['message' => 'not found'], 404);
  @unlink($m['path']);
  out(['deleted' => true]);
}
if ($a === 'delete_all') {
  $n = 0; foreach (all_files() as $m) if (@unlink($m['path'])) $n++;
  out(['deleted' => $n]);
}
out(['message' => 'unknown action'], 400);
