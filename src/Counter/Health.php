<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Counter;

use OrchardGrove\PrecisionAnalytics\Reader\Trending;
use OrchardGrove\PrecisionAnalytics\Reporting\Explorer;
use OrchardGrove\PrecisionAnalytics\Reporting\Reports;
use OrchardGrove\PrecisionAnalytics\Reporting\ReportsPage;
use OrchardGrove\PrecisionAnalytics\Reporting\Sync;
use OrchardGrove\PrecisionAnalytics\Reporting\TopPosts;
use OrchardGrove\PrecisionAnalytics\Settings\Options;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Is the site view counter still counting? Its beacons are fire-and-forget
 * and the endpoint answers 200 whatever happens, so a host's rate limit, a
 * plugin limiting the REST API or a page cache serving pages without the
 * counter only lowers the counts, silently. This gathers the signs, for the
 * card under Settings → Reporting → Site view counter and for
 * `wp precision-analytics status`:
 *   • views counted in the last full hour, this hour so far and yesterday;
 *   • for Google's TOP most-viewed posts yesterday, the counter's count as a
 *     share of Google's — under WARN, a warning. The counter also counts
 *     readers who block Google's tag, so it normally runs above 100%;
 *   • when the five-minute job is next due (long overdue: WordPress's
 *     scheduled tasks aren't running, and trending and the live top-ups
 *     wait on them);
 *   • how old the trending list is (reader features on).
 * A warning shows where these are read; nothing is emailed.
 */
final class Health {

	/** Under this share of Google's views, the counter is likely losing views. */
	public const WARN = 0.85;

	/** Google's most-viewed posts yesterday that are compared. */
	public const TOP = 20;

	/** Under this many counted beacons behind the comparison, it is too rough to warn on. */
	public const FEW = 30;

	/** The five-minute job overdue by more than this (seconds) is a warning. */
	public const OVERDUE = 900;

	/** The admin-ajax action (and nonce) of the comparison with Google. */
	public const ACTION = 'precision_analytics_counter_health';

	/**
	 * The counter's own signs (no Google): views counted (null where the
	 * query failed), when the five-minute job is next due (0: not
	 * scheduled) and the trending list's age in seconds (null: reader
	 * features off).
	 *
	 * @return array{last_hour:?int,this_hour:?int,yesterday:?int,tally_due:int,trending_age:?int}
	 */
	public static function local( Options $options, int $now ): array {
		$hour     = Store::hourOf( $now );
		$midnight = ( new \DateTimeImmutable( '@' . $now ) )->setTimezone( wp_timezone() )->setTime( 0, 0 )->getTimestamp();
		$reader   = $options->bool( 'reader.enabled' ) && class_exists( Trending::class );
		return [
			'last_hour'    => Store::sumViews( $hour - 3600, $hour ),
			'this_hour'    => Store::sumViews( $hour, $hour + 3600 ),
			'yesterday'    => Store::sumViews( $midnight - 86400, $midnight ),
			'tally_due'    => (int) wp_next_scheduled( Sync::TALLY_HOOK ),
			'trending_age' => $reader ? Trending::age( $now ) : null,
		];
	}

	/**
	 * The lines for local() (pure; unit-tested): [text, is a warning].
	 *
	 * @param array{last_hour:?int,this_hour:?int,yesterday:?int,tally_due:int,trending_age:?int} $local
	 * @return array<int,array{0:string,1:bool}>
	 */
	public static function lines( array $local, int $now ): array {
		$n   = static fn( ?int $v ): string => null === $v ? '?' : number_format_i18n( $v );
		$out = [
			[
				sprintf(
					/* translators: 1: a number of views, 2: a number of views, 3: a number of views. */
					__( 'Views counted: %1$s in the last full hour, %2$s so far this hour, %3$s yesterday.', 'precision-analytics' ),
					$n( $local['last_hour'] ),
					$n( $local['this_hour'] ),
					$n( $local['yesterday'] )
				),
				false,
			],
		];
		if ( 0 === $local['last_hour'] && (int) $local['yesterday'] > 0 ) {
			$out[] = [ __( 'Nothing was counted in the last full hour, though views were counted yesterday. Check the endpoint above: a plugin or the host may be refusing the counter\'s requests, or the page cache may be serving pages built without the counter.', 'precision-analytics' ), true ];
		}
		$due = $local['tally_due'];
		if ( 0 === $due ) {
			$out[] = [ __( 'The five-minute job isn\'t scheduled: deactivate and reactivate the plugin to schedule it again.', 'precision-analytics' ), true ];
		} elseif ( $now - $due > self::OVERDUE ) {
			$out[] = [
				sprintf(
					/* translators: %s: a length of time, such as "45 mins". */
					__( 'The five-minute job is %s overdue: WordPress\'s scheduled tasks aren\'t running (no visits, or WP-Cron turned off without a server cron). Trending, the live top-ups and pruning wait on it.', 'precision-analytics' ),
					human_time_diff( $due, $now )
				),
				true,
			];
		} else {
			$out[] = [ __( 'The five-minute job is running on time.', 'precision-analytics' ), false ];
		}
		if ( null !== $local['trending_age'] ) {
			$age   = $local['trending_age'];
			$out[] = PHP_INT_MAX === $age
				? [ __( 'The trending list hasn\'t been made yet.', 'precision-analytics' ), true ]
				: [
					sprintf(
						/* translators: %s: a length of time, such as "4 mins". */
						__( 'The trending list was made %s ago.', 'precision-analytics' ),
						human_time_diff( $now - $age, $now )
					),
					$age > Trending::STALE,
				];
		}
		return $out;
	}

	/**
	 * The counter's views against Google's for the same posts (pure;
	 * unit-tested): Google's TOP most viewed among $google, and the
	 * counter's count for each (0 where it has none).
	 *
	 * @param array<int,int> $google  post ID => Google's views.
	 * @param array<int,int> $counter post ID => the counter's views.
	 * @return array{posts:int,google:int,counter:int,ratio:?float}
	 */
	public static function compare( array $google, array $counter ): array {
		arsort( $google );
		$top = array_slice( $google, 0, self::TOP, true );
		$sum = 0;
		foreach ( array_keys( $top ) as $id ) {
			$sum += (int) ( $counter[ $id ] ?? 0 );
		}
		$total = (int) array_sum( $top );
		return [
			'posts'   => count( $top ),
			'google'  => $total,
			'counter' => $sum,
			'ratio'   => $total > 0 ? $sum / $total : null,
		];
	}

	/**
	 * compare()'s line (pure; unit-tested): [text, is a warning]. $expected
	 * is the share the ad-block report's "block Google's tag" alone would
	 * give (1 / (1 − that share)), when it has one.
	 *
	 * @param array{posts:int,google:int,counter:int,ratio:?float} $cmp
	 * @return array{0:string,1:bool}
	 */
	public static function compareLine( array $cmp, int $rate, ?float $expected = null ): array {
		if ( null === $cmp['ratio'] ) {
			return [ __( 'Google had no views yesterday for posts the counter counts: nothing to compare.', 'precision-analytics' ), false ];
		}
		$pct   = static fn( float $v ): string => number_format_i18n( $v * 100, 0 ) . '%';
		$beats = intdiv( $cmp['counter'], max( 1, $rate ) );
		$text  = sprintf(
			/* translators: 1: a number of posts, 2: a percentage, 3: a number of views, 4: a number of views. */
			__( 'Yesterday, for Google\'s %1$s most-viewed posts, the counter counted %2$s of Google\'s views (%3$s against %4$s). It also counts readers who block Google\'s tag, so it normally runs above 100%%.', 'precision-analytics' ),
			number_format_i18n( $cmp['posts'] ),
			$pct( $cmp['ratio'] ),
			number_format_i18n( $cmp['counter'] ),
			number_format_i18n( $cmp['google'] )
		);
		if ( null !== $expected ) {
			/* translators: %s: a percentage. */
			$text .= ' ' . sprintf( __( 'Readers blocking Google\'s tag alone (Reports → Ad blocking) would put it near %s.', 'precision-analytics' ), $pct( $expected ) );
		}
		if ( $beats < self::FEW ) {
			/* translators: %s: a number. */
			return [ $text . ' ' . sprintf( __( 'Rough: it rests on only %s counted requests.', 'precision-analytics' ), number_format_i18n( $beats ) ), false ];
		}
		if ( $cmp['ratio'] < self::WARN ) {
			return [
				$text . ' ' . sprintf(
					/* translators: %s: a percentage. */
					__( 'Under %s, the counter is likely losing views: a host or plugin limiting requests to /wp-json/ (a rate limit or a security plugin), or a page cache serving pages built without the counter. Check the endpoint above, and purge the page cache.', 'precision-analytics' ),
					$pct( self::WARN )
				),
				true,
			];
		}
		return [ $text, false ];
	}

	/**
	 * Google's top posts yesterday against the counter's count for them
	 * (one Google request a day at most: the "Yesterday" report's copy is
	 * shared with Reports → Top posts). [text, is a warning].
	 *
	 * @return array{0:string,1:bool}
	 */
	public static function google( Options $options ): array {
		$reports = new Reports( $options );
		if ( ! $reports->isConfigured() ) {
			return [ __( 'Connect reporting to compare the counter with Google\'s figures.', 'precision-analytics' ), false ];
		}
		$explorer = new Explorer( $options, $reports );
		if ( '' !== $explorer->samplingNote() ) {
			return [ __( 'GA4 sampling is on, so Google counts only some visitors: its figures can\'t be compared with the counter\'s.', 'precision-analytics' ), false ];
		}
		$result = $explorer->topPosts( 'yesterday' );
		if ( ! is_array( $result['data'] ?? null ) ) {
			return [ $result['error'] instanceof \WP_Error ? ReportsPage::publicMessage( $result['error'] ) : __( 'Google didn\'t answer: try again later.', 'precision-analytics' ), false ];
		}
		$google = [];
		foreach ( $explorer->withPosts( (array) ( $result['data']['rows'] ?? [] ), self::TOP, Counter::postTypes() ) as $row ) {
			if ( ( $row['post'] ?? null ) instanceof WP_Post ) {
				$google[ (int) $row['post']->ID ] = (int) ( $row['views'] ?? 0 );
			}
		}
		[ $from, $to ] = TopPosts::counterRange( 'yesterday', time(), '' !== (string) ( $result['tz'] ?? '' ) ? (string) $result['tz'] : Reports::hoursZone() );
		$bounds        = array_fill_keys( array_keys( $google ), [ Store::hourOf( $from ), Store::hourOf( (int) $to ) - 3600 ] );
		$counter       = array_map( static fn( array $span ): int => $span['views'], $bounds ? Store::spans( $bounds ) : [] );
		return self::compareLine( self::compare( $google, $counter ), Counter::rate( $options ), self::expected( $options ) );
	}

	/**
	 * What the ad-block report's last 7 days say the counter should run at
	 * against Google from readers blocking Google's tag alone: 1 / (1 − that
	 * share). Null without the measurement or with too few views.
	 */
	public static function expected( Options $options ): ?float {
		if ( ! $options->bool( 'counter.adblock' ) || ! class_exists( AdBlockStore::class ) || ! AdBlockStore::exists() ) {
			return null;
		}
		$days = AdBlockReport::days( 7 );
		$all  = AdBlockReport::summarize( (array) AdBlockStore::rows( $days[0], $days[6] ), $days )['all'];
		if ( $all['ga_checked'] < 100 || $all['ga_blocked'] >= $all['ga_checked'] ) {
			return null;
		}
		return 1 / ( 1 - $all['ga_blocked'] / $all['ga_checked'] );
	}
}
