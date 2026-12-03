<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Clicks;

use OrchardGrove\PrecisionAnalytics\Counter\AdBlock;
use OrchardGrove\PrecisionAnalytics\Counter\AdBlockStore;
use OrchardGrove\PrecisionAnalytics\Counter\Counter;
use OrchardGrove\PrecisionAnalytics\Counter\Store as CounterStore;
use OrchardGrove\PrecisionAnalytics\Settings\Options;
use OrchardGrove\PrecisionAnalytics\Support\ClientIp;
use OrchardGrove\PrecisionAnalytics\Support\FrontScripts;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * The click-beacon endpoint: POST /wp-json/precision-analytics/v1/c
 *
 * Deliberately NOT admin-ajax: some managed hosts cache anonymous
 * admin-ajax POSTs (keyed by body) for ~15 minutes, which would swallow most
 * clicks. Every response carries `X-Accel-Expires: 0` + `no-store` on a 200
 * (some front caches strip X-Accel-Expires from non-200s), and the beacon
 * body carries a random nonce so no two requests share a cache key.
 *
 * The response never reveals whether a click counted: it is always a 200,
 * and the `X-PA-Click` header reads "ok" unless debugging is on (see
 * reasonHeader()), when it carries the reason for diagnosing a deployment.
 *
 * Counting rules — each is a guard against inflated sponsor numbers:
 *   • the beacon must come from a page on this site (fromThisSite());
 *   • the post must be published and in Scope;
 *   • the URL must be one of that post's tracked links (Links::isTrackedIn);
 *   • obvious bots are ignored by user agent;
 *   • one visitor (IP + browser) clicking the same link again within
 *     DEDUPE_SECONDS counts once, and is capped per hour;
 *   • one NETWORK (IPv4 address, or IPv6 /64) is capped per link and per
 *     hour regardless of the browser it claims to be — the user agent is
 *     the client's to choose, so it can't be the only identity. When the
 *     address can't tell visitors apart (private, reserved, or a Cloudflare
 *     edge that sent no visitor header — see ClientIp), those caps fall back
 *     to the visitor, so one proxy address doesn't throttle every reader
 *     behind it. Cloudflare Worker requests (from Cloudflare addresses, as
 *     their own client) are capped as one network like any other.
 * Identities are salted hashes held only in short-lived cache entries; no
 * IP is ever written to the clicks table.
 *
 * The same endpoint takes sampled VIEW beacons ({p, v:1, r}): the page sends
 * one for 1 in r views of a tracked post. Each counts as the LOWER of r and
 * the current setting, so a page cached before the setting changed can't be
 * over-weighted and a client can't claim more. Views pass the same site /
 * post / scope / bot checks and are capped per network. Not deduplicated:
 * views are page views.
 *
 * And the site view counter's beacons ({p, pv:1, r}; see Counter): 1 in r
 * views of ANY published post of a counted type, weighted the same way
 * (countWeight()), with the same site and bot checks and their own
 * per-network caps — overall, and per post, so one network can't pile a
 * post's figure up. They are taken whenever the counter is on, even with
 * click tracking off. A counted one may carry `ab`, the reader's ad-block
 * checks (see AdBlock), tallied when that measurement is on.
 */
final class Endpoint {

	public const NS    = 'precision-analytics/v1';
	public const ROUTE = '/c';

	public const DEDUPE_SECONDS = 1800;
	public const RATE_WINDOW    = 3600;
	public const MAX_VIEW_RATE  = 1000; // Largest "1 in N" the setting accepts.

	/** Default caps (filter: precision_analytics/clicks_limits). */
	public const LIMITS = [
		'visitor_clicks'  => 30,  // Counted clicks per visitor (IP + browser) per RATE_WINDOW.
		'net_link_clicks' => 10,  // Counted clicks on one link of one post per network per DEDUPE_SECONDS.
		'net_clicks'      => 60,  // Counted clicks per network per RATE_WINDOW.
		'net_views'       => 300, // Sampled view beacons per network per RATE_WINDOW.
		'net_counts'      => 300, // Site view counter beacons per network per RATE_WINDOW.
		'net_post_counts' => 3,   // Site view counter beacons for ONE post per network per RATE_WINDOW.
	];

	private const BOT_UA = '/bot|crawl|spider|slurp|headless|lighthouse|pagespeed|preview|facebookexternalhit|embedly|curl|wget|python|httpclient|okhttp|java\/|go-http|axios|node-fetch|scrapy|phantom|selenium|puppeteer|playwright/i';

	public function __construct(
		private Options $options,
		private Scope $scope,
		private Links $links
	) {}

	public function register(): void {
		add_action( 'rest_api_init', [ $this, 'route' ] );
		add_filter( 'rest_exposed_cors_headers', [ self::class, 'exposeHeaders' ] );
	}

	/**
	 * Let a cross-origin reader see this route's headers — the Settings
	 * check reads X-PA-Click from the REST URL, which is on the home URL's
	 * origin, and the admin may be on another (www vs bare, http vs https).
	 *
	 * @param string[] $headers
	 * @return string[]
	 */
	public static function exposeHeaders( $headers ): array {
		return array_values( array_unique( array_merge( (array) $headers, [ 'X-PA-Click', 'X-PA-Client' ] ) ) );
	}

	public function route(): void {
		register_rest_route(
			self::NS,
			self::ROUTE,
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'handle' ],
				'permission_callback' => '__return_true', // Public beacon; every input is validated below.
			]
		);
	}

	public static function url(): string {
		return rest_url( self::NS . self::ROUTE );
	}

	public function handle( WP_REST_Request $request ): WP_REST_Response {
		$payload = json_decode( (string) $request->get_body(), true );
		$payload = is_array( $payload ) ? $payload : [];

		// Reachability probe from the settings screen — never counted.
		if ( ! empty( $payload['probe'] ) ) {
			// Tells the settings screen whether this server can tell visitors apart.
			return self::respond( 'probe', [ 'X-PA-Client' => ClientIp::sharedRequest() ? 'shared' : 'direct' ] );
		}

		if ( ! self::fromThisSite( (string) $request->get_header( 'sec_fetch_site' ), (string) $request->get_header( 'origin' ), self::siteHosts() ) ) {
			return self::respond( 'cross-origin' );
		}

		$ua   = (string) $request->get_header( 'user_agent' );
		$post = get_post( (int) ( $payload['p'] ?? 0 ) );
		$post = $post instanceof WP_Post ? $post : null;
		$ip   = ClientIp::get();
		$net  = ClientIp::isShared( $ip ) || ClientIp::edgeWithoutVisitor( $ip ) ? 'visitor|' . $ip . '|' . $ua : self::networkKey( $ip );

		if ( self::isCount( $payload ) ) {
			return self::respond( $this->recordCount( $payload, $post, $ua, $net, $ip ) );
		}
		return self::respond( self::isView( $payload ) ? $this->recordView( $payload, $post, $ua, $net ) : $this->recordClick( $payload, $post, $ua, $net, $ip ) );
	}

	/** @param array<string,mixed> $payload */
	private function recordClick( array $payload, ?WP_Post $post, string $ua, string $net, string $ip ): string {
		$reason = $this->evaluate( $payload, $post, $ua );
		if ( 'ok' !== $reason ) {
			return $reason;
		}

		$post_id = (int) $payload['p'];
		$url     = Links::normalize( (string) $payload['u'] );
		$limits  = self::limits();

		// Network caps are only READ first, so once a network is over them it
		// can't create any more cache entries, whatever browser it claims.
		$net_key  = self::key( 'pa_nc_', $net );
		$link_key = self::key( 'pa_nl_', $net . '|' . $post_id . '|' . $url );
		if ( self::peek( $net_key ) >= $limits['net_clicks'] || self::peek( $link_key ) >= $limits['net_link_clicks'] ) {
			return 'rate-limited';
		}

		$visitor = $ip . '|' . $ua;
		if ( ! self::claim( self::key( 'pa_ck_', $visitor . '|' . $post_id . '|' . $url ), self::DEDUPE_SECONDS ) ) {
			return 'duplicate';
		}
		if ( self::bump( self::key( 'pa_cr_', $visitor ), self::RATE_WINDOW ) > $limits['visitor_clicks'] ) {
			return 'rate-limited';
		}
		self::bump( $link_key, self::DEDUPE_SECONDS );
		self::bump( $net_key, self::RATE_WINDOW );

		$day      = wp_date( 'Y-m-d' );
		$args     = [ $day, $post_id, $url, (string) Links::host( $url ) ];
		$recorded = Store::increment( ...$args );
		if ( ! $recorded && Store::repair() ) {
			$recorded = Store::increment( ...$args ); // Table was missing; created it, so retry once.
		}
		if ( $recorded && $this->viewRate() >= 1 ) {
			// Views were being counted for this post today: its clicks belong
			// in the CTR numerator (see Store::markViewDay()).
			Store::markViewDay( $day, $post_id );
		}
		return $recorded ? 'counted' : 'error:db';
	}

	/** @param array<string,mixed> $payload */
	private function recordView( array $payload, ?WP_Post $post, string $ua, string $net ): string {
		$reason = $this->evaluateView( $payload, $post, $ua );
		if ( 'ok' !== $reason ) {
			return $reason;
		}

		$net_key = self::key( 'pa_nv_', $net );
		if ( self::peek( $net_key ) >= self::limits()['net_views'] ) {
			return 'rate-limited';
		}
		self::bump( $net_key, self::RATE_WINDOW );

		$args     = [ wp_date( 'Y-m-d' ), (int) $payload['p'], $this->viewWeight( (int) $payload['r'] ) ];
		$recorded = Store::addView( ...$args );
		if ( ! $recorded && Store::repair() ) {
			$recorded = Store::addView( ...$args );
		}
		return $recorded ? 'viewed' : 'error:db';
	}

	/** @param array<string,mixed> $payload */
	private function recordCount( array $payload, ?WP_Post $post, string $ua, string $net, string $ip ): string {
		$reason = $this->evaluateCount( $payload, $post, $ua );
		if ( 'ok' !== $reason ) {
			return $reason;
		}

		// Each beacon is worth up to the sampling rate in views, so besides the
		// overall cap one network may add only a few to any one post an hour —
		// a reader rarely sends more than one sampled beacon for an article.
		// Bumped first and checked after, so a burst of concurrent beacons from
		// one network can't all slip under a cap.
		$limits   = self::limits();
		$post_id  = (int) $payload['p'];
		$hour     = CounterStore::hourOf( time() );
		$net_key  = self::key( 'pa_nt_', $net );
		$post_key = self::key( 'pa_ntp_', $net . '|' . $post_id );
		if ( self::peek( $net_key ) >= $limits['net_counts'] || self::bump( $post_key, self::RATE_WINDOW ) > $limits['net_post_counts'] ) {
			return 'rate-limited';
		}
		if ( self::bump( $net_key, self::RATE_WINDOW ) > $limits['net_counts'] ) {
			return 'rate-limited';
		}

		// The first beacon this hour for this post from its address block (an
		// IPv4 /24, an IPv6 /48) counts a new network — the breadth trending
		// rests on, so many beacons from one block can't make a story popular.
		// When this server can't tell visitors apart, every beacon counts as one.
		$shared  = ClientIp::isShared( $ip ) || ClientIp::edgeWithoutVisitor( $ip );
		$new_net = $shared || self::claim( self::key( 'pa_ntn_', self::block( $ip ) . '|' . $post_id . '|' . $hour ), 3900 );

		$args     = [ $hour, $post_id, $this->countWeight( (int) $payload['r'] ), $new_net ];
		$recorded = CounterStore::add( ...$args );
		if ( ! $recorded && CounterStore::repair() ) {
			$recorded = CounterStore::add( ...$args );
		}
		if ( $recorded ) {
			$this->tallyAdBlock( $payload, $ua );
			self::tallyScripts( $payload, $hour );
		}
		return $recorded ? 'counted-view' : 'error:db';
	}

	/**
	 * A counted view's ad-block checks (its `ab`; see AdBlock), when the
	 * measurement is on: a valid set from this version of the checks (its
	 * `av`), or else AdBlock::UNCHECKED — the reader left before the bait was
	 * read, or the page was cached before the measurement was on or before an
	 * update changed the checks. Only views the counter took, so its caps
	 * hold here too.
	 *
	 * @param array<string,mixed> $payload
	 */
	private function tallyAdBlock( array $payload, string $ua ): void {
		if ( ! $this->options->bool( 'counter.adblock' ) || ! class_exists( AdBlockStore::class ) || ! class_exists( AdBlock::class ) ) {
			return;
		}
		$checked = array_key_exists( 'ab', $payload ) && AdBlock::isValid( $payload['ab'] );
		if ( defined( AdBlock::class . '::UNCHECKED' ) ) {
			$flags = $checked && AdBlock::isCurrent( $payload['av'] ?? null ) ? (int) $payload['ab'] : AdBlock::UNCHECKED;
		} elseif ( $checked ) {
			$flags = (int) $payload['ab']; // An older AdBlock, while an upload is still copying files.
		} else {
			return;
		}
		$args = [ wp_date( 'Y-m-d' ), AdBlock::device( $ua ), $flags ];
		if ( ! AdBlockStore::record( ...$args ) && AdBlockStore::repair() ) {
			AdBlockStore::record( ...$args ); // Table was missing; created it, so retry once.
		}
	}

	/**
	 * While the purge notice shows (see FrontScripts), count this hour's
	 * counted views by whether their page runs this version of the scripts
	 * (the beacon's `sv`) or an older one, cached before the update.
	 *
	 * @param array<string,mixed> $payload
	 */
	private static function tallyScripts( array $payload, int $hour ): void {
		if ( class_exists( FrontScripts::class ) && FrontScripts::since() > 0 ) {
			self::bump( 'pa_sv_' . $hour . ( FrontScripts::isCurrent( $payload['sv'] ?? null ) ? '_new' : '_old' ), 3 * 3600 );
		}
	}

	/**
	 * The counted views of the hour starting at $hour, by the scripts their
	 * page ran — while the purge notice shows (see tallyScripts()).
	 *
	 * @return array{current:int,older:int}
	 */
	public static function scriptsMix( int $hour ): array {
		return [ 'current' => self::peek( 'pa_sv_' . $hour . '_new' ), 'older' => self::peek( 'pa_sv_' . $hour . '_old' ) ];
	}

	/**
	 * A site view counter beacon is {p, pv, r} with no URL.
	 *
	 * @param array<string,mixed> $payload
	 */
	public static function isCount( array $payload ): bool {
		return ! empty( $payload['pv'] ) && ! isset( $payload['u'] );
	}

	/** What one counter beacon counts as: as viewWeight(), against the counter's rate. */
	public function countWeight( int $page_rate ): int {
		return max( 1, min( $page_rate, Counter::rate( $this->options ) ) );
	}

	/**
	 * Pure validation of a site view counter beacon (unit-tested): r as for
	 * views; the post must be published and of a counted type.
	 *
	 * @param array<string,mixed> $payload
	 */
	public function evaluateCount( array $payload, ?WP_Post $post, string $ua ): string {
		if ( ! $this->options->bool( 'counter.enabled' ) ) {
			return 'disabled';
		}
		$rate = $payload['r'] ?? null;
		if ( ! isset( $payload['p'] ) || ! is_scalar( $payload['p'] ) || ! is_int( $rate ) || $rate < 1 || $rate > Counter::MAX_RATE ) {
			return 'invalid';
		}
		$reason = $this->checkVisitor( $payload, $post, $ua );
		if ( 'ok' !== $reason ) {
			return $reason;
		}
		if ( 'publish' !== $post->post_status || ! in_array( $post->post_type, Counter::postTypes(), true ) ) {
			return 'not-counted';
		}
		return 'ok';
	}

	/**
	 * A view beacon is {p, v, r} with no URL.
	 *
	 * @param array<string,mixed> $payload
	 */
	public static function isView( array $payload ): bool {
		return ! empty( $payload['v'] ) && ! isset( $payload['u'] );
	}

	/** The "1 in N" view sampling rate setting. 0 = views are not counted. */
	public function viewRate(): int {
		return max( 0, min( self::MAX_VIEW_RATE, $this->options->int( 'clicks.view_sample', 10 ) ) );
	}

	/**
	 * What one sampled view counts as: the rate the page sampled at, but
	 * never more than the current setting. A page cached before the setting
	 * was raised still samples every view, so it must count each as 1, not
	 * as the new N; a client claiming a bigger r gets the setting, no more.
	 * After a decrease, stale pages undercount until they are re-cached —
	 * the safe direction for sponsor numbers.
	 */
	public function viewWeight( int $page_rate ): int {
		return max( 1, min( $page_rate, $this->viewRate() ) );
	}

	/**
	 * Pure validation of a click (unit-tested). Returns 'ok' or the
	 * rejection reason.
	 *
	 * @param array<string,mixed> $payload
	 */
	public function evaluate( array $payload, ?WP_Post $post, string $ua ): string {
		if ( ! $this->options->bool( 'clicks.enabled' ) ) {
			return 'disabled';
		}
		if ( ! isset( $payload['p'], $payload['u'] ) || ! is_scalar( $payload['p'] ) || ! is_string( $payload['u'] ) ) {
			return 'invalid';
		}
		$reason = $this->checkPost( $payload, $post, $ua );
		if ( 'ok' !== $reason ) {
			return $reason;
		}
		if ( ! $this->links->isTrackedIn( $payload['u'], $post ) ) {
			return 'untracked-link';
		}
		return 'ok';
	}

	/**
	 * Pure validation of a view (unit-tested). r is the page's sampling rate
	 * and must be a whole number from 1 to MAX_VIEW_RATE.
	 *
	 * @param array<string,mixed> $payload
	 */
	public function evaluateView( array $payload, ?WP_Post $post, string $ua ): string {
		if ( ! $this->options->bool( 'clicks.enabled' ) ) {
			return 'disabled';
		}
		if ( $this->viewRate() < 1 ) {
			return 'views-off';
		}
		$rate = $payload['r'] ?? null;
		if ( ! isset( $payload['p'] ) || ! is_scalar( $payload['p'] ) || ! is_int( $rate ) || $rate < 1 || $rate > self::MAX_VIEW_RATE ) {
			return 'invalid';
		}
		return $this->checkPost( $payload, $post, $ua );
	}

	/**
	 * Checks shared by every beacon: a real browser, a real post.
	 *
	 * @param array<string,mixed> $payload
	 */
	private function checkVisitor( array $payload, ?WP_Post $post, string $ua ): string {
		if ( '' === trim( $ua ) || preg_match( self::BOT_UA, $ua ) ) {
			return 'bot';
		}
		if ( null === $post || (int) $post->ID !== (int) $payload['p'] ) {
			return 'no-post';
		}
		return 'ok';
	}

	/**
	 * Checks shared by clicks and views: a real browser, a real post, in scope.
	 *
	 * @param array<string,mixed> $payload
	 */
	private function checkPost( array $payload, ?WP_Post $post, string $ua ): string {
		$reason = $this->checkVisitor( $payload, $post, $ua );
		if ( 'ok' !== $reason ) {
			return $reason;
		}
		if ( ! $this->scope->matches( $post ) ) {
			return 'out-of-scope';
		}
		return 'ok';
	}

	/**
	 * Did a page on this site send the beacon? Browsers set Sec-Fetch-Site
	 * and Origin themselves and a page's scripts can't change them, so a
	 * beacon fired from ANOTHER site's page — which would turn that site's
	 * visitors into real-looking click sources — is refused. Only positive
	 * evidence of another site refuses: no headers (old browsers, privacy
	 * tools) is allowed, and so is "Origin: null", which a page sends for its
	 * own beacons under Referrer-Policy: no-referrer. Non-browser clients can
	 * forge these headers; the network caps are the guard against those.
	 *
	 * @param string[] $hosts This site's hosts, in Links::host() form.
	 */
	public static function fromThisSite( string $fetch_site, string $origin, array $hosts ): bool {
		$fetch_site = strtolower( trim( $fetch_site ) );
		if ( '' !== $fetch_site ) {
			return 'cross-site' !== $fetch_site;
		}
		$origin = trim( $origin );
		if ( '' === $origin || 'null' === strtolower( $origin ) ) {
			return true;
		}
		$host = Links::host( $origin );
		if ( null === $host ) {
			return false;
		}
		foreach ( $hosts as $site ) {
			if ( Links::sameSite( $host, $site ) ) {
				return true;
			}
		}
		return false;
	}

	/** @return string[] */
	private static function siteHosts(): array {
		return array_values( array_unique( array_filter( [ Links::host( (string) home_url( '/' ) ), Links::host( (string) site_url( '/' ) ) ] ) ) );
	}

	/**
	 * The client's network for the caps: an IPv4 address as is, an IPv6
	 * address truncated to its /64 (one household or device range — the
	 * rest of the address is the client's to rotate).
	 */
	public static function networkKey( string $ip ): string {
		if ( false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			$packed = inet_pton( $ip );
			if ( false !== $packed ) {
				return bin2hex( substr( $packed, 0, 8 ) ) . '/64';
			}
		}
		return $ip;
	}

	/**
	 * The address block a visitor's network belongs to, for counting distinct
	 * networks: an IPv4 /24 or an IPv6 /48 (one household, office or ISP
	 * customer — wide enough that a rented block is still one network).
	 */
	public static function block( string $ip ): string {
		if ( false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			return implode( '.', array_slice( explode( '.', $ip ), 0, 3 ) ) . '.0/24';
		}
		$packed = false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ? inet_pton( $ip ) : false;
		return false !== $packed ? bin2hex( substr( $packed, 0, 6 ) ) . '/48' : $ip;
	}

	/** @return array{visitor_clicks:int,net_link_clicks:int,net_clicks:int,net_views:int,net_counts:int,net_post_counts:int} */
	public static function limits(): array {
		/**
		 * Adjust the counting caps (see Endpoint::LIMITS). Values below 1 are
		 * raised to 1.
		 *
		 * @param array<string,int> $limits
		 */
		$filtered = (array) apply_filters( 'precision_analytics/clicks_limits', self::LIMITS );
		$out      = [];
		foreach ( self::LIMITS as $name => $default ) {
			$out[ $name ] = max( 1, (int) ( $filtered[ $name ] ?? $default ) );
		}
		return $out;
	}

	/**
	 * The X-PA-Click header. A detailed reason would tell an abuser exactly
	 * which requests count, so outside debugging every outcome reads "ok";
	 * "probe" always reads "probe" for the settings screen's check. On with
	 * WP_DEBUG or PRECISION_ANALYTICS_CLICKS_DEBUG, or via the filter.
	 */
	public static function reasonHeader( string $reason ): string {
		if ( 'probe' === $reason ) {
			return 'probe';
		}
		$debug = ( defined( 'WP_DEBUG' ) && WP_DEBUG ) || ( defined( 'PRECISION_ANALYTICS_CLICKS_DEBUG' ) && PRECISION_ANALYTICS_CLICKS_DEBUG );
		/**
		 * Whether X-PA-Click carries the detailed reason.
		 *
		 * @param bool $debug Default: WP_DEBUG or PRECISION_ANALYTICS_CLICKS_DEBUG.
		 */
		return apply_filters( 'precision_analytics/clicks_debug', $debug ) ? $reason : 'ok';
	}

	/** A cache key holding a salted hash — the cache never sees an IP. */
	private static function key( string $prefix, string $identity ): string {
		return $prefix . substr( hash_hmac( 'sha256', $identity, wp_salt( 'nonce' ) ), 0, 32 );
	}

	/** True the first time $key is claimed within $ttl. */
	private static function claim( string $key, int $ttl ): bool {
		if ( wp_using_ext_object_cache() ) {
			return (bool) wp_cache_add( $key, 1, 'precision_analytics', $ttl );
		}
		$name = 'precision_analytics_' . $key;
		if ( false !== get_transient( $name ) ) {
			return false;
		}
		set_transient( $name, 1, $ttl );
		return true;
	}

	/** Current value of a windowed counter (0 if unset). */
	private static function peek( string $key ): int {
		if ( wp_using_ext_object_cache() ) {
			return (int) wp_cache_get( $key, 'precision_analytics' );
		}
		return self::window( get_transient( 'precision_analytics_' . $key ) )['n'];
	}

	/** Increment a windowed counter and return its new value. */
	private static function bump( string $key, int $ttl ): int {
		if ( wp_using_ext_object_cache() ) {
			wp_cache_add( $key, 0, 'precision_analytics', $ttl );
			$value = wp_cache_incr( $key, 1, 'precision_analytics' );
			return false === $value ? 1 : (int) $value;
		}
		// set_transient() restarts the expiry on every write, so the window's end
		// is kept in the value and each write passes only the time left — steady
		// traffic can't keep a counter alive past its window.
		$name   = 'precision_analytics_' . $key;
		$now    = time();
		$window = self::window( get_transient( $name ) );
		if ( 0 === $window['until'] ) {
			$window['until'] = $now + $ttl;
		}
		++$window['n'];
		set_transient( $name, $window, max( 1, $window['until'] - $now ) );
		return $window['n'];
	}

	/**
	 * A transient counter as {n, until}; one past its window (or in an older
	 * format) reads as a fresh, empty window.
	 *
	 * @return array{n:int,until:int}
	 */
	private static function window( mixed $value ): array {
		if ( is_array( $value ) && isset( $value['n'], $value['until'] ) && (int) $value['until'] > time() ) {
			return [ 'n' => (int) $value['n'], 'until' => (int) $value['until'] ];
		}
		return [ 'n' => 0, 'until' => 0 ];
	}

	/** @param array<string,string> $headers Extra response headers. */
	private static function respond( string $reason, array $headers = [] ): WP_REST_Response {
		$response = new WP_REST_Response( [ 'ok' => true ], 200 );
		foreach ( $headers as $name => $value ) {
			$response->header( $name, $value );
		}
		$response->header( 'X-Accel-Expires', '0' );
		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0' );
		$response->header( 'X-PA-Click', self::reasonHeader( $reason ) );
		return $response;
	}
}
