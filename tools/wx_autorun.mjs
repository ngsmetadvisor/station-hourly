// (2026-12-20, CN) wx.html autorun on the GitHub runner - steps 1 + 2 of forecastverify.html's "Update & load".
// Opens a small page on the airplot.net origin (made here, never stored on the server) that holds wx.html?autorun=1&check=1
// in a frame, exactly like forecastverify's hidden frame, and prints wx.html's progress messages:
//   { type: 'fcstsummary-progress', stage: check | skip | plan | generate | upload, text, info, ... }
//   { type: 'fcstsummary', ok, skipped, saved, mode, msg }   <- the end: exit 0 when ok, 1 when not
// Time zone of the browser = Alberta (America/Edmonton), so wx.html picks AM / PM as it does in the office.
import { chromium } from 'playwright-core';
import { existsSync, appendFileSync } from 'node:fs';

const WX = process.env.WX_URL || 'https://airplot.net/wx.html';
const MAX_MIN = Math.max(1, +process.env.MAX_MIN || 12);
const RUNNER = new URL('/__wx_autorun_runner.html', WX).href;   // answered below by page.route - not a real file
const t0 = Date.now(), log = (...a) => console.log('[' + ((Date.now() - t0) / 1000).toFixed(1).padStart(6) + 's]', ...a);
const summary = line => { if (process.env.GITHUB_STEP_SUMMARY) try { appendFileSync(process.env.GITHUB_STEP_SUMMARY, line + '\n'); } catch (e) { } };

const chrome = existsSync('/opt/google/chrome/chrome');
const browser = await chromium.launch(chrome ? { channel: 'chrome', headless: true } : { headless: true });
let code = 1;
try {
  const ctx = await browser.newContext({ timezoneId: 'America/Edmonton', locale: 'en-CA', viewport: { width: 1200, height: 800 } });
  const page = await ctx.newPage();
  page.on('console', m => { if (m.type() === 'error' || m.type() === 'warning') log('wx.html console ' + m.type() + ': ' + m.text().slice(0, 300)); });
  page.on('pageerror', e => log('wx.html page error: ' + String(e && e.message || e).slice(0, 300)));
  page.on('requestfailed', r => { if (!/\.(png|jpg|gif|svg|woff2?)(\?|$)/i.test(r.url())) log('request failed: ' + r.url().slice(0, 160) + ' - ' + (r.failure() || {}).errorText); });
  const src = WX + '?autorun=1&check=1&_cb=' + Date.now();
  await page.route(RUNNER, r => r.fulfill({ contentType: 'text/html', body:
    '<!DOCTYPE html><html><body style="margin:0"><script>window.__msgs=[];addEventListener("message",function(e){try{window.__msgs.push(JSON.parse(JSON.stringify(e.data)))}catch(x){}});</script>'
    + '<iframe style="width:1200px;height:800px;border:0" src="' + src + '"></iframe></body></html>' }));
  log('Opening ' + src + ' (browser: ' + (chrome ? 'Google Chrome' : 'Chromium') + ', time zone America/Edmonton)');
  await page.goto(RUNNER, { waitUntil: 'domcontentloaded', timeout: 90e3 });

  let seen = 0, end = null;
  while (!end && Date.now() - t0 < MAX_MIN * 60e3) {
    await page.waitForTimeout(2000);
    const msgs = await page.evaluate(n => window.__msgs.slice(n), seen).catch(() => []);
    seen += msgs.length;
    for (const d of msgs) {
      if (!d || typeof d !== 'object') continue;
      if (d.type === 'fcstsummary-progress') {
        (d.info || []).forEach(l => log('wx.html: ' + l));
        if (d.stage === 'generate') log(d.model + ': zone ' + d.n + ' of ' + d.N);
        else log((d.stage || '') + ': ' + (d.text || ''));
      } else if (d.type === 'fcstsummary') end = d;
    }
  }
  if (!end) { log('ERROR wx.html did not answer in ' + MAX_MIN + ' min'); summary('wx.html: no answer in ' + MAX_MIN + ' min'); }
  else if (!end.ok) { log('ERROR wx.html ' + (end.mode || '') + ' failed: ' + end.msg); summary('wx.html ' + (end.mode || '') + ' failed: ' + end.msg); }
  else {
    const what = end.skipped ? 'server copies up to date - nothing to make' : 'saved ' + (end.saved || []).join(' + ');
    log('Done (' + (end.mode || '') + '): ' + what); summary('wx.html ' + (end.mode || '') + ': ' + what); code = 0;
  }
} catch (e) { log('ERROR ' + (e && e.stack || e)); summary('wx.html runner error: ' + (e && e.message || e)); }
finally { await browser.close(); }
process.exit(code);
