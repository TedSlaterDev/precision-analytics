<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Reader;

use OrchardGrove\PrecisionAnalytics\Clicks\Endpoint;
use OrchardGrove\PrecisionAnalytics\Settings\Options;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * GET /wp-json/precision-analytics/v1/now — what's trending right now, as
 * one site-wide JSON every page shares: the ranked stories (title, link,
 * images), which of them trend, and the "reading now" labels.
 *
 * Built only from stored copies, so it is cheap and never waits on Google.
 * Pages ask for it with a new ?v= each minute, and it may be cached for a
 * minute (Cache-Control + X-Accel-Expires), so the server sees about one
 * request a minute however busy the site is. When the trending copy is late
 * (cron behind) or the readers' copy is stale, that request refreshes them
 * after its response has gone.
 */
final class NowEndpoint {

	public const ROUTE = '/now';

	/** Trending copies older than this are refreshed by a reader's request. */
	public const LATE = 600;

	/** Most lists (?w=) one request may ask for. */
	public const MAX_LISTS = 4;

	public function __construct(
		private Options $options,
		private Trending $trending,
		private Reading $reading
	) {}

	public function register(): void {
		add_action( 'rest_api_init', [ $this, 'route' ] );
	}

	public function route(): void {
		register_rest_route(
			Endpoint::NS,
			self::ROUTE,
			[
				'methods'             => 'GET',
				'callback'            => [ $this, 'handle' ],
				'permission_callback' => '__return_true', // Public: what every reader may see anyway.
			]
		);
	}

	public static function url(): string {
		return rest_url( Endpoint::NS . self::ROUTE );
	}

	/**
	 * With reader features off: the same route, answering every request
	 * with nothing to show, cacheable as ever. Pages cached while the
	 * features were on still ask for /now until they are made again; a
	 * missing route would answer them with an uncached 404, each a full
	 * WordPress request. An empty answer leaves their boxes and badges as
	 * they were printed.
	 */
	public static function routeOff(): void {
		register_rest_route(
			Endpoint::NS,
			self::ROUTE,
			[
				'methods'             => 'GET',
				'callback'            => static fn(): WP_REST_Response => self::respond( self::nothing() ),
				'permission_callback' => '__return_true',
			]
		);
	}

	/**
	 * The JSON with nothing in it: no fresh trending snapshot (at 0), no
	 * lists, no readers — the page script then changes nothing.
	 *
	 * @return array<string,mixed>
	 */
	public static function nothing(): array {
		return [
			'now'        => time(),
			'at'         => 0,
			'items'      => [],
			'trending'   => [],
			'reading'    => (object) [],
			'reading_at' => 0,
			'lists'      => (object) [],
		];
	}

	public function handle( WP_REST_Request $request ): WP_REST_Response {
		$late  = Trending::age() > self::LATE;
		$stale = $this->reading->enabled() && $this->reading->stale();
		if ( $late || $stale ) {
			add_action(
				'shutdown',
				function () use ( $late, $stale ): void {
					self::finishResponse();
					// One at a time, and only if still late once it has the lock: the first
					// requests of a busy minute all arrive before any of them has refreshed.
					// The authors' week is left to cron and settings saves.
					if ( $late && self::lock() ) {
						try {
							if ( Trending::age( null, true ) > self::LATE ) {
								$this->trending->refresh( null, false );
							}
						} finally {
							self::unlock();
						}
					}
					if ( $stale ) {
						$this->reading->refresh(); // Has its own lock, re-check and back-off.
					}
				},
				1000
			);
		}
		// View counts only when a page shows them (?c=1 from its script); a site that shows none doesn't publish them.
		// Authors (?a=1) and dates (?d=1) are on the stories anyway; they come only when asked, to keep the copy small.
		return self::respond(
			$this->payload(
				self::sources( (string) $request->get_param( 'w' ) ),
				'1' === (string) $request->get_param( 'c' ) && Trending::countsShown(),
				'1' === (string) $request->get_param( 'a' ),
				'1' === (string) $request->get_param( 'd' )
			)
		);
	}

	/**
	 * The lists a request asks for (?w=7d.0,24h.2): valid source keys that
	 * pages on this site show (Trending::noteSource()), at most MAX_LISTS —
	 * each is a query, and anyone may ask.
	 *
	 * @return string[]
	 */
	public static function sources( string $raw ): array {
		$out = [];
		foreach ( explode( ',', $raw ) as $key ) {
			$key = trim( $key );
			if ( '' !== $key && 'trending.0' !== $key && null !== Trending::parseKey( $key ) && Trending::sourceInUse( $key ) && ! in_array( $key, $out, true ) ) {
				$out[] = $key;
			}
			if ( count( $out ) >= self::MAX_LISTS ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * The JSON body (pure apart from reading stored copies).
	 *
	 * now is the server's clock, so the page judges ages without trusting the
	 * visitor's. items: the Reader tab's trending list; lists: the others the
	 * page's boxes show, each as far down as pages' boxes reach
	 * (Trending::sourceDepth()). View counts come along when a box shows them
	 * ($counts, ?c=1) or the "show view counts" setting is on; authors with
	 * $authors (?a=1); publication dates with $dates (?d=1).
	 *
	 * @param string[] $sources sources() keys.
	 * @return array{now:int,at:int,items:array<int,array<string,mixed>>,trending:int[],reading:object,reading_at:int,lists:object}
	 */
	public function payload( array $sources = [], bool $counts = false, bool $authors = false, bool $dates = false ): array {
		$snapshot = Trending::snapshot();
		$counts   = $counts || $this->options->bool( 'reader.box_counts' );
		$lists    = [];
		foreach ( $sources as $key ) {
			$lists[ $key ] = self::items( Render::views( $key, false ), $counts, $authors, max( Trending::RANKED, Trending::sourceDepth( $key ) ), $dates );
		}
		return [
			'now'        => time(),
			'at'         => $snapshot['at'],
			'items'      => self::items( Render::views( 'trending.0', false ), $counts, $authors, Trending::RANKED, $dates ),
			'trending'   => $snapshot['trending'],
			'reading'    => (object) $this->reading->labels( $snapshot['trending'] ),
			'reading_at' => Reading::at(),
			'lists'      => (object) $lists,
		];
	}

	/**
	 * A list's stories as the page script uses them (at most $limit).
	 *
	 * @param array<int,int> $views post ID => views.
	 * @return array<int,array<string,mixed>>
	 */
	private static function items( array $views, bool $counts, bool $authors = false, int $limit = Trending::RANKED, bool $dates = false ): array {
		Render::prime( array_slice( array_keys( $views ), 0, $limit ), true, $authors );
		$items = [];
		foreach ( $views as $id => $count ) {
			if ( count( $items ) >= $limit ) {
				break; // $limit stories it can show, even if one has gone since the list was made.
			}
			$item = Render::item( (int) $id, $counts ? (int) $count : null, $authors, $dates );
			if ( null !== $item ) {
				if ( null === $item['views'] ) {
					unset( $item['views'], $item['views_short'] );
				}
				if ( null === $item['author'] ) {
					unset( $item['author'] );
				}
				if ( null === $item['date'] ) {
					unset( $item['date'], $item['date_iso'] );
				}
				$items[] = $item;
			}
		}
		return $items;
	}

	/** @param array<string,mixed> $data */
	private static function respond( array $data ): WP_REST_Response {
		$response = new WP_REST_Response( $data, 200 );
		$response->header( 'Cache-Control', 'public, max-age=60' );
		$response->header( 'X-Accel-Expires', '60' );
		return $response;
	}

	private static function lock(): bool {
		if ( wp_using_ext_object_cache() ) {
			return (bool) wp_cache_add( 'trending_lock', 1, 'precision_analytics', 60 );
		}
		if ( false !== get_transient( 'precision_analytics_trending_lock' ) ) {
			return false;
		}
		set_transient( 'precision_analytics_trending_lock', 1, 60 );
		return true;
	}

	private static function unlock(): void {
		if ( wp_using_ext_object_cache() ) {
			wp_cache_delete( 'trending_lock', 'precision_analytics' );
			return;
		}
		delete_transient( 'precision_analytics_trending_lock' );
	}

	/** Send the response now, so a refresh after it keeps nobody waiting. */
	/** Send the response now and keep going (work after it, in a shutdown hook). */
	public static function finishResponse(): void {
		ignore_user_abort( true );
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		}
	}
}
