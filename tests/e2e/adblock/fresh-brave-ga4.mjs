// Does a fresh, default Brave let Google's tag send GA4's page view?
// One local page (adtest.example.com mapped to 127.0.0.1) loads gtag.js from Google's host with a
// made-up measurement ID, as a site without the gateway does, and runs Precision Analytics' own
// "Google's tag" check (a HEAD, no-cors refetch of the tag's src). We log every request to Google's
// tag and analytics hosts: whether it went out, failed (and why) or was answered. No real site is
// visited and no real property gets a hit. Fresh Chrome is the control.
//   node tests/e2e/adblock/fresh-brave-ga4.mjs [chrome,brave] [rounds]
import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { spawn } from 'node:child_process';
import http from 'node:http';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const { chromium } = require('/Users/ted/almanac/node_modules/playwright-core');
const [which = 'chrome,brave', roundsArg = '3'] = process.argv.slice(2);
const ROUNDS = Math.max(1, +roundsArg || 3);
const ID = 'G-TEST000000';

const page = `<!doctype html><meta charset="utf-8"><title>gtag in a fresh browser</title><body><p>A local test page.</p>
<script async id="precision-analytics-gtag-js" src="https://www.googletagmanager.com/gtag/js?id=${ID}"></script>
<script>
window.dataLayer = window.dataLayer || []; function gtag(){ dataLayer.push(arguments); }
gtag('js', new Date()); gtag('config', '${ID}');
window.__res = { brave: !!navigator.brave };
var g = document.getElementById('precision-analytics-gtag-js');
g.addEventListener('load', function () { __res.scriptEvent = 'load'; });
g.addEventListener('error', function () { __res.scriptEvent = 'error'; });
fetch(g.src, { method: 'HEAD', mode: 'no-cors', credentials: 'omit', cache: 'no-store' })
  .then(function () { __res.paCheck = 'tag loads'; }, function () { __res.paCheck = 'TAG BLOCKED'; });
</script>`;

const server = http.createServer((req, res) => { res.writeHead(200, { 'content-type': 'text/html; charset=utf-8', 'cache-control': 'no-store' }); res.end(page); });
await new Promise((r) => server.listen(0, '127.0.0.1', r));
const port = server.address().port;

const BIN = {
  chrome: '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
  brave: '/Applications/Brave Browser.app/Contents/MacOS/Brave Browser',
};
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const GOOGLE = /googletagmanager\.com|google-analytics\.com|analytics\.google\.com|doubleclick\.net|google\.com\/(ccm|pagead)/;
const short = (u) => { try { const x = new URL(u); return x.host + x.pathname + (x.pathname.endsWith('/collect') ? ' en=' + (x.searchParams.get('en') || '?') : ''); } catch (e) { return u.slice(0, 80); } };

async function check(browser, name, round) {
  const p = await browser.contexts()[0].newPage();
  const log = [];
  p.on('request', (q) => { if (GOOGLE.test(q.url())) log.push({ q, url: short(q.url()), type: q.resourceType(), state: 'sent?' }); });
  p.on('requestfailed', (q) => { const e = log.find((l) => l.q === q); if (e) e.state = 'FAILED ' + (q.failure()?.errorText || '?'); });
  p.on('response', async (r) => {
    const e = log.find((l) => l.q === r.request()); if (!e) return;
    let len = '?'; try { len = (await r.body()).length; } catch (x) { /* beacon / no body */ }
    e.state = `answered ${r.status()} (${len} bytes)`;
  });
  await p.goto(`http://adtest.example.com:${port}/?r=${round}`, { waitUntil: 'load' });
  await sleep(10000);
  const r = await p.evaluate(() => Object.assign(window.__res, {
    gtm: typeof window.google_tag_manager, gtagData: !!window.google_tag_data, dataLayer: (window.dataLayer || []).length,
  }));
  await p.close({ runBeforeUnload: true }); // lets a page-leave hit go out too
  await sleep(1500);
  console.log(`\n${name} round ${round}: brave=${r.brave} script=${r.scriptEvent} PA check=${r.paCheck} google_tag_manager=${r.gtm} google_tag_data=${r.gtagData} dataLayer=${r.dataLayer}`);
  for (const l of log) console.log(`  ${l.type.padEnd(8)} ${l.url}  →  ${l.state}`);
  const hits = log.filter((l) => /\/collect/.test(l.url));
  console.log(`  GA4 hits: ${hits.length} sent, ${hits.filter((h) => h.state.startsWith('answered')).length} answered, ${hits.filter((h) => h.state.startsWith('FAILED')).length} failed`);
}

let cdp = 9461;
for (const name of which.split(',')) {
  const dir = mkdtempSync(join(tmpdir(), `pa-ga4-${name}-`));
  const port2 = cdp++;
  const proc = spawn(BIN[name], [
    `--user-data-dir=${dir}`, `--remote-debugging-port=${port2}`, '--no-first-run', '--no-default-browser-check',
    '--window-size=640,480', '--window-position=40,40', '--component-updater=fast-update',
    '--host-resolver-rules=MAP adtest.example.com 127.0.0.1', 'about:blank',
  ], { stdio: 'ignore' });
  try {
    let browser;
    for (let i = 0; i < 40 && !browser; i++) { await sleep(500); try { browser = await chromium.connectOverCDP(`http://127.0.0.1:${port2}`); } catch (e) { /* not up yet */ } }
    if (!browser) throw new Error('no DevTools endpoint');
    await sleep(name === 'chrome' ? 3000 : 30000); // Brave's filter-list components arrive
    for (let round = 1; round <= ROUNDS; round++) {
      if (round > 1) await sleep(name === 'chrome' ? 2000 : 20000);
      await check(browser, name, round);
    }
    if (name === 'brave') {
      const q = await browser.contexts()[0].newPage();
      await q.goto('brave://adblock').catch(() => {});
      await sleep(2500);
      console.log('\nbrave://adblock: ' + (await q.evaluate(() => document.body.innerText).catch((e) => e.message)).replace(/\s+/g, ' ').slice(0, 500));
    }
    await browser.close().catch(() => {});
  } catch (e) {
    console.log(`${name}: ${e.message}`);
  } finally {
    try { process.kill(proc.pid); } catch (e) { /* gone */ }
    await sleep(1500);
    rmSync(dir, { recursive: true, force: true });
  }
}
server.close();
