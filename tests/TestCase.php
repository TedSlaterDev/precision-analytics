<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase as BaseTestCase;

/**
 * Base test case: sets up Brain Monkey and stubs the WP functions used widely.
 */
abstract class TestCase extends BaseTestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		Functions\when( '__' )->returnArg( 1 );
		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'sanitize_text_field' )->returnArg( 1 );
		Functions\when( 'wp_unslash' )->returnArg( 1 );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'wp_cache_get' )->justReturn( false ); // Non-persistent cache: always a miss.
		Functions\when( 'wp_cache_set' )->justReturn( true );
		// Always defined, so function_exists() guards in src see the same thing in every test.
		Functions\when( 'wp_timezone' )->alias( static fn() => new \DateTimeZone( 'UTC' ) );
		Functions\when( 'wp_timezone_string' )->justReturn( 'UTC' );
		// No persistent object cache unless a test sets one up (FakeGoogle, DataApiClientTest).
		Functions\when( 'get_post_time' )->alias( static fn( $format = 'U' ) => 'U' === $format ? time() - 2 * 86400 : gmdate( (string) $format, time() - 2 * 86400 ) ); // Published two days ago.
		Functions\when( 'wp_using_ext_object_cache' )->justReturn( false );
		Functions\when( 'wp_cache_get' )->justReturn( false );
		Functions\when( 'wp_cache_set' )->justReturn( true );
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		Functions\when( 'home_url' )->alias( static fn( $path = '' ) => 'https://example.test' . ( '' === $path ? '' : '/' . ltrim( (string) $path, '/' ) ) );
		Functions\when( 'get_bloginfo' )->justReturn( 'Example Site' );
		Functions\when( 'is_post_publicly_viewable' )->justReturn( true );
		Functions\when( 'is_preview' )->justReturn( false );
		Functions\when( 'wp_is_serving_rest_request' )->justReturn( false );
		Functions\when( '_prime_post_caches' )->justReturn( null );
		Functions\when( 'cache_users' )->justReturn( null );
		Functions\when( 'wp_sprintf_l' )->alias( static fn( $pattern, $items ) => implode( ', ', (array) $items ) );
		Functions\when( 'is_singular' )->justReturn( false );
		Functions\when( 'get_queried_object' )->justReturn( null );
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\when( 'urlencode_deep' )->alias( static fn( $v ) => is_array( $v ) ? array_map( 'urlencode', $v ) : urlencode( (string) $v ) );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}
}
