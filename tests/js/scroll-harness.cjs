// Runs the scroll depth script (Events::scrollScript()) against a fake page
// and scrolls it, printing the gtag() calls and whether it still listens, as
// JSON, for EventsTest.
//
//   node tests/js/scroll-harness.cjs <file-with-the-script> <mode>
//
// read:   a 4,000 px page in a 1,000 px window, read to the end in steps.
// grows:  a page that loads more as it goes (the end moves down).
// fast:   one flick to the end — the scroll events after the first come
//         within half a second, so the check after it must catch the end.
// nogtag: gtag isn't on the page (a visitor left out by sampling).
'use strict';

const vm = require('vm');
const fs = require('fs');

const src = fs.readFileSync(process.argv[2], 'utf8');
const mode = process.argv[3] || 'read';

const calls = [];
const listeners = {};
const timers = [];
const page = { height: 4000, y: 0 };
const root = { get scrollHeight() { return page.height; }, get offsetHeight() { return page.height; }, get scrollTop() { return page.y; }, clientHeight: 1000 };
const window = {
  get pageYOffset() { return page.y; },
  innerHeight: 1000,
  addEventListener(type, fn) { (listeners[type] = listeners[type] || []).push(fn); },
  removeEventListener(type, fn) { listeners[type] = (listeners[type] || []).filter((f) => f !== fn); },
};
const document = { documentElement: root, body: { scrollHeight: 0, offsetHeight: 0 } };
const context = { window, document, Date, Math, setTimeout: (fn) => timers.push(fn) };
if (mode !== 'nogtag') context.gtag = (...args) => calls.push(args);
vm.runInNewContext(src, context);

// Scroll to y: the scroll event, then the half-second check after it.
const scrollTo = (y) => {
  page.y = y;
  (listeners.scroll || []).slice().forEach((fn) => fn());
  while (timers.length) timers.shift()();
};

const steps = [];
const sentNow = () => calls.map((c) => c[2].percentage);
if (mode === 'fast') {
  page.y = 0;
  (listeners.scroll || []).slice().forEach((fn) => fn()); // Checked at once: 25%.
  steps.push(sentNow());
  page.y = 3000;
  (listeners.scroll || []).slice().forEach((fn) => fn()); // Within the half second: not checked yet.
  steps.push(sentNow());
  while (timers.length) timers.shift()(); // Half a second later, at rest at the end.
  steps.push(sentNow());
} else if (mode === 'grows') {
  page.height = 2000;
  scrollTo(400);   // bottom at 1,400 of 2,000: 25% and 50%.
  steps.push(sentNow());
  page.height = 6000; // More stories load.
  scrollTo(2600);  // bottom at 3,600 of 6,000: 50% already sent; 75% is now 4,500.
  steps.push(sentNow());
  scrollTo(5000);  // bottom at 6,000: 75% and 100%.
  steps.push(sentNow());
} else {
  scrollTo(0);     // bottom at 1,000: 25% of 4,000.
  steps.push(sentNow());
  scrollTo(1500);  // 2,500: 50%.
  steps.push(sentNow());
  scrollTo(2100);  // 3,100: 75%.
  steps.push(sentNow());
  scrollTo(2996);  // 3,996: within 5 px of the end, 100%.
  steps.push(sentNow());
  scrollTo(0);
  scrollTo(3000);  // Back up and down again: nothing more.
  steps.push(sentNow());
}

process.stdout.write(JSON.stringify({ steps, calls, listening: (listeners.scroll || []).length }));
