<?php
/*
 * missing_log.php - shared server log for the "Daily missing stations" part of stationvalidation.html
 * (same folder as the page). Kept in missing_log.json, so every computer sees the same list and log.
 *
 *   GET  missing_log.php?action=get
 *   POST missing_log.php?action=save   body: { "list": {...}, "seen": { "YYYY-MM-DD": { "ID": "source", ... } } }   (both optional)
 *
 * "seen" is MERGED: a station seen on a day by any source (logger data at 06/12 GMT-6, a dropped CSV,
 * a FIRES export) from any computer stays seen for that day. Nothing ever un-sees a station.
 * "checked" = which sources checked a day ("FIRES" covers every station);
 * "cover"   = for automatic checks, which stations that check could see (merged).
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$file = __DIR__ . '/missing_log.json';

function fail($code, $msg) { http_response_code($code); echo json_encode(['message' => $msg]); exit; }
function clean_id($s) { $s = strtoupper(trim((string) $s)); return preg_match('/^[A-Z0-9]{1,10}$/', $s) ? $s : null; }
function clean_txt($s, $n = 60) { return substr(preg_replace('/[^\w .,:\/()+\-]/u', '', (string) $s), 0, $n); }
function read_log($raw) {
    $d = json_decode($raw, true);
    $log = ['list' => null, 'seen' => [], 'checked' => [], 'cover' => []];
    if (is_array($d)) {
        $log['cover'] = isset($d['cover']) && is_array($d['cover']) ? $d['cover'] : [];
        $log['list'] = isset($d['list']) ? $d['list'] : null;
        $log['seen'] = isset($d['seen']) && is_array($d['seen']) ? $d['seen'] : [];
        $log['checked'] = isset($d['checked']) && is_array($d['checked']) ? $d['checked'] : [];
    }
    return $log;
}
function out_log($log) {
    return json_encode(['list' => $log['list'], 'seen' => $log['seen'] ?: new stdClass(), 'checked' => $log['checked'] ?: new stdClass(),
                        'cover' => $log['cover'] ?: new stdClass()], JSON_PRETTY_PRINT);
}

$action = isset($_GET['action']) ? $_GET['action'] : 'get';

if ($action === 'get') { echo out_log(read_log(is_file($file) ? file_get_contents($file) : '')); exit; }

if ($action === 'save' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $raw = file_get_contents('php://input');
    if (strlen($raw) > 3000000) fail(413, 'too large');
    $in = json_decode($raw, true);
    if (!is_array($in)) fail(400, 'bad JSON');

    $fh = fopen($file, 'c+');
    if (!$fh) fail(500, 'cannot write missing_log.json in this folder');
    flock($fh, LOCK_EX);
    $log = read_log(stream_get_contents($fh));

    // station list (from the Daily_Missing_Stations .xlsx)
    if (isset($in['list']['stations']) && is_array($in['list']['stations'])) {
        $st = [];
        foreach ($in['list']['stations'] as $s) {
            $id = clean_id(isset($s['id']) ? $s['id'] : '');
            if (!$id) continue;
            $st[] = ['id' => $id, 'type' => clean_txt(isset($s['type']) ? $s['type'] : ''),
                     'excelStatus' => clean_txt(isset($s['excelStatus']) ? $s['excelStatus'] : '', 20),
                     'lastReported' => clean_txt(isset($s['lastReported']) ? $s['lastReported'] : '', 30)];
        }
        if ($st) $log['list'] = ['stations' => $st, 'source' => clean_txt(isset($in['list']['source']) ? $in['list']['source'] : '', 120), 'savedAt' => gmdate('c')];
    }
    // stations seen per day - merged with what is already there
    if (isset($in['seen']) && is_array($in['seen'])) {
        foreach ($in['seen'] as $date => $ids) {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !is_array($ids)) continue;
            if (!isset($log['seen'][$date]) || !is_array($log['seen'][$date])) $log['seen'][$date] = [];
            foreach ($ids as $id => $src) {
                $id = clean_id($id); if (!$id) continue;
                $have = isset($log['seen'][$date][$id]) ? explode(', ', $log['seen'][$date][$id]) : [];
                foreach (explode(',', clean_txt($src, 120)) as $one) { $one = trim($one); if ($one !== '' && !in_array($one, $have, true)) $have[] = $one; }
                $log['seen'][$date][$id] = implode(', ', array_filter($have));
            }
        }
    }
    // which days were checked, and by what
    if (isset($in['checked']) && is_array($in['checked'])) {
        foreach ($in['checked'] as $date => $src) {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) continue;
            $have = isset($log['checked'][$date]) ? explode(', ', $log['checked'][$date]) : [];
            $src = clean_txt($src, 40);
            if ($src !== '' && !in_array($src, $have, true)) $have[] = $src;
            $log['checked'][$date] = implode(', ', array_filter($have));
        }
    }
    if (isset($in['cover']) && is_array($in['cover'])) {
        foreach ($in['cover'] as $date => $ids) {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !is_array($ids)) continue;
            $have = isset($log['cover'][$date]) && is_array($log['cover'][$date]) ? $log['cover'][$date] : [];
            foreach ($ids as $id) { $id = clean_id($id); if ($id && !in_array($id, $have, true)) $have[] = $id; }
            sort($have);
            $log['cover'][$date] = $have;
        }
    }
    $cut = gmdate('Y-m-d', time() - 400 * 86400);
    foreach (['seen', 'checked', 'cover'] as $k) { ksort($log[$k]); foreach (array_keys($log[$k]) as $d) if ($d < $cut) unset($log[$k][$d]); }

    ftruncate($fh, 0); rewind($fh);
    fwrite($fh, out_log($log));
    fflush($fh); flock($fh, LOCK_UN); fclose($fh);
    echo json_encode(['ok' => true]);
    exit;
}
fail(400, 'use ?action=get or POST ?action=save');
