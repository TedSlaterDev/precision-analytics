// Runs the tag loader Gtag / DataLayer print (through a Google tag gateway
// path, or from Google's own host) against a fake page whose script loads
// end as each scenario says, and prints the scripts the page added as JSON,
// for TagGatewayTest.
//
//   node tests/js/gateway-harness.cjs <file-with-the-scripts> '<outcomes JSON>' [grant]
//
// outcomes: { "<src>": "tag" | "page" | "error" } — "tag" loads Google's tag
// (it sets window.google_tag_manager), "page" loads something else (a web
// page answering on the path: no tag), "error" fails to load. Unlisted: "tag".
// grant: the banner grants analytics consent after the scripts ran.
'use strict';

const vm = require('vm');
const fs = require('fs');

const src = fs.readFileSync(process.argv[2], 'utf8');
const outcomes = JSON.parse(process.argv[3] || '{}');
const grant = process.argv[4] === 'grant';

const added = [];
const queue = [];
function element(tag) {
  const el = {
    tagName: tag.toUpperCase(), src: '', id: '', async: false, onload: null, onerror: null,
    removeAttribute(name) { if (name === 'id') this.id = ''; },
  };
  return el;
}
function append(el) {
  added.push(el);
  queue.push(el); // Loads end after the script that added them has run, as in a browser.
}
const document = {
  createElement: element,
  head: { appendChild: append },
  documentElement: { appendChild: append },
  getElementsByTagName: () => [{ parentNode: { insertBefore: append } }],
};
const context = { document, Date, Math, JSON };
context.window = context;
vm.createContext(context);

function settle() {
  while (queue.length) {
    const el = queue.shift();
    const how = outcomes[el.src] || 'tag';
    if (how === 'error') { if (el.onerror) el.onerror(); continue; }
    if (how === 'tag') context.google_tag_manager = context.google_tag_manager || {};
    if (el.onload) el.onload();
  }
}

vm.runInContext(src, context);
settle();
const beforeGrant = added.length;
if (grant) {
  context.precisionAnalytics.updateConsent({ analytics_storage: 'granted' });
  settle();
}

process.stdout.write(JSON.stringify({
  beforeGrant,
  added: added.map((el) => ({ src: el.src, id: el.id, async: el.async, handlers: !!(el.onload || el.onerror) })),
  tag: !!context.google_tag_manager,
}));
