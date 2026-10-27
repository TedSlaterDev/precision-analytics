<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Settings;

use OrchardGrove\PrecisionAnalytics\Reporting\Reports;
use OrchardGrove\PrecisionAnalytics\Reporting\ReportsPage;
use OrchardGrove\PrecisionAnalytics\Tracking\Dimensions;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * The Attributes tab's check with Google Analytics: for each attribute, is
 * it on here, is a custom dimension registered in GA4 for the name and scope
 * it is sent with, and have values arrived in the last two days? Scroll
 * depth's percentage parameter gets a row too while it is on (or while GA4
 * still has a dimension for it), counted in events rather than page views,
 * since only its scroll_depth events carry it.
 *
 * Two kinds of request, both read-only: the property's custom dimensions
 * (Admin API), then — for each attribute that is on and registered — the
 * page views carrying a value, with a few examples (Data API). The answer
 * is kept ten minutes per property and set of attribute settings; "Check
 * again" asks afresh.
 */
final class DimensionCheck {

	public const ACTION = 'precision_analytics_check_dimensions';

	/** Seconds an answer is kept. */
	private const TTL = 600;

	/** Custom dimensions a standard GA4 property allows, by scope. */
	public const LIMITS = [
		'EVENT' => 50,
		'USER'  => 25,
	];

	/** Attributes with a different value on (almost) every page: registering them is optional. */
	private const OPTIONAL = [ 'post_id', 'tags' ];

	public function __construct(
		private Options $options,
		private Reports $reports
	) {}

	/**
	 * The check, from the copy kept for these settings unless $fresh.
	 *
	 * @return array{rows:array<string,array<string,mixed>>,others:array<int,array{parameter:string,name:string,scope:string}>,counts:array<string,int>,checked:int,error:?array{message:string,link:string,link_text:string}}
	 */
	public function run( bool $fresh = false ): array {
		$key = 'precision_analytics_dimcheck_' . md5( $this->reports->accessFingerprint() . '|' . implode( ',', $this->reports->reportHosts() ) . '|' . wp_json_encode( $this->attributes() ) );
		if ( ! $fresh ) {
			$kept = get_transient( $key );
			if ( is_array( $kept ) && isset( $kept['rows'], $kept['checked'] ) ) {
				return $kept;
			}
		}
		$property   = trim( $this->options->str( 'reporting.property_id' ) );
		$registered = $this->reports->adminClient()->customDimensions( $property );
		if ( is_wp_error( $registered ) ) {
			// Not kept: the next look asks again.
			return [ 'rows' => [], 'others' => [], 'counts' => [], 'checked' => time(), 'error' => self::errorOf( $registered ) ];
		}
		$result = self::compare( $this->attributes(), $registered );
		$this->addUsage( $result['rows'] );
		$result += [ 'checked' => time(), 'error' => null ];
		set_transient( $key, $result, self::TTL );
		return $result;
	}

	/**
	 * Each attribute as it is set here, then scroll depth's percentage
	 * (Settings → Advanced; sent with gtag only): 'name' is the dimension
	 * name to suggest, 'metric' what carries it, and 'extra' marks a row
	 * shown only when it is on or GA4 has a dimension for it.
	 *
	 * @return array<string,array{label:string,on:bool,param:string,scope:string,name?:string,metric?:string,extra?:bool}>
	 */
	public function attributes(): array {
		$dimensions = new Dimensions( $this->options );
		$out        = [];
		foreach ( Dimensions::REGISTRY as $key => $meta ) {
			$out[ $key ] = [
				'label' => $meta['label'],
				'on'    => $this->options->bool( "attributes.$key" ),
				'param' => $dimensions->paramName( $key ),
				'scope' => $meta['scope'],
			];
		}
		$out['scroll_depth'] = [
			'label'  => __( 'Scroll depth', 'precision-analytics' ),
			'on'     => $this->options->bool( 'events.scroll_depth' ) && 'gtag' === $this->options->str( 'general.transport', 'gtag' ),
			'param'  => 'percentage',
			'scope'  => 'event',
			'name'   => 'Percentage', // MonsterInsights' name for it.
			'metric' => 'eventCount',
			'extra'  => true,
		];
		return $out;
	}

	/**
	 * Settings against what GA4 has registered. GA4 parameter names are case
	 * sensitive. State: off, ok (registered as sent; usage added later),
	 * scope (registered with another scope), missing, optional (missing, but
	 * fine to leave). 'alt': a dimension GA4 has under the name another
	 * plugin used, when this attribute's own name isn't registered.
	 *
	 * @param array<string,array{label:string,on:bool,param:string,scope:string}> $attributes
	 * @param array<int,array{parameter:string,name:string,scope:string}>         $registered
	 * @return array{rows:array<string,array<string,mixed>>,others:array<int,array{parameter:string,name:string,scope:string}>,counts:array<string,int>}
	 */
	public static function compare( array $attributes, array $registered ): array {
		$by_param = [];
		$counts   = [];
		foreach ( $registered as $dimension ) {
			$by_param[ $dimension['parameter'] ][] = $dimension;
			$counts[ $dimension['scope'] ]         = ( $counts[ $dimension['scope'] ] ?? 0 ) + 1;
		}
		$rows = [];
		$used = [];
		foreach ( $attributes as $key => $attribute ) {
			$want  = 'user' === $attribute['scope'] ? 'USER' : 'EVENT';
			$found = null;
			foreach ( $by_param[ $attribute['param'] ] ?? [] as $dimension ) {
				if ( null === $found || $dimension['scope'] === $want ) {
					$found = $dimension;
				}
			}
			if ( null !== $found ) {
				$used[ $found['parameter'] . '|' . $found['scope'] ] = true;
			}
			$alt     = null;
			$mi_name = Dimensions::MONSTERINSIGHTS_NAMES[ $key ] ?? '';
			if ( null === $found && '' !== $mi_name && $mi_name !== $attribute['param'] ) {
				$alt = $by_param[ $mi_name ][0] ?? null;
				if ( null !== $alt ) {
					$used[ $alt['parameter'] . '|' . $alt['scope'] ] = true;
				}
			}
			$state = match ( true ) {
				! $attribute['on']           => 'off',
				null === $found              => in_array( $key, self::OPTIONAL, true ) && null === $alt ? 'optional' : 'missing',
				$found['scope'] !== $want    => 'scope',
				default                      => 'ok',
			};
			if ( 'off' === $state && null === $found && ! empty( $attribute['extra'] ) ) {
				continue; // Not in use, and nothing in GA4 for it: nothing to say.
			}
			$rows[ $key ] = $attribute + [
				'state'      => $state,
				'dimension'  => $found,
				'alt'        => $alt,
				'api_name'   => ( 'USER' === $want ? 'customUser:' : 'customEvent:' ) . $attribute['param'],
				'usage'      => null,
			];
		}
		$others = array_values( array_filter( $registered, static fn( $d ) => ! isset( $used[ $d['parameter'] . '|' . $d['scope'] ] ) ) );
		return [ 'rows' => $rows, 'others' => $others, 'counts' => $counts ];
	}

	/**
	 * The Data API request for an attribute's last two days: page views (or
	 * $metric: events, for a parameter only events carry) with a value (not
	 * "(not set)"), its commonest values first.
	 *
	 * @return array<string,mixed>
	 */
	public static function usageRequest( string $api_name, string $metric = 'screenPageViews' ): array {
		return [
			'dateRanges'         => [ [ 'startDate' => 'yesterday', 'endDate' => 'today' ] ],
			'dimensions'         => [ [ 'name' => $api_name ] ],
			'metrics'            => [ [ 'name' => $metric ] ],
			'dimensionFilter'    => [ 'notExpression' => [ 'filter' => [ 'fieldName' => $api_name, 'stringFilter' => [ 'matchType' => 'EXACT', 'value' => '(not set)' ] ] ] ],
			'metricAggregations' => [ 'TOTAL' ],
			'orderBys'           => [ [ 'desc' => true, 'metric' => [ 'metricName' => $metric ] ] ],
			'limit'              => 5,
		];
	}

	/**
	 * Page views with a value and up to three example values, from a usageRequest() response.
	 *
	 * @param array<string,mixed> $response
	 * @return array{views:int,examples:string[]}
	 */
	public static function usage( array $response ): array {
		$views    = 0;
		$examples = [];
		foreach ( is_array( $response['rows'] ?? null ) ? $response['rows'] : [] as $row ) {
			$value  = (string) ( $row['dimensionValues'][0]['value'] ?? '' );
			$count  = (int) ( $row['metricValues'][0]['value'] ?? 0 );
			$views += $count;
			if ( '' !== $value && '(not set)' !== $value && '(other)' !== $value && count( $examples ) < 3 ) {
				$examples[] = $value;
			}
		}
		$total = $response['totals'][0]['metricValues'][0]['value'] ?? null;
		return [
			'views'    => is_numeric( $total ) ? (int) $total : $views,
			'examples' => $examples,
		];
	}

	/**
	 * Ask the Data API about each attribute that is on and registered as
	 * sent, five to a batch; a batch Google rejects is asked one by one, so
	 * one dimension it can't report on yet doesn't hide the rest.
	 *
	 * @param array<string,array<string,mixed>> $rows
	 */
	private function addUsage( array &$rows ): void {
		$keys = array_keys( array_filter( $rows, static fn( $row ) => 'ok' === $row['state'] ) );
		foreach ( array_chunk( $keys, 5 ) as $chunk ) {
			$requests = array_map( fn( $key ) => $this->reports->withHosts( self::usageRequest( (string) $rows[ $key ]['api_name'], (string) ( $rows[ $key ]['metric'] ?? 'screenPageViews' ) ) ), $chunk );
			$answers  = $this->reports->client()->batchRunReports( $requests );
			foreach ( $chunk as $i => $key ) {
				$answer = is_wp_error( $answers ) ? $this->reports->client()->runReport( $requests[ $i ] ) : $answers[ $i ];
				if ( is_wp_error( $answer ) ) {
					$rows[ $key ]['usage'] = [ 'error' => $answer->get_error_message() ];
					continue;
				}
				$rows[ $key ]['usage'] = self::usage( $answer );
				if ( 0 === $rows[ $key ]['usage']['views'] ) {
					$rows[ $key ]['state'] = 'quiet';
				}
			}
		}
	}

	/** @return array{message:string,link:string,link_text:string} */
	private static function errorOf( WP_Error $error ): array {
		$data = $error->get_error_data();
		return [
			'message'   => $error->get_error_message(),
			'link'      => is_array( $data ) && is_string( $data['link'] ?? null ) ? $data['link'] : '',
			'link_text' => is_array( $data ) && is_string( $data['link_text'] ?? null ) ? $data['link_text'] : '',
		];
	}

	// --- Output ------------------------------------------------------------

	/**
	 * The check as HTML for the Attributes tab.
	 *
	 * @param array{rows:array<string,array<string,mixed>>,others:array<int,array{parameter:string,name:string,scope:string}>,counts:array<string,int>,checked:int,error:?array{message:string,link:string,link_text:string}} $result
	 */
	public static function render( array $result ): string {
		$again = '<button type="button" class="button-link" id="pa-dimcheck-again">' . esc_html__( 'Check again', 'precision-analytics' ) . '</button>';
		if ( null !== $result['error'] ) {
			$html = '<p class="pa-warn">' . esc_html__( 'Couldn\'t ask Google Analytics:', 'precision-analytics' ) . ' ' . esc_html( $result['error']['message'] );
			if ( '' !== $result['error']['link'] ) {
				$html .= ' <a href="' . esc_url( $result['error']['link'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( '' !== $result['error']['link_text'] ? $result['error']['link_text'] : __( 'How to fix it', 'precision-analytics' ) ) . '</a>';
			}
			return $html . ' ' . $again . '</p>';
		}

		$html  = '<p class="description pa-dimcheck-when">' . esc_html(
			sprintf(
				/* translators: %s: date and/or time. */
				__( 'Checked with Google Analytics (%s), for the settings as saved.', 'precision-analytics' ),
				ReportsPage::when( (int) $result['checked'] )
			)
		) . ' ' . $again . '</p>';
		$html .= '<table class="widefat striped pa-dimcheck"><thead><tr><th scope="col">' . esc_html__( 'Attribute', 'precision-analytics' ) . '</th><th scope="col">'
			. esc_html__( 'Sent as', 'precision-analytics' ) . '</th><th scope="col">' . esc_html__( 'In Google Analytics', 'precision-analytics' ) . '</th></tr></thead><tbody>';
		foreach ( $result['rows'] as $key => $row ) {
			$html .= '<tr class="pa-dimcheck-' . esc_attr( (string) $row['state'] ) . '"><td>' . esc_html( (string) $row['label'] ) . '</td><td>';
			$html .= $row['on'] ? '<code>' . esc_html( (string) $row['param'] ) . '</code> <span class="description">(' . esc_html( 'user' === $row['scope'] ? __( 'user property', 'precision-analytics' ) : __( 'event parameter', 'precision-analytics' ) ) . ')</span>' : '<span class="description">' . esc_html__( 'Off', 'precision-analytics' ) . '</span>';
			$html .= '</td><td>' . self::verdict( (string) $key, $row ) . '</td></tr>';
		}
		$html .= '</tbody></table>';

		$counts = $result['counts'];
		$html  .= '<p class="description">' . esc_html(
			sprintf(
				/* translators: 1: a number, 2: a number, 3: a number, 4: a number. */
				__( 'This property has %1$s of %2$s event-scoped and %3$s of %4$s user-scoped custom dimensions (a standard property\'s limits).', 'precision-analytics' ),
				number_format_i18n( (int) ( $counts['EVENT'] ?? 0 ) ),
				number_format_i18n( self::LIMITS['EVENT'] ),
				number_format_i18n( (int) ( $counts['USER'] ?? 0 ) ),
				number_format_i18n( self::LIMITS['USER'] )
			)
		);
		if ( $result['others'] ) {
			$names = array_map( static fn( $d ) => '<code>' . esc_html( $d['parameter'] ) . '</code>', $result['others'] );
			$html .= ' ' . esc_html(
				sprintf(
					/* translators: %s: a number. */
					_n( '%s of them isn\'t one of these attributes:', '%s of them aren\'t these attributes:', count( $result['others'] ), 'precision-analytics' ),
					number_format_i18n( count( $result['others'] ) )
				)
			) . ' ' . implode( ', ', $names ) . '.';
		}
		return $html . '</p>';
	}

	/** One attribute's state, in words. @param array<string,mixed> $row */
	private static function verdict( string $key, array $row ): string {
		$dimension = is_array( $row['dimension'] ) ? $row['dimension'] : null;
		$scope     = 'user' === $row['scope'] ? __( 'User', 'precision-analytics' ) : __( 'Event', 'precision-analytics' );
		$how       = sprintf(
			'user' === $row['scope']
				/* translators: 1: dimension name, 2: scope (Event or User), 3: parameter name. */
				? __( 'In GA4: Admin → Custom definitions → Create custom dimension — name "%1$s", scope %2$s, user property %3$s.', 'precision-analytics' )
				/* translators: 1: dimension name, 2: scope (Event or User), 3: parameter name. */
				: __( 'In GA4: Admin → Custom definitions → Create custom dimension — name "%1$s", scope %2$s, event parameter %3$s.', 'precision-analytics' ),
			(string) ( $row['name'] ?? $row['label'] ),
			$scope,
			(string) $row['param']
		);
		$alt  = is_array( $row['alt'] ) ? $row['alt'] : null;
		$note = '';
		if ( null !== $alt ) {
			$note .= ' ' . sprintf(
				/* translators: 1: a parameter name, 2: the same parameter name. */
				__( 'GA4 has a dimension for "%1$s" (the name MonsterInsights used): to keep its history, type %2$s as this attribute\'s name above and save.', 'precision-analytics' ),
				$alt['parameter'],
				$alt['parameter']
			);
		}
		if ( 'author' === $key && in_array( $row['state'], [ 'missing', 'scope' ], true ) ) {
			$note .= ' ' . __( 'Until it is, authors\' "Your posts" counts only their 50 newest posts.', 'precision-analytics' );
		}

		switch ( $row['state'] ) {
			case 'off':
				return self::badge( 'off', null !== $dimension
					? sprintf(
						/* translators: %s: dimension name. */
						__( 'Off here. GA4 still has a dimension for it ("%s"), which gets no new values.', 'precision-analytics' ),
						$dimension['name']
					)
					: __( 'Off here.', 'precision-analytics' ) );
			case 'missing':
				return self::badge( 'bad', __( 'Not registered.', 'precision-analytics' ) . ' ' . $how . $note );
			case 'optional':
				return self::badge( 'info', __( 'Not registered — optional. It has a different value on almost every page, so GA4\'s reports would mostly show "(other)". Register it only if you need it.', 'precision-analytics' ) . ' ' . $how );
			case 'scope':
				return self::badge(
					'bad',
					sprintf(
						/* translators: 1: dimension name, 2: its scope in GA4, 3: the scope this plugin sends. */
						__( 'Registered as "%1$s" with %2$s scope, but this plugin sends it with %3$s scope, so GA4 shows "(not set)". GA4 can\'t change a dimension\'s scope: archive it, then create it again.', 'precision-analytics' ),
						null !== $dimension ? $dimension['name'] : '',
						null !== $dimension && 'USER' === $dimension['scope'] ? __( 'User', 'precision-analytics' ) : __( 'Event', 'precision-analytics' ),
						$scope
					) . ' ' . $how . $note
				);
		}

		$usage = is_array( $row['usage'] ) ? $row['usage'] : null;
		/* translators: 1: dimension name, 2: scope (Event or User). */
		$registered = sprintf( __( 'Registered as "%1$s" (%2$s scope).', 'precision-analytics' ), null !== $dimension ? $dimension['name'] : '', $scope );
		if ( null === $usage ) {
			return self::badge( 'ok', $registered );
		}
		if ( isset( $usage['error'] ) ) {
			return self::badge( 'info', $registered . ' ' . __( 'Google couldn\'t report on it just now:', 'precision-analytics' ) . ' ' . (string) $usage['error'] );
		}
		if ( 'quiet' === $row['state'] ) {
			return self::badge( 'warn', $registered . ' ' . __( 'No values in the last two days. A dimension fills only from when it is registered, so a new one can take a day; otherwise check that the name above matches.', 'precision-analytics' ) );
		}
		$count    = (int) $usage['views'];
		$examples = $usage['examples'] ? wp_sprintf_l( '%l', array_map( static fn( $v ) => sprintf( /* translators: %s: a value, quoted. */ __( '“%s”', 'precision-analytics' ), $v ), $usage['examples'] ) ) : '';
		if ( 'eventCount' === ( $row['metric'] ?? '' ) ) {
			$values = '' !== $examples
				/* translators: 1: a number of events, 2: example values, comma-separated. */
				? sprintf( _n( '%1$s scroll_depth event with a value in the last two days, such as %2$s.', '%1$s scroll_depth events with a value in the last two days, such as %2$s.', $count, 'precision-analytics' ), number_format_i18n( $count ), $examples )
				/* translators: %s: a number of events. */
				: sprintf( _n( '%s scroll_depth event with a value in the last two days.', '%s scroll_depth events with a value in the last two days.', $count, 'precision-analytics' ), number_format_i18n( $count ) );
		} else {
			$values = '' !== $examples
				/* translators: 1: a number of page views, 2: example values, comma-separated. */
				? sprintf( _n( '%1$s page view with a value in the last two days, such as %2$s.', '%1$s page views with a value in the last two days, such as %2$s.', $count, 'precision-analytics' ), number_format_i18n( $count ), $examples )
				/* translators: %s: a number of page views. */
				: sprintf( _n( '%s page view with a value in the last two days.', '%s page views with a value in the last two days.', $count, 'precision-analytics' ), number_format_i18n( $count ) );
		}
		return self::badge( 'ok', $registered . ' ' . $values );
	}

	/** A state icon and its words (escaped here). */
	private static function badge( string $kind, string $text ): string {
		$icon = [
			'ok'   => 'yes-alt',
			'warn' => 'warning',
			'bad'  => 'dismiss',
			'info' => 'info-outline',
			'off'  => 'minus',
		][ $kind ] ?? 'info-outline';
		$label = [
			'ok'   => __( 'OK:', 'precision-analytics' ),
			'warn' => __( 'Check:', 'precision-analytics' ),
			'bad'  => __( 'Problem:', 'precision-analytics' ),
			'info' => __( 'Note:', 'precision-analytics' ),
			'off'  => __( 'Off:', 'precision-analytics' ),
		][ $kind ] ?? '';
		return '<span class="pa-dimcheck-state is-' . esc_attr( $kind ) . '"><span class="dashicons dashicons-' . esc_attr( $icon ) . '" aria-hidden="true"></span><span class="screen-reader-text">' . esc_html( $label ) . ' </span>' . esc_html( $text ) . '</span>';
	}
}
