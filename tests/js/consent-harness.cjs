// Runs the tracking scripts Gtag / DataLayer print (with "Load Google's tag
// only after consent" on) against a fake page, plays a consent banner, and
// prints the scripts the page added (Google's tag or the GTM container) as
// JSON, for ConsentLoaderTest.
//
//   node tests/js/consent-harness.cjs <file-with-the-scripts> <mode>
//
// none:   no banner answer yet.
// accept: the banner calls precisionAnalytics.updateConsent() with analytics
//         granted, twice (a second answer must not load the tag again).
// direct: the banner sends gtag("consent","update", …) itself.
// before: a banner earlier in <head> granted before these scripts ran.
// ads:    only ad storage granted.
// deny:   analytics declined.
// region: an earlier banner's default grants analytics in the US only.
'use strict';

const vm = require('vm');
const fs = require('fs');

const src = fs.readFileSync(process.argv[2], 'utf8');
const mode = process.argv[3] || 'none';

const added = [];
const element = (tag) => ({ tagName: tag.toUpperCase(), src: '', id: '', async: false });
const document = {
  createElement: element,
  head: { appendChild(el) { added.push({ src: el.src, id: el.id, async: el.async }); } },
  getElementsByTagName: () => [{ parentNode: { insertBefore(el) { added.push({ src: el.src, id: el.id, async: el.async }); } } }],
};
const context = { document, Date, Math, JSON };
context.window = context;
vm.createContext(context);

const args = (...a) => `(function(){return arguments;})(${a.map((x) => JSON.stringify(x)).join(',')})`;
if (mode === 'before') vm.runInContext(`window.dataLayer=[${args('consent', 'update', { analytics_storage: 'granted' })}];`, context);
if (mode === 'region') vm.runInContext(`window.dataLayer=[${args('consent', 'default', { analytics_storage: 'granted', region: ['US'] })}];`, context);

vm.runInContext(src, context);
const loadedAtStart = added.length;

const update = (state) => context.precisionAnalytics.updateConsent(state);
if (mode === 'accept') { update({ analytics_storage: 'granted', ad_storage: 'granted' }); update({ analytics_storage: 'granted' }); }
if (mode === 'direct') context.gtag('consent', 'update', { analytics_storage: 'granted' });
if (mode === 'ads') update({ ad_storage: 'granted' });
if (mode === 'deny') update({ analytics_storage: 'denied' });

process.stdout.write(JSON.stringify({
  atStart: loadedAtStart,
  added,
  queued: (context.dataLayer || []).map((a) => (a && a[0] !== undefined ? [a[0], typeof a[1] === 'string' ? a[1] : typeof a[1]] : Object.keys(a || {}))),
}));
