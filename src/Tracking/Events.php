<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Tracking;

use OrchardGrove\PrecisionAnalytics\Context;
use OrchardGrove\PrecisionAnalytics\ModuleInterface;
use OrchardGrove\PrecisionAnalytics\Settings\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Optional client-side events, sent as GA4 events via gtag(), off by default
 * and guarded by `typeof gtag` so they are a no-op for unsampled visitors:
 * - outbound-link clicks and file downloads (events.enabled) — GA4 Enhanced
 *   Measurement may already track these; enable only one to avoid double
 *   counting;
 * - scroll depth (events.scroll_depth, a switch of its own): scroll_depth at
 *   25, 50, 75 and 100% of the page, as MonsterInsights' scroll tracking sent
 *   it, so a "Percentage" custom dimension carries on. Enhanced Measurement's
 *   own scroll event marks only 90%.
 */
final class Events implements ModuleInterface {

	public function __construct( private Options $options ) {}

	public function register(): void {
		// gtag-only: in GTM mode these are configured with triggers in GTM.
		if ( 'gtag' !== $this->options->str( 'general.transport', 'gtag' ) ) {
			return;
		}
		add_action( 'wp_footer', [ $this, 'script' ], 20 );
	}

	public function script(): void {
		if ( ! Context::instance()->isTrackable() ) {
			return;
		}

		$links     = $this->options->bool( 'events.enabled' );
		$outbound  = $links && $this->options->bool( 'events.outbound_links' );
		$downloads = $links && $this->options->bool( 'events.file_downloads' );
		if ( $this->options->bool( 'events.scroll_depth' ) ) {
			wp_print_inline_script_tag( self::scrollScript(), [ 'id' => 'precision-analytics-scroll' ] );
		}
		if ( ! $outbound && ! $downloads ) {
			return;
		}

		$exts = array_filter( array_map( 'trim', explode( ',', strtolower( $this->options->str( 'events.download_exts' ) ) ) ) );

		$js = '(function(){if(typeof gtag!=="function")return;'
			. 'var ex=' . wp_json_encode( array_values( $exts ), JSON_HEX_TAG ) . ','
			. 'ob=' . ( $outbound ? 'true' : 'false' ) . ',dl=' . ( $downloads ? 'true' : 'false' ) . ';'
			. 'document.addEventListener("click",function(e){'
			. 'var a=e.target&&e.target.closest?e.target.closest("a[href]"):null;if(!a)return;'
			. 'var u;try{u=new URL(a.href,location.href);}catch(_){return;}'
			. 'if(!/^https?:$/.test(u.protocol))return;'
			. 'var seg=u.pathname.split("/").pop()||"",dot=seg.lastIndexOf("."),x=dot>-1?seg.slice(dot+1).toLowerCase():"";'
			. 'if(dl&&x&&ex.indexOf(x)>-1){gtag("event","file_download",{file_name:seg,file_extension:x,link_url:a.href});return;}'
			. 'if(ob&&u.host!==location.host){gtag("event","click",{link_url:a.href,link_domain:u.host,outbound:true});}'
			. '},true);})();';

		wp_print_inline_script_tag( $js, [ 'id' => 'precision-analytics-events' ] );
	}

	/**
	 * The scroll depth script (pure; tested in node): as a reader scrolls,
	 * each of 25, 50, 75 and 100% of the page — its height measured again
	 * each time, as it can grow — sends one scroll_depth event with
	 * percentage "25%"… (text, as MonsterInsights sent it), scroll_timing
	 * (ms since the page loaded) and non_interaction. A mark counts once the
	 * bottom of the window passes it (100%: within 5 px of the end). Checked
	 * at once on a scroll, then again half a second later; nothing until
	 * the reader scrolls, so a page that fits the screen sends nothing.
	 */
	public static function scrollScript(): string {
		return '(function(){if(typeof gtag!=="function")return;var t0=Date.now(),sent={},marks=[25,50,75,100],busy=0,d=document;'
			. 'function check(){var r=d.documentElement,b=d.body,h=Math.max(r.scrollHeight,r.offsetHeight,b?b.scrollHeight:0,b?b.offsetHeight:0),'
			. 'y=(window.pageYOffset||r.scrollTop||0)+(window.innerHeight||r.clientHeight||0);'
			. 'for(var i=0;i<marks.length;i++){var m=marks[i];if(sent[m]||y<(m===100?h-5:Math.floor(h*m/100)))continue;'
			. 'sent[m]=1;gtag("event","scroll_depth",{percentage:m+"%",scroll_timing:Date.now()-t0,non_interaction:true});}'
			. 'if(sent[100])window.removeEventListener("scroll",on);}'
			. 'function on(){if(busy)return;busy=1;check();setTimeout(function(){busy=0;check();},500);}'
			. 'window.addEventListener("scroll",on,{passive:true});})();';
	}
}
