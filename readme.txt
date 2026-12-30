=== Precision Analytics ===
Contributors: orchardgrovemedia
Tags: google analytics, ga4, analytics, custom dimensions, consent mode
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 0.11.9
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Precise Google Analytics 4 — custom dimensions, traffic sampling, Consent Mode v2, and a cached reporting layer you can reuse anywhere on the site.

== Description ==

Precision Analytics gives you the high-leverage parts of a heavyweight analytics
plugin — rich custom dimensions, sampling, consent — without the bloat, the
account broker, or the upsell nags. You bring your own Google credentials; your
data never passes through anyone else's servers.

**What it does**

* **GA4 tracking** via `gtag.js`, or push everything to the **dataLayer** for
  Google Tag Manager instead.
* **Custom dimensions** — send the author, post type, category, post ID, page
  type, logged-in status, user role, and published year as GA4 event parameters,
  with a built-in helper that lists the exact names to register in GA4 — and,
  with reporting connected, checks them with Google Analytics for you.
* **Exclusions** — never track administrators (the default), other roles,
  logged-in users, or specific user IDs.
* **Sampling** — track only a percentage of visitors (a global
  send-rate), with per-segment overrides (e.g. always track
  `post_type:product`). The decision is made per visitor and day when the
  page is built — so behind a full-page cache it applies to each cached copy,
  not each visitor. Leave it off unless you need to cut GA4 volume.
* **View counts** — `[pa_views]` / `pa_views()` print a post's all-time views
  ("624 views", or "2.5k" on a card), from the site view counter — starting
  from WP Popular Posts' counts if you move from it — and keep them current on
  cached pages.
* **Scroll depth** (Advanced, optional) — `scroll_depth` events at 25, 50, 75
  and 100% of a page with a `percentage` parameter, as MonsterInsights sent
  them, so you can see where readers stop (GA4's own scroll event marks only
  90%).
* **Consent Mode v2** (Advanced) — for EEA/UK visitors: emit Google's consent
  defaults (denied in the EEA by default) and expose a one-call JS hook so any
  consent banner can grant. Optionally, load Google's tag only once the
  visitor accepts, so nothing reaches Google before that. Off by default; US
  sites leave it off.
* **A reusable reporting layer** — a background sync pulls GA4 Data API reports
  on a schedule and caches them, so the `[pa_popular_posts]` shortcode/block and
  the `pa_popular_posts()` template tag can show things like "most popular post
  in the last 12 hours" with zero per-visitor API calls. It refreshes only what
  something has read in the last week.
* **Reports in wp-admin** for editors and administrators: **Live** (the last
  30 minutes, refreshing every minute — also on the dashboard), **Top posts**
  (posts only; the last 6 hours, today, yesterday, 7 or 30 days — views, users and
  engagement, run up to now with Google's live report, or from this site's own
  counter), **Traffic sources** (channels, referrers, devices, countries,
  over the same ranges), **AI readers** (visits sent by ChatGPT, Copilot,
  Gemini, Perplexity and other AI services), **Outgoing clicks** and **Ad blocking**. Authors get their own numbers: a "Your posts"
  dashboard widget (month to date, or the last 24 hours, 7 or 30 days: the period's new posts
  first, then older posts still being read) and a "Views" column on the Posts
  screen (views since each post was published). Both are kept current with
  Google's live report and, if on, the site view counter.
* **Reader features** — show readers what's popular right now, from the site
  view counter (minutes old, never waiting on Google): a TRENDING badge,
  Trending Now boxes (after the article, in the sidebar, on the 404 page, or
  anywhere by shortcode or template tag), "1,200+ reading now", the author's
  most read this week, trending matches first in search, and
  `pa_popular_post_ids()` for a newsletter's most read list. Off by default;
  each feature has its own switch.
* **Site view counter** — this site's own sampled count of post views, like
  WordPress Popular Posts' (1 in 100 views by default sends one tiny request,
  counted as 100), kept in your database by the hour for 35 days. Off by
  default.
* **Ad-blocking measurement** — what share of your readers block ads (and
  Google's tag, so GA4 never sees them), measured on your own site from the
  site view counter's sampled views: overall, by device, by signal, day by
  day, and for readers with a cookie you name (members, say). Off by default.
* **Outgoing clicks** — count clicks on the outbound links inside selected posts
  (for example, affiliate links in sponsored posts), chosen by author, category
  or tag. Only links written into the post count — never share buttons,
  widgets or ads — plus sampled page views for click-through rate. The counts
  live in your own database, with a chart of clicks per day, a per-post and
  per-destination report and CSV export.

**Privacy & ownership**

No telemetry, no external account service. Reporting authenticates directly to
Google — either **Sign in with Google (OAuth)** using your own Google Cloud OAuth
client, or a service-account key. Credentials can be kept out of the database
entirely via the `PA_GA4_SERVICE_ACCOUNT_JSON`, `PA_GA4_OAUTH_CLIENT_ID`, and
`PA_GA4_OAUTH_CLIENT_SECRET` constants.

== Installation ==

1. Upload the `precision-analytics` folder to `/wp-content/plugins/`.
2. Activate the plugin through the **Plugins** screen.
3. Visit **Precision Analytics → Settings** in the admin menu (the menu itself
   opens Reports), enter your GA4 Measurement ID, and (optionally) configure
   attributes, sampling, consent, and reporting.

To update, use Plugins → Add New → Upload Plugin and choose "Replace current
with uploaded". By hand (SFTP), replace the whole folder rather than copying
the new files over the old ones (that leaves old and new files mixed while it
runs): upload the new version outside the plugins folder (say
`wp-content/precision-analytics-new`), move the old `plugins/precision-analytics`
out to `wp-content/precision-analytics-old`, move the new one into its place,
then delete the old copy over SFTP. Don't leave a second copy in the plugins
folder, and never remove one with Delete on the Plugins screen — that runs its
uninstall.

== Frequently Asked Questions ==

= Do I need a Google Cloud project? =

Only for the optional **reporting** layer (reading data back into WordPress).
Plain tracking just needs your GA4 Measurement ID. For reporting, the
recommended method is a **service account** in your own Google Cloud project —
nothing is brokered through us. The Reporting tab walks you through it in four
steps with direct links: create the service account (one time — the same key
works on all your sites), add its JSON key file, give its email Viewer access
in GA4 (with a Copy button), and click "Find my properties", which picks the
property that receives your site's Measurement ID. **Sign in with Google
(OAuth)** is also available.

= Where is the service-account key stored? =

In your site's database, encrypted with your site's own security keys (the
salts in wp-config.php), and it is never shown again after you save it. If
those security keys change, the Reporting tab asks for the key file again. To
keep the key out of the database entirely, define `PA_GA4_SERVICE_ACCOUNT_JSON`
in wp-config.php instead.

= Is the "12 hours" data real-time? =

It's near-real-time. The GA4 Data API has some processing latency and today's
numbers aren't finalized for a day or two, so very recent minutes can lag. The
**Live** tab under Reports (and the dashboard widget) uses GA4's Realtime API
instead: the last 30 minutes, by page title (the Realtime API has no page
paths). The homepage and Google's "(other)" bucket are left out of the pages
list; they still count towards active users. Each title links to its post
when it matches one: a post from the last two weeks whose title the page
title starts with, or the page GA4 recorded under that exact title in the
last 6 hours.

= Who can see Reports? =

Editors and administrators see everything under Precision Analytics → Reports
(filter: `precision_analytics/reports_capability`). The Outgoing clicks tab
also needs `precision_analytics/clicks_capability`, which can only narrow it.
Settings stay administrator-only. Everyone sees their own published posts'
numbers: the "Your posts" dashboard widget and the "Views" column on
Posts → All Posts (filters: `precision_analytics/can_see_post_views`,
`precision_analytics/views_column_post_types`); users with the Reports
capability see every post's.

"Your posts" finds the author's pages by the Author attribute GA4 receives, so
register that parameter as a custom dimension in GA4 (the Attributes tab gives
the exact name, and checks it with GA4); until it is registered, it counts the author's 50 newest
posts instead. Either way the total adds up only pages that are the author's
own published posts — a display name isn't unique and can be changed.

The widget opens on month to date (from the 1st, on the GA4 property's clock)
and switches to the last 24 hours, 7 days or 30 days (each browser remembers
the choice). Posts published in that period come first, with
the same figures as the Views column; then the author's older posts most read
in the period. Views Google hasn't processed yet (its figures run a few hours
behind) are added from its live report and, if on, the site view counter, and
the widget says how many.

= How do I show a guest author's byline? =

Reports and the Outgoing clicks report show the WordPress author's display
name. If your theme takes guest bylines from a custom field, return it from
the `precision_analytics/post_author_name` filter, for example:

`add_filter( 'precision_analytics/post_author_name', fn( $name, $post ) => get_post_meta( $post->ID, 'author', true ) ?: $name, 10, 2 );`

(GA4 still receives the WordPress author, which is how "Your posts" finds
each author's pages.)

= What does the "Views" column count? =

Every view of the post since it was published. Google's report figures run a
few hours behind real time, so the plugin also counts views from Google's live
report (checked every few minutes) for the hours Google hasn't processed yet
and adds them — the tooltip says how many. Once Google has processed those
hours, its own figures take over. A brand-new post with no views counted yet
shows "New".

With the site view counter on (Settings → Reporting), any time the live report
wasn't checked — cron running late, Google's live report unavailable — is
filled from the counter instead, and if Google can't answer at all a post shows
the counter's own total, dimmed, with a tooltip saying so.

= What is the site view counter? =

This site's own count of post views, counted independently of Google — the
same idea as WordPress Popular Posts' view counting with sampling. Its counts
show in the Views column on the Posts screen, which needs reporting connected. With it on, 1 in 100
views of a published post (the rate is set beside the switch, under Settings →
Reporting) sends one tiny request to this site, which adds 100 to that post's
count for the hour. Its rate is separate from GA4 sampling (Settings →
General) and the Outgoing clicks view rate (Settings → Clicks): you can leave
GA4 unsampled and count 1 in 77 here. (With GA4 sampling on, Google's figures
cover only the visitors it keeps, so the counter doesn't top them up; it still
stands in when Google can't answer.) Visitors GA4 doesn't track (General → Who
isn't tracked) aren't counted, nor are known bots, and one network can send
at most 10 counted views for any one post an hour. The counts are kept by the
hour for 35 days in a `pa_pageviews` table.
Each counted view is one request to WordPress: at 1 in 100, a site with a
million views a day gets about 10,000 a day. Purge the page cache after turning
it on so cached pages carry the counter.

= How much of my audience blocks ads? =

Turn on Settings → Reporting → Site view counter → Measure ad blocking, purge
the page cache, and see Reports → Ad blocking (it needs no Google connection).
On the views the counter samples, the reader's browser runs a few checks
before the counter's request goes: whether a bait element carrying common ad
class names is hidden, whether either of two requests to Google's ad servers
is refused, whether the browser is Brave, and whether Google's tag loaded.
"Block ads" means the bait was hidden or an ad request refused (Brave's
standard Shields refuse only the second). Readers who allow ads on
your site (an exception, or a blocker paused here) count as not blocking;
Firefox's strict tracking protection, private windows and DNS-level blockers
count as blocking, from the refused request. The counter's request waits up to
2.5 seconds for the checks; a reader who leaves before the bait is read is
still counted, just without them, and the report says what share of sampled
views was checked. Nothing about the reader is stored: only, per day and device
(desktop, phone, tablet), how many sampled views showed each combination of
signals, kept for 400 days. Each share comes with its likely range, which
narrows as more views are checked: on a small site, count every view (1 in 1)
and read the 30- or 90-day range. To compare members with everyone else, name a
cookie they have (one scripts can read) under "Compare readers with this
cookie"; a cookie another script sets during the view counts if it is there
when the view is sent. The report also shows which check caught readers (both,
the bait alone, the request alone) and Brave apart from other browsers, for
the last 7, 30 or 90 days or any dates you pick, and downloads the days as
CSV. To compare with an ad-recovery vendor's figure, use "hide the bait" for
the same dates. Developers can change the ad requests checked with the
`precision_analytics/adblock_probe_url` and
`precision_analytics/adblock_probe2_url` filters, and the bait's class names
with `precision_analytics/adblock_bait_classes` (the report warns when the
bait seems to have stopped working). A chart at the top shows the shares day
by day; hover a day for its figures, or open "Every day's figures" for a table.

= Does "block Google's tag" mean GA4 undercounts my page views? =

Yes. For those views Google's tag never loads, so GA4 never counts them, and
GA4 doesn't estimate them back. If 18% block it, GA4 sees about 82 of every 100
post views: the real number is about GA4's figure × 1.22 (1 ÷ 0.82). Reports →
Ad blocking works this through for your own figure. Treat it as the least GA4
misses: a blocker that lets the tag load but stops what it sends also keeps
views from GA4, without showing in this share. The share is measured on post
pages, from the views the site view counter samples. For a direct comparison,
see Settings → Reporting → Site view counter → Counter health: it sets the
counter's count of yesterday's top posts against GA4's. Reports → Ad blocking →
"GA4 against the site's own count" does the same over the days you choose.

= Can GA4 count readers who block Google's tag? =

Many of them, with a Google tag gateway: Google's tag then loads, and sends
what it counts, through a path on your own domain (such as /metrics) instead
of googletagmanager.com, so blockers that stop Google's own address let it
through. Set the gateway up first in Google's tag settings with your CDN
(Cloudflare's is free), then enter the same path under Settings → General →
Google tag gateway, press Test, and save. If the path ever stops answering
with Google's tag, pages load it from googletagmanager.com instead, so GA4
never stops counting. GA4's figures rise from the day it's on, and more on
some posts than others, for every report and plugin reading the property:
start it at the beginning of a reporting or payment period. Reports → Ad
blocking's "block Google's tag" share falls as it works; stricter blockers
still stop some of it. If anything reading the property should count only
views with ads not blocked (pay per view, a share of ad revenue), leave the
gateway off: most of the readers it adds block ads.

= Does GA4 count views whose ads were blocked? =

Yes, whenever the reader's blocker lets Google's tag load, and many do. Some
privacy tools do the opposite: they stop the tag and leave the ads. Reports →
Ad blocking → "What GA4 counts" sets the two against each other, from the
checked views on pages with Google's tag: the share of the views GA4 can count
that had ads blocked, the share of the views with ads not blocked that GA4
can't count, and how many views GA4 can count for every 100 with ads not
blocked. Look at it before basing pay or a share of ad revenue on GA4's
pageviews. It comes from the checks, so it shows the most GA4 counts (GA4
also misses views the checks can't see), and the checks don't record the
post, so there is no split by post or author. Brave with Shields up answers
Google's tag with a stand-in that loads but never sends the view, so the report
counts Brave readers who block ads as blocking Google's tag.

= What are the reader features? =

Settings → Reader features shows readers what's popular right now. It needs the
site view counter (Settings → Reporting), because that's where the counts come
from: this site's own counts, minutes old.

* **What counts as trending** — the stories with the most views in the last 3
  hours (or 1, 6 or 24), published within 7 days, not by an excluded author or
  in an excluded category; the top 5, as long as each has at least 25% of the
  top story's views. One definition for everything below.
* **TRENDING badge** — above a trending story's headline and on trending
  search results (GeneratePress), and on cards wherever a theme template calls
  `pa_trending_badge()` (wrap template calls in `function_exists()`). Recent
  articles keep a slim row above the headline for it, and the page shows or
  hides the badge from the site-wide list, so on cached pages it is current
  within a minute and nothing moves when it appears.
* **Trending Now** — four stories with images after the article text, a
  "Trending Now (Precision Analytics)" widget for the sidebar (which then shows
  the next stories, and hides on small screens), six on the 404 page
  (GeneratePress), or anywhere with a `[pa_trending]` shortcode or
  `pa_trending_box()`. Settings → Shortcode builder makes the shortcode: up to 25
  of the most read over the last hour to 30 days, or of all time, published
  within a time you choose, from the top or further down (`offset="1"` starts at
  the second story), as a list, cards or a strip, with or without images,
  position numbers, authors ("by Jane Doe"), publication dates (in your site's
  date format) and view counts (before the
  headline, "159.3K VIEWS: …", or below it) — or plain: the
  top story as one line of text ("Trending: headline"), in your theme's own
  styles — optionally tagging each link with a utm_source that ends in the
  story's position (`utm_source="website_link_trending"` gives
  `?utm_source=website_link_trending1`), and previews it with your own stories. Boxes on cached pages refresh themselves in place from
  one site-wide JSON (`/wp-json/precision-analytics/v1/now`), which the server
  builds about once a minute; it serves the lists your pages show (and the view
  counts of the stories in them, when a box shows counts).
* **Reading now** — "1,200+ reading now" beside the badge, from Google's live
  report: readers in the last 5 minutes, always rounded down, shown once per
  page view, only from a minimum (100 by default), hidden when over 3 minutes
  old, and off while GA4 sampling is on. Needs reporting connected.
* **More from the author** — their 3 most read stories this week after the
  article (their latest when fewer were read; not for guest or syndicated
  bylines), or anywhere with `[pa_author_most_read]`.
* **Placement** — the end-of-article Trending Now box and More from the author
  can each be moved to any element by CSS selector (`.author-box`, `#comments`
  …): before it, inside it at its start or end, or after it. The page's script
  moves them as soon as that part of the page has loaded; where nothing matches
  (or without JavaScript) they stay after the article text.
* **Search** — on page 1 of results, up to 3 trending stories whose headline
  contains every search word move to the top; nothing else changes.
* **Newsletter** — `pa_popular_post_ids( [ 'window' => '3h', 'count' => 25,
  'exclude_authors' => [ 90 ] ] )` returns the most read post IDs from the
  counter (needs only the counter). Keep a fallback in the template for when
  it returns nothing.

Trending, the boxes and the newsletter list credit each network (an address
block) at most one sampled view per story per hour, so a few networks sending
many counter requests can't make a story "trending"; the Views column still
counts every view.

= I don't see the "Views" column on the Posts screen. =

Check Screen Options at the top of the Posts screen. If the site uses Admin
Columns (Pro), that plugin decides which columns the Posts screen shows: open
Settings → Admin Columns → Posts, click "Add Column", choose "Views" and save.
(If you added it before version 0.8.6 it may still be labelled "Views (7d)"
there — edit the label.) The column needs reporting to be connected.

= What does "Last 6 hours" mean? =

On Top posts, this hour so far and the five before it. Google's processed figures run behind —
on a busy property, by several hours — so the hours it has processed come from
those figures, and the rest from Google's live report, which the plugin checks
every five minutes (views only: users and engagement cover the processed hours).
Today, the last 7 and 30 days are topped up the same way; figures that include
live views are marked +. Top posts can also show this site's own counter instead
(Source: This site's counter): minutes old, views only, and it counts readers
Google doesn't see, such as those blocking its tag. Either way it lists posts
only, not pages or archives (filter: `precision_analytics/top_posts_post_types`).

Traffic sources opens on the six most recent hours Google has processed (its
live report has no sources to top them up with); the report names the hours on
the site's clock and warns when Google has fallen well behind.

= What does AI readers count, and what doesn't it? =

People who clicked through to the site from an answer in an AI service, as
Google Analytics records them: its "AI Assistant" channel, plus sessions whose
source is a known AI service that Google files under Referral or gives no
medium (Microsoft 365 Copilot, Edge's Copilot, Meta AI, "gemini / (not set)").
It doesn't count AI crawlers fetching pages (they run no JavaScript, so Google
never sees them; your CDN or server logs do), visits from AI apps that pass on
no link (Google counts those as Direct), or readers who block Google's tag.
Clicks from Google's own AI answers (AI Overviews, AI Mode) arrive from
google.com and count as Organic Search, so they aren't here either. You can
add sources Google doesn't recognise, or leave out ones counted by mistake,
under Settings → Reporting. Google can take a day or two to finish a day's
figures. The comparison uses whole days only: the range's days before today
against as many days just before them.

= Why are reports limited to this site's hostname? =

A GA4 property also receives hits from other hosts — a staging copy that still
uses the live Measurement ID, or anyone sending hits. With "Only this site's
hostname" on (Settings → Reporting; the default), Top posts, Traffic sources,
AI readers, authors' numbers and the synced reports count only this site's host (filter:
`precision_analytics/report_hosts`). Live can't be filtered by host. On a
staging site that shares the live property, turn it off to see live figures.

= Will Reports use up my GA4 quota? =

They're light: each view is fetched when someone looks and kept briefly — a
minute for Live (viewers share its three Realtime requests a minute; one
request at a time refreshes it), five minutes for the last 6 hours, ten for
today, an hour for past days. If Google fails, the last copy is shown with the
reason, and when Google is struggling the plugin backs off (from a minute up
to 15 minutes) instead of piling on. The Posts screen asks only about posts it
hasn't seen in the last hour, after the page has loaded, and authors' numbers
share a site-wide limit of uncached requests a minute (filter:
`precision_analytics/author_fetch_budget`).

= Does sampling change GA4's own report sampling? =

No. This sampling controls how many visitors send data at all (to cut volume and
noise). It is unrelated to the sampling GA4 applies inside its own reports.

= Does click tracking add load to my server? =

Very little. Only posts that match your Clicks rules get the ~1 KB tracking
script; every other page is untouched. Each click sends one small background
request (it never delays the visitor) to a dedicated REST endpoint, not
admin-ajax, and is stored as a single increment of that day's total for the
link. Bots, logged-in staff, repeat clicks and runaway clients are filtered out
before anything is written.

Views (for click-through rate) are sampled: by default only 1 in 10 page views
of a tracked post sends a request. If your tracked posts get 100,000 views a
day, that is about one request every nine seconds. Set it to 1 to count every
view on low-traffic sites, or 0 to turn views off.

The duplicate-click and rate limits live in your persistent object cache
(Redis, Memcached) when you have one; without one they are kept as short-lived
rows in the options table, which is fine for most sites but heavier on busy
ones.

= I changed the Clicks settings. Why don't all pages reflect it yet? =

Pages served from a page cache keep the Clicks settings they were built with —
which posts are tracked and the view rate — until the cache refreshes them.
Purge your page cache after changing these settings for them to apply
everywhere at once.

= How accurate are the view counts? =

With sampling on, views are an estimate and the report marks them with "≈";
hover a number to see its typical margin of error. At 1 in 10, a post with
20,000 views is typically within about ±2%, and one with 2,000 views within
about ±7%. Clicks are counted, not estimated (repeat and burst clicks from
one visitor or network are capped — see below).

= Which clicks are counted? =

Clicks on http(s) links to other sites that are written into the post itself.
Links added around the post by other plugins (share buttons, related posts,
ads), links to your own site, and domains on the ignore list (social networks by
default) are never counted, and neither are clicks sent from pages on other
sites. The same visitor clicking the same link again within 30 minutes counts
once, and each network is capped however many browsers it claims to be. No IP
addresses are stored.

== Changelog ==

= 0.11.9 =
* New look: Reports and Settings have the new Precision Analytics logo, a
  ginkgo leaf with a trend chart, and its greens on the tabs, buttons, meters
  and focus rings. The leaf is also the admin menu's icon and the Popular
  Posts block's. Nothing changes on your site's pages, and no report's figures
  change: no cache purge needed.

= 0.11.8 =
* New Reports tab, **AI readers**: visits that began with a click in an answer
  from ChatGPT, Copilot, Gemini, Perplexity and other AI services, over the
  last 7, 30 or 90 days. It shows their number and share of all sessions, a
  chart of them per day (hover a day for its split by service), a table by
  service with the sources behind each, and the posts they land on. It counts
  Google Analytics' "AI Assistant" channel plus AI services it files under
  Referral. Admin only: nothing changes on the site.
* AI readers compares the range with the period before it ("+38% on the
  period before"), in the headline and for each service. Pick a service for
  its own figures, chart and posts. Under the posts, a line says how much of
  these readers' visits the list covers and where the rest began.
* Settings → Reporting → AI readers: "Also count these sources" (an AI
  service Google doesn't recognise yet) and "Never count these sources" (one
  counted by mistake, such as a campaign whose name contains "copilot"). One
  source a line, covering its subdomains, matched as plain text.
* Report copies are no longer emptied by every plugin update. After this
  update they are fetched afresh once, then kept across updates unless a
  report's figures change shape.
* Tests: the Google tag the plugin prints is now frozen in the test suite,
  byte for byte, for this release's settings combinations, and a test checks
  that no other reader-facing script talks to Google Analytics.
* The clicks-per-day chart now shares its drawing code with the new chart
  (no visible change).

= 0.11.7 =
* Reports → Outgoing clicks: a chart of clicks per day for the chosen range,
  above the lists. Hover a day for its clicks, views and click-through rate;
  today, still under way, is dashed; every day's figures are in a table
  beneath. It starts on the first day with figures when the range begins
  earlier, and doesn't show for a single day.

= 0.11.6 =
* Fixed: Reports → Ad blocking counts Brave readers who block ads as blocking
  Google's tag. With Shields up, Brave answers Google's tag with a stand-in
  that loads but never runs: the check saw the tag load, but GA4 never got the
  view. "Block Google's tag", "What GA4 counts", "GA4 against the site's own
  count" and Counter health's expected figure now include them, for the days
  already stored too; a line under the top figures says how many there are.
* New: a column in the ad-blocking CSV with those Brave views per day.
* Changed: the report's note on the Google tag gateway says to leave it off
  where only views with ads not blocked should count.
* No page scripts changed: no cache purge needed.

= 0.11.5 =
* New: "What GA4 counts" on Reports → Ad blocking. Of the checked views on
  pages with Google's tag, it shows how many GA4 can count although their ads
  were blocked, and how many had ads not blocked but Google's tag blocked, so
  GA4 can't count them: three figures and a 2 × 2 table. For sites basing pay
  or a share of ad revenue on GA4's pageviews.
* New: four more columns in the ad-blocking CSV, the same split by day.
* Changed: the Google tag gateway's note (Settings → General) and FAQ say to
  leave it off where only views with ads not blocked should count.
* Fixed: on a phone with a large text size, the big figures on Reports no
  longer run off the side of the screen.
* No page scripts changed: no cache purge needed.

= 0.11.4 =
* New: Google tag gateway (Settings → General). Enter the path your gateway
  uses (one word, such as /metrics) and Google's tag, or the Tag Manager
  container, loads through it instead of googletagmanager.com, so readers
  whose blockers stop Google's address are counted again. A Test button asks
  the path for Google's tag before you save. If the path fails, or answers
  with something that isn't Google's tag (a page, when the gateway is off),
  pages load the tag from googletagmanager.com instead. Paths WordPress
  answers on (pages, archives, wp-admin) aren't accepted. Blank, as before,
  changes nothing.
* Changed: the ad-blocking check finds Google's tag by its element, wherever
  it loads from, so "block Google's tag" keeps measuring through a gateway.
* Purge the page cache after updating: pages carry new scripts.

= 0.11.3 =
* New: "GA4 against the site's own count" on Reports → Ad blocking. For the
  days chosen, it takes Google's 200 most-viewed posts and sets GA4's views of
  them against the site view counter's, post by post: in all, by Google's rank
  (posts 1–20, 21–100, 101–200) and day by day. It also says how much of the
  gap readers blocking Google's tag explain. Google's last two days aren't
  compared (its figures can still be filling in), and only days the counter
  still keeps (35) are. It loads after the page, so the report never waits on
  Google.

= 0.11.2 =
* New: a chart at the top of Reports → Ad blocking — block ads, hide the bait,
  only refuse ad requests and block Google's tag, day by day, a line each,
  labelled at its end. Hover a day for its figures; "Every day's figures" opens
  them as a table. A day with fewer than 30 views checked is a gap, and today
  joins once it has 30.
* Change: the note on "Block Google's tag" works your figure through: at 18%,
  GA4 sees about 82 of every 100 post views, so the real number is about 1.22
  times GA4's. New FAQ: "Does 'block Google's tag' mean GA4 undercounts my
  page views?"
* Includes everything in 0.11.0 and 0.11.1, which weren't released on their
  own. After updating, purge the page cache.

= 0.11.1 =
* New: `date="yes"` for `[pa_trending]`, and a "Dates" option in Settings →
  Shortcode builder — the day each story was published, under the headline
  (after the author, when both show), in your site's date format (Settings →
  General). Boxes on cached pages fill in the dates when they refresh.
  Developers can change the format with the
  `precision_analytics/trending_date_format` filter.
* Includes everything in 0.11.0, which wasn't released on its own. After
  updating, purge the page cache.

= 0.11.0 =
* Change: the Views column and the template tags swap in the site view
  counter's count for a post only when Google has no figure for it or its
  figure is under a fifth of the counter's. Before, the counter took over
  whenever it led Google's by half again, which on a site where many readers
  block Google's tag swapped whole groups of posts onto the counter's scale.
* New: `pa_post_views_report( $post_ids, $from = null, $to = null )` — the
  figures of `pa_post_views()` (or, with dates, `pa_post_views_between()`)
  for any number of posts, with what a template needs to say how far they can
  be trusted: `views`, `total`, `missing` (posts Google couldn't answer for
  just now — not 0), `estimated` (posts whose figure is the site's own count),
  `stale`, `as_of` and a plain `message`. For an author report:
  `$r = pa_post_views_report( $ids, '2026-10-01', '2026-10-31' );` then show
  `$r['message']` while `$r['missing']` isn't empty, and `$r['total']`
  otherwise.
* New: Reports → Ad blocking counts sampled views that weren't checked — the
  reader left before the bait was read, or the page was cached before the
  checks changed — and says what share was checked. Those views are left out
  of the shares, as before; now you can see how many there were.
* New: Reports → Ad blocking takes any From and To dates (up to 400 days),
  downloads the days as CSV, and splits "Block ads" into "hide the bait" (an
  ad-blocking extension) and "only refuse ad requests" (private windows,
  strict tracking protection, DNS blockers, Brave). To compare with an
  ad-recovery vendor's figure, use "hide the bait" for the same dates.
* New: a warning on Reports → Ad blocking when the bait seems to have stopped
  working (far fewer readers whose browser refuses ad requests also hide it
  than a month before), and the `precision_analytics/adblock_bait_classes`
  filter to change its class names (an empty list turns the bait off).
* New: Settings → Reporting → Site view counter → Counter health: views
  counted in the last hour, this hour and yesterday; whether WordPress's
  five-minute job runs on time; how old the trending list is; and, for
  Google's 20 most-viewed posts yesterday, the counter's count as a share of
  Google's, with a warning under 85% (a rate limit, a security plugin or a
  page cache serving pages without the counter). `wp precision-analytics
  status` prints the same.
* New: after an update that changes the scripts printed into pages,
  administrators see a notice to purge the page cache, with the share of
  counted views still coming from older cached pages. It clears itself once a
  full hour comes from new pages only, or can be dismissed.
* After updating, purge the page cache. Until then, cached pages' ad-block
  checks count as not checked, so the shares rest on fewer views for up to a
  day.

= 0.10.6 =
* Fix: ad-block measurement dropped readers who left between 1.2 and 2.5
  seconds in, after the bait was read but before the checks finished. Those
  are mostly readers who don't block (a blocker refuses requests at once; an
  allowed request waits for the network), so the shares read slightly high.
  They now count with what was known when they left. Expect the shares to
  step down a little from this version on.
* Fix: "Block Google's tag" read high on slow connections: a page whose
  request for Google's tag hadn't answered by the time the view was sent
  wasn't counted as checked. It now counts as checked and not blocked, like
  the ad requests.
* Fix: with "Load Google's tag only after consent" on, the ad-block checks no
  longer request Google's ad servers before the visitor accepts. Only the bait
  element measures blocking then, and Reports → Ad blocking says so.
* Fix: `pa_post_views_between()` for a period running today could add
  yesterday's last hours early in the day, while Google was still catching up.
* Fix: when Google couldn't answer and had no copy to fall back on,
  `pa_post_views()` could return the site view counter's last 35 days as an
  older post's lifetime views. Such a post is now left out (treat it as not
  known yet); the Views column still shows the counter's figure, dimmed. A
  finished period's copy is now kept a day longer, so a failed refresh still
  has it.
* Fix: copying WP Popular Posts' counts again more than 35 days after it
  stopped counting dropped the views counted since. Copying again now keeps
  them, and a first copy made too late is refused with a message instead.
* After updating, purge the page cache: cached pages keep the old check
  script until then.

= 0.10.5 =
* New look: Precision Analytics' own brand — the orchard tree and the
  rounded wordmark head the Reports and Settings screens (each still named
  in its heading), the tree is the admin menu icon and the Popular Posts
  block's icon, and buttons, tabs and highlights use the brand's forest
  green. What readers see keeps your site's own colours.

= 0.10.4 =
* New: Reports → Ad blocking shows which check caught readers (both checks,
  the bait alone, the request alone, or neither), overall, by device and for
  Brave and other browsers, and splits Brave readers from the rest. Readers
  caught by one check alone point to something other than an ad-blocking
  extension, which usually does both.
* New: a second ad request, to another of Google's ad hosts, which Brave's
  standard Shields refuse. Brave blocks ads by default, but it lets the first
  request through and leaves the bait alone, so until now most Brave readers
  counted as not blocking. A request blocker refuses both; clean browsers
  answer both. Developers can change or turn off the second request with the
  `precision_analytics/adblock_probe2_url` filter.

= 0.10.3 =
* Fix: ad-block measurement missed the cookie you compare readers by when
  another script set it during the view (a membership or consent callback a
  second or so in): it read cookies only as its checks started. It now reads
  them again as the view is sent, so those readers land in the right segment
  from their first view. A cookie set after that still shows from the next
  view.

= 0.10.2 =
* Fix: Reports → Ad blocking showed "0.0% (± 0.0)" from a handful of views,
  as if certain. The headline now gives a likely range (a Wilson interval:
  none of 4 views is "likely 0.0–49.0%"), which stays honest with few views
  and never runs past 0 or 100%. Each "Block ads" figure in the tables shows
  its range on hover, and under 30 checked views the report says there are too
  few to go on yet.

= 0.10.1 =
* Fix: Reports → Ad blocking printed a time with each day ("Oct. 31, 2026
  7:00 am – Nov. 6, 2026 6:00 am") on sites whose date format includes one.
  Days now show as dates only, in the site's time zone.

= 0.10.0 =
* New: ad-blocking measurement (Settings → Reporting, under the site view
  counter; off by default). The views the counter samples check, in the
  reader's browser, whether ads are blocked — a bait element hidden, a request
  to Google's ad server refused — whether the browser is Brave, whether
  Google's tag was blocked, and, optionally, whether the reader has a cookie
  you name, and send the result with the counter's own request (no extra
  request to your site; it waits up to 2.5 seconds, and goes at once if the
  reader leaves). New Reports → Ad blocking tab, which needs no Google
  connection: the share that block ads (with its margin), each signal, Brave,
  Google's tag blocked, by device, with and without the cookie, and day by
  day, over 7, 30 or 90 days. Tallies are kept per day and device for 400
  days in a new `pa_adblock` table, which uninstalling removes.

= 0.9.22 =
* New: `pa_post_views_between( $post_ids, $from, $to )` — posts' views from
  one date to another ('Y-m-d', both days included, on Google's calendar: the
  GA4 property's time zone), made like the Views column's: Google's count
  over the period, topped up with the views it hasn't processed yet when the
  period runs to today, and the site view counter standing in where Google
  came up short or couldn't answer (for the 35 days it keeps). For a monthly
  report: `pa_post_views_between( $ids, '2026-10-01', '2026-10-31' )`. A
  period ending after today ends today. A period that ended a few days ago
  is settled, so its counts are kept a day; one still running, an hour.

= 0.9.21 =
* New: `pa_post_views( $post_ids )` — the figures the Posts list's Views
  column shows (views since publication from Google, topped up with the views
  it hasn't processed yet, and the site view counter standing in where Google
  came up short or couldn't answer), as post ID => views, for a theme template
  such as an author report. Published posts only, up to 200 at a time; empty
  while Reporting isn't connected. Google is asked about each post at most
  once an hour, but it is asked whoever loads the page, so mind who can.

= 0.9.20 =
* Fix: "Start from WP Popular Posts' counts" (Shortcode builder → View counts)
  dropped every view the site view counter had added to those posts, which is
  only right while WP Popular Posts is still counting. Copied after it was
  turned off, the views counted since its last recorded view were lost. Now
  only the counter's views from before that last view are dropped, so the
  copy works either way, within 35 days of turning WP Popular Posts off
  (the counter keeps its hours that long). The card says when it had
  stopped, and warns that deleting WP Popular Posts on the Plugins screen
  removes its table.

= 0.9.19 =
* New: Settings → Advanced → Consent Mode → "Load Google's tag only after
  consent". Google's tag (or the Tag Manager container) isn't loaded until the
  visitor accepts analytics, so nothing reaches Google before that, or ever if
  they decline. Without it, the tag loads on every page and, while consent is
  denied, sets no cookies but still sends Google cookieless signals. It works
  with banners that call `window.precisionAnalytics.updateConsent()` and with
  those that send Google's own `gtag('consent', 'update', …)`, including a
  banner that answered before the page's tracking code ran. With it on, the
  denied defaults apply to every visitor ("EEA only" is ignored, because a
  visitor's region isn't known before Google's tag loads), and Tag Manager's
  `<noscript>` fallback is left out.

= 0.9.18 =
* Fixed: updating the plugin while reader features are off could, for the
  moment between two of its files being copied, stop every request to the
  site's REST API (/wp-json) with a PHP error.
* Changed: the "Keep cached pages current" help now says that pages already
  cached keep asking for /now until they are made again, so clear the page
  cache (and your CDN's) after turning it off.

= 0.9.17 =
* New: `[pa_trending window="all"]` — the most viewed stories of all time, by
  the all-time counts behind `[pa_views]` (real views only: the starting
  extra for new posts is left out, as everywhere but the shown counts).
  "Published within" still applies, so `window="all" published="30"` is this
  month's stories by every view they have had.
* New: `offset` — a box can start further down its list: `offset="1"` skips
  the top story, `offset="5"` starts at the sixth. Stories keep their places,
  so the numbers and link tracking count on from there (2, 3…). Works for the
  plain line too.
* New: `author="yes"` — "by Jane Doe" under each headline (the byline readers
  see: for wire or guest copy posted from a staff account, the guest byline),
  kept current on cached pages along with the stories.
* Changed: a box can list up to 25 stories (was 20). Lists of the most read
  over a window now keep 60, and the JSON sends each list as far down as the
  boxes on your pages reach (a box of 25 from the tenth place, say), so deep
  boxes stay current on cached pages too.
* Settings → Shortcode builder: "All time", "Start at" (the offset), "Authors"
  and up to 25.
* Fixed: on a very busy site, Google's API can group less-visited pages into
  "(other)", so some posts' figures in the Views column and "Your posts" came
  up short or went missing — a story Google's own screens show with thousands
  of views could show a handful. Where Google says it grouped rows, this
  site's view counter's count for the same time is used when it shows
  Google's came up short — at least half as much again, and beyond the
  counter's own sampling error — credited by network as Trending is, so a
  flood of fake beacons can't stand in. Each such figure says so, with the
  time the counter's count covers (it keeps 35 days, so an older post's is
  its last 35 days). Google's figure stands otherwise. Not with GA4 sampling
  on (Google then counts only some visitors; the counter, everyone).
* Fixed: "Your posts" just after midnight on the 1st no longer counts the
  last hours of the month before (Google's figures can still end there), and
  never counts the front page's views as its owner's.
* New: the "Your posts" dashboard widget has "Month to date" — from the 1st of
  the month (on your Google Analytics property's clock) to now — and opens on
  it. Everyone starts there once; after that, the period each person picks is
  remembered in their browser again.
* Fixed: when two boxes of one list sit on a page in a different order from
  the one the server printed them in (an ad block above the article text, or
  a box moved to another spot), the page script now refills them in the
  server's order, so their stories no longer swap at load.
* Fixed: a story unpublished since a list was made (or one without a
  headline) no longer takes a place, so the server and the page script number
  the same stories alike.
* Fixed: a draft opened in the block editor no longer counts as a page readers
  see, and two pages noting a box's list at the same moment no longer undo
  each other's note.
* Faster: a box's stories, images and authors load in a few queries.
* New: Settings → Reader features → "Keep cached pages current" (on by
  default, as before). Each page view asks the site once for what's trending
  now (/wp-json/precision-analytics/v1/now). Caches keep each answer for a
  minute, so the site itself sees about one a minute, but a page cache or CDN
  in front still answers every one. Turn it off and pages show what was
  trending when they were cached, with no requests to /now at all. Badges
  then show only on stories trending when the page was made, and "reading
  now" doesn't show.
* Fixed: with reader features off, /now still answers, with nothing to show
  and the usual minute's caching. Pages cached while the features were on
  keep asking until they are made again, and each of those requests was
  getting an uncached "not found" that WordPress built in full.

= 0.9.16 =
* Fixed: a `[pa_trending]` box that an ad plugin (or anything else) adds to
  the article text could show the wrong stories — the fourth most read
  instead of the first, its link tagged `…trending4`. SEO plugins make a
  post's description, social tags and schema from its excerpt, and on a
  post with no excerpt of its own each one runs the article text again;
  every run counted as a box already on the page, so the real one skipped
  ahead. A box made for an excerpt or inside `<head>` now prints nothing
  and takes no stories (so its text no longer ends up in excerpts either).

= 0.9.15 =
* New: `[pa_views]` and `pa_views()` / `pa_get_views()` — a post's all-time
  view count for bylines and cards: an eye and "624 views", or with
  `short="yes" label="no"` an eye and "2.5k" (`icon="no"` drops the eye;
  `id="123"` another post's). The site view counter now keeps an all-time
  total per post beside its hours, and on cached pages the counts are
  refreshed in place within a minute (one request to `/views`).
* New: Settings → Shortcode builder → View counts. "Start from WP Popular
  Posts' counts" copies each post's WP Popular Posts all-time count as its
  starting point, so the numbers readers see carry on; and "New posts start
  at between X and Y views" gives each post published after it is turned on
  its own fixed starting number in that range — in these shown counts only,
  never in reports, the Views column or Trending Now.

= 0.9.14 =
* The Attributes tab's check with Google Analytics has a Scroll depth row
  while scroll depth is on (or while GA4 still has a dimension for it): is
  `percentage` registered as an event-scoped custom dimension, and are
  scroll_depth events arriving with it? It counts events, not page views
  (only the scroll events carry it), and suggests MonsterInsights' name,
  "Percentage". The list to register by hand includes it too.

= 0.9.13 =
* New: scroll depth (Settings → Advanced → Client-side events). A
  `scroll_depth` event as a reader reaches 25%, 50%, 75% and 100% of a page,
  with `percentage` ("25%"…), `scroll_timing` and `non_interaction`: what
  MonsterInsights' scroll tracking sent, so a site moving from it keeps its
  "Percentage" custom dimension. GA4's own scroll event marks only 90%; this
  shows where readers stop. A switch of its own, off by default: turning it on
  doesn't turn on the outbound-link and download events (renamed "Enable link
  events").

= 0.9.12 =
* The Precision Analytics menu opens Reports, with Settings under it
  (administrators). The pages' addresses are unchanged.

= 0.9.11 =
* New: a plain layout for `[pa_trending]` and the Shortcode builder — the top
  story as one line of text: `<strong>Trending: <a class="mostpopular-ID"
  href="…"><span class="mostpopular-title">Headline</span></a></strong>`,
  kept current on cached pages like the boxes.
* New: `utm_source` for any `[pa_trending]` box (Shortcode builder → Link
  tracking): each link gets `?utm_source=` plus the story's position, so
  `website_link_trending` gives `website_link_trending1` for the top story.

= 0.9.10 =
* Trending Now boxes without images: each rank number lines up with the top
  of its headline (it sat on the headline's first line and rose above it).

= 0.9.9 =
* Top posts lists posts only: no pages, archives or other addresses Google
  Analytics ranks, from either source (filter:
  `precision_analytics/top_posts_post_types` to list other types too).
* Fix: after midnight, before Google has processed any of the new day,
  "Today" counted yesterday evening's live views; it now starts at midnight.
* Fix: Today and the last 7 or 30 days could count Google's newest hour twice
  when that hour arrived between two checks; where its figures end is now
  asked right after them.
* Fix: sorting Outgoing clicks by views or click-through rate could put posts
  with a false 0 near the top (only the top 500 by each were fetched); a
  post's other figure is now looked up.
* Trending Now boxes: with no list kept yet (a first build or a cache flush),
  one request builds it while the others wait a moment or keep what they
  show, instead of each running the query; a failed query keeps the old list
  rather than an empty one; the JSON rebuilds an old list after answering;
  and the variants of a window share one query, with room for a short
  "published within" on a long window.
* Trending Now boxes: previews of drafts and private posts no longer register
  their boxes' lists; at most 16 lists are served; view counts are sent only
  when a page shows them.
* Trending Now boxes of one list now refresh together or not at all, so a box
  that keeps its stories never repeats one the other just picked.
* "Last 6 hours" from this site's counter covers the same hours as Google's
  (this hour and the five before it). Its wording translates as whole
  sentences, says "Views" when every view is counted, and names Google's time
  zone when its days differ from the site's.
* Half-hour time zones: live top-ups count the half hour after Google's
  figures end, and the counter's Yesterday its last half hour.
* Shortcode builder: a heading can't contain < or > (WordPress would drop it,
  unlike the preview); "Copied." appears only when it was, and clears when
  the shortcode changes.
* Attributes tab: the check's result is no longer read aloud in full; the
  MonsterInsights names show as names, not markup.
* Dark mode: rank numbers stay readable in card and strip boxes without
  images. Uninstall removes the box-lists option.

= 0.9.8 =
* Top posts runs up to now: "Last 6 hours", Today, and the last 7 and 30
  days include the views Google's processed figures don't have yet (on a busy
  property they can be hours behind), from its live report; those figures are
  marked +, with how they add up.
* Top posts can show this site's own counter instead (Source: This site's
  counter) — a second opinion, minutes old, that also counts readers Google
  doesn't see.

= 0.9.7 =
* New: Settings → Shortcode builder. Build a `[pa_trending]` box — the most
  read stories over the last hour to 30 days, published within the time you
  choose; list, cards or strip; images, position numbers and view counts
  (before the headline or below it, in full or short, like 159.3K) each on or
  off; headline size and colour; your own heading or none — see it with your
  own stories, and copy the shortcode. Boxes on cached pages keep themselves
  current.
* `[pa_trending]` with no options lists the most read of the last 3 hours,
  published in the last 7 days (as the Reader tab's trending list does by
  default). `pa_trending_box()` takes the same options.

= 0.9.6 =
* New: Settings → Attributes checks your attributes with Google Analytics
  (with reporting connected): for each one, whether GA4 has a custom dimension
  registered with the name and scope it is sent with, and whether values have
  arrived in the last two days, with how to fix what isn't right. Read-only;
  the answer is kept ten minutes, and "Check again" asks afresh.
* Outgoing clicks: sort either list by any column — By post by title, views,
  clicks or click-through rate; By destination by name or clicks. Click a
  heading again to turn the order round.
* Top posts and Outgoing clicks no longer show "Edit" links beside headlines.
* Traffic sources shows at most two breakdowns side by side.
* Settings → Reporting: the setup steps fold into a "Setup instructions"
  panel, closed once the connection is working.

= 0.9.5 =
* "Your posts" dashboard widget: pick the last 24 hours, 7 days or 30 days.
  Posts published in the period come first, with the same figures as the Views
  column (views since publication), then older posts still being read. Its
  figures are now up to the minute: views Google hasn't processed yet are added
  from its live report and, if on, the site view counter.
* The Views column asks Google again when a post's publication date changes
  (a story bumped to today), rather than keeping a count from the old date for
  up to an hour.

= 0.9.4 =
* New: place the end-of-article Trending Now box and More from the author by
  CSS selector — before, inside (at the start or end) or after any element, for
  example after `.author-box` (Settings → Reader features).

= 0.9.3 =
* On article pages the TRENDING badge, "reading now" and the Trending Now boxes
  update about a second after the page's own content has loaded, instead of
  after every ad and image on the page has (which on an ad-heavy page can take
  seven seconds or more).

= 0.9.2 =
Fixes from a review before going live.

* What readers see as trending, in the boxes and in `pa_popular_post_ids()`
  now credits each network (an IPv4 /24 or IPv6 /48) at most one sampled view
  per story per hour, and the counter takes at most 3 requests per story per
  network an hour (checked atomically), so faked counter requests from a few
  networks can't make a story trending. The counter table gains a column for
  this; the Views column still counts every view.
* The TRENDING badge on articles is now current on cached pages: recent
  articles keep a slim row above the headline and the page shows or hides the
  badge from the site-wide list (before, a page cached before its story
  trended never got the badge, or "reading now").
* Turning reader features off no longer drops the Trending Now widget from its
  sidebar or prints the shortcodes as text.
* Dark mode: the boxes' headlines now beat the theme's link colour whatever
  order the stylesheets load in, on hover too.
* A plugin running the article content through filters twice (an excerpt, for
  example) no longer skips the first stories in the boxes; "More from the
  author" skips wire stories under someone else's byline in its fallback; the
  boxes list only stories with a few counted views; the sidebar box hides on
  small screens only where an end-of-article box was shown.
* "Reading now" refreshes every minute, judges age by the server's clock (not
  the visitor's), and backs off for a while after Google errors; refreshes a
  reader's request triggers are now one at a time.

= 0.9.1 =
Fixes from trying the reader features on a staging copy of a busy site.

* Trending Now and the author's list no longer pick up the theme's dotted
  underline for links in article text, and their headlines stay the text
  colour in dark mode (they were turning the link colour).
* Saving the Reader features tab now works out each author's most read stories
  at once; before, "More from the author" showed their latest stories for up to
  an hour after the features were first turned on.

= 0.9.0 =
* New: **reader features** (Settings → Reader features, off by default): a
  TRENDING badge, Trending Now boxes (after the article, sidebar widget, 404
  page, shortcode and template tag), "N reading now", the author's most read
  this week, trending matches first in search, and `pa_popular_post_ids()` for
  newsletters. All from the site view counter; each feature has its own switch.
  See the FAQ.

= 0.8.9 =
* Each thing that collects data now has its sampling setting where it is set
  up: GA4 sampling on **General** (beside who isn't tracked), the Outgoing
  clicks view rate and "Count logged-in users" back on **Clicks**, and the site
  view counter's rate on **Reporting**. Each says it is separate from the
  others. Old links to the Sampling tab open its section on General. No setting
  changes value.
* Site view counter, from a review before switching it on:
  * One network (an IP address) can now send at most 10 counted views for any
    one post an hour (at 1 in 77, that's up to 770 views), so nobody can pile
    up a post's count.
  * A blank or out-of-range rate keeps the previous rate instead of becoming
    "1 in 1" (every view); the field also checks its range before saving.
  * With GA4 sampling on, the counter no longer tops up Google's (sampled)
    figures in the Views column.
  * When Google can't answer, only the posts showing the counter's stand-in
    are dimmed, and a post published during the outage shows its count
    instead of "New".
  * The help text says where the counts appear (the Views column, which needs
    reporting connected).

= 0.8.8 =
* The site view counter's rate ("Count 1 in N views") now sits beside its
  switch on Settings → Reporting instead of under Advanced, and says plainly
  that it is separate from GA4 sampling and from the Outgoing clicks view rate.

= 0.8.7 =
* New: the **site view counter** (Settings → Reporting, off by default) — this
  site's own sampled count of post views, like WordPress Popular Posts': 1 in
  100 views of a published post sends one tiny request, counted as 100, kept
  by the hour for 35 days. The Views column uses it for any time Google's live
  report wasn't checked, and shows its total (dimmed, with a tooltip) when
  Google can't answer at all.
* Settings are reorganised: the Sampling and Consent tabs are now sections of
  **Advanced**, with the other settings most sites never change — debug mode,
  the sync interval and the sampling rates. Who isn't tracked (administrators
  and other exclusions) moves to General. Old links to the Sampling and Consent
  tabs open their section on Advanced. No setting changes value.

= 0.8.6 =
* The Posts screen's "Views (7d)" column is now **Views**: every view since
  the post was published, not just the last 7 days.
* It is kept current with Google's live report: every few minutes the plugin
  counts each post's live views and adds those Google hasn't processed yet
  (its report figures run a few hours behind). The tooltip says how many.
  New posts show real numbers within minutes instead of "New".

= 0.8.5 =
* Outgoing clicks: "By post" and "By destination" are tabs instead of a
  dropdown. A tab opens straight away and keeps the date range; "Show"
  applies a new date range and stays on the current tab.

= 0.8.4 =
Fixes from checking 0.8.3 on a busy live site.

* Views (7d): a post published after Google's latest processed figures shows
  "New", with a tooltip saying why, instead of a misleading 0. (Google's
  report data runs a few hours behind real time.)
* Times are no longer printed twice ("11:00 am 11:00 am") on sites whose date
  format already includes the time.
* "Google's hourly data is N hours behind" now measures the whole GA4
  property. With "Only this site's hostname" on, a quiet hostname such as a
  staging copy no longer looks many hours behind; administrators instead get
  a note suggesting they untick the setting there.
* The sampling note says how much of the data Google read, and that rankings
  and shares still hold. "Last 6 hours" asks Google only about the days those
  hours fall on, so it has less to sample.

= 0.8.3 =
Fixes from a full review before the live update.

* **"Your posts" counts only your own published posts.** Its total used to be
  GA4's figure for the author's display name, so an author who shared — or
  copied — another author's display name saw that author's views, and whoever
  owned the homepage saw its views as theirs.
* Links in Reports and "Your posts" go only to this site: a page path from GA4
  that isn't a path on this site (GA4 data can be faked) no longer becomes a
  link to another host. Paths with post-ID queries can't point at private or
  internal content.
* **Kinder to Google's quota** (which other plugins on the same property share):
  - only one request at a time refreshes a report, so editors watching Live
    share one refresh;
  - when Google returns errors the plugin backs off — a minute, then up to
    15 minutes — instead of using up the property's hourly error allowance
    (a successful Test connection ends the wait early, reports included);
  - Views (7d) remembers each post's count for an hour, asks only about posts
    on screen (and not while the column is hidden), and authors' numbers share
    a site-wide limit of uncached requests a minute;
  - the sync refreshes only reports something read in the last week.
* Day ranges follow the GA4 property's calendar: after its midnight,
  "Yesterday" and "Today" are fetched again (never served from the day
  before), and "Yesterday" says so while Google is still processing it.
* Traffic sources' "Last 6 hours" reports the same hours as Top posts and
  warns when they can't be refreshed. The window's caption no longer claims a
  "last full hour", shows the date when it isn't today, warns when Google's
  hourly data is far behind, and handles daylight-saving changes.
* Live and the dashboard widget show when a refresh fails or the page has
  expired, never poll twice at once, pause while hidden, and stop when
  reporting is turned off. The homepage filter can't be used to hide a story.
* Top posts counts users once per page (not once per headline variant), and
  merges rows that lead to the same post.
* New: "Only this site's hostname" (Settings → Reporting, on by default) —
  reports leave out hits from other hosts, such as a staging copy. Turn it off
  on a staging site that shares the live property.
* Editors and authors see a plain message instead of Google's admin-only fix
  steps; "busy" and "quota used up" are told apart.
* A guest byline can replace the author name in Reports and the Outgoing
  clicks report and CSV (filter: `precision_analytics/post_author_name`).
* Cloudflare Worker requests are capped as one network in click counting.
* Safer to upload: a half-copied plugin folder is much less likely to break
  wp-admin (still, replace the folder rather than copying over it — see
  Installation), and an old plain key is sealed whenever it is found, not only
  on a version change. Uninstall also clears the access token from a
  persistent object cache.
* The Sampling tab explains that sampling applies per cached page and that
  every report sees only the sample.
* Quick Edit keeps a post's Views (7d) number.
* Pasting a service-account key: the first click on Save now saves it. The
  key is checked as it's pasted, so its message no longer moves the button
  out from under the click.
* Fixed (since 0.5.0): once an OAuth client was saved, Save Changes on the
  Reporting tab saved nothing — the Connect/Disconnect buttons were forms
  inside the settings form.
* Views (7d): pages listing more than 200 posts get every number; a post
  Quick Edit publishes gets its number; cells waiting for Google keep showing
  "…"; Google's notes (thresholding, sampling) go in the tooltip without
  greying out fresh figures; contributors see their own published posts.
* Live: a failed refresh says "showing the last figures" only when there are
  figures to show, and an expired page clears "Loading…"; times are on the
  site's clock and ages by the server's; screen readers hear a status line
  that is always there, not the whole panel every minute.
  Just after midnight the homepage is still left out, using yesterday's
  titles until Google has today's.
* "Yesterday" checks its own hours (in the same request) to say whether
  Google has finished it, and is kept ten minutes until it has.
* Popular-posts hour windows use the GA4 property's clock and are capped at
  30 days (720h); day windows at two years.
* Deleting a leftover copy of the plugin while another copy is active no
  longer deletes the settings that copy uses.
* The endpoint check explains an http endpoint seen from an https admin
  instead of reporting a failure, and works when the admin and the site are
  on different hosts.

= 0.8.2 =
* **Live** links each page title to its post (the dashboard widget too).
  Titles are matched to posts from the last two weeks — ignoring the site name
  and byline browsers add, and typographic quotes — or, for older posts, to
  the page GA4 recorded under that title in the last 6 hours.
* **Top posts** opens on "Last 6 hours", now the first range.
* **Traffic sources** gains "Last 6 hours" and opens on it — the same hours
  as Top posts.

= 0.8.1 =
* **Live** leaves the homepage and Google's "(other)" bucket out of the pages
  being read now (they still count towards active users).
* The dashboard widget now shows the Live panel — active users, the pages
  being read now, devices and countries — loading after the dashboard and
  refreshing every minute. It replaces the 28-day totals and most-read list.
* **Top posts** lists the top 20.
* The Trending tab is gone; Top posts' "Last 6 hours" covers recent reading.

= 0.8.0 =
* **Reports**, a new page under Precision Analytics for editors and
  administrators, with five tabs:
  - **Live** — active users in the last 30 minutes, a bar per minute, the
    pages being read now, devices and countries; refreshes every minute
    while the tab is open (GA4 Realtime API).
  - **Top posts** — today, yesterday, the last 6 hours, 7 or 30 days, with
    views, users and average engagement time, each post's author and date.
  - **Trending** — posts gaining views fastest: the last 6 hours against the
    6 before, with a minimum-views floor and site views per hour.
  - **Traffic sources** — channels, sources / medium, devices and countries,
    with each one's share of sessions.
  - **Outgoing clicks** — the Clicks report moves here (old links redirect),
    and editors can now see and export it.
* **Authors' own numbers**: a "Your posts — last 7 days" dashboard widget,
  and a "Views (7d)" column on Posts → All Posts showing figures for the posts
  each user can edit. Both load after the page, so neither waits on Google.
* The dashboard widget shows the week's **ten** most-read posts (was five),
  leaves out the front page and posts page, keeps GA4's page title for pages
  this database doesn't have, and is now shown to editors too.
* Results note when Google sampled them, grouped rows into "(other)", or
  may have withheld small numbers (thresholding).
* Popular-post windows in hours now ask Google for the busiest rows first, so
  its 10,000-row cap drops only the smallest cells.

= 0.7.1 =
* **Clicks behind Cloudflare** are attributed to the visitor, not the
  Cloudflare edge: the address comes from Cloudflare's `CF-Connecting-IP`
  header, trusted only from Cloudflare's own addresses. Behind another proxy,
  use the new `precision_analytics/client_ip` filter. If the server only sees
  a proxy address, the Clicks tab's endpoint check now says so, and the
  network caps apply per visitor instead of throttling everyone behind it.
* The per-network cap on one link rises from 3 to 10 clicks per 30 minutes,
  so an office or school sharing one address isn't undercounted.
* Without a persistent object cache, the click and view caps now reset on
  time; steady traffic used to keep them from ever resetting.
* A link only counts as linked where `href=` or `url=` starts an attribute —
  not a `?url=` parameter inside another link.
* Security: the service-account sign-in always uses Google's own token
  endpoint and never follows redirects; a key whose client_email isn't a
  Google service-account address is refused; and the setup warns when this
  site's security keys aren't defined in wp-config.php (without them, a
  database copy alone could decrypt the stored key).
* A cached sign-in is only reused for the key that created it, and several
  reports in one request share one sign-in.
* "Connected" now means a Data API call succeeded for the current sign-in
  method, account and property (by Test connection or a sync); changing any
  of them clears it and drops cached reports.
* **Find my properties** stops early when Google fails for every property
  (API off, quota, network) and gives up after 15 seconds — the list is
  still offered for a manual pick.
* Sites using OAuth get OAuth wording on access errors ("reconnect", not
  "upload a key").
* A key file whose private key was cut short is named as soon as it's chosen.
* Upgrading no longer checks an old saved key before WordPress's `init`
  (avoids WordPress 6.7's early-translation notice).

= 0.7.0 =
* **Guided service-account setup** on the Reporting tab — four steps with
  live status, so connecting reporting no longer means hunting through Google
  Cloud and GA4:
  1. Create the service account, with direct links (one link turns on both
     Google Analytics APIs) and a note on the usual blocker, an organization
     policy that forbids keys. One account and key works for all your sites.
  2. Choose the downloaded .json key file instead of pasting JSON. It is
     checked straight away, and an OAuth client file is named as the wrong
     file; a damaged key is refused on Find or Save.
  3. The service account's email with a **Copy** button, and exactly where to
     add it as a Viewer in GA4.
  4. **Find my properties** lists the GA4 properties the account can see and
     selects the one that receives this site's Measurement ID — no looking up
     a Property ID. It works before you save, with the key you just chose.
* The key is now **write-only and encrypted** with your site's own security
  keys. It used to be printed back into the settings page; now only its
  email, project and key id are shown. Keys saved by earlier versions are
  encrypted automatically on upgrade. "Remove this key" deletes it.
* **Connection errors explain the fix**, with a link where there is one: an
  API turned off in the Google Cloud project, the service account missing
  access to the property (naming both), a deleted or disabled key, a server
  clock that's off, a wrong property ID, or a used-up quota.
* A successful **Test connection** marks the setup as connected; only the
  settings for the selected sign-in method are shown; and the plugin's
  settings pages now show WordPress's "Settings saved" message and any key
  errors.

= 0.6.0 =
* **New: Clicks report** — a Jetpack-style count of outbound-link clicks for
  the posts you choose (Precision Analytics → Settings → Clicks), such as
  affiliate links in promoted or sponsored posts. Posts are selected by
  author, category or tag (a post matching any rule is tracked); nothing is
  tracked until a rule is set.
* Only links written into the post count. Share buttons, related-post widgets
  and ads added by other plugins are excluded regardless of plugin order, as
  are links to your own site and an editable ignore list of domains (social
  networks by default). Links in classic-editor HTML, blocks (including
  attributes saved by authors without unfiltered HTML), shortcodes and
  protocol-relative `//` links all count; image and video sources, and
  addresses nested inside another link's query string, do not.
* Built to be light on busy sites: the ~1 KB script loads only on tracked
  posts and reports each link once per page view with `navigator.sendBeacon`.
  Clicks go to a dedicated REST endpoint (not admin-ajax) whose responses are
  marked uncacheable, so hosts that cache POST requests can't swallow them.
* Counting guards for numbers you can show a sponsor:
  - bots are ignored by user agent, and logged-in users are off by default;
  - the same visitor clicking the same link counts once per 30 minutes, and
    each visitor is capped at 30 counted clicks an hour;
  - because a browser's name is the client's to choose, each network (IPv4
    address, or IPv6 /64) is also capped — 10 clicks per link per 30 minutes
    and 60 an hour — however many "browsers" it claims to be (filter:
    `precision_analytics/clicks_limits`);
  - behind Cloudflare, the visitor's address comes from Cloudflare's
    `CF-Connecting-IP` header (trusted only from Cloudflare's own
    addresses); behind another proxy, provide it with the
    `precision_analytics/client_ip` filter. If the server only sees a proxy
    address, the Clicks tab's endpoint check says so, and the network caps
    apply per visitor instead of throttling everyone behind it;
  - beacons sent by pages on other sites are refused, so another site can't
    turn its visitors' browsers into click sources.
  Identities are salted hashes held only briefly in cache; no IP address is
  ever stored. The endpoint's `X-PA-Click` header shows why a request did or
  didn't count only when `WP_DEBUG` or `PRECISION_ANALYTICS_CLICKS_DEBUG` is
  on; otherwise it reads "ok".
* **Views and click-through rate.** Tracked posts also count their page views
  by sampling — by default 1 in 10 views sends a tiny request that counts as
  10 (Settings → Clicks → "Count 1 in N views"; 1 counts every view, 0 turns
  views off) — so server load stays negligible on busy sites. Views pass the
  same site, bot, staff and scope checks as clicks, are capped per network,
  and aren't counted while a browser is only prerendering a page. Each view
  counts as the lower of the rate its page was built with and the current
  setting, so pages still in a page cache after the setting changes can't
  inflate the numbers. CTR counts only clicks made while views were being
  counted. The report marks sampled numbers with "≈" and shows their typical
  margin of error.
* The report (Precision Analytics → Clicks) shows views, clicks and CTR per
  post — including tracked posts nobody clicked — with each post's links and
  their CTR, or clicks by destination domain, over preset or custom date
  ranges. Two CSV exports: daily per post (views, clicks, CTR) and daily per
  link (cells are guarded against spreadsheet formula injection). The
  settings tab includes a **Check endpoint** button that confirms clicks can
  reach your site through any caching layer.
* Data is stored as daily totals in two new tables, `{prefix}pa_clicks` (per
  post and link) and `{prefix}pa_views` (per post). They are created when you
  enable tracking, and recreated automatically if they go missing (e.g.
  tracking enabled via WP-CLI, or a migration that skipped custom tables).
  Like the plugin's other data, they are removed on uninstall when "Delete all
  plugin data when the plugin is deleted" (Settings → Advanced) is on.
* Fixed: saving the Reporting tab without re-typing the write-only OAuth
  client secret erased the stored secret (since 0.5.0), so OAuth reporting
  stopped working until the secret was entered again.

= 0.5.2 =
* Fixed the WordPress 6.7+ "_load_textdomain_just_in_time was called
  incorrectly" notice (visible in the PHP error log on every admin request):
  the settings-tab labels were translated when the plugin booted on
  `plugins_loaded`, before the `init` hook. Labels are now translated lazily at
  render time, the cron-schedule label no longer translates before `init`, and
  the plugin textdomain loads on `init` per current WordPress guidance. No
  functional change.

= 0.5.1 =
* Fixed the Reporting tab's Authentication dropdown still labelling OAuth
  "coming soon" — it now reads "Sign in with Google (OAuth)". Cosmetic only;
  the option worked in 0.5.0.

= 0.5.0 =
* **Sign in with Google (OAuth)** is now a real option on the Reporting tab —
  no service-account JSON required. You create an OAuth client in your own
  Google Cloud project (the tab shows the exact redirect URI to paste), click
  **Connect Google Analytics**, and approve access. There is no third-party
  broker: the refresh token is stored on your own site and can be revoked with
  **Disconnect**.
* The client ID and secret can be kept out of the database entirely via the
  `PA_GA4_OAUTH_CLIENT_ID` / `PA_GA4_OAUTH_CLIENT_SECRET` constants, and the
  secret field is write-only (its stored value is never rendered into the page).
* Uninstall now also removes the stored OAuth tokens.

= 0.4.1 =
* Attributes tab: every attribute now has an optional **GA4 parameter name**
  override, so a site can keep an existing dimension flowing under its old name
  — e.g. send the author as MonsterInsights' `author` instead of `post_author`
  — with no reporting gap. Names are validated against GA4's rules (letters,
  digits, underscores; no reserved prefixes; 40 chars max).
* Fixed: user-scoped attributes (logged-in status, user role) were sent as event
  parameters, so a *user-scoped* GA4 dimension registered for them — as the
  plugin's own helper instructs — stayed "(not set)". They are now delivered as
  GA4 user properties.

= 0.4.0 =
* **Reporting cache hardening.** Popular-posts windows you actually use (e.g.
  `window="48h"`) are now remembered and kept fresh by the scheduled sync —
  previously only the four standard windows were refreshed, so other lists were
  fetched once and then went permanently stale.
* Cache keys are now per window only: `post_type` filtering happens at read
  time, so filtered lists no longer trigger duplicate GA4 API calls or store
  duplicate payloads.
* Window inputs are canonicalized (`48H` → `48h`; unparseable values fall back
  to `7d`), so typo'd shortcode attributes can't mint junk cache entries.
* GA4 API errors are negative-cached (default 60s, filter
  `precision_analytics/error_retry_delay`), and the retry window is armed
  **before** a live fetch — so an outage or a cold cache can't stampede Google
  with one blocking call per page view.
* Stored rankings are capped at 500 rows per window to keep the cache option
  lean, and cached reports are cleared once on upgrade (the sync re-warms them
  within one interval).
* Uninstall now also removes the cached reports and the window registry.

= 0.3.1 =
* **Fixed tracking on pages with no custom dimensions (e.g. the homepage):** the
  tag emitted `gtag('config', id, [])`, which GA4 silently ignores — no pageview
  was sent. Config parameters now always serialise as a JSON object (`{}`).

= 0.3.0 =
* Consent Mode v2 is now **off by default** — built for US sites/audiences, GA4
  collects from everyone out of the box.
* Fixed "EEA only": it now emits a worldwide `granted` default before the
  EEA-scoped `denied` override, so non-EEA visitors (e.g. the US) are tracked
  without a consent banner. Previously a region-scoped denial with no worldwide
  baseline silently dropped non-EEA hits.
* Rewrote the Consent tab with a US-guidance callout and clearer per-option help.

= 0.2.0 =
* Admin restyle to the Orchard Grove Media design system: branded header (icon
  mark + version pill), refreshed cards (12px radius, soft shadow), green accent
  and focus rings, and a refined tab bar. No functional changes.

= 0.1.0 =
* Initial release: GA4 tracking (gtag.js / GTM dataLayer), custom dimensions,
  traffic sampling with per-segment rules and exclusions, Consent Mode v2, and a
  cached GA4 Data API reporting layer feeding a dashboard widget, the
  `[pa_popular_posts]` shortcode/block, and a `pa_popular_posts()` template tag.

== Upgrade Notice ==

= 0.8.4 =
Fixes for busy sites: new posts show "New" instead of 0 views, times aren't printed twice, and a staging copy no longer looks hours behind. Update as for 0.8.3: replace the plugin folder as a whole.

= 0.8.3 =
Update with Upload Plugin → "Replace current with uploaded", or replace the folder as a whole over SFTP (see Installation) — don't copy the new files over the old ones, and don't leave an old copy in the plugins folder. Service-account keys are stored encrypted from 0.7.0, and versions before 0.7.0 can't read them. Keep the service-account .json file. If you ever roll back to an earlier version, don't save Settings → Reporting while the key box shows "pa-sealed:" — paste the .json file's contents instead, or simply update again.
