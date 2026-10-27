<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Clicks;

use OrchardGrove\PrecisionAnalytics\Context;
use OrchardGrove\PrecisionAnalytics\ModuleInterface;
use OrchardGrove\PrecisionAnalytics\Settings\Options;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Outbound-click tracking for selected posts — the data behind the Clicks
 * report. Constructed only when clicks.enabled is on.
 *
 * Front end: on a single, in-scope post the tracked links in the content are
 * marked with data-pa-click="<post ID>", and a ~1 KB inline script sends one
 * beacon per link per page view (navigator.sendBeacon — never delays the
 * visitor). Pages outside the scope get no attribute and no script at all.
 * Logged-in users are skipped by default so staff don't inflate the counts.
 */
final class Clicks implements ModuleInterface {

	private Scope $scope;
	private Links $links;
	private Endpoint $endpoint;
	private bool $marked = false;

	/** The in-scope post this page view shows (0 = none), for the view beacon. */
	private int $post_id = 0;

	public function __construct( private Options $options ) {
		$this->scope    = new Scope( $options );
		$this->links    = new Links( $options );
		$this->endpoint = new Endpoint( $options, $this->scope, $this->links );
	}

	public function register(): void {
		$this->endpoint->register();
		add_filter( 'the_content', [ $this, 'filterContent' ], 999 );
		add_action( 'wp_footer', [ $this, 'printScript' ], 99 );
	}

	public function filterContent( mixed $content ): mixed {
		if ( ! is_string( $content ) || ! $this->shouldMark() ) {
			return $content;
		}
		$post = get_post();
		if ( ! $post instanceof WP_Post || ! $this->scope->matches( $post ) ) {
			return $content;
		}

		$this->post_id = (int) $post->ID;
		$count         = 0;
		$content = $this->links->mark( $content, $post, $count );
		if ( $count > 0 ) {
			$this->marked = true;
		}
		return $content;
	}

	/**
	 * Only the main post of a single view, rendered in the loop: the_content
	 * also runs for excerpts, feeds, REST and meta tags, none of which should
	 * carry tracking attributes.
	 */
	private function shouldMark(): bool {
		if ( ! is_singular() || ! in_the_loop() || ! is_main_query() ) {
			return false;
		}
		if ( (int) get_the_ID() !== (int) get_queried_object_id() ) {
			return false;
		}
		if ( is_user_logged_in() && ! $this->options->bool( 'clicks.count_logged_in' ) ) {
			return false;
		}
		return Context::instance()->isTrackable();
	}

	/**
	 * Print the beacon script on an in-scope post: for its marked links,
	 * and — even with none — for the sampled view count behind CTR.
	 */
	public function printScript(): void {
		$rate = $this->endpoint->viewRate();
		if ( 0 === $this->post_id || ( ! $this->marked && $rate < 1 ) ) {
			return;
		}
		wp_print_inline_script_tag( self::script( Endpoint::url(), $this->post_id, $rate ), [ 'id' => 'precision-analytics-clicks' ] );
	}

	/**
	 * The beacon script (pure; unit-tested for its contract). Capture-phase
	 * listeners for click + middle-click (auxclick); untrusted (scripted)
	 * clicks are ignored; each link is reported once per page view. Bodies
	 * are text/plain (no CORS preflight) and carry a random nonce so no two
	 * beacons share a cache key on a body-keyed front cache.
	 *
	 * With $rate ≥ 1, 1 in $rate page loads also sends a view beacon for
	 * $post_id — deferred while the page is only being prerendered, so a
	 * page the reader never opens isn't counted. The beacon carries the rate
	 * the page samples at (r), because the page may be served from a cache
	 * long after the setting changes; see Endpoint::viewWeight().
	 */
	public static function script( string $endpoint, int $post_id = 0, int $rate = 0 ): string {
		$attr  = Links::ATTR;
		$views = '';
		if ( $rate > 0 && $post_id > 0 ) {
			$views = 'var r=' . $rate . ',w=function(){if(Math.random()*r<1)x({p:' . $post_id . ',v:1,r:r});};'
				. 'if(document.prerendering)document.addEventListener("prerenderingchange",w,{once:true});else w();';
		}
		return '(function(){var e=' . wp_json_encode( $endpoint ) . ',s={};'
			. 'function x(o){o.n=Math.random().toString(36).slice(2);var d=JSON.stringify(o);'
			. 'try{if(navigator.sendBeacon&&navigator.sendBeacon(e,new Blob([d],{type:"text/plain"})))return;}catch(z){}'
			. 'try{fetch(e,{method:"POST",body:d,keepalive:true,credentials:"omit",headers:{"Content-Type":"text/plain"}});}catch(z){}}'
			. 'function b(a){var p=a.getAttribute("' . $attr . '"),u=a.getAttribute("href");if(!p||!u)return;var k=p+"|"+u;if(s[k])return;s[k]=1;x({p:+p,u:u});}'
			. 'function h(v){if(!v.isTrusted||(v.type==="auxclick"&&v.button!==1))return;var t=v.target,a=t&&t.closest?t.closest("a[' . $attr . ']"):null;if(a)b(a);}'
			. 'document.addEventListener("click",h,true);document.addEventListener("auxclick",h,true);'
			. $views . '})();';
	}
}
