<?php
/*
 * missing_log.php - server log for the "Daily missing stations" part of stationvalidation.html
 * Keeps the station list and one record per day (which stations were missing) in missing_log.json
 * in this folder. Put it in the same folder as stationvalidation.html.
 *
 *   GET  missing_log.php?action=get        -> the whole log
 *   POST missing_log.php?action=save       body: { "list": {...} (optional), "days": { "YYYY-MM-DD": {...} } (optional) }
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$file = __DIR__ . '/missing_log.json';

function fail($code, $msg) { http_response_code($code); echo json_encode(['message' => $msg]); exit; }
function load_log($file) {
    $log = ['list' => null, 'days' => new stdClass()];
    if (is_file($file)) {
        $d = json_decode(file_get_contents($file), true);
        if (is_array($d)) {
            $log['list'] = isset($d['list']) ? $d['list'] : null;
            $log['days'] = isset($d['days']) && $d['days'] ? $d['days'] : new stdClass();
        }
    }
    return $log;
}
function clean_id($s) { $s = strtoupper(trim((string) $s)); return preg_match('/^[A-Z0-9]{1,10}$/', $s) ? $s : null; }
function clean_txt($s, $n = 60) { return substr(preg_replace('/[^\w .:\/()+\-]/u', '', (string) $s), 0, $n); }

$action = isset($_GET['action']) ? $_GET['action'] : 'get';

if ($action === 'get') { echo json_encode(load_log($file)); exit; }

if ($action === 'save' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $raw = file_get_contents('php://input');
    if (strlen($raw) > 2000000) fail(413, 'too large');
    $in = json_decode($raw, true);
    if (!is_array($in)) fail(400, 'bad JSON');

    $fh = fopen($file, 'c+');
    if (!$fh) fail(500, 'cannot write missing_log.json in this folder');
    flock($fh, LOCK_EX);
    $cur = stream_get_contents($fh);
    $log = ['list' => null, 'days' => []];
    $d = json_decode($cur, true);
    if (is_array($d)) { $log['list'] = isset($d['list']) ? $d['list'] : null; $log['days'] = isset($d['days']) && is_array($d['days']) ? $d['days'] : []; }

    // new station list (from a dropped Excel file)
    if (isset($in['list']['stations']) && is_array($in['list']['stations'])) {
        $st = [];
        foreach ($in['list']['stations'] as $s) {
            $id = clean_id(isset($s['id']) ? $s['id'] : '');
            if (!$id) continue;
            $st[] = ['id' => $id, 'type' => clean_txt(isset($s['type']) ? $s['type'] : ''),
                     'excelStatus' => clean_txt(isset($s['excelStatus']) ? $s['excelStatus'] : '', 20),
                     'lastReported' => clean_txt(isset($s['lastReported']) ? $s['lastReported'] : '', 30)];
        }
        if (count($st) > 0) $log['list'] = ['stations' => $st, 'source' => clean_txt(isset($in['list']['source']) ? $in['list']['source'] : '', 120),
                                            'savedAt' => gmdate('c')];
    }
    // daily records
    if (isset($in['days']) && is_array($in['days'])) {
        foreach ($in['days'] as $date => $rec) {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !is_array($rec)) continue;
            $miss = [];
            foreach ((isset($rec['missing']) && is_array($rec['missing']) ? $rec['missing'] : []) as $m) { $m = clean_id($m); if ($m) $miss[] = $m; }
            $log['days'][$date] = ['missing' => $miss, 'reported' => (int) (isset($rec['reported']) ? $rec['reported'] : 0),
                                   'total' => (int) (isset($rec['total']) ? $rec['total'] : 0),
                                   'file' => clean_txt(isset($rec['file']) ? $rec['file'] : '', 120), 'savedAt' => gmdate('c')];
        }
        ksort($log['days']);
        // keep about 13 months
        $cut = gmdate('Y-m-d', time() - 400 * 86400);
        foreach (array_keys($log['days']) as $k) if ($k < $cut) unset($log['days'][$k]);
    }
    ftruncate($fh, 0); rewind($fh);
    fwrite($fh, json_encode(['list' => $log['list'], 'days' => $log['days'] ?: new stdClass()], JSON_PRETTY_PRINT));
    fflush($fh); flock($fh, LOCK_UN); fclose($fh);
    echo json_encode(['ok' => true, 'days' => count($log['days'])]);
    exit;
}
fail(400, 'use ?action=get or POST ?action=save');
