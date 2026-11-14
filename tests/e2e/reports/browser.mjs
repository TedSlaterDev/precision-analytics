// Reports (0.8.x) — the four tabs, the dashboard widgets and the Posts list
// column — driven in real Chrome against the throwaway site from
// tests/e2e/clicks/setup.sh, as an administrator, an editor and an author,
// with GA4 faked by tests/e2e/reporting/fixtures/pa-e2e-google.php.
//
//   node tests/e2e/reports/browser.mjs <scratch-dir> [screenshot-dir]
//
// Serve <scratch-dir>/wp first (temporary launch.json entry + preview_start).
import { createRequire } from 'node:module';
import { readFileSync, writeFileSync, mkdirSync, copyFileSync, existsSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
import { generateKeyPairSync } from 'node:crypto';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const { chromium } = require(process.env.PLAYWRIGHT_CORE || '/Users/ted/almanac/node_modules/playwright-core');

const E = process.argv[2];
const SHOTS = process.argv[3] || '';
if (!E) { console.error('usage: browser.mjs <scratch-dir> [screenshot-dir]'); process.exit(2); }
const HERE = dirname(fileURLToPath(import.meta.url));
const home = JSON.parse(readFileSync(`${E}/fixtures.json`, 'utf8')).home;
const token = readFileSync(`${E}/login-token`, 'utf8').trim();
const PHP = process.env.PA_E2E_PHP || '/opt/homebrew/bin/php';
const WPCLI = '/Applications/Local.app/Contents/Resources/extraResources/bin/wp-cli/wp-cli.phar';
const wp = (code) => execFileSync(PHP, ['-d', 'display_errors=stderr', WPCLI, `--path=${E}/wp`, 'eval', code], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'] }).trim();

let fails = 0;
const ok = (cond, label, detail = '') => {
  console.log(`${cond ? 'PASS' : 'FAIL'} ${label}${cond || !detail ? '' : `  [${detail}]`}`);
  if (!cond) fails++;
};

// --- The site: fake Google, a connected service account, an editor and an author with posts.
copyFileSync(join(HERE, '../reporting/fixtures/pa-e2e-google.php'), `${E}/wp/wp-content/mu-plugins/pa-e2e-google.php`);
mkdirSync(`${E}/keys`, { recursive: true });
const { privateKey } = generateKeyPairSync('rsa', { modulusLength: 2048, privateKeyEncoding: { type: 'pkcs8', format: 'pem' }, publicKeyEncoding: { type: 'spki', format: 'pem' } });
writeFileSync(`${E}/keys/reports-key.json`, JSON.stringify({ type: 'service_account', project_id: 'e2e-project', private_key_id: 'feedface00000000', private_key: privateKey, client_email: 'reports@e2e-project.iam.gserviceaccount.com' }));
const logBefore = existsSync(`${E}/debug.log`) ? readFileSync(`${E}/debug.log`, 'utf8').length : 0;
wp(`
  $o = get_option('precision_analytics');
  $o['general']['measurement_id'] = 'G-E2ETEST01';
  $o['attributes']['author'] = true;
  $o['reporting'] = array_merge( (array) ( $o['reporting'] ?? [] ), [ 'enabled' => true, 'auth_method' => 'service_account', 'property_id' => '222', 'widget_enabled' => true,
    'service_account_json' => \\OrchardGrove\\PrecisionAnalytics\\Reporting\\Auth\\ServiceAccountKey::seal( file_get_contents( '${E}/keys/reports-key.json' ) ) ] );
  update_option('precision_analytics', $o);
  update_option('pa_e2e_google', ''); update_option('pa_e2e_google_calls', []);
  global $wpdb; $wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\\\_transient\\\\_%precision\\\\_analytics\\\\_x\\\\_%'" );
  foreach ( [ 'e2e_editor' => 'editor', 'e2e_author' => 'author' ] as $login => $role ) {
    if ( ! username_exists( $login ) ) { wp_insert_user( [ 'user_login' => $login, 'user_pass' => wp_generate_password(), 'role' => $role, 'display_name' => 'E2E ' . ucfirst( $role ) ] ); }
  }
  $author = get_user_by( 'login', 'e2e_author' )->ID;
  foreach ( [ 'Author piece one', 'Author piece two' ] as $title ) {
    if ( ! get_page_by_path( sanitize_title( $title ), OBJECT, 'post' ) ) { wp_insert_post( [ 'post_title' => $title, 'post_status' => 'publish', 'post_author' => $author, 'post_content' => 'x' ] ); }
  }
  echo 'ok';
`);
const calls = () => JSON.parse(wp(`echo wp_json_encode(get_option('pa_e2e_google_calls'));`) || '[]');
const resetCalls = () => wp(`update_option('pa_e2e_google_calls', []);`);

const browser = await chromium.launch({ executablePath: process.env.PA_E2E_CHROME || '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome', headless: true });
const consoleErrors = [];
const session = async (user) => {
  const ctx = await browser.newContext({ viewport: { width: 1280, height: 1100 } });
  const page = await ctx.newPage();
  page.on('console', (m) => { if (m.type() === 'error') consoleErrors.push(`${user}: ${m.text()}`); });
  page.on('pageerror', (e) => consoleErrors.push(`${user}: ${e.message}`));
  await page.goto(`${home}/?pa_e2e_login=${token}${user ? `&pa_e2e_user=${user}` : ''}`);
  return page;
};
const reports = (tab, extra = '') => `${home}/wp-admin/admin.php?page=precision-analytics-reports&tab=${tab}${extra}`;
const txt = async (page, sel) => ((await page.locator(sel).first().textContent()) || '').replace(/\s+/g, ' ').trim();
// "2:00 pm – 8:00 pm. Google's hourly figures run a little behind; the newest hour may still be filling in."
const HOURS = /^\d{1,2}:\d{2} [ap]m – \d{1,2}:\d{2} [ap]m\. .*may still be filling in\.$/;
// Top posts' "Last 6 hours": the six hours before now, Google's processed part and its live report's.
const UNTIL_NOW = /^\d{1,2}:\d{2} [ap]m until now\. Google's processed figures cover up to \d{1,2}:\d{2} [ap]m; the views since come from its live report\.$/;
const dataCalls = () => calls().filter((c) => c.host === 'analyticsdata.googleapis.com' && Array.isArray(c.hosts));

// ======================================================================
console.log('== Administrator: the tabs ==');
let page = await session('');
await page.goto(reports('live'));
const tabs = (await page.locator('.pa-tabs .pa-tab').allTextContents()).map((t) => t.trim());
ok(JSON.stringify(tabs) === JSON.stringify(['Live', 'Top posts', 'Traffic sources', 'Outgoing clicks']), 'four tabs (no Trending)', tabs.join(', '));
ok((await page.locator('#adminmenu a.menu-top[href="admin.php?page=precision-analytics-reports"]').count()) === 1 && (await page.locator('#adminmenu a.menu-top[href="admin.php?page=precision-analytics"]').count()) === 0, 'the Precision Analytics menu opens Reports');
const subMenu = (await page.locator('#toplevel_page_precision-analytics-reports .wp-submenu a').allTextContents()).map((t) => t.trim());
ok(JSON.stringify(subMenu) === JSON.stringify(['Reports', 'Settings']), '…with Reports, then Settings, under it', subMenu.join(', '));
await Promise.all([page.waitForNavigation(), page.locator('#toplevel_page_precision-analytics-reports .wp-submenu a', { hasText: 'Settings' }).click()]);
const settingsPage = await page.evaluate(() => ({ url: location.search, h1: document.querySelector('.pa-header h1')?.textContent.trim(), css: [...document.styleSheets].some((x) => (x.href || '').includes('assets/admin/admin.css')), current: document.querySelector('#adminmenu .wp-submenu li.current a')?.textContent.trim() }));
ok(settingsPage.url === '?page=precision-analytics' && settingsPage.css && settingsPage.current === 'Settings', 'Settings opens from there, styled, marked as the current page', JSON.stringify(settingsPage));
await Promise.all([page.waitForNavigation(), page.locator('#toplevel_page_precision-analytics-reports > a.menu-top').click()]);
ok(page.url().endsWith('admin.php?page=precision-analytics-reports') && (await txt(page, '.pa-header h1')) === 'Reports', 'clicking Precision Analytics opens Reports', page.url());

console.log('== Live ==');
ok(/^23 active users in the last 30 minutes/.test(await txt(page, '#pa-live .pa-big')), 'active users = devices summed (15 + 6 + 2)', await txt(page, '#pa-live .pa-big'));
ok((await page.locator('#pa-live svg.pa-bars rect').count()) === 30, 'a bar per minute');
ok((await txt(page, '#pa-live')).includes('Breaking: E2E story'), 'pages being read now, by title');
const firstPost = JSON.parse(wp(`$p = get_posts( [ 'post_type' => 'post', 'post_status' => 'publish', 'numberposts' => 1, 'orderby' => 'ID', 'order' => 'ASC' ] )[0]; echo wp_json_encode( [ 'url' => get_permalink( $p ) ] );`));
const linked = await page.locator('#pa-live .pa-table a').evaluateAll((as) => as.map((a) => ({ href: a.href, text: a.textContent })));
ok(linked.length === 1 && linked[0].href === firstPost.url && / \* PA E2E \* by Someone$/.test(linked[0].text), 'a title that belongs to a post links to it; the rest stay text', JSON.stringify(linked));
const liveTitles = (await page.locator('#pa-live .pa-table tbody td:first-child').allTextContents()).map((t) => t.trim());
ok(!liveTitles.includes('Home') && !liveTitles.includes('(other)'), 'the homepage and "(other)" are left out', liveTitles.join(' | '));
ok((await page.locator('#pa-live i').count()) === 0 && (await txt(page, '#pa-live')).includes('<i>Spam title</i>'), 'a markup title is shown as text');
ok((await txt(page, '#pa-live')).includes('United States') && (await txt(page, '#pa-live')).includes('mobile'), 'countries and devices');
if (SHOTS) await page.screenshot({ path: `${SHOTS}/reports-live.png`, fullPage: true });
resetCalls();
const nonce = await page.evaluate(() => { const s = [...document.scripts].map((x) => x.textContent).find((t) => t.includes('precision_analytics_live')); return (s.match(/"nonce":"([^"]+)"/) || [])[1]; });
const refreshed = await page.evaluate(async (n) => {
  const r = await fetch('/wp-admin/admin-ajax.php', { method: 'POST', credentials: 'same-origin', body: new URLSearchParams({ action: 'precision_analytics_live', _ajax_nonce: n }) });
  return r.json();
}, nonce);
ok(refreshed.success && /active users/.test(refreshed.data.html), 'the minute refresh returns the panel', JSON.stringify(refreshed).slice(0, 120));
ok(calls().filter((c) => c.host === 'analyticsdata.googleapis.com').length === 0, '…from the minute-long copy (no new Google request)');

console.log('== Top posts ==');
// GA4 ranks a page too ("Contact the newsroom"), which Top posts leaves out.
const ranked = JSON.parse(wp(`update_option('pa_e2e_rank_pages', 1); $id = wp_insert_post(['post_type' => 'page', 'post_title' => 'Contact the newsroom', 'post_status' => 'publish']); echo wp_json_encode(['id' => $id, 'posts' => count(get_posts(['post_type' => 'post', 'post_status' => 'publish', 'numberposts' => -1, 'fields' => 'ids']))]);`));
await page.goto(reports('top'));
let table = await txt(page, '.pa-table');
ok(!/\bHome\b/.test(table), 'the front page is left out');
ok(!table.includes('Contact the newsroom') && !table.includes('Sample Page'), 'pages are left out', table.slice(0, 200));
ok(!table.includes('A story this database lacks') && !table.includes('Older story'), '…and paths that aren\'t posts on this site', table.slice(0, 200));
ok(!table.includes('– E2E') && /Promoted|Author piece/.test(table), 'posts show their WordPress title, author and date', table.slice(0, 160));
ok((await page.locator('.pa-table img').count()) === 0 && !table.includes('<img src=x'), 'a spam hit\'s markup title is never listed');
ok((await page.locator('.pa-range a[aria-current]').textContent()) === 'Last 6 hours' && (await page.locator('.pa-range a').first().textContent()) === 'Last 6 hours', 'Last 6 hours first and selected by default');
ok(UNTIL_NOW.test(await txt(page, '.pa-hours')), '…the six hours until now, saying where Google\'s processed figures end', await txt(page, '.pa-hours'));
const marked = await page.locator('.pa-table td.num .pa-live-mark').count();
ok(marked >= 1 && /^Views marked \+ include [\d,]+ views? from Google's live report since /.test(await txt(page, '.pa-live-note')), '…topped up from Google\'s live report since then, marked +', `${marked} marked; ${await txt(page, '.pa-live-note')}`);
ok(/from Google's processed figures and \d+ from its live report since/.test(await page.locator('.pa-table td.num[title]').first().getAttribute('title') || ''), '…each topped-up figure saying how it adds up');
ok(!table.includes('Staging-only story'), 'a story read only on another host sharing the property is left out (hostname filter on by default)');
const hostCalls = dataCalls();
// The one exception: the property-wide hourly series (how far behind Google is applies to the whole property).
const hostOk = (c) => c.hosts.every((h, i) => (c.dims || [])[i] === 'dateHour' ? h.length === 0 : h.includes('127.0.0.1'));
ok(hostCalls.length > 0 && hostCalls.every(hostOk), '…every Data API request is limited to this site\'s hostnames (except the property-wide hourly series)', JSON.stringify(hostCalls.map((c) => [c.dims, c.hosts])).slice(0, 300));
const topCount = await page.locator('.pa-table tbody tr').count();
const bylines = await page.locator('.pa-table tbody .pa-click-meta').allTextContents();
ok(topCount === Math.min(20, ranked.posts) && bylines.length === topCount && bylines.every((b) => b.includes(' · ')) && (await page.locator('.pa-table td.num').first().textContent()).match(/\d/), 'every post GA4 ranks (at most 20), each with its byline, views, users, engagement', `${topCount} rows, ${ranked.posts} posts; ${bylines.slice(0, 3).join(' | ')}`);
ok((await page.locator('.pa-table a[href*="post.php"]').count()) === 0 && (await page.locator('.pa-table a[href*="127.0.0.1"]').count()) > 0, 'headlines link to the stories, with no Edit links');
await page.click('.pa-range >> text=Last 30 days');
ok(page.url().includes('range=30d') && /grouped some less-visited pages/.test(await txt(page, '.pa-card')), '30 days carries Google\'s "(other)" note');
ok((await txt(page, '.pa-card')).includes('Days follow Google Analytics\' time zone (America/New_York).'), '…and says whose days they are when GA4\'s clock differs from the site\'s');
await page.click('.pa-range >> text=Last 6 hours');
ok(UNTIL_NOW.test(await txt(page, '.pa-hours')), 'last 6 hours names its window', await txt(page, '.pa-hours'));
ok(JSON.stringify((await page.locator('.pa-source a').allTextContents()).map((x) => x.trim())) === JSON.stringify(['Google Analytics', "This site's counter"]) && (await page.locator('.pa-source a[aria-current]').textContent()).trim() === 'Google Analytics', 'a Source switch, Google Analytics by default');
ok((await page.locator('.pa-table tbody tr').count()) > 3, '…and lists posts');
if (SHOTS) await page.screenshot({ path: `${SHOTS}/reports-top-6h.png`, fullPage: true });
wp(`delete_option('pa_e2e_rank_pages'); echo 'ok';`);

console.log('== No Trending ==');
await page.goto(reports('trending'));
ok((await page.locator('.pa-tab.is-active').textContent()).trim() === 'Live', 'an old Trending link opens Live');

console.log('== Traffic sources ==');
await page.goto(reports('sources'));
ok((await page.locator('.pa-grid h3').allTextContents()).join('|') === 'Channels|Sources / medium|Devices|Countries', 'four breakdowns');
const across = async (width) => {
  await page.setViewportSize({ width, height: 1100 });
  return page.evaluate(() => getComputedStyle(document.querySelector('.pa-grid')).gridTemplateColumns.split(' ').length);
};
const acrossWide = await across(1920);
const acrossDesk = await across(1280);
const acrossNarrow = await across(700);
await page.setViewportSize({ width: 1280, height: 1100 });
ok(acrossWide === 2 && acrossDesk === 2 && acrossNarrow === 1, 'two breakdowns across at most, one on a narrow screen', JSON.stringify({ acrossWide, acrossDesk, acrossNarrow }));
ok((await page.locator('.pa-range a[aria-current]').textContent()) === 'Last 6 hours' && HOURS.test(await txt(page, '.pa-hours')), 'Traffic sources opens on the last 6 hours too', await txt(page, '.pa-hours'));
ok(calls().some((c) => c.path.endsWith(':batchRunReports')), '…with its own breakdowns for those hours');
ok((await txt(page, '.pa-grid')).includes('Organic Search') && (await page.locator('.pa-grid .pa-bar span').count()) >= 4, 'channels with share bars');
ok((await page.locator('.pa-grid b').count()) === 0 && (await txt(page, '.pa-grid')).includes('<b>spam.example</b>'), 'a markup referrer is shown as text');
resetCalls();
await page.click('.pa-range >> text=Yesterday');
ok(calls().filter((c) => c.path.endsWith(':batchRunReports')).length === 1, 'one batched Google request per range');
if (SHOTS) await page.screenshot({ path: `${SHOTS}/reports-sources.png`, fullPage: true });

console.log('== Outgoing clicks ==');
await page.goto(reports('clicks'));
ok((await page.locator('form.pa-click-filters').count()) === 1, 'the clicks report is a tab');
ok((await page.locator('.pa-click-total').count()) === 1 && (await page.locator('.pa-card select[name="view"]').count()) === 0, 'it shows the report on arrival, with no grouping dropdown');
const subtabs = (await page.locator('.pa-subtabs .pa-subtab').allTextContents()).map((t) => t.trim());
ok(JSON.stringify(subtabs) === JSON.stringify(['By post', 'By destination']) && (await page.locator('.pa-subtabs [aria-current="page"]').textContent()).trim() === 'By post', '"By post" and "By destination" are tabs, By post first', subtabs.join(', '));
await page.selectOption('form.pa-click-filters select[name="range"]', '30');
await Promise.all([page.waitForNavigation(), page.locator('form.pa-click-filters [type=submit]').click()]);
ok(page.url().includes('page=precision-analytics-reports') && page.url().includes('tab=clicks') && page.url().includes('range=30'), 'its filters stay on the tab', page.url());
await Promise.all([page.waitForNavigation(), page.locator('.pa-subtabs a', { hasText: 'By destination' }).click()]);
ok(page.url().includes('view=domain') && page.url().includes('range=30') && (await page.locator('.pa-subtabs [aria-current="page"]').textContent()).trim() === 'By destination', 'a tab opens straight away and keeps the dates', page.url());
await Promise.all([page.waitForNavigation(), page.locator('form.pa-click-filters [type=submit]').click()]);
ok(page.url().includes('view=domain'), '"Show" keeps the tab', page.url());
if (SHOTS) await page.screenshot({ path: `${SHOTS}/reports-clicks-tabs.png` });
// Sortable columns, both views; no Edit links.
const nums = (sel) => page.locator(sel).allTextContents().then((t) => t.map((x) => Number(x.replace(/[^\d.]/g, '')) || 0));
const sorted = (a, dir) => a.every((v, i) => i === 0 || (dir > 0 ? a[i - 1] <= v : a[i - 1] >= v));
const heads = async () => (await page.locator('.pa-click-cols a').allTextContents()).map((t) => t.trim());
await page.goto(reports('clicks', '&range=90&view=post'));
const byPostRows = await page.locator('.pa-click-row').count();
ok(JSON.stringify(await heads()) === JSON.stringify(['Post', 'Views', 'Clicks▼ (sorted descending)', 'CTR']) && sorted(await nums('.pa-click-row > summary .pa-click-n'), -1), 'By post: Post, Views, Clicks (sorted, most first) and CTR headings', JSON.stringify(await heads()));
await Promise.all([page.waitForNavigation(), page.locator('.pa-click-cols a', { hasText: 'Clicks' }).click()]);
ok(page.url().includes('sort=clicks') && page.url().includes('order=asc') && page.url().includes('range=90') && sorted(await nums('.pa-click-row > summary .pa-click-n'), 1) && (await page.locator('.pa-click-row').count()) === byPostRows, 'clicking Clicks turns the order round, keeping the dates and every row', page.url());
await Promise.all([page.waitForNavigation(), page.locator('.pa-click-cols a', { hasText: 'Post' }).click()]);
const titlesAsc = (await page.locator('.pa-click-row > summary .pa-click-name').evaluateAll((els) => els.map((e) => e.firstChild.textContent.replace(/^[\s"'“‘]+/, '').trim().toLowerCase())));
ok(page.url().includes('sort=title') && titlesAsc.every((t, i) => i === 0 || titlesAsc[i - 1].localeCompare(t, undefined, { numeric: true }) <= 0), 'clicking Post sorts the titles A to Z', titlesAsc.join(' | ').slice(0, 200));
await Promise.all([page.waitForNavigation(), page.locator('form.pa-click-filters [type=submit]').click()]);
ok(page.url().includes('sort=title'), '"Show" keeps the sort', page.url());
ok(byPostRows > 1 && (await page.locator('.pa-click-sub a[href*="post.php"]').count()) === 0 && (await page.locator('.pa-click-actions a', { hasText: 'View post' }).count()) > 0, 'no Edit links under the headlines, just View post', String(byPostRows));
await Promise.all([page.waitForNavigation(), page.locator('.pa-subtabs a', { hasText: 'By destination' }).click()]);
ok(JSON.stringify(await heads()) === JSON.stringify(['Destination', 'Clicks▼ (sorted descending)']) && !page.url().includes('sort='), 'By destination: Destination and Clicks headings, back to most clicked first', JSON.stringify(await heads()));
await Promise.all([page.waitForNavigation(), page.locator('.pa-click-cols a', { hasText: 'Destination' }).click()]);
const domains = (await page.locator('.pa-click-row > summary .pa-click-name').allTextContents()).map((t) => t.trim().toLowerCase());
ok(domains.length > 1 && domains.every((d, i) => i === 0 || domains[i - 1].localeCompare(d, undefined, { numeric: true }) <= 0), 'clicking Destination sorts them A to Z', domains.join(', ').slice(0, 200));
if (SHOTS) await page.screenshot({ path: `${SHOTS}/reports-clicks-sorted.png` });
await page.goto(`${home}/wp-admin/admin.php?page=precision-analytics-clicks&range=30&view=domain`);
ok(page.url().includes('tab=clicks') && page.url().includes('range=30') && page.url().includes('view=domain'), 'the old Clicks address redirects with its filters', page.url());
await page.goto(`${home}/wp-admin/admin.php?page=precision-analytics-clicks&range=7%26tab%3Dlive&view=post&from=2026-02-31&to=2026-10-01`);
const redirected = new URL(page.url());
ok(redirected.searchParams.get('tab') === 'clicks' && !redirected.searchParams.has('range') && !redirected.searchParams.has('from') && redirected.searchParams.get('to') === '2026-10-01', '…keeping only valid filters (no injected parameters, no impossible dates)', page.url());

console.log('== Attributes: the check with Google Analytics ==');
resetCalls();
const dimTable = () => page.waitForFunction(() => { const b = document.getElementById('pa-dimcheck'); return b && b.querySelector('table.pa-dimcheck') && !b.hasAttribute('aria-busy'); }, null, { timeout: 15000 });
const adminCalls = () => calls().filter((c) => c.host === 'analyticsadmin.googleapis.com');
await page.goto(`${home}/wp-admin/admin.php?page=precision-analytics&tab=attributes`);
await dimTable();
const dimRows = await page.locator('#pa-dimcheck tbody tr').evaluateAll((trs) => Object.fromEntries(trs.map((tr) => [tr.cells[0].textContent.trim(), [tr.className, tr.cells[2].textContent.replace(/\s+/g, ' ').trim()]])));
ok(dimRows.Author?.[0] === 'pa-dimcheck-ok' && dimRows.Author[1].includes('1,234 page views with a value in the last two days, such as “<i>First</i> value” and “Second value”.'), 'Author: registered as sent, values arriving (markup in a value shown as text)', JSON.stringify(dimRows.Author));
ok(dimRows['Logged-in status']?.[0] === 'pa-dimcheck-scope' && /sends it with User scope/.test(dimRows['Logged-in status'][1]), 'logged_in: registered with Event scope but sent as a user property — said so, with the fix', JSON.stringify(dimRows['Logged-in status']));
ok(dimRows['Page type']?.[0] === 'pa-dimcheck-quiet', 'page_type: registered, but no values in two days', JSON.stringify(dimRows['Page type']));
ok(dimRows['Post ID']?.[0] === 'pa-dimcheck-optional' && dimRows.Tags?.[0] === 'pa-dimcheck-off', 'post_id: unregistered but optional; tags: off', JSON.stringify([dimRows['Post ID'], dimRows.Tags]));
ok((await page.locator('#pa-dimcheck b, #pa-dimcheck i').count()) === 0 && (await txt(page, '#pa-dimcheck')).includes('campaign_x'), 'someone else\'s dimension is listed, as text');
ok(adminCalls().length === 1 && adminCalls()[0].path.endsWith('/properties/222/customDimensions'), 'one Admin API request for the custom dimensions', JSON.stringify(adminCalls()));
if (SHOTS) await page.locator('.pa-register-helper').screenshot({ path: `${SHOTS}/attributes-check.png` });
resetCalls();
await page.reload();
await dimTable();
ok(adminCalls().length === 0, 'opened again: the answer kept ten minutes, no new request');
await page.click('#pa-dimcheck-again');
await dimTable();
ok(adminCalls().length === 1, '"Check again" asks afresh');
ok(!Object.keys(dimRows).includes('Scroll depth'), 'no Scroll depth row while it is off (and GA4 has nothing for it)');
wp(`$o = get_option('precision_analytics'); $o['events']['scroll_depth'] = true; update_option('precision_analytics', $o); echo 'ok';`);
await page.reload();
await dimTable();
const scrollRow = await page.locator('#pa-dimcheck tbody tr').evaluateAll((trs) => { const tr = trs.find((r) => r.cells[0].textContent.trim() === 'Scroll depth'); return tr ? [tr.className, tr.cells[1].textContent.replace(/\s+/g, ' ').trim(), tr.cells[2].textContent.replace(/\s+/g, ' ').trim()] : null; });
ok(scrollRow && scrollRow[0] === 'pa-dimcheck-missing' && scrollRow[1] === 'percentage (event parameter)' && scrollRow[2].includes('name "Percentage", scope Event, event parameter percentage'), 'Scroll depth on: a row for its percentage parameter, with how to register it', JSON.stringify(scrollRow));
if (SHOTS) await page.locator('.pa-register-helper').screenshot({ path: `${SHOTS}/attributes-check-scroll.png` });
wp(`$o = get_option('precision_analytics'); $o['events']['scroll_depth'] = false; update_option('precision_analytics', $o); echo 'ok';`);

console.log('== Reporting: setup instructions fold away ==');
await page.goto(`${home}/wp-admin/admin.php?page=precision-analytics&tab=reporting`);
ok((await page.locator('#pa-sa-setup details.pa-setup-steps > ol.pa-steps').count()) === 1 && (await page.locator('#pa-sa-setup details.pa-setup-steps > summary').textContent()).trim() === 'Setup instructions', 'the four setup steps sit in a "Setup instructions" panel');
const wasOpen = await page.locator('#pa-sa-setup details.pa-setup-steps').evaluate((d) => d.open);
await page.locator('#pa-sa-setup details.pa-setup-steps > summary').click();
ok((await page.locator('#pa-sa-setup details.pa-setup-steps').evaluate((d) => d.open)) === !wasOpen, 'clicking it opens or closes it', String(wasOpen));
if (SHOTS) await page.screenshot({ path: `${SHOTS}/reporting-setup-panel.png` });

console.log('== Dashboard and Posts list (administrator) ==');
await page.goto(`${home}/wp-admin/index.php`);
await page.waitForFunction(() => !/Loading/.test(document.getElementById('pa-live-widget')?.textContent || 'Loading'), null, { timeout: 15000 });
const widget = await txt(page, '#pa-live-widget');
ok(/active users in the last 30 minutes/.test(widget) && widget.includes('Breaking: E2E story') && /All reports/.test(widget), 'the dashboard widget is Live: loads after the page, links to Reports', widget.slice(0, 120));
ok((await page.locator('#pa-live-widget .pa-table tbody tr').count()) <= 10 && !/users \(28d\)|Most read/.test(widget), '…compact, with no 28-day totals or most-read list');
ok((await page.locator('#pa-live-widget svg.pa-bars rect').count()) === 30 && (await page.evaluate(() => getComputedStyle(document.querySelector('#pa-live-widget .pa-big strong')).fontSize)) === '32px', '…styled like the Live tab');
await page.waitForFunction(() => !/Loading/.test(document.getElementById('pa-my-posts')?.textContent || 'Loading'), null, { timeout: 15000 });
ok(/views of your published posts so far this month/.test(await txt(page, '#pa-my-posts')), '"Your posts" loads after the page (month to date)');
await page.goto(`${home}/wp-admin/edit.php`);
await page.waitForFunction(() => [...document.querySelectorAll('[data-pa-post]')].every((el) => el.textContent !== '…'), null, { timeout: 15000 });
const cells = await page.locator('[data-pa-post]').allTextContents();
ok(cells.length > 3 && cells.every((c) => /^[\d,]+$/.test(c)), 'Views filled in for every post', cells.join(' '));
ok((await page.locator('th#pa_views').textContent()).trim() === 'Views', 'the column is called "Views" (since publication)');
const topped = await page.locator('[data-pa-post]').evaluateAll((els) => els.filter((el) => /^Includes about 15 views since/.test(el.title)).map((el) => el.getAttribute('data-pa-post')));
ok(topped.length === 1, 'the first post is topped up with its 15 live views, and says so', JSON.stringify(topped));
// Hold the live tally still (just polled: none for 5 minutes) and read the column again, so the
// figures compared below can't move between one read and the next.
wp(`$s = get_option( 'precision_analytics_live_tally' ); if ( is_array( $s ) ) { $s['polled'] = time(); update_option( 'precision_analytics_live_tally', $s, false ); }`);
await page.reload();
await page.waitForFunction(() => [...document.querySelectorAll('[data-pa-post]')].every((el) => el.textContent !== '…'), null, { timeout: 15000 });
const shown = await page.locator('[data-pa-post]').evaluateAll((els) => els.map((el) => [el.getAttribute('data-pa-post'), el.textContent.replace(/,/g, '')]));
const tagged = JSON.parse(wp(`echo wp_json_encode( pa_post_views( [ ${shown.map(([id]) => Number(id)).join(',')}, 999999 ] ) );`) || '{}');
ok(shown.length > 3 && shown.every(([id, n]) => String(tagged[id]) === n) && !('999999' in tagged), 'pa_post_views() gives a template the column\'s figures, topped up the same, with no one logged in (and nothing for a post that isn\'t there)', JSON.stringify([shown, tagged]));
// pa_post_views_between(): Google's views over a period (the fake answers a fixed period with its own count per path).
const shownIds = shown.map(([id]) => Number(id)).join(',');
resetCalls();
const past = JSON.parse(wp(`echo wp_json_encode( pa_post_views_between( [ ${shownIds} ], '2026-01-01', '2026-01-31' ) );`) || '{}');
const pastWant = JSON.parse(wp(`$o = []; foreach ( [ ${shownIds} ] as $id ) { $o[ $id ] = 10 + crc32( (string) wp_parse_url( get_permalink( $id ), PHP_URL_PATH ) . '|2026-01-01|2026-01-31' ) % 90; } echo wp_json_encode( $o );`) || '{}');
const pastAsked = () => calls().filter((c) => (c.to || []).includes('2026-01-31'));
ok(shown.every(([id]) => past[id] === pastWant[id]) && pastAsked().length === 1 && pastAsked()[0].from[0] === '2026-01-01', 'pa_post_views_between(): a month gone by is Google\'s count for exactly those days, with nothing topped up, in one request', JSON.stringify([past, pastWant, pastAsked()]));
wp(`pa_post_views_between( [ ${shownIds} ], '2026-01-01', '2026-01-31' );`);
ok(pastAsked().length === 1, '…and asked again, it comes from the copy kept');
const running = JSON.parse(wp(`$d = new DateTimeImmutable( 'now', \\OrchardGrove\\PrecisionAnalytics\\Reporting\\Explorer::zone( \\OrchardGrove\\PrecisionAnalytics\\Reporting\\Reports::hoursZone() ) ); echo wp_json_encode( [ 'from' => $d->format( 'Y-m-01' ), 'views' => pa_post_views_between( [ ${shownIds} ], $d->format( 'Y-m-01' ), '2099-12-31' ) ] );`) || '{}');
const ranToday = calls().filter((c) => (c.from || []).includes(running.from) && (c.to || []).includes('today'));
ok(shown.every(([id, n]) => String(running.views?.[id]) === n) && ranToday.length === 1, 'a period running to today (or past it) asks Google up to today, and is topped up as the column is', JSON.stringify([running, shown, ranToday]));
ok(wp(`echo ( [] === pa_post_views_between( [ ${shownIds} ], '2026-02-30', '2026-03-01' ) && [] === pa_post_views_between( [ ${shownIds} ], '2099-01-01', '2099-01-31' ) && [] === pa_post_views_between( [ ${shownIds} ], '2026-03-01', '2026-02-01' ) ) ? 'none' : 'some';`) === 'none', '…and nothing for a date that isn\'t one, a period still to come, or one that ends before it starts');
if (SHOTS) await page.screenshot({ path: `${SHOTS}/posts-column-admin.png` });
const row = page.locator('#the-list tr.type-post').first();
const rowId = await row.getAttribute('id');
await row.hover();
await row.locator('button.editinline').click();
await page.locator('#the-list .inline-edit-save button.save').click();
await page.waitForFunction((id) => !document.querySelector('#the-list tr.inline-editor') && !!document.querySelector(`#${id} [data-pa-post]`), rowId, { timeout: 15000 });
await page.waitForFunction((id) => document.querySelector(`#${id} [data-pa-post]`).textContent !== '…', rowId, { timeout: 5000 }).catch(() => {});
const quick = await page.evaluate((id) => document.querySelector(`#${id} [data-pa-post]`).textContent, rowId);
ok(/^[\d,]+$/.test(quick), 'Quick Edit: the saved row\'s Views cell is filled in again', quick);
ok((await Promise.race([page.evaluate(() => 'responsive'), new Promise((r) => setTimeout(() => r('hung'), 3000))])) === 'responsive', '…and the page stays responsive (no observer loop)');

console.log('== Site view counter in the Views column ==');
const promotedId = JSON.parse(readFileSync(`${E}/fixtures.json`, 'utf8')).posts.promoted.id;
const cellOf = async (id) => page.evaluate((i) => { const el = document.querySelector(`[data-pa-post="${i}"]`); return el ? { text: el.textContent, title: el.title, stale: el.classList.contains('pa-stale') } : null; }, id);
const columnLoaded = () => page.waitForFunction(() => [...document.querySelectorAll('[data-pa-post]')].every((el) => el.textContent !== '…'), null, { timeout: 15000 });
const num = (t) => Number(String(t).replace(/,/g, ''));
const beforeCell = await cellOf(promotedId);
// The hour before this one: after Google's figures end (two hours back here), and before Live's 30-minute window began.
const lastHour = Math.floor(Date.now() / 3600000) * 3600 - 3600;
wp(`$o = get_option('precision_analytics'); $o['counter'] = ['enabled' => true, 'rate' => 1]; update_option('precision_analytics', $o); \\OrchardGrove\\PrecisionAnalytics\\Counter\\Store::maybeInstall(); global $wpdb; $wpdb->query($wpdb->prepare("INSERT INTO {$wpdb->prefix}pa_pageviews (post_id, hour, views, samples) VALUES (%d, %d, 600, 600) ON DUPLICATE KEY UPDATE views = 600, samples = 600", ${promotedId}, ${lastHour})); echo 'ok';`);
await page.goto(`${home}/wp-admin/edit.php`);
await columnLoaded();
const afterCell = await cellOf(promotedId);
const added = num(afterCell?.text) - num(beforeCell?.text);
ok(added >= 300 && added <= 700 && /from this site's own counter/.test(afterCell.title) && !afterCell.stale, 'the counter fills the hour Google\'s live report never saw (its 600, less any minutes Live did cover), and says so', JSON.stringify({ beforeCell, afterCell }));
ok((await page.locator('[data-pa-post]').evaluateAll((els) => els.filter((el) => /^Includes about 15 views since|: 15 from its live report/.test(el.title)).length)) === 1, '…while the post with live views keeps them');

// Google refuses, with no copies kept: the counter's own totals stand in.
wp(`update_option('pa_e2e_google', 'data_denied'); global $wpdb; $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_%precision\\_analytics%' OR option_name LIKE '\\_transient\\_timeout\\_%precision\\_analytics%'"); echo 'ok';`);
await page.goto(`${home}/wp-admin/edit.php`);
await columnLoaded();
const own = await cellOf(promotedId);
const counted = num(wp(`global $wpdb; echo (int) $wpdb->get_var($wpdb->prepare("SELECT SUM(views) FROM {$wpdb->prefix}pa_pageviews WHERE post_id = %d", ${promotedId}));`));
ok(num(own?.text) === counted && counted >= 600 && own.stale && /Google couldn't answer, so this is this site's own count since/.test(own.title), 'Google can\'t answer: the counter\'s own total, dimmed, saying so', JSON.stringify({ own, counted }));
const dashes = await page.locator('[data-pa-post]').evaluateAll((els) => els.filter((el) => el.textContent === '—').length);
ok(dashes > 0, '…and posts it has no counts for show a dash', String(dashes));
wp(`update_option('pa_e2e_google', ''); global $wpdb; $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_%precision\\_analytics%' OR option_name LIKE '\\_transient\\_timeout\\_%precision\\_analytics%'"); echo 'ok';`);
await page.context().close();

// ======================================================================
console.log('== Editor ==');
page = await session('e2e_editor');
await page.goto(reports('top'));
ok((await page.locator('.pa-tabs .pa-tab').count()) === 4 && (await page.locator('.pa-table tbody tr').count()) > 3, 'editors see the whole Reports page');
ok((await page.locator('#adminmenu a.menu-top[href="admin.php?page=precision-analytics-reports"]').count()) === 1, '…from the menu (Precision Analytics opens Reports for them)');
ok((await page.locator('#adminmenu a[href="admin.php?page=precision-analytics"]').count()) === 0, '…which has no Settings for them');
let mark = consoleErrors.length; // The refusal's 403 is expected, not an error.
const denied = await page.goto(`${home}/wp-admin/admin.php?page=precision-analytics`);
consoleErrors.length = mark;
ok(denied.status() === 403 || /not allowed/.test(await page.content()), 'Settings stay administrator-only');
await page.goto(`${home}/wp-admin/index.php`);
ok((await page.locator('#precision_analytics_widget').count()) === 1, 'editors get the Precision Analytics widget');
await page.context().close();

// ======================================================================
console.log('== Author ==');
page = await session('e2e_author');
mark = consoleErrors.length;
const authorDenied = await page.goto(reports('live'));
consoleErrors.length = mark;
ok(authorDenied.status() === 403 || /not allowed/.test(await page.content()), 'authors don\'t get Reports');
await page.goto(`${home}/wp-admin/index.php`);
ok((await page.locator('#precision_analytics_widget').count()) === 0, '…nor the site-wide widget');
await page.waitForFunction(() => !/Loading/.test(document.getElementById('pa-my-posts')?.textContent || 'Loading'), null, { timeout: 15000 });
const mine = await txt(page, '#pa-my-posts');
ok(/views of your published posts so far this month/.test(mine) && mine.includes('Author piece one'), '"Your posts" lists their posts', mine.slice(0, 200));
ok(!/Promoted/.test(mine) && !/All reports/.test(mine), '…and nobody else\'s, with no Reports link');
ok(calls().some((c) => c.host === 'analyticsdata.googleapis.com'), 'asked GA4 by the author dimension');
await page.goto(`${home}/wp-admin/edit.php`);
await page.waitForFunction(() => [...document.querySelectorAll('[data-pa-post]')].every((el) => el.textContent !== '…'), null, { timeout: 15000 });
const authorCells = await page.locator('td.column-pa_views').allTextContents();
const numbered = await page.locator('td.column-pa_views [data-pa-post]').count();
ok(numbered === 2 && authorCells.filter((c) => c.trim() === '—').length === authorCells.length - 2, 'Views: numbers for their two posts, a dash for others\'', authorCells.join(' '));
if (SHOTS) await page.screenshot({ path: `${SHOTS}/posts-column-author.png` });
await page.goto(`${home}/wp-admin/edit.php?post_status=publish&all_posts=1`);
await page.waitForFunction(() => [...document.querySelectorAll('[data-pa-post]')].every((el) => el.textContent !== '…'), null, { timeout: 15000 });
const allCells = (await page.locator('td.column-pa_views').allTextContents()).map((c) => c.trim());
ok(allCells.length > 2 && allCells.filter((c) => /^[\d,]+$/.test(c)).length === 2 && allCells.filter((c) => c === '—').length === allCells.length - 2, 'All posts: still only their two posts have numbers', allCells.join(' '));
await page.context().close();

console.log('== Author: "Your posts" periods ==');
// One of their posts is 40 days old; the counter has views Google hasn't processed for the other (and for someone else's post).
const pieces = JSON.parse(wp(`
  $one = get_page_by_path( 'author-piece-one', OBJECT, 'post' ); $two = get_page_by_path( 'author-piece-two', OBJECT, 'post' );
  $old = gmdate( 'Y-m-d H:i:s', time() - 40 * DAY_IN_SECONDS );
  wp_update_post( [ 'ID' => $two->ID, 'post_date' => get_date_from_gmt( $old ), 'post_date_gmt' => $old ] );
  $other = get_posts( [ 'post_type' => 'post', 'post_status' => 'publish', 'author__not_in' => [ (int) $one->post_author ], 'numberposts' => 1, 'fields' => 'ids' ] )[0];
  $o = get_option('precision_analytics'); $o['counter'] = [ 'enabled' => true, 'rate' => 1 ]; update_option('precision_analytics', $o);
  \\OrchardGrove\\PrecisionAnalytics\\Counter\\Store::maybeInstall();
  global $wpdb; $wpdb->query( "DELETE FROM {$wpdb->prefix}pa_pageviews" ); $hour = intdiv( time(), 3600 ) * 3600;
  $wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->prefix}pa_pageviews (post_id, hour, views, samples) VALUES (%d, %d, 37, 37), (%d, %d, 500, 500)", $one->ID, $hour, $other, $hour ) );
  update_option( 'precision_analytics_live_tally', [ 'polled' => time(), 'minutes' => [], 'hours' => [], 'covered' => [] ], false ); // Just polled, nothing live: the counter's alone.
  $wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\\\_transient\\\\_%precision\\\\_analytics\\\\_%'" );
  echo wp_json_encode( [ 'one' => $one->ID, 'two' => $two->ID ] );
`));
page = await session('e2e_author');
await page.goto(`${home}/wp-admin/edit.php`);
await page.waitForFunction(() => [...document.querySelectorAll('[data-pa-post]')].every((el) => el.textContent !== '…'), null, { timeout: 15000 });
const columnOne = await txt(page, `[data-pa-post="${pieces.one}"]`);
const widgetDone = () => page.waitForFunction(() => { const b = document.getElementById('pa-my-posts'); return b && !/Loading/.test(b.textContent) && !b.hasAttribute('aria-busy'); }, null, { timeout: 15000 });
const yourPosts = () => page.evaluate(() => {
  const box = document.getElementById('pa-my-posts');
  const out = { lists: {}, pressed: [...document.querySelectorAll('#pa-my-posts-range [aria-pressed="true"]')].map((b) => b.dataset.range) };
  let head = '';
  for (const el of box.children) {
    if (el.tagName === 'H3') head = el.textContent.trim();
    if (el.tagName === 'OL') out.lists[head] = [...el.querySelectorAll('li')].map((li) => [li.querySelector('a').textContent.trim(), li.querySelector('.pa-views').textContent.trim()]);
  }
  out.big = (box.querySelector('.pa-big')?.textContent || '').replace(/\s+/g, ' ').trim();
  out.fresh = (box.querySelector('.pa-my-fresh')?.textContent || '').trim();
  return out;
});
const lead = (s) => parseInt(String(s).replace(/,/g, ''), 10); // The number a text starts with.
await page.evaluate(() => { try { localStorage.removeItem('pa_my_posts_period'); localStorage.setItem('pa_my_posts_range', '30d'); } catch (e) {} });
await page.goto(`${home}/wp-admin/index.php`);
await widgetDone();
let yp = await yourPosts();
ok(yp.pressed.join() === 'mtd' && /so far this month$/.test(yp.big), '"Your posts" opens on month to date — even where a period was picked before it came', JSON.stringify(yp));
const mtdAsked = dataCalls().filter((c) => (c.dims || []).includes('pagePath,pageTitle'));
ok(mtdAsked.some((c) => (c.from || []).includes(`${new Date().toISOString().slice(0, 8)}01`)), '…asking Google from the 1st of the month', JSON.stringify(mtdAsked).slice(0, 300));
await page.click('#pa-my-posts-range button[data-range="7d"]');
await page.waitForFunction(() => /in the last 7 days/.test(document.getElementById('pa-my-posts').textContent) && !document.getElementById('pa-my-posts').hasAttribute('aria-busy'), null, { timeout: 15000 });
yp = await yourPosts();
ok(yp.pressed.join() === '7d' && /in the last 7 days$/.test(yp.big), '7 days on a click', JSON.stringify(yp));
ok(JSON.stringify(yp.lists['Published in the last 7 days']) === JSON.stringify([['Author piece one', columnOne]]), 'this week\'s post first, with the Views column\'s figure (since publication, topped up)', JSON.stringify(yp.lists));
const twoViews = (yp.lists['Older posts still being read'] || [])[0] || [];
ok(twoViews[0] === 'Author piece two' && lead(twoViews[1]) > 0, 'the 40-day-old post under "Older posts still being read"', JSON.stringify(yp.lists));
ok(lead(yp.big) === lead(columnOne) + lead(twoViews[1]), 'the headline adds both lists', `${yp.big} vs ${columnOne} + ${twoViews[1]}`);
ok(/^Includes about 37 views since .* from this site's own counter/.test(yp.fresh), 'the counter\'s unprocessed views are added — theirs only (via the posts table)', yp.fresh);
if (SHOTS) await page.locator('#precision_analytics_my_posts').screenshot({ path: `${SHOTS}/your-posts-7d.png` });

resetCalls();
await page.click('#pa-my-posts-range button[data-range="24h"]');
await page.waitForFunction(() => /in the last 24 hours/.test(document.getElementById('pa-my-posts').textContent) && !document.getElementById('pa-my-posts').hasAttribute('aria-busy'), null, { timeout: 15000 });
yp = await yourPosts();
ok(yp.pressed.join() === '24h' && (yp.lists['Published in the last 24 hours'] || [])[0]?.[0] === 'Author piece one', '24 hours: published today, so listed first', JSON.stringify(yp));
const hourly = dataCalls().filter((c) => (c.dims || []).includes('pagePath,pageTitle'));
ok(hourly.length === 1 && /customEvent:post_author/.test(hourly[0].by.join()) && /dateHour/.test(hourly[0].by.join()), '…asked by their name, for those hours', JSON.stringify(hourly));

await page.click('#pa-my-posts-range button[data-range="30d"]');
await page.waitForFunction(() => /in the last 30 days/.test(document.getElementById('pa-my-posts').textContent) && !document.getElementById('pa-my-posts').hasAttribute('aria-busy'), null, { timeout: 15000 });
yp = await yourPosts();
ok((yp.lists['Older posts still being read'] || [])[0]?.[0] === 'Author piece two' && (yp.lists['Published in the last 30 days'] || []).length === 1, '30 days: 40 days old is still older', JSON.stringify(yp.lists));
if (SHOTS) await page.locator('#precision_analytics_my_posts').screenshot({ path: `${SHOTS}/your-posts-30d.png` });
await page.reload();
await widgetDone();
yp = await yourPosts();
ok(yp.pressed.join() === '30d' && /in the last 30 days$/.test(yp.big), 'the period picked is remembered in this browser', JSON.stringify(yp));
await page.click('#pa-my-posts-range button[data-range="7d"]');
await widgetDone();
// The page's nonce has expired (WordPress answers 403 "-1"): the figures stay, with the reason.
let expiredOnce = false;
await page.route('**/admin-ajax.php', (route) => {
  if (!expiredOnce && (route.request().postData() || '').includes('precision_analytics_my_posts')) {
    expiredOnce = true;
    return route.fulfill({ status: 403, contentType: 'text/html; charset=UTF-8', body: '-1' });
  }
  return route.continue();
});
mark = consoleErrors.length; // The refused request's 403 is expected.
await page.click('#pa-my-posts-range button[data-range="24h"]');
await page.waitForFunction(() => document.getElementById('pa-my-posts-error'), null, { timeout: 15000 });
consoleErrors.length = mark;
yp = await yourPosts();
const expiredNote = await txt(page, '#pa-my-posts-error');
const announced = ((await page.locator('#pa-my-posts-status').textContent()) || '').trim();
ok(expiredOnce && yp.pressed.join() === '7d' && /in the last 7 days$/.test(yp.big) && /Reload it/.test(expiredNote) && announced === expiredNote, 'an expired page keeps the 7-day figures, marks 7 days again and says to reload', JSON.stringify({ yp, expiredNote, announced }));
await page.unroute('**/admin-ajax.php');
await page.context().close();

// ======================================================================
console.log('== Not connected yet ==');
wp(`$o = get_option('precision_analytics'); $o['reporting']['property_id'] = ''; update_option('precision_analytics', $o); echo 'ok';`);
page = await session('e2e_editor');
await page.goto(`${home}/wp-admin/index.php`);
ok((await page.locator('#precision_analytics_widget').count()) === 0, 'editors get no empty Live widget before GA4 is connected');
await page.goto(reports('live'));
ok(/isn't connected yet/.test(await txt(page, '.pa-card')) && /An administrator can connect it/.test(await txt(page, '.pa-card')), '…and Reports tells them why, without a Settings link', await txt(page, '.pa-card'));
await page.context().close();
page = await session('');
await page.goto(`${home}/wp-admin/index.php`);
ok((await page.locator('#precision_analytics_widget').count()) === 1, 'administrators still get the widget, to connect it');
await page.context().close();
wp(`$o = get_option('precision_analytics'); $o['reporting']['property_id'] = '222'; update_option('precision_analytics', $o); echo 'ok';`);

// ======================================================================
console.log('== Reader features in a visitor\'s browser ==');
const made = JSON.parse(wp(`
  $o = get_option('precision_analytics');
  $o['counter'] = ['enabled' => true, 'rate' => 1];
  $o['reader'] = ['enabled' => true, 'reading_enabled' => true, 'reading_min' => 10, 'box_after_content' => true, 'author_enabled' => true];
  update_option('precision_analytics', $o);
  \\OrchardGrove\\PrecisionAnalytics\\Counter\\Store::maybeInstall();
  global $wpdb; $wpdb->query("DELETE FROM {$wpdb->prefix}pa_pageviews"); $ids = []; $hour = intdiv(time(), 3600) * 3600; $v = 900;
  foreach (['Reader A leads today', 'Reader B follows', 'Reader C third', 'Reader D fourth', 'Reader E fifth', 'Reader F sixth'] as $t) {
    $id = wp_insert_post(['post_title' => $t, 'post_content' => '<p>Words.</p>', 'post_status' => 'publish', 'post_author' => 1]);
    $wpdb->query($wpdb->prepare("INSERT INTO {$wpdb->prefix}pa_pageviews (post_id, hour, views, samples) VALUES (%d, %d, %d, %d)", $id, $hour, $v, $v));
    $ids[] = ['id' => $id, 'url' => get_permalink($id)]; $v -= 100;
  }
  delete_option('precision_analytics_trending');
  (new \\OrchardGrove\\PrecisionAnalytics\\Reader\\Trending(new \\OrchardGrove\\PrecisionAnalytics\\Settings\\Options()))->refresh();
  echo wp_json_encode($ids);
`));
const A = made[0];
const visitorCtx = await browser.newContext({ viewport: { width: 1280, height: 1100 } });
const visitor = await visitorCtx.newPage();
visitor.on('console', (m) => { if (m.type() === 'error') consoleErrors.push(`visitor: ${m.text()}`); });
visitor.on('pageerror', (e) => consoleErrors.push(`visitor: ${e.message}`));
const nowUrls = [];
let nowBody = null;
await visitor.route('**/wp-json/precision-analytics/v1/now*', async (route) => {
  nowUrls.push(route.request().url());
  if (nowBody) { await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(nowBody) }); } else { await route.continue(); }
});
await visitor.goto(A.url);
await visitor.waitForLoadState('load');
await visitor.waitForTimeout(800);
const serverIds = await visitor.locator('.pa-trending--cards [data-pa-list] > li').evaluateAll((els) => els.map((el) => +el.getAttribute('data-pa-id')));
ok(serverIds.length === 4 && !serverIds.includes(A.id), 'the article shows four trending stories after its text, not itself', JSON.stringify(serverIds));
ok(nowUrls.length === 1 && /\/now\?v=\d+$/.test(nowUrls[0]), 'the page asks for the site-wide JSON once, with the minute in the address', JSON.stringify(nowUrls));
ok((await visitor.locator('.pa-kicker .pa-badge').count()) === 1 && await visitor.locator('.pa-kicker .pa-badge').isVisible(), 'the TRENDING badge shows above the headline');
const kickerBox = (await visitor.locator('.pa-kicker').count()) ? await visitor.locator('.pa-kicker').boundingBox() : null;

// A slow ad: an image that takes 4 s holds back the page's load event. The script mustn't wait for it.
await visitor.route(A.url, async (route) => {
  const resp = await route.fetch();
  const html = (await resp.text()).replace('</body>', '<img src="/pa-slow-ad.gif" alt="" width="1" height="1"></body>');
  await route.fulfill({ response: resp, body: html });
});
await visitor.route('**/pa-slow-ad.gif', async (route) => {
  await new Promise((r) => setTimeout(r, 4000));
  await route.fulfill({ status: 200, contentType: 'image/gif', body: Buffer.from('R0lGODlhAQABAAAAACw=', 'base64') });
});
nowUrls.length = 0;
await visitor.goto(A.url, { waitUntil: 'domcontentloaded' });
const askedEarly = await visitor.waitForFunction(() => performance.getEntriesByType('resource').some((e) => e.name.includes('/precision-analytics/v1/now')), null, { timeout: 3000 }).then(() => true).catch(() => false);
const loadDone = await visitor.evaluate(() => performance.getEntriesByType('navigation')[0]?.loadEventEnd > 0);
ok(askedEarly && !loadDone, 'the page asks for what\'s trending within seconds, while a slow ad still holds back the page\'s load', JSON.stringify({ askedEarly, loadDone }));
await visitor.waitForLoadState('load');
await visitor.unroute(A.url);
await visitor.unroute('**/pa-slow-ad.gif');
const titleBefore = await visitor.locator('h1').first().boundingBox();

// A cached page meets a newer ranking: the JSON (faked here) lists other stories, and readers.
const t = Math.floor(Date.now() / 1000);
const fake = (m, i) => ({ id: m.id, title: `Refreshed ${i}`, url: m.url, image: null, thumb: null });
nowBody = { now: t, at: t, items: [fake(made[5], 'F'), fake(made[4], 'E'), fake(A, 'A'), fake(made[3], 'D'), fake(made[2], 'C'), fake(made[1], 'B')], trending: [A.id], reading: { [A.id]: '1,200+ reading now' }, reading_at: t };
nowUrls.length = 0;
await visitor.goto(A.url);
await visitor.waitForLoadState('load');
await visitor.locator('[data-pa-reading]').waitFor({ state: 'visible', timeout: 5000 }).catch(() => {});
ok((await visitor.locator('[data-pa-reading]').innerText().catch(() => '')).trim() === '1,200+ reading now', '"1,200+ reading now" fills in beside the badge');
const titles = await visitor.locator('.pa-trending--cards [data-pa-f=title]').allInnerTexts();
const ranks = await visitor.locator('.pa-trending--cards [data-pa-list] [data-pa-f=rank]').allInnerTexts();
ok(JSON.stringify(titles) === JSON.stringify(['Refreshed F', 'Refreshed E', 'Refreshed D', 'Refreshed C']), 'the box refreshes in place from the JSON, skipping the story on screen', JSON.stringify(titles));
ok(JSON.stringify(ranks) === JSON.stringify(['1', '2', '3', '4']), '…numbered by their places in the ranking', JSON.stringify(ranks));
const titleAfter = await visitor.locator('h1').first().boundingBox();
ok(Math.abs((titleAfter?.y ?? 0) - (titleBefore?.y ?? 0)) < 1 && kickerBox && kickerBox.height <= 30, 'nothing above the headline moves when the count fills in', JSON.stringify([titleBefore?.y, titleAfter?.y, kickerBox?.height]));
ok(await visitor.locator('.pa-trending__media img[hidden]').count() === 4, 'stories without an image keep their image space, empty', String(await visitor.locator('.pa-trending__media img[hidden]').count()));

// The story stops trending: the badge hides in place (the row keeps its height).
nowBody = { ...nowBody, now: t, trending: [], reading: {} };
await visitor.goto(A.url);
await visitor.waitForLoadState('load');
await visitor.waitForFunction(() => document.querySelector('.pa-kicker')?.classList.contains('pa-kicker--off'), null, { timeout: 5000 }).catch(() => {});
const offState = await visitor.evaluate(() => ({ off: document.querySelector('.pa-kicker').classList.contains('pa-kicker--off'), vis: getComputedStyle(document.querySelector('.pa-kicker .pa-badge')).visibility }));
const titleOff = await visitor.locator('h1').first().boundingBox();
ok(offState.off && offState.vis === 'hidden' && Math.abs((titleOff?.y ?? 0) - (titleBefore?.y ?? 0)) < 1, 'when the story stops trending the badge hides on the cached page, and the headline doesn\'t move', JSON.stringify([offState, titleBefore?.y, titleOff?.y]));

nowBody = { ...nowBody, now: t, reading_at: t - 600, at: t - 7200 };
await visitor.goto(A.url);
await visitor.waitForLoadState('load');
await visitor.waitForTimeout(800);
ok(await visitor.locator('[data-pa-reading]').isHidden(), 'a reader count over three minutes old is never shown');
ok((await visitor.locator('.pa-trending--cards [data-pa-f=title]').allInnerTexts()).every((x) => !x.startsWith('Refreshed')), 'a stale ranking leaves the page\'s own stories in place');
// Placement by selector: the box before the comments, the author's list at the end inside them.
nowBody = null;
wp(`$o = get_option('precision_analytics'); $o['reader']['box_target'] = '#comments'; $o['reader']['box_where'] = 'before'; $o['reader']['author_target'] = '#comments'; $o['reader']['author_where'] = 'append'; update_option('precision_analytics', $o); echo 'ok';`);
await visitor.goto(A.url, { waitUntil: 'domcontentloaded' });
const placed = await visitor.evaluate(() => { const c = document.getElementById('comments'); const box = document.querySelector('.pa-trending--cards'); const au = document.querySelector('.pa-author-reads'); return { comments: !!c, boxBefore: !!(c && box && c.previousElementSibling === box), authorInside: !!(c && au && c.lastElementChild === au), authorOutOfContent: !!(au && !au.closest('.entry-content')) }; });
ok(placed.comments && placed.boxBefore && placed.authorInside && placed.authorOutOfContent, 'boxes move to the element chosen by selector: Trending Now before #comments, the author\'s list at the end inside it', JSON.stringify(placed));
wp(`$o = get_option('precision_analytics'); $o['reader']['author_target'] = 'div['; $o['reader']['box_target'] = '#no-such-element'; update_option('precision_analytics', $o); echo 'ok';`);
mark = consoleErrors.length;
await visitor.goto(A.url, { waitUntil: 'load' });
const stayed = await visitor.evaluate(() => ({ box: !!document.querySelector('.entry-content .pa-trending--cards'), author: !!document.querySelector('.entry-content .pa-author-reads') }));
ok(stayed.box && stayed.author && consoleErrors.length === mark, 'a selector that matches nothing, or that the browser rejects, leaves the box after the article, with no error', JSON.stringify(stayed));
wp(`$o = get_option('precision_analytics'); foreach (['box_target','box_where','author_target','author_where'] as $k) { $o['reader'][$k] = ''; } update_option('precision_analytics', $o); echo 'ok';`);
if (SHOTS) await visitor.screenshot({ path: `${SHOTS}/reader-article.png`, fullPage: true });

console.log('== Shortcode builder ==');
const admin = await session('');
await admin.goto(`${home}/wp-admin/admin.php?page=precision-analytics&tab=shortcodes`);
await admin.waitForFunction(() => document.querySelector('#pa-sc-preview .pa-trending'), null, { timeout: 15000 });
const tabOrder = (await admin.locator('.pa-tabs .pa-tab').allTextContents()).map((x) => x.trim());
ok(tabOrder.indexOf('Shortcode builder') === tabOrder.indexOf('Reader features') + 1 && tabOrder.indexOf('Advanced') === tabOrder.indexOf('Shortcode builder') + 1, 'a "Shortcode builder" tab between Reader features and Advanced', tabOrder.join(', '));
ok((await admin.locator('.pa-main #submit').count()) === 0 && (await admin.inputValue('#pa-sc-code')) === '[pa_trending]', 'nothing to save, and plain [pa_trending] for the defaults', await admin.inputValue('#pa-sc-code'));
await admin.selectOption('#pa-sc-window', '7d');
await admin.selectOption('#pa-sc-published', '0');
await admin.uncheck('#pa-sc-images');
await admin.selectOption('#pa-sc-views', 'before');
await admin.check('#pa-sc-short');
await admin.fill('#pa-sc-count', '3');
await admin.selectOption('#pa-sc-size', 'large');
await admin.selectOption('#pa-sc-color', 'link');
await admin.fill('#pa-sc-title', 'This Week\'s "Top" Posts');
const built = await admin.inputValue('#pa-sc-code');
ok(built === '[pa_trending window="7d" published="0" count="3" images="no" views="before" short="yes" size="large" color="link" title="This Week\'s Top Posts"]', 'the shortcode holds only what differs from the defaults (quotes taken out of the heading)', built);
await admin.waitForFunction(() => { const p = document.getElementById('pa-sc-preview'); return p && !p.hasAttribute('aria-busy') && p.querySelector('.pa-trending--noimg h2')?.textContent.includes('Top Posts'); }, null, { timeout: 15000 });
const prev = await admin.evaluate(() => { const p = document.getElementById('pa-sc-preview'); return { items: p.querySelectorAll('[data-pa-list] > li').length, before: p.querySelector('.pa-trending__views--before')?.textContent, shown: getComputedStyle(p.querySelector('.pa-trending__views--before')).textTransform, img: p.querySelectorAll('[data-pa-list] img').length, ranks: [...p.querySelectorAll('[data-pa-list] .pa-trending__rank')].map((r) => r.textContent).join(',') }; });
ok(prev.items === 3 && /^[\d.,]+K? views?$/.test(prev.before || '') && prev.shown === 'uppercase' && prev.img === 0 && prev.ranks === '1,2,3', 'the preview shows it with this site\'s stories: numbered, no images, views before the headline', JSON.stringify(prev));
ok((await admin.locator('#pa-sc-php').textContent()).startsWith(`<?php echo do_shortcode( '[pa_trending window="7d"`), '…with the template equivalent', await admin.locator('#pa-sc-php').textContent());
await admin.click('#pa-sc-widths button[data-w="none"]');
ok((await admin.locator('#pa-sc-preview').evaluate((p) => p.style.maxWidth)) === 'none' && (await admin.locator('#pa-sc-widths [aria-pressed="true"]').textContent()).trim() === 'Full width', 'the preview width can change');
await admin.click('#pa-sc-widths button[data-w="300px"]');
if (SHOTS) await admin.locator('.pa-main .pa-card').screenshot({ path: `${SHOTS}/shortcode-builder.png` });
// The plain layout: "Trending:" and the top story as one line, its link tagged with its position.
await admin.fill('#pa-sc-title', 'Trending Now');
await admin.selectOption('#pa-sc-layout', 'plain');
await admin.fill('#pa-sc-utm', 'website_link_trending');
const plainCode = await admin.inputValue('#pa-sc-code');
ok(plainCode === '[pa_trending window="7d" published="0" layout="plain" utm_source="website_link_trending"]' && (await admin.inputValue('#pa-sc-title')) === 'Trending:', 'plain: the heading turns to "Trending:", and what plain ignores leaves the shortcode', plainCode);
ok(await admin.locator('#pa-sc-count').evaluate((x) => x.closest('tr').hidden) && await admin.locator('#pa-sc-images').evaluate((x) => x.closest('tr').hidden) && !(await admin.locator('#pa-sc-utm').evaluate((x) => x.closest('tr').hidden)), '…and its rows are hidden (link tracking stays)');
await admin.waitForFunction(() => { const p = document.getElementById('pa-sc-preview'); return p && !p.hasAttribute('aria-busy') && p.querySelector('strong.pa-trending-plain a[class^="mostpopular-"]'); }, null, { timeout: 15000 });
const plainPrev = await admin.evaluate(() => { const s = document.querySelector('#pa-sc-preview strong.pa-trending-plain'); const a = s.querySelector('[data-pa-list] a'); return { text: s.firstChild.textContent, links: s.querySelectorAll('[data-pa-list] a').length, cls: a.className, href: a.getAttribute('href'), title: a.querySelector('span.mostpopular-title')?.textContent || '', attrs: a.getAttributeNames().join(',') }; });
ok(plainPrev.text === 'Trending: ' && plainPrev.links === 1 && /^mostpopular-\d+$/.test(plainPrev.cls) && /\?utm_source=website_link_trending1$/.test(plainPrev.href) && plainPrev.title.length > 0 && plainPrev.attrs === 'class,href', 'the preview is one line: "Trending: " and <a class="mostpopular-ID" href="…?utm_source=website_link_trending1"><span class="mostpopular-title">', JSON.stringify(plainPrev));
if (SHOTS) await admin.locator('.pa-main .pa-card').screenshot({ path: `${SHOTS}/shortcode-builder-plain.png` });
await admin.selectOption('#pa-sc-layout', 'list');
ok((await admin.inputValue('#pa-sc-title')) === 'Trending Now' && !(await admin.locator('#pa-sc-count').evaluate((x) => x.closest('tr').hidden)), 'back to a list: "Trending Now" and its options again');
// Starting further down, with authors, up to 25 — and all time.
await admin.fill('#pa-sc-utm', '');
await admin.fill('#pa-sc-offset', '1');
await admin.check('#pa-sc-author');
await admin.fill('#pa-sc-count', '40');
const offBuilt = await admin.inputValue('#pa-sc-code');
ok(offBuilt === '[pa_trending window="7d" published="0" count="25" offset="1" images="no" author="yes" views="before" short="yes" size="large" color="link"]', 'offset and authors go in the shortcode; How many stops at 25', offBuilt);
await admin.waitForFunction(() => { const p = document.getElementById('pa-sc-preview'); return p && !p.hasAttribute('aria-busy') && p.querySelector('[data-pa-offset="1"] .pa-trending__author'); }, null, { timeout: 15000 });
const offPrev = await admin.evaluate(() => { const p = document.getElementById('pa-sc-preview'); return { first: p.querySelector('[data-pa-list] .pa-trending__rank')?.textContent, by: p.querySelector('[data-pa-list] .pa-trending__author')?.textContent || '' }; });
ok(offPrev.first === '2' && /^by \S/.test(offPrev.by), 'the preview starts at the second story, an author under each headline', JSON.stringify(offPrev));
await admin.selectOption('#pa-sc-window', 'all');
ok((await admin.inputValue('#pa-sc-code')).startsWith('[pa_trending window="all" published="0"'), 'all time is a window');
console.log('== Top posts from the site counter ==');
resetCalls();
// The page counted most of all this hour: not listed (removed after, so reader boxes stay as they were).
wp(`global $wpdb; $wpdb->query($wpdb->prepare("INSERT INTO {$wpdb->prefix}pa_pageviews (post_id, hour, views, samples) VALUES (%d, %d, 99999, 99999)", ${ranked.id}, intdiv(time(), 3600) * 3600)); echo 'ok';`);
await admin.goto(reports('top', '&range=6h&source=counter'));
const counterTop = await admin.locator('.pa-table tbody tr td:nth-child(2) a').allTextContents();
wp(`global $wpdb; $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}pa_pageviews WHERE post_id = %d", ${ranked.id})); echo 'ok';`);
ok(counterTop[0] === 'Reader A leads today' && !counterTop.includes('Contact the newsroom') && (await admin.locator('.pa-table thead th').allTextContents()).join('|') === '#|Post|Views', 'This site\'s counter: its own ranking of posts (not the page), views only (every one counted here, so not "estimated")', JSON.stringify(counterTop.slice(0, 3)));
ok(/from this site's own count of every view\./.test(await txt(admin, '.pa-hours')) && dataCalls().length === 0, '…saying how it counts, without asking Google', await txt(admin, '.pa-hours'));
await Promise.all([admin.waitForNavigation(), admin.locator('.pa-range a', { hasText: 'Last 7 days' }).click()]);
ok(admin.url().includes('source=counter') && admin.url().includes('range=7d'), 'the ranges keep the source', admin.url());
if (SHOTS) await admin.locator('.pa-card').first().screenshot({ path: `${SHOTS}/top-posts-counter.png` });
await admin.context().close();

// That shortcode on a page: listed by the server, then kept current from the JSON's list for it.
const topPage = JSON.parse(wp(`$id = wp_insert_post(['post_type' => 'page', 'post_title' => 'Top posts page', 'post_status' => 'publish', 'post_content' => base64_decode('${Buffer.from(built).toString('base64')}')]); echo wp_json_encode(['id' => $id, 'url' => get_permalink($id)]);`));
nowUrls.length = 0;
nowBody = null;
await visitor.goto(topPage.url);
await visitor.waitForLoadState('load');
await visitor.waitForTimeout(800);
const srv = await visitor.evaluate(() => { const b = document.querySelector('[data-pa-src]'); return b ? { src: b.getAttribute('data-pa-src'), views: b.getAttribute('data-pa-views'), n: b.querySelectorAll('[data-pa-list] > li').length, cls: b.className } : null; });
ok(srv && srv.src === '7d.0' && srv.views === 'before' && srv.n === 3 && /pa-trending--link/.test(srv.cls), 'the page lists the week\'s most read as built', JSON.stringify(srv));
ok(nowUrls.length === 1 && /[?&]w=7d\.0(&|$)/.test(nowUrls[0]) && /[?&]c=1(&|$)/.test(nowUrls[0]), 'one request asks for that list, with view counts', JSON.stringify(nowUrls));
const listed = await visitor.evaluate(async (u) => (await (await fetch(u)).json()).lists, nowUrls[0]);
ok(Array.isArray(listed?.['7d.0']) && listed['7d.0'].length >= 3 && /views?$/.test(listed['7d.0'][0].views_short || ''), '…and the JSON has it (the page showed it, so it is served)', JSON.stringify(listed).slice(0, 160));
const t2 = Math.floor(Date.now() / 1000);
const fakeV = (m, i) => ({ id: m.id, title: `Weekly ${i}`, url: m.url, image: null, thumb: null, views: '12,345 views', views_short: '12.3K views' });
nowBody = { now: t2, at: t2 - 7200, items: [], trending: [], reading: {}, reading_at: t2, lists: { '7d.0': [fakeV(made[5], 'F'), fakeV(made[4], 'E'), fakeV(made[3], 'D')] } };
await visitor.goto(topPage.url);
await visitor.waitForLoadState('load');
await visitor.waitForFunction(() => document.querySelector('[data-pa-src] [data-pa-f=title]')?.textContent === 'Weekly F', null, { timeout: 5000 }).catch(() => {});
const weekly = await visitor.evaluate(() => [...document.querySelectorAll('[data-pa-src] [data-pa-list] > li')].map((li) => li.querySelector('[data-pa-f=views]').textContent + ' ' + li.querySelector('[data-pa-f=title]').textContent));
ok(JSON.stringify(weekly) === JSON.stringify(['12.3K views Weekly F', '12.3K views Weekly E', '12.3K views Weekly D']), 'it refreshes from its own list — short numbers, even while the trending snapshot is stale', JSON.stringify(weekly));
if (SHOTS) await visitor.locator('[data-pa-src]').screenshot({ path: `${SHOTS}/shortcode-on-page.png` });

// The plain line on a page: the server's top story, then the JSON's, its class and tracked link swapped with it.
const plainPage = JSON.parse(wp(`$id = wp_insert_post(['post_type' => 'page', 'post_title' => 'Plain trending page', 'post_status' => 'publish', 'post_content' => base64_decode('${Buffer.from(plainCode).toString('base64')}')]); echo wp_json_encode(['id' => $id, 'url' => get_permalink($id)]);`));
nowBody = null;
await visitor.goto(plainPage.url);
await visitor.waitForLoadState('load');
const plainSrv = await visitor.evaluate(() => { const s = document.querySelector('strong.pa-trending-plain'); const a = s && s.querySelector('a'); return s ? { text: s.textContent.slice(0, 10), cls: a.className, href: a.getAttribute('href') } : null; });
ok(plainSrv && plainSrv.text === 'Trending: ' && /^mostpopular-\d+$/.test(plainSrv.cls) && /\?utm_source=website_link_trending1$/.test(plainSrv.href), 'the page prints "Trending: " and the top story, its link tagged', JSON.stringify(plainSrv));
nowBody = { now: t2, at: t2 - 7200, items: [], trending: [], reading: {}, reading_at: t2, lists: { '7d.0': [fakeV(made[5], 'F'), fakeV(made[4], 'E')] } };
await visitor.goto(plainPage.url);
await visitor.waitForLoadState('load');
await visitor.waitForFunction(() => document.querySelector('strong.pa-trending-plain .mostpopular-title')?.textContent === 'Weekly F', null, { timeout: 5000 }).catch(() => {});
const plainNow = await visitor.evaluate(() => { const a = document.querySelector('strong.pa-trending-plain [data-pa-list] a'); return { n: document.querySelectorAll('strong.pa-trending-plain [data-pa-list] a').length, cls: a.className, href: a.getAttribute('href'), title: a.textContent }; });
ok(plainNow.n === 1 && plainNow.cls === `mostpopular-${made[5].id}` && plainNow.href === `${made[5].url}?utm_source=website_link_trending1` && plainNow.title === 'Weekly F', '…then refreshes to the current top story, class and tracked link with it', JSON.stringify(plainNow));
if (SHOTS) await visitor.locator('strong.pa-trending-plain').screenshot({ path: `${SHOTS}/plain-on-page.png` });

// A box starting at the second story, with authors, on a page: the server's, then the JSON's (authors asked for).
const offCode = '[pa_trending window="7d" published="0" count="2" offset="1" author="yes" images="no"]';
const offPage = JSON.parse(wp(`$id = wp_insert_post(['post_type' => 'page', 'post_title' => 'Offset trending page', 'post_status' => 'publish', 'post_content' => base64_decode('${Buffer.from(offCode).toString('base64')}')]); echo wp_json_encode(['id' => $id, 'url' => get_permalink($id)]);`));
nowUrls.length = 0;
nowBody = null;
await visitor.goto(offPage.url);
await visitor.waitForLoadState('load');
await visitor.waitForTimeout(800);
const rowsOf = () => visitor.evaluate(() => [...document.querySelectorAll('[data-pa-offset] [data-pa-list] > li')].map((li) => `${li.querySelector('.pa-trending__rank').textContent} ${li.querySelector('[data-pa-f=title]').textContent} | ${li.querySelector('[data-pa-f=author]').textContent}`));
const offSrv = await rowsOf();
ok(offSrv.length === 2 && offSrv[0].startsWith('2 ') && offSrv.every((r) => / \| by \S/.test(r)) && nowUrls.some((u) => /[?&]a=1(&|$)/.test(u)), 'the page lists from the second place with bylines, and asks the JSON for authors', JSON.stringify([offSrv, nowUrls]));
const fakeA = (m, i) => ({ ...fakeV(m, i), author: `by Writer ${i}` });
nowBody = { now: t2, at: t2 - 7200, items: [], trending: [], reading: {}, reading_at: t2, lists: { '7d.0': [fakeA(made[5], 'F'), fakeA(made[4], 'E'), fakeA(made[3], 'D')] } };
await visitor.goto(offPage.url);
await visitor.waitForLoadState('load');
await visitor.waitForFunction(() => document.querySelector('[data-pa-offset] [data-pa-f=title]')?.textContent === 'Weekly E', null, { timeout: 5000 }).catch(() => {});
ok(JSON.stringify(await rowsOf()) === JSON.stringify(['2 Weekly E | by Writer E', '3 Weekly D | by Writer D']), '…then refreshes from the JSON\'s second place, authors with it', JSON.stringify(await rowsOf()));
if (SHOTS) await visitor.locator('[data-pa-offset]').screenshot({ path: `${SHOTS}/offset-authors-on-page.png` });

// [pa_views]: printed by the server, then refreshed in place from /views (a cached page stays current).
const countsPage = JSON.parse(wp(`$id = wp_insert_post(['post_title' => 'Counts page', 'post_status' => 'publish', 'post_content' => '<p class="pa-e2e-byline">[pa_views]</p><p class="pa-e2e-card">[pa_views short="yes" label="no"]</p>']); echo wp_json_encode(['id' => $id, 'url' => get_permalink($id)]);`));
const viewsUrls = [];
await visitor.route('**/wp-json/precision-analytics/v1/views*', async (route) => { viewsUrls.push(route.request().url()); await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ views: { [countsPage.id]: { full: '12,345', short: '12.3k', label: 'views' } } }) }); });
await visitor.goto(countsPage.url);
await visitor.waitForLoadState('load');
await visitor.waitForFunction(() => document.querySelector('.pa-e2e-byline .pa-views-count__n')?.textContent === '12,345', null, { timeout: 5000 }).catch(() => {});
const counts = await visitor.evaluate(() => ({ byline: document.querySelector('.pa-e2e-byline .pa-views-count').textContent.trim(), card: document.querySelector('.pa-e2e-card .pa-views-count__n').textContent, cardWord: getComputedStyle(document.querySelector('.pa-e2e-card .pa-views-count__label')).width, icon: !!document.querySelector('.pa-e2e-byline svg.pa-views-count__icon[aria-hidden="true"]') }));
ok(viewsUrls.length === 1 && new RegExp(`/views\\?ids=${countsPage.id}&v=\\d+$`).test(viewsUrls[0]), 'one /views request for the page\'s counts', JSON.stringify(viewsUrls));
ok(counts.byline === '12,345 views' && counts.card === '12.3k' && counts.cardWord === '1px' && counts.icon, 'the counts are put in place as printed: "12,345 views" in the byline, "12.3k" on the card (its word for screen readers only)', JSON.stringify(counts));
if (SHOTS) await visitor.locator('.pa-e2e-byline .pa-views-count').screenshot({ path: `${SHOTS}/views-byline.png` });
if (SHOTS) await visitor.locator('.pa-e2e-card .pa-views-count').screenshot({ path: `${SHOTS}/views-card.png` });
await visitor.unroute('**/wp-json/precision-analytics/v1/views*');
nowBody = null;
await visitorCtx.close();
wp(`$o = get_option('precision_analytics'); $o['reader']['enabled'] = false; update_option('precision_analytics', $o); echo 'ok';`);

// ======================================================================
const log = existsSync(`${E}/debug.log`) ? readFileSync(`${E}/debug.log`, 'utf8').slice(logBefore) : '';
const ours = log.split('\n').filter((l) => /precision-analytics/.test(l) && /(Warning|Notice|Fatal|Deprecated)/.test(l));
ok(ours.length === 0, 'no PHP warnings or notices from the plugin', ours.slice(0, 3).join(' | '));
ok(consoleErrors.length === 0, 'no console errors', consoleErrors.join(' | '));
await browser.close();
console.log(fails ? `\n${fails} FAILED` : '\nALL PASSED');
process.exit(fails ? 1 : 0);
