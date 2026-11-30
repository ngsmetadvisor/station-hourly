<?php
/*
 * trigger_action.php - lets stationvalidation.html start the GitHub workflow without a token in the browser.
 *
 * The GitHub token is kept on this server in trigger_config.php (same folder). The page sends its
 * GitHub API calls here and this file forwards ONLY these calls, adding the token:
 *
 *   POST /actions/workflows/station_hourly.yml/dispatches     start the workflow
 *   GET  /actions/workflows/station_hourly.yml/runs?...       find the run
 *   GET  /actions/runs/<id>/jobs                              show its steps
 *   GET  /contents/data/<file>.csv|.json?ref=main             read the saved data
 *
 * Usage from the page:  trigger_action.php?gh=<url-encoded path>
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
@set_time_limit(40);

function fail($code, $msg) {
    http_response_code($code);
    echo json_encode(['message' => $msg]);
    exit;
}

$cfgFile = __DIR__ . '/trigger_config.php';
if (!is_file($cfgFile)) fail(500, 'trigger_config.php is missing on the server');
$cfg = include $cfgFile;
$token = isset($cfg['token']) ? trim($cfg['token']) : '';
$repo  = isset($cfg['repo']) ? trim($cfg['repo']) : 'ngsmetadvisor/station-hourly';
if ($token === '' || strpos($token, 'PASTE') === 0) fail(500, 'no GitHub token in trigger_config.php');

$path   = isset($_GET['gh']) ? $_GET['gh'] : '';
$method = $_SERVER['REQUEST_METHOD'];

$allowed = [
    ['POST', '#^/actions/workflows/station_hourly\.yml/dispatches$#'],
    ['GET',  '#^/actions/workflows/station_hourly\.yml/runs\?[A-Za-z0-9_=&.-]*$#'],
    ['GET',  '#^/actions/runs/\d+/jobs$#'],
    ['GET',  '#^/contents/data/[A-Za-z0-9_.-]+\.(csv|json)\?ref=main$#'],
];
$ok = false;
foreach ($allowed as $a) if ($method === $a[0] && preg_match($a[1], $path)) { $ok = true; break; }
if (!$ok) fail(403, 'this call is not allowed: ' . $method . ' ' . $path);

function gh($repo, $token, $method, $path, $body = null, $accept = 'application/vnd.github+json') {
    $ch = curl_init('https://api.github.com/repos/' . $repo . $path);
    $headers = ['Accept: ' . $accept, 'Authorization: Bearer ' . $token,
                'X-GitHub-Api-Version: 2022-11-28', 'User-Agent: station-hourly-trigger'];
    if ($body !== null) $headers[] = 'Content-Type: application/json';
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT        => 30,
    ]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    $resp = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = $resp === false ? curl_error($ch) : '';
    curl_close($ch);
    return [$code, $resp === false ? '' : $resp, $err];
}

// Don't start a second run while one is still going (stops double clicks and stray visitors).
if ($method === 'POST') {
    list($c, $b) = gh($repo, $token, 'GET', '/actions/workflows/station_hourly.yml/runs?per_page=3');
    if ($c === 200) {
        $d = json_decode($b, true);
        foreach (isset($d['workflow_runs']) ? $d['workflow_runs'] : [] as $run) {
            if (in_array($run['status'], ['queued', 'in_progress', 'waiting', 'requested', 'pending'], true))
                fail(409, 'a run is already going - wait for it to finish (' . $run['html_url'] . ')');
        }
    }
    $in = json_decode(file_get_contents('php://input'), true);
    $inputs = isset($in['inputs']) && is_array($in['inputs']) ? $in['inputs'] : [];
    $clean = [];
    foreach (['records', 'bgan', 'include_bgan', 'bgan_window'] as $k)
        if (isset($inputs[$k])) $clean[$k] = substr(preg_replace('/[^A-Za-z0-9 ,]/', '', (string) $inputs[$k]), 0, 300);
    $body = json_encode(['ref' => 'main', 'inputs' => (object) $clean]);
    list($code, $resp, $err) = gh($repo, $token, 'POST', $path, $body);
} else {
    $accept = (isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'raw') !== false)
        ? 'application/vnd.github.raw' : 'application/vnd.github+json';
    list($code, $resp, $err) = gh($repo, $token, 'GET', $path, null, $accept);
    if ($accept === 'application/vnd.github.raw') header('Content-Type: text/plain; charset=utf-8');
}

if ($code === 0) fail(502, 'could not reach GitHub: ' . $err);
http_response_code($code);
echo $resp;
