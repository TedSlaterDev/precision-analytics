// Real-browser ad-block checks against the Clicks E2E site (run after
// tests/e2e/clicks/checks.php, which leaves the site view counter on at
// 1 in 1).
//
//   node tests/e2e/adblock/browser.mjs <scratch-dir>
//
// Turns the measurement on, then loads a post in headless Chrome as
// different readers: none blocking, a request blocker (both ad requests and
// Google's tag aborted), an element hider (a !important rule on a bait
// class), Brave with a member's cookie, Brave's standard Shields (only the
// second ad request refused), a member whose cookie another script
// sets during the view, a reader who leaves at once, and one
// whose probe never answers. Checks each counter beacon's `ab` and the
// wp_pa_adblock rows. Every non-local request is stubbed, so nothing leaves
// the machine. Prints PASS/FAIL; exit 1 on failure. Turns it off again.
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
const PHP = process.env.PA_E2E_PHP || '/opt/homebrew/bin/php';
const WPCLI = '/Applications/Local.app/Contents/Resources/extraResources/bin/wp-cli/wp-cli.phar';
const PROBE_HOST = 'pagead2.googlesyndication.com';
const PROBE2_HOST = 'tpc.googlesyndication.com';
const TAG = 'https://www.googletagmanager.com/gtag/js?id=G-E2ETEST';
const RUN = Date.now();
const DESKTOP = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0.0.0 Safari/537.36';
const PHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1';

let fails = 0;
const ok = (cond, label, detail = '') => {
  console.log(`${cond ? 'PASS' : 'FAIL'} ${label}${cond || !detail ? '' : `  [${detail}]`}`);
  if (!cond) fails++;
};
const sql = (q) => execFileSync(MYSQL, ['--no-defaults', '-S', `${E}/m.sock`, '-uroot', '-N', '-B', 'wp', '-e', q], { encoding: 'utf8' }).trim();
const wp = (code) => execFileSync(PHP, ['-d', 'display_errors=stderr', WPCLI, `--path=${E}/wp`, 'eval', code], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'] }).trim();
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
/** flags => samples for today. */
const tally = () => {
  const day = wp('echo wp_date( "Y-m-d" );');
  const out = sql(`SELECT device, flags, samples FROM wp_pa_adblock WHERE day = '${day}'`);
  return Object.fromEntries(out.split('\n').filter(Boolean).map((l) => { const [d, f, n] = l.split('\t'); return [`${d}:${f}`, +n]; }));
};
// A fresh post per reader: one network (here, every reader: they all come from 127.0.0.1) may add only
// 3 counted views to a post an hour, and checks.php used the fixtures'.
const made = [];
const freshPost = (name) => {
  const id = +wp(`echo wp_insert_post( [ "post_title" => "Ad-block browser check: ${name}", "post_status" => "publish", "post_content" => "Text." ] );`);
  made.push(id);
  return { id, url: wp(`echo get_permalink( ${id} );`) };
};
/** Counted views (samples) of the given posts, or of every post this suite made. */
const counted = (ids = made) => (ids.length ? +sql(`SELECT COALESCE(SUM(samples),0) FROM wp_pa_pageviews WHERE post_id IN (${ids.join(',')})`) : 0);
wp('$o = get_option( "precision_analytics" ); $o["counter"] = array_merge( (array) ( $o["counter"] ?? [] ), [ "enabled" => true, "rate" => 1, "adblock" => true, "adblock_cookie" => "member=1" ] ); update_option( "precision_analytics", $o ); \\OrchardGrove\\PrecisionAnalytics\\Counter\\AdBlockStore::maybeInstall();');
const tallyBefore = tally();

const browser = await chromium.launch({
  executablePath: process.env.PA_E2E_CHROME || '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
  headless: true,
  // A beacon sent as a page unloads goes out with the browser's own UA, not the context's: headless
  // Chrome's says "HeadlessChrome", which the endpoint rightly treats as a bot. Give it a normal one.
  args: [`--user-agent=${DESKTOP} E2E-AB-unload-${RUN}`],
});
const consoleErrors = [];

/**
 * Load the post as one reader and return its counter beacons (with when
 * each was sent, ms after the page's load event).
 */
async function reader(name, o = {}) {
  const POST = freshPost(name);
  const ua = `${o.ua || DESKTOP} E2E-AB-${name}-${RUN}`; // A new visitor each, so the counter's caps never bite.
  const context = await browser.newContext({ userAgent: ua, viewport: o.ua === PHONE ? { width: 390, height: 844 } : { width: 1280, height: 900 } });
  await context.route('**/*', async (route) => {
    const url = route.request().url();
    if (url.startsWith(origin)) return route.continue();
    if (o.block && (url.includes(PROBE_HOST) || url.includes(PROBE2_HOST) || url.includes('googletagmanager.com'))) return route.abort('blockedbyclient');
    if (o.shields && url.includes(PROBE2_HOST)) return route.abort('blockedbyclient');
    if (o.hang && url.includes(PROBE_HOST)) { await sleep(6000); return route.fulfill({ status: 200, body: '' }).catch(() => {}); }
    return route.fulfill({ status: 200, contentType: 'application/javascript', body: '/* stub */' });
  });
  if (o.tag !== false) {
    // The page as a site with Google's tag serves it.
    await context.route(POST.url, async (route) => {
      const res = await route.fetch();
      const body = (await res.text()).replace('</head>', `<script async src="${TAG}"></script></head>`);
      return route.fulfill({ response: res, body });
    });
  }
  if (o.hide) {
    await context.addInitScript((cls) => {
      document.addEventListener('DOMContentLoaded', () => {
        const s = document.createElement('style');
        s.textContent = `.${cls}{display:none!important}`;
        document.head.appendChild(s);
      });
    }, o.hide);
  }
  if (o.brave) {
    await context.addInitScript(() => { Object.defineProperty(navigator, 'brave', { value: { isBrave: () => Promise.resolve(true) } }); });
  }
  if (o.cookie) {
    await context.addCookies([{ name: o.cookie[0], value: o.cookie[1], url: origin }]);
  }
  if (o.cookieLater) {
    // Another script (a membership callback, say) sets the cookie 300 ms after the checks start, i.e.
    // after the bait goes in and before it is read; the view must still carry the cookie flag.
    await context.addInitScript((c) => {
      new MutationObserver((list, obs) => {
        for (const m of list) for (const n of m.addedNodes) {
          if (n.className && String(n.className).includes('Ad728x90')) {
            obs.disconnect();
            window.__cookieBefore = document.cookie;
            setTimeout(() => { document.cookie = `${c}; path=/`; }, 300);
            return;
          }
        }
      }).observe(document, { childList: true, subtree: true });
    }, o.cookieLater);
  }
  const beacons = [];
  let loaded = 0;
  context.on('request', (req) => {
    if (!req.url().includes('/precision-analytics/v1/c')) return;
    const body = JSON.parse(req.postData() || '{}');
    if (body.pv) beacons.push({ body, at: Date.now() - loaded, type: req.resourceType() });
  });
  const page = await context.newPage();
  page.on('console', (m) => { if (m.type() === 'error' && !/favicon|ERR_BLOCKED_BY_CLIENT|Failed to load resource/.test(m.text())) consoleErrors.push(`${name}: ${m.text()}`); });
  page.on('pageerror', (e) => consoleErrors.push(`${name}: ${e}`));
  await page.goto(POST.url, { waitUntil: 'load' });
  loaded = Date.now();
  if (o.leave) {
    await sleep(o.leave);
    await page.goto(`${fx.home}/?left=${RUN}`, { waitUntil: 'load' });
    await sleep(1500);
  } else {
    const end = Date.now() + 4000;
    while (!beacons.length && Date.now() < end) await sleep(50);
    await sleep(400); // Any second beacon would be a bug.
  }
  const script = o.leave ? 1 : await page.locator('script#precision-analytics-counter').count();
  const cookieBefore = o.cookieLater ? await page.evaluate(() => window.__cookieBefore) : undefined;
  await context.close();
  return { beacons, script, post: POST.id, cookieBefore };
}

const clean = await reader('clean');
ok(clean.script === 1 || clean.beacons.length === 1, 'the post carries the counter script');
ok(clean.beacons.length === 1 && clean.beacons[0].body.ab === 8 && clean.beacons[0].body.p === clean.post, 'no blocker: one beacon, Google\'s tag answered (ab 8)', JSON.stringify(clean.beacons));
ok(clean.beacons[0]?.at < 2300, '…sent once the bait is read, before the 2.5 s deadline', String(clean.beacons[0]?.at));

const blocked = await reader('request', { block: true });
ok(blocked.beacons.length === 1 && blocked.beacons[0].body.ab === (2 | 8 | 16 | 64), 'a request blocker: both ad requests refused, Google\'s tag refused (ab 90)', JSON.stringify(blocked.beacons));

const hidden = await reader('hide', { hide: 'Ad728x90' });
ok(hidden.beacons.length === 1 && hidden.beacons[0].body.ab === (1 | 8), 'an element hider (one bait class): the bait hidden (ab 9)', JSON.stringify(hidden.beacons));

const brave = await reader('brave', { brave: true, cookie: ['member', '1'] });
ok(brave.beacons.length === 1 && brave.beacons[0].body.ab === (4 | 8 | 32), 'Brave, with a member\'s cookie (ab 44)', JSON.stringify(brave.beacons));

const shields = await reader('shields', { brave: true, shields: true });
ok(shields.beacons.length === 1 && shields.beacons[0].body.ab === (4 | 8 | 64), 'Brave\'s standard Shields: the first ad request answered, the bait shown, the second refused (ab 76)', JSON.stringify(shields.beacons));

const phone = await reader('phone', { ua: PHONE, tag: false, cookie: ['notmember', '1'] });
ok(phone.beacons.length === 1 && phone.beacons[0].body.ab === 0, 'a phone on a page without Google\'s tag, with another cookie: nothing (ab 0)', JSON.stringify(phone.beacons));

const later = await reader('cookie-later', { cookieLater: 'member=1' });
ok(typeof later.cookieBefore === 'string' && !later.cookieBefore.includes('member=1'), 'cookie set during the view: not there when the checks started', String(later.cookieBefore));
ok(later.beacons.length === 1 && later.beacons[0].body.ab === (8 | 32), '…but there when the beacon went: the member\'s cookie counts (ab 40)', JSON.stringify(later.beacons));

const pending = await reader('pending', { hang: true });
ok(pending.beacons.length === 1 && pending.beacons[0].body.ab === 8 && pending.beacons[0].at >= 2200, 'a probe still pending at the deadline is not blocked; sent at ~2.5 s', JSON.stringify(pending.beacons));

const left = await reader('leave', { leave: 150 });
let leftCounted = 0;
for (let i = 0; i < 20 && (leftCounted = counted([left.post])) < 1; i++) await sleep(150);
ok(leftCounted === 1, 'a reader who leaves at once is still counted (the beacon goes as the page does)', String(leftCounted));
ok(left.beacons.every((b) => !('ab' in b.body)) && left.beacons.length <= 1, '…once, without the checks', JSON.stringify(left.beacons));

await browser.close();

const after = tally();
const delta = (key) => (after[key] || 0) - (tallyBefore[key] || 0);
ok(delta('0:8') === 2 && delta('0:90') === 1 && delta('0:9') === 1 && delta('0:44') === 1 && delta('0:76') === 1 && delta('0:40') === 1 && delta('1:0') === 1, 'DB: today\'s tally by device and flags (desktop 8 ×2, 90, 9, 44, 76, 40; phone 0)', JSON.stringify({ before: tallyBefore, after }));
const total = Object.values(after).reduce((a, b) => a + b, 0) - Object.values(tallyBefore).reduce((a, b) => a + b, 0);
ok(total === 8, 'DB: 8 samples — the reader who left isn\'t in the tally', String(total));
ok(counted() === 9, 'DB: 9 counted views — every reader', String(counted()));
ok(consoleErrors.length === 0, 'no console errors', consoleErrors.join(' | '));

wp(`$o = get_option( "precision_analytics" ); $o["counter"]["adblock"] = false; update_option( "precision_analytics", $o ); foreach ( [ ${made.join(', ')} ] as $id ) { wp_delete_post( $id, true ); }`);
sql(`DELETE FROM wp_pa_pageviews WHERE post_id IN (${made.join(',')}); DELETE FROM wp_pa_view_totals WHERE post_id IN (${made.join(',')});`);
console.log(fails ? `\n${fails} FAILED` : '\nALL PASSED');
process.exit(fails ? 1 : 0);
