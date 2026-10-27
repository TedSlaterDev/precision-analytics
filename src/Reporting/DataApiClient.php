<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Reporting;

use OrchardGrove\PrecisionAnalytics\Reporting\Auth\AuthInterface;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Thin client for the GA4 Data API: runReport, batchRunReports (up to five
 * reports in one request) and runRealtimeReport.
 *
 * It backs off when Google is struggling, per property and per quota
 * category (core reports vs Realtime): server errors (500/503) hold every
 * request off for 60 s, then 2, 5 and 15 minutes while they continue —
 * Google blocks a property for the rest of the hour after ten server errors
 * — a timeout for 30 s, a "concurrent requests" 429 for 15 s and a used-up
 * token quota for 15 minutes. The first success clears it. Requests the
 * site's own mistakes cause (400/401/403/404) never trip it.
 */
final class DataApiClient {

	private const ENDPOINT = 'https://analyticsdata.googleapis.com/v1beta/properties/';

	/** Back-off steps after successive server errors, in seconds. */
	private const STEPS = [ 60, 120, 300, 900 ];

	private bool $backoff = true;

	/** @param array<string,string> $context For error messages; see GoogleError. */
	public function __construct(
		private AuthInterface $auth,
		private string $property_id,
		private array $context = []
	) {}

	/** The same client, ignoring any back-off (Settings → Test connection). */
	public function withoutBackoff(): self {
		$copy          = clone $this;
		$copy->backoff = false;
		return $copy;
	}

	/**
	 * @param array<string,mixed> $request runReport request body.
	 * @return array<string,mixed>|WP_Error Decoded response.
	 */
	public function runReport( array $request ): array|WP_Error {
		return $this->call( 'runReport', $request );
	}

	/**
	 * The last 30 minutes (Realtime API — its own dimensions and quota).
	 *
	 * @param array<string,mixed> $request runRealtimeReport request body.
	 * @return array<string,mixed>|WP_Error
	 */
	public function runRealtimeReport( array $request ): array|WP_Error {
		return $this->call( 'runRealtimeReport', $request );
	}

	/**
	 * Several reports in one request (Google allows five).
	 *
	 * @param array<int,array<string,mixed>> $requests runReport request bodies.
	 * @return array<int,array<string,mixed>>|WP_Error One response per request, in order.
	 */
	public function batchRunReports( array $requests ): array|WP_Error {
		$response = $this->call( 'batchRunReports', [ 'requests' => array_values( $requests ) ] );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$reports = is_array( $response['reports'] ?? null ) ? array_values( $response['reports'] ) : [];
		foreach ( array_keys( $requests ) as $i ) {
			$reports[ $i ] = is_array( $reports[ $i ] ?? null ) ? $reports[ $i ] : [];
		}
		return $reports;
	}

	/**
	 * @param array<string,mixed> $body
	 * @return array<string,mixed>|WP_Error
	 */
	private function call( string $method, array $body ): array|WP_Error {
		if ( '' === trim( $this->property_id ) ) {
			return new WP_Error( 'precision_analytics_no_property', __( 'No GA4 property ID is set.', 'precision-analytics' ) );
		}

		$breaker = $this->breakerKey( $method );
		$state   = get_transient( $breaker );
		if ( $this->backoff && is_array( $state ) && (int) ( $state['until'] ?? 0 ) > time() ) {
			$wait = (int) $state['until'] - time();
			return new WP_Error(
				'precision_analytics_backoff',
				sprintf(
					/* translators: %d: seconds. */
					_n( 'Google Analytics had trouble a moment ago, so this site waits %d more second before asking again.', 'Google Analytics had trouble a moment ago, so this site waits %d more seconds before asking again.', $wait, 'precision-analytics' ),
					$wait
				),
				[
					'until'  => (int) $state['until'],
					'method' => 'runRealtimeReport' === $method ? 'runRealtimeReport' : 'runReport', // Which pause (core or Realtime).
				]
			);
		}

		$token = $this->auth->accessToken();
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$response = wp_remote_post(
			self::ENDPOINT . rawurlencode( $this->property_id ) . ':' . $method,
			[
				'timeout' => 20,
				'headers' => [
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json',
				],
				'body'    => wp_json_encode( $body ),
			]
		);
		if ( is_wp_error( $response ) ) {
			$this->trip( $breaker, $state, 30, false ); // A timeout: a short pause, no escalation.
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 200 === $code ) {
			// A success clears the back-off — unless another request set a new
			// pause while this one was out (it learned something this one didn't).
			$latest = is_array( $state ) ? self::freshTransient( $breaker ) : false;
			if ( is_array( $latest ) && ( (int) ( $latest['until'] ?? 0 ) <= time() || $latest == $state ) ) { // phpcs:ignore Universal.Operators.StrictComparisons -- same keys and values, any order.
				delete_transient( $breaker );
			}
			return is_array( $data ) ? $data : [];
		}

		if ( in_array( $code, [ 500, 502, 503, 504 ], true ) ) {
			$this->trip( $breaker, $state, 0, true );
		} elseif ( 429 === $code ) {
			$message = is_array( $data ) && is_string( $data['error']['message'] ?? null ) ? $data['error']['message'] : '';
			$this->trip( $breaker, $state, false !== stripos( $message, 'concurrent' ) ? 15 : 900, false );
		}
		return GoogleError::api( $code, $data, $this->context + [ 'service' => 'analyticsdata.googleapis.com', 'property' => $this->property_id ] );
	}

	/**
	 * Set the back-off: escalating through STEPS for server errors, else a
	 * fixed $seconds (keeping the escalation step reached so far). Never
	 * shortens a longer pause another request set meanwhile (a timeout's
	 * 30 s must not cut short a used-up quota's 15 minutes).
	 *
	 * @param mixed $state The back-off value when this request started, if any.
	 */
	private function trip( string $key, mixed $state, int $seconds, bool $escalate ): void {
		$step = is_array( $state ) ? (int) ( $state['step'] ?? -1 ) : -1;
		if ( $escalate ) {
			$step    = min( count( self::STEPS ) - 1, $step + 1 );
			$seconds = self::STEPS[ $step ];
		}
		$until  = time() + $seconds;
		$latest = self::freshTransient( $key );
		if ( is_array( $latest ) ) {
			$until = max( $until, (int) ( $latest['until'] ?? 0 ) );
			$step  = max( $step, (int) ( $latest['step'] ?? -1 ) );
		}
		// Kept past the pause, so the next server error escalates a step.
		set_transient( $key, [ 'step' => $step, 'until' => $until ], $until - time() + 900 );
	}

	/**
	 * When the pause for $method's kind of report (core or Realtime) ends; 0
	 * if none. Lets cached "waiting" messages drop out as soon as it lifts.
	 */
	public function pausedUntil( string $method = 'runReport' ): int {
		$state = get_transient( $this->breakerKey( $method ) );
		return is_array( $state ) ? (int) ( $state['until'] ?? 0 ) : 0;
	}

	/**
	 * A transient as stored now — not this request's earlier read of it, which
	 * WordPress keeps in memory (another request may have changed it since).
	 */
	public static function freshTransient( string $key ): mixed {
		if ( wp_using_ext_object_cache() ) {
			return wp_cache_get( $key, 'transient', true );
		}
		foreach ( [ '_transient_' . $key, '_transient_timeout_' . $key ] as $option ) {
			wp_cache_delete( $option, 'options' );
		}
		$missing = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $missing ) ) {
			unset( $missing[ '_transient_' . $key ], $missing[ '_transient_timeout_' . $key ] );
			wp_cache_set( 'notoptions', $missing, 'options' );
		}
		return get_transient( $key );
	}

	private function breakerKey( string $method ): string {
		$category = 'runRealtimeReport' === $method ? 'realtime' : 'core';
		return 'precision_analytics_cb_' . md5( $category . '|' . $this->property_id . '|' . ( $this->context['email'] ?? '' ) . '|' . ( $this->context['auth'] ?? '' ) );
	}
}
