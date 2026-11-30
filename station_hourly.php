<?php
/*
 * station_hourly.php - reads a station datalogger's Hourly table for station_hourly.html
 *
 * Put this file on orangecore.net. The page calls it once per station, so no GitHub token is needed.
 *
 *   station_hourly.php?action=stations                     -> list of stations that can be called
 *   station_hourly.php?action=hourly&id=EAA&records=48     -> that logger's Hourly table as master.csv rows
 *        optional &timeout=45  (seconds, 5-55; the page uses a longer wait for BGAN satellite stations)
 *   station_hourly.php?action=test&id=EAA                  -> quick check that this server can reach a logger
 *
 * Only stations listed in stationIP.csv can be called (it is not an open proxy).
 * Which stations are BGAN (satellite) and whether to call them is decided by the page.
 */

define('STATIONS_URL', 'https://raw.githubusercontent.com/ngsmetadvisor/chnwxproduct/refs/heads/main/stationIP.csv');
define('CACHE_FILE', __DIR__ . '/station_hourly_cache.csv');   // copy of stationIP.csv, refreshed every hour
define('CACHE_SECONDS', 3600);
define('LOGGER_TIMEOUT', 20);                                 // seconds to wait for a logger
define('DEFAULT_PORT', '8000');

// master.csv column <- logger field (first one found in the table is used)
$FIELD_MAP = [
    ['F', 'temperature',   ['AirTempC', 'AirTempC_Avg']],
    ['G', 'RH',            ['RH', 'RH_Avg']],
    ['H', 'wind dir',      ['WD_Hrly', 'WindDir']],
    ['I', 'wind speed',    ['WS_kph_Hrly', 'WindSpd_Kph']],
    ['J', 'gust',          ['WindSpd_Kph_Max']],
    ['K', 'precip',        ['Rain_mmHourlyTot']],
    ['L', 'hourly max T',  ['AirTempC_Max']],
    ['M', 'hourly min T',  ['AirTempC_Min']],
    ['N', 'hourly max RH', ['RH_Max']],
    ['O', 'hourly min RH', ['RH_Min']],
];
$MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');          // read-only, fixed station list
header('Cache-Control: no-store');
@set_time_limit(75);

function out($data, $code = 200) {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_SLASHES);
    exit;
}

function get_url($url, $timeout) {
    $t0 = microtime(true);
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => $timeout,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_USERAGENT      => 'station-hourly-php/1.0',
        ]);
        $body = curl_exec($ch);
        $err  = $body === false ? curl_error($ch) : '';
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
    } else {
        $ctx  = stream_context_create(['http' => ['timeout' => $timeout, 'ignore_errors' => true,
                                                  'header' => "User-Agent: station-hourly-php/1.0\r\n"]]);
        $body = @file_get_contents($url, false, $ctx);
        $err  = $body === false ? 'could not connect' : '';
        $code = 0;
        if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) $code = (int) $m[1];
    }
    return [$body === false ? '' : $body, $err, $code, (int) round((microtime(true) - $t0) * 1000)];
}

function load_stations() {
    $text = '';
    if (is_file(CACHE_FILE) && time() - filemtime(CACHE_FILE) < CACHE_SECONDS) {
        $text = file_get_contents(CACHE_FILE);
    } else {
        list($body, $err, $code) = get_url(STATIONS_URL, 20);
        if ($body !== '' && ($code === 200 || $code === 0)) {
            $text = $body;
            @file_put_contents(CACHE_FILE, $text);
        } elseif (is_file(CACHE_FILE)) {
            $text = file_get_contents(CACHE_FILE);          // GitHub down: use the old copy
        }
    }
    if ($text === '') return null;
    $text = preg_replace('/^\xEF\xBB\xBF/', '', $text);
    $fh = fopen('php://memory', 'r+');
    fwrite($fh, $text);
    rewind($fh);
    $header = array_map('trim', fgetcsv($fh));
    $col = function ($name, $prefix = false) use ($header) {
        foreach ($header as $i => $h) if ($prefix ? strpos($h, $name) === 0 : $h === $name) return $i;
        return -1;
    };
    $ix = ['id' => $col('Stn. ID'), 'name' => $col('Station Name'), 'ip' => $col('IP Address'),
           'web' => $col('Web Access', true), 'tel' => $col('Telemetry')];
    $out = [];
    while (($r = fgetcsv($fh)) !== false) {
        $get = function ($k) use ($r, $ix) { $i = $ix[$k]; return ($i >= 0 && isset($r[$i])) ? trim($r[$i]) : ''; };
        $id = strtoupper($get('id'));
        $ip = $get('ip');
        if ($id === '' || !preg_match('/^(\d{1,3}\.){3}\d{1,3}$/', $ip)) continue;
        $port = DEFAULT_PORT;
        if (preg_match('/\d+\.\d+\.\d+\.\d+:(\d+)/', $get('web'), $m) && strlen($m[1]) >= 4) $port = $m[1];
        $flags = [];
        if (preg_match('/((?:\d{1,3}\.){3}\d{1,3})/', $get('web'), $m) && $m[1] !== $ip)
            $flags[] = 'Web Access link uses ' . $m[1] . ' but IP Address column says ' . $ip . ' (using ' . $ip . ')';
        if (isset($out[$id])) $flags[] = 'listed more than once in stationIP.csv (using the last row)';
        $out[$id] = ['id' => $id, 'name' => $get('name'), 'ip' => $ip, 'port' => $port,
                     'inmarsat' => stripos($get('tel'), 'inmarsat') !== false, 'flags' => $flags];
    }
    fclose($fh);
    $byIp = [];
    foreach ($out as $s) $byIp[$s['ip']][] = $s['id'];
    foreach ($out as $id => $s) {
        $others = array_values(array_diff($byIp[$s['ip']], [$id]));
        if ($others) $out[$id]['flags'][] = 'same IP (' . $s['ip'] . ') as ' . implode(', ', $others);
    }
    return $out;
}

function parse_table($body) {
    $rows = [];
    if (class_exists('DOMDocument')) {
        $doc = new DOMDocument();
        libxml_use_internal_errors(true);
        $doc->loadHTML($body);
        libxml_clear_errors();
        foreach ($doc->getElementsByTagName('tr') as $tr) {
            $cells = [];
            foreach ($tr->childNodes as $n) {
                if ($n->nodeType === XML_ELEMENT_NODE && ($n->nodeName === 'td' || $n->nodeName === 'th')) $cells[] = trim($n->textContent);
            }
            if ($cells) $rows[] = $cells;
        }
    }
    $hasHeader = false;
    foreach ($rows as $r) if (strtolower($r[0]) === 'timestamp') { $hasHeader = true; break; }
    if (!$hasHeader) {          // plain text with tabs
        $rows = [];
        foreach (preg_split('/\r?\n/', strip_tags(str_replace(['<br>', '<BR>', '</tr>'], "\n", $body))) as $ln) {
            if (strpos($ln, "\t") !== false) $rows[] = array_map('trim', explode("\t", $ln));
        }
    }
    foreach ($rows as $i => $r) {
        if (isset($r[0]) && strtolower($r[0]) === 'timestamp') return [$r, array_slice($rows, $i + 1)];
    }
    return [null, []];
}

function fmt_num($s) {
    $s = trim((string) $s);
    if ($s === '' || !is_numeric($s)) return '';           // NAN, INF, blank
    $v = (float) $s;
    if (is_nan($v) || is_infinite($v)) return '';
    return sprintf('%.1f', $v);
}

$action = isset($_GET['action']) ? $_GET['action'] : '';

if ($action === 'stations') {
    $st = load_stations();
    if ($st === null) out(['error' => 'could not load stationIP.csv'], 502);
    $list = [];
    foreach ($st as $s) $list[] = ['id' => $s['id'], 'name' => $s['name'], 'inmarsat' => $s['inmarsat'], 'flags' => $s['flags']];
    out(['stations' => $list, 'count' => count($list)]);
}

if ($action === 'hourly' || $action === 'test') {
    $id = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', isset($_GET['id']) ? $_GET['id'] : ''));
    $records = max(1, min(1000, (int) (isset($_GET['records']) ? $_GET['records'] : 48)));
    if ($action === 'test') $records = 3;
    $timeout = max(5, min(55, (int) (isset($_GET['timeout']) ? $_GET['timeout'] : LOGGER_TIMEOUT)));
    $st = load_stations();
    if ($st === null) out(['error' => 'could not load stationIP.csv'], 502);
    if (!isset($st[$id])) out(['id' => $id, 'ok' => false, 'error' => 'station not in stationIP.csv (or no valid IP)', 'rows' => []], 404);
    $s = $st[$id];
    $url = 'http://' . $s['ip'] . ':' . $s['port'] . '/command=TableDisplay&table=Hourly&records=' . $records;
    $rec = ['id' => $id, 'name' => $s['name'], 'ok' => false, 'error' => '', 'ms' => null, 'records' => 0,
            'first' => '', 'last' => '', 'missingFields' => [], 'rows' => []];

    list($body, $err, $code, $ms) = get_url($url, $timeout);
    if ($body === '') {
        $rec['error'] = $err !== '' ? $err : ('no answer (HTTP ' . $code . ')');
        out($rec);
    }
    $rec['ms'] = $ms;
    list($header, $raw) = parse_table($body);
    if (!$header) { $rec['error'] = 'answered, but no Hourly table found'; out($rec); }

    $pos = array_flip($header);
    $use = [];
    foreach ($FIELD_MAP as $f) {
        $hit = null;
        foreach ($f[2] as $name) if (isset($pos[$name])) { $hit = $pos[$name]; break; }
        $use[] = $hit;
        if ($hit === null) $rec['missingFields'][] = $f[0] . ' (' . $f[1] . ')';
    }
    $rows = [];
    foreach ($raw as $r) {
        $t = DateTime::createFromFormat('Y-m-d H:i:s', substr(trim($r[0]), 0, 19));
        if (!$t || $t->format('i:s') !== '00:00') continue;
        $row = [$id, $MONTHS[(int) $t->format('n') - 1], $t->format('j'), $t->format('Y'), $t->format('H') . ':00'];
        foreach ($use as $i) $row[] = ($i !== null && isset($r[$i])) ? fmt_num($r[$i]) : '';
        $rows[$t->format('Y-m-d H')] = $row;
    }
    ksort($rows);
    $rec['rows'] = array_values($rows);
    $rec['records'] = count($rows);
    if ($rows) {
        $keys = array_keys($rows);
        $rec['ok'] = true;
        $rec['first'] = reset($keys) . ':00';
        $rec['last'] = end($keys) . ':00';
    } else {
        $rec['error'] = 'Hourly table is empty';
    }
    if ($action === 'test') $rec['url'] = $url;
    out($rec);
}

out(['error' => 'use ?action=stations, ?action=hourly&id=XXX&records=48 or ?action=test&id=XXX'], 400);
