<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Tracking;

defined( 'ABSPATH' ) || exit;

/**
 * GTM transport: pushes the custom-dimension parameters (and Consent Mode v2
 * defaults) onto the dataLayer, then prints the Google Tag Manager container —
 * from googletagmanager.com, or through a Google tag gateway path on this site
 * with googletagmanager.com to fall back on (see Gtag).
 */
final class DataLayer {

	/**
	 * @param string $base Where the container loads from: Gtag::base() (default: googletagmanager.com).
	 */
	public function __construct( private Consent $consent, private string $base = Gtag::ORIGIN ) {}

	/**
	 * @param array<string,string> $params Resolved dimension parameter map.
	 */
	public function render( string $gtm_id, array $params ): void {
		$js = 'window.dataLayer=window.dataLayer||[];';

		$consent = $this->consent->defaultCommandJs();
		if ( '' !== $consent ) {
			$js .= 'function gtag(){dataLayer.push(arguments);}';
			$js .= $consent;
			$js .= $this->consent->updateHelperJs();
		}

		if ( $params ) {
			$js .= 'window.dataLayer.push(' . wp_json_encode( $params, JSON_HEX_TAG | JSON_HEX_AMP ) . ');';
		}

		wp_print_inline_script_tag( $js, [ 'id' => 'precision-analytics-datalayer' ] );

		$fallback  = Gtag::ORIGIN === $this->base ? '' : Gtag::ORIGIN;
		$container = "(function(w,d,s,l,i){w[l]=w[l]||[];w[l].push({'gtm.start':new Date().getTime(),event:'gtm.js'});"
			. "var dl=l!='dataLayer'?'&l='+l:'';"
			. 'function a(u,b){var f=d.getElementsByTagName(s)[0],j=d.createElement(s);j.async=true;j.src=u+"/gtm.js?id="+i+dl;j.id=' . wp_json_encode( Gtag::GTM_SCRIPT_ID ) . ';'
			// Through a gateway that fails (or answers with something else): Google's own host instead.
			. 'if(b){var x=function(){j.removeAttribute("id");a(b,"");};j.onerror=x;j.onload=function(){if(!w.google_tag_manager)x();};}'
			. 'f.parentNode.insertBefore(j,f);}'
			. 'a(' . wp_json_encode( $this->base ) . ',' . wp_json_encode( $fallback ) . ');})'
			. '(window,document,"script","dataLayer",' . wp_json_encode( $gtm_id ) . ');';
		if ( $this->consent->untilGranted() ) {
			$container = Consent::loaderJs( $container ); // The whole container waits for consent.
		}

		wp_print_inline_script_tag( $container, [ 'id' => 'precision-analytics-gtm' ] );
	}

	/** The GTM <noscript> fallback, printed on wp_body_open. */
	public function renderNoscript( string $gtm_id ): void {
		$src = 'https://www.googletagmanager.com/ns.html?id=' . rawurlencode( $gtm_id );
		printf(
			'<noscript><iframe src="%s" height="0" width="0" style="display:none;visibility:hidden"></iframe></noscript>',
			esc_url( $src )
		);
	}
}
