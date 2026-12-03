// Runs the reader script (Render::script()) against a fake page with two
// Trending Now boxes of one list ("7d.0", two stories each) and one of the
// trending list, answers its /now request, and prints each box's stories
// (data-pa-id, in order) as JSON, for ReaderBoxScriptTest.
//
//   node tests/js/box-harness.cjs <file-with-the-script> <mode>
//
// enough: /now's 7d.0 list has enough stories for both boxes.
// short:  it has three, two of them the second box's — not enough for both
//         (refreshing the first alone would repeat the second's stories).
// plain:  a plain "Trending:" line with link tracking, refreshed to the top
//         story; prints its link's class, href and headline.
// offset: on story 6's page, a box of two that skips the top two places and
//         shows authors and dates, then a box of two of the same list; prints
//         the first box's ranks, authors, dates and datetimes too (story 9
//         has no date).
// offsetshort: the same boxes, with too short a list for the first.
// seq:    two boxes of one list where the server's second (data-pa-seq="1")
//         sits first on the page — refilled in the server's order.
// nothing: /now's answer with reader features off (NowEndpoint::nothing()) —
//         every box keeps what the server printed.
'use strict';

const vm = require('vm');
const fs = require('fs');

const src = fs.readFileSync(process.argv[2], 'utf8');
const mode = process.argv[3] || 'enough';

const node = (attrs = {}) => ({
  attrs: { ...attrs },
  children: [],
  getAttribute(n) { return n in this.attrs ? String(this.attrs[n]) : null; },
  setAttribute(n, v) { this.attrs[n] = v; },
  removeAttribute(n) { delete this.attrs[n]; },
  hasAttribute(n) { return n in this.attrs; },
  textContent: '',
});
const item = (id) => {
  const li = node({ 'data-pa-id': id });
  li.fields = {};
  for (const f of ['link', 'title', 'rank', 'views', 'author', 'date']) li.fields[f] = node();
  li.querySelector = (sel) => li.fields[(sel.match(/data-pa-f=(\w+)/) || [])[1]] || null;
  li.cloneNode = () => item(0);
  return li;
};
const box = (src, ids, extra = {}) => {
  const b = node({ 'data-pa-box': '', 'data-pa-count': ids.length, 'data-pa-current': 0, 'data-pa-layout': 'list', ...extra });
  if (src) b.attrs['data-pa-src'] = src;
  const list = node();
  list.children = ids.map(item);
  list.replaceChildren = (frag) => { list.children = frag.kids; };
  const tpl = node();
  tpl.content = { firstElementChild: item(0) };
  b.querySelector = (sel) => (sel === '[data-pa-list]' ? list : sel === 'template[data-pa-tpl]' ? tpl : null);
  b.list = list;
  return b;
};

// The plain layout's story is the link itself: <a class="mostpopular-ID"><span class="mostpopular-title">.
const link = (id) => {
  const a = node({ href: '/old/' });
  a.className = 'mostpopular-' + id;
  a.title = node();
  a.querySelector = (sel) => (sel === '.mostpopular-title' ? a.title : null);
  a.cloneNode = () => link(0);
  return a;
};
const plainBox = () => {
  const b = node({ 'data-pa-box': '', 'data-pa-count': 1, 'data-pa-current': 0, 'data-pa-layout': 'plain', 'data-pa-src': '7d.0', 'data-pa-utm': 'website_link_trending' });
  const list = node();
  list.children = [link(1)];
  list.replaceChildren = (frag) => { list.children = frag.kids; };
  const tpl = node();
  tpl.content = { firstElementChild: link(0) };
  b.querySelector = (sel) => (sel === '[data-pa-list]' ? list : sel === 'template[data-pa-tpl]' ? tpl : null);
  b.list = list;
  return b;
};

const offset = mode === 'offset' || mode === 'offsetshort';
const boxes = mode === 'plain' ? [plainBox()]
  : offset ? [box('7d.0', [1, 2], { 'data-pa-offset': 2, 'data-pa-author': '', 'data-pa-date': '', 'data-pa-current': 6 }), box('7d.0', [3, 4], { 'data-pa-current': 6 })]
  : mode === 'seq' ? [box('7d.0', [3, 4], { 'data-pa-seq': 1 }), box('7d.0', [1, 2])]
  : [box('7d.0', [1, 2]), box('7d.0', [3, 4]), box('', [10, 11])];
const story = (id) => ({ id, title: 'Story ' + id, url: 'https://example.test/' + id + '/', views: '', views_short: '', thumb: null, image: null, author: 'by Writer ' + id, ...(id === 9 ? { date: '' } : { date: 'November ' + id + ', 2026', date_iso: '2026-11-0' + id + 'T12:00:00+00:00' }) });
const reply = mode === 'nothing' ? { now: 1000, at: 0, items: [], trending: [], reading: {}, reading_at: 0, lists: {} } : {
  now: 1000, at: 1000, trending: [], reading: {}, reading_at: 0,
  items: [12, 13].map(story),
  lists: { '7d.0': (mode === 'short' ? [3, 4, 5] : mode === 'offset' ? [5, 6, 7, 8, 9, 10, 11] : mode === 'offsetshort' ? [5, 6, 7, 8] : [5, 6, 7, 8, 9]).map(story) },
};

const document = {
  readyState: 'complete',
  querySelectorAll: (sel) => (sel === '[data-pa-box]' ? boxes : []),
  createDocumentFragment: () => ({ kids: [], appendChild(k) { this.kids.push(k); } }),
  addEventListener() {},
};
let asked = '';
const fetch = (url) => { asked = url; return Promise.resolve({ ok: true, json: () => Promise.resolve(reply) }); };
const window = { requestIdleCallback: (fn) => fn() };

vm.runInNewContext(src, { document, window, fetch, Date, Math, Object, Array, encodeURIComponent, setTimeout });
setTimeout(() => {
  if (mode === 'plain') {
    const a = boxes[0].list.children[0];
    process.stdout.write(JSON.stringify({ asked, links: boxes[0].list.children.length, cls: a.className, href: a.getAttribute('href'), title: a.title.textContent, id: a.getAttribute('data-pa-id') }));
    return;
  }
  const first = boxes[0].list.children;
  process.stdout.write(JSON.stringify({ asked, boxes: boxes.map((b) => b.list.children.map((li) => +li.getAttribute('data-pa-id'))), ranks: first.map((li) => String(li.fields.rank.textContent)), authors: first.map((li) => li.fields.author.textContent), dates: first.map((li) => li.fields.date.textContent), datetimes: first.map((li) => li.fields.date.getAttribute('datetime')) }));
}, 20);
