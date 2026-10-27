<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Counter;

use OrchardGrove\PrecisionAnalytics\Clicks\Endpoint;
use OrchardGrove\PrecisionAnalytics\ModuleInterface;
use OrchardGrove\PrecisionAnalytics\Settings\Options;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * A post's all-time view count, wherever a theme wants it: [pa_views] and
 * pa_views() / pa_get_views() — an eye and "2.5k" on a card, "624 views"
 * in a byline. The count is the site view counter's all-time total
 * (Store::allTime(): WP Popular Posts' count when imported, plus every view
 * counted since), so it needs the counter on. On a cached page, the counts
 * are fetched again from /views (one request, kept a minute) and put in
 * place, so they stay current however long the page is cached. New posts'
 * shown counts can start from a fixed extra in a range (extra()), as WP
 * Popular Posts' counts did on sites that seeded them — shown counts only.
 *
 * Always registered, so a [pa_views] left in a post with the counter off
 * prints nothing rather than the shortcode's text.
 */
final class ViewCount implements ModuleInterface {

	public const ROUTE = '/views';

	/**
	 * A starting extra for new posts' shown counts: ['min', 'max', 'since']
	 * (Shortcode builder → View counts). Shown counts only — never the
	 * counter's totals, reports, the Views column or Trending Now.
	 */
	public const EXTRA_OPTION = 'precision_analytics_views_extra';

	/** Largest starting extra the setting takes. */
	public const EXTRA_MAX = 1000;

	/** Most posts /views answers for in one request. */
	public const MAX_IDS = 100;

	/** @var array<int,int> This request's counts, post ID => views. */
	private static array $counts = [];

	/** @var array<int,true> Posts this request's queries returned, counted together when the first is asked for. */
	private static array $pending = [];

	/** Whether this page printed a count (then it gets the script). */
	private static bool $shown = false;

	public function __construct( private Options $options ) {}

	public function register(): void {
		add_shortcode( 'pa_views', [ $this, 'shortcode' ] );
		add_action( 'rest_api_init', [ $this, 'route' ] );
		if ( ! is_admin() ) {
			add_filter( 'the_posts', [ self::class, 'collect' ], 10, 2 );
			add_action( 'wp_footer', [ $this, 'printScript' ], 99 );
		}
	}

	public function route(): void {
		register_rest_route(
			Endpoint::NS,
			self::ROUTE,
			[
				'methods'             => 'GET',
				'callback'            => [ $this, 'handle' ],
				'permission_callback' => '__return_true', // Public: what the page shows anyway.
			]
		);
	}

	public static function url(): string {
		return rest_url( Endpoint::NS . self::ROUTE );
	}

	/** Forget this request's counts (tests). */
	public static function reset(): void {
		self::$counts  = [];
		self::$pending = [];
		self::$shown   = false;
	}

	/**
	 * Note the posts a query returned, so a page of cards asks for all their
	 * counts in one go (the_posts; nothing is looked up until a count is).
	 *
	 * @param WP_Post[] $posts
	 * @return WP_Post[]
	 */
	public static function collect( $posts, $query = null ) {
		if ( is_array( $posts ) && count( self::$pending ) < 500 ) {
			foreach ( $posts as $post ) {
				if ( $post instanceof WP_Post ) {
					self::$pending[ (int) $post->ID ] = true;
				}
			}
		}
		return $posts;
	}

	/** A post's all-time views (0 when it has none counted). */
	public static function count( int $post_id ): int {
		if ( ! isset( self::$counts[ $post_id ] ) ) {
			$ids = array_keys( self::$pending + [ $post_id => true ] );
			$got = Store::allTime( $ids );
			foreach ( $ids as $id ) {
				self::$counts[ $id ] = $got[ $id ] ?? 0;
			}
			self::$pending = [];
		}
		return self::$counts[ $post_id ];
	}

	/**
	 * The options from shortcode attributes or template tag arguments:
	 * short ("2.5k"; default no: "2,480"), icon (the eye; default yes),
	 * label (the word "views"; default yes).
	 *
	 * @param array<string,mixed> $args
	 * @return array{short:bool,icon:bool,label:bool}
	 */
	public static function args( array $args ): array {
		$flag = static function ( mixed $value, bool $default ): bool {
			if ( is_bool( $value ) ) {
				return $value;
			}
			$value = strtolower( trim( (string) $value ) );
			return in_array( $value, [ 'yes', 'true', '1', 'on' ], true ) ? true : ( in_array( $value, [ 'no', 'false', '0', 'off' ], true ) ? false : $default );
		};
		return [
			'short' => $flag( $args['short'] ?? null, false ),
			'icon'  => $flag( $args['icon'] ?? null, true ),
			'label' => $flag( $args['label'] ?? null, true ),
		];
	}

	/**
	 * The starting extra setting, normalised: off (0, 0) unless both ends
	 * are set; 'since' is when it was turned on.
	 *
	 * @return array{min:int,max:int,since:int}
	 */
	public static function extraSetting(): array {
		$stored = get_option( self::EXTRA_OPTION );
		$stored = is_array( $stored ) ? $stored : [];
		$min    = max( 0, min( self::EXTRA_MAX, (int) ( $stored['min'] ?? 0 ) ) );
		$max    = max( $min, min( self::EXTRA_MAX, (int) ( $stored['max'] ?? 0 ) ) );
		$since  = (int) ( $stored['since'] ?? 0 );
		return $max > 0 && $since > 0 ? [ 'min' => $min, 'max' => $max, 'since' => $since ] : [ 'min' => 0, 'max' => 0, 'since' => 0 ];
	}

	/**
	 * What a post's shown count starts from: a number in the setting's range
	 * for a post published since it was turned on (0 otherwise), the same
	 * for that post every time and everywhere — worked out from its ID, not
	 * drawn anew — so a byline, a card and the refresh agree.
	 */
	public static function extra( WP_Post $post ): int {
		$x = self::extraSetting();
		if ( 0 === $x['max'] || strtotime( $post->post_date_gmt . ' UTC' ) < $x['since'] ) {
			return 0;
		}
		return $x['min'] + ( crc32( 'pa-views-extra|' . $post->ID ) % ( $x['max'] - $x['min'] + 1 ) );
	}

	/** A post's count as shown: its all-time views plus its starting extra. */
	public static function shown( WP_Post $post ): int {
		return self::count( (int) $post->ID ) + self::extra( $post );
	}

	/** "2.5k", "12k", "1.3m" — under 1,000 in full. */
	public static function short( int $n ): string {
		if ( $n < 1000 ) {
			return number_format_i18n( $n );
		}
		[ $value, $unit ] = $n < 999950 ? [ $n / 1000, 'k' ] : [ $n / 1000000, 'm' ];
		$value            = round( $value, 1 );
		return number_format_i18n( $value, floor( $value ) === $value ? 0 : 1 ) . $unit;
	}

	/** The word after the number. */
	public static function word( int $n ): string {
		return _n( 'view', 'views', $n, 'precision-analytics' );
	}

	/**
	 * A post's count as markup, or '' when there is none to show (the
	 * counter off, or not a published post of a counted type).
	 *
	 * @param array<string,mixed> $args See args().
	 */
	public static function html( int $post_id, array $args, Options $options ): string {
		$post = get_post( $post_id > 0 ? $post_id : (int) get_the_ID() );
		if ( ! $options->bool( 'counter.enabled' ) || ! self::isShown( $post ) ) {
			return '';
		}
		$o    = self::args( $args );
		$n    = self::shown( $post );
		$word = self::word( $n );
		// Without the label the word is still there for screen readers ("2.5k views").
		$hide = 'position:absolute;width:1px;height:1px;margin:-1px;padding:0;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0';
		$icon = '<svg class="pa-views-count__icon" width="1.1em" height="1.1em" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" focusable="false" style="vertical-align:-0.15em"><path d="M12 5C6.5 5 2.2 8.6 1 12c1.2 3.4 5.5 7 11 7s9.8-3.6 11-7c-1.2-3.4-5.5-7-11-7Zm0 11.5a4.5 4.5 0 1 1 0-9 4.5 4.5 0 0 1 0 9Zm0-7a2.5 2.5 0 1 0 0 5 2.5 2.5 0 0 0 0-5Z"/></svg> ';
		self::$shown = true;
		return '<span class="pa-views-count" data-pa-views-id="' . esc_attr( (string) $post->ID ) . '"' . ( $o['short'] ? ' data-pa-views-short' : '' ) . '>'
			. ( $o['icon'] ? $icon : '' )
			. '<span class="pa-views-count__n">' . esc_html( $o['short'] ? self::short( $n ) : number_format_i18n( $n ) ) . '</span>'
			. ' <span class="pa-views-count__label"' . ( $o['label'] ? '' : ' style="' . esc_attr( $hide ) . '"' ) . '>' . esc_html( $word ) . '</span>'
			. '</span>';
	}

	/** [pa_views id="" short="no" icon="yes" label="yes"] — id: the current post when left out. */
	public function shortcode( $atts ): string {
		$atts = shortcode_atts( [ 'id' => 0, 'short' => null, 'icon' => null, 'label' => null ], is_array( $atts ) ? $atts : [], 'pa_views' );
		return self::html( (int) $atts['id'], array_filter( $atts, static fn( $v ) => null !== $v ), $this->options );
	}

	/**
	 * GET /views?ids=1,2,3 — each published post's count, as the page shows
	 * it ({"views":{"123":{"full":"2,480","short":"2.5k","label":"views"}}}),
	 * kept a minute by the page cache like /now.
	 */
	public function handle( WP_REST_Request $request ): WP_REST_Response {
		$ids   = array_slice( array_values( array_unique( array_filter( array_map( 'intval', explode( ',', (string) $request->get_param( 'ids' ) ) ) ) ) ), 0, self::MAX_IDS );
		$views = [];
		if ( $ids && $this->options->bool( 'counter.enabled' ) ) {
			if ( function_exists( '_prime_post_caches' ) ) {
				_prime_post_caches( $ids, false, false );
			}
			$got = Store::allTime( $ids, true );
			foreach ( $ids as $id ) {
				$post = get_post( $id );
				if ( ! self::isShown( $post ) ) {
					continue; // Not a post whose count is shown: say nothing about it.
				}
				$n            = (int) ( $got[ $id ] ?? 0 ) + self::extra( $post );
				$views[ $id ] = [
					'full'  => number_format_i18n( $n ),
					'short' => self::short( $n ),
					'label' => self::word( $n ),
				];
			}
		}
		$response = new WP_REST_Response( [ 'views' => (object) $views ], 200 );
		$response->header( 'Cache-Control', 'public, max-age=60' );
		$response->header( 'X-Accel-Expires', '60' );
		return $response;
	}

	/** A published post of a counted type, without a password: one whose count is shown. */
	private static function isShown( mixed $post ): bool {
		return $post instanceof WP_Post && 'publish' === $post->post_status && '' === $post->post_password && in_array( $post->post_type, Counter::postTypes(), true );
	}

	/** The script, on pages that printed a count. */
	public function printScript(): void {
		if ( self::$shown ) {
			wp_print_inline_script_tag( self::script( self::url() ), [ 'id' => 'precision-analytics-views' ] );
		}
	}

	/**
	 * The page's counts again, from /views (pure; tested in node): once the
	 * page has loaded and the browser is briefly idle, one request for every
	 * post with a count on the page (a new address each minute, so the page
	 * cache serves each minute's copy), and each count put in place in the
	 * form it was printed. A failed request leaves the printed counts.
	 */
	public static function script( string $endpoint ): string {
		return '(function(){var e=' . wp_json_encode( $endpoint ) . ',d=document;'
			. 'function go(){var els=d.querySelectorAll("[data-pa-views-id]"),seen={},ids=[];'
			. 'for(var i=0;i<els.length;i++){var id=+els[i].getAttribute("data-pa-views-id");if(id>0&&!seen[id]){seen[id]=1;ids.push(id);}}'
			. 'if(!ids.length||!window.fetch)return;ids.sort(function(a,b){return a-b;});'
			. 'fetch(e+(e.indexOf("?")<0?"?":"&")+"ids="+ids.slice(0,' . self::MAX_IDS . ').join(",")+"&v="+Math.floor(Date.now()/60000),{credentials:"omit"})'
			. '.then(function(r){return r.ok?r.json():null;}).then(function(j){if(!j||!j.views)return;'
			. 'for(var i=0;i<els.length;i++){var el=els[i],c=j.views[el.getAttribute("data-pa-views-id")];if(!c)continue;'
			. 'var n=el.querySelector(".pa-views-count__n"),l=el.querySelector(".pa-views-count__label");'
			. 'if(n)n.textContent=el.hasAttribute("data-pa-views-short")?c.short:c.full;if(l)l.textContent=c.label;}}).catch(function(){});}'
			. 'function start(){if(window.requestIdleCallback){window.requestIdleCallback(go,{timeout:2000});}else{setTimeout(go,300);}}'
			. 'if(d.readyState==="loading"){d.addEventListener("DOMContentLoaded",start,{once:true});}else{start();}})();';
	}
}
