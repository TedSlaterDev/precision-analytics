<?php
/**
 * Plugin Name: PA E2E fake Google
 * Description: Answers Precision Analytics' calls to Google (token endpoint,
 * Analytics Admin API, Analytics Data API) on the throwaway E2E site, so the
 * service-account setup can be driven end to end — including Google's
 * failure modes — without a real Google account. Mode: option
 * pa_e2e_google ('' | 'admin_disabled' | 'no_properties' | 'data_denied' |
 * 'revoked'). Every call is logged to option pa_e2e_google_calls, with the
 * hostName filter each Data API request carried ('hosts').
 * Copied into mu-plugins by tests/e2e/reporting/run.sh; never shipped.
 */

add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		if ( ! in_array( $host, [ 'oauth2.googleapis.com', 'analyticsadmin.googleapis.com', 'analyticsdata.googleapis.com' ], true ) ) {
			return $pre;
		}
		$mode  = (string) get_option( 'pa_e2e_google', '' );
		$path  = (string) wp_parse_url( $url, PHP_URL_PATH );
		$reply = static fn( int $code, array $body ) => [
			'headers'  => [],
			'body'     => wp_json_encode( $body ),
			'response' => [ 'code' => $code, 'message' => '' ],
			'cookies'  => [],
			'filename' => null,
		];

		$log   = get_option( 'pa_e2e_google_calls', [] );
		$entry = [ 'host' => $host, 'path' => $path ];

		if ( 'oauth2.googleapis.com' === $host ) {
			// The service account that signed the request (the JWT's iss claim).
			$jwt    = (string) ( $args['body']['assertion'] ?? '' );
			$parts  = explode( '.', $jwt );
			$claims = json_decode( (string) base64_decode( strtr( $parts[1] ?? '', '-_', '+/' ) ), true );
			$entry['iss'] = is_array( $claims ) ? (string) ( $claims['iss'] ?? '' ) : '';
			$log[]        = $entry;
			update_option( 'pa_e2e_google_calls', $log, false );
			if ( 'revoked' === $mode ) {
				return $reply( 400, [ 'error' => 'invalid_grant', 'error_description' => 'Invalid JWT Signature.' ] );
			}
			return $reply( 200, [ 'access_token' => 'fake-token-' . md5( $entry['iss'] ), 'expires_in' => 3600, 'token_type' => 'Bearer' ] );
		}

		$log[] = $entry;
		update_option( 'pa_e2e_google_calls', $log, false );

		if ( 'analyticsadmin.googleapis.com' === $host ) {
			if ( 'admin_disabled' === $mode ) {
				return $reply(
					403,
					[
						'error' => [
							'code'    => 403,
							'message' => 'Google Analytics Admin API has not been used in project 1234 before or it is disabled.',
							'status'  => 'PERMISSION_DENIED',
							'details' => [ [ 'reason' => 'SERVICE_DISABLED', 'metadata' => [ 'service' => 'analyticsadmin.googleapis.com' ] ] ],
						],
					]
				);
			}
			if ( str_ends_with( $path, '/accountSummaries' ) ) {
				if ( 'no_properties' === $mode ) {
					return $reply( 200, [] );
				}
				return $reply(
					200,
					[
						'accountSummaries' => [
							[ 'displayName' => 'Orchard Grove', 'propertySummaries' => [ [ 'property' => 'properties/111', 'displayName' => 'Company site' ] ] ],
							[ 'displayName' => 'Test News', 'propertySummaries' => [ [ 'property' => 'properties/222', 'displayName' => 'E2E site' ], [ 'property' => 'properties/333', 'displayName' => 'Another site' ] ] ],
						],
					]
				);
			}
			if ( preg_match( '#/properties/\d+/customDimensions$#', $path ) ) {
				// Two as the plugin sends them, one with the wrong scope (logged_in is a user property), and one of someone else's.
				return $reply(
					200,
					[
						'customDimensions' => [
							[ 'parameterName' => 'post_author', 'displayName' => 'Author', 'scope' => 'EVENT' ],
							[ 'parameterName' => 'post_type', 'displayName' => 'Post type', 'scope' => 'EVENT' ],
							[ 'parameterName' => 'primary_category', 'displayName' => 'Category', 'scope' => 'EVENT' ],
							[ 'parameterName' => 'page_type', 'displayName' => 'Page type', 'scope' => 'EVENT' ],
							[ 'parameterName' => 'logged_in', 'displayName' => 'Logged in', 'scope' => 'EVENT' ],
							[ 'parameterName' => 'campaign_x', 'displayName' => '<b>Campaign</b>', 'scope' => 'EVENT' ],
						],
					]
				);
			}
			if ( preg_match( '#/properties/(\d+)/dataStreams$#', $path, $m ) ) {
				$ids = [ '111' => 'G-COMPANY111', '222' => 'G-E2ETEST01', '333' => 'G-OTHER333' ];
				return $reply( 200, [ 'dataStreams' => [ [ 'webStreamData' => [ 'measurementId' => $ids[ $m[1] ] ?? 'G-UNKNOWN' ] ] ] ] );
			}
		}

		if ( 'analyticsdata.googleapis.com' === $host ) {
			if ( 'data_denied' === $mode ) {
				return $reply( 403, [ 'error' => [ 'code' => 403, 'message' => 'User does not have sufficient permissions for this property.', 'status' => 'PERMISSION_DENIED' ] ] );
			}
			$body = json_decode( (string) ( $args['body'] ?? '' ), true );
			$body = is_array( $body ) ? $body : [];
			if ( ! str_ends_with( $path, ':runRealtimeReport' ) ) {
				// Realtime can't be limited by host; every other report should be.
				$each           = str_ends_with( $path, ':batchRunReports' ) ? (array) ( $body['requests'] ?? [] ) : [ $body ];
				$entry['hosts'] = array_map( static fn( $r ) => pa_e2e_filters( (array) $r )['hosts'], $each );
				$entry['dims']  = array_map( static fn( $r ) => implode( ',', array_column( (array) ( $r['dimensions'] ?? [] ), 'name' ) ), $each );
				$entry['by']    = array_map( static fn( $r ) => implode( ',', array_column( pa_e2e_filters( (array) $r )['filters'], 'fieldName' ) ), $each );
				$entry['from']  = array_map( static fn( $r ) => (string) ( $r['dateRanges'][0]['startDate'] ?? '' ), $each );
				$entry['to']    = array_map( static fn( $r ) => (string) ( $r['dateRanges'][0]['endDate'] ?? '' ), $each );
				$log[ count( $log ) - 1 ] = $entry;
				update_option( 'pa_e2e_google_calls', $log, false );
			}
			if ( str_ends_with( $path, ':batchRunReports' ) ) {
				return $reply( 200, [ 'reports' => array_map( 'pa_e2e_report', (array) ( $body['requests'] ?? [] ) ) ] );
			}
			if ( str_ends_with( $path, ':runRealtimeReport' ) ) {
				return $reply( 200, pa_e2e_realtime( $body ) );
			}
			return $reply( 200, pa_e2e_report( $body ) );
		}

		return $reply( 404, [ 'error' => [ 'code' => 404, 'status' => 'NOT_FOUND', 'message' => 'Not found' ] ] );
	},
	1,
	3
);

/** A GA4 row from dimension and metric values. */
function pa_e2e_row( array $dims, array $metrics ): array {
	return [
		'dimensionValues' => array_map( static fn( $v ) => [ 'value' => (string) $v ], $dims ),
		'metricValues'    => array_map( static fn( $v ) => [ 'value' => (string) $v ], $metrics ),
	];
}

/**
 * A request's filters, flattened: the hostName values it is limited to, and
 * its other (non-negated) leaf filters.
 *
 * @return array{hosts:string[],filters:array<int,array<string,mixed>>}
 */
function pa_e2e_filters( array $request ): array {
	$out  = [ 'hosts' => [], 'filters' => [] ];
	$walk = static function ( array $expr ) use ( &$walk, &$out ): void {
		if ( isset( $expr['andGroup']['expressions'] ) ) {
			foreach ( (array) $expr['andGroup']['expressions'] as $child ) {
				$walk( (array) $child );
			}
		} elseif ( isset( $expr['filter'] ) ) {
			if ( 'hostName' === ( $expr['filter']['fieldName'] ?? '' ) ) {
				$out['hosts'] = array_values( (array) ( $expr['filter']['inListFilter']['values'] ?? [] ) );
			} else {
				$out['filters'][] = (array) $expr['filter'];
			}
		}
	};
	$walk( (array) ( $request['dimensionFilter'] ?? [] ) );
	return $out;
}

/** An hour label ("YYYYMMDDHH") on the GA4 property's clock (America/New_York, as GA4 labels hours). */
function pa_e2e_hour( int $time ): string {
	return ( new DateTimeImmutable( '@' . $time ) )->setTimezone( new DateTimeZone( 'America/New_York' ) )->format( 'YmdH' );
}

/**
 * The site's published posts as GA4 would see them, plus what GA4 also holds:
 * the front page, a story this database doesn't have, a spam hit whose title
 * is markup (anyone can send hits to a GA4 property), the site's pages (when
 * the pa_e2e_rank_pages option is set), and — unless the request is limited
 * to this site's hostnames — a story read only on a staging copy that shares
 * the property.
 *
 * @return array<int,array{path:string,title:string,author:string,weight:int}>
 */
function pa_e2e_pages( bool $all_hosts = false ): array {
	$pages = [
		[ 'path' => '/', 'title' => 'Home', 'author' => '', 'weight' => 50 ],
		[ 'path' => '/2026/10/16/a-story-this-database-lacks/', 'title' => 'A story this database lacks', 'author' => '', 'weight' => 30 ],
		[ 'path' => '/spam/', 'title' => '<img src=x onerror=alert(1)>Spam', 'author' => '', 'weight' => 25 ],
	];
	if ( $all_hosts ) {
		$pages[] = [ 'path' => '/2026/10/16/staging-only-story/', 'title' => 'Staging-only story', 'author' => '', 'weight' => 45 ];
	}
	// Pages GA4 ranks too (Top posts leaves them out) — only when a suite asks, so others' lists stay as they were.
	if ( get_option( 'pa_e2e_rank_pages' ) ) {
		foreach ( get_posts( [ 'post_type' => 'page', 'post_status' => 'publish', 'numberposts' => 5 ] ) as $page ) {
			$pages[] = [ 'path' => (string) wp_parse_url( (string) get_permalink( $page ), PHP_URL_PATH ), 'title' => get_the_title( $page ) . ' – E2E', 'author' => '', 'weight' => 48 ];
		}
	}
	$weight = 40;
	foreach ( get_posts( [ 'post_type' => 'post', 'post_status' => 'publish', 'numberposts' => 20, 'orderby' => 'ID', 'order' => 'ASC' ] ) as $post ) {
		$pages[] = [
			'path'   => (string) wp_parse_url( (string) get_permalink( $post ), PHP_URL_PATH ),
			'title'  => get_the_title( $post ) . ' – E2E',
			'author' => (string) get_the_author_meta( 'display_name', (int) $post->post_author ),
			'weight' => $weight--,
		];
	}
	// Older stories GA4 still sees, so a top-20 list has more than 20 to choose from.
	for ( $i = 1; $i <= 15; $i++ ) {
		$pages[] = [ 'path' => '/2026/09/0' . ( $i % 9 + 1 ) . '/older-story-' . $i . '/', 'title' => 'Older story ' . $i, 'author' => '', 'weight' => max( 1, 16 - $i ) ];
	}
	return $pages;
}

/** The newest hours GA4 "has", newest last: up to the hour before last (so the live report tops up the rest). */
function pa_e2e_hours(): array {
	$now   = time();
	$hours = [];
	for ( $i = 30; $i >= 2; $i-- ) {
		$hours[ pa_e2e_hour( $now - $i * HOUR_IN_SECONDS ) ] = 1000 + ( $i % 5 ) * 50;
	}
	return $hours;
}

/** One runReport request, answered from the request's own shape; like GA4, every reply names the property's time zone. */
function pa_e2e_report( array $request ): array {
	$reply                         = pa_e2e_report_rows( $request );
	$reply['metadata']['timeZone'] = 'America/New_York';
	return $reply;
}

/** The rows (and totals, notes) for one runReport request. */
function pa_e2e_report_rows( array $request ): array {
	$dims    = array_column( (array) ( $request['dimensions'] ?? [] ), 'name' );
	$metrics = count( (array) ( $request['metrics'] ?? [] ) );
	$flat    = pa_e2e_filters( $request );
	$filter  = (array) ( $flat['filters'][0] ?? [] );
	$values  = static fn( int $views ) => array_slice( [ $views, (int) ceil( $views / 2 ), $views * 30 ], 0, max( 1, $metrics ) );
	$rows    = [];

	if ( [ 'dateHour' ] === $dims ) {
		foreach ( pa_e2e_hours() as $hour => $views ) {
			$rows[] = pa_e2e_row( [ $hour ], [ $views ] );
		}
		return [ 'rows' => $rows ];
	}

	if ( 1 === count( $dims ) && preg_match( '/^custom(Event|User):/', (string) $dims[0] ) ) {
		// The Attributes check: values for each dimension it asks about — none yet for page_type.
		if ( 'customEvent:page_type' === $dims[0] ) {
			return [ 'rows' => [], 'totals' => [ pa_e2e_row( [], [ 0 ] ) ] ];
		}
		return [ 'rows' => [ pa_e2e_row( [ '<i>First</i> value' ], [ 700 ] ), pa_e2e_row( [ 'Second value' ], [ 200 ] ) ], 'totals' => [ pa_e2e_row( [], [ 1234 ] ) ] ];
	}

	if ( [ 'pageTitle' ] === $dims && 'pagePath' === ( $filter['fieldName'] ?? '' ) ) {
		// The titles GA4 holds for the homepage.
		return in_array( '/', (array) ( $filter['inListFilter']['values'] ?? [] ), true ) ? [ 'rows' => [ pa_e2e_row( [ 'Home' ], [ 900 ] ) ] ] : [ 'rows' => [] ];
	}

	if ( [ 'pagePath', 'pageTitle' ] === $dims || [ 'pagePath' ] === $dims ) {
		$pages = pa_e2e_pages( ! $flat['hosts'] );
		$scale = 10;
		if ( 'dateHour' === ( $filter['fieldName'] ?? '' ) ) {
			// The recent window holds the newest hours; the previous window gets
			// fewer views for the "rising" posts (every other one).
			$hours  = (array) ( $filter['inListFilter']['values'] ?? [] );
			$recent = in_array( array_key_last( pa_e2e_hours() ), $hours, true ) || in_array( pa_e2e_hour( time() - HOUR_IN_SECONDS ), $hours, true );
			foreach ( $pages as $i => $page ) {
				$views = $page['weight'] * 20;
				if ( ! $recent ) {
					$views = 0 === $i % 2 ? (int) ( $views / 3 ) : $views + 100;
				}
				$rows[] = pa_e2e_row( 1 === count( $dims ) ? [ $page['path'] ] : [ $page['path'], $page['title'] ], $values( $views ) );
			}
			return [ 'rows' => $rows ];
		}
		if ( 'pagePath' === ( $filter['fieldName'] ?? '' ) ) {
			$wanted = (array) ( $filter['inListFilter']['values'] ?? [] );
			// A fixed period (not up to today) has its own count per path, so a suite can tell the two apart.
			$range = (array) ( $request['dateRanges'][0] ?? [] );
			$fixed = 'today' !== (string) ( $range['endDate'] ?? 'today' );
			foreach ( $wanted as $path ) {
				$views  = $fixed ? 10 + crc32( $path . '|' . ( $range['startDate'] ?? '' ) . '|' . ( $range['endDate'] ?? '' ) ) % 90 : 100 + crc32( $path ) % 900;
				$rows[] = pa_e2e_row( 1 === count( $dims ) ? [ $path ] : [ $path, 'GA ' . $path ], $values( $views ) );
			}
			return [ 'rows' => $rows ];
		}
		if ( 'customEvent:post_author' === ( $filter['fieldName'] ?? '' ) ) {
			$name  = (string) ( $filter['stringFilter']['value'] ?? '' );
			$total = 0;
			foreach ( $pages as $page ) {
				if ( $page['author'] === $name ) {
					$views  = $page['weight'] * 7;
					$total += $views;
					$rows[] = pa_e2e_row( [ $page['path'], $page['title'] ], $values( $views ) );
				}
			}
			return [ 'rows' => $rows, 'totals' => [ pa_e2e_row( [], [ $total ] ) ] ];
		}
		$start = (string) ( $request['dateRanges'][0]['startDate'] ?? '' );
		$scale = [ 'today' => 2, 'yesterday' => 3, '29daysAgo' => 40 ][ $start ] ?? 10;
		foreach ( $pages as $page ) {
			$rows[] = pa_e2e_row( 1 === count( $dims ) ? [ $page['path'] ] : [ $page['path'], $page['title'] ], $values( $page['weight'] * $scale ) );
		}
		return [ 'rows' => $rows, 'metadata' => [ 'dataLossFromOtherRow' => '29daysAgo' === $start ] ];
	}

	$tables = [
		'sessionDefaultChannelGroup' => [ [ 'Organic Search' ], [ 'Direct' ], [ 'Organic Social' ], [ 'Referral' ] ],
		'sessionSource'              => [ [ 'google', 'organic' ], [ '(direct)', '(none)' ], [ '<b>spam.example</b>', 'referral' ] ],
		'deviceCategory'             => [ [ 'mobile' ], [ 'desktop' ], [ 'tablet' ] ],
		'country'                    => [ [ 'United States' ], [ 'Canada' ], [ 'United Kingdom' ] ],
	];
	if ( isset( $tables[ $dims[0] ?? '' ] ) ) {
		$sessions = 1000;
		foreach ( $tables[ $dims[0] ] as $dim_values ) {
			$rows[]    = pa_e2e_row( $dim_values, [ $sessions, (int) ( $sessions * 0.8 ), $sessions * 2 ] );
			$sessions = (int) ( $sessions / 2 );
		}
		return [ 'rows' => $rows, 'totals' => [ pa_e2e_row( [], [ 2000, 1600, 4000 ] ) ] ];
	}

	// Summary, popular posts, Test connection: one plain row.
	return [ 'rows' => [ [ 'metricValues' => array_fill( 0, max( 1, $metrics ), [ 'value' => '42' ] ) ] ], 'rowCount' => 1 ];
}

/** One runRealtimeReport request. */
function pa_e2e_realtime( array $request ): array {
	$dims = array_column( (array) ( $request['dimensions'] ?? [] ), 'name' );
	$rows = [];
	if ( [ 'unifiedScreenName', 'minutesAgo' ] === $dims ) {
		// The live tally: the first post's views, minute by minute (its title as browsers report it).
		$post = get_posts( [ 'post_type' => 'post', 'post_status' => 'publish', 'numberposts' => 1, 'orderby' => 'ID', 'order' => 'ASC' ] )[0] ?? null;
		if ( $post ) {
			foreach ( [ '00' => 7, '01' => 5, '02' => 3 ] as $ago => $views ) {
				$rows[] = pa_e2e_row( [ wptexturize( get_the_title( $post ) ) . ' * PA E2E * by Someone', $ago ], [ $views ] );
			}
		}
		$rows[] = pa_e2e_row( [ 'Home', '00' ], [ 40 ] );
	} elseif ( [ 'minutesAgo' ] === $dims ) {
		for ( $i = 0; $i < 30; $i++ ) {
			$rows[] = pa_e2e_row( [ sprintf( '%02d', $i ) ], [ 10 + ( $i * 7 ) % 13 ] );
		}
	} elseif ( [ 'unifiedScreenName' ] === $dims ) {
		$rows[] = pa_e2e_row( [ 'Home' ], [ 40, 44 ] );
		$rows[] = pa_e2e_row( [ '(other)' ], [ 30, 31 ] );
		$rows[] = pa_e2e_row( [ 'Breaking: E2E story' ], [ 12, 20 ] );
		// A post's document title: its title plus the site and byline.
		$post = get_posts( [ 'post_type' => 'post', 'post_status' => 'publish', 'numberposts' => 1, 'orderby' => 'ID', 'order' => 'ASC' ] )[0] ?? null;
		if ( $post ) {
			$rows[] = pa_e2e_row( [ wptexturize( get_the_title( $post ) ) . ' * PA E2E * by Someone' ], [ 8, 9 ] );
		}
		$rows[] = pa_e2e_row( [ '<i>Spam title</i>' ], [ 1, 1 ] );
	} else {
		$rows[] = pa_e2e_row( [ 'mobile', 'United States' ], [ 15 ] );
		$rows[] = pa_e2e_row( [ 'desktop', 'United States' ], [ 6 ] );
		$rows[] = pa_e2e_row( [ 'mobile', 'Canada' ], [ 2 ] );
	}
	return [ 'rows' => $rows ];
}
