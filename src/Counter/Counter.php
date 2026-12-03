<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Counter;

use OrchardGrove\PrecisionAnalytics\Clicks\Endpoint;
use OrchardGrove\PrecisionAnalytics\Clicks\Links;
use OrchardGrove\PrecisionAnalytics\Clicks\Scope;
use OrchardGrove\PrecisionAnalytics\Context;
use OrchardGrove\PrecisionAnalytics\ModuleInterface;
use OrchardGrove\PrecisionAnalytics\Reporting\AuthorViews;
use OrchardGrove\PrecisionAnalytics\Sampling\Sampler;
use OrchardGrove\PrecisionAnalytics\Settings\Options;
use OrchardGrove\PrecisionAnalytics\Support\FrontScripts;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * The site view counter: this site's own count of each post's views,
 * independent of Google. Constructed only when counter.enabled is on.
 *
 * Like WordPress Popular Posts' sampling, 1 in N views of a published post
 * sends one tiny beacon (navigator.sendBeacon — never delays the visitor)
 * to the click endpoint, which adds N to that post's views for the hour
 * (see Endpoint::recordCount()). Visitors the GA4 tag always leaves out
 * (the exclusions under General) aren't counted either. GA4 sampling doesn't
 * apply: the counter has its own rate.
 *
 * The Views column uses these counts for the hours Google's live report
 * wasn't checked (unless GA4 sampling is on, when Google's figures cover
 * only part of the readers), and as a fallback when Google can't answer.
 */
final class Counter implements ModuleInterface {

	/** Largest "1 in N" the setting accepts. */
	public const MAX_RATE = 1000;

	public function __construct( private Options $options ) {}

	public function register(): void {
		// The beacon endpoint is shared with click tracking, which registers it when on.
		if ( ! $this->options->bool( 'clicks.enabled' ) ) {
			( new Endpoint( $this->options, new Scope( $this->options ), new Links( $this->options ) ) )->register();
		}
		add_action( 'wp_footer', [ $this, 'printScript' ], 99 );
	}

	/** The "1 in N" sampling rate. */
	public static function rate( Options $options ): int {
		return max( 1, min( self::MAX_RATE, $options->int( 'counter.rate', 100 ) ) );
	}

	/** @return string[] Post types whose views are counted. */
	public static function postTypes(): array {
		/**
		 * Post types the site view counter counts.
		 *
		 * @param string[] $types Default: the post types with a Views column.
		 */
		return array_values( array_filter( (array) apply_filters( 'precision_analytics/counter_post_types', AuthorViews::postTypes() ), 'is_string' ) );
	}

	public function printScript(): void {
		$post = $this->countedPost();
		if ( null !== $post ) {
			$adblock = class_exists( AdBlock::class ) ? AdBlock::config( $this->options ) : null; // Absent mid-upload.
			wp_print_inline_script_tag( self::script( Endpoint::url(), (int) $post->ID, self::rate( $this->options ), $adblock ), [ 'id' => 'precision-analytics-counter' ] );
		}
	}

	/** The published post this page view shows, if its views are counted. */
	private function countedPost(): ?WP_Post {
		$types = self::postTypes();
		if ( ! $types || ! is_singular( $types ) ) {
			return null;
		}
		$post = get_queried_object();
		if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status ) {
			return null;
		}
		if ( ! Context::instance()->isTrackable() || ( new Sampler( $this->options ) )->isExcluded() ) {
			return null;
		}
		return $post;
	}

	/**
	 * The beacon script (pure; unit-tested for its contract): 1 in $rate
	 * page loads send {p, pv:1, r} — deferred while the page is only being
	 * prerendered, so a page the reader never opens isn't counted. r is the
	 * rate the page samples at, because a cached page can outlive a change
	 * to the setting (see Endpoint::countWeight()); n is a random nonce so no
	 * two beacons share a cache key on a body-keyed front cache; sv is the
	 * version of the scripts the page was built with (FrontScripts). With
	 * $adblock (AdBlock::config()), a sampled view runs the ad-block checks
	 * first and adds what they found as ab (see AdBlock::script()).
	 *
	 * @param array{probe:string,cookie:string}|null $adblock
	 */
	public static function script( string $endpoint, int $post_id, int $rate, ?array $adblock = null ): string {
		$sv   = class_exists( FrontScripts::class ) ? FrontScripts::VERSION : 0; // Absent mid-upload.
		$body = 'var b={p:' . $post_id . ',pv:1,r:r,n:Math.random().toString(36).slice(2),sv:' . $sv . '};'
			. ( null === $adblock ? 's(b);' : AdBlock::script( $adblock ) . '(b,s);' );
		return '(function(){var r=' . $rate . ',e=' . wp_json_encode( $endpoint ) . ';'
			. 'function s(o){var d=JSON.stringify(o);'
			. 'try{if(navigator.sendBeacon&&navigator.sendBeacon(e,new Blob([d],{type:"text/plain"})))return;}catch(z){}'
			. 'try{fetch(e,{method:"POST",body:d,keepalive:true,credentials:"omit",headers:{"Content-Type":"text/plain"}});}catch(z){}}'
			. 'function w(){if(Math.random()*r>=1)return;' . $body . '}'
			. 'if(document.prerendering)document.addEventListener("prerenderingchange",w,{once:true});else w();})();';
	}
}
