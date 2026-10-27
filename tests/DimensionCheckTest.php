<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\PrecisionAnalytics\Reporting\Reports;
use OrchardGrove\PrecisionAnalytics\Settings\DimensionCheck;
use OrchardGrove\PrecisionAnalytics\Settings\Options;
use OrchardGrove\PrecisionAnalytics\Settings\SettingsPage;

/**
 * The Attributes tab's check with Google Analytics: what GA4 has registered
 * against how each attribute is sent, whether values arrive, and that what
 * Google sends back (names and values anyone can set) is only ever text.
 */
final class DimensionCheckTest extends TestCase {

	use FakeGoogle;

	/** @var array<int,array{parameterName:string,displayName:string,scope:string}> GA4's custom dimensions. */
	private array $registered = [];

	/** @var array{0:int,1:array<string,mixed>}|null A reply for the Admin API instead of the list. */
	private ?array $adminReply = null;

	/** @var string[] Admin API URLs asked. */
	private array $adminCalls = [];

	protected function setUp(): void {
		parent::setUp();
		$this->setUpFakeGoogle();
		$this->registered = [
			[ 'parameterName' => 'post_author', 'displayName' => 'Author', 'scope' => 'EVENT' ],
			[ 'parameterName' => 'primary_category', 'displayName' => 'Category', 'scope' => 'EVENT' ],
			[ 'parameterName' => 'page_type', 'displayName' => 'Page type', 'scope' => 'EVENT' ],
			[ 'parameterName' => 'logged_in', 'displayName' => 'Logged in', 'scope' => 'EVENT' ], // Should be user-scoped.
			[ 'parameterName' => 'campaign_x', 'displayName' => 'Someone else\'s', 'scope' => 'EVENT' ],
		];
		Functions\when( 'add_query_arg' )->alias( static fn( $args, $url ) => $url . '?' . http_build_query( $args ) );
		Functions\when( 'wp_remote_get' )->alias(
			function ( $url ) {
				$this->adminCalls[] = $url;
				[ $code, $body ] = $this->adminReply ?? [ 200, [ 'customDimensions' => $this->registered ] ];
				return [ 'code' => $code, 'body' => json_encode( $body ) ];
			}
		);
		// Values arrive for every dimension asked about but page_type.
		$this->report = static function ( $request ) {
			$name = (string) ( $request['dimensions'][0]['name'] ?? '' );
			if ( 'customEvent:page_type' === $name ) {
				return [ 'rows' => [], 'totals' => [ [ 'metricValues' => [ [ 'value' => '0' ] ] ] ] ];
			}
			return [
				'rows'   => [
					[ 'dimensionValues' => [ [ 'value' => '<b>Jim</b>' ] ], 'metricValues' => [ [ 'value' => '900' ] ] ],
					[ 'dimensionValues' => [ [ 'value' => 'Cristina' ] ], 'metricValues' => [ [ 'value' => '300' ] ] ],
				],
				'totals' => [ [ 'metricValues' => [ [ 'value' => '1500' ] ] ] ],
			];
		};
		Functions\stubEscapeFunctions();
		Functions\when( 'esc_html__' )->returnArg( 1 );
		Functions\when( '_n' )->alias( static fn( $one, $many, $n ) => 1 === (int) $n ? $one : $many );
		Functions\when( 'number_format_i18n' )->alias( static fn( $n ) => number_format( (float) $n ) );
		Functions\when( 'wp_date' )->alias( static fn( $format, $ts = null ) => gmdate( (string) $format, null === $ts ? time() : (int) $ts ) );
		$this->options[ Options::OPTION ]['attributes'] = [ 'author' => true, 'category' => true, 'post_id' => true, 'page_type' => true, 'logged_in' => true, 'tags' => false, 'user_role' => false, 'published_year' => false, 'post_type' => true, 'params' => [] ];
	}

	private function check(): DimensionCheck {
		$options = new Options();
		return new DimensionCheck( $options, new Reports( $options ) );
	}

	public function testEachAttributeIsComparedWithWhatGa4HasRegistered(): void {
		$attributes = $this->check()->attributes();
		$compared   = DimensionCheck::compare(
			$attributes,
			[
				[ 'parameter' => 'post_author', 'name' => 'Author', 'scope' => 'EVENT' ],
				[ 'parameter' => 'logged_in', 'name' => 'Logged in', 'scope' => 'EVENT' ],
				[ 'parameter' => 'category', 'name' => 'Category (MI)', 'scope' => 'EVENT' ],
				[ 'parameter' => 'user_role', 'name' => 'Role', 'scope' => 'USER' ],
				[ 'parameter' => 'campaign_x', 'name' => 'Other', 'scope' => 'EVENT' ],
				[ 'parameter' => 'Post_Type', 'name' => 'Wrong case', 'scope' => 'EVENT' ],
			]
		);
		$state = array_map( static fn( $row ) => $row['state'], $compared['rows'] );
		$this->assertSame( 'ok', $state['author'] );
		$this->assertSame( 'scope', $state['logged_in'], 'Sent as a user property, registered event-scoped.' );
		$this->assertSame( 'missing', $state['category'] );
		$this->assertSame( 'category', $compared['rows']['category']['alt']['parameter'], 'Registered under MonsterInsights\' name: offered as the way to keep its history.' );
		$this->assertSame( 'optional', $state['post_id'], 'A value per page: fine to leave unregistered.' );
		$this->assertSame( 'off', $state['user_role'] );
		$this->assertSame( 'Role', $compared['rows']['user_role']['dimension']['name'], 'Off here but registered there: said so.' );
		$this->assertSame( 'missing', $state['post_type'], 'GA4 parameter names are case-sensitive.' );
		$this->assertSame( 'customUser:logged_in', $compared['rows']['logged_in']['api_name'] );
		$this->assertSame( [ 'campaign_x', 'Post_Type' ], array_column( $compared['others'], 'parameter' ), 'Not ours (the MonsterInsights one is accounted for).' );
		$this->assertSame( [ 'EVENT' => 5, 'USER' => 1 ], $compared['counts'] );

		$this->options[ Options::OPTION ]['attributes']['params']['category'] = 'category';
		$this->assertSame( 'ok', DimensionCheck::compare( $this->check()->attributes(), [ [ 'parameter' => 'category', 'name' => 'Category (MI)', 'scope' => 'EVENT' ] ] )['rows']['category']['state'], 'Sent under the name GA4 has: fine.' );
	}

	public function testUsageCountsPageViewsWithAValueAndGivesExamples(): void {
		$request = DimensionCheck::usageRequest( 'customEvent:post_author' );
		$this->assertSame( [ 'startDate' => 'yesterday', 'endDate' => 'today' ], $request['dateRanges'][0] );
		$this->assertSame( '(not set)', $request['dimensionFilter']['notExpression']['filter']['stringFilter']['value'], 'Only page views carrying a value.' );
		$usage = DimensionCheck::usage(
			[
				'rows'   => [
					[ 'dimensionValues' => [ [ 'value' => '(other)' ] ], 'metricValues' => [ [ 'value' => '50' ] ] ],
					[ 'dimensionValues' => [ [ 'value' => 'A' ] ], 'metricValues' => [ [ 'value' => '40' ] ] ],
					[ 'dimensionValues' => [ [ 'value' => 'B' ] ], 'metricValues' => [ [ 'value' => '30' ] ] ],
					[ 'dimensionValues' => [ [ 'value' => 'C' ] ], 'metricValues' => [ [ 'value' => '20' ] ] ],
					[ 'dimensionValues' => [ [ 'value' => 'D' ] ], 'metricValues' => [ [ 'value' => '10' ] ] ],
				],
				'totals' => [ [ 'metricValues' => [ [ 'value' => '7000' ] ] ] ],
			]
		);
		$this->assertSame( [ 'views' => 7000, 'examples' => [ 'A', 'B', 'C' ] ], $usage, 'The total, not just the rows shown; Google\'s "(other)" isn\'t an example.' );
	}

	public function testTheCheckAsksGoogleOnceAndKeepsTheAnswer(): void {
		$result = $this->check()->run();
		$this->assertNull( $result['error'] );
		$this->assertCount( 1, $this->adminCalls );
		$this->assertStringContainsString( 'properties/123/customDimensions', $this->adminCalls[0] );
		$asked = array_map( static fn( $r ) => $r['dimensions'][0]['name'], array_merge( $this->requestsFor( 'customEvent:post_author' ), $this->requestsFor( 'customEvent:primary_category' ), $this->requestsFor( 'customEvent:page_type' ), $this->requestsFor( 'customUser:logged_in' ) ) );
		$this->assertCount( 3, $asked, 'Values asked for only where registered as sent (not logged_in, registered with the wrong scope).' );
		$this->assertSame( 1500, $result['rows']['author']['usage']['views'] );
		$this->assertSame( 'quiet', $result['rows']['page_type']['state'], 'Registered, but nothing in two days.' );
		$this->assertSame( [ 'campaign_x' ], array_column( $result['others'], 'parameter' ) );

		$calls = count( $this->calls );
		$this->check()->run();
		$this->assertSame( [ 1, $calls ], [ count( $this->adminCalls ), count( $this->calls ) ], 'Kept ten minutes: no second ask…' );
		$this->check()->run( true );
		$this->assertCount( 2, $this->adminCalls, '…unless asked afresh.' );

		$this->options[ Options::OPTION ]['attributes']['params']['author'] = 'author';
		$this->check()->run();
		$this->assertCount( 3, $this->adminCalls, 'Changed settings: asked again.' );
	}

	public function testABatchGoogleRejectsIsAskedOneByOne(): void {
		$this->google = function ( $url, $body ) {
			if ( str_ends_with( $url, ':batchRunReports' ) ) {
				return [ 400, [ 'error' => [ 'code' => 400, 'status' => 'INVALID_ARGUMENT', 'message' => 'Field customEvent:page_type is not a valid dimension.' ] ] ];
			}
			if ( 'customEvent:page_type' === ( $body['dimensions'][0]['name'] ?? '' ) ) {
				return [ 400, [ 'error' => [ 'code' => 400, 'status' => 'INVALID_ARGUMENT', 'message' => 'Field customEvent:page_type is not a valid dimension.' ] ] ];
			}
			return [ 200, ( $this->report )( $body ) ];
		};
		$rows = $this->check()->run()['rows'];
		$this->assertSame( 1500, $rows['author']['usage']['views'], 'The others still answered.' );
		$this->assertArrayHasKey( 'error', $rows['page_type']['usage'] );
		$this->assertStringContainsString( 'Google couldn&#039;t report on it just now', DimensionCheck::render( $this->check()->run() ) );
	}

	public function testTheResultIsWordedAndWhatGoogleSendsIsOnlyText(): void {
		$this->registered[] = [ 'parameterName' => 'x"><script>', 'displayName' => '<img src=x onerror=alert(1)>', 'scope' => 'EVENT' ];
		$html = DimensionCheck::render( $this->check()->run() );
		$this->assertStringNotContainsString( '<b>Jim</b>', $html, 'Values anyone can send to GA4 are escaped…' );
		$this->assertStringContainsString( '&lt;b&gt;Jim&lt;/b&gt;', $html );
		$this->assertStringNotContainsString( '<img', $html, '…and so are dimension names.' );
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringContainsString( 'Registered as &quot;Author&quot; (Event scope). 1,500 page views with a value in the last two days, such as “&lt;b&gt;Jim&lt;/b&gt;”, “Cristina”.', $html );
		$this->assertStringContainsString( 'but this plugin sends it with User scope', $html, 'logged_in: the scope problem, and how to fix it.' );
		$this->assertStringContainsString( 'Not registered — optional.', $html, 'post_id.' );
		$this->assertStringContainsString( 'event parameter post_type', $html, 'post_type is missing: how to register it.' );
		$this->assertStringContainsString( 'No values in the last two days.', $html, 'page_type.' );
		$this->assertStringContainsString( 'This property has 6 of 50 event-scoped and 0 of 25 user-scoped custom dimensions', $html );
		$this->assertStringContainsString( '<code>campaign_x</code>', $html );
		$this->assertStringContainsString( 'id="pa-dimcheck-again"', $html );
	}

	public function testTheAttributesTabAsksGoogleAfterItLoadsAndOnlyForAdministrators(): void {
		$scripts = [];
		Functions\when( 'checked' )->alias( static fn( $a, $b = true, $echo = true ) => (string) $a === (string) $b ? ' checked="checked"' : '' );
		Functions\when( 'admin_url' )->alias( static fn( $p = '' ) => 'https://example.test/wp-admin/' . $p );
		Functions\when( 'wp_create_nonce' )->justReturn( 'nonce' );
		Functions\when( 'wp_print_inline_script_tag' )->alias(
			static function ( $js ) use ( &$scripts ) {
				$scripts[] = $js;
			}
		);
		$render = new \ReflectionMethod( SettingsPage::class, 'renderTab' );
		ob_start();
		$render->invoke( new SettingsPage( new Options() ), 'attributes' );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( '<div id="pa-dimcheck"><p class="description">Asking Google Analytics…</p></div><p id="pa-dimcheck-status" class="screen-reader-text" role="status"></p>', $html, 'Not a live region: only a short status line is announced, not the whole table.' );
		$this->assertStringContainsString( 'MonsterInsights registered: <code>author</code>, <code>category</code>, <code>tags</code>, <code>post_type</code>.', $html, 'Each name in its own code element.' );
		$this->assertStringNotContainsString( 'Register these in GA4', $html );
		$this->assertSame( [], $this->adminCalls, 'The tab doesn\'t wait on Google: the check loads after it.' );
		$this->assertStringContainsString( '"action":"precision_analytics_check_dimensions"', $scripts[0] );

		Functions\when( 'check_ajax_referer' )->justReturn( 1 );
		Functions\when( 'wp_send_json_success' )->alias( static function ( $data = null ) {
			throw new RequestEnded( 'success', $data );
		} );
		Functions\when( 'wp_send_json_error' )->alias( static function ( $data = null, $status = null ) {
			throw new RequestEnded( 'error', $data, $status );
		} );
		Functions\when( 'current_user_can' )->alias( static fn( $cap ) => 'edit_posts' === $cap );
		$page = new SettingsPage( new Options() );
		try {
			$page->handleDimensionCheck();
			$this->fail( 'Expected the request to end.' );
		} catch ( RequestEnded $e ) {
			$this->assertSame( [ 'error', 403 ], [ $e->kind, $e->status ], 'Settings are administrators\' only.' );
		}
		$this->assertSame( [], $this->adminCalls );
		Functions\when( 'current_user_can' )->justReturn( true );
		try {
			$page->handleDimensionCheck();
			$this->fail( 'Expected the request to end.' );
		} catch ( RequestEnded $e ) {
			$this->assertSame( 'success', $e->kind );
			$this->assertStringContainsString( '<table class="widefat striped pa-dimcheck">', $e->data['html'] );
		}
	}

	public function testWhenGoogleSaysNoTheReasonShowsAndNothingIsKept(): void {
		$this->adminReply = [ 403, [ 'error' => [ 'code' => 403, 'status' => 'PERMISSION_DENIED', 'message' => 'Google Analytics Admin API has not been used in project 1 before or it is disabled.', 'details' => [ [ 'reason' => 'SERVICE_DISABLED' ] ] ] ] ];
		$result           = $this->check()->run();
		$this->assertNotNull( $result['error'] );
		$this->assertStringContainsString( 'Couldn\'t ask Google Analytics:', DimensionCheck::render( $result ) );
		$this->assertSame( [], array_filter( array_keys( $this->transients ), static fn( $k ) => str_starts_with( $k, 'precision_analytics_dimcheck_' ) ) );
		$this->adminReply = null;
		$this->assertNull( $this->check()->run()['error'], 'Asked again next time.' );
	}

	public function testScrollDepthsPercentageGetsARowWhileItIsOnCountedInEvents(): void {
		$this->assertArrayNotHasKey( 'scroll_depth', DimensionCheck::compare( $this->check()->attributes(), [] )['rows'], 'Off, and nothing in GA4 for it: no row.' );
		$off = DimensionCheck::compare( $this->check()->attributes(), [ [ 'parameter' => 'percentage', 'name' => 'Percentage', 'scope' => 'EVENT' ] ] );
		$this->assertSame( 'off', $off['rows']['scroll_depth']['state'], 'Off, but GA4 has MonsterInsights\' dimension: say it gets no new values…' );
		$this->assertSame( [], $off['others'], '…rather than listing it as someone else\'s.' );
		$this->assertStringContainsString( 'Off here. GA4 still has a dimension for it (&quot;Percentage&quot;)', DimensionCheck::render( $off + [ 'checked' => time(), 'error' => null ] ) );

		$this->options[ Options::OPTION ]['events'] = [ 'scroll_depth' => true ];
		$missing = DimensionCheck::render( $this->check()->run( true ) );
		$this->assertStringContainsString( '<td>Scroll depth</td><td><code>percentage</code> <span class="description">(event parameter)</span>', $missing );
		$this->assertStringContainsString( 'Not registered. In GA4: Admin → Custom definitions → Create custom dimension — name &quot;Percentage&quot;, scope Event, event parameter percentage.', $missing, 'Named as MonsterInsights named it.' );

		$this->registered[] = [ 'parameterName' => 'percentage', 'displayName' => 'Percentage', 'scope' => 'EVENT' ];
		$report       = $this->report;
		$this->report = static fn( $request ) => 'customEvent:percentage' === ( $request['dimensions'][0]['name'] ?? '' )
			? [
				'rows'   => [
					[ 'dimensionValues' => [ [ 'value' => '25%' ] ], 'metricValues' => [ [ 'value' => '700' ] ] ],
					[ 'dimensionValues' => [ [ 'value' => '50%' ] ], 'metricValues' => [ [ 'value' => '400' ] ] ],
				],
				'totals' => [ [ 'metricValues' => [ [ 'value' => '1300' ] ] ] ],
			]
			: $report( $request );
		$this->calls = [];
		$html        = DimensionCheck::render( $this->check()->run( true ) );
		$this->assertStringContainsString( 'Registered as &quot;Percentage&quot; (Event scope). 1,300 scroll_depth events with a value in the last two days, such as “25%”, “50%”.', $html );
		$asked = $this->requestsFor( 'customEvent:percentage' );
		$this->assertSame( 'eventCount', $asked[0]['metrics'][0]['name'] ?? '', 'Counted in events: page views don\'t carry percentage.' );
		$this->assertSame( 'screenPageViews', $this->requestsFor( 'customEvent:post_author' )[0]['metrics'][0]['name'] ?? '', 'The attributes still in page views.' );

		$this->options[ Options::OPTION ]['general'] = [ 'transport' => 'gtm' ];
		$this->assertSame( 'off', DimensionCheck::compare( $this->check()->attributes(), [ [ 'parameter' => 'percentage', 'name' => 'Percentage', 'scope' => 'EVENT' ] ] )['rows']['scroll_depth']['state'], 'With Tag Manager the plugin sends no scroll events: off.' );
	}
}
