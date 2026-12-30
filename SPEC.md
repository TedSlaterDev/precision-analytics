# Precision Analytics — Specification

A lean WordPress plugin for precise Google Analytics 4: rich custom dimensions,
traffic sampling, Consent Mode v2, and a cached GA4 Data API reporting layer
whose results are reusable across the site. Built to the conventions of Heirloom
SEO (PSR-4, modular, no runtime Composer deps, PHP 8.1+, WP 6.0+).

## Identity
- Namespace: `OrchardGrove\PrecisionAnalytics`
- Text domain / slug: `precision-analytics`
- Single option row: `precision_analytics` (autoloaded), read via `Settings\Options`
- Constants: `PRECISION_ANALYTICS_VERSION|_FILE|_DIR|_URL|_BASENAME`

## Module map
`Plugin` (singleton) boots enabled modules, each implementing `ModuleInterface`:

- **Tracking\Tracking** — on `wp_head` (priority 1) decides whether to emit
  output by combining `Context::isTrackable()`, a configured Measurement ID, and
  `Sampling\Sampler::shouldTrack()`. Delegates to `Gtag` or `DataLayer` by the
  `general.transport` option, and prints `Consent` defaults first.
- **Tracking\Gtag** — prints the `gtag.js` loader, `consent default`, then
  `config <ID>` carrying the `Dimensions` parameter map (plus `debug_mode` when
  enabled).
- **Tracking\DataLayer** — GTM mode: prints the container snippet and a
  `dataLayer.push` of the same parameter map.
- **Tracking\Dimensions** — registry mapping each enabled attribute to a GA4
  event-parameter name and scope. `collect(Context)` returns `name => value` for
  the current request. The registry is the single source of truth shown in the
  Attributes tab's "register in GA4" helper.
- **Tracking\Consent** — builds the Consent Mode v2 `default` command
  (analytics/ad storage, EEA region scoping, `wait_for_update`, url passthrough)
  and ships a tiny inline `window.precisionAnalytics.updateConsent()` helper.
- **Tracking\Events** *(optional, off by default)* — outbound-link and
  file-download events; warns that GA4 Enhanced Measurement may already cover them.
- **Sampling\Sampler** — `shouldTrack(Context)` resolves: hard **exclusions**
  (admin/role/logged-in/user ID) → first matching **per-segment rule** rate →
  **global rate**. The yes/no is deterministic per visitor via a salted hash of
  request signals (IP + user agent + daily rotation, never stored), so a visitor
  is consistently in or out of the sample without needing a cookie set before
  headers. Override the seed with the `precision_analytics/sample_seed` filter.
- **Reporting\Reporting** — registers the sync cron, dashboard widget, shortcode,
  and block. Front-end consumers only ever read the cache, never the API.
- **Reporting\Auth\{AuthInterface,ServiceAccountAuth,OAuthAuth}** —
  `access_token()` abstraction. `ServiceAccountAuth` signs an RS256 JWT
  (`Support\ServiceAccountToken`, dependency-free `openssl_sign`) and exchanges it
  for a token scoped `analytics.readonly`, cached to expiry. `OAuthAuth` is a stub.
- **Reporting\DataApiClient** — `runReport()` against
  `analyticsdata.googleapis.com` for a property.
- **Reporting\Sync** — WP-Cron (`precision_analytics_sync`, default 900s). Runs
  the configured queries and stores them through `Cache`.
- **Reporting\Cache** — transient TTL cache keyed by query signature, with
  last-good fallback when the API errors.
- **Reporting\Reports** — typed reads from cache: `summary()` and
  `popularPosts($window, $count, $post_type)`; maps GA4 rows back to `WP_Post`
  via `customEvent:post_id` (preferred) or `pagePath` + `url_to_postid()`.
- **Reporting\{Widget,Shortcode,Block}** + `template-tags.php` — consumers.
- **Settings\SettingsPage** — tabbed admin UI (General, Attributes, Sampling,
  Consent, Reporting) with a single merge-safe sanitize callback.
- **Cli\Commands** — `wp precision-analytics sync|status`.

## Tracking output contract
For a trackable, sampled-in request with Measurement ID `G-XXX` and attributes
author/post_type/post_id enabled on a single post:

```html
<!-- gtag mode -->
<script>window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}
gtag('consent','default',{analytics_storage:'denied',ad_storage:'denied',region:[...EEA],wait_for_update:500});
gtag('js',new Date());
gtag('config','G-XXX',{post_author:'Ted Slater',post_type:'post',post_id:'123'});</script>
<script async src="https://www.googletagmanager.com/gtag/js?id=G-XXX"></script>
```

GA4 only makes a parameter queryable once a matching **custom dimension** exists
in the property; the Attributes tab lists each `param_name` + scope to register.

## Data model (`precision_analytics` option)
`general` (measurement_id, transport, gtm_id, debug_mode) · `attributes` (per-key
bool) · `sampling` (enabled, rate, exclude_logged_in, exclude_roles[],
exclude_user_ids, rules) · `consent` (enabled, analytics_default, ad_default,
eea_only, url_passthrough, wait_for_update) · `reporting` (enabled, property_id,
auth_method, service_account_json, sync_interval, widget_enabled) · `events` ·
`advanced` (delete_data_on_uninstall). Defaults live in `Options::defaults()`.

## Sampling rule grammar
`sampling.rules` is a textarea, one rule per line: `attribute:value:rate`, e.g.
`post_type:product:100` or `author:ted:100`. Supported attributes: `post_type`,
`post_id`, `page_type`, `author`, `category`, `tag`, `logged_in`, `user_role`.
Rate is 0–100. First match wins; no match falls through to `sampling.rate`.

## Reporting freshness & quotas
The standard Data API is near-real-time (today not finalized for ~24–48h); "last
12 hours" sums the `dateHour` dimension. Sync-and-cache means front-end surfaces
never call Google, keeping within per-property API quotas. A true live counter
(Realtime API) is out of scope for v0.1.0.

## Non-goals (v0.1.0)
Universal Analytics; an account/OAuth broker service; server-side Measurement
Protocol; in-editor content analysis; a full MonsterInsights-style reports area.

## Ad-blocking measurement (0.10.0)
What share of readers block ads (and Google's tag), measured on this site, from
the site view counter's own sampled beacon — no extra request to the site.

- **Switches** — `counter.adblock` (bool, off) and `counter.adblock_cookie`
  (text: the start of a cookie, `name` or `name=value`), under Settings →
  Reporting beside the counter. Saving it on (with the counter on), activation
  and a version change create the table.
- **Client** (`Counter\AdBlock::script()`, spliced into `Counter::script()`) —
  only on the 1 in N views the counter samples. It registers the leave-early
  fallback first (`visibilitychange` → hidden, `pagehide`: send at once —
  without `ab` before the bait is read, with what has settled after it, as at
  the deadline; 0.10.6), sets a `WAIT_MS` (2.5 s) deadline, then runs each
  check in its own `try`, and sends the counter's body exactly once, with `ab`
  when the checks finished or the deadline passed. With "Load Google's tag only
  after consent" on (`Consent::untilGranted()`), `config()` leaves both ad
  requests out (0.10.6): nothing may reach Google before consent. Flags (`ab`,
  0–127; the endpoint alone writes `UNCHECKED` 128 — see 0.11.0):
  - `DECOY` 1 — an offscreen bait `div` with `DECOY_CLASSES` (each hidden by an
    exact generic `##.class` rule in both EasyList and AdGuard Base, with no
    exception anywhere) and inline `display:block`, read back at `DECOY_MS`
    (1.2 s; blockers add generic rules lazily): removed, `display:none` or zero
    height.
  - `REQUEST` 2 — a `HEAD`, `no-cors`, cookie-less fetch of `AD_PROBE`
    (`pagead2.googlesyndication.com/pagead/show_ads.js`, blocked by EasyList and
    AdGuard Base, no exception list lets it through) rejected before the beacon
    goes. Still pending = not blocked. Filter `precision_analytics/adblock_probe_url`
    ('' turns it off; only an http(s) URL is accepted).
  - `REQUEST2` 64 (0.10.4) — the same for `AD_PROBE_2`
    (`tpc.googlesyndication.com/sodar/sodar2.js`; EasyList and AdGuard Base
    block the whole host, no exception). Why: in fresh default profiles Brave's
    standard Shields ANSWER `AD_PROBE`, `gpt.js` and the AdSense library (Brave
    lets ad-detection URLs through) and leave the bait alone, but REFUSE this
    one; fresh Chrome and Edge answer both (`tests/e2e/adblock/fresh-browsers.mjs`,
    11-08: refused by Brave also `adservice.google.com/adsid/integrator.js`
    (Acceptable Ads exception), the IMA SDK `ima3.js` (uBO redirects it on video
    sites), Taboola/Outbrain/Criteo (tracker lists only)). Same eTLD+1 as
    `AD_PROBE`, so private windows / strict tracking protection treat both
    alike. Filter `precision_analytics/adblock_probe2_url`. "Blocking" = DECOY
    or REQUEST or REQUEST2.
  - `BRAVE` 4 — `navigator.brave.isBrave()`.
  - `GA_CHECKED` 8 / `GA_BLOCKED` 16 — the page has a
    `script[src*="googletagmanager.com/"]`; 8 once a no-cors fetch of it is
    made, 8|16 when it was refused before the beacon goes. Still pending = not
    blocked, like the ad requests (0.10.6; before, a slow answer left it
    unchecked, which read the blocked share high). Tracker blocking
    (EasyPrivacy and friends), not ad blocking.
  - `COOKIE` 32 — `document.cookie` has a cookie starting with the setting,
    read as the checks start and again as the beacon goes (0.10.3), so one
    another script sets during the view (a membership callback ~1 s in) counts
    if it is there by then; one set later shows from the next view.
- **Never in the inline script**: the text "adsbygoogle" (an AdGuard site rule
  aborts inline scripts containing it that create an element; string literals
  escape its `b`), and `navigator.userAgent` with
  `Object.getOwnPropertyDescriptor` (another one's needles).
  `tests/e2e/adblock/filterlists.py` checks the classes, the probe and these
  needles against the shipped lists for a given site host.
- **Server** (`Clicks\Endpoint::tallyAdBlock()`) — only for views the counter
  took (after its caps), only with `counter.adblock` on, only for a valid set
  (`AdBlock::isValid()`: an int 0–127, `GA_BLOCKED` only with `GA_CHECKED`);
  anything else is ignored and the view still counts. Device from the UA:
  0 desktop, 1 phone, 2 tablet (an iPad asking for desktop sites is a desktop).
- **Store** (`Counter\AdBlockStore`) — `{prefix}pa_adblock` (`day` date in the
  site's time zone, `device`, `flags`, `samples`; PK day+device+flags): at most
  192 rows a day. Atomic `INSERT … ON DUPLICATE KEY UPDATE`. Installed like the
  counter's (dbDelta, then `SHOW TABLES`, then the version option); remade by
  the endpoint if it goes missing. Days older than 400 are pruned once a day
  from the 5-minute tally cron, in batches. Uninstall drops it.
- **Report** (Reports → Ad blocking, `Counter\AdBlockReport`) — needs no
  Google connection (rendered before the `isConfigured()` check, like Outgoing
  clicks). 7/30/90 days in the site's time zone. "Block ads" = DECOY or
  REQUEST or REQUEST2, with its likely range (95% Wilson score interval, shown as "likely
  low–high%" — the Wald ± 1.96·√(p(1−p)/n) said "± 0" at 0% and ran wild at
  small n; 0.10.2), a "too few views" note under 30 samples, and each table's
  Block ads range on hover; per signal; Brave; Google's
  tag blocked as a share of views where it was checked; by device; with and
  without the cookie; Brave and other browsers (0.10.4); which check caught
  them — both, bait only, request (either) only, neither — overall, by device
  and Brave/other (0.10.4); a bar a day per signal and for the samples; caveats
  (readers who allow ads count as not blocking; Firefox strict/private and Edge
  strict and DNS blockers show as a refused request; Brave may leave the bait;
  readers who leave before the bait is read are counted but not checked; purge
  the page cache). A notice shows while the consent setting keeps the ad
  requests out (0.10.6). A warning
  shows when ≥ 90% of ≥ 50 views had the request refused (a CSP is the likely
  cause). Shares are ratios of samples, so the counter's weight cancels.
- **Expected agreement** — not settled. An ad-recovery vendor's "blocked"
  figure for the same site and period has run well below "Block ads" (one
  site, 11-09: about 29% here against the vendor's 12%). The vendor may count
  only blockers its own script detects, or only readers it could serve; compare
  the "which check caught them" split, not the headline, before reading much
  into the gap.

## Review fixes (0.10.6, 2026-11-17)
From a multi-agent review of 0.10.5. Each fix has a test that fails without it.

- **Ad blocking, early leavers** — before, a reader who left between the bait
  read (1.2 s) and the deadline (2.5 s) was sent without `ab`, but a blocker's
  refused requests settle at once while allowed ones wait for the network, so
  the dropped readers were mostly ones who don't block, nudging the shares up.
  Leaving after the bait is read now sends what has settled
  (`tests/js/adblock-harness.cjs`: `leftAfterBait`, `pagehideAfterBait`).
- **Ad blocking, Google's tag** — `GA_CHECKED` once the fetch is made (above).
- **Ad blocking, consent** — no ad requests while Google's tag waits for
  consent (above).
- **Author figures, a period running today** — `figures()` started its
  counter top-up at Google's newest processed hour, which early in the day is
  still yesterday's, so `pa_post_views_between()` for today added yesterday's
  last hours. The top-up now starts no earlier than the period's first
  midnight.
- **Author figures, stand-ins** — when Google can't answer and there's no
  copy, the counter stands in, but it keeps only `KEEP_DAYS`. `forTemplate()`
  (behind `pa_post_views()` / `pa_post_views_between()`) now leaves out a post
  published (or a period starting) before the oldest hour kept, instead of
  passing off its last 35 days as the whole. The Views column still shows it,
  dimmed, with its tip. A settled period's copy now lives `KEEP + SETTLED`
  (two days), so a failed refresh a day on still has it to fall back on.
- **WP Popular Posts import** — copying again set `views` from the hours kept,
  so more than `KEEP_DAYS` after WP Popular Posts stopped it dropped the views
  counted in between. With no view recorded since the last copy
  (`IMPORTED_OPTION['from']` = the stop), only `base` is refreshed; a copy
  whose stop is older than the oldest hour kept returns `Store::TOO_LATE` and
  copies nothing (`tests/WppImportTest.php`, real SQL on SQLite).
- **Held for the owner** — the "(other)" floor (`cameUpShort()`) swaps in the
  counter's count when it leads Google's by 1.5× and the sampling error. Where
  the counter's normal lead is near or above 1.5×, that swaps whole classes of
  posts onto the counter's scale. Changing the rule changes author-facing
  figures, so it waits on a decision.

## 0.11.0 (2026-11-17)
The "(other)" floor narrowed, plus six improvements from the 0.10.5 review's
list. Each has a test that fails without it.

- **"(other)" floor** (`AuthorViews::cameUpShort()`) — the counter's count
  replaces Google's for a post only when Google's is under `SHORT_SHARE` (0.2)
  of the counter's AND the gap is beyond the sampling error
  (`counter − google > 2·max(rate, √(counter·rate))`). Before (0.9.x–0.10.6)
  the trigger was the counter leading by 1.5×, which swapped whole classes of
  posts onto the counter's scale on sites where many readers block Google's
  tag. A post with no Google row at all counts as Google's 0, so it is still
  floored once the counter's count is beyond the sampling error.
- **`pa_post_views_report( $ids, $from = null, $to = null )`**
  (`AuthorViews::report()`) — no 200-post cap: `figures()` per chunk of
  `MAX_POSTS`. Returns `views`, `total`, `missing` (Google failed with no copy,
  or a counter stand-in older than `KEEP_DAYS`), `estimated` (stand-ins plus
  floored posts), `stale` (a kept copy was served), `as_of` (the earliest
  chunk's `through`) and `message`. Invalid dates: every published ID missing,
  with a message. `forTemplate()` is now `report()['views']` with the 200 cap.
  Design choice: lists, not a partial total — a template shows "still loading"
  while `missing` isn't empty.
- **Unchecked views** — the beacon carries `av` = `AdBlock::VERSION` (1). The
  endpoint tallies a counted view with no valid `ab`, or with a different `av`
  (a page cached before the checks changed), as flags `AdBlock::UNCHECKED`
  (128; the `flags` column is `tinyint unsigned`). `isValid()` still accepts
  only 0–`ALL` (127), so a beacon can't send 128. `summarize()` counts 128 rows
  as `unchecked` (all, devices, days) and leaves them out of every share;
  cookie and browser groups never see them. The report prints "N of M sampled
  views checked (x%)". `navigator.webdriver` is NOT excluded (that would
  change view counts; left for the owner).
- **Ad-block report** — `range=custom&from&to` (bad dates → last 30 days;
  backwards swapped; `to` capped at today; `from` no earlier than 400 days
  back). CSV (`admin-post.php?action=precision_analytics_adblock_csv`,
  Reports capability + nonce): one row a day plus `total`, counts and
  percentages. Headline: "block ads" = "hide the bait" (DECOY) + "only refuse
  ad requests" (REQUEST/REQUEST2 without DECOY); the vendor comparison uses
  "hide the bait". Post pages only, as before (non-post pages aren't
  measured: design choice).
- **Bait** — `decoyClasses()`: filter `precision_analytics/adblock_bait_classes`
  (non-array → defaults; each class `^-?[A-Za-z_][A-Za-z0-9_-]{0,63}$`; at most
  20; `[]` = no bait, the script sets `rd=1` and runs the request checks).
  `baitFading()`: among non-Brave readers whose ad request was refused, the
  share that also hid the bait over the last `FADE_RECENT` (7) days against the
  `FADE_BEFORE` (30) days before; a warning when it fell below two thirds, with
  at least `FADE_MIN` (100) such readers in each window.
- **Counter health** (`Counter\Health`; Settings → Reporting card + `wp
  precision-analytics status`) — views counted last full hour / this hour /
  yesterday (`Store::sumViews`); warning when the last hour is 0 but
  yesterday wasn't; the tally job unscheduled or more than `OVERDUE` (15 min)
  late; the trending list older than `Trending::STALE`. Google: yesterday's
  top `TOP` (20) posts of the counted types against the counter's same hours
  (`TopPosts::counterRange`), via admin-ajax after the page loads (one Google
  request a day at most: the Yesterday copy is shared with Top posts).
  Warning under `WARN` (85%) unless under `FEW` (30) counted beacons; with the
  ad-block report's last 7 days, the expected share from Google-tag blocking
  alone (1 / (1 − blocked)). Not with GA4 sampling on. No email.
- **Purge notice** (`Support\FrontScripts`) — `VERSION` of the scripts printed
  into pages; the counter's beacon carries it as `sv`. When the stored version
  differs on an update (not a fresh install), `since` = now and admins
  (`manage_options`) see "purge the page cache", with the share of counted
  views in this hour and the last from older pages (endpoint counters
  `pa_sv_<hour>_new|_old`, only bumped while the notice is on). It clears
  itself after an hour once the last full hour had ≥ `CLEAR_MIN` (10) views and
  none old, this hour none old; or on dismiss (nonce); or after `NOTICE_DAYS`
  (3). Bump `FrontScripts::VERSION` whenever the counter, ad-block or reader
  scripts change.

## 0.11.1 (2026-11-21)
- **Trending Now dates** — `[pa_trending date="yes"]` (and `pa_trending_box()`,
  the Shortcode builder's "Dates" checkbox; off by default, never in the plain
  layout): `<time class="pa-trending__date" data-pa-f="date" datetime="ISO">`
  on its own line after the author (a shared "by X · date" line wrapped inside
  names and overflowed at 300 px). Text: `wp_date()` of `get_post_timestamp()`
  in the site's `date_format`, filter `precision_analytics/trending_date_format`
  ($format, $post); no timestamp → empty, hidden by `:empty`. Absolute dates
  only, so a cached page's dates are never wrong (a relative "3 hours ago"
  would go stale between refreshes). The box carries `data-pa-date`; the page
  script then adds `&d=1` to /now, which adds `date` and `date_iso` to every
  item (Render::item()'s 4th argument), and refills both.
- `FrontScripts::VERSION` 2: the reader script changed.

## 0.11.2 (2026-11-25)
- **Ad blocking over time** — `AdBlockReport::trend( $days, $today )`, echoed
  under the line of dates, above the headline figures: one line a share, in a
  fixed order and colour (block ads `blocking`, hide the bait `decoy`, only
  refuse ad requests `request_only` — the two add up to the first — and block
  Google's tag `ga_blocked` of `ga_checked`). A day whose denominator is under
  `FEW` (30) is a gap; a lone day is a dot. Today, still under way, is left off
  the chart (not the table) while under `FEW`, so the lines reach the edge
  instead of stopping short of it. Nothing for fewer than two days; a sentence
  when no day has enough. A line with no day at all (no page had Google's tag)
  is left out of the plot and legend; the others keep their colours.
- Plot: inline SVG, viewBox 1000 × 200 stretched to the card
  (`preserveAspectRatio="none"`, `vector-effect="non-scaling-stroke"`; dots are
  zero-length round-capped paths, so they stay round). y-axis `scale()`: the
  first step of 10 (20 above 50%) above the highest share, 100% at most, so no
  line runs along the top. End labels (value and name) in a column beside the
  plot at fixed px offsets, moved apart by `spread()` (18 px apart, kept inside
  200 px) with a bent leader in the line's colour; ticks and labels are
  zero-height blocks, so their columns size to the text. Under 600 px the end
  labels go; the legend and table carry the names. A hover column a day with a
  crosshair and a `<title>` listing every share and the views checked (CSS
  only: the admin has no script for it). `<details>` "Every day's figures" is
  the table twin; the chart itself is `aria-hidden`, with a screen-reader
  caption pointing to it.
- Colours `#2a78d6 #e0602c #199e70 #c0399f`: checked as a set, every pair (lines
  cross), for colour-blind separation and 3:1 against white.
- The "Block Google's tag" caveat is `gaShortfall( $all )`: with `FEW` views
  checked or more (and not all blocked), it says GA4 saw about 100 − share of
  every 100 post views and the real number is 1 ÷ (1 − share) × GA4's; it calls
  that the least GA4 misses (a blocker that lets the tag load but stops its
  hits isn't caught) and points to Counter health.
- Admin only: `FrontScripts::VERSION` unchanged.

## 0.11.3 (2026-11-25)
- **GA4 against the site's own count** — `Counter\Gap`, a section on Reports →
  Ad blocking after the headline figures and notices, before "By device".
  Shown with the counter on and its table present; without reporting, a
  sentence pointing to Settings → Reporting. The page prints a placeholder and
  an inline script; the comparison comes from admin-ajax
  `precision_analytics_gap` (nonce of the same name, `ReportsPage::capability()`),
  so the report never waits on Google. A failed fetch says so in `.pa-warn`.
- Days: `Gap::window( from, to, today )` on the property's calendar ends
  `SETTLING` (2) days before today and starts no earlier than
  `Store::KEEP_DAYS − 2` days back; null (and a sentence naming the limits)
  when nothing is left.
- Google: `Explorer::rangePosts()` — one `pagePath` report over the days
  (3 × the limit of rows), mapped to posts of the counter's types, skipping the
  front page and posts page, every path of a post added up, the first
  `Gap::POSTS` (200) posts kept. `Explorer::pathsByDay()` — those paths' views
  by `date`, one batch of `inListFilter` requests of 200 paths (1,000 paths at
  most), added up per day. Both kept a day (`SETTLED`).
- Counter: `Store::spans()` over the same hours for every post, and
  `Store::hoursOf( ids, first, last )` — the posts' views together, hour by
  hour (null on a failed query). Day bounds are the property's midnights
  (`Gap::dayBounds()`, so a DST day is 23 or 25 hours); an hour belongs to the
  day it starts in (`Gap::byDay()`).
- `Gap::tally()` — totals, bands at `BANDS` (20, 100, 200; the last cut short),
  and per-day rows, each with the counter ÷ Google share (null without Google
  views). `Gap::render()` — the lead sentence; "GA4 saw about N of every 100"
  above 100%; what blocking Google's tag alone predicts for the same days
  (1 ÷ (1 − blocked share), with 100+ views checked) and, more than 5 points
  over it, the other reasons; under `Health::WARN` the counter is likely losing
  views; "Rough" under `Health::FEW` counted requests. Tables lead with the
  share so a phone shows it. Google's notes plus a fixed caveat follow.
- The finished HTML is kept an hour in a transient keyed by version and days,
  unless either Google read failed. Sampling on: no comparison (as Counter
  health).
- Admin only: `FrontScripts::VERSION` unchanged.

## 0.11.4 (2026-11-25)

Google tag gateway: Google's tag served through a path on the site's own
domain, so blockers that match googletagmanager.com let it through.

- Setting `general.tag_path` (Settings → General → Google tag gateway), blank
  by default. `Gtag::path()` normalises "metrics", "/metrics/" or a full URL to
  "/metrics": one segment of `[A-Za-z0-9_-]`, 1–100 characters, not all digits
  (dated archives), not a reserved WordPress root (wp-admin, wp-json, feed,
  tag, category, author, page, search…). On save, a path a page or a public
  post type's or taxonomy's rewrite base already uses is refused too; a
  refused path keeps the stored one with a settings error.
- `Gtag::base()`: the path, or `https://www.googletagmanager.com`. gtag loads
  `{base}/gtag/js?id=…`, Tag Manager `{base}/gtm.js?id=…` (Google's
  instruction: replace the googletagmanager.com origin with the gateway URL).
  The GTM `<noscript>` iframe stays on googletagmanager.com.
- Through a gateway the tag is added by script (`Gtag::loaderJs()`, after the
  config so nothing is lost): on `error`, or on `load` without
  `google_tag_manager`/`google_tag_data` (a page answering on the path, or a
  redirect to a guessed post), the element gives up its id and the same file
  loads once from googletagmanager.com, without handlers. Without a gateway
  the printed tag is as before. Consent "until granted" wraps the same loader.
- The Tag Manager container's script now carries `precision-analytics-gtm-js`.
  The ad-block check finds Google's tag by id (gtag, then GTM), then by a
  googletagmanager.com src, so it measures through a gateway path, and through
  a CDN that rewrites the src (Cloudflare's automatic setup) without the
  setting. `AdBlock::VERSION` unchanged: without a gateway the check is
  identical, and with one the page HTML changes anyway.
- Settings "Test" fetches `/{path}/gtag/js?id=…` (or gtm.js) from the admin's
  browser with `redirect: manual`, and passes only a 2xx whose body mentions
  `google_tag_manager`/`google_tag_data`.
- Effect on figures: GA4 counts readers whose blockers stopped Google's host,
  so its pageviews rise from the day the path is saved, unevenly across posts,
  for every consumer of the property. The settings callout and FAQ say to start
  it at the beginning of a reporting or payment period.
- `FrontScripts::VERSION` 3 (the loader and the check changed): purge the page
  cache after updating.

## 0.11.5 (2026-11-25)

"What GA4 counts" on Reports → Ad blocking: GA4 counts a view when Google's
tag loads, whether or not the ads were blocked. A site that bases pay or a
revenue share on GA4's pageviews, but should count only views with ads not
blocked, needs to know how far apart the two are.

- `AdBlockReport::summarize()` tallies two more counts from the stored flags
  (no new data; every row since the Google's-tag check began has them):
  `ga_ads_only` (GA_CHECKED, ads blocked — bait hidden or either ad request
  refused, Brave alone not — and not GA_BLOCKED) and `ga_tag_only`
  (GA_BLOCKED, ads not blocked). With `ga_checked` and `ga_blocked` they give
  the 2 × 2; `adsOpen()` is the views with ads not blocked.
- `AdBlockReport::gaCounts()`, after "GA4 against the site's own count" and
  before "By device": the share of the views GA4 can count (tag loads) that
  had ads blocked, the share of the views with ads not blocked whose tag was
  blocked (each with its Wilson range), the views GA4 can count per 100 with
  ads not blocked, and the 2 × 2 as shares of the views on pages with Google's
  tag (counts on hover). "—" with nothing to divide; the "too few" note under
  30 such views; a one-line message when no page had Google's tag.
- Caveat in the section: "can count" is an upper bound (readers who leave
  before the tag sends, collect-only blockers); "ads blocked" is this report's
  measure, and a vendor's may be lower; no split by post or author, as the
  rows carry no post.
- CSV: four columns appended (`ads_blocked_google_tag_loaded`,
  `google_tag_blocked_ads_not`, and their percentages of the views the tag
  loaded for and of the views with ads not blocked).
- The gateway's settings note and FAQ: leave it off where only views with ads
  not blocked should count, as most of the readers it adds block ads.
- admin.css: `.pa-grid` columns are `minmax(min(320px, 100%), 1fr)` (and
  `--two` likewise), so the figures never overflow a 320 px screen at a large
  root font size; the 2 × 2 table's headings wrap and, under 600 px, its cells
  take 0.75rem with less padding. Checked at 320 px with 16/20 px roots (fits)
  and 24 px (the table scrolls 16 px in its own box; the page doesn't).
- Admin only: `FrontScripts::VERSION` and `AdBlock::VERSION` unchanged, so no
  cache purge.

## 0.11.6 (2026-11-25)

Brave's stand-in for Google's tag. A fresh default Brave (1.100, Chromium 158;
`tests/e2e/adblock/fresh-brave-ga4.mjs`, a local page with a made-up
measurement ID) answers `gtag/js` with a 3,695-byte stand-in (the real file is
about 447 KB): the script's `load` fires and the check's HEAD, no-cors refetch
is answered, but `google_tag_manager` is never defined and no `/g/collect`
request is made. Fresh Chrome: the real file and one `page_view` hit, answered
204. So with Shields up, Brave views never reach GA4, yet the check filed them
under "Google's tag loads".

- `AdBlockReport::summarize()`: a view with BRAVE, ads blocked (bait hidden or
  either ad request refused) and GA_CHECKED but not GA_BLOCKED is a stand-in:
  it counts in `ga_blocked`, so not in `ga_ads_only`, and in a new
  `ga_stand_in`. Blocking ads is how Shields up shows; a Brave view with ads
  not blocked (Shields down for the site) keeps the real tag. GA_BLOCKED Brave
  views (Aggressive mode, more lists) count once, not as stand-ins.
- Every reader of the tally follows: the top "block Google's tag" figure, the
  device and browser tables, the daily charts, "What GA4 counts", `Gap` and
  `Health::expected()` (1 / (1 − share)), and the CSV. Stored rows are
  re-read, so past days are corrected too, except views checked before 0.10.4:
  without the second ad request most Brave readers there count as not blocking
  ads, and so as loading the tag.
- `AdBlockReport::standInNote()` under the top figures (when there are any):
  the stand-ins' share of "block Google's tag" and their count. The Brave
  table's note, the caveat on Brave, "What GA4 counts" and `gaShortfall()`
  say the same; `gaShortfall()` adds the gateway caution from 0.11.5's
  settings note.
- CSV: `google_tag_blocked_brave_stand_in` appended.
- Not done: a page-side check that the tag actually ran (it would also catch
  other blockers that swap in a stand-in), as it changes the page script.
- Admin only: `FrontScripts::VERSION` and `AdBlock::VERSION` unchanged, so no
  cache purge.

## 0.11.9 (2026-12-23)

Looks only, admin screens only: the brand kit of 2026-12-23, "The ginkgo leaf
with a trend chart" (`~/precisionanalytics-site/brand/Precision-Analytics-Brand-Kit/`),
in place of the "Orchard Signal" look of 0.10.5.
- `src/Brand.php`: the whole logo as the h1 (`assets/admin/logo.svg`, 296 × 40,
  a copy of the site's `brand/compact/logo.svg`) with the screen's name after
  it; the kit's 20 px drawing as the menu icon. `assets/block/edit.js`: the
  symbol in the block inserter.
- `assets/admin/admin.css`, the Day palette: ink `#193D37` (headings, buttons,
  focus, active tab), accent `#38624A` (small text, icons, meters, focus
  rings), `#122F2A` (hovers), Paper `#F9F6ED` (tints). The kit's gold
  `#B8821D` stays in the logo. Warning and error colours are WordPress's.
- Unchanged: the line charts' four series colours (0.11.2, below) are data,
  not brand; everything readers see (`assets/front/reader.css`, the badge, the
  boxes, `[pa_views]`) and the printed tag (`tests/fixtures/printed-tag/`).
- A version change still runs `Plugin::boot()`'s update step once on each site
  (sync rescheduled, synced report cache refilled by the next cron run).

## 0.11.8 (2026-12-09)

AI readers. A Reports tab (`ai`, after Traffic sources) for visits that began
with a click in an AI service's answer: how many, their share of all
sessions, day by day, by service, and the posts they land on. GA4 only, read
through Explorer's cache like Traffic sources; nothing on the front end.

- `AiSources` (pure): `filter()` is an orGroup of
  `sessionDefaultChannelGroup` EXACT "AI Assistant" (GA4's channel since May
  2026) and `sessionSource` PARTIAL_REGEXP `SOURCE_PATTERN`, case ignored. The
  source half catches AI services GA4 files under Referral
  (cr.m365copilotapp.svc.cloud.microsoft, edgeservices.bing.com, l.meta.ai) or
  with no medium ("gemini / (not set)", "perplexity / (not set)"). Anchors keep
  lookalikes out: `^gemini$` and `gemini\.google`, not gemini.com.
  `service()` groups sources (ChatGPT, Copilot, Gemini, Perplexity, Claude,
  Meta AI, Grok, DeepSeek, Mistral, Duck.ai); anything else in GA4's channel
  keeps its own name. `summarize()` fills every day of the range (0 when
  none), with each day's all-session count and per-service split; services
  sorted by sessions, share of AI sessions, their GA4 sources listed;
  `percent()` reads "<0.01%" for a tiny share.
- `Explorer::aiReaders( $range )`: `AI_RANGES` 7d / 30d (default) / 90d
  (`dateRange( '90d' )` = 89daysAgo..today). One batch of four reports: date ×
  sessionSource (AI filter), sessionSource with sessions, activeUsers, views
  and TOTAL (AI filter), date with TOTAL (no AI filter: the share's
  denominator), landingPage (AI filter, top 60). Cached as `ai:<range>` with
  `ttl()`, keyed and host-filtered like the rest. Today is the property's date
  (the response's time zone).
- `Explorer::landingPosts()`: landing paths as posts (merged by post, busiest
  first), without the front page, the posts page and non-content paths.
- `Support\LineChart`: the one-line `.pa-trend` chart moved out of
  `Clicks\ReportPage` (`scale()` was `countScale()`), with the title, tooltips,
  note and table columns passed in. The clicks chart's output is unchanged.
- The tab: a headline (sessions · share · users · views), a line on what is
  counted, the chart (tooltip: sessions, share of the day's sessions, top five
  services and "Others"; table: AI sessions, all sessions, share), then "By
  service" (bar = share of AI sessions) beside "Posts they land on" (15).
- Not counted, by design: AI crawlers (no JavaScript; see the CDN), AI apps
  that pass no referrer (Direct), clicks from Google's AI Overviews / AI Mode
  (google / organic: indistinguishable), readers blocking Google's tag. The
  tab says so.
- Comparison: the date × source and all-sessions-by-date reports reach back
  `2N − 2` days (`(2N−2)daysAgo..today`); the totals and landing pages stay
  on the range. `summarize()` compares the range's whole days
  (today−(N−1)..today−1) with as many days before them
  (today−(2N−2)..today−N), today left out of both, for the headline and per
  service (`before` / `now`); `change()` reads "+38%", "−5%", "0%", or "new"
  from none.
- Per service: `?service=<name>` (only a name in the range's list) runs
  `aiReaders( $range, $only, $name )`, the same four reports narrowed by
  `sessionSource` inListFilter (case-sensitive) to every source the service
  had in either period (`every`), so its comparison matches its row's.
  Cached under its own key. Posts list 50 there (15 on the overview); range
  links keep the service.
- Coverage line under the posts: the listed posts' sessions and share of all
  landing sessions (landingPage TOTAL), then other posts, the front page
  (and posts page), pages that aren't posts, and sessions past the top 100
  landing pages. `landingPosts()` returns `posts`, `shown`, `more`, `front`,
  `other`.
- Settings → Reporting: `reporting.ai_also` / `reporting.ai_never`
  (type `sources`: `AiSources::clean()`: trimmed, lower case, printable
  ASCII, no repeats, ≤ 50 lines of ≤ 100 characters). Each list becomes
  `(^|\.)(a|b)$` with every punctuation character backslash-escaped, so a line
  is a literal source or a subdomain of one, never a pattern (RE2 and PCRE
  read it alike; `counts()` is PHP's reading, for tests). Also = a third
  branch of the orGroup; never = an andGroup with a notExpression, which
  beats GA4's channel too. The lists' hash is part of the cache name, so a
  change shows at once.
- Views columns hide under 600 px (`pa-hide-sm`); the headline keeps the
  total.
- Admin only: `FrontScripts::VERSION` unchanged, so no cache purge.

Report cache key. `Explorer::scope()` used `PRECISION_ANALYTICS_VERSION`, so
every upload emptied every report copy. It now uses `Explorer::CACHE_VERSION`
(1). Bump it only when a cached fetch's result changes shape, in the same
release as that change. The 0.11.8 upload still starts afresh once (the key's
format changed); later uploads keep the copies.

Frozen tag. `tests/PrintedTagTest.php` renders `Tracking::output()`,
`bodyNoscript()` and the `Events` footer script for a single post under eight
settings profiles and compares them with `tests/fixtures/printed-tag/*.txt`.
The fixtures for main-site, defaults, debug, consent-eea and events are
byte-identical to 0.10.4's output; consent-until-granted, gtm and
gtm-until-granted differ from 0.10.4 only by the 0.11.4 loader text, with the
same single googletagmanager.com load. A second test scans every
reader-facing PHP class and `assets/front/*.js` outside `src/Tracking` for
gtag(, dataLayer, Google Analytics hosts and collect paths, and allows
googletagmanager.com only in the ad-block check's HEAD probe (credentials
omitted). A deliberate change to the tag means regenerating with
`PA_WRITE_TAG_FIXTURES=1 vendor/bin/phpunit --filter PrintedTagTest`,
reading the diff, and a changelog line that says what readers' browsers now
load.

Review of 0.11.0–0.11.8 (2026-12-09, four lenses, two checkers a finding).
With the gateway path blank (or any invalid, reserved or pre-0.11.4 value),
the printed Google tag is byte-identical to 0.10.4's in every transport and
consent mode but "load after consent", whose loader text changed with the
same single googletagmanager.com load; the counter and ad-block scripts make
the same requests and never call gtag() or touch the dataLayer. One finding,
confirmed, older than this range and left as it is: `remember()` takes its
one-refresh lock only when there is a copy to show, so with none (the first
open of a range, after an upload, or after the property's midnight for "day"
ranges) editors who open the same tab within one fetch each ask Google. That
has been the design since 0.10.4 (no copy, nothing to show the others); it
costs a few duplicate admin requests, never a GA4 hit.

## 0.11.7 (2026-12-02)

Clicks per day. Reports → Outgoing clicks gets a line chart of the range's
daily clicks, between the totals line and the lists (both views), so a change
in outbound clicks can be dated.

- `Store::daily( $from, $to )`: Y-m-d => clicks, ctr_clicks, views, samples,
  from two GROUP BY day queries (clicks LEFT JOIN views on day + post for
  ctr_clicks, as in the headline click-through rate; views and samples from
  pa_views). `Store::firstDay()`: the earliest day in either table.
- `ReportPage::dailyChartFor()`: from max(range start, first day) to
  min(range end, today); nothing for one day or none. `days()` fills every day
  in between (no row = 0 clicks, not a gap: tracking was on).
- `ReportPage::dailyChart()`: the `.pa-trend` markup of the ad-blocking chart
  with one line (`.pa-trend--one`: no legend, end label or leader; a visible
  `figcaption` names it). `countScale()`: a whole 1, 2, 2.5 or 5 × 10^k step,
  at most five steps to a top at or above the highest day (2.5 only from 25).
  When the last day is today, its stretch is a separate dashed path
  (`.pa-trend__sofar`), and the tooltip and table say "(so far)". A hover
  column a day: clicks, then ≈views and click-through rate once views were
  counted. The note says when the chart starts later than the range. The
  table: day, clicks, views, click-through rate, oldest first.
- One axis: views and CTR are in the tooltip and table, not plotted.
- `AdBlockReport::shortDay()` is public, for the axis dates.
- Only authored links count (see `Links`), so clicks on links a plugin adds
  after the post's content (inserts, widgets) are not in the chart.
- Admin only: `FrontScripts::VERSION` unchanged, so no cache purge.
