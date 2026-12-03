<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\PrecisionAnalytics\Reporting\Auth\ServiceAccountKey;
use OrchardGrove\PrecisionAnalytics\Reporting\Explorer;
use OrchardGrove\PrecisionAnalytics\Reporting\Reports;
use OrchardGrove\PrecisionAnalytics\Settings\Options;

/**
 * A connected site (service account, property 123) whose Data API calls go
 * to $this->google(url, body) => [status, reply] — by default answering each
 * report (batched or not) with $this->report(request); requests are recorded
 * in $this->calls, options and transients (with their TTLs) live in arrays,
 * and the object cache is non-persistent unless a test says otherwise.
 */
trait FakeGoogle {

	private static string $pem = '';

	/** @var array<string,mixed> */
	private array $options = [];

	/** @var array<string,mixed> */
	private array $transients = [];

	/** @var array<int,array{url:string,body:array}> Data API requests. */
	private array $calls = [];

	/** @var callable(string,array):array{0:int,1:mixed} */
	private $google;

	/** @var callable(array):array One report's reply (used by the default $google). */
	private $report;

	/** @var array<string,int> TTL of each set_transient(), by name. */
	private array $ttls = [];

	/** @var array<string,mixed> A persistent object cache, when $persistent. */
	private array $objectCache = [];

	/** @var array<string,int> Object-cache TTLs by "group:key". */
	private array $objectTtls = [];

	private bool $persistent = false;

	/** @var array<int,string> Posts the fake database calls recent (ID => title). */
	private array $recentPosts = [];

	/** @return array<int,string> */
	public function recentPosts(): array {
		return $this->recentPosts;
	}

	/** A stored option as the database holds it (serialized), or null — for the fake $wpdb. */
	public function storedOptionRaw( string $name ): ?string {
		return array_key_exists( $name, $this->options ) ? serialize( $this->options[ $name ] ) : null;
	}

	/**
	 * The site view counter's rows, for the fake $wpdb: [post ID, hour start,
	 * views] — the counter query asks for the posts and hours it wants.
	 *
	 * @var array<int,array{0:int,1:int,2:int}>
	 */
	public array $counterRows = [];

	/** @var array<int,int> Post ID => author ID, for the counter's per-author query. */
	public array $counterAuthors = [];

	/** @return array<int,array<string,mixed>> */
	public function counterResults( string $sql, array $args ): array {
		$out = [];
		if ( str_contains( $sql, 'ROUND(SUM(CASE WHEN hour' ) ) {
			// Store::windowViews(): [first hour, its share, first hour, limit], or with an end:
			// [last hour, its share, first hour, its share, first hour, end, limit].
			$closed            = 7 === count( $args );
			[ $last, $tail ]   = $closed ? [ (int) $args[0], (float) $args[1] ] : [ -1, 1.0 ];
			[ $first, $share ] = $closed ? [ (int) $args[2], (float) $args[3] ] : [ (int) $args[0], (float) $args[1] ];
			$to                = $closed ? (int) $args[5] : PHP_INT_MAX;
			$sum               = [];
			foreach ( $this->counterRows as [ $id, $hour, $views ] ) {
				if ( $hour >= $first && $hour < $to ) {
					$sum[ $id ] = ( $sum[ $id ] ?? 0 ) + $views * ( $hour === $last ? $tail : ( $hour === $first ? $share : 1 ) );
				}
			}
			arsort( $sum );
			foreach ( array_slice( $sum, 0, (int) end( $args ), true ) as $id => $views ) {
				$out[] = [ 'post_id' => (string) $id, 'views' => (string) round( $views ) ];
			}
			return $out;
		}
		if ( str_contains( $sql, 'MIN(c.hour)' ) ) {
			// Store::authorSpan(): [first hour, last hour, author] — each post's views in those whole hours.
			[ $from, $last, $author ] = array_map( 'intval', $args );
			$sum                      = [];
			foreach ( $this->counterRows as [ $id, $hour, $views ] ) {
				if ( $hour >= $from && $hour <= $last && $author === ( $this->counterAuthors[ $id ] ?? 0 ) ) {
					$sum[ $id ] = [ 'views' => ( $sum[ $id ]['views'] ?? 0 ) + $views, 'first' => min( $sum[ $id ]['first'] ?? PHP_INT_MAX, $hour ) ];
				}
			}
			foreach ( $sum as $id => $row ) {
				$out[] = [ 'post_id' => (string) $id, 'views' => (string) $row['views'], 'first' => (string) $row['first'] ];
			}
			return $out;
		}
		if ( str_contains( $sql, '(post_id = %d AND hour >= %d AND hour <= %d)' ) ) {
			// Store::spans(): [post ID, first hour, last hour] for each post.
			$sum = [];
			foreach ( array_chunk( array_map( 'intval', $args ), 3 ) as [ $want, $from, $last ] ) {
				foreach ( $this->counterRows as [ $id, $hour, $views ] ) {
					if ( $id === $want && $hour >= $from && $hour <= $last ) {
						$sum[ $id ] = [ 'views' => ( $sum[ $id ]['views'] ?? 0 ) + $views, 'first' => min( $sum[ $id ]['first'] ?? PHP_INT_MAX, $hour ) ];
					}
				}
			}
			foreach ( $sum as $id => $row ) {
				$out[] = [ 'post_id' => (string) $id, 'views' => (string) $row['views'], 'first' => (string) $row['first'] ];
			}
			return $out;
		}
		if ( str_contains( $sql, 'GROUP BY hour' ) ) {
			// Store::hoursOf(): [post IDs…, first hour, last hour] — the posts' views added up by hour.
			$args  = array_map( 'intval', $args );
			$last  = (int) array_pop( $args );
			$first = (int) array_pop( $args );
			$sum   = [];
			foreach ( $this->counterRows as [ $id, $hour, $views ] ) {
				if ( in_array( $id, $args, true ) && $hour >= $first && $hour <= $last ) {
					$sum[ $hour ] = ( $sum[ $hour ] ?? 0 ) + $views;
				}
			}
			foreach ( $sum as $hour => $views ) {
				$out[] = [ 'hour' => (string) $hour, 'views' => (string) $views ];
			}
			return $out;
		}
		if ( str_contains( $sql, 'post_author' ) ) {
			[ $from, $author ] = array_map( 'intval', $args );
			foreach ( $this->counterRows as [ $id, $hour, $views ] ) {
				if ( $hour >= $from && $author === ( $this->counterAuthors[ $id ] ?? 0 ) ) {
					$out[] = [ 'post_id' => (string) $id, 'hour' => (string) $hour, 'views' => (string) $views ];
				}
			}
			return $out;
		}
		if ( str_contains( $sql, 'GROUP BY post_id' ) ) {
			foreach ( $this->counterRows as [ $id, $hour, $views ] ) {
				if ( in_array( $id, $args, true ) ) {
					$row       = $out[ $id ] ?? [ 'post_id' => (string) $id, 'views' => 0, 'samples' => 0, 'first' => $hour ];
					$row['views']   += $views;
					$row['samples'] += 1;
					$row['first']    = min( $row['first'], $hour );
					$out[ $id ]      = $row;
				}
			}
			return array_values( $out );
		}
		$from = (int) end( $args );
		$ids  = array_slice( $args, 0, -1 );
		foreach ( $this->counterRows as [ $id, $hour, $views ] ) {
			if ( in_array( $id, $ids, true ) && $hour >= $from ) {
				$out[] = [ 'post_id' => (string) $id, 'hour' => (string) $hour, 'views' => (string) $views ];
			}
		}
		return $out;
	}

	/** Call from setUp() after parent::setUp(). */
	private function setUpFakeGoogle(): void {
		if ( '' === self::$pem ) {
			$pair = openssl_pkey_new( [ 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA ] );
			openssl_pkey_export( $pair, $pem );
			self::$pem = $pem;
		}
		Functions\when( 'wp_salt' )->justReturn( 'salt' );
		$this->transients  = [];
		$this->ttls        = [];
		$this->calls       = [];
		$this->objectCache = [];
		$this->objectTtls  = [];
		$this->persistent  = false;
		$this->report      = static fn() => [ 'rows' => [] ];
		$this->google      = function ( $url, $body ) {
			if ( str_ends_with( $url, ':batchRunReports' ) ) {
				return [ 200, [ 'reports' => array_map( fn( $request ) => ( $this->report )( $request ), (array) ( $body['requests'] ?? [] ) ) ] ];
			}
			return [ 200, ( $this->report )( $body ) ];
		};
		$this->options    = [
			Options::OPTION => [
				'attributes' => [ 'author' => true ],
				'reporting'  => [
					'enabled'              => true,
					'auth_method'          => 'service_account',
					'property_id'          => '123',
					'host_filter'          => false, // Request bodies stay as built; host tests turn it on.
					'service_account_json' => ServiceAccountKey::seal(
						(string) json_encode(
							[
								'type'           => 'service_account',
								'project_id'     => 'p',
								'private_key_id' => 'k1',
								'private_key'    => self::$pem,
								'client_email'   => 'pa@p.iam.gserviceaccount.com',
							]
						)
					),
				],
			],
		];
		Functions\when( 'get_option' )->alias( fn( $name, $default = false ) => $this->options[ $name ] ?? $default );
		Functions\when( 'maybe_unserialize' )->alias( static fn( $v ) => is_string( $v ) && false !== ( $u = @unserialize( $v ) ) ? $u : $v ); // phpcs:ignore
		Functions\when( 'update_option' )->alias(
			function ( $name, $value ) {
				$this->options[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'get_transient' )->alias( fn( $name ) => $this->transients[ $name ] ?? false );
		Functions\when( 'set_transient' )->alias(
			function ( $name, $value, $ttl = 0 ) {
				$this->transients[ $name ] = $value;
				$this->ttls[ $name ]       = (int) $ttl;
				return true;
			}
		);
		Functions\when( 'delete_transient' )->alias(
			function ( $name ) {
				unset( $this->transients[ $name ] );
				return true;
			}
		);
		Functions\when( 'wp_using_ext_object_cache' )->alias( fn() => $this->persistent );
		Functions\when( 'wp_cache_add' )->alias(
			function ( $key, $value, $group = '' ) {
				if ( array_key_exists( "$group:$key", $this->objectCache ) ) {
					return false;
				}
				$this->objectCache[ "$group:$key" ] = $value;
				return true;
			}
		);
		Functions\when( 'wp_cache_get' )->alias( fn( $key, $group = '' ) => $this->objectCache[ "$group:$key" ] ?? false );
		Functions\when( 'wp_cache_set' )->alias(
			function ( $key, $value, $group = '', $ttl = 0 ) {
				$this->objectCache[ "$group:$key" ] = $value;
				$this->objectTtls[ "$group:$key" ]  = (int) $ttl;
				return true;
			}
		);
		Functions\when( 'wp_cache_delete' )->alias(
			function ( $key, $group = '' ) {
				unset( $this->objectCache[ "$group:$key" ] );
				return true;
			}
		);
		Functions\when( 'wp_cache_incr' )->alias(
			function ( $key, $by = 1, $group = '' ) {
				if ( ! array_key_exists( "$group:$key", $this->objectCache ) ) {
					return false;
				}
				$this->objectCache[ "$group:$key" ] = (int) $this->objectCache[ "$group:$key" ] + $by;
				return $this->objectCache[ "$group:$key" ];
			}
		);
		Functions\when( 'wp_remote_post' )->alias(
			function ( $url, $args ) {
				if ( str_contains( $url, 'oauth2.googleapis.com' ) ) {
					return [ 'code' => 200, 'body' => '{"access_token":"t","expires_in":3600}' ];
				}
				$body          = json_decode( $args['body'], true );
				$this->calls[] = [ 'url' => $url, 'body' => $body ];
				[ $code, $reply ] = ( $this->google )( $url, $body );
				return [ 'code' => $code, 'body' => json_encode( $reply ) ];
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( static fn( $r ) => $r['code'] );
		Functions\when( 'wp_remote_retrieve_body' )->alias( static fn( $r ) => $r['body'] );

		// Recent posts for Live's title links: $this->recentPosts (ID => title).
		$this->recentPosts = [];
		Functions\when( 'get_post_types' )->justReturn( [ 'post' => 'post', 'page' => 'page', 'attachment' => 'attachment' ] );
		$test            = $this;
		$GLOBALS['wpdb'] = new class( $test ) {
			public string $posts      = 'wp_posts';
			public string $prefix     = 'wp_';
			public string $last_error = '';
			/** @var array<int,mixed> */
			public array $prepared = [];
			public function __construct( private object $test ) {}
			public function prepare( string $sql, ...$args ): string {
				$this->prepared = is_array( $args[0] ?? null ) ? $args[0] : $args;
				return $sql;
			}
			/** @return array<int,array<string,mixed>> */
			public function get_var( string $sql ): ?string {
				return str_contains( $sql, 'option_value' ) ? $this->test->storedOptionRaw( (string) ( $this->prepared[0] ?? '' ) ) : null;
			}
			public string $options = 'wp_options';
			public function esc_like( string $text ): string {
				return addcslashes( $text, '_%\\' );
			}
			public function get_results( string $sql ): array {
				if ( str_contains( $sql, 'wp_pa_pageviews' ) ) {
					return $this->test->counterResults( $sql, $this->prepared );
				}
				$rows = [];
				foreach ( $this->test->recentPosts() as $id => $title ) {
					$rows[] = [ 'ID' => (string) $id, 'post_title' => $title ];
				}
				return $rows;
			}
		};
	}

	private function explorer(): Explorer {
		$options = new Options();
		return new Explorer( $options, new Reports( $options ) );
	}

	/**
	 * The recorded requests (each report of a batch on its own) whose first
	 * dimension is $dimension.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function requestsFor( string $dimension ): array {
		$out = [];
		foreach ( $this->calls as $call ) {
			foreach ( isset( $call['body']['requests'] ) ? $call['body']['requests'] : [ $call['body'] ] as $request ) {
				if ( $dimension === ( $request['dimensions'][0]['name'] ?? '' ) ) {
					$out[] = $request;
				}
			}
		}
		return $out;
	}

	/** A GA4 row: dimension values then metric values. */
	private static function row( array $dims, array $metrics ): array {
		return [
			'dimensionValues' => array_map( static fn( $v ) => [ 'value' => (string) $v ], $dims ),
			'metricValues'    => array_map( static fn( $v ) => [ 'value' => (string) $v ], $metrics ),
		];
	}
}
