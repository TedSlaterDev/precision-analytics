// What fresh, default-profile browsers do to candidate ad-block signals — to choose (or rule out) a
// request check that a browser's built-in ad blocking refuses, and to make sure clean browsers don't.
//
//   node tests/e2e/adblock/fresh-browsers.mjs [chrome,edge,brave] [rounds]
//
// Serves one local page (http://adtest.example.com:<port>/, mapped to 127.0.0.1 by
// --host-resolver-rules) that tries each CANDIDATE twice — a HEAD, no-cors, cookie-less fetch (as the
// counter's check does) and a <link rel=preload as=script> (a script-type request, never run) — and
// reads the bait element at several delays — and runs the counter's own script with the checks on
// (print-counter-script.php; its sender stubbed, so nothing is sent) to assert what each browser
// reports: clean Chrome and Edge only "Google's tag checked" (ab 8), default Brave caught by the second
// ad request. Only static ad-library files are requested: no ad slot, no publisher id, no page of any
// real site. Each browser gets a new profile in a temp dir (removed after)
// and, for those with filter-list components (Brave, Edge), time for them to arrive; later rounds
// repeat the page. Launched by hand over CDP, without Playwright's default args, so components update.
// Prints one line per browser and round (candidate => fetch/preload outcome), then PASS/FAIL for the
// counter's verdicts; exit 1 on a failure.
import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { spawn, execFileSync } from 'node:child_process';
import http from 'node:http';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const { chromium } = require(process.env.PLAYWRIGHT_CORE || '/Users/ted/almanac/node_modules/playwright-core');

const [which = 'chrome,edge,brave', roundsArg = '3'] = process.argv.slice(2);
const ROUNDS = Math.max(1, +roundsArg || 3);

// key => URL. The first is the counter's current check (AdBlock::AD_PROBE).
const CANDIDATES = {
  show_ads: 'https://pagead2.googlesyndication.com/pagead/show_ads.js',
  ads_lib: 'https://pagead2.googlesyndication.com/pagead/js/ads' + 'bygoogle.js',
  osd: 'https://pagead2.googlesyndication.com/pagead/osd.js',
  pagead_id: 'https://googleads.g.doubleclick.net/pagead/id',
  ad_status: 'https://static.doubleclick.net/instream/ad_status.js',
  gpt_dc: 'https://securepubads.g.doubleclick.net/tag/js/gpt.js',
  gpt_gts: 'https://www.googletagservices.com/tag/js/gpt.js',
  integrator: 'https://adservice.google.com/adsid/integrator.js',
  sodar: 'https://tpc.googlesyndication.com/sodar/sodar2.js',
  apstag: 'https://c.amazon-adsystem.com/aax2/apstag.js',
  prebid_cdn: 'https://cdn.jsdelivr.net/npm/prebid.js@9.0.0/dist/not-for-prod/prebid.js',
  ima3: 'https://imasdk.googleapis.com/js/sdkloader/ima3.js',
  taboola: 'https://cdn.taboola.com/libtrc/impl.20250101-1-RELEASE.js',
  outbrain: 'https://widgets.outbrain.com/outbrain.js',
  criteo: 'https://static.criteo.net/js/ld/publishertag.js',
  pubmatic: 'https://ads.pubmatic.com/AdServer/js/pwt/0/0/pwt.js',
  // Not ads (trackers), for contrast:
  ga: 'https://www.google-analytics.com/analytics.js',
  gtm: 'https://www.googletagmanager.com/gtm.js?id=GTM-TEST123',
};
const DECOY_CLASSES = 'Banner300x250 Ad728x90 AdvertisementTop ad--300x250 SponsoredLinksPanel AdsBoxTop AdBox728';

// The counter's script as the plugin prints it, sampling every view and keeping what it would send.
const printed = execFileSync(process.env.PA_E2E_PHP || 'php', [new URL('./print-counter-script.php', import.meta.url).pathname], { encoding: 'utf8' });
const counter = printed.replace(/var r=\d+/, 'var r=1').replace('function s(o){', 'function s(o){window.__res.pa=o;return;');
if (!counter.includes('window.__res.pa=o') || !counter.includes(',P2="')) { console.error('could not stub the counter script'); process.exit(2); }
const FLAGS = { 1: 'DECOY', 2: 'REQUEST', 4: 'BRAVE', 8: 'GA_CHECKED', 16: 'GA_BLOCKED', 32: 'COOKIE', 64: 'REQUEST2' };
const named = (ab) => (ab === undefined ? 'nothing sent' : Object.keys(FLAGS).filter((f) => ab & f).map((f) => FLAGS[f]).join('+') || 'none');

const page = `<!doctype html><meta charset="utf-8"><title>ad-block signals</title><body><p>A local test page.</p>
<script type="text/x-none" src="https://www.googletagmanager.com/gtag/js?id=G-TEST123"></script>
<script>
window.__res = { ua: navigator.userAgent, brave: !!navigator.brave, fetch: {}, preload: {}, decoy: {} };
var C = ${JSON.stringify(CANDIDATES)};
Object.keys(C).forEach(function (k) {
  var done = false, t = setTimeout(function () { if (!done) __res.fetch[k] = 'pending'; }, 6000);
  try {
    fetch(C[k], { method: 'HEAD', mode: 'no-cors', credentials: 'omit', cache: 'no-store' })
      .then(function () { done = true; clearTimeout(t); __res.fetch[k] = 'ok'; }, function () { done = true; clearTimeout(t); __res.fetch[k] = 'REFUSED'; });
  } catch (e) { __res.fetch[k] = 'threw'; }
  var l = document.createElement('link'); l.rel = 'preload'; l.as = 'script'; l.href = C[k] + (C[k].indexOf('?') < 0 ? '?' : '&') + 'p=1';
  var t2 = setTimeout(function () { __res.preload[k] = 'pending'; }, 6000);
  l.onload = function () { clearTimeout(t2); __res.preload[k] = 'ok'; };
  l.onerror = function () { clearTimeout(t2); __res.preload[k] = 'REFUSED'; };
  document.head.appendChild(l);
});
var x = document.createElement('div'); x.className = ${JSON.stringify(DECOY_CLASSES)};
x.setAttribute('style', 'display:block;position:absolute;left:-9999px;top:-9999px;width:1px;height:1px');
document.body.appendChild(x);
[1200, 3000, 6000].forEach(function (ms) {
  setTimeout(function () { __res.decoy[ms] = (x.isConnected === false || getComputedStyle(x).display === 'none' || !x.offsetHeight) ? 'HIDDEN' : 'shown'; }, ms);
});
</script>
<script>${counter}</script>`;

const server = http.createServer((req, res) => { res.writeHead(200, { 'content-type': 'text/html; charset=utf-8', 'cache-control': 'no-store' }); res.end(page); });
await new Promise((r) => server.listen(0, '127.0.0.1', r));
const port = server.address().port;

const BIN = {
  chrome: '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
  edge: '/Applications/Microsoft Edge.app/Contents/MacOS/Microsoft Edge',
  brave: '/Applications/Brave Browser.app/Contents/MacOS/Brave Browser',
};
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
let fails = 0;
const ok = (cond, label, detail = '') => { console.log(`${cond ? 'PASS' : 'FAIL'} ${label}${cond || !detail ? '' : `  [${detail}]`}`); if (!cond) fails++; };
const verdicts = {};

async function check(browser, name, round) {
  const p = await browser.contexts()[0].newPage();
  await p.goto(`http://adtest.example.com:${port}/?r=${round}`, { waitUntil: 'load' });
  await sleep(7000);
  const r = await p.evaluate(() => window.__res);
  await p.close();
  const cells = Object.keys(CANDIDATES).map((k) => `${k}=${r.fetch[k] || '?'}/${r.preload[k] || '?'}`);
  const ab = r.pa ? r.pa.ab : undefined;
  console.log(`${name} round ${round} (brave=${r.brave}; decoy ${JSON.stringify(r.decoy)}; counter ab=${ab} ${named(ab)}): ${cells.join(' ')}`);
  verdicts[name] = ab; // The last round's, once components have arrived.
}

let cdp = 9451;
for (const name of which.split(',')) {
  const dir = mkdtempSync(join(tmpdir(), `pa-fresh-${name}-`));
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
    await sleep(name === 'chrome' ? 3000 : 30000); // filter-list / tracking-prevention components
    for (let round = 1; round <= ROUNDS; round++) {
      if (round > 1) await sleep(30000);
      await check(browser, name, round);
    }
    if (name === 'brave') {
      const q = await browser.contexts()[0].newPage();
      await q.goto('brave://adblock').catch(() => {});
      await sleep(2500);
      console.log('brave://adblock: ' + (await q.evaluate(() => document.body.innerText).catch((e) => e.message)).replace(/\s+/g, ' ').slice(0, 600));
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

for (const name of which.split(',')) {
  const ab = verdicts[name];
  if (name === 'brave') {
    ok(ab !== undefined && (ab & 4) && (ab & 64) && !(ab & 1), 'fresh Brave (standard Shields): Brave, the bait shown, the second ad request refused — counted as blocking ads', `ab=${ab} ${named(ab)}`);
  } else {
    ok(ab === 8, `fresh ${name[0].toUpperCase() + name.slice(1)}: no blocking — only Google's tag checked (ab 8)`, `ab=${ab} ${named(ab)}`);
  }
}
console.log(fails ? `\n${fails} FAILED` : '\nALL PASSED');
process.exit(fails ? 1 : 0);
