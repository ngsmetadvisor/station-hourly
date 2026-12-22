// (2026-12-22, CN) wx.html forecast summary on the GitHub runner, WITHOUT needing airplot.net to let the runner in.
//
// Why: the web host's firewall sometimes answers GitHub's machines with a "One moment, please..." page instead of wx.html, and the
// uploads (api/fcstsummary.php) go through the same firewall. So:
//   1) wx.html, aviationwx.js and modules/tephi.js are asked once from airplot.net. Got all three: used, and kept in site/ (GitHub's
//      build cache, not in the repo). Not let in: the last good copy in site/ is used. The firewall is never worked around.
//   2) the page runs in headless Chrome; every request it makes to airplot.net is answered here. The model tiles come from
//      wx.airplot.net and rdps.orangecore.net (Cloudflare) as usual.
//   3) what wx.html "uploads" is written to fcst/<issued>_<AM|PM>_<model>.csv + .json with fcst/manifest.json. The workflow puts that
//      folder on the branch "fcst" (one commit, replaced every time), and fcstsummary.php on airplot.net collects it from there.
// The page is told what is already in fcst/, so only a model with a newer run is made. Time zone = Alberta, so AM / PM is as in the office.
import { chromium } from 'playwright-core';
import { createHash } from 'node:crypto';
import { existsSync, appendFileSync, mkdirSync, readFileSync, writeFileSync, readdirSync, rmSync, statSync } from 'node:fs';
import { dirname } from 'node:path';

const ORIGIN = process.env.WX_ORIGIN || 'https://airplot.net', SITE = process.env.SITE_DIR || 'site', FCST = process.env.FCST_DIR || 'fcst';
const MAX_MIN = Math.max(1, +process.env.MAX_MIN || 12), START_S = Math.max(5, +process.env.START_S || 90), KEEP_DAYS = 60;
const FILES = { // file -> does this look like the real file (not a firewall or error page)?
  'wx.html': t => t.length > 300e3 && t.includes('zsAutoRun') && /<\/html>\s*$/i.test(t),
  'aviationwx.js': t => t.length > 5e3 && !/^\s*</.test(t) && t.includes('AviationWx'),
  'modules/tephi.js': t => t.length > 5e3 && !/^\s*</.test(t),
};
const t0 = Date.now(), log = (...a) => console.log('[' + ((Date.now() - t0) / 1000).toFixed(1).padStart(6) + 's]', ...a);
const summary = t => { if (process.env.GITHUB_STEP_SUMMARY) try { appendFileSync(process.env.GITHUB_STEP_SUMMARY, t + '\n\n'); } catch (e) { } };
const output = (k, v) => { if (process.env.GITHUB_OUTPUT) appendFileSync(process.env.GITHUB_OUTPUT, k + '=' + v + '\n'); };
const ghMsg = (kind, t) => console.log('::' + kind + ' title=wx.html forecast summary::' + t.replace(/%/g, '%25').replace(/\r?\n/g, ' '));
const short = (t, n) => String(t || '').replace(/\s+/g, ' ').trim().slice(0, n);
const read = f => existsSync(f) ? readFileSync(f, 'utf8') : null;
const write = (f, t) => { mkdirSync(dirname(f), { recursive: true }); writeFileSync(f, t); };
let code = 1;
const fail = t => { log('ERROR ' + t); summary(t); ghMsg('error', t); };

// ── 1) the page: the live one, else the last good copy ──
async function getSite() {
  const got = {}; let why = '';
  if (process.env.KEPT_COPY) why = 'not asked (test of the kept copy)';
  else for (const [f, ok] of Object.entries(FILES)) {
    try {
      const r = await fetch(ORIGIN + '/' + f + '?_cb=' + Date.now(), { signal: AbortSignal.timeout(45e3), headers: { 'User-Agent': 'airplot-wx-summary (GitHub Actions; ngsmetadvisor/station-hourly)' } });
      const t = await r.text();
      if (r.ok && ok(t)) { got[f] = t; continue; }
      const ttl = (t.match(/<title>([^<]*)/i) || [])[1];
      why = f + ': HTTP ' + r.status + ', ' + t.length + ' characters' + (ttl ? ', title "' + short(ttl, 60) + '"' : '');
    } catch (e) { why = f + ': ' + short(e.cause && e.cause.message || e.message, 120); }
    break; // not let in: no point in asking for the others
  }
  if (!why) {
    const changed = Object.keys(FILES).filter(f => read(SITE + '/' + f) !== got[f]);
    changed.forEach(f => write(SITE + '/' + f, got[f]));
    write(SITE + '/copied_at.txt', new Date().toISOString());
    output('site_changed', 'true');
    log('Page: live copy from ' + ORIGIN + (changed.length ? ' (new: ' + changed.join(', ') + ')' : ' (same as the kept copy)'));
    return true;
  }
  log('No live page from airplot.net: ' + why);
  const missing = Object.keys(FILES).filter(f => { const t = read(SITE + '/' + f); return !t || !FILES[f](t); });
  if (missing.length) { fail('airplot.net did not let this runner in (' + why + ') and there is no kept copy yet of ' + missing.join(', ') + '. The first run that is let in makes the copy.'); return false; }
  const at = read(SITE + '/copied_at.txt') || '', days = (Date.now() - Date.parse(at)) / 864e5;
  log('Page: kept copy from ' + at + ' (' + days.toFixed(1) + ' days old)');
  if (days > 7) ghMsg('warning', 'the kept copy of wx.html is ' + Math.round(days) + ' days old - airplot.net has not let a runner in since ' + at);
  return true;
}

// ── 3) the forecast files ──
const NAME = /^(\d{4}-\d{2}-\d{2})_(AM|PM)_(ECMWF|RDPS)\.(csv|json)$/;
function saveUpload(u, body) { // what fcstsummary.php does with a POST -> [HTTP status, JSON]
  const q = u.searchParams, raw = q.has('raw'), name = q.get('issued') + '_' + q.get('mode') + '_' + q.get('model') + (raw ? '.json' : '.csv');
  if (!NAME.test(name)) return [400, { ok: false, error: 'issued / mode / model not right: ' + name }];
  if (raw) { let j = null; try { j = JSON.parse(body); } catch (e) { } if (!j || !Array.isArray(j.days) || !j.days.length || !Date.parse(j.run)) return [400, { ok: false, error: 'not a forecast archive JSON' }]; }
  else if (!body.replace(/^\uFEFF/, '').startsWith('Source,Date,Zone,')) return [400, { ok: false, error: 'not a forecast summary CSV' }];
  write(FCST + '/' + name, body); log('kept ' + name + ' (' + body.length + ' characters)');
  return [200, { ok: true, archive: name }];
}
function makeManifest() { // only complete pairs (csv + json); older than KEEP_DAYS go
  const old = {}; try { (JSON.parse(read(FCST + '/manifest.json')).forecasts || []).forEach(f => { old[f.id] = f; }); } catch (e) { }
  const cut = new Date(Date.now() - KEEP_DAYS * 864e5).toISOString().slice(0, 10), sha = b => createHash('sha256').update(b).digest('hex'), list = [];
  for (const f of readdirSync(FCST)) {
    const m = f.match(NAME); if (!m) continue;
    if (m[1] < cut) { rmSync(FCST + '/' + f); continue; }
    if (m[4] !== 'json') continue;
    const id = f.slice(0, -5); if (!existsSync(FCST + '/' + id + '.csv')) continue;
    const js = readFileSync(FCST + '/' + id + '.json'), cs = readFileSync(FCST + '/' + id + '.csv'), e = { id, issued: m[1], mode: m[2], model: m[3], run: JSON.parse(js).run, json: sha(js), csv: sha(cs) }, o = old[id];
    e.made = o && o.json === e.json && o.csv === e.csv ? o.made : new Date().toISOString();
    list.push(e);
  }
  list.sort((a, b) => a.id < b.id ? -1 : 1);
  write(FCST + '/manifest.json', JSON.stringify({ made: new Date().toISOString(), forecasts: list }, null, 1));
  return list.length;
}

// ── 2) run the page ──
const NOISE = /cwfis|postMessage|go-mpulse|cdn-cgi|net::ERR_(FAILED|ABORTED)/i, seenLines = new Map();
function logPage(t) { if (NOISE.test(t)) return; const n = (seenLines.get(t) || 0) + 1; seenLines.set(t, n); if (n <= 2) log(t); }
async function answer(route) { // every request to airplot.net itself
  const rq = route.request(), u = new URL(rq.url()), p = u.pathname.slice(1), js = (s, o) => route.fulfill({ status: s, contentType: 'application/json', body: JSON.stringify(o) });
  if (p === '__runner.html') return route.fulfill({ contentType: 'text/html', body: '<!DOCTYPE html><html><body style="margin:0"><script>window.__msgs=[];addEventListener("message",function(e){try{window.__msgs.push(JSON.parse(JSON.stringify(e.data)))}catch(x){}});</script>'
    + '<iframe style="width:1200px;height:800px;border:0" src="/wx.html?autorun=1&check=1"></iframe></body></html>' });
  if (p === 'api/fcstsummary.php') {
    if (rq.method() === 'POST') { const [s, o] = saveUpload(u, (rq.postDataBuffer() || Buffer.alloc(0)).toString('utf8')); return js(s, o); }
    const a = u.searchParams.get('archive') || '', t = NAME.test(a) ? read(FCST + '/' + a) : null;
    return t ? route.fulfill({ contentType: a.endsWith('.json') ? 'application/json' : 'text/csv', body: t }) : js(404, { ok: false, error: 'no such archive file' });
  }
  if (FILES[p]) return route.fulfill({ contentType: p.endsWith('.js') ? 'text/javascript; charset=utf-8' : 'text/html; charset=utf-8', body: read(SITE + '/' + p) });
  if (!/^(dY9FJ-|e7omlQIME|cdn-cgi|favicon)/.test(p)) logPage('not in the copy (answered 404): /' + p);
  return route.fulfill({ status: 404, contentType: 'text/plain', body: '' });
}
async function runPage() {
  const chrome = existsSync('/opt/google/chrome/chrome'), browser = await chromium.launch(chrome ? { channel: 'chrome', headless: true } : { headless: true });
  try {
    const ctx = await browser.newContext({ timezoneId: 'America/Edmonton', locale: 'en-CA', viewport: { width: 1200, height: 800 } }), page = await ctx.newPage(), host = new URL(ORIGIN).host;
    page.on('console', m => { if (m.type() === 'error' || m.type() === 'warning') logPage('wx.html console ' + m.type() + ': ' + m.text().slice(0, 300)); });
    page.on('pageerror', e => logPage('wx.html page error: ' + String(e && e.message || e).slice(0, 300)));
    page.on('requestfailed', r => logPage('request failed: ' + r.url().slice(0, 160) + ' - ' + (r.failure() || {}).errorText));
    await ctx.route(u => u.host === host || u.host === 'www.' + host, answer);
    await ctx.route(/go-mpulse\.net/, r => r.abort());
    log('Opening wx.html in ' + (chrome ? 'Google Chrome' : 'Chromium') + ', time zone America/Edmonton');
    await page.goto(ORIGIN + '/__runner.html', { waitUntil: 'commit', timeout: 60e3 });
    let seen = 0, started = false; const t1 = Date.now();
    while (Date.now() - t0 < MAX_MIN * 60e3) {
      await page.waitForTimeout(1000);
      const msgs = await page.evaluate(k => window.__msgs.slice(k), seen).catch(() => []); seen += msgs.length;
      for (const d of msgs) {
        if (!d || typeof d !== 'object') continue;
        if (d.type === 'fcstsummary-progress') { started = true; (d.info || []).forEach(l => log('wx.html: ' + l.replace(': server ', ': kept copy ')));
          if (d.stage === 'generate') { if (d.n === d.N) log(d.model + ': ' + d.N + ' zones made'); } else log((d.stage || '') + ': ' + (d.text || '')); }
        else if (d.type === 'fcstsummary') return d;
      }
      if (!started && Date.now() - t1 > START_S * 1e3) {
        const f = page.frames().find(x => x !== page.mainFrame()), st = f ? await f.evaluate(() => (document.getElementById('st') || {}).textContent || '').catch(() => '') : '';
        return { ok: false, msg: 'wx.html did not start in ' + START_S + ' s' + (st ? ' - it says "' + short(st, 150) + '"' : '') };
      }
    }
    return { ok: false, msg: 'wx.html started but did not finish in ' + MAX_MIN + ' min' };
  } finally { await browser.close().catch(() => {}); }
}

try {
  mkdirSync(FCST, { recursive: true });
  if (await getSite()) {
    const end = await runPage(), n = makeManifest();
    if (!end.ok) fail('wx.html ' + (end.mode || '') + ' failed: ' + end.msg);
    else {
      const what = end.skipped ? 'up to date - nothing to make' : 'made ' + (end.saved || []).join(' + ');
      log('Done (' + end.mode + '): ' + what + '; ' + n + ' forecasts kept'); summary('wx.html ' + end.mode + ': ' + what); code = 0;
      if (!end.skipped) output('fcst_changed', 'true');
    }
  }
} catch (e) { fail('runner error: ' + short(e && e.stack || e, 400)); }
process.exit(code);
