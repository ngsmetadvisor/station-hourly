<?php
/*
 * avail_log.php - shared "data seen" log for the Data availability timeline in stationvalidation.html
 * (same folder as the page). Kept in avail_log.json so every computer sees the same picture.
 *
 *   GET  avail_log.php?action=get&from=YYYY-MM-DD
 *   POST avail_log.php?action=save&from=YYYY-MM-DD   body: { "days": { "YYYY-MM-DD": { "STN": "<24 letters>" } } }
 *
 * One letter per hour (00..23, GMT-6): "." = not seen, i = IP logger, b = BGAN, w = Wget (ACIS),
 * f = FTS, c = other Campbell CSV, r = FIRES export. MERGED: once an hour is seen it stays seen (first source kept).
 * Kept for 62 days.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
date_default_timezone_set('Etc/GMT+6');
const KEEP_DAYS = 62;
$file = __DIR__ . '/avail_log.json';

function fail($c, $m) { http_response_code($c); echo json_encode(['message' => $m]); exit; }
$from = isset($_GET['from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['from']) ? $_GET['from'] : date('Y-m-d', strtotime('-14 day'));
function pick($log, $from) { $o = []; foreach ($log as $d => $v) if ($d >= $from) $o[$d] = $v; ksort($o); return $o ?: new stdClass(); }

$action = $_GET['action'] ?? 'get';
if ($action === 'get') {
  $log = is_file($file) ? json_decode(file_get_contents($file), true) : [];
  echo json_encode(['days' => pick(is_array($log) ? $log : [], $from)]); exit;
}
if ($action !== 'save' || $_SERVER['REQUEST_METHOD'] !== 'POST') fail(400, 'use action=get or POST action=save');
$in = json_decode(file_get_contents('php://input'), true);
if (!is_array($in) || !isset($in['days']) || !is_array($in['days'])) fail(400, 'bad body');

$fh = fopen($file, 'c+');
if (!$fh) fail(500, 'cannot open avail_log.json');
flock($fh, LOCK_EX);
$raw = stream_get_contents($fh);
$log = json_decode($raw ?: '{}', true); if (!is_array($log)) $log = [];
$cut = date('Y-m-d', strtotime('-' . KEEP_DAYS . ' day'));
foreach ($in['days'] as $d => $stns) {
  if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) || $d < $cut || !is_array($stns)) continue;
  foreach ($stns as $id => $s) {
    $id = strtoupper(trim((string)$id));
    if (!preg_match('/^[A-Z0-9]{1,10}$/', $id) || !is_string($s) || !preg_match('/^[.ibwfcr]{24}$/', $s)) continue;
    $old = $log[$d][$id] ?? str_repeat('.', 24);
    for ($h = 0; $h < 24; $h++) if ($old[$h] === '.' && $s[$h] !== '.') $old[$h] = $s[$h];
    $log[$d][$id] = $old;
  }
}
foreach (array_keys($log) as $d) if ($d < $cut) unset($log[$d]);
ksort($log);
ftruncate($fh, 0); rewind($fh); fwrite($fh, json_encode($log)); fflush($fh);
flock($fh, LOCK_UN); fclose($fh);
echo json_encode(['days' => pick($log, $from)]);
