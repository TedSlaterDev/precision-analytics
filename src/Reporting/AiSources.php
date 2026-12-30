<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Reporting;

defined( 'ABSPATH' ) || exit;

/**
 * Which GA4 sessions came from an AI service, and their figures (pure;
 * unit-tested), for Reports → AI readers.
 *
 * A session counts when GA4 files it under its own "AI Assistant" channel or
 * its source is a known AI service. Both are needed: GA4 puts some of them
 * under Referral (Microsoft 365 Copilot, Edge's Copilot sidebar, Meta AI) or
 * gives them no medium at all ("gemini / (not set)"). The owner can add
 * sources (Settings → Reporting → "Also count these sources") and leave
 * sources out ("Never count these sources"), each matched as that source or
 * any subdomain of it. Readers sent by an AI app that passes no referrer
 * arrive as Direct, and clicks from Google's own AI answers as google /
 * organic; nothing can tell those apart.
 */
final class AiSources {

	/** GA4's channel for them (in the Default Channel Group since May 2026). */
	public const CHANNEL = 'AI Assistant';

	/** Known AI services' session sources, as one RE2 pattern for GA4 (case ignored). */
	public const SOURCE_PATTERN = 'chatgpt|openai|copilot|edgeservices\.bing\.com|gemini\.google|^gemini$|bard\.google|perplexity|claude\.ai|^claude$|meta\.ai|grok\.com|^grok$|deepseek|mistral\.ai|duck\.ai';

	/** At most this many lines in each of the owner's lists, of at most this many characters. */
	public const MAX_LINES = 50;
	public const MAX_LINE  = 100;

	/** Service => what its sources contain; first match wins. A source that matches none is shown as itself. */
	private const SERVICES = [
		'ChatGPT'    => '/chatgpt|openai/i',
		'Copilot'    => '/copilot|edgeservices\.bing/i',
		'Gemini'     => '/gemini|bard\.google/i',
		'Perplexity' => '/perplexity/i',
		'Claude'     => '/claude/i',
		'Meta AI'    => '/meta\.ai/i',
		'Grok'       => '/grok/i',
		'DeepSeek'   => '/deepseek/i',
		'Mistral'    => '/mistral/i',
		'Duck.ai'    => '/duck\.ai/i',
	];

	/**
	 * One of the owner's source lists, cleaned: one source a line, trimmed,
	 * lower case, printable ASCII only, no repeats, at most MAX_LINES lines
	 * of at most MAX_LINE characters. Lines that are anything else are
	 * dropped.
	 *
	 * @return string[]
	 */
	public static function lines( string $raw ): array {
		$out = [];
		foreach ( preg_split( '/\R/', $raw ) ?: [] as $line ) {
			$line = strtolower( trim( $line ) );
			if ( '' === $line || strlen( $line ) > self::MAX_LINE || 1 !== preg_match( '/^[\x20-\x7e]+$/', $line ) ) {
				continue;
			}
			$out[ $line ] = $line;
			if ( count( $out ) >= self::MAX_LINES ) {
				break;
			}
		}
		return array_values( $out );
	}

	/** A list as the setting stores it: lines() joined by newlines. */
	public static function clean( string $raw ): string {
		return implode( "\n", self::lines( $raw ) );
	}

	/**
	 * An RE2 pattern (PCRE reads it the same) matching any of these sources
	 * or a subdomain of one: "you.com" matches "you.com" and "www.you.com",
	 * never "notyou.com". Every punctuation character is escaped, so a line
	 * is always plain text, never a pattern.
	 *
	 * @param string[] $sources
	 */
	public static function sourcePattern( array $sources ): string {
		$quoted = array_map( static fn( string $s ): string => (string) preg_replace_callback( '/[!-\/:-@\[-`{-~]/', static fn( array $m ): string => chr( 92 ) . $m[0], $s ), $sources );
		return '(^|\.)(' . implode( '|', $quoted ) . ')$';
	}

	/**
	 * The Data API filter for those sessions, with the owner's additions and
	 * exclusions; narrowed to some exact sources when $only is given (one
	 * service's, for its own page).
	 *
	 * @param string[] $also  Sources to count as well (lines()).
	 * @param string[] $never Sources never to count (lines()).
	 * @param string[] $only  Exact GA4 sources to keep ([] = all of them).
	 * @return array<string,mixed>
	 */
	public static function filter( array $also = [], array $never = [], array $only = [] ): array {
		$any = [
			[ 'filter' => [ 'fieldName' => 'sessionDefaultChannelGroup', 'stringFilter' => [ 'matchType' => 'EXACT', 'value' => self::CHANNEL ] ] ],
			[ 'filter' => [ 'fieldName' => 'sessionSource', 'stringFilter' => [ 'matchType' => 'PARTIAL_REGEXP', 'value' => self::SOURCE_PATTERN, 'caseSensitive' => false ] ] ],
		];
		if ( $also ) {
			$any[] = [ 'filter' => [ 'fieldName' => 'sessionSource', 'stringFilter' => [ 'matchType' => 'PARTIAL_REGEXP', 'value' => self::sourcePattern( $also ), 'caseSensitive' => false ] ] ];
		}
		$all = [ [ 'orGroup' => [ 'expressions' => $any ] ] ];
		if ( $never ) {
			$all[] = [ 'notExpression' => [ 'filter' => [ 'fieldName' => 'sessionSource', 'stringFilter' => [ 'matchType' => 'PARTIAL_REGEXP', 'value' => self::sourcePattern( $never ), 'caseSensitive' => false ] ] ] ];
		}
		if ( $only ) {
			$all[] = [ 'filter' => [ 'fieldName' => 'sessionSource', 'inListFilter' => [ 'values' => array_values( array_map( 'strval', $only ) ), 'caseSensitive' => true ] ] ];
		}
		return 1 === count( $all ) ? $all[0] : [ 'andGroup' => [ 'expressions' => $all ] ];
	}

	/**
	 * Whether filter() lets a session through (PHP's reading of it, for
	 * tests): GA4's channel, a known source or an added one, and not a
	 * left-out one.
	 *
	 * @param string[] $also
	 * @param string[] $never
	 */
	public static function counts( string $source, string $channel, array $also = [], array $never = [] ): bool {
		$match = static fn( string $pattern ): bool => 1 === preg_match( '#' . $pattern . '#i', $source ); // '#' is always escaped in sourcePattern() and absent from SOURCE_PATTERN.
		$in    = self::CHANNEL === $channel || $match( self::SOURCE_PATTERN ) || ( $also && $match( self::sourcePattern( $also ) ) );
		return $in && ! ( $never && $match( self::sourcePattern( $never ) ) );
	}

	/** The service a session source belongs to: its name, or the source itself. */
	public static function service( string $source ): string {
		foreach ( self::SERVICES as $name => $pattern ) {
			if ( 1 === preg_match( $pattern, $source ) ) {
				return $name;
			}
		}
		return '' !== $source ? $source : '(not set)';
	}

	/**
	 * The report's figures from four Data API responses. $daily and $all
	 * reach back 2 × $count − 2 days, for the comparison: the range's whole
	 * days (today, still under way, left out) against as many days just
	 * before them.
	 *
	 * @param array<string,mixed> $daily   date × sessionSource → sessions (AI sessions only).
	 * @param array<string,mixed> $sources sessionSource → sessions, activeUsers, views, with totals (AI sessions only, the range).
	 * @param array<string,mixed> $all     date → sessions (every session).
	 * @param array<string,mixed> $pages   landingPage → sessions, views, with totals (AI sessions only, the range).
	 * @param string              $today   Y-m-d on the property's clock.
	 * @param int                 $count   Days in the range, today included.
	 * @return array<string,mixed>
	 */
	public static function summarize( array $daily, array $sources, array $all, array $pages, string $today, int $count ): array {
		$count = max( 1, $count );
		$days  = [];
		$since = '';
		$first = '';
		try {
			$end   = new \DateTimeImmutable( $today, new \DateTimeZone( 'UTC' ) );
			$first = $end->modify( '-' . ( $count - 1 ) . ' days' )->format( 'Y-m-d' );
			$since = $end->modify( '-' . max( 0, 2 * $count - 2 ) . ' days' )->format( 'Y-m-d' );
			for ( $day = new \DateTimeImmutable( $first, new \DateTimeZone( 'UTC' ) ); $day <= $end; $day = $day->modify( '+1 day' ) ) {
				$days[ $day->format( 'Y-m-d' ) ] = [ 'sessions' => 0, 'all' => 0, 'services' => [], 'sources' => [] ];
			}
		} catch ( \Exception $e ) {
			$today = '';
		}

		// Whole days for the comparison: [since, first) before, [first, today) now.
		$before  = [ 'sessions' => 0, 'all' => 0, 'services' => [] ];
		$now     = [ 'sessions' => 0, 'all' => 0, 'services' => [] ];
		$compare = static function ( string $key ) use ( $since, $first, $today ): string {
			if ( '' === $key || $key < $since || $key >= $today ) {
				return '';
			}
			return $key < $first ? 'before' : 'now';
		};
		$seen    = []; // Service => every source it had in either period: what its own page asks Google for.
		foreach ( self::rows( $daily ) as $row ) {
			$key    = self::day( (string) ( $row['dimensionValues'][0]['value'] ?? '' ) );
			$source = (string) ( $row['dimensionValues'][1]['value'] ?? '' );
			$name   = self::service( $source );
			$n      = (int) ( $row['metricValues'][0]['value'] ?? 0 );
			if ( '' !== $key && $key >= $since ) {
				$seen[ $name ][ $source ] = true;
			}
			if ( isset( $days[ $key ] ) ) {
				$days[ $key ]['sessions']           += $n;
				$days[ $key ]['services'][ $name ]   = ( $days[ $key ]['services'][ $name ] ?? 0 ) + $n;
				$days[ $key ]['sources'][ $source ]  = ( $days[ $key ]['sources'][ $source ] ?? 0 ) + $n;
			}
			$when = $compare( $key );
			if ( 'before' === $when ) {
				$before['sessions']           += $n;
				$before['services'][ $name ]   = ( $before['services'][ $name ] ?? 0 ) + $n;
			} elseif ( 'now' === $when ) {
				$now['sessions']           += $n;
				$now['services'][ $name ]   = ( $now['services'][ $name ] ?? 0 ) + $n;
			}
		}
		foreach ( self::rows( $all ) as $row ) {
			$key = self::day( (string) ( $row['dimensionValues'][0]['value'] ?? '' ) );
			$n   = (int) ( $row['metricValues'][0]['value'] ?? 0 );
			if ( isset( $days[ $key ] ) ) {
				$days[ $key ]['all'] += $n;
			}
			$when = $compare( $key );
			if ( 'before' === $when ) {
				$before['all'] += $n;
			} elseif ( 'now' === $when ) {
				$now['all'] += $n;
			}
		}
		foreach ( $days as $key => $d ) {
			arsort( $d['services'] );
			arsort( $d['sources'] );
			$days[ $key ]['services'] = $d['services'];
			$days[ $key ]['sources']  = $d['sources'];
		}

		$by = [];
		foreach ( self::rows( $sources ) as $row ) {
			$source = (string) ( $row['dimensionValues'][0]['value'] ?? '' );
			$name   = self::service( $source );
			$entry  = $by[ $name ] ?? [ 'name' => $name, 'sessions' => 0, 'views' => 0, 'share' => 0.0, 'sources' => [], 'every' => [], 'before' => 0, 'now' => 0 ];
			$entry['sessions'] += (int) ( $row['metricValues'][0]['value'] ?? 0 );
			$entry['views']    += (int) ( $row['metricValues'][2]['value'] ?? 0 );
			$entry['sources'][] = $source;
			$by[ $name ]        = $entry;
		}
		$sessions = (int) array_sum( array_column( $by, 'sessions' ) );
		foreach ( $by as $name => $entry ) {
			$by[ $name ]['share']  = $sessions > 0 ? $entry['sessions'] / $sessions : 0.0;
			$by[ $name ]['before'] = (int) ( $before['services'][ $name ] ?? 0 );
			$by[ $name ]['now']    = (int) ( $now['services'][ $name ] ?? 0 );
			$by[ $name ]['every']  = array_values( array_unique( array_merge( $entry['sources'], array_map( 'strval', array_keys( $seen[ $name ] ?? [] ) ) ) ) );
		}
		usort( $by, static fn( $a, $b ) => [ $b['sessions'], $a['name'] ] <=> [ $a['sessions'], $b['name'] ] );

		$totals = is_array( $sources['totals'][0]['metricValues'] ?? null ) ? $sources['totals'][0]['metricValues'] : [];

		$landing = [];
		foreach ( self::rows( $pages ) as $row ) {
			$landing[] = [
				'path'     => (string) ( $row['dimensionValues'][0]['value'] ?? '' ),
				'sessions' => (int) ( $row['metricValues'][0]['value'] ?? 0 ),
				'views'    => (int) ( $row['metricValues'][1]['value'] ?? 0 ),
			];
		}
		$listed = (int) array_sum( array_column( $landing, 'sessions' ) );

		return [
			'today'         => $today,
			'days'          => $days,
			'services'      => array_values( $by ),
			'sessions'      => $sessions,
			'users'         => (int) ( $totals[1]['value'] ?? 0 ),
			'views'         => isset( $totals[2]['value'] ) ? (int) $totals[2]['value'] : (int) array_sum( array_column( $by, 'views' ) ),
			'all'           => (int) array_sum( array_column( $days, 'all' ) ),
			'in_days'       => (int) array_sum( array_column( $days, 'sessions' ) ),
			'before'        => [ 'sessions' => $before['sessions'], 'all' => $before['all'] ],
			'now'           => [ 'sessions' => $now['sessions'], 'all' => $now['all'] ],
			'compare_days'  => max( 0, $count - 1 ),
			'pages'         => $landing,
			'landing_total' => max( $listed, (int) ( $pages['totals'][0]['metricValues'][0]['value'] ?? 0 ) ),
		];
	}

	/** A share of all sessions as a percentage ("0.06%", "<0.01%", "2.4%"), or "—" with no sessions. */
	public static function percent( int $part, int $all ): string {
		if ( $all <= 0 ) {
			return '—';
		}
		$pct = 100 * $part / $all;
		if ( $pct > 0 && $pct < 0.01 ) {
			return '<' . number_format_i18n( 0.01, 2 ) . '%';
		}
		return number_format_i18n( $pct, $pct < 1 ? 2 : 1 ) . '%';
	}

	/**
	 * A change from $before to $now: "+38%", "−5%", "0%", "new" (from none),
	 * or '' when there is nothing to compare.
	 */
	public static function change( int $before, int $now ): string {
		if ( $before <= 0 ) {
			return $now > 0 ? __( 'new', 'precision-analytics' ) : '';
		}
		$pct = (int) round( 100 * ( $now - $before ) / $before );
		return ( $pct > 0 ? '+' : ( $pct < 0 ? '−' : '' ) ) . number_format_i18n( abs( $pct ) ) . '%';
	}

	/**
	 * @param array<string,mixed> $response
	 * @return array<int,array<string,mixed>>
	 */
	private static function rows( array $response ): array {
		return is_array( $response['rows'] ?? null ) ? $response['rows'] : [];
	}

	/** GA4's "YYYYMMDD" as "YYYY-MM-DD" ('' if it isn't one). */
	private static function day( string $value ): string {
		return 1 === preg_match( '/^(\d{4})(\d{2})(\d{2})$/', $value, $m ) ? $m[1] . '-' . $m[2] . '-' . $m[3] : '';
	}
}
