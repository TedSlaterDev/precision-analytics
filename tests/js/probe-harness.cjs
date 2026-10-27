// Runs the generated endpoint check (SettingsPage::clicksEndpointCheck()) in a
// fake page: clicks the button with the page on $2 (https/http) and prints
// what the status line said and whether it fetched, as JSON, for
// ClicksEndpointCheckScriptTest.
//
//   node tests/js/probe-harness.cjs <file-with-the-script> <https|http>
'use strict';

const vm = require('vm');
const fs = require('fs');

const src = fs.readFileSync(process.argv[2], 'utf8');
const protocol = (process.argv[3] || 'https') + ':';

(async () => {
  let click = null;
  const fetched = [];
  const els = {
    'pa-click-probe': { addEventListener: (type, fn) => { click = fn; } },
    'pa-click-probe-out': { textContent: '' },
    'pa-click-probe-note': { textContent: '', hidden: true },
  };
  const document = { getElementById: (id) => els[id] || null };
  const window = { location: { protocol } };
  const fetch = (url) => {
    fetched.push(url);
    return Promise.resolve({ ok: true, status: 200, headers: { get: (h) => (h === 'X-PA-Click' ? 'probe' : 'direct') } });
  };
  vm.runInNewContext(src, { document, window, fetch, JSON, Date });
  click();
  await new Promise((r) => setImmediate(r));
  await new Promise((r) => setImmediate(r));
  process.stdout.write(JSON.stringify({ out: els['pa-click-probe-out'].textContent, fetched }));
})();
