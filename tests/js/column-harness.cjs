// Runs the generated Views (7d) column script (AuthorViews::columnScript()) in
// a fake Posts screen and prints what it asked for and showed, as JSON, for
// AuthorViewsColumnScriptTest.
//
//   node tests/js/column-harness.cjs <file-with-the-script> [basic|publish|pending|chunks|fresh]
'use strict';

const vm = require('vm');
const fs = require('fs');

const src = fs.readFileSync(process.argv[2], 'utf8');
const scenario = process.argv[3] || 'basic';

function classes(list) {
  const set = new Set(list);
  return { add: (c) => set.add(c), remove: (c) => set.delete(c), contains: (c) => set.has(c), all: () => [...set] };
}

// Like a real MutationObserver on #the-list: every textContent write inside
// the list queues a record (its added node is a Text node), delivered
// asynchronously; a Quick-Edited row arrives as an added element.
const records = [];
let observer = null;
let deliveries = 0;
let looped = false;
function queue(record) {
  records.push(record);
  if (records.length === 1) {
    setImmediate(() => {
      const batch = records.splice(0);
      if (!observer) return;
      if (++deliveries > 50) { looped = true; return; }
      observer(batch);
    });
  }
}

function cell(id, hidden) {
  const td = { classList: classes(hidden ? ['column-pa_views', 'hidden'] : ['column-pa_views']) };
  let text = '…';
  return {
    td,
    get textContent() { return text; },
    set textContent(value) { text = String(value); queue({ addedNodes: [{ nodeType: 3 }] }); },
    title: '',
    classList: classes(['pa-views-cell']),
    getAttribute: (name) => (name === 'data-pa-post' ? String(id) : null),
    closest: (sel) => (sel === 'td' ? td : null),
  };
}

let replies_fresh = false;
const settle = async () => { for (let i = 0; i < 5; i++) await new Promise((r) => setImmediate(r)); };

(async () => {
  if (scenario === 'fresh') {
    replies_fresh = true;
  }
  let cells = scenario === 'chunks'
    ? Array.from({ length: 250 }, (_, i) => cell(1000 + i, false))
    : [cell(5, false), cell(6, false), cell(7, true)];
  const requests = [];
  const listeners = {};
  const toggle = { checked: false, addEventListener(type, fn) { listeners[type] = fn; } };
  const document = {
    querySelectorAll: () => cells,
    getElementById: (id) => (id === 'pa_views-hide' ? toggle : id === 'the-list' ? {} : null),
  };
  const replies = {
    '5,6': { success: true, data: { views: { 5: '1,234', 6: '0' }, stale: true, title: 'Figures from 3:00 pm', error: null } },
    '7': { success: true, data: { views: {}, stale: false, title: '', error: 'Couldn\'t load views right now.' } },
    '8': { success: true, data: { views: { 8: '77' }, stale: false, title: 'Google may withhold small numbers.', error: null } },
  };
  let release = null;
  const window = {
    MutationObserver: class { constructor(fn) { observer = fn; } observe() {} },
  };
  window.fetch = (url, init) => {
    const ids = new URLSearchParams(String(init.body)).get('ids');
    requests.push(ids);
    let reply = replies[ids];
    if (replies_fresh && ids === '5,6') {
      reply = { success: true, data: { views: { 5: '0', 6: '12' }, fresh: ['5'], fresh_title: 'Published after Google’s latest figures (up to 7:00 am).', tips: { 6: 'Includes about 10 views since 7:00 am from Google’s live report.' }, stale: false, dim: ['6'], title: '', error: null } };
    }
    if (!reply) {
      const views = {};
      ids.split(',').forEach((id) => { views[id] = String(Number(id) % 97); });
      reply = { success: true, data: { views, stale: false, title: '', error: null } };
    }
    const answer = { status: 200, text: () => Promise.resolve(JSON.stringify(reply)) };
    if (scenario === 'pending' && requests.length === 1) {
      return new Promise((resolve) => { release = () => resolve(answer); });
    }
    return Promise.resolve(answer);
  };
  const ctx = { document, window, fetch: window.fetch, URLSearchParams, setTimeout: (fn) => fn(), Object, Array, String };
  vm.runInNewContext(src, ctx);
  await settle(); await settle();
  const show = (c) => ({ text: c.textContent, title: c.title, stale: c.classList.contains('pa-stale') });
  const out = { scenario };

  if (scenario === 'chunks') {
    out.sizes = requests.map((r) => r.split(',').length);
    out.distinct = new Set(requests.join(',').split(',')).size;
    out.filled = cells.filter((c) => /^\d+$/.test(c.textContent)).length;
  } else if (scenario === 'fresh') {
    out.cells = cells.slice(0, 2).map(show);
  } else if (scenario === 'pending') {
    // Quick Edit opens while Google is still answering: an element is added.
    queue({ addedNodes: [{ nodeType: 1 }] });
    await settle();
    out.whilePending = cells.slice(0, 2).map((c) => c.textContent);
    release();
    await settle(); await settle();
    out.afterReply = cells.slice(0, 2).map((c) => c.textContent);
  } else {
    out.first = requests.slice();
    out.shown = cells.map(show);

    // Screen Options: the column switched on.
    cells[2].td.classList.remove('hidden');
    toggle.checked = true;
    listeners.change();
    await settle(); await settle();
    out.afterToggle = { requests: requests.slice(), cell7: { text: cells[2].textContent, title: cells[2].title } };

    if (scenario === 'publish') {
      // Quick Edit publishes a draft: its row comes back with a fresh "…" cell for a post never asked about.
      cells = [cells[0], cells[1], cells[2], cell(8, false)];
      queue({ addedNodes: [{ nodeType: 1 }] });
      await settle(); await settle();
      out.published = { requests: requests.slice(), cell8: show(cells[3]) };
    } else {
      // Quick Edit: the row comes back with a fresh "…" cell.
      cells = [cell(5, false), cells[1], cells[2]];
      queue({ addedNodes: [{ nodeType: 1 }] });
      await settle(); await settle();
      out.quickEdit = { requests: requests.length, cell5: show(cells[0]) };
    }
  }
  await settle();
  out.looped = looped;
  out.deliveries = deliveries;
  process.stdout.write(JSON.stringify(out));
})();
