// Runs the site view counter's script with the ad-block checks on
// (Counter::script() with AdBlock::script()) in a fake browser with a fake
// clock, and prints what each scenario sent, and when, as JSON, for
// AdBlockTest.
//
//   node tests/js/adblock-harness.cjs <script: probe + cookie> <script: neither>
//
// The first script's probes are PROBE and PROBE2 below and its cookie "member=1".
'use strict';

const vm = require('vm');
const fs = require('fs');

const full = fs.readFileSync(process.argv[2], 'utf8');
const bare = fs.readFileSync(process.argv[3], 'utf8');

const PROBE = 'https://ads.example.test/pagead/show_ads.js';
const PROBE2 = 'https://ads2.example.test/sodar/sodar2.js';
const GTAG = 'https://www.googletagmanager.com/gtag/js?id=G-TEST';

const tick = () => new Promise((r) => setImmediate(r));

// A promise the scenario settles: 'resolve', 'reject', 'pending' or 'throw'.
function answer(how) {
  if (how === 'throw') throw new TypeError('fetch failed to start');
  if (how === 'reject') return Promise.reject(new TypeError('Failed to fetch'));
  if (how === 'pending') return new Promise(() => {});
  return Promise.resolve({ type: 'opaque' });
}

async function page(o = {}) {
  const opt = Object.assign({
    src: full,
    random: 0.001, // Under 1/100: sampled.
    prerendering: false,
    hidden: false, // The bait hidden by a blocker's stylesheet.
    removed: false, // …or taken out of the page.
    probe: 'resolve',
    probe2: 'resolve',
    gtag: 'resolve', // null: the page has no Google tag.
    brave: null, // true / false: navigator.brave.isBrave() answers that.
    cookie: '',
    createThrows: false,
    steps: [[3000]], // [ms to advance] or [ms, event name to fire on document/window, or 'cookie:<new document.cookie>'].
  }, o);

  let now = 0;
  let timers = [];
  let seq = 0;
  const sent = [];
  const fetches = [];
  const created = [];
  const listeners = { document: {}, window: {} };
  let draws = 0;

  const on = (where) => ({
    addEventListener(type, fn) { (listeners[where][type] = listeners[where][type] || []).push(fn); },
    removeEventListener(type, fn) { listeners[where][type] = (listeners[where][type] || []).filter((f) => f !== fn); },
  });

  const body = {
    appendChild(el) { el.parentNode = body; el.isConnected = !opt.removed; return el; },
    removeChild(el) { el.parentNode = null; el.isConnected = false; el.taken = true; return el; },
  };
  const document = Object.assign(on('document'), {
    prerendering: opt.prerendering,
    visibilityState: 'visible',
    cookie: opt.cookie,
    body,
    documentElement: body,
    createElement(tag) {
      if (opt.createThrows) throw new Error('createElement blocked');
      const el = {
        tag,
        className: '',
        style: '',
        parentNode: null,
        isConnected: false,
        setAttribute(name, value) { if (name === 'style') this.style = value; },
        get offsetHeight() { return this.isConnected && !opt.hidden ? 1 : 0; },
      };
      created.push(el);
      return el;
    },
    querySelector(sel) {
      if (sel === 'script[src*="googletagmanager.com/"]') return opt.gtag === null ? null : { src: GTAG };
      return null;
    },
  });
  class Blob { constructor(parts, init) { this.text = parts.join(''); this.type = init.type; } }

  const ctx = {
    document,
    Blob,
    JSON,
    String,
    navigator: {
      sendBeacon(url, blob) { sent.push({ at: now, via: 'beacon', url, body: JSON.parse(blob.text) }); return true; },
    },
    getComputedStyle(el) { return { display: opt.hidden ? 'none' : 'block' }; },
    fetch(url, init) {
      fetches.push({ at: now, url, method: init && init.method, mode: init && init.mode, credentials: init && init.credentials });
      if (url === PROBE) return answer(opt.probe);
      if (url === PROBE2) return answer(opt.probe2);
      if (url === GTAG) return answer(opt.gtag);
      sent.push({ at: now, via: 'fetch', url, body: JSON.parse(init.body) });
      return Promise.resolve();
    },
    setTimeout(fn, ms) { timers.push({ at: now + (ms || 0), seq: seq++, fn }); return seq; },
    __random: () => (draws++ === 0 ? opt.random : 0.123456789),
  };
  if (opt.brave !== null) {
    ctx.navigator.brave = { isBrave: () => Promise.resolve(opt.brave) };
  }
  Object.assign(ctx, on('window'));
  ctx.window = ctx;

  vm.runInNewContext('Math.random = __random;\n' + opt.src, ctx);
  await tick();

  const advance = async (ms) => {
    const end = now + ms;
    for (;;) {
      timers.sort((a, b) => a.at - b.at || a.seq - b.seq);
      const next = timers[0];
      if (!next || next.at > end) break;
      timers.shift();
      now = next.at;
      next.fn();
      await tick();
    }
    now = end;
    await tick();
  };
  const fire = async (event) => {
    if (event === 'hidden') {
      document.visibilityState = 'hidden';
      (listeners.document.visibilitychange || []).slice().forEach((fn) => fn({}));
    } else if (event === 'pagehide') {
      (listeners.window.pagehide || []).slice().forEach((fn) => fn({}));
    } else if (event.startsWith('cookie:')) {
      document.cookie = event.slice(7); // Another script sets (or clears) cookies during the view.
    } else if (event === 'prerenderingchange') {
      document.prerendering = false;
      (listeners.document.prerenderingchange || []).slice().forEach((fn) => fn({}));
    }
    await tick();
  };

  const at = [];
  for (const [ms, event] of opt.steps) {
    await advance(ms);
    if (event) await fire(event);
    at.push(sent.length);
  }

  return {
    sent,
    sentAfterSteps: at,
    fetches,
    bait: created.map((el) => ({ className: el.className, style: el.style, taken: !!el.taken })),
    listenersLeft: (listeners.document.visibilitychange || []).length + (listeners.window.pagehide || []).length,
  };
}

(async () => {
  const out = {};
  out.clean = await page();
  out.decoyHidden = await page({ hidden: true });
  out.decoyRemoved = await page({ removed: true });
  out.probeRefused = await page({ probe: 'reject' });
  out.probePending = await page({ probe: 'pending' });
  out.probe2Refused = await page({ probe2: 'reject' });
  out.braveShields = await page({ brave: true, probe2: 'reject' }); // Brave's standard Shields: the first request answered, the bait shown.
  out.brave = await page({ brave: true });
  out.notBrave = await page({ brave: false });
  out.gtagRefused = await page({ gtag: 'reject' });
  out.noGtag = await page({ gtag: null });
  out.cookie = await page({ cookie: 'a=1; member=1; z=2' });
  out.cookieFirst = await page({ cookie: 'member=1' });
  out.cookieOther = await page({ cookie: 'notmember=1; xmember=1' });
  out.cookieSetDuring = await page({ steps: [[1000, 'cookie:a=1; member=1'], [3000]] });
  out.cookieSetLate = await page({ probe: 'pending', steps: [[2400, 'cookie:member=1'], [3000]] });
  out.cookieSetAfterSent = await page({ steps: [[2000, 'cookie:member=1'], [3000]] });
  out.cookieCleared = await page({ cookie: 'member=1', steps: [[1000, 'cookie:'], [3000]] });
  out.everything = await page({ hidden: true, probe: 'reject', probe2: 'reject', brave: true, gtag: 'reject', cookie: 'member=1' });
  out.leftEarly = await page({ steps: [[500, 'hidden'], [5000]] });
  out.pagehide = await page({ steps: [[300, 'pagehide'], [5000, 'hidden']] });
  out.hiddenAfter = await page({ steps: [[3000, 'hidden'], [3000, 'pagehide']] });
  out.throws = await page({ createThrows: true, probe: 'throw', probe2: 'throw' });
  out.sampledOut = await page({ random: 0.5 });
  out.prerender = await page({ prerendering: true, steps: [[3000], [0, 'prerenderingchange'], [3000]] });
  out.bare = await page({ src: bare, cookie: 'member=1' });
  process.stdout.write(JSON.stringify(out));
})().catch((e) => { process.stdout.write(JSON.stringify({ error: String(e && e.stack || e) })); });
