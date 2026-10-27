// Runs the generated beacon script (Clicks::script()) in a fake browser and
// prints what it sent in each scenario, as JSON, for ClicksBeaconScriptTest.
//
//   node tests/js/beacon-harness.cjs <file-with-the-script>
'use strict';

const vm = require('vm');
const fs = require('fs');

const src = fs.readFileSync(process.argv[2], 'utf8');

function page({ random = 0.7318273645, prerendering = false, beaconOk = true } = {}) {
  const listeners = {};
  const captures = {};
  const sent = [];
  const document = {
    prerendering,
    addEventListener(type, fn, opts) {
      (listeners[type] = listeners[type] || []).push(fn);
      (captures[type] = captures[type] || []).push(opts === true || !!(opts && opts.capture));
    },
  };
  class Blob { constructor(parts, opts) { this.text = parts.join(''); this.type = opts.type; } }
  const ctx = {
    document,
    Blob,
    navigator: {
      sendBeacon(url, blob) {
        if (beaconOk) sent.push({ via: 'beacon', url, type: blob.type, body: JSON.parse(blob.text) });
        return beaconOk;
      },
    },
    fetch(url, init) {
      sent.push({ via: 'fetch', url, body: JSON.parse(init.body), keepalive: init.keepalive, credentials: init.credentials, contentType: init.headers['Content-Type'] });
      return Promise.resolve();
    },
    __random: () => random,
  };
  vm.runInNewContext('Math.random = __random;\n' + src, ctx);

  const link = (post, href) => {
    const a = { getAttribute: (n) => (n === 'data-pa-click' ? String(post) : n === 'href' ? href : null) };
    a.closest = () => a;
    return a;
  };
  const inside = (a) => ({ closest: () => a }); // e.g. an <img> inside the link
  const plain = { closest: () => null }; // not inside a tracked link
  const fire = (type, target, extra = {}) => (listeners[type] || []).forEach((fn) => fn({ type, target, isTrusted: true, button: 0, ...extra }));
  return { sent, link, inside, plain, fire, listeners, captures };
}

const out = {};

// Clicks (no view sampled: random 0.73 with r=10).
let p = page();
const A = p.link(501, 'https://aff.example/a');
const B = p.link(501, 'https://aff.example/b');
const C = p.link(501, 'https://aff.example/c');
p.fire('click', A);
out.first = p.sent.slice();
p.fire('click', A);
p.fire('click', p.inside(A));
out.repeat = p.sent.length;
p.fire('click', B, { isTrusted: false });
out.untrusted = p.sent.length;
p.fire('auxclick', B, { button: 1 });
out.middle = p.sent.slice(-1)[0];
p.fire('auxclick', C, { button: 2 });
out.right = p.sent.length;
p.fire('click', p.plain);
out.plain = p.sent.length;
p.fire('click', p.inside(C));
out.child = p.sent.slice(-1)[0];
out.capture = Object.fromEntries(Object.keys(p.captures).sort().map((t) => [t, p.captures[t]]));

// sendBeacon refused (or missing) → keepalive fetch.
p = page({ beaconOk: false });
p.fire('click', p.link(501, 'https://aff.example/a'));
out.fallback = p.sent;

// Views: sampled 1 in r.
out.viewSampled = page({ random: 0.05 }).sent;
out.viewSkipped = page({ random: 0.15 }).sent;

// Prerendered page: nothing until it is actually shown, then one view.
p = page({ random: 0.05, prerendering: true });
out.prerenderBefore = p.sent.length;
(p.listeners.prerenderingchange || []).forEach((fn) => fn({}));
out.prerenderAfter = p.sent;

process.stdout.write(JSON.stringify(out));
