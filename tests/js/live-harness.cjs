// Runs the generated Live refresh script (ReportsPage::liveScript()) in a fake
// browser — a clock, an interval the harness ticks, scripted admin-ajax
// replies — and prints what happened in each scenario as JSON, for
// ReportsLiveScriptTest.
//
//   node tests/js/live-harness.cjs <file-with-the-script>
'use strict';

const vm = require('vm');
const fs = require('fs');

const src = fs.readFileSync(process.argv[2], 'utf8');

function element(tag) {
  return {
    tag,
    className: '',
    children: [],
    attrs: {},
    _text: '',
    href: '',
    set textContent(v) { this._text = String(v); this.children = []; },
    get textContent() { return this._text + this.children.map((c) => c.textContent).join(''); },
    appendChild(c) { this.children.push(c); return c; },
    setAttribute(name, value) { this.attrs[name] = String(value); },
    addEventListener() {},
  };
}

// A server-rendered Live panel: its figures and the foot that dates them.
const PANEL = '<p data-fetched="999999990" data-now="999999990" data-fetched-label="3:04 pm">server copy</p>';

function scenario({ now, html = PANEL, hidden = false, replies = [], start = 1_000_000_000_000, printed = true }) {
  let clock = start;
  let interval = null;
  const requests = [];
  const handlers = {};
  const jq = {};
  const box = {
    _html: html,
    children: [],
    offsetParent: hidden ? null : {},
    set innerHTML(v) { this._html = String(v); this.children = []; },
    get innerHTML() { return this._html; },
    set textContent(v) { this._html = String(v); this.children = []; },
    querySelector(sel) {
      if (sel === '.pa-live-status') return this.children.find((c) => c.className.includes('pa-live-status')) || null;
      if (sel === '[data-fetched]') {
        const html = this._html;
        if (!/data-fetched="/.test(html)) return null;
        return { getAttribute: (name) => { const m = new RegExp(' ' + name + '="([^"]*)"').exec(html); return m ? m[1] : null; } };
      }
      return null;
    },
    insertBefore(c) { this.children.unshift(c); return c; },
    get firstChild() { return this.children[0] || null; },
  };
  // The status line the page prints beside the box (or that the script creates there).
  let statusEl = null;
  let createdText = null;
  if (printed) {
    statusEl = element('p');
    statusEl.className = 'pa-live-status pa-warn';
    statusEl.attrs.role = 'status';
  }
  box.parentNode = { insertBefore(el) { statusEl = el; createdText = el.textContent; return el; } };
  const document = {
    visibilityState: 'visible',
    getElementById: (id) => (/-status$/.test(id) ? statusEl : box),
    addEventListener(type, fn) { (handlers[type] = handlers[type] || []).push(fn); },
    createElement: element,
    createTextNode: (t) => ({ textContent: t }),
  };
  class FakeDate {
    constructor(v) { this.v = v === undefined ? clock : v; }
    static now() { return clock; }
    toLocaleTimeString(locale, o) { return 'T' + Math.round(this.v / 1000) + (o && o.timeZone ? '@' + o.timeZone : ''); }
  }
  const window = {
    location: { reload() {} },
    jQuery: () => ({ on(event, fn) { jq[event] = fn; } }),
  };
  window.fetch = (url, init) => {
    requests.push(String(init.body));
    const reply = replies.shift();
    if (reply === 'pending') return new Promise(() => {});
    if (reply === 'reject') return Promise.reject(new Error('offline'));
    const r = reply || { status: 200, text: JSON.stringify({ success: true, data: { html: '<p>fresh</p>' } }) };
    return Promise.resolve({ status: r.status, text: () => Promise.resolve(r.text) });
  };
  const ctx = {
    document,
    window,
    fetch: window.fetch,
    URLSearchParams,
    Date: FakeDate,
    setInterval(fn) { interval = fn; return 1; },
    clearInterval() { interval = null; },
    Number,
    JSON,
  };
  // The script's own setting decides whether it loads at once (the widget) or not (the Live tab).
  vm.runInNewContext(now ? src : src.replace('"now":true', '"now":false'), ctx);
  const settle = () => new Promise((r) => setImmediate(r));
  return {
    box,
    requests,
    async tick(ms) { clock += ms; if (interval) interval(); await settle(); await settle(); },
    async show() { box.offsetParent = {}; if (jq['postbox-toggled']) jq['postbox-toggled'](); await settle(); await settle(); },
    stopped: () => interval === null,
    status: () => (statusEl ? statusEl.textContent : ''),
    role: () => (statusEl && statusEl.attrs ? statusEl.attrs.role || '' : ''),
    created: () => createdText,
    settle,
  };
}

(async () => {
  const out = {};

  // One request at a time: a slow refresh isn't joined by the next tick's.
  let s = scenario({ now: true, replies: ['pending'] });
  await s.settle();
  await s.tick(61000);
  await s.tick(61000);
  out.busy = { requests: s.requests.length, compact: s.requests[0] };

  // An expired session stops polling and asks for a reload.
  s = scenario({ now: true, replies: [{ status: 403, text: '-1' }] });
  await s.settle(); await s.settle();
  await s.tick(61000);
  out.expired = { requests: s.requests.length, status: s.status(), stopped: s.stopped() };

  // A failed refresh keeps the figures and says so; the next success clears it.
  s = scenario({ now: false, replies: [{ status: 504, text: '<html>Gateway Timeout</html>' }] });
  await s.tick(30000);
  const early = s.requests.length;
  await s.tick(31000);
  const failed = { status: s.status(), html: s.box.innerHTML };
  await s.tick(61000);
  out.recover = { early, requests: s.requests.length, failed, after: { status: s.status(), html: s.box.innerHTML } };

  // The widget's first load failing replaces "Loading…".
  s = scenario({ now: true, html: '<p>Loading…</p>', replies: ['reject'] });
  await s.settle(); await s.settle();
  out.firstFail = { html: s.box.innerHTML, status: s.status(), role: s.role() };

  // …and so does an expired page on its first load.
  s = scenario({ now: true, html: '<p>Loading…</p>', replies: [{ status: 403, text: '-1' }] });
  await s.settle(); await s.settle();
  out.firstExpired = { html: s.box.innerHTML, status: s.status() };

  // A Live tab that opened on an error (no figures): a failed refresh doesn't claim "the last figures".
  s = scenario({ now: false, html: '<div class="notice">Couldn’t load this from Google</div>', replies: ['reject'] });
  await s.tick(61000);
  out.noFigures = { status: s.status(), html: s.box.innerHTML };

  // No status line printed: the script makes one, empty, before saying anything in it.
  s = scenario({ now: true, html: '<p>Loading…</p>', printed: false, replies: ['reject'] });
  await s.settle(); await s.settle();
  out.made = { createdEmpty: s.created() === '', role: s.role(), status: s.status() };

  // Reporting turned off: "stop" ends polling.
  s = scenario({ now: true, replies: [{ status: 200, text: JSON.stringify({ success: true, data: { html: '<p>off</p>', stop: true } }) }] });
  await s.settle(); await s.settle();
  await s.tick(61000);
  out.stop = { requests: s.requests.length, html: s.box.innerHTML, stopped: s.stopped() };

  // A hidden or collapsed widget asks nothing until it is shown.
  s = scenario({ now: true, hidden: true });
  await s.settle();
  await s.tick(61000);
  await s.tick(61000);
  const hiddenRequests = s.requests.length;
  await s.show();
  out.hidden = { whileHidden: hiddenRequests, afterShow: s.requests.length };

  // Figures that stopped updating are labelled with the server's time label —
  // judged by the server's clock (this browser's runs an hour fast).
  const server = Math.round((1_000_000_000_000 - 3_600_000) / 1000);
  const foot = (fetched, now) => '<p data-fetched="' + fetched + '" data-now="' + now + '" data-fetched-label="3:04 pm">x</p>';
  s = scenario({ now: false, html: foot(server - 400, server) });
  await s.tick(30000);
  out.old = { status: s.status(), requests: s.requests.length };

  // An old copy served by successful refreshes keeps its label (no blink each minute).
  const oldPanel = foot(server - 400, server);
  s = scenario({ now: false, html: oldPanel, replies: [{ status: 200, text: JSON.stringify({ success: true, data: { html: oldPanel } }) }] });
  await s.tick(61000);
  out.oldStays = { status: s.status(), requests: s.requests.length };

  // A browser clock ten minutes fast doesn't make fresh figures look old.
  const fast = Math.round((1_000_000_000_000 - 600_000) / 1000);
  s = scenario({ now: false, html: foot(fast - 60, fast) });
  await s.tick(30000);
  out.skewed = { status: s.status() };

  process.stdout.write(JSON.stringify(out));
})();
