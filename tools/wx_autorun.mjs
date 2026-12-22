// (2026-12-20, CN) wx.html autorun on the GitHub runner - steps 1 + 2 of forecastverify.html's "Update & load".
// Opens a small page on the airplot.net origin (made here, never stored on the server) that holds wx.html?autorun=1&check=1
// in a frame, exactly like forecastverify's hidden frame, and prints wx.html's progress messages:
//   { type: 'fcstsummary-progress', stage: check | skip | plan | generate | upload, text, info, ... }
//   { type: 'fcstsummary', ok, skipped, saved, mode, msg }   <- the end: exit 0 when ok, 1 when not
// (2026-12-22, CN) If wx.html has not said anything START_S seconds after opening (a normal run starts in 2-3 s), the server sent
// some other page (error / "checking your browser" page) or the load got stuck: log what was served (HTTP status, title, text),
// close the browser window and try again, up to TRIES times. Once wx.html has started, it is never restarted (it may be uploading).
// Time zone of the browser = Alberta (America/Edmonton), so wx.html picks AM / PM as it does in the office.
import { chromium } from 'playwright-core';
import { existsSync, appendFileSync } from 'node:fs';

const WX = process.env.WX_URL || 'https://airplot.net/wx.html';
const MAX_MIN = Math.max(1, +process.env.MAX_MIN || 12);
const START_S = Math.max(5, +process.env.START_S || 60);       // no first message by then = not wx.html, or stuck
const TRIES = Math.max(1, +process.env.TRIES || 4);
const PAUSE_S = (process.env.PAUSE_S || '30,60,120').split(',').map(Number);   // wait before try 2, 3, 4
const RUNNER = new URL('/__wx_autorun_runner.html', WX).href;   // answered below by page.route - not a real file
const t0 = Date.now(), log = (...a) => console.log('[' + ((Date.now() - t0) / 1000).toFixed(1).padStart(6) + 's]', ...a);
const summary = line => { if (process.env.GITHUB_STEP_SUMMARY) try { appendFileSync(process.env.GITHUB_STEP_SUMMARY, line + '\n'); } catch (e) { } };

const ghError = t => console.log('::error title=wx.html forecast summary::' + t.replace(/%/g, '%25').replace(/\r?\n/g, ' '));
const sleep = ms => new Promise(r => setTimeout(r, ms));
const short = (t, n) => String(t || '').replace(/\s+/g, ' ').trim().slice(0, n);
const timeLeft = () => MAX_MIN * 60e3 - (Date.now() - t0);

// known harmless lines (CWFIS colour scales, orangecore.net postMessage, Cloudflare statistics) are left out; repeats print 3 times
const NOISE = /cwfis|postMessage|cdn-cgi\/rum|net::ERR_FAILED$/i, counts = new Map();
function logPage(t) {
  if (NOISE.test(t)) return;
  const n = (counts.get(t) || 0) + 1; counts.set(t, n);
  if (n <= 3) log(t + (n === 3 ? '   (more of the same not shown)' : ''));
}

// what is in the frame now - tells wx.html from an error / challenge page
async function whatIsThere(page, docs) {
  const f = page.frames().find(x => x !== page.mainFrame());
  const d = f ? await Promise.race([
    f.evaluate(() => ({ title: document.title, text: document.body ? document.body.innerText : '' })).catch(() => null), sleep(5000)]) : null;
  const last = docs[docs.length - 1];
  return 'HTTP ' + (last ? last.status : '? (no answer)') + (last && last.cf ? ' (cf-mitigated: ' + last.cf + ')' : '')
    + ', loaded ' + docs.length + ' time(s), title "' + short(d && d.title, 80) + '", text "' + short(d && d.text, 160) + '"';
}

// one try: { end } when wx.html finished, { stuck: text } when it never started, { started: true } when it started but time ran out
async function attempt(browser, n) {
  counts.clear();
  const ctx = await browser.newContext({ timezoneId: 'America/Edmonton', locale: 'en-CA', viewport: { width: 1200, height: 800 } });
  try {
    const page = await ctx.newPage(), docs = [];
    page.on('console', m => { if (m.type() === 'error' || m.type() === 'warning') logPage('wx.html console ' + m.type() + ': ' + m.text().slice(0, 300)); });
    page.on('pageerror', e => logPage('wx.html page error: ' + String(e && e.message || e).slice(0, 300)));
    page.on('requestfailed', r => { if (!/\.(png|jpg|gif|svg|woff2?)(\?|$)/i.test(r.url())) logPage('request failed: ' + r.url().slice(0, 160) + ' - ' + (r.failure() || {}).errorText); });
    page.on('response', r => {
      const q = r.request();
      if (q.isNavigationRequest() && r.url() !== RUNNER) docs.push({ status: r.status(), cf: r.headers()['cf-mitigated'] || '' });
    });
    const src = WX + '?autorun=1&check=1&_cb=' + Date.now();
    await page.route(RUNNER, r => r.fulfill({ contentType: 'text/html', body:
      '<!DOCTYPE html><html><body style="margin:0"><script>window.__msgs=[];addEventListener("message",function(e){try{window.__msgs.push(JSON.parse(JSON.stringify(e.data)))}catch(x){}});</script>'
      + '<iframe style="width:1200px;height:800px;border:0" src="' + src + '"></iframe></body></html>' }));
    log('Try ' + n + ' of ' + TRIES + ': opening ' + src);
    const t1 = Date.now();
    await page.goto(RUNNER, { waitUntil: 'commit', timeout: 90e3 });

    let seen = 0, started = false;
    while (timeLeft() > 0) {
      await page.waitForTimeout(2000);
      const msgs = await page.evaluate(k => window.__msgs.slice(k), seen).catch(() => []);
      seen += msgs.length;
      for (const d of msgs) {
        if (!d || typeof d !== 'object') continue;
        if (d.type === 'fcstsummary-progress') {
          started = true;
          (d.info || []).forEach(l => log('wx.html: ' + l));
          if (d.stage === 'generate') log(d.model + ': zone ' + d.n + ' of ' + d.N);
          else log((d.stage || '') + ': ' + (d.text || ''));
        } else if (d.type === 'fcstsummary') return { end: d };
      }
      if (!started && Date.now() - t1 > START_S * 1e3) break;
    }
    return started ? { started: true } : { stuck: await whatIsThere(page, docs) };
  } finally { await ctx.close().catch(() => {}); }
}

const chrome = existsSync('/opt/google/chrome/chrome');
const browser = await chromium.launch(chrome ? { channel: 'chrome', headless: true } : { headless: true });
log('Browser: ' + (chrome ? 'Google Chrome' : 'Chromium') + ', time zone America/Edmonton');
let code = 1;
const fail = t => { log('ERROR ' + t); summary(t); ghError(t); };
try {
  let res = null;
  for (let n = 1; n <= TRIES; n++) {
    try { res = await attempt(browser, n); }
    catch (e) { res = { stuck: 'browser error: ' + short(e && e.message || e, 200) }; }
    if (!res.stuck) break;
    log('wx.html did not start: ' + res.stuck);
    const pause = (PAUSE_S[Math.min(n - 1, PAUSE_S.length - 1)] || 0) * 1e3;
    if (n === TRIES || timeLeft() < pause + 30e3) break;
    log('Trying again in ' + pause / 1e3 + ' s');
    await sleep(pause);
  }
  const end = res.end;
  if (res.stuck) fail('wx.html never started. Last page served: ' + res.stuck);
  else if (!end) fail('wx.html started but did not finish in ' + MAX_MIN + ' min');
  else if (!end.ok) fail('wx.html ' + (end.mode || '') + ' failed: ' + end.msg);
  else {
    const what = end.skipped ? 'server copies up to date - nothing to make' : 'saved ' + (end.saved || []).join(' + ');
    log('Done (' + (end.mode || '') + '): ' + what); summary('wx.html ' + (end.mode || '') + ': ' + what); code = 0;
  }
} catch (e) { fail('wx.html runner error: ' + (e && e.message || e)); }
finally { await browser.close().catch(() => {}); }
process.exit(code);
