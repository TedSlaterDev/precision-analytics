<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Tracking;

use OrchardGrove\PrecisionAnalytics\Settings\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Prints the gtag.js loader and inline config, including Consent Mode v2
 * defaults and the resolved custom-dimension parameters. Google's tag loads
 * from googletagmanager.com, or through a Google tag gateway path on this
 * site (Settings → General), falling back to googletagmanager.com when the
 * path doesn't answer with Google's tag.
 */
final class Gtag {

	/** Where Google's tag loads from without a gateway. */
	public const ORIGIN = 'https://www.googletagmanager.com';

	/** The tag's script element: the ad-block check finds Google's tag by it, wherever it loads from. */
	public const SCRIPT_ID = 'precision-analytics-gtag-js';

	/** Tag Manager's container script element (transport = gtm). */
	public const GTM_SCRIPT_ID = 'precision-analytics-gtm-js';

	/**
	 * Root paths WordPress (or this plugin's neighbours) answers on: a
	 * gateway takes over everything under its path, so none of these.
	 */
	private const RESERVED = [ 'wp-admin', 'wp-content', 'wp-includes', 'wp-json', 'feed', 'comments', 'embed', 'page', 'search', 'author', 'category', 'tag', 'type', 'attachment', 'trackback', 'sitemap', 'amp' ];

	public function __construct(
		private Options $options,
		private Consent $consent
	) {}

	/**
	 * @param array<string,string> $params          Event-scoped parameter map.
	 * @param array<string,string> $user_properties User-scoped values (GA4 user properties).
	 */
	public function render( string $measurement_id, array $params, array $user_properties = [] ): void {
		$config = self::config( $params, $user_properties, $this->options->bool( 'general.debug_mode' ) );

		$js  = 'window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}';
		$js .= $this->consent->defaultCommandJs();
		$js .= $this->consent->updateHelperJs();
		$js .= 'gtag("js",new Date());';
		$js .= 'gtag("config",' . wp_json_encode( $measurement_id )
			. ',' . self::configJson( $config ) . ');';

		$base     = self::base( $this->options );
		$tail     = '/gtag/js?id=' . rawurlencode( $measurement_id );
		$fallback = self::ORIGIN === $base ? '' : self::ORIGIN . $tail;
		$load     = self::loaderJs( $base . $tail, $fallback, self::SCRIPT_ID );
		if ( $this->consent->untilGranted() ) {
			// The tag only once the visitor accepts; until then the calls above wait in the dataLayer.
			wp_print_inline_script_tag( $js . Consent::loaderJs( $load ), [ 'id' => 'precision-analytics-gtag' ] );
			return;
		}
		if ( '' !== $fallback ) {
			// Through the gateway: added by script, so it can fall back if the path fails.
			wp_print_inline_script_tag( $js . $load, [ 'id' => 'precision-analytics-gtag' ] );
			return;
		}

		wp_print_script_tag(
			[
				'async' => true,
				'src'   => $base . $tail,
				'id'    => self::SCRIPT_ID,
			]
		);
		wp_print_inline_script_tag( $js, [ 'id' => 'precision-analytics-gtag' ] );
	}

	/**
	 * A gateway path as saved (pure; unit-tested): "/metrics" from
	 * "metrics", "/metrics/" or "https://example.com/metrics" — one segment
	 * of letters, digits, hyphens and underscores, at most 100 characters,
	 * not all digits (dated archives) and not a path WordPress answers on —
	 * or '' for blank or anything else.
	 */
	public static function path( string $raw ): string {
		$raw = trim( $raw );
		if ( preg_match( '~^https?://[^/?#]+(.*)$~i', $raw, $m ) ) {
			$raw = $m[1];
		}
		$raw = '/' . trim( $raw, '/' );
		if ( ! preg_match( '~^/[A-Za-z0-9_-]{1,100}$~', $raw ) || ctype_digit( substr( $raw, 1 ) ) ) {
			return '';
		}
		return in_array( strtolower( substr( $raw, 1 ) ), self::RESERVED, true ) ? '' : $raw;
	}

	/** Where Google's tag loads from: the gateway path on this site, or Google's own host. */
	public static function base( Options $options ): string {
		$path = self::path( $options->str( 'general.tag_path' ) );
		return '' === $path ? self::ORIGIN : $path;
	}

	/**
	 * JS that adds an async script loading $src with id $id (pure;
	 * unit-tested). With a $fallback, a $src that fails to load — or loads
	 * but isn't Google's tag, as when a page answers on the path because the
	 * gateway is off — gives way to $fallback, which takes the id, so a
	 * broken gateway costs GA4 nothing. Without one, no handlers.
	 */
	public static function loaderJs( string $src, string $fallback, string $id ): string {
		return '(function(d,w){function a(s,f){var j=d.createElement("script");j.async=true;j.src=s;j.id=' . wp_json_encode( $id ) . ';'
			. 'if(f){var x=function(){j.removeAttribute("id");a(f,"");};j.onerror=x;j.onload=function(){if(!w.google_tag_manager&&!w.google_tag_data)x();};}'
			. '(d.head||d.documentElement).appendChild(j);}'
			. 'a(' . wp_json_encode( $src ) . ',' . wp_json_encode( $fallback ) . ');})(document,window);';
	}

	/**
	 * The gtag config object: event parameters at the top level, user-scoped
	 * values under `user_properties` (GA4 populates user-scoped custom
	 * dimensions only from user properties — as an event parameter they stay
	 * "(not set)"), and debug_mode first when enabled.
	 *
	 * @param array<string,string> $params
	 * @param array<string,string> $user_properties
	 * @return array<string,mixed>
	 */
	public static function config( array $params, array $user_properties, bool $debug ): array {
		$config = $params;
		if ( $user_properties ) {
			$config['user_properties'] = (object) $user_properties;
		}
		if ( $debug ) {
			$config = array_merge( [ 'debug_mode' => true ], $config );
		}
		return $config;
	}

	/**
	 * Encode the gtag config parameters as a JSON object — never a JSON array.
	 *
	 * `gtag('config', id, [])` is silently ignored by GA4 and sends no page_view,
	 * so an empty parameter set (e.g. on the homepage, where no post-scoped
	 * dimension resolves) must serialise to `{}`, not `[]`. Casting to object
	 * also guarantees an object regardless of the map's PHP key shape.
	 *
	 * @param array<string,string> $config
	 */
	public static function configJson( array $config ): string {
		return (string) wp_json_encode( (object) $config, JSON_HEX_TAG | JSON_HEX_AMP );
	}
}
