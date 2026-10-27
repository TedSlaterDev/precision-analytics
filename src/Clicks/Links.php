<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Clicks;

use OrchardGrove\PrecisionAnalytics\Settings\Options;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Decides which links in a tracked post count as clicks, and marks them in
 * the rendered HTML.
 *
 * A link is tracked when it is (1) outbound — http(s) to a host other than
 * this site's, (2) not on the ignore list, and (3) AUTHORED: its URL appears
 * in the post's own saved content. Rule 3 is what keeps share buttons,
 * related-post widgets and ads out of the counts no matter which plugin adds
 * them or in what order — their URLs are never in post_content.
 *
 * The same predicate runs in the browser-facing marker and in the endpoint,
 * so a click can only be counted for a link the post really contains.
 */
final class Links {

	/** Attribute carrying the source post ID on every tracked anchor. */
	public const ATTR = 'data-pa-click';

	/** Longest URL accepted (matches the storage column). */
	public const MAX_URL = 2048;

	public function __construct( private Options $options ) {}

	/**
	 * Mark tracked anchors in rendered post HTML. Returns the HTML unchanged
	 * when nothing qualifies (or the HTML API is unavailable, WP < 6.2).
	 *
	 * @param-out int $marked Number of anchors marked.
	 */
	public function mark( string $html, WP_Post $post, ?int &$marked = 0 ): string {
		$marked = 0;
		if ( '' === $html || ! class_exists( '\WP_HTML_Tag_Processor' ) || false === stripos( $html, '<a' ) ) {
			return $html;
		}

		$haystack = self::haystack( (string) $post->post_content );
		$site     = self::siteHost();
		$ignore   = $this->ignoreDomains();

		$tags = new \WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag( 'a' ) ) {
			$href = $tags->get_attribute( 'href' );
			if ( ! is_string( $href ) || ! self::isTracked( $href, $haystack, $site, $ignore ) ) {
				continue;
			}
			/**
			 * Veto (or force) tracking for one link.
			 *
			 * @param bool    $track Whether this link is click-tracked.
			 * @param string  $href  The link's URL as authored.
			 * @param WP_Post $post  The post being rendered.
			 */
			if ( ! apply_filters( 'precision_analytics/clicks_track_link', true, $href, $post ) ) {
				continue;
			}
			$tags->set_attribute( self::ATTR, (string) $post->ID );
			++$marked;
		}

		return $marked > 0 ? $tags->get_updated_html() : $html;
	}

	/** Endpoint-side check: is $url a tracked link of $post? */
	public function isTrackedIn( string $url, WP_Post $post ): bool {
		return self::isTracked( $url, self::haystack( (string) $post->post_content ), self::siteHost(), $this->ignoreDomains() );
	}

	/**
	 * The full predicate (pure; unit-tested).
	 *
	 * @param string[] $ignore Ignore-list domains (bare hosts, lowercase).
	 */
	public static function isTracked( string $href, string $haystack, string $site_host, array $ignore ): bool {
		$url = self::normalize( $href );
		if ( '' === $url || strlen( $url ) > self::MAX_URL ) {
			return false;
		}
		$host = self::host( $url );
		if ( null === $host || self::sameSite( $host, $site_host ) || self::ignored( $host, $ignore ) ) {
			return false;
		}
		// Match the href as written: a protocol-relative "//host/…" link is
		// saved in the post without a scheme.
		return self::contains( $haystack, trim( html_entity_decode( $href, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
	}

	/**
	 * Whole-URL containment: $url must appear in $haystack as a complete
	 * token — not as a prefix of a longer URL (a request for "…?id=12" must
	 * not match content linking "…?id=123"), and not nested inside another
	 * URL's query string ("…/r?u=https://other/" links the redirector, not
	 * "other"), so a forged beacon can't mint a row the post never linked.
	 * A bare "=" therefore only counts as a boundary after an href= or url=
	 * that starts an unquoted attribute (after whitespace, or "[" for url=),
	 * never a "?url=" or "&url=" inside another link.
	 */
	public static function contains( string $haystack, string $url ): bool {
		if ( '' === $url || ! str_contains( $haystack, $url ) ) {
			return false;
		}
		// No /u flag: one invalid UTF-8 byte anywhere in the post would make
		// preg_match fail and silently disable tracking; ASCII delimiters
		// match byte-wise just fine.
		$pattern = '~(?:^|(?<=[\s"\'(>\[])|(?<=\\shref=)|(?<=\\sHREF=)|(?<=[\\s\\[]url=)|(?<=[\\s\\[]URL=))' . preg_quote( $url, '~' ) . '(?=[\s"\'<>)\]]|$)~';
		return 1 === preg_match( $pattern, $haystack );
	}

	/**
	 * Entity-decode and trim an href; '' for anything that isn't http(s).
	 * A protocol-relative "//host/…" href becomes https:// (how it is
	 * stored and how its host is checked).
	 */
	public static function normalize( string $href ): string {
		$url = trim( html_entity_decode( $href, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		if ( str_starts_with( $url, '//' ) ) {
			$url = 'https:' . $url;
		}
		return preg_match( '#^https?://#i', $url ) ? $url : '';
	}

	/** Lowercase host without a leading "www.", or null. */
	public static function host( string $url ): ?string {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( ! is_string( $host ) || '' === $host ) {
			return null;
		}
		return (string) preg_replace( '/^www\./', '', strtolower( $host ) );
	}

	public static function sameSite( string $host, string $site_host ): bool {
		return '' !== $site_host && ( $host === $site_host || str_ends_with( $host, '.' . $site_host ) );
	}

	/** @param string[] $ignore */
	public static function ignored( string $host, array $ignore ): bool {
		foreach ( $ignore as $domain ) {
			if ( '' !== $domain && ( $host === $domain || str_ends_with( $host, '.' . $domain ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Post content in the forms a URL can take once saved: block-attribute
	 * JSON escapes undone FIRST, then entity-decoded. Matching against this
	 * means editors' links count whether they were typed in the classic
	 * editor, a block, or a shortcode attribute.
	 *
	 * Order matters: for users without unfiltered_html, kses entity-encodes
	 * a block attribute before the serializer escapes it, so "a&b" is saved
	 * as a JSON-escaped "a&amp;b" — only unescaping, then decoding, gets back
	 * to "a&b".
	 */
	public static function haystack( string $content ): string {
		// The escapes the block serializers (PHP and JS) emit, plus \/.
		$json    = str_replace(
			[ '\\u0026', '\\u002d', '\\u003c', '\\u003e', '\\u0022', '\\/' ],
			[ '&', '-', '<', '>', '"', '/' ],
			$content
		);
		$decoded = html_entity_decode( $json, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		// Image and video sources are in the post but aren't links.
		return (string) preg_replace( '/(?<![\w-])(?:src|srcset|poster|data-src|data-srcset|data-lazy-src|data-lazy-srcset)\s*=\s*(?:"[^"]*"|\'[^\']*\')/i', ' ', $decoded );
	}

	public static function siteHost(): string {
		return self::host( (string) home_url( '/' ) ) ?? '';
	}

	/** @return string[] */
	public function ignoreDomains(): array {
		$out = [];
		foreach ( Scope::tokens( strtolower( $this->options->str( 'clicks.ignore_domains' ) ) ) as $token ) {
			// Accept "https://x.com/foo" or "www.x.com" as well as bare hosts.
			$host  = self::host( str_contains( $token, '://' ) ? $token : 'https://' . $token );
			$out[] = $host ?? '';
		}
		return array_values( array_unique( array_filter( $out ) ) );
	}
}
