<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\PrecisionAnalytics\Clicks\Endpoint;
use OrchardGrove\PrecisionAnalytics\Clicks\Links;
use OrchardGrove\PrecisionAnalytics\Clicks\Scope;
use OrchardGrove\PrecisionAnalytics\Settings\Options;
use WP_Post;

/**
 * Scope rules + the endpoint's accept/reject decision. Each rejection
 * reason is pinned, because each one is what keeps a sponsor's numbers
 * honest (bots, forged links, posts outside the promoted set).
 */
final class ClicksScopeAndEndpointTest extends TestCase {

	private const PROMOTED_AUTHOR = 90;
	private const UA              = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36';
	private const AFF             = 'https://www.yrxtrk.com/click?offer=7';

	/** @param array<string,mixed> $clicks */
	private function options( array $clicks ): Options {
		Functions\when( 'get_option' )->justReturn( [ 'clicks' => $clicks ] );
		return new Options();
	}

	private function user( int $id ): object {
		return (object) [ 'ID' => $id, 'display_name' => 'Promoted Post' ];
	}

	private function promotedPost( array $props = [] ): WP_Post {
		return new WP_Post(
			$props + [
				'ID'           => 501,
				'post_author'  => self::PROMOTED_AUTHOR,
				'post_status'  => 'publish',
				'post_content' => '<p>Stop overpaying. <a href="' . self::AFF . '">Compare quotes</a>.</p>',
			]
		);
	}

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'home_url' )->justReturn( 'https://www.thegatewaypundit.com/' );
		Functions\when( 'sanitize_title' )->alias( static fn( $s ) => strtolower( trim( (string) $s ) ) );
		Functions\when( 'get_user_by' )->alias(
			fn( $field, $value ) => ( 'slug' === $field && 'promotedpost' === $value ) ? $this->user( self::PROMOTED_AUTHOR ) : false
		);
		Functions\when( 'has_category' )->justReturn( false );
		Functions\when( 'has_tag' )->justReturn( false );
	}

	// --- Scope -------------------------------------------------------------------

	public function testNoRulesMeansNothingIsTracked(): void {
		$scope = new Scope( $this->options( [ 'enabled' => true ] ) );
		$this->assertFalse( $scope->hasRules() );
		$this->assertFalse( $scope->matches( $this->promotedPost() ) );
	}

	public function testAuthorBySlugLoginOrId(): void {
		$this->assertTrue( ( new Scope( $this->options( [ 'authors' => 'promotedpost' ] ) ) )->matches( $this->promotedPost() ) );
		$this->assertTrue( ( new Scope( $this->options( [ 'authors' => '90' ] ) ) )->matches( $this->promotedPost() ) );
		$this->assertFalse( ( new Scope( $this->options( [ 'authors' => 'promotedpost' ] ) ) )->matches( $this->promotedPost( [ 'post_author' => 7 ] ) ) );
	}

	public function testUnknownAuthorTokensAreIgnoredNotFatal(): void {
		$scope = new Scope( $this->options( [ 'authors' => 'nosuchuser, promotedpost' ] ) );
		$this->assertSame( [ self::PROMOTED_AUTHOR ], $scope->authorIds() );
	}

	public function testCategoryOrTagRuleMatches(): void {
		Functions\when( 'has_category' )->alias( static fn( $slugs ) => in_array( 'sponsored', (array) $slugs, true ) );
		$this->assertTrue( ( new Scope( $this->options( [ 'categories' => 'Sponsored' ] ) ) )->matches( $this->promotedPost( [ 'post_author' => 7 ] ) ) );

		Functions\when( 'has_tag' )->alias( static fn( $slugs ) => in_array( 'affiliate', (array) $slugs, true ) );
		$this->assertTrue( ( new Scope( $this->options( [ 'tags' => 'affiliate' ] ) ) )->matches( $this->promotedPost( [ 'post_author' => 7 ] ) ) );
	}

	public function testUnpublishedPostsNeverMatch(): void {
		$scope = new Scope( $this->options( [ 'authors' => 'promotedpost' ] ) );
		$this->assertFalse( $scope->matches( $this->promotedPost( [ 'post_status' => 'draft' ] ) ) );
		$this->assertFalse( $scope->matches( $this->promotedPost( [ 'post_status' => 'private' ] ) ) );
	}

	public function testTokensSplitOnCommasAndWhitespace(): void {
		$this->assertSame( [ 'a', 'b', 'c' ], Scope::tokens( " a, b\nc ,, a " ) );
	}

	// --- Endpoint::evaluate ------------------------------------------------------

	private function endpoint( array $clicks = [] ): Endpoint {
		$options = $this->options( $clicks + [ 'enabled' => true, 'authors' => 'promotedpost', 'ignore_domains' => "x.com\nfacebook.com" ] );
		return new Endpoint( $options, new Scope( $options ), new Links( $options ) );
	}

	public function testValidClickIsAccepted(): void {
		$this->assertSame( 'ok', $this->endpoint()->evaluate( [ 'p' => 501, 'u' => self::AFF ], $this->promotedPost(), self::UA ) );
	}

	public function testDisabledTrackingRejectsEverything(): void {
		$this->assertSame( 'disabled', $this->endpoint( [ 'enabled' => false ] )->evaluate( [ 'p' => 501, 'u' => self::AFF ], $this->promotedPost(), self::UA ) );
	}

	public function testMalformedPayloadsAreRejected(): void {
		$e = $this->endpoint();
		$this->assertSame( 'invalid', $e->evaluate( [], $this->promotedPost(), self::UA ) );
		$this->assertSame( 'invalid', $e->evaluate( [ 'p' => 501 ], $this->promotedPost(), self::UA ) );
		$this->assertSame( 'invalid', $e->evaluate( [ 'p' => 501, 'u' => [ 'x' ] ], $this->promotedPost(), self::UA ) );
		$this->assertSame( 'invalid', $e->evaluate( [ 'p' => [ 501 ], 'u' => self::AFF ], $this->promotedPost(), self::UA ) );
	}

	public function testBotsAndEmptyUserAgentsAreRejected(): void {
		$e = $this->endpoint();
		foreach ( [ '', 'Googlebot/2.1', 'curl/8.4.0', 'Mozilla/5.0 HeadlessChrome/124.0', 'python-requests/2.31' ] as $ua ) {
			$this->assertSame( 'bot', $e->evaluate( [ 'p' => 501, 'u' => self::AFF ], $this->promotedPost(), $ua ), $ua );
		}
	}

	public function testMissingOrMismatchedPostIsRejected(): void {
		$e = $this->endpoint();
		$this->assertSame( 'no-post', $e->evaluate( [ 'p' => 501, 'u' => self::AFF ], null, self::UA ) );
		$this->assertSame( 'no-post', $e->evaluate( [ 'p' => 999, 'u' => self::AFF ], $this->promotedPost(), self::UA ) );
	}

	public function testPostOutsideScopeIsRejected(): void {
		$this->assertSame( 'out-of-scope', $this->endpoint()->evaluate( [ 'p' => 501, 'u' => self::AFF ], $this->promotedPost( [ 'post_author' => 7 ] ), self::UA ) );
	}

	public function testLinksTheArticleDoesNotContainAreRejected(): void {
		$e = $this->endpoint();
		// Forged destination.
		$this->assertSame( 'untracked-link', $e->evaluate( [ 'p' => 501, 'u' => 'https://evil.example/' ], $this->promotedPost(), self::UA ) );
		// A share-button URL: real click, but not an authored link.
		$this->assertSame( 'untracked-link', $e->evaluate( [ 'p' => 501, 'u' => 'https://truthsocial.com/share?url=x' ], $this->promotedPost(), self::UA ) );
	}

	public function testIgnoredDomainInsideTheArticleIsRejected(): void {
		$post = $this->promotedPost( [ 'post_content' => '<a href="https://x.com/tgp">Follow us</a> <a href="' . self::AFF . '">deal</a>' ] );
		$this->assertSame( 'untracked-link', $this->endpoint()->evaluate( [ 'p' => 501, 'u' => 'https://x.com/tgp' ], $post, self::UA ) );
		$this->assertSame( 'ok', $this->endpoint()->evaluate( [ 'p' => 501, 'u' => self::AFF ], $post, self::UA ) );
	}

	// --- Views -------------------------------------------------------------------

	public function testBeaconKindIsDecidedByShape(): void {
		$this->assertTrue( Endpoint::isView( [ 'p' => 501, 'v' => 1 ] ) );
		$this->assertFalse( Endpoint::isView( [ 'p' => 501, 'v' => 1, 'u' => self::AFF ] ), 'A URL makes it a click.' );
		$this->assertFalse( Endpoint::isView( [ 'p' => 501 ] ) );
		$this->assertFalse( Endpoint::isView( [ 'p' => 501, 'v' => 0 ] ) );
	}

	public function testViewOfAnInScopePostIsAccepted(): void {
		$this->assertSame( 'ok', $this->endpoint()->evaluateView( [ 'p' => 501, 'v' => 1, 'r' => 10 ], $this->promotedPost(), self::UA ) );
	}

	public function testViewsPassTheSameGatesAsClicks(): void {
		$e = $this->endpoint();
		$v = [ 'p' => 501, 'v' => 1, 'r' => 10 ];
		$this->assertSame( 'disabled', $this->endpoint( [ 'enabled' => false ] )->evaluateView( $v, $this->promotedPost(), self::UA ) );
		$this->assertSame( 'views-off', $this->endpoint( [ 'view_sample' => 0 ] )->evaluateView( $v, $this->promotedPost(), self::UA ) );
		$this->assertSame( 'invalid', $e->evaluateView( [ 'v' => 1, 'r' => 10 ], $this->promotedPost(), self::UA ) );
		$this->assertSame( 'invalid', $e->evaluateView( [ 'p' => [ 501 ], 'v' => 1, 'r' => 10 ], $this->promotedPost(), self::UA ) );
		$this->assertSame( 'bot', $e->evaluateView( $v, $this->promotedPost(), 'Googlebot/2.1' ) );
		$this->assertSame( 'no-post', $e->evaluateView( [ 'p' => 999 ] + $v, $this->promotedPost(), self::UA ) );
		$this->assertSame( 'out-of-scope', $e->evaluateView( $v, $this->promotedPost( [ 'post_author' => 7 ] ), self::UA ) );
		$this->assertSame( 'out-of-scope', $e->evaluateView( $v, $this->promotedPost( [ 'post_status' => 'draft' ] ), self::UA ) );
	}

	public function testViewBeaconMustCarryAValidPageRate(): void {
		$e = $this->endpoint();
		foreach ( [ 'missing' => null, 'zero' => 0, 'negative' => -5, 'too big' => 1001, 'string' => '10', 'float' => 2.5 ] as $label => $rate ) {
			$payload = [ 'p' => 501, 'v' => 1 ] + ( null === $rate ? [] : [ 'r' => $rate ] );
			$this->assertSame( 'invalid', $e->evaluateView( $payload, $this->promotedPost(), self::UA ), $label );
		}
		$this->assertSame( 'ok', $e->evaluateView( [ 'p' => 501, 'v' => 1, 'r' => 1 ], $this->promotedPost(), self::UA ) );
		$this->assertSame( 'ok', $e->evaluateView( [ 'p' => 501, 'v' => 1, 'r' => 1000 ], $this->promotedPost(), self::UA ) );
	}

	public function testViewWeightIsTheLowerOfPageRateAndSetting(): void {
		$e = $this->endpoint( [ 'view_sample' => 10 ] );
		$this->assertSame( 10, $e->viewWeight( 10 ), 'Current pages: 1 in 10 counts as 10.' );
		$this->assertSame( 1, $e->viewWeight( 1 ), 'A page cached when every view was counted still counts each as 1 after the setting rises.' );
		$this->assertSame( 10, $e->viewWeight( 1000 ), 'A client claiming a bigger rate gets the setting, no more.' );
		$this->assertSame( 5, $this->endpoint( [ 'view_sample' => 5 ] )->viewWeight( 10 ), 'After a decrease, stale pages undercount (the safe direction).' );
	}

	// --- Request origin, networks, limits, header --------------------------------

	public function testBeaconsFromOtherSitesAreRefused(): void {
		$hosts = [ 'thegatewaypundit.com' ];
		// Sec-Fetch-Site is decisive when present.
		$this->assertTrue( Endpoint::fromThisSite( 'same-origin', '', $hosts ) );
		$this->assertTrue( Endpoint::fromThisSite( 'same-site', 'https://evil.example', $hosts ), 'www vs apex is same-site.' );
		$this->assertTrue( Endpoint::fromThisSite( 'none', '', $hosts ) );
		$this->assertFalse( Endpoint::fromThisSite( 'cross-site', 'https://www.thegatewaypundit.com', $hosts ), 'The browser\'s own verdict wins.' );
		$this->assertFalse( Endpoint::fromThisSite( ' Cross-Site ', '', $hosts ) );
		// Fallback to Origin for browsers that don't send Sec-Fetch-Site.
		$this->assertTrue( Endpoint::fromThisSite( '', 'https://www.thegatewaypundit.com', $hosts ) );
		$this->assertTrue( Endpoint::fromThisSite( '', 'https://staging.thegatewaypundit.com', $hosts ), 'Subdomain.' );
		$this->assertFalse( Endpoint::fromThisSite( '', 'https://evil.example', $hosts ) );
		$this->assertFalse( Endpoint::fromThisSite( '', 'https://thegatewaypundit.com.evil.example', $hosts ), 'Suffix trick.' );
		$this->assertFalse( Endpoint::fromThisSite( '', 'not a url', $hosts ) );
		// No evidence either way is allowed: no headers, or Origin "null" (Referrer-Policy: no-referrer pages).
		$this->assertTrue( Endpoint::fromThisSite( '', '', $hosts ) );
		$this->assertTrue( Endpoint::fromThisSite( '', 'null', $hosts ) );
	}

	public function testNetworksGroupIpv6ByItsSlash64(): void {
		$this->assertSame( '203.0.113.9', Endpoint::networkKey( '203.0.113.9' ) );
		$a = Endpoint::networkKey( '2001:db8:1234:5678::1' );
		$this->assertSame( $a, Endpoint::networkKey( '2001:db8:1234:5678:ffff:eeee:dddd:cccc' ), 'Same /64, rotated interface ID.' );
		$this->assertNotSame( $a, Endpoint::networkKey( '2001:db8:1234:5679::1' ), 'Next /64 is a different network.' );
		$this->assertSame( '', Endpoint::networkKey( '' ) );
	}

	public function testLimitsCanBeFilteredButNotBelowOne(): void {
		$this->assertSame( Endpoint::LIMITS, Endpoint::limits() );
		Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => 'precision_analytics/clicks_limits' === $hook ? [ 'net_clicks' => 500, 'net_views' => 0, 'bogus' => 9 ] : $value );
		$limits = Endpoint::limits();
		$this->assertSame( 500, $limits['net_clicks'] );
		$this->assertSame( 1, $limits['net_views'] );
		$this->assertSame( Endpoint::LIMITS['visitor_clicks'], $limits['visitor_clicks'] );
		$this->assertArrayNotHasKey( 'bogus', $limits );
	}

	public function testReasonHeaderHidesOutcomesUnlessDebugging(): void {
		Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => 'precision_analytics/clicks_debug' === $hook ? false : $value );
		$this->assertSame( 'ok', Endpoint::reasonHeader( 'counted' ) );
		$this->assertSame( 'ok', Endpoint::reasonHeader( 'rate-limited' ) );
		$this->assertSame( 'probe', Endpoint::reasonHeader( 'probe' ), 'The settings screen\'s check still works.' );
		Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => 'precision_analytics/clicks_debug' === $hook ? true : $value );
		$this->assertSame( 'rate-limited', Endpoint::reasonHeader( 'rate-limited' ) );
	}

	public function testViewWeightComesFromTheServerSettingClamped(): void {
		$this->assertSame( 10, $this->endpoint()->viewRate(), 'Default 1 in 10.' );
		$this->assertSame( 1, $this->endpoint( [ 'view_sample' => 1 ] )->viewRate() );
		$this->assertSame( 1000, $this->endpoint( [ 'view_sample' => 50000 ] )->viewRate() );
		$this->assertSame( 0, $this->endpoint( [ 'view_sample' => -4 ] )->viewRate() );
	}
}
