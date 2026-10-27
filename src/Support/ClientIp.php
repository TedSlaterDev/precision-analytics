<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Support;

defined( 'ABSPATH' ) || exit;

/**
 * The visitor's IP address, for the click caps and the sampling coin — never
 * stored.
 *
 * REMOTE_ADDR, except when the request reached PHP straight from a Cloudflare
 * edge: then Cloudflare's CF-Connecting-IP header names the visitor. The
 * header is trusted only from Cloudflare's own addresses, so a client talking
 * to the origin directly can't choose its identity with it. Other proxies
 * (X-Forwarded-For, a load balancer) are site-specific: use the
 * precision_analytics/client_ip filter.
 */
final class ClientIp {

	/** Cloudflare's published edge ranges (cloudflare.com/ips). */
	private const CLOUDFLARE = [
		'173.245.48.0/20',
		'103.21.244.0/22',
		'103.22.200.0/22',
		'103.31.4.0/22',
		'141.101.64.0/18',
		'108.162.192.0/18',
		'190.93.240.0/20',
		'188.114.96.0/20',
		'197.234.240.0/22',
		'198.41.128.0/17',
		'162.158.0.0/15',
		'104.16.0.0/13',
		'104.24.0.0/14',
		'172.64.0.0/13',
		'131.0.72.0/22',
		'2400:cb00::/32',
		'2606:4700::/32',
		'2803:f800::/32',
		'2405:b500::/32',
		'2405:8100::/32',
		'2a06:98c0::/29',
		'2c0f:f248::/32',
	];

	public static function get(): string {
		$remote = self::server( 'REMOTE_ADDR' );
		$ip     = $remote;
		if ( self::isCloudflare( $remote ) ) {
			$visitor = self::server( 'HTTP_CF_CONNECTING_IP' );
			if ( self::valid( $visitor ) ) {
				$ip = $visitor;
			}
		}
		/**
		 * The visitor's IP address. Return a valid IP; anything else is ignored.
		 *
		 * @param string $ip     REMOTE_ADDR, or CF-Connecting-IP behind Cloudflare.
		 * @param string $remote REMOTE_ADDR as PHP received it.
		 */
		$filtered = apply_filters( 'precision_analytics/client_ip', $ip, $remote );
		return is_string( $filtered ) && self::valid( $filtered ) ? $filtered : $ip;
	}

	/**
	 * Whether $ip can't tell visitors apart: missing, private or reserved (a
	 * proxy or load balancer in front of PHP). A public address in a
	 * Cloudflare range is NOT shared on its own: Cloudflare Worker requests
	 * arrive from such addresses (as their own client IP), and keying them by
	 * the User-Agent would let a Worker reset every cap at will.
	 */
	public static function isShared( string $ip ): bool {
		return false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
	}

	/**
	 * Whether $ip (from get()) is a Cloudflare edge standing in for visitors:
	 * REMOTE_ADDR is Cloudflare's but no usable CF-Connecting-IP arrived, so
	 * every visitor behind that edge looks the same.
	 */
	public static function edgeWithoutVisitor( string $ip ): bool {
		$remote = self::server( 'REMOTE_ADDR' );
		return $ip === $remote && self::isCloudflare( $remote ) && ! self::valid( self::server( 'HTTP_CF_CONNECTING_IP' ) );
	}

	/** Whether this request's client address can't tell visitors apart (see isShared(), edgeWithoutVisitor()). */
	public static function sharedRequest(): bool {
		$ip = self::get();
		return self::isShared( $ip ) || self::edgeWithoutVisitor( $ip );
	}

	public static function isCloudflare( string $ip ): bool {
		if ( ! self::valid( $ip ) ) {
			return false;
		}
		$packed = (string) inet_pton( $ip );
		foreach ( self::CLOUDFLARE as $range ) {
			if ( self::inRange( $packed, $range ) ) {
				return true;
			}
		}
		return false;
	}

	/** Whether the packed address $packed is inside $cidr (same family only). */
	public static function inRange( string $packed, string $cidr ): bool {
		[ $net, $bits ] = explode( '/', $cidr ) + [ '', '' ];
		$base           = self::valid( $net ) ? (string) inet_pton( $net ) : '';
		if ( '' === $base || strlen( $base ) !== strlen( $packed ) ) {
			return false;
		}
		$bits  = (int) $bits;
		$bytes = intdiv( $bits, 8 );
		if ( substr( $packed, 0, $bytes ) !== substr( $base, 0, $bytes ) ) {
			return false;
		}
		$rest = $bits % 8;
		if ( 0 === $rest ) {
			return true;
		}
		$mask = ( 0xff << ( 8 - $rest ) ) & 0xff;
		return ( ord( $packed[ $bytes ] ) & $mask ) === ( ord( $base[ $bytes ] ) & $mask );
	}

	private static function valid( string $ip ): bool {
		return false !== filter_var( $ip, FILTER_VALIDATE_IP );
	}

	private static function server( string $name ): string {
		return isset( $_SERVER[ $name ] ) ? trim( sanitize_text_field( wp_unslash( $_SERVER[ $name ] ) ) ) : '';
	}
}
