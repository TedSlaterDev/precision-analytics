<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Reporting;

use OrchardGrove\PrecisionAnalytics\Reporting\Auth\AuthInterface;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only GA4 Admin API calls: behind "Find my properties", the properties
 * the credentials can see, and which of them owns this site's Measurement ID
 * (so the right one is picked without anyone looking up a Property ID); and a
 * property's custom dimensions, for the Attributes tab's check.
 */
final class AdminApiClient {

	private const BASE = 'https://analyticsadmin.googleapis.com/v1beta/';

	/** Pages of account summaries to read (200 accounts each). */
	private const MAX_PAGES = 10;

	/** @param array<string,string> $context For error messages; see GoogleError. */
	public function __construct(
		private AuthInterface $auth,
		private array $context = []
	) {}

	/**
	 * Every GA4 property the credentials can see.
	 *
	 * @return array<int,array{id:string,name:string,account:string}>|WP_Error
	 */
	public function properties(): array|WP_Error {
		$out   = [];
		$token = '';
		for ( $page = 0; $page < self::MAX_PAGES; $page++ ) {
			$body = $this->get( 'accountSummaries', [ 'pageSize' => 200 ] + ( '' !== $token ? [ 'pageToken' => $token ] : [] ) );
			if ( is_wp_error( $body ) ) {
				return $body;
			}
			foreach ( is_array( $body['accountSummaries'] ?? null ) ? $body['accountSummaries'] : [] as $account ) {
				foreach ( is_array( $account['propertySummaries'] ?? null ) ? $account['propertySummaries'] : [] as $property ) {
					$id = self::numericId( (string) ( $property['property'] ?? '' ) );
					if ( '' === $id ) {
						continue;
					}
					$out[] = [
						'id'      => $id,
						'name'    => (string) ( $property['displayName'] ?? $id ),
						'account' => (string) ( $account['displayName'] ?? '' ),
					];
				}
			}
			$token = is_string( $body['nextPageToken'] ?? null ) ? $body['nextPageToken'] : '';
			if ( '' === $token ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * The Measurement IDs (G-…) of a property's web data streams.
	 *
	 * @return string[]|WP_Error
	 */
	public function measurementIds( string $property_id ): array|WP_Error {
		$body = $this->get( 'properties/' . rawurlencode( $property_id ) . '/dataStreams', [ 'pageSize' => 200 ] );
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		$ids = [];
		foreach ( is_array( $body['dataStreams'] ?? null ) ? $body['dataStreams'] : [] as $stream ) {
			$id = $stream['webStreamData']['measurementId'] ?? null;
			if ( is_string( $id ) && '' !== $id ) {
				$ids[] = strtoupper( $id );
			}
		}
		return $ids;
	}

	/**
	 * The property whose web stream carries $measurement_id, checking at most
	 * $limit properties (one request each). Null if none matches.
	 *
	 * @param array<int,array{id:string,name:string,account:string}> $properties
	 */
	public function findByMeasurementId( array $properties, string $measurement_id, int $limit = 25, int $budget_seconds = 15 ): ?string {
		$measurement_id = strtoupper( trim( $measurement_id ) );
		if ( '' === $measurement_id ) {
			return null;
		}
		$deadline = time() + $budget_seconds;
		foreach ( array_slice( $properties, 0, $limit ) as $property ) {
			if ( time() >= $deadline ) {
				return null; // Out of time — the list is still shown for a manual pick.
			}
			$ids = $this->measurementIds( $property['id'] );
			if ( is_wp_error( $ids ) ) {
				// One property we can't read is skipped; anything else (API off,
				// network, quota, a rejected key) would fail for all of them.
				if ( in_array( $ids->get_error_code(), [ 'precision_analytics_no_access', 'precision_analytics_bad_property' ], true ) ) {
					continue;
				}
				return null;
			}
			if ( in_array( $measurement_id, $ids, true ) ) {
				return $property['id'];
			}
		}
		return null;
	}

	/**
	 * A property's custom dimensions (GA4 doesn't list archived ones).
	 *
	 * @return array<int,array{parameter:string,name:string,scope:string}>|WP_Error scope: EVENT, USER or ITEM.
	 */
	public function customDimensions( string $property_id ): array|WP_Error {
		$out   = [];
		$token = '';
		for ( $page = 0; $page < self::MAX_PAGES; $page++ ) {
			$body = $this->get( 'properties/' . rawurlencode( $property_id ) . '/customDimensions', [ 'pageSize' => 200 ] + ( '' !== $token ? [ 'pageToken' => $token ] : [] ) );
			if ( is_wp_error( $body ) ) {
				return $body;
			}
			foreach ( is_array( $body['customDimensions'] ?? null ) ? $body['customDimensions'] : [] as $dimension ) {
				$param = is_array( $dimension ) ? (string) ( $dimension['parameterName'] ?? '' ) : '';
				if ( '' === $param ) {
					continue;
				}
				$out[] = [
					'parameter' => $param,
					'name'      => (string) ( $dimension['displayName'] ?? $param ),
					'scope'     => strtoupper( (string) ( $dimension['scope'] ?? 'EVENT' ) ),
				];
			}
			$token = is_string( $body['nextPageToken'] ?? null ) ? $body['nextPageToken'] : '';
			if ( '' === $token ) {
				break;
			}
		}
		return $out;
	}

	/** "properties/123" → "123" (or '' if it isn't one). */
	public static function numericId( string $resource ): string {
		return preg_match( '#^properties/(\d+)$#', $resource, $m ) ? $m[1] : '';
	}

	/**
	 * @param array<string,scalar> $query
	 * @return array<string,mixed>|WP_Error
	 */
	private function get( string $path, array $query = [] ): array|WP_Error {
		$token = $this->auth->accessToken();
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$response = wp_remote_get(
			add_query_arg( $query, self::BASE . $path ),
			[
				'timeout' => 10,
				'headers' => [ 'Authorization' => 'Bearer ' . $token ],
			]
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $code ) {
			return GoogleError::api( $code, $body, $this->context + [ 'service' => 'analyticsadmin.googleapis.com' ] );
		}
		return is_array( $body ) ? $body : [];
	}
}
