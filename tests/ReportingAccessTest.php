<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\PrecisionAnalytics\Reporting\Auth\ServiceAccountAuth;
use OrchardGrove\PrecisionAnalytics\Reporting\Auth\ServiceAccountKey;
use OrchardGrove\PrecisionAnalytics\Reporting\GoogleError;
use OrchardGrove\PrecisionAnalytics\Reporting\Reports;
use OrchardGrove\PrecisionAnalytics\Settings\Options;
use OrchardGrove\PrecisionAnalytics\Settings\SettingsPage;
use WP_Error;

/**
 * The reporting setup's request handlers and what they record: "Find my
 * properties", Test connection and its notice, the proof of access, the
 * error wording per sign-in method, and the service-account token cache.
 * Google is a URL router over wp_remote_get/post.
 */
final class ReportingAccessTest extends TestCase {

	private const EMAIL = 'precision-analytics@ogm-analytics.iam.gserviceaccount.com';

	private static string $pem = '';

	/** @var array<string,mixed> Options by name. */
	private array $options = [];

	/** @var array<string,mixed> Transients by name. */
	private array $transients = [];

	/** @var array<string,array{0:int,1:mixed}> URL fragment => [status, body]. */
	private array $google = [];

	/** @var string[] Every Google URL requested. */
	private array $calls = [];

	private bool $can = true;

	private bool $nonce_ok = true;

	protected function setUp(): void {
		parent::setUp();
		if ( '' === self::$pem ) {
			$pair = openssl_pkey_new( [ 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA ] );
			if ( false === $pair ) {
				$this->markTestSkipped( 'OpenSSL could not generate a test key.' );
			}
			openssl_pkey_export( $pair, $pem );
			self::$pem = $pem;
		}
		$this->options    = [];
		$this->transients = [];
		$this->calls      = [];
		$this->google     = [ 'oauth2.googleapis.com/token' => [ 200, [ 'access_token' => 'fresh-token', 'expires_in' => 3600 ] ] ];

		Functions\when( 'wp_salt' )->justReturn( 'site-salt' );
		Functions\when( 'get_option' )->alias( fn( $name, $default = false ) => $this->options[ $name ] ?? $default );
		Functions\when( 'update_option' )->alias( function ( $name, $value ) {
			$this->options[ $name ] = $value;
			return true;
		} );
		Functions\when( 'delete_option' )->alias( function ( $name ) {
			unset( $this->options[ $name ] );
			return true;
		} );
		Functions\when( 'get_transient' )->alias( fn( $name ) => $this->transients[ $name ] ?? false );
		Functions\when( 'set_transient' )->alias( function ( $name, $value ) {
			$this->transients[ $name ] = $value;
			return true;
		} );
		Functions\when( 'delete_transient' )->alias( function ( $name ) {
			unset( $this->transients[ $name ] );
			return true;
		} );

		$route = function ( $url ) {
			$this->calls[] = $url;
			foreach ( $this->google as $fragment => $reply ) {
				if ( str_contains( $url, $fragment ) ) {
					return [ 'code' => $reply[0], 'body' => json_encode( $reply[1] ) ];
				}
			}
			return [ 'code' => 404, 'body' => '{}' ];
		};
		Functions\when( 'wp_remote_post' )->alias( $route );
		Functions\when( 'wp_remote_get' )->alias( $route );
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( static fn( $r ) => $r['code'] );
		Functions\when( 'wp_remote_retrieve_body' )->alias( static fn( $r ) => $r['body'] );
		Functions\when( 'add_query_arg' )->alias( static fn( $args, $url ) => $url . '?' . http_build_query( $args ) );
		Functions\when( 'admin_url' )->alias( static fn( $path = '' ) => 'https://example.test/wp-admin/' . $path );

		Functions\when( 'current_user_can' )->alias( fn() => $this->can );
		Functions\when( 'check_ajax_referer' )->alias( function ( $action, $field ) {
			if ( ! $this->nonce_ok || 'precision_analytics_sa_properties' !== $action || 'nonce' !== $field ) {
				throw new RequestEnded( 'nonce' ); // WordPress dies with -1.
			}
			return 1;
		} );
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'wp_send_json_error' )->alias( static function ( $data = null, $status = null ) {
			throw new RequestEnded( 'error', $data, $status );
		} );
		Functions\when( 'wp_send_json_success' )->alias( static function ( $data = null ) {
			throw new RequestEnded( 'success', $data );
		} );
		Functions\when( 'wp_safe_redirect' )->alias( static function ( $url ) {
			throw new RequestEnded( 'redirect', $url );
		} );
		Functions\when( 'esc_html' )->alias( static fn( $s ) => htmlspecialchars( (string) $s, ENT_QUOTES ) );
		Functions\when( 'esc_url' )->alias( static fn( $s ) => 'ESC_URL[' . $s . ']' );
		Functions\when( 'sanitize_key' )->alias( static fn( $s ) => preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $s ) ) );
	}

	protected function tearDown(): void {
		unset( $_POST['key'], $_GET['pa_notice'] );
		parent::tearDown();
	}

	private function keyJson( string $email = self::EMAIL ): string {
		return (string) json_encode(
			[
				'type'           => 'service_account',
				'project_id'     => 'ogm-analytics',
				'private_key_id' => '1a2b3c4d5e6f7a8b',
				'private_key'    => self::$pem,
				'client_email'   => $email,
			]
		);
	}

	/** Settings for a saved service-account key and property 123. */
	private function serviceAccountSite( array $general = [] ): void {
		$this->options[ Options::OPTION ] = [
			'general'   => $general,
			'reporting' => [
				'enabled'              => true,
				'auth_method'          => 'service_account',
				'service_account_json' => ServiceAccountKey::seal( $this->keyJson() ),
				'property_id'          => '123',
			],
		];
	}

	private function tokenRequests(): int {
		return count( array_filter( $this->calls, static fn( $u ) => str_contains( $u, 'oauth2.googleapis.com/token' ) ) );
	}

	private function googleRequests(): int {
		return count( $this->calls );
	}

	private function end( callable $handler ): RequestEnded {
		try {
			$handler();
		} catch ( RequestEnded $ended ) {
			return $ended;
		}
		$this->fail( 'The handler should have ended the request.' );
	}

	// --- The proof of access ----------------------------------------------------------------

	public function testATestConnectionRecordsProofForThisAccountAndProperty(): void {
		$this->serviceAccountSite();
		$this->google['analyticsdata.googleapis.com'] = [ 200, [ 'rows' => [] ] ];

		$reports = new Reports( new Options() );
		$this->assertFalse( $reports->isVerified() );
		$this->assertTrue( $reports->testConnection() );
		$this->assertTrue( $reports->isVerified() );

		$this->options[ Options::OPTION ]['reporting']['property_id'] = '456';
		$this->assertFalse( ( new Reports( new Options() ) )->isVerified(), 'The proof was for property 123.' );

		$this->options[ Options::OPTION ]['reporting']['property_id']          = '123';
		$this->options[ Options::OPTION ]['reporting']['service_account_json'] = ServiceAccountKey::seal( $this->keyJson( 'other@ogm-analytics.iam.gserviceaccount.com' ) );
		$this->assertFalse( ( new Reports( new Options() ) )->isVerified(), 'The proof was for the other service account.' );
	}

	public function testAFailedTestWithdrawsTheProofAndNamesTheAccount(): void {
		$this->serviceAccountSite();
		$this->google['analyticsdata.googleapis.com'] = [ 200, [ 'rows' => [] ] ];
		( new Reports( new Options() ) )->testConnection();
		$this->assertArrayHasKey( Reports::VERIFIED_OPTION, $this->options );

		$this->google['analyticsdata.googleapis.com'] = [ 403, [ 'error' => [ 'code' => 403, 'status' => 'PERMISSION_DENIED', 'message' => 'User does not have sufficient permissions for this property.' ] ] ];
		$result = ( new Reports( new Options() ) )->testConnection();
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'precision_analytics_no_access', $result->get_error_code() );
		$this->assertStringContainsString( self::EMAIL, $result->get_error_message(), 'The error context carries the key\'s email…' );
		$this->assertStringContainsString( '123', $result->get_error_message(), '…and the property.' );
		$this->assertArrayNotHasKey( Reports::VERIFIED_OPTION, $this->options );
	}

	public function testASyncHiccupKeepsTheProofButATestFailureDoesNot(): void {
		$this->serviceAccountSite();
		$reports = new Reports( new Options() );
		$note    = new \ReflectionMethod( Reports::class, 'noteAccess' );

		foreach ( [ 'http_request_failed', 'precision_analytics_quota', 'precision_analytics_busy', 'precision_analytics_backoff' ] as $code ) {
			$this->options[ Reports::VERIFIED_OPTION ] = $reports->accessFingerprint();
			$note->invoke( $reports, new WP_Error( $code, 'x' ) );
			$this->assertTrue( $reports->isVerified(), "$code during a sync says nothing about access." );
			$note->invoke( $reports, new WP_Error( $code, 'x' ), true );
			$this->assertFalse( $reports->isVerified(), "$code on an explicit Test withdraws it." );
		}
		$this->options[ Reports::VERIFIED_OPTION ] = $reports->accessFingerprint();
		$note->invoke( $reports, new WP_Error( 'precision_analytics_no_access', 'x' ) );
		$this->assertFalse( $reports->isVerified(), 'Lost access during a sync withdraws it.' );
	}

	// --- Wording per sign-in method -------------------------------------------------------

	public function testOauthSitesAreToldToReconnectNotToUploadAKey(): void {
		$this->options[ Options::OPTION ] = [ 'reporting' => [ 'enabled' => true, 'auth_method' => 'oauth', 'property_id' => '123' ] ];
		$this->transients['precision_analytics_oauth_token'] = 'oauth-token';
		$this->google['analyticsdata.googleapis.com']        = [ 403, [ 'error' => [ 'code' => 403, 'status' => 'PERMISSION_DENIED', 'message' => 'denied' ] ] ];

		$result = ( new Reports( new Options() ) )->testConnection();
		$this->assertSame( 'precision_analytics_no_access', $result->get_error_code() );
		$this->assertStringContainsString( 'Google account you connected', $result->get_error_message() );
		$this->assertStringNotContainsString( 'service account', $result->get_error_message() );

		$unauth = GoogleError::api( 401, [], [ 'auth' => 'oauth' ] );
		$this->assertStringContainsString( 'connect your Google account again', $unauth->get_error_message() );
		$this->assertStringContainsString( 'JSON key', GoogleError::api( 401, [], [ 'auth' => 'service_account' ] )->get_error_message() );
	}

	// --- The service-account token ----------------------------------------------------------

	public function testTheSharedTokenIsOnlyUsedForTheKeyThatMintedIt(): void {
		$this->serviceAccountSite();
		$this->transients['precision_analytics_token'] = [ 'id' => md5( 'someone-else@x.iam.gserviceaccount.com|9z' ), 'token' => 'other-accounts-token' ];

		$auth = new ServiceAccountAuth( new Options() );
		$this->assertSame( 'fresh-token', $auth->accessToken(), 'Not the other account\'s token.' );
		$this->assertSame( 'fresh-token', $auth->accessToken() );
		$this->assertSame( 1, $this->tokenRequests(), 'One sign-in per request.' );
		$this->assertSame( md5( self::EMAIL . '|1a2b3c4d5e6f7a8b' ), $this->transients['precision_analytics_token']['id'] );

		$this->assertSame( 'fresh-token', ( new ServiceAccountAuth( new Options() ) )->accessToken() );
		$this->assertSame( 1, $this->tokenRequests(), 'The next request reuses the cached token.' );

		// A trial key (never cached) still signs in only once per request.
		$trial = new ServiceAccountAuth( new Options(), $this->keyJson( 'picked@ogm-analytics.iam.gserviceaccount.com' ) );
		$trial->accessToken();
		$trial->accessToken();
		$this->assertSame( 2, $this->tokenRequests() );
	}

	// --- Find my properties --------------------------------------------------------------

	private function find(): RequestEnded {
		return $this->end( fn() => ( new SettingsPage( new Options() ) )->handleFindProperties() );
	}

	public function testFindNeedsTheCapabilityAndTheNonce(): void {
		$this->serviceAccountSite();
		$this->can = false;
		$ended     = $this->find();
		$this->assertSame( [ 'error', 403 ], [ $ended->kind, $ended->status ] );

		$this->can      = true;
		$this->nonce_ok = false;
		$this->assertSame( 'nonce', $this->find()->kind );
		$this->assertSame( 0, $this->googleRequests(), 'Nothing reaches Google either way.' );
	}

	public function testFindExplainsAWrongFileOrAMissingKey(): void {
		$_POST['key'] = '{"web":{"client_id":"x"}}';
		$ended        = $this->find();
		$this->assertSame( 'error', $ended->kind );
		$this->assertStringContainsString( 'OAuth client', $ended->data['message'] );

		unset( $_POST['key'] );
		$this->options[ Options::OPTION ] = [];
		$this->assertSame( 'Add the key file in step 2 first.', $this->find()->data['message'] );
		$this->assertSame( 0, $this->googleRequests() );
	}

	public function testFindWithNoPropertiesPointsBackToStepThree(): void {
		$_POST['key']                             = $this->keyJson( 'picked@ogm-analytics.iam.gserviceaccount.com' );
		$this->google['accountSummaries']         = [ 200, [] ];
		$ended                                    = $this->find();
		$this->assertSame( 'error', $ended->kind );
		$this->assertStringContainsString( 'picked@ogm-analytics.iam.gserviceaccount.com', $ended->data['message'], 'The just-picked key, before Save.' );
		$this->assertStringContainsString( 'step 3', $ended->data['message'] );
		$this->assertStringContainsString( 'analytics.google.com', $ended->data['link'] );
		$this->assertArrayNotHasKey( 'precision_analytics_token', $this->transients, 'A trial key\'s token is never cached.' );
	}

	public function testFindListsPropertiesAndPicksTheOneWithThisSitesMeasurementId(): void {
		$this->serviceAccountSite( [ 'measurement_id' => ' g-live111 ' ] );
		$this->google['accountSummaries']           = [ 200, [ 'accountSummaries' => [ [ 'displayName' => 'TGP', 'propertySummaries' => [ [ 'property' => 'properties/222', 'displayName' => 'Staging' ], [ 'property' => 'properties/111', 'displayName' => 'Live' ] ] ] ] ] ];
		$this->google['properties/222/dataStreams'] = [ 200, [ 'dataStreams' => [ [ 'webStreamData' => [ 'measurementId' => 'G-STAGE222' ] ] ] ] ];
		$this->google['properties/111/dataStreams'] = [ 200, [ 'dataStreams' => [ [ 'webStreamData' => [ 'measurementId' => 'G-LIVE111' ] ] ] ] ];

		$ended = $this->find();
		$this->assertSame( 'success', $ended->kind );
		$this->assertSame( [ '222', '111' ], array_column( $ended->data['properties'], 'id' ) );
		$this->assertSame( '111', $ended->data['match'] );
		$this->assertSame( 'G-LIVE111', $ended->data['measurement_id'] );
	}

	public function testFindPassesGooglesFixLinkThrough(): void {
		$this->serviceAccountSite();
		$this->google['accountSummaries'] = [ 403, [ 'error' => [ 'code' => 403, 'status' => 'PERMISSION_DENIED', 'message' => 'Google Analytics Admin API has not been used in project 1 before or it is disabled.', 'details' => [ [ 'reason' => 'SERVICE_DISABLED' ] ] ] ] ];
		$ended                            = $this->find();
		$this->assertSame( 'error', $ended->kind );
		$this->assertStringContainsString( 'apis/library/analyticsadmin.googleapis.com?project=ogm-analytics', $ended->data['link'] );
		$this->assertNotSame( '', $ended->data['link_text'] );
	}

	public function testFindingTheMatchSkipsUnreadablePropertiesButStopsOnWiderFailures(): void {
		$this->serviceAccountSite( [ 'measurement_id' => 'G-LIVE111' ] );
		$this->google['accountSummaries']           = [ 200, [ 'accountSummaries' => [ [ 'propertySummaries' => [ [ 'property' => 'properties/301' ], [ 'property' => 'properties/302' ], [ 'property' => 'properties/111' ] ] ] ] ] ];
		$this->google['properties/301/dataStreams'] = [ 403, [ 'error' => [ 'code' => 403, 'status' => 'PERMISSION_DENIED', 'message' => 'no' ] ] ];
		$this->google['properties/302/dataStreams'] = [ 404, [ 'error' => [ 'code' => 404, 'status' => 'NOT_FOUND' ] ] ];
		$this->google['properties/111/dataStreams'] = [ 200, [ 'dataStreams' => [ [ 'webStreamData' => [ 'measurementId' => 'G-LIVE111' ] ] ] ] ];
		$this->assertSame( '111', $this->find()->data['match'], 'One property it can\'t read is skipped.' );

		$this->google['properties/302/dataStreams'] = [ 500, [ 'error' => [ 'code' => 500, 'message' => 'Backend error' ] ] ];
		$this->calls                                = [];
		$ended                                      = $this->find();
		$this->assertSame( 'success', $ended->kind, 'The list is still offered for a manual pick.' );
		$this->assertNull( $ended->data['match'] );
		$this->assertSame( 0, count( array_filter( $this->calls, static fn( $u ) => str_contains( $u, 'properties/111/' ) ) ), 'A failure that would hit every property stops the search.' );
	}

	// --- Test connection and its notice ------------------------------------------------------

	public function testAFailedTestLeavesAnEscapedNoticeWithItsFixLink(): void {
		$this->serviceAccountSite();
		$this->google['analyticsdata.googleapis.com'] = [ 403, [ 'error' => [ 'code' => 403, 'status' => 'PERMISSION_DENIED', 'message' => 'denied' ] ] ];

		$ended = $this->end( fn() => ( new SettingsPage( new Options() ) )->handleTest() );
		$this->assertSame( 'redirect', $ended->kind );
		$this->assertStringContainsString( 'pa_notice=test_fail', $ended->data );
		$notice = $this->transients['precision_analytics_notice'];
		$this->assertStringStartsWith( 'Connection failed: ', $notice['message'] );
		$this->assertSame( 'https://analytics.google.com/analytics/web/#/admin', $notice['link'] );

		// Shown once, escaped — message, link and link text.
		$this->transients['precision_analytics_notice'] = [ 'message' => 'Failed <b>x</b>', 'link' => 'javascript:alert(1)', 'link_text' => '<img src=x>' ];
		$_GET['pa_notice'] = 'test_fail';
		$show              = new \ReflectionMethod( SettingsPage::class, 'maybeNotice' );
		ob_start();
		$show->invoke( new SettingsPage( new Options() ) );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'notice-error', $html );
		$this->assertStringContainsString( 'Failed &lt;b&gt;x&lt;/b&gt;', $html );
		$this->assertStringContainsString( 'href="ESC_URL[javascript:alert(1)]"', $html );
		$this->assertStringContainsString( '&lt;img src=x&gt;</a>', $html );
		$this->assertArrayNotHasKey( 'precision_analytics_notice', $this->transients, 'Shown once.' );
	}

	public function testOauthButtonsDoNotNestAFormInsideTheSettingsForm(): void {
		$this->options[ Options::OPTION ] = [ 'reporting' => [ 'auth_method' => 'oauth', 'oauth_client_id' => 'cid.apps.googleusercontent.com', 'oauth_client_secret' => 'secret' ] ];
		Functions\when( 'wp_nonce_field' )->alias( static function ( $action ) {
			echo '<input type="hidden" name="_wpnonce" value="nonce-' . $action . '" />';
		} );
		Functions\when( 'sanitize_html_class' )->returnArg();
		Functions\when( 'human_time_diff' )->justReturn( '1 day' );
		foreach ( [ 'esc_html__', 'esc_attr__', 'esc_attr', 'esc_html', 'esc_textarea' ] as $fn ) {
			Functions\when( $fn )->returnArg();
		}
		foreach ( [ 'esc_html_e', 'esc_attr_e' ] as $fn ) {
			Functions\when( $fn )->echoArg();
		}
		$page = new SettingsPage( new Options() );
		ob_start();
		( new \ReflectionMethod( SettingsPage::class, 'oauthRows' ) )->invoke( $page );
		$rows = (string) ob_get_clean();
		ob_start();
		( new \ReflectionMethod( SettingsPage::class, 'renderLaterForms' ) )->invoke( $page );
		$after = (string) ob_get_clean();

		$this->assertStringNotContainsString( '<form', $rows, 'Inside options.php\'s form: no form of its own (browsers drop it, and its action field would hijack Save).' );
		$this->assertStringNotContainsString( 'name="action"', $rows );
		$this->assertMatchesRegularExpression( '/<button type="submit" form="pa-form-precision_analytics_oauth_connect"/', $rows );
		$this->assertStringContainsString( '<form id="pa-form-precision_analytics_oauth_connect" method="post" action="ESC_URL[https://example.test/wp-admin/admin-post.php]"', $after );
		$this->assertStringContainsString( 'value="precision_analytics_oauth_connect"', $after );
		$this->assertStringContainsString( 'nonce-precision_analytics_oauth_connect', $after );
	}

	public function testASuccessfulTestRedirectsWithTheProofRecorded(): void {
		$this->serviceAccountSite();
		$this->google['analyticsdata.googleapis.com'] = [ 200, [ 'rows' => [] ] ];
		$ended = $this->end( fn() => ( new SettingsPage( new Options() ) )->handleTest() );
		$this->assertStringContainsString( 'pa_notice=test_ok', $ended->data );
		$this->assertTrue( ( new Reports( new Options() ) )->isVerified() );
	}
}
