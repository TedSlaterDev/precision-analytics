// Real-browser clicks against the Clicks E2E site (run after checks.php).
//
//   node tests/e2e/clicks/browser.mjs <scratch-dir>
//
// Drives installed Chrome (headless) through playwright-core: trusted
// left/middle/keyboard clicks must beacon; right-clicks, scripted .click()
// and unmarked links must not. Every non-local request is fulfilled with a
// stub, so nothing leaves the machine. Prints PASS/FAIL; exit 1 on failure.
import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';
import { execFileSync } from 'node:child_process';

const require = createRequire(import.meta.url);
const { chromium } = require(process.env.PLAYWRIGHT_CORE || '/Users/ted/almanac/node_modules/playwright-core');

const E = process.argv[2];
if (!E) { console.error('usage: browser.mjs <scratch-dir>'); process.exit(2); }
const fx = JSON.parse(readFileSync(`${E}/fixtures.json`, 'utf8'));
const origin = new URL(fx.home).origin;
const MYSQL = '/Applications/Local.app/Contents/Resources/extraResources/lightning-services/mysql-8.4.0+2/bin/darwin-arm64/bin/mysql';
// A normal desktop UA: headless Chrome's own UA says "HeadlessChrome", which the endpoint rightly treats as a bot.
const UA = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0.0.0 Safari/537.36 E2E-BROWSER-' + Date.now(); // A new visitor per run, so reruns aren't deduped.

let fails = 0;
const ok = (cond, label, detail = '') => {
  console.log(`${cond ? 'PASS' : 'FAIL'} ${label}${cond || !detail ? '' : `  [${detail}]`}`);
  if (!cond) fails++;
};
const clicks = () => {
  const out = execFileSync(MYSQL, ['--no-defaults', '-S', `${E}/m.sock`, '-uroot', '-N', '-B', 'wp', '-e',
    `SELECT url, clicks FROM wp_pa_clicks WHERE post_id = ${fx.posts.promoted.id}`], { encoding: 'utf8' });
  return Object.fromEntries(out.trim().split('\n').filter(Boolean).map((l) => { const [u, n] = l.split('\t'); return [u, +n]; }));
};
const viewCount = () => +execFileSync(MYSQL, ['--no-defaults', '-S', `${E}/m.sock`, '-uroot', '-N', '-B', 'wp', '-e',
  `SELECT COALESCE(SUM(views),0) FROM wp_pa_views WHERE post_id = ${fx.posts.promoted.id}`], { encoding: 'utf8' }).trim();
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
// A beacon sent as the page navigates away is handed to the browser process;
// its response is invisible to Playwright, so confirm those in MySQL instead.
const grew = async (url, base, want, ms = 4000) => {
  const end = Date.now() + ms;
  let d = 0;
  do { d = (clicks()[url] || 0) - (base[url] || 0); if (d >= want && want > 0) break; await sleep(150); } while (Date.now() < end);
  return d;
};

const before = clicks();
const viewsBefore = viewCount();
const browser = await chromium.launch({
  executablePath: process.env.PA_E2E_CHROME || '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
  headless: true,
});
const context = await browser.newContext({ userAgent: UA, viewport: { width: 1280, height: 900 } });
await context.route('**/*', (route) => {
  const url = route.request().url();
  if (url.startsWith(origin)) return route.continue();
  return route.fulfill({ status: 200, contentType: 'text/html', body: '<!doctype html><title>stub</title>stub' });
});

// Every click beacon any page sends, with the reason the server gave;
// view beacons ({p, v:1}) and site view counter beacons ({p, pv:1}, if
// checks.php left the counter on) are collected separately.
const beacons = [];
const views = [];
const counted = [];
context.on('request', (req) => {
  if (!req.url().includes('/precision-analytics/v1/c')) return;
  const body = JSON.parse(req.postData() || '{}');
  if (body.v) { views.push(body); return; }
  if (body.pv) { counted.push(body); return; }
  const entry = { body, reason: null, type: req.resourceType() };
  beacons.push(entry);
  req.response().then((res) => { entry.reason = res ? res.headers()['x-pa-click'] : 'no-response'; }).catch(() => { entry.reason = 'aborted'; });
});
const waitBeacons = async (n, ms = 4000) => {
  const end = Date.now() + ms;
  while (Date.now() < end && (beacons.length < n || beacons.slice(0, n).some((b) => b.reason === null))) await sleep(50);
  await sleep(300); // Let any unexpected extra beacon arrive too.
};
const consoleErrors = [];

// Each step starts in a fresh tab with every other tab closed: tabs opened by
// middle-clicks/popups otherwise take the main tab down at random later.
let page;
let opens = 0;
const open = async () => {
  for (const p of context.pages()) await p.close();
  page = await context.newPage();
  page.on('console', (m) => { if (m.type() === 'error' && !/favicon/.test(m.text())) consoleErrors.push(m.text()); });
  page.on('pageerror', (e) => consoleErrors.push(String(e)));
  await page.goto(fx.posts.promoted.url, { waitUntil: 'load' });
  opens++;
};
const link = (href) => page.locator(`a[href="${href}"]`).first();

// 1. Plain left click on an affiliate link (navigates away to the stub).
let base = clicks();
await open();
ok(await page.locator('script#precision-analytics-clicks').count() === 1, 'beacon script present');
await link(fx.urls.amazon).click();
await page.waitForURL(/amazon\.com/);
await waitBeacons(1);
ok(beacons.length === 1 && beacons[0].body.u === fx.urls.amazon && beacons[0].body.p === fx.posts.promoted.id, 'left click → one beacon with post ID + URL', JSON.stringify(beacons));
ok(await grew(fx.urls.amazon, base, 1) === 1, 'left click counted (beacon survived the navigation)');
ok(beacons[0]?.type === 'ping' || beacons[0]?.type === 'fetch', 'sent as a beacon/keepalive request', beacons[0]?.type);
ok(typeof beacons[0]?.body.n === 'string' && beacons[0].body.n.length > 4, 'beacon carries a cache-busting nonce');

// 2. Same link again on a NEW page view → beacons, server dedupes.
base = clicks();
await open();
await link(fx.urls.amazon).click();
await page.waitForURL(/amazon\.com/);
await waitBeacons(2);
ok(beacons.length === 2 && await grew(fx.urls.amazon, base, 0, 1500) === 0, 'same visitor, new page view → beacon sent, server dedupes (no new count)');

// 3. Click on the IMAGE inside a link.
base = clicks();
await open();
await page.locator(`a[href="${fx.urls.image}"] img`).click();
await page.waitForURL(/B0IMG00001/);
await waitBeacons(3);
ok(beacons[2]?.body.u === fx.urls.image && await grew(fx.urls.image, base, 1) === 1, 'click on an image inside a link → counted', JSON.stringify(beacons[2]));

// 4. target=_blank opens a popup; the beacon comes from the original page.
await open();
const [popup] = await Promise.all([context.waitForEvent('page'), link(fx.urls.goldco).click()]);
await waitBeacons(4);
ok(beacons[3]?.body.u === fx.urls.goldco && beacons[3]?.reason === 'counted', 'target=_blank link → counted', JSON.stringify(beacons[3]));
await popup.close();

// 5. Same link twice in ONE page view → only one beacon.
await page.bringToFront();
const [popup2] = await Promise.all([context.waitForEvent('page'), link(fx.urls.goldco).click()]);
await popup2.close();
await waitBeacons(4);
ok(beacons.length === 4, 'second click on the same link in one page view → no beacon', String(beacons.length));

// 6. Middle click (auxclick, button 1) on the block CTA.
await open();
await link(fx.urls.block).click({ button: 'middle' });
await waitBeacons(5);
ok(beacons[4]?.body.u === fx.urls.block && beacons[4]?.reason === 'counted', 'middle click → counted (block-attribute URL)', JSON.stringify(beacons[4]));

// 7. Right click → no beacon.
await open();
await link(fx.urls.shortcode).click({ button: 'right' });
await waitBeacons(5, 800);
ok(beacons.length === 5, 'right click → no beacon', String(beacons.length));

// 8. Scripted click (isTrusted false) → no beacon (and it navigates).
await open();
await page.evaluate((h) => document.querySelector(`a[href="${h}"]`).click(), fx.urls.shortcode).catch(() => {});
await sleep(800);
ok(beacons.length === 5, 'scripted .click() → no beacon', String(beacons.length));

// 9. Unmarked share-bar link → no beacon.
await open();
await link(fx.urls.sharebar).click();
await page.waitForURL(/B0SHAREBAR/);
await sleep(800);
ok(beacons.length === 5, 'share-bar link → no beacon', String(beacons.length));

// 10. Keyboard: focus a link and press Enter (a trusted click event).
base = clicks();
await open();
await link(fx.urls.item123).focus();
await page.keyboard.press('Enter');
await page.waitForURL(/shop\.example\.com/);
await waitBeacons(6);
ok(beacons[5]?.body.u === fx.urls.item123 && await grew(fx.urls.item123, base, 1) === 1, 'keyboard Enter → counted', JSON.stringify(beacons[5]));

ok(consoleErrors.length === 0, 'no console errors', consoleErrors.join(' | '));
ok(views.length === opens && views.every((v) => v.p === fx.posts.promoted.id && v.v === 1 && typeof v.n === 'string'), `every page load sent one view beacon (${opens} loads, 1 in 1 here)`, JSON.stringify(views));
await browser.close();

// The database moved by exactly the counted beacons.
const after = clicks();
const delta = (u) => (after[u] || 0) - (before[u] || 0);
ok(delta(fx.urls.amazon) === 1, 'DB: amazon +1', String(delta(fx.urls.amazon)));
ok(delta(fx.urls.image) === 1, 'DB: image +1', String(delta(fx.urls.image)));
ok(delta(fx.urls.goldco) === 1, 'DB: goldco +1', String(delta(fx.urls.goldco)));
ok(delta(fx.urls.block) === 1, 'DB: block +1', String(delta(fx.urls.block)));
ok(delta(fx.urls.item123) === 1, 'DB: item123 +1', String(delta(fx.urls.item123)));
ok(delta(fx.urls.shortcode) === 0, 'DB: shortcode unchanged (right click + scripted click)', String(delta(fx.urls.shortcode)));
ok(!(fx.urls.sharebar in after), 'DB: no share-bar row');
let viewDelta = 0;
for (let i = 0; i < 20 && (viewDelta = viewCount() - viewsBefore) < opens; i++) await sleep(150);
ok(viewDelta === opens, `DB: views +${opens} — one per page load, none for popups, new tabs or the stub pages`, String(viewDelta));
const total = Object.values(after).reduce((a, b) => a + b, 0) - Object.values(before).reduce((a, b) => a + b, 0);
ok(total === 5, 'DB: exactly 5 new clicks for the promoted post', String(total));
if (counted.length) {
  // checks.php leaves the site view counter on at 1 in 1: one beacon per page load too.
  ok(counted.length === opens && counted.every((b) => b.p === fx.posts.promoted.id && b.pv === 1 && b.r === 1 && !('u' in b)), `site view counter: one beacon per page load (${opens} loads)`, JSON.stringify(counted));
}

console.log(fails ? `\n${fails} FAILED` : '\nALL PASSED');
process.exit(fails ? 1 : 0);
