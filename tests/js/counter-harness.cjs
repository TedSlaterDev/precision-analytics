// Runs the site view counter's script (Counter::script()) in a fake browser
// and prints what it sent in each scenario, as JSON, for CounterTest.
//
//   node tests/js/counter-harness.cjs <file-with-the-script>
'use strict';

const vm = require('vm');
const fs = require('fs');

const src = fs.readFileSync(process.argv[2], 'utf8');

function page({ random = 0.5, prerendering = false, beaconOk = true } = {}) {
  const listeners = {};
  const sent = [];
  let draws = 0;
  const document = {
    prerendering,
    addEventListener(type, fn) { (listeners[type] = listeners[type] || []).push(fn); },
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
      sent.push({ via: 'fetch', url, body: JSON.parse(init.body), keepalive: init.keepalive, credentials: init.credentials });
      return Promise.resolve();
    },
    // The first draw decides; later ones make the nonce.
    __random: () => (draws++ === 0 ? random : 0.123456789),
  };
  vm.runInNewContext('Math.random = __random;\n' + src, ctx);
  return { sent, listeners };
}

const out = {};
// r = 100: a draw under 1/100 sends, one at or over it doesn't.
out.sampled = page({ random: 0.0099 }).sent;
out.skipped = page({ random: 0.01 }).sent;
out.fallback = page({ random: 0.001, beaconOk: false }).sent;

let p = page({ random: 0.001, prerendering: true });
out.prerenderBefore = p.sent.length;
(p.listeners.prerenderingchange || []).forEach((fn) => fn({}));
out.prerenderAfter = p.sent;

process.stdout.write(JSON.stringify(out));
