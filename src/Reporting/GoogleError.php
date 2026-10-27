<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Reporting;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Turns Google's error responses into a plain-English problem plus the one
 * thing to do about it — and, where there is a page that fixes it, a link
 * (WP_Error data: 'link' and 'link_text').
 *
 * Context keys (all optional): 'service' (e.g. analyticsdata.googleapis.com),
 * 'project' (Cloud project id from the key), 'email' (service account),
 * 'property' (GA4 property id), 'auth' ('oauth' or 'service_account').
 */
final class GoogleError {

	private const SERVICE_NAMES = [
		'analyticsdata.googleapis.com'  => 'Google Analytics Data API',
		'analyticsadmin.googleapis.com' => 'Google Analytics Admin API',
	];

	/**
	 * An error from a Google API call (Data API, Admin API).
	 *
	 * @param mixed                $body    Decoded response body.
	 * @param array<string,string> $context
	 */
	public static function api( int $code, mixed $body, array $context = [] ): WP_Error {
		$error   = is_array( $body ) && is_array( $body['error'] ?? null ) ? $body['error'] : [];
		$message = is_string( $error['message'] ?? null ) ? $error['message'] : '';
		$status  = is_string( $error['status'] ?? null ) ? $error['status'] : '';
		$reasons = [];
		$service = $context['service'] ?? '';
		foreach ( is_array( $error['details'] ?? null ) ? $error['details'] : [] as $detail ) {
			if ( is_array( $detail ) && is_string( $detail['reason'] ?? null ) ) {
				$reasons[] = $detail['reason'];
				if ( is_string( $detail['metadata']['service'] ?? null ) ) {
					$service = $detail['metadata']['service'];
				}
			}
		}
		$data    = [ 'status' => $code ];
		$project = $context['project'] ?? '';
		$email   = $context['email'] ?? '';

		// The API is switched off in the Cloud project.
		if ( in_array( 'SERVICE_DISABLED', $reasons, true ) || str_contains( $message, 'has not been used in project' ) || str_contains( $message, 'it is disabled' ) ) {
			$name = self::SERVICE_NAMES[ $service ] ?? __( 'This Google API', 'precision-analytics' );
			return new WP_Error(
				'precision_analytics_api_disabled',
				sprintf(
					/* translators: 1: API name, 2: Google Cloud project id. */
					__( 'The %1$s is turned off for Google Cloud project %2$s. Turn it on, wait a minute, then try again.', 'precision-analytics' ),
					$name,
					'' !== $project ? $project : __( '(your project)', 'precision-analytics' )
				),
				$data + [
					'link'      => 'https://console.cloud.google.com/apis/library/' . rawurlencode( '' !== $service ? $service : 'analyticsdata.googleapis.com' ) . ( '' !== $project ? '?project=' . rawurlencode( $project ) : '' ),
					'link_text' => sprintf( /* translators: %s: API name. */ __( 'Turn on the %s', 'precision-analytics' ), $name ),
				]
			);
		}

		$oauth = 'oauth' === ( $context['auth'] ?? '' );

		// The credentials can't see the property.
		if ( ( 403 === $code || 'PERMISSION_DENIED' === $status ) && $oauth ) {
			return new WP_Error(
				'precision_analytics_no_access',
				sprintf(
					/* translators: %s: GA4 property id. */
					__( 'The Google account you connected can\'t read GA4 property %s. Reconnect with an account that has at least Viewer access to it (Google Analytics → Admin → Property access management).', 'precision-analytics' ),
					'' !== ( $context['property'] ?? '' ) ? $context['property'] : __( '(not set)', 'precision-analytics' )
				),
				$data + [
					'link'      => 'https://analytics.google.com/analytics/web/#/admin',
					'link_text' => __( 'Open Google Analytics Admin', 'precision-analytics' ),
				]
			);
		}
		if ( 403 === $code || 'PERMISSION_DENIED' === $status ) {
			return new WP_Error(
				'precision_analytics_no_access',
				sprintf(
					/* translators: 1: service-account email, 2: GA4 property id. */
					__( 'The service account %1$s can\'t read GA4 property %2$s yet. In Google Analytics, go to Admin → Property access management, add that email as a Viewer, then try again (it can take a minute to apply).', 'precision-analytics' ),
					'' !== $email ? $email : __( '(your service account)', 'precision-analytics' ),
					'' !== ( $context['property'] ?? '' ) ? $context['property'] : __( '(not set)', 'precision-analytics' )
				),
				$data + [
					'link'      => 'https://analytics.google.com/analytics/web/#/admin',
					'link_text' => __( 'Open Google Analytics Admin', 'precision-analytics' ),
				]
			);
		}

		if ( 404 === $code || 'NOT_FOUND' === $status || ( 400 === $code && 'INVALID_ARGUMENT' === $status && str_contains( strtolower( $message ), 'property' ) ) ) {
			return new WP_Error(
				'precision_analytics_bad_property',
				sprintf(
					/* translators: %s: GA4 property id. */
					__( 'Google can\'t find GA4 property %s. Use the numeric Property ID (not the G- Measurement ID) — or use "Find my properties" to pick it.', 'precision-analytics' ),
					'' !== ( $context['property'] ?? '' ) ? $context['property'] : __( '(not set)', 'precision-analytics' )
				),
				$data
			);
		}

		if ( 429 === $code || 'RESOURCE_EXHAUSTED' === $status ) {
			// Too many requests at once clears in seconds; a used-up token quota doesn't.
			if ( false !== stripos( $message, 'concurrent' ) ) {
				return new WP_Error(
					'precision_analytics_busy',
					'analyticsadmin.googleapis.com' === $service
						? __( 'Google Analytics is busy with other requests; try again in a moment.', 'precision-analytics' )
						: __( 'Google Analytics is busy with other requests for this property; try again in a moment.', 'precision-analytics' ),
					$data
				);
			}
			return new WP_Error(
				'precision_analytics_quota',
				'analyticsadmin.googleapis.com' === $service
					? __( 'Google\'s request quota for the Analytics Admin API is used up for now; try again later.', 'precision-analytics' )
					: __( 'Google\'s request quota for this property is used up for now.', 'precision-analytics' ),
				$data
			);
		}

		if ( 401 === $code || 'UNAUTHENTICATED' === $status ) {
			return new WP_Error(
				'precision_analytics_unauthenticated',
				$oauth
					? __( 'Google didn\'t accept the sign-in. Try again in a minute; if it keeps happening, disconnect and connect your Google account again.', 'precision-analytics' )
					: __( 'Google didn\'t accept the sign-in. Try again in a minute; if it keeps happening, upload a fresh JSON key.', 'precision-analytics' ),
				$data
			);
		}

		return new WP_Error(
			'precision_analytics_api',
			'' !== $message
				/* translators: %s: Google's own error message. */
				? sprintf( __( 'Google said: %s', 'precision-analytics' ), $message )
				: __( 'The Google Analytics request failed.', 'precision-analytics' ),
			$data
		);
	}

	/**
	 * An error from Google's token endpoint (service-account sign-in).
	 *
	 * @param mixed                $body Decoded response body.
	 * @param array<string,string> $context
	 */
	public static function token( int $code, mixed $body, array $context = [] ): WP_Error {
		$error       = is_array( $body ) && is_string( $body['error'] ?? null ) ? $body['error'] : '';
		$description = is_array( $body ) && is_string( $body['error_description'] ?? null ) ? $body['error_description'] : '';
		$data        = [ 'status' => $code ];
		$lower       = strtolower( $description );

		if ( str_contains( $lower, 'short-lived' ) || str_contains( $lower, 'iat' ) || str_contains( $lower, 'timeframe' ) ) {
			return new WP_Error( 'precision_analytics_clock', __( 'Google rejected the sign-in because this server\'s clock is off. Ask your host to sync the server time (NTP), then try again.', 'precision-analytics' ), $data );
		}
		if ( str_contains( $lower, 'invalid jwt signature' ) || str_contains( $lower, 'account not found' ) || str_contains( $lower, 'disabled' ) || 'invalid_grant' === $error ) {
			return new WP_Error(
				'precision_analytics_key_rejected',
				sprintf(
					/* translators: %s: service-account email. */
					__( 'Google no longer accepts this key for %s — the key or the service account may have been deleted or disabled in Google Cloud. Create a new JSON key and add it here.', 'precision-analytics' ),
					'' !== ( $context['email'] ?? '' ) ? $context['email'] : __( 'the service account', 'precision-analytics' )
				),
				$data + [
					'link'      => 'https://console.cloud.google.com/iam-admin/serviceaccounts' . ( '' !== ( $context['project'] ?? '' ) ? '?project=' . rawurlencode( $context['project'] ) : '' ),
					'link_text' => __( 'Open your service accounts', 'precision-analytics' ),
				]
			);
		}

		return new WP_Error(
			'precision_analytics_token',
			'' !== $description
				/* translators: %s: Google's own error message. */
				? sprintf( __( 'Google sign-in failed: %s', 'precision-analytics' ), $description )
				: __( 'Could not sign in to Google with the service account.', 'precision-analytics' ),
			$data
		);
	}
}
