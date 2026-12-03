<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Counter;

use OrchardGrove\PrecisionAnalytics\Settings\Options;
use OrchardGrove\PrecisionAnalytics\Tracking\Consent;

defined( 'ABSPATH' ) || exit;

/**
 * Ad-block measurement: what share of readers block ads (and Google's tag),
 * from the site view counter's own sampled beacon — no extra request to
 * this site. With counter.adblock on, the 1 in N views the counter samples
 * run a few checks in the reader's browser first and send what they found
 * as `ab`, a set of the flags below (Endpoint tallies it per day and device
 * in AdBlockStore; Reports → Ad blocking shows the shares).
 *
 * The checks (see script()):
 *   • DECOY — a bait element carrying class names that generic
 *     element-hiding rules in EasyList and AdGuard Base hide, read back
 *     after DECOY_MS (blockers add those rules lazily): hidden means a
 *     blocker that filters page elements.
 *   • REQUEST — a request to an ad script that EasyList and AdGuard Base
 *     block with no exception (AD_PROBE): refused before the beacon goes
 *     means a blocker that filters requests (or a strict browser setting, or
 *     a DNS blocker). Still pending counts as not blocked.
 *   • REQUEST2 — the same for a second ad script on another ad host
 *     (AD_PROBE_2), one that browsers' own built-in ad blocking refuses too:
 *     Brave's standard Shields answer AD_PROBE (anti-adblock scripts look for
 *     it, so Brave lets it through) and leave the decoy alone, but refuse
 *     this one. Checked in fresh profiles by
 *     tests/e2e/adblock/fresh-browsers.mjs (clean Chrome and Edge answer it).
 *   • BRAVE — the Brave browser, whose Shields may leave a first-party
 *     decoy alone.
 *   • GA_CHECKED / GA_BLOCKED — the page has Google's tag, asked for again:
 *     refused before the beacon goes is tracker blocking, views GA4 never
 *     sees. Still pending counts as not blocked.
 *   • COOKIE — the reader has the cookie named under Settings (members, say),
 *     to compare them with everyone else: read as the checks start and again
 *     as the beacon goes, so a cookie another script sets during the view
 *     counts if it is there by then (a later one shows from the next view).
 *
 * The beacon waits up to WAIT_MS for the checks, and goes exactly once. A
 * reader who leaves before the bait is read (DECOY_MS) is still counted as a
 * view, but without `ab`; one who leaves after it sends what has settled,
 * as at WAIT_MS (a check still pending is not blocked). A blocker's refused
 * requests settle at once while allowed ones wait for the network, so
 * treating every reader who stays past the bait alike keeps slow readers
 * who don't block in the figures.
 *
 * The beacon also carries `av` (VERSION), the version of these checks. A
 * view without `ab`, or whose `av` isn't this VERSION (a page cached
 * before the checks changed), is tallied as UNCHECKED — the report shows
 * how many sampled views were checked, and leaves the rest out of the
 * shares. UNCHECKED is only ever written by Endpoint; a beacon can't send it
 * (isValid() accepts 0–ALL).
 *
 * The bait classes can be changed with the
 * `precision_analytics/adblock_bait_classes` filter (decoyClasses()), for
 * when blockers stop hiding the defaults; an empty list turns the bait off
 * and leaves the request checks. The report warns when the bait seems to
 * have stopped working (AdBlockReport::baitFading()).
 *
 * Kept in step with tests/e2e/adblock/filterlists.py, which checks the bait
 * classes and the probe against the filter lists blockers ship. The inline
 * script must never contain "adsbygoogle": a blocker's anti-adblock rule
 * aborts any inline script with that text that creates an element.
 */
final class AdBlock {

	public const DECOY      = 1;
	public const REQUEST    = 2;
	public const BRAVE      = 4;
	public const GA_CHECKED = 8;
	public const GA_BLOCKED = 16;
	public const COOKIE     = 32;
	public const REQUEST2   = 64;

	/** Every flag set. */
	public const ALL = 127;

	/**
	 * Not a flag the beacon sends: what the endpoint records, on its own, for
	 * a counted view whose checks didn't finish (the reader left before the
	 * bait was read), didn't run (a page cached before the measurement was on)
	 * or ran in another version of them (a page cached before an update). The
	 * report keeps these out of every share and says how many there were.
	 */
	public const UNCHECKED = 128;

	/**
	 * The checks' version, sent with every beacon as `av`. Bump it whenever
	 * script() changes what it measures: views from pages still running
	 * another version count as not checked, so a day's figures never blend
	 * two versions of the checks.
	 */
	public const VERSION = 1;

	/** Google's tag's script element ids (Tracking\Gtag::SCRIPT_ID / GTM_SCRIPT_ID; here too, so a mid-upload mix still runs). */
	private const GTAG_ID = 'precision-analytics-gtag-js';
	private const GTM_ID  = 'precision-analytics-gtm-js';

	public const DESKTOP = 0;
	public const PHONE   = 1;
	public const TABLET  = 2;

	/**
	 * Hidden by an exact generic rule (##.name) in both EasyList and AdGuard
	 * Base, and named nowhere else in the common lists (so no exception
	 * un-hides them). The classic bait names (pub_300x250, textAd, adsbox…)
	 * are no longer hidden generically. A site can change them with the
	 * precision_analytics/adblock_bait_classes filter (decoyClasses()).
	 */
	public const DECOY_CLASSES = [ 'Banner300x250', 'Ad728x90', 'AdvertisementTop', 'ad--300x250', 'SponsoredLinksPanel', 'AdsBoxTop', 'AdBox728' ];

	/** Blocked by EasyList and AdGuard Base; no exception list (Acceptable Ads included) lets it through. */
	public const AD_PROBE = 'https://pagead2.googlesyndication.com/pagead/show_ads.js';

	/**
	 * Blocked by EasyList and AdGuard Base (a rule for the whole host), no
	 * exception lets it through, and Brave's standard Shields refuse it too.
	 */
	public const AD_PROBE_2 = 'https://tpc.googlesyndication.com/sodar/sodar2.js';

	/** When the decoy is read back (ms). */
	public const DECOY_MS = 1200;

	/** The longest the beacon waits for the checks (ms). */
	public const WAIT_MS = 2500;

	/**
	 * A flag set the beacon may send: whole, 0–127, and Google's tag blocked
	 * only where it was checked.
	 */
	public static function isValid( mixed $flags ): bool {
		return is_int( $flags ) && $flags >= 0 && $flags <= self::ALL
			&& ( 0 === ( $flags & self::GA_BLOCKED ) || 0 !== ( $flags & self::GA_CHECKED ) );
	}

	/** DESKTOP, PHONE or TABLET, from the user agent (an iPad asking for desktop sites says it is a Mac). */
	public static function device( string $ua ): int {
		if ( preg_match( '/iPad|Tablet|Kindle|Silk|PlayBook|Nexus (7|9|10)|SM-T\d|Android(?!.*Mobile)/i', $ua ) ) {
			return self::TABLET;
		}
		return preg_match( '/Mobi|iPhone|iPod|Android|Windows Phone|BlackBerry|BB10|Opera Mini|IEMobile/i', $ua ) ? self::PHONE : self::DESKTOP;
	}

	/**
	 * Whether a beacon's `av` is this version of the checks (a JSON number).
	 */
	public static function isCurrent( mixed $version ): bool {
		return self::VERSION === $version;
	}

	/**
	 * The bait element's class names: DECOY_CLASSES unless filtered, each a
	 * plain CSS class name (others are dropped). An empty list leaves the
	 * bait check out; a filter that returns something other than a list
	 * gets the default.
	 *
	 * @return string[]
	 */
	public static function decoyClasses(): array {
		/**
		 * The class names the ad-block check's bait element carries: names
		 * the filter lists' generic element-hiding rules hide, so a blocker
		 * hides the bait. If the report says the bait may have stopped
		 * working, check the lists and give it names they still hide; []
		 * turns the bait check off.
		 *
		 * @param string[] $classes Default: AdBlock::DECOY_CLASSES.
		 */
		$classes = apply_filters( 'precision_analytics/adblock_bait_classes', self::DECOY_CLASSES );
		$out     = [];
		foreach ( is_array( $classes ) ? $classes : self::DECOY_CLASSES as $class ) { // Not a list is a mistake: the default.
			if ( is_string( $class ) && preg_match( '/^-?[A-Za-z_][A-Za-z0-9_-]{0,63}$/', $class ) ) {
				$out[] = $class;
			}
		}
		return array_slice( array_values( array_unique( $out ) ), 0, 20 );
	}

	/** The ad request the check makes ('' leaves that check out). */
	public static function probeUrl(): string {
		/**
		 * The URL the ad-block check requests (HEAD, no cookies) to see
		 * whether ad requests are refused. Pick one the common filter lists
		 * block with no exception for your site; '' turns the check off.
		 *
		 * @param string $url Default: AdBlock::AD_PROBE.
		 */
		$url = trim( (string) apply_filters( 'precision_analytics/adblock_probe_url', self::AD_PROBE ) );
		return preg_match( '#^https?://[^\s"<>]+$#i', $url ) ? $url : '';
	}

	/** The second ad request the check makes ('' leaves that check out). */
	public static function probe2Url(): string {
		/**
		 * The second URL the ad-block check requests (HEAD, no cookies):
		 * one browsers' built-in ad blocking refuses as well as the filter
		 * lists, so a browser that blocks ads without filtering the first
		 * request still counts. '' turns this check off.
		 *
		 * @param string $url Default: AdBlock::AD_PROBE_2.
		 */
		$url = trim( (string) apply_filters( 'precision_analytics/adblock_probe2_url', self::AD_PROBE_2 ) );
		return preg_match( '#^https?://[^\s"<>]+$#i', $url ) ? $url : '';
	}

	/**
	 * What the counter's script needs for the checks, or null with the
	 * measurement off.
	 *
	 * @return array{probe:string,probe2:string,cookie:string,bait:string[]}|null
	 */
	public static function config( Options $options ): ?array {
		if ( ! $options->bool( 'counter.adblock' ) ) {
			return null;
		}
		$google = ! self::waitsForConsent( $options );
		return [
			'probe'  => $google ? self::probeUrl() : '',
			'probe2' => $google ? self::probe2Url() : '',
			'cookie' => trim( $options->str( 'counter.adblock_cookie' ) ),
			'bait'   => self::decoyClasses(),
		];
	}

	/**
	 * Whether "Load Google's tag only after consent" is on: nothing may then
	 * reach Google before the visitor accepts, so the checks leave out the
	 * two requests to Google's ad servers (the bait and the rest stay in this
	 * page; Google's tag is checked only once it has loaded).
	 */
	public static function waitsForConsent( Options $options ): bool {
		return method_exists( Consent::class, 'untilGranted' ) // Absent while an upload is still copying files.
			&& ( new Consent( $options ) )->untilGranted();
	}

	/**
	 * The checks, as a JavaScript function (pure; run in tests against a
	 * fake browser): called with the beacon's body and a sender, it stamps
	 * the body with the checks' version (`av`), sets up the leave-early
	 * fallback, runs every check in its own try, and sends the body once —
	 * with `ab` when the checks finished, WAIT_MS passed or the page was
	 * hidden after the bait was read; without it when the page was hidden
	 * before that.
	 *
	 * @param array{probe?:string,probe2?:string,cookie?:string,bait?:string[]} $config
	 */
	public static function script( array $config ): string {
		$probe  = (string) ( $config['probe'] ?? '' );
		$probe2 = (string) ( $config['probe2'] ?? '' );
		$cookie = (string) ( $config['cookie'] ?? '' );
		$bait   = array_key_exists( 'bait', $config ) ? (array) $config['bait'] : self::DECOY_CLASSES;
		$fetch  = '{method:"HEAD",mode:"no-cors",credentials:"omit",cache:"no-store"}';
		return '(function(b,go){b.av=' . self::VERSION . ';var D=document,ab=0,sent=0,left=1,rd=0,P=' . self::js( $probe ) . ',P2=' . self::js( $probe2 ) . ',C=' . self::js( $cookie ) . ';'
			// A cookie whose name (and value, if given) starts with C: read as the checks start and again as the
			// beacon goes, so one another script sets during the view (a membership callback, say) still counts.
			. 'function ck(){try{if(C&&("; "+D.cookie).indexOf("; "+C)>=0)ab|=' . self::COOKIE . ';}catch(z){}}'
			. 'function fin(full){if(sent)return;sent=1;if(full){ck();b.ab=ab;}try{D.removeEventListener("visibilitychange",vis);window.removeEventListener("pagehide",bye);}catch(z){}go(b);}'
			// Leaving before the bait is read sends no `ab`; after it, what has settled, as at the deadline. A
			// blocker's refused requests settle at once and an allowed one waits for the network, so dropping
			// every early leaver alike keeps slow readers who don't block from falling out of the figures.
			. 'function bye(){fin(rd);}'
			. 'function vis(){if(D.visibilityState==="hidden")bye();}'
			. 'function done(){if(--left<=0)fin(1);}'
			. 'try{D.addEventListener("visibilitychange",vis);window.addEventListener("pagehide",bye);}catch(z){}'
			. 'setTimeout(function(){fin(1);},' . self::WAIT_MS . ');'
			// The decoy: inline display:block, so only a !important rule (a blocker's) hides it. No bait classes: no bait.
			. ( $bait
				? 'try{var x=D.createElement("div");x.className=' . self::js( implode( ' ', $bait ) ) . ';'
				. 'x.setAttribute("style","display:block;position:absolute;left:-9999px;top:-9999px;width:1px;height:1px");'
				. '(D.body||D.documentElement).appendChild(x);left++;'
				. 'setTimeout(function(){try{if(x.isConnected===false||getComputedStyle(x).display==="none"||!x.offsetHeight)ab|=' . self::DECOY . ';if(x.parentNode)x.parentNode.removeChild(x);}catch(z){}rd=1;done();},' . self::DECOY_MS . ');}catch(z){rd=1;}'
				: 'rd=1;' )
			. 'try{if(P){var q=fetch(P,' . $fetch . ');left++;q.then(done,function(){ab|=' . self::REQUEST . ';done();});}}catch(z){}'
			. 'try{if(P2){var q2=fetch(P2,' . $fetch . ');left++;q2.then(done,function(){ab|=' . self::REQUEST2 . ';done();});}}catch(z){}'
			. 'try{var nb=navigator.brave;if(nb&&nb.isBrave){var y=nb.isBrave();left++;y.then(function(v){if(v)ab|=' . self::BRAVE . ';done();},done);}}catch(z){}'
			// Google's tag counts as checked once asked for: still pending when the beacon goes is not blocked, like the ad requests.
			// Found by its id first, so it's checked wherever it loads from (a gateway path on this site, say).
			. 'try{var g=D.getElementById("' . self::GTAG_ID . '")||D.getElementById("' . self::GTM_ID . '")||D.querySelector(\'script[src*="googletagmanager.com/"]\');if(g&&g.src){var t=fetch(g.src,' . $fetch . ');left++;ab|=' . self::GA_CHECKED . ';'
			. 't.then(done,function(){ab|=' . self::GA_BLOCKED . ';done();});}}catch(z){}'
			. 'ck();done();})';
	}

	/**
	 * A JavaScript string literal that never spells "adsbygoogle" (a
	 * blocker's rule aborts inline scripts containing it): its b is escaped.
	 */
	private static function js( string $value ): string {
		return (string) preg_replace_callback(
			'/(ads)(b)(ygoogle)/i',
			static fn( array $m ): string => $m[1] . sprintf( '%su%04x', chr( 92 ), ord( $m[2] ) ) . $m[3],
			(string) wp_json_encode( $value )
		);
	}
}
