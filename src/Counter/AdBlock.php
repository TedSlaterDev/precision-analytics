<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Counter;

use OrchardGrove\PrecisionAnalytics\Settings\Options;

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
 *   • GA_CHECKED / GA_BLOCKED — the page has Google's tag, and a request to
 *     it was answered or refused: tracker blocking, views GA4 never sees.
 *   • COOKIE — the reader has the cookie named under Settings (members, say),
 *     to compare them with everyone else: read as the checks start and again
 *     as the beacon goes, so a cookie another script sets during the view
 *     counts if it is there by then (a later one shows from the next view).
 *
 * The beacon waits up to WAIT_MS for the checks; a reader who leaves sooner
 * is still counted (the beacon goes at once, without `ab`), exactly once.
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

	public const DESKTOP = 0;
	public const PHONE   = 1;
	public const TABLET  = 2;

	/**
	 * Hidden by an exact generic rule (##.name) in both EasyList and AdGuard
	 * Base, and named nowhere else in the common lists (so no exception
	 * un-hides them). The classic bait names (pub_300x250, textAd, adsbox…)
	 * are no longer hidden generically.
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
	 * @return array{probe:string,probe2:string,cookie:string}|null
	 */
	public static function config( Options $options ): ?array {
		if ( ! $options->bool( 'counter.adblock' ) ) {
			return null;
		}
		return [
			'probe'  => self::probeUrl(),
			'probe2' => self::probe2Url(),
			'cookie' => trim( $options->str( 'counter.adblock_cookie' ) ),
		];
	}

	/**
	 * The checks, as a JavaScript function (pure; run in tests against a
	 * fake browser): called with the beacon's body and a sender, it sets up
	 * the leave-early fallback first, runs every check in its own try, and
	 * sends the body once — with `ab` when the checks finished or WAIT_MS
	 * passed, without it when the page was hidden first.
	 *
	 * @param array{probe?:string,probe2?:string,cookie?:string} $config
	 */
	public static function script( array $config ): string {
		$probe  = (string) ( $config['probe'] ?? '' );
		$probe2 = (string) ( $config['probe2'] ?? '' );
		$cookie = (string) ( $config['cookie'] ?? '' );
		$fetch  = '{method:"HEAD",mode:"no-cors",credentials:"omit",cache:"no-store"}';
		return '(function(b,go){var D=document,ab=0,sent=0,left=1,P=' . self::js( $probe ) . ',P2=' . self::js( $probe2 ) . ',C=' . self::js( $cookie ) . ';'
			// A cookie whose name (and value, if given) starts with C: read as the checks start and again as the
			// beacon goes, so one another script sets during the view (a membership callback, say) still counts.
			. 'function ck(){try{if(C&&("; "+D.cookie).indexOf("; "+C)>=0)ab|=' . self::COOKIE . ';}catch(z){}}'
			. 'function fin(full){if(sent)return;sent=1;if(full){ck();b.ab=ab;}try{D.removeEventListener("visibilitychange",vis);window.removeEventListener("pagehide",bye);}catch(z){}go(b);}'
			. 'function bye(){fin(0);}'
			. 'function vis(){if(D.visibilityState==="hidden")bye();}'
			. 'function done(){if(--left<=0)fin(1);}'
			. 'try{D.addEventListener("visibilitychange",vis);window.addEventListener("pagehide",bye);}catch(z){}'
			. 'setTimeout(function(){fin(1);},' . self::WAIT_MS . ');'
			// The decoy: inline display:block, so only a !important rule (a blocker's) hides it.
			. 'try{var x=D.createElement("div");x.className=' . self::js( implode( ' ', self::DECOY_CLASSES ) ) . ';'
			. 'x.setAttribute("style","display:block;position:absolute;left:-9999px;top:-9999px;width:1px;height:1px");'
			. '(D.body||D.documentElement).appendChild(x);left++;'
			. 'setTimeout(function(){try{if(x.isConnected===false||getComputedStyle(x).display==="none"||!x.offsetHeight)ab|=' . self::DECOY . ';if(x.parentNode)x.parentNode.removeChild(x);}catch(z){}done();},' . self::DECOY_MS . ');}catch(z){}'
			. 'try{if(P){var q=fetch(P,' . $fetch . ');left++;q.then(done,function(){ab|=' . self::REQUEST . ';done();});}}catch(z){}'
			. 'try{if(P2){var q2=fetch(P2,' . $fetch . ');left++;q2.then(done,function(){ab|=' . self::REQUEST2 . ';done();});}}catch(z){}'
			. 'try{var nb=navigator.brave;if(nb&&nb.isBrave){var y=nb.isBrave();left++;y.then(function(v){if(v)ab|=' . self::BRAVE . ';done();},done);}}catch(z){}'
			. 'try{var g=D.querySelector(\'script[src*="googletagmanager.com/"]\');if(g&&g.src){var t=fetch(g.src,' . $fetch . ');left++;'
			. 't.then(function(){ab|=' . self::GA_CHECKED . ';done();},function(){ab|=' . ( self::GA_CHECKED | self::GA_BLOCKED ) . ';done();});}}catch(z){}'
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
