// The guided service-account setup, driven in real Chrome against the
// throwaway site from tests/e2e/clicks/setup.sh, with Google faked by
// fixtures/pa-e2e-google.php (no real Google account involved).
//
//   node tests/e2e/reporting/browser.mjs <scratch-dir> [screenshot-dir]
//
// Serve <scratch-dir>/wp first (temporary launch.json entry + preview_start).
import { createRequire } from 'node:module';
import { readFileSync, writeFileSync, mkdirSync, copyFileSync } from 'node:fs';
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
const fx = JSON.parse(readFileSync(`${E}/fixtures.json`, 'utf8'));
const home = fx.home;
const token = readFileSync(`${E}/login-token`, 'utf8').trim();
const PHP = process.env.PA_E2E_PHP || '/opt/homebrew/bin/php';
const WPCLI = '/Applications/Local.app/Contents/Resources/extraResources/bin/wp-cli/wp-cli.phar';
const wp = (code) => execFileSync(PHP, ['-d', 'display_errors=stderr', WPCLI, `--path=${E}/wp`, 'eval', code], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'] }).trim();
const mode = (m) => wp(`update_option('pa_e2e_google', ${JSON.stringify(m)}); delete_transient('precision_analytics_token');`);

let fails = 0;
const ok = (cond, label, detail = '') => {
  console.log(`${cond ? 'PASS' : 'FAIL'} ${label}${cond || !detail ? '' : `  [${detail}]`}`);
  if (!cond) fails++;
};

// Fake Google + this site's Measurement ID.
copyFileSync(join(HERE, 'fixtures/pa-e2e-google.php'), `${E}/wp/wp-content/mu-plugins/pa-e2e-google.php`);
wp(`$o = get_option('precision_analytics'); $o['general']['measurement_id'] = 'G-E2ETEST01'; $o['reporting']['enabled'] = false; $o['reporting']['property_id'] = ''; $o['reporting']['service_account_json'] = ''; update_option('precision_analytics', $o); update_option('pa_e2e_google', ''); update_option('pa_e2e_google_calls', []);`);

// Key files: a real RSA key in Google's JSON layout, plus the usual wrong files.
const keys = `${E}/keys`;
mkdirSync(keys, { recursive: true });
const { privateKey } = generateKeyPairSync('rsa', { modulusLength: 2048, privateKeyEncoding: { type: 'pkcs8', format: 'pem' }, publicKeyEncoding: { type: 'spki', format: 'pem' } });
const EMAIL = 'precision-analytics@e2e-project.iam.gserviceaccount.com';
const key = { type: 'service_account', project_id: 'e2e-project', private_key_id: 'abcdef1234567890', private_key: privateKey, client_email: EMAIL, client_id: '1', token_uri: 'https://oauth2.googleapis.com/token' };
writeFileSync(`${keys}/key.json`, JSON.stringify(key, null, 2));
writeFileSync(`${keys}/oauth-client.json`, JSON.stringify({ web: { client_id: 'x.apps.googleusercontent.com', client_secret: 'y' } }));
const cutKey = JSON.stringify({ ...key, private_key: privateKey.slice(0, 400) });
writeFileSync(`${keys}/cut-key.json`, cutKey);

const browser = await chromium.launch({ executablePath: process.env.PA_E2E_CHROME || '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome', headless: true });
const ctx = await browser.newContext({ viewport: { width: 1280, height: 1100 } });
await ctx.route('**/*', (r) => (r.request().url().startsWith(home) ? r.continue() : r.fulfill({ status: 204, body: '' })));
await ctx.grantPermissions(['clipboard-read', 'clipboard-write'], { origin: home });
const page = await ctx.newPage();
const consoleErrors = [];
page.on('console', (m) => { if (m.type() === 'error' && !/favicon/.test(m.text())) consoleErrors.push(m.text()); });
page.on('pageerror', (e) => consoleErrors.push(String(e)));
page.on('close', () => console.log('  [page closed]'));
page.on('crash', () => console.log('  [page CRASHED]'));
browser.on('disconnected', () => console.log('  [browser disconnected]'));
page.on('dialog', (d) => { console.log('  [dialog] ' + d.type() + ': ' + d.message()); d.dismiss(); });

const text = async (sel) => ((await page.locator(sel).first().textContent()) || '').replace(/\s+/g, ' ').trim();
const notices = async () => (await page.locator('.notice').allTextContents()).map((t) => t.replace(/\s+/g, ' ').trim()).join(' | ');
const save = async () => { await Promise.all([page.waitForNavigation(), page.getByRole('button', { name: 'Save Changes' }).click()]); };
const test = async () => { await Promise.all([page.waitForNavigation(), page.getByRole('button', { name: 'Test connection' }).click()]); };
// The page reads a picked file asynchronously: wait for its verdict.
const pick = async (path) => {
  await page.evaluate(() => { document.getElementById('pa-sa-file-out').textContent = ''; });
  await page.setInputFiles('#pa-sa-file', path);
  await page.waitForFunction(() => document.getElementById('pa-sa-file-out').textContent !== '', null, { timeout: 10000 });
};
const find = async () => {
  await page.click('#pa-sa-find');
  await page.waitForFunction(() => { const t = document.getElementById('pa-sa-find-out').textContent; return t && !/Asking Google/.test(t); }, null, { timeout: 15000 });
};

await page.goto(`${home}/?pa_e2e_login=${token}&to=${encodeURIComponent('admin.php?page=precision-analytics&tab=reporting')}`);

console.log('== Sign-in method panels ==');
ok(await page.locator('tbody.pa-auth-panel[data-auth="service_account"]').isVisible(), 'service-account setup shown by default');
ok(await page.locator('tbody.pa-auth-panel[data-auth="oauth"]').isHidden(), 'OAuth fields hidden');
await page.selectOption('#pa_reporting_auth_method', 'oauth');
ok(await page.locator('tbody.pa-auth-panel[data-auth="service_account"]').isHidden() && await page.locator('tbody.pa-auth-panel[data-auth="oauth"]').isVisible(), 'choosing OAuth swaps the panels');
await page.selectOption('#pa_reporting_auth_method', 'service_account');
ok(await page.locator('#pa-sa-find').isDisabled() && await page.locator('#pa-sa-copy').isDisabled(), 'Find and Copy wait for a key');
ok(await page.locator('.pa-step').first().locator('details').evaluate((d) => d.open), 'step 1 instructions open while there is no key');
ok((await page.locator('.pa-step a[href*="flows/enableapi?apiid=analyticsdata.googleapis.com,analyticsadmin.googleapis.com"]').count()) === 1, 'one link turns on both APIs');

console.log('== Step 2: the key file ==');
await pick(`${keys}/oauth-client.json`);
ok(/OAuth client/.test(await text('#pa-sa-file-out')), 'an OAuth client file is named as the wrong file', await text('#pa-sa-file-out'));
ok((await page.inputValue('#pa_reporting_service_account_json')) === '', '…and is not queued for saving');
await pick(`${keys}/cut-key.json`);
ok(/cut short/.test(await text('#pa-sa-file-out')), 'a key cut short is named as soon as it is picked', await text('#pa-sa-file-out'));
ok((await page.inputValue('#pa_reporting_service_account_json')) === '' && await page.locator('#pa-sa-find').isDisabled(), '…and is neither queued nor searchable');
await pick(`${keys}/key.json`);
const picked = await text('#pa-sa-file-out');
ok(picked.includes(EMAIL) && /Save Changes/.test(picked), 'the right file shows whose key it is', picked);
ok((await text('#pa-sa-email')) === EMAIL, 'step 3 shows the email straight away');
ok(await page.locator('#pa-sa-find').isEnabled() && await page.locator('#pa-sa-copy').isEnabled(), 'Find and Copy are ready');

console.log('== Step 3: copy the email ==');
await page.click('#pa-sa-copy');
await page.waitForTimeout(300);
ok((await text('#pa-sa-copy-out')) === 'Copied.', 'Copy confirms');
ok((await page.evaluate(() => navigator.clipboard.readText())) === EMAIL, 'the clipboard holds the email');

console.log('== Step 4: find the property (before saving) ==');
await find();
const found = await text('#pa-sa-find-out');
ok(/G-E2ETEST01/.test(found), 'matched this site\'s Measurement ID', found);
ok((await page.inputValue('#pa-sa-props')) === '222' && (await page.inputValue('#pa_reporting_property_id')) === '222', 'property 222 selected and filled in');
ok(await page.locator('#pa_reporting_enabled').isChecked(), 'reporting switched on for you');
ok((await page.locator('#pa-sa-props option').count()) === 4, 'all 3 properties listed (+ the prompt)');
const calls = JSON.parse(wp(`echo wp_json_encode(get_option('pa_e2e_google_calls'));`));
ok(calls.some((c) => c.host === 'oauth2.googleapis.com' && c.iss === EMAIL), 'Google was signed in to with the just-picked (unsaved) key');
ok(calls.filter((c) => c.path.endsWith('/dataStreams')).length === 2, 'stopped checking streams at the match (111, then 222)');
if (SHOTS) await page.locator('#pa-sa-setup').screenshot({ path: `${SHOTS}/setup-before-save.png` });

console.log('== Save ==');
await save();
ok((await notices()).includes(`Service-account key saved for ${EMAIL}`), 'save confirms whose key was stored', await notices());
const saved = await text('.pa-key-saved');
ok(saved.includes(EMAIL) && saved.includes('project e2e-project') && saved.includes('key abcdef12'), 'step 2 shows the saved key, without its secret', saved);
const body = privateKey.split('\n')[1];
ok(!(await page.content()).includes('-----BEGIN PRIVATE KEY-----') && !(await page.content()).includes(body), 'the private key appears nowhere in the page');
ok((await page.inputValue('#pa_reporting_service_account_json')) === '', 'the key box is empty (write-only)');
const stored = wp(`$o = get_option('precision_analytics'); echo $o['reporting']['service_account_json'];`);
ok(stored.startsWith('pa-sealed:v1:') && !stored.includes('BEGIN') && !stored.includes(EMAIL), 'stored sealed — no key or email readable in the database');
ok((await page.locator('.pa-step.is-done').count()) >= 3, 'steps 1, 2 and 4 show as done', String(await page.locator('.pa-step.is-done').count()));
ok((await page.inputValue('#pa_reporting_property_id')) === '222' && await page.locator('#pa_reporting_enabled').isChecked(), 'property and Enable saved');
if (SHOTS) await page.locator('#pa-sa-setup').screenshot({ path: `${SHOTS}/setup-saved.png` });

console.log('== Test connection, and Google\'s failure modes ==');
await test();
ok(/Connection succeeded/.test(await notices()), 'Test connection succeeds', await notices());
ok(/Connected — the test succeeded/.test(await text('.pa-setup-status')), 'the card now says Connected', await text('.pa-setup-status'));
ok((await page.locator('.pa-step.is-done').count()) === 4, 'all four steps done (access proven by the test)', String(await page.locator('.pa-step.is-done').count()));
if (SHOTS) await page.locator('#pa-sa-setup').screenshot({ path: `${SHOTS}/setup-connected.png` });

// A cached report, as a sync leaves behind: it must not keep "Connected" alive on its own.
wp(`update_option('precision_analytics_reports', ['e2e' => ['data' => [], 'fetched' => time()]], false);`);
await page.reload();
ok(/Connected — reports are syncing/.test(await text('.pa-setup-status')), 'with reports cached, the card says they are syncing', await text('.pa-setup-status'));

mode('data_denied');
await test();
let n = await notices();
ok(/Viewer/.test(n) && n.includes(EMAIL) && n.includes('222'), 'no access → names the email, the property and the Viewer role', n);
ok((await page.locator('.notice a[href*="analytics.google.com"]').count()) === 1, '…with a link to GA4 Admin');
ok((await page.locator('.pa-setup-status.is-ok').count()) === 0 && /Click "Test connection"/.test(await text('.pa-setup-status')), 'a failed test takes back the Connected status', await text('.pa-setup-status'));
ok(wp(`echo count(get_option('precision_analytics_reports', []));`) === '1', '…even though cached reports remain');

mode('revoked');
await test();
n = await notices();
ok(/no longer accepts this key/.test(n), 'deleted/disabled key → says so', n);
ok((await page.locator('.notice a[href*="serviceaccounts?project=e2e-project"]').count()) === 1, '…with a link to the project\'s service accounts');

mode('admin_disabled');
await find();
n = await text('#pa-sa-find-out');
ok(/Google Analytics Admin API is turned off/.test(n) && n.includes('e2e-project'), 'Admin API off → says which API and project (saved key used)', n);
ok((await page.locator('#pa-sa-find-out a[href*="apis/library/analyticsadmin.googleapis.com?project=e2e-project"]').count()) === 1, '…with the switch\'s link');

mode('no_properties');
await find();
ok(/can't see any GA4 properties yet/.test(await text('#pa-sa-find-out')), 'no properties → points back to step 3', await text('#pa-sa-find-out'));
mode('');

console.log('== Connected is for one property ==');
await test();
ok((await page.locator('.pa-setup-status.is-ok').count()) === 1, 'connected again');
await page.fill('#pa_reporting_property_id', '111');
await save();
ok((await page.locator('.pa-setup-status.is-ok').count()) === 0, 'another property: not connected until tested', await text('.pa-setup-status'));
ok(wp(`echo count(get_option('precision_analytics_reports', []));`) === '0', '…and the old property\'s cached reports are dropped');

console.log('== A damaged key is refused; the saved one stays ==');
await page.click('.pa-paste > summary');
await page.fill('#pa_reporting_service_account_json', cutKey);
await save();
n = await notices();
ok(/The key wasn't saved/.test(n) && /can't be read/.test(n), 'a cut-short key is refused with the reason', n);
ok((await text('.pa-key-saved')).includes(EMAIL), 'the previously saved key is still there');

console.log('== Pasting a key: one click on Save saves it ==');
await page.click('.pa-paste > summary');
// Typed like a paste, with no blur before the click: the check must not move Save from under it.
await page.locator('#pa_reporting_service_account_json').focus();
await page.keyboard.insertText(JSON.stringify(key));
ok((await text('#pa-sa-file-out')).includes(EMAIL), 'a pasted key is checked as it lands', await text('#pa-sa-file-out'));
await save();
ok(/saved|Saved/.test(await notices()) && (await text('.pa-key-saved')).includes(EMAIL), 'the first click saved it', await notices());

console.log('== With an OAuth client stored, Save still saves ==');
wp(`$o = get_option('precision_analytics'); $o['reporting']['oauth_client_id'] = 'e2e.apps.googleusercontent.com'; $o['reporting']['oauth_client_secret'] = 'e2e-secret'; update_option('precision_analytics', $o);`);
await page.goto(`${home}/wp-admin/admin.php?page=precision-analytics&tab=reporting`);
const forms = await page.evaluate(() => ({
  nested: document.querySelectorAll('form form').length,
  outerActions: [...document.querySelectorAll('form[action="options.php"] [name="action"]')].map((el) => el.value),
  connect: !!document.querySelector('form#pa-form-precision_analytics_oauth_connect') && !!document.querySelector('button[form="pa-form-precision_analytics_oauth_connect"]'),
}));
ok(forms.nested === 0 && JSON.stringify(forms.outerActions) === '["update"]' && forms.connect, 'the Connect button has its own form, outside the settings form', JSON.stringify(forms));
const hostBox = page.locator('input[name="precision_analytics[reporting][host_filter]"][type=checkbox]');
const wasOn = await hostBox.isChecked();
await hostBox.setChecked(!wasOn);
await save();
ok(wp(`$o = get_option('precision_analytics'); echo empty($o['reporting']['host_filter']) ? 'off' : 'on';`) === (wasOn ? 'off' : 'on'), 'Save Changes saved the Reporting tab', await notices());
await page.locator('input[name="precision_analytics[reporting][host_filter]"][type=checkbox]').setChecked(wasOn);
await save();
wp(`$o = get_option('precision_analytics'); $o['reporting']['oauth_client_id'] = ''; $o['reporting']['oauth_client_secret'] = ''; update_option('precision_analytics', $o);`);

console.log('== Remove ==');
await page.check('input[name="precision_analytics[reporting][service_account_remove]"]');
await save();
ok((await notices()).includes('Service-account key removed.'), 'remove confirms', await notices());
ok((await page.locator('.pa-key-saved').count()) === 0 && await page.locator('#pa-sa-find').isDisabled(), 'no key: back to the start');
ok(wp(`$o = get_option('precision_analytics'); echo strlen($o['reporting']['service_account_json']);`) === '0', 'the key is gone from the database');

console.log('== Scroll depth ==');
await page.goto(`${home}/wp-admin/admin.php?page=precision-analytics&tab=advanced`);
ok(!(await page.locator('input[name="precision_analytics[events][enabled]"][type=checkbox]').isChecked()), 'link events are off');
await page.check('input[name="precision_analytics[events][scroll_depth]"][type=checkbox]');
await save();
ok(wp(`$o = get_option('precision_analytics'); echo $o['events']['scroll_depth'] ? 'on' : 'off', '/', $o['events']['enabled'] ? 'on' : 'off';`) === 'on/off', 'scroll depth saves on, with link events still off');
const longRead = JSON.parse(wp(`$id = wp_insert_post(['post_title' => 'A long read', 'post_status' => 'publish', 'post_content' => str_repeat('<p>' . str_repeat('Lorem ipsum dolor sit amet. ', 40) . '</p>', 60)]); echo wp_json_encode(['url' => get_permalink($id)]);`));
const reader = await browser.newContext({ viewport: { width: 1280, height: 800 } });
await reader.route(/googletagmanager\.com/, (r) => r.abort()); // gtag() still queues in dataLayer; nothing goes to Google.
const rp = await reader.newPage();
rp.on('pageerror', (e) => consoleErrors.push(`reader: ${e.message}`));
await rp.goto(longRead.url);
const depthSent = () => rp.evaluate(() => (window.dataLayer || []).filter((a) => a && a[0] === 'event' && a[1] === 'scroll_depth').map((a) => a[2]));
ok((await depthSent()).length === 0 && await rp.evaluate(() => !!document.getElementById('precision-analytics-scroll') && !document.getElementById('precision-analytics-events')), 'a visitor\'s page has the scroll script (no link-event script), and nothing is sent before they scroll');
await rp.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight * 0.3));
await rp.waitForTimeout(700);
const firstQuarter = (await depthSent()).map((p) => p.percentage);
ok(JSON.stringify(firstQuarter) === JSON.stringify(['25%']), 'scrolling a third of the way down sends 25%', JSON.stringify(firstQuarter));
await rp.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
await rp.waitForTimeout(700);
await rp.evaluate(() => window.scrollTo(0, 0));
await rp.waitForTimeout(700);
const depths = await depthSent();
ok(JSON.stringify(depths.map((p) => p.percentage)) === JSON.stringify(['25%', '50%', '75%', '100%']) && depths.every((p) => p.non_interaction === true && Number.isInteger(p.scroll_timing)), '…then 50%, 75% and 100% at the end, each once, with MonsterInsights\' parameters', JSON.stringify(depths));
await reader.close();
wp(`$o = get_option('precision_analytics'); $o['events']['scroll_depth'] = false; update_option('precision_analytics', $o); echo 'ok';`);

console.log('== Google\'s tag only after consent ==');
await page.goto(`${home}/wp-admin/admin.php?page=precision-analytics&tab=advanced`);
await page.check('input[name="precision_analytics[consent][enabled]"][type=checkbox]');
await save();
// A visitor, with every request to Google answered here and noted.
const asked = [];
const consentVisitor = await browser.newContext({ viewport: { width: 1280, height: 800 } });
await consentVisitor.route(/googletagmanager\.com/, (r) => { asked.push(r.request().url()); return r.fulfill({ status: 200, contentType: 'text/javascript', body: '' }); });
const cv = await consentVisitor.newPage();
cv.on('pageerror', (e) => consoleErrors.push(`consent visitor: ${e.message}`));
await cv.goto(longRead.url);
await cv.waitForTimeout(800);
ok(asked.length === 1 && asked[0].includes('gtag/js?id=G-E2ETEST01'), 'Consent Mode alone: Google\'s tag loads with the page (consent denied, cookieless)', JSON.stringify(asked));

await page.goto(`${home}/wp-admin/admin.php?page=precision-analytics&tab=advanced`);
ok(await page.locator('input[name="precision_analytics[consent][until_granted]"][type=checkbox]').count() === 1, 'Advanced has "Load Google\'s tag only after consent"');
await page.check('input[name="precision_analytics[consent][until_granted]"][type=checkbox]');
await save();
ok(wp(`$o = get_option('precision_analytics'); echo $o['consent']['until_granted'] ? 'on' : 'off';`) === 'on', '…and it saves');

for (const [how, grant] of [['updateConsent()', () => window.precisionAnalytics.updateConsent({ analytics_storage: 'granted', ad_storage: 'granted' })], ['gtag("consent","update") from a banner', () => window.gtag('consent', 'update', { analytics_storage: 'granted' })]]) {
  asked.length = 0;
  await cv.goto(longRead.url);
  await cv.waitForTimeout(800);
  const waiting = asked.length === 0 && await cv.evaluate(() => !document.getElementById('precision-analytics-gtag-js') && (window.dataLayer || []).some((a) => a && a[0] === 'config'));
  await cv.evaluate(() => window.precisionAnalytics.updateConsent({ ad_storage: 'granted' }));
  await cv.waitForTimeout(300);
  const adsOnly = asked.length;
  await cv.evaluate(grant);
  await cv.waitForTimeout(800);
  ok(waiting && adsOnly === 0 && asked.length === 1 && asked[0].includes('gtag/js?id=G-E2ETEST01') && await cv.evaluate(() => !!document.getElementById('precision-analytics-gtag-js')), `waiting for consent: nothing goes to Google until analytics is granted (${how}), then the tag loads once`, JSON.stringify({ waiting, adsOnly, asked }));
}
asked.length = 0;
await cv.goto(longRead.url);
await cv.evaluate(() => window.precisionAnalytics.updateConsent({ analytics_storage: 'denied' }));
await cv.waitForTimeout(800);
ok(asked.length === 0, '…and a visitor who declines sends Google nothing', JSON.stringify(asked));
await consentVisitor.close();
wp(`$o = get_option('precision_analytics'); $o['consent']['enabled'] = false; $o['consent']['until_granted'] = false; update_option('precision_analytics', $o); echo 'ok';`);

ok(consoleErrors.length === 0, 'no console errors', consoleErrors.join(' | '));
await browser.close();
console.log(fails ? `\n${fails} FAILED` : '\nALL PASSED');
process.exit(fails ? 1 : 0);
