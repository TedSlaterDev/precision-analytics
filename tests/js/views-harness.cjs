// Runs the view count script (ViewCount::script()) against a fake page with
// three counts (two of one post, one short) and answers its /views request,
// printing what it asked for and each count's text after, as JSON, for
// ViewCountTest.
//
//   node tests/js/views-harness.cjs <file-with-the-script> <mode>
//
// ok:     /views answers.
// failed: /views fails (the printed counts stay).
'use strict';

const vm = require('vm');
const fs = require('fs');

const src = fs.readFileSync(process.argv[2], 'utf8');
const mode = process.argv[3] || 'ok';

const count = (id, short, n, label) => {
  const el = { attrs: { 'data-pa-views-id': String(id) }, n: { textContent: n }, l: { textContent: label } };
  if (short) el.attrs['data-pa-views-short'] = '';
  el.getAttribute = (a) => (a in el.attrs ? el.attrs[a] : null);
  el.hasAttribute = (a) => a in el.attrs;
  el.querySelector = (sel) => (sel === '.pa-views-count__n' ? el.n : sel === '.pa-views-count__label' ? el.l : null);
  return el;
};
const els = [count(9, false, '600', 'views'), count(5, true, '2.4k', 'views'), count(9, true, '600', 'views')];
const document = { readyState: 'complete', querySelectorAll: (sel) => (sel === '[data-pa-views-id]' ? els : []), addEventListener() {} };
let asked = '';
const fetch = (url) => {
  asked = url;
  if (mode === 'failed') return Promise.reject(new Error('offline'));
  return Promise.resolve({ ok: true, json: () => Promise.resolve({ views: { 5: { full: '2,480', short: '2.5k', label: 'views' }, 9: { full: '1', short: '1', label: 'view' } } }) });
};
const window = { requestIdleCallback: (fn) => fn(), fetch };
vm.runInNewContext(src, { document, window, fetch, Date, Math, setTimeout });
setTimeout(() => {
  process.stdout.write(JSON.stringify({ asked, shown: els.map((e) => e.n.textContent + ' ' + e.l.textContent) }));
}, 20);
