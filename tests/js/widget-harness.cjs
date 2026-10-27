// Runs the generated "Your posts" widget script (AuthorViews::renderWidget())
// in a fake dashboard where the widget starts hidden, then shows it, switches
// its period, and prints what it asked for as JSON, for
// AuthorViewsColumnScriptTest.
//
//   node tests/js/widget-harness.cjs <file-with-the-script> <mode>
//
// saved:   this browser last picked "30 days"; picks, and a race between two.
// blocked: storage throws (a private window, or site data blocked).
// expired: a pick answered 403 "-1" (WordPress's reply to an old nonce).
// offline: the first load gets no reply at all.
// busy:    the first load says there are no figures to show yet (retry).
'use strict';

const vm = require('vm');
const fs = require('fs');

const src = fs.readFileSync(process.argv[2], 'utf8');
const mode = process.argv[3] || 'saved';

const strip = (h) => String(h).replace(/<[^>]+>/g, '');
const element = () => ({
  id: '', className: '', textContent: '', _h: '',
  set innerHTML(h) { this._h = h; this.textContent = strip(h); },
  get innerHTML() { return this._h; },
});

(async () => {
  const requests = [];
  const handlers = {};
  // legacy: only the key from before "Month to date" (pa_my_posts_range) is set — so it starts at the new default.
  const store = mode === 'legacy' ? { pa_my_posts_range: '30d' } : { pa_my_posts_period: '30d' };
  const status = element();
  // The box: its HTML, plus any error line put above it (replacing the HTML drops it).
  const box = {
    offsetParent: null, busy: null, err: null, _h: 'Loading…', firstChild: {},
    set innerHTML(h) { this._h = h; this.err = null; },
    get innerHTML() { return this._h; },
    appendChild(el) { this._h += '<p>' + el.textContent + '</p>'; },
    insertBefore(el) { this.err = el; },
    querySelector(sel) {
      const m = sel === '.pa-big' ? /<p class="pa-big">(.*?)<\/p>/.exec(this._h) : null;
      return m ? { innerHTML: m[1] } : null;
    },
    setAttribute(k, v) { if (k === 'aria-busy') this.busy = v; },
    removeAttribute(k) { if (k === 'aria-busy') this.busy = null; },
  };
  const shownNow = () => (box.err ? '[' + box.err.className + ': ' + box.err.textContent + ']' : '') + box._h;
  const button = (range) => ({
    pressed: null,
    getAttribute: (k) => (k === 'data-range' ? range : null),
    setAttribute(k, v) { if (k === 'aria-pressed') this.pressed = v; },
    closest() { return this; },
  });
  const buttons = ['24h', '7d', '30d', 'mtd'].map(button);
  let click = null;
  const nav = {
    querySelectorAll: () => buttons,
    addEventListener: (type, fn) => { if (type === 'click') click = fn; },
  };
  const document = {
    getElementById: (id) => ({ 'pa-my-posts': box, 'pa-my-posts-range': nav, 'pa-my-posts-status': status, 'pa-my-posts-error': box.err })[id] || null,
    createElement: () => element(),
  };
  const jq = () => ({ on: (type, fn) => { handlers[type] = fn; } });
  const window = { jQuery: jq };
  Object.defineProperty(window, 'localStorage', {
    get() {
      if (mode === 'blocked') throw new Error('SecurityError');
      return { getItem: (k) => store[k] ?? null, setItem: (k, v) => { store[k] = String(v); } };
    },
  });
  // A good answer names its period in the headline; "7 days" answers slowly, so a later pick's answer arrives first.
  const good = (range) => ({ status: 200, text: JSON.stringify({ success: true, data: { html: '<p class="pa-big"><strong>12</strong> views in ' + range + '</p><ol><li>…</li></ol>', retry: false } }) });
  let next = null; // A one-off reply for the next request.
  window.fetch = (url, init) => {
    const body = new URLSearchParams(String(init.body));
    const range = body.get('range');
    requests.push(body.get('action') + ':' + range);
    const reply = next || good(range);
    next = null;
    if (reply === 'offline') return Promise.reject(new TypeError('Failed to fetch'));
    const answer = { status: reply.status, text: () => Promise.resolve(reply.text) };
    return new Promise((resolve) => setTimeout(() => resolve(answer), range === '7d' && mode === 'saved' ? 30 : 0));
  };
  vm.runInNewContext(src, { document, window, fetch: window.fetch, URLSearchParams, setTimeout, String, JSON });
  const settle = (ms = 0) => new Promise((r) => setTimeout(r, ms));
  const pressed = () => buttons.filter((b) => b.pressed === 'true').map((b) => b.getAttribute('data-range'));
  const out = { mode };

  if (mode === 'offline') next = 'offline';
  if (mode === 'busy') next = { status: 200, text: JSON.stringify({ success: true, data: { html: '<p>Lots of these numbers were asked for in the last minute.</p>', retry: true } }) };

  await settle();
  out.hidden = requests.length;
  out.pressedAtStart = pressed();

  // Shown (Screen Options, or the postbox opened).
  box.offsetParent = {};
  handlers['postbox-toggled']();
  await settle(40);
  out.shown = { requests: requests.slice(), html: shownNow(), busy: box.busy, status: status.textContent, pressed: pressed() };

  if (mode === 'offline' || mode === 'busy') {
    // Nothing shown yet: opening it again (or the same period) asks again.
    handlers['postbox-toggled']();
    await settle(40);
    out.again = { requests: requests.slice(), html: shownNow() };
    process.stdout.write(JSON.stringify(out));
    return;
  }

  // Collapsed and opened again: already loaded, nothing more to ask.
  handlers['postbox-toggled']();
  await settle();
  out.again = requests.length;

  if (mode === 'expired') {
    // A pick after the page's nonce has expired: the figures stay, with the reason; the pick can be tried again.
    next = { status: 403, text: '-1' };
    click({ target: buttons[0] });
    await settle(5);
    out.expired = { requests: requests.slice(out.again), html: shownNow(), pressed: pressed(), status: status.textContent, busy: box.busy };
    click({ target: buttons[0] });
    await settle(5);
    out.retried = { requests: requests.slice(out.again), html: shownNow(), pressed: pressed() };
    process.stdout.write(JSON.stringify(out));
    return;
  }

  // Pick "24 hours".
  click({ target: buttons[0] });
  await settle(5);
  out.picked = { requests: requests.slice(out.again), html: shownNow(), pressed: pressed(), saved: store.pa_my_posts_period, status: status.textContent };

  // "7 days", then "30 days" before the first answers: only the newest answer shows.
  const before = requests.length;
  click({ target: buttons[1] });
  click({ target: buttons[2] });
  await settle(60);
  out.raced = { requests: requests.slice(before), html: shownNow(), busy: box.busy, pressed: pressed() };

  process.stdout.write(JSON.stringify(out));
})();
