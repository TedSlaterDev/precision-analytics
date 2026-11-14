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
  fallback first (`visibilitychange` → hidden, `pagehide`: send at once,
  without `ab`), sets a `WAIT_MS` (2.5 s) deadline, then runs each check in its
  own `try`, and sends the counter's body exactly once, with `ab` when the
  checks finished or the deadline passed. Flags (`ab`, 0–127):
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
    `script[src*="googletagmanager.com/"]`; a no-cors fetch of it answered (8)
    or was refused (8|16). Tracker blocking (EasyPrivacy and friends), not ad
    blocking.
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
  (`AdBlock::isValid()`: an int 0–63, `GA_BLOCKED` only with `GA_CHECKED`);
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
  REQUEST, with its likely range (95% Wilson score interval, shown as "likely
  low–high%" — the Wald ± 1.96·√(p(1−p)/n) said "± 0" at 0% and ran wild at
  small n; 0.10.2), a "too few views" note under 30 samples, and each table's
  Block ads range on hover; per signal; Brave; Google's
  tag blocked as a share of views where it was checked; by device; with and
  without the cookie; Brave and other browsers (0.10.4); which check caught
  them — both, bait only, request (either) only, neither — overall, by device
  and Brave/other (0.10.4); a bar a day per signal and for the samples; caveats
  (readers who allow ads count as not blocking; Firefox strict/private and Edge
  strict and DNS blockers show as a refused request; Brave may leave the bait;
  early leavers are counted but not checked; purge the page cache). A warning
  shows when ≥ 90% of ≥ 50 views had the request refused (a CSP is the likely
  cause). Shares are ratios of samples, so the counter's weight cancels.
- **Expected agreement** — an ad-recovery vendor's own "blocked" figure for
  the same site and period should land close to "Block ads"; its "has a
  blocker installed" figure runs higher (it counts readers who allow ads on
  the site).
