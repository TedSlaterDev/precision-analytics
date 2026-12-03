<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Counter;

use OrchardGrove\PrecisionAnalytics\Reporting\Explorer;
use OrchardGrove\PrecisionAnalytics\Reporting\Reports;
use OrchardGrove\PrecisionAnalytics\Reporting\ReportsPage;
use OrchardGrove\PrecisionAnalytics\Settings\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Reports → Ad blocking → "GA4 against the site's own count": over the
 * report's days (those the counter still keeps, and not Google's last two,
 * which can still be filling in), Google's most viewed posts and the
 * counter's count of the same posts — in all, by rank and by day — against
 * what readers blocking Google's tag alone would explain. Loaded after the
 * page (admin-ajax), so the report never waits on Google.
 */
final class Gap {

	/** Google's most viewed posts compared, and the ranks they are split at. */
	public const POSTS = 200;
	public const BANDS = [ 20, 100, 200 ];

	/** Google's last days, which can still be filling in, aren't compared. */
	public const SETTLING = 2;

	/** The admin-ajax action (and nonce). */
	public const ACTION = 'precision_analytics_gap';

	/** A comparison is kept this long (seconds): Google's part is kept a day anyway. */
	private const KEEP = 3600;

	public function __construct( private Options $options ) {}

	/**
	 * The days compared (pure; unit-tested): $from to $to, ending SETTLING
	 * days before $today at the latest and starting no earlier than the
	 * counter's oldest whole day kept; null when that leaves none.
	 *
	 * @return array{0:string,1:string}|null [from, to], Y-m-d.
	 */
	public static function window( string $from, string $to, string $today ): ?array {
		$day  = static fn( int $back ): string => gmdate( 'Y-m-d', (int) strtotime( $today . ' -' . $back . ' days UTC' ) );
		$to   = min( $to, $day( self::SETTLING ) );
		$from = max( $from, $day( Store::KEEP_DAYS - 2 ) );
		return $from <= $to ? [ $from, $to ] : null;
	}

	/**
	 * Each day's start and the next day's (pure; unit-tested): Y-m-d =>
	 * [start, end) as timestamps, in $tz (a day can be 23 or 25 hours).
	 *
	 * @param string[] $days
	 * @return array<string,array{0:int,1:int}>
	 */
	public static function dayBounds( array $days, string $tz ): array {
		$zone = Explorer::zone( $tz );
		$out  = [];
		foreach ( $days as $day ) {
			$start        = new \DateTimeImmutable( $day . ' 00:00', $zone );
			$out[ $day ] = [ $start->getTimestamp(), $start->modify( '+1 day' )->getTimestamp() ];
		}
		return $out;
	}

	/**
	 * Hourly views added up by day (pure; unit-tested): each hour goes to
	 * the day it starts in; hours outside every day are dropped.
	 *
	 * @param array<int,int>                   $hourly hour start => views.
	 * @param array<string,array{0:int,1:int}> $bounds dayBounds().
	 * @return array<string,int>
	 */
	public static function byDay( array $hourly, array $bounds ): array {
		$out = array_fill_keys( array_keys( $bounds ), 0 );
		foreach ( $hourly as $hour => $views ) {
			foreach ( $bounds as $day => [ $start, $end ] ) {
				if ( $hour >= $start && $hour < $end ) {
					$out[ $day ] += $views;
					break;
				}
			}
		}
		return $out;
	}

	/**
	 * The comparison (pure; unit-tested): in all, by Google's rank (BANDS),
	 * and by day — each with Google's views, the counter's and the
	 * counter's as a share of Google's (null where Google has none).
	 *
	 * @param array<int,int>    $google  post ID => Google's views, busiest first.
	 * @param array<int,int>    $counter post ID => the counter's views (0 where missing).
	 * @param array<string,int> $gdays   Y-m-d => Google's views of those posts.
	 * @param array<string,int> $cdays   Y-m-d => the counter's.
	 * @param string[]          $days    The days compared, oldest first.
	 * @return array{posts:int,google:int,counter:int,ratio:?float,bands:array<int,array{from:int,to:int,google:int,counter:int,ratio:?float}>,days:array<string,array{google:int,counter:int,ratio:?float}>}
	 */
	public static function tally( array $google, array $counter, array $gdays, array $cdays, array $days ): array {
		$ratio = static fn( int $c, int $g ): ?float => $g > 0 ? $c / $g : null;
		$out   = [ 'posts' => count( $google ), 'google' => 0, 'counter' => 0, 'ratio' => null, 'bands' => [], 'days' => [] ];
		$rank  = 0;
		foreach ( $google as $id => $views ) {
			++$rank;
			$band = 0;
			while ( $band < count( self::BANDS ) - 1 && $rank > self::BANDS[ $band ] ) {
				++$band;
			}
			$from                  = 0 === $band ? 1 : self::BANDS[ $band - 1 ] + 1;
			$out['bands'][ $band ] = $out['bands'][ $band ] ?? [ 'from' => $from, 'to' => $from, 'google' => 0, 'counter' => 0, 'ratio' => null ];
			$out['bands'][ $band ]['to']       = $rank;
			$out['bands'][ $band ]['google']  += (int) $views;
			$out['bands'][ $band ]['counter'] += (int) ( $counter[ $id ] ?? 0 );
			$out['google']                    += (int) $views;
			$out['counter']                   += (int) ( $counter[ $id ] ?? 0 );
		}
		foreach ( $out['bands'] as &$band ) {
			$band['ratio'] = $ratio( $band['counter'], $band['google'] );
		}
		unset( $band );
		$out['bands'] = array_values( $out['bands'] );
		$out['ratio'] = $ratio( $out['counter'], $out['google'] );
		foreach ( $days as $day ) {
			$g                   = (int) ( $gdays[ $day ] ?? 0 );
			$c                   = (int) ( $cdays[ $day ] ?? 0 );
			$out['days'][ $day ] = [ 'google' => $g, 'counter' => $c, 'ratio' => $ratio( $c, $g ) ];
		}
		return $out;
	}

	/**
	 * The comparison as HTML (pure apart from translation; unit-tested).
	 *
	 * @param array<string,mixed> $t        tally().
	 * @param ?float              $expected The counter's share of Google's that readers blocking Google's tag alone would give.
	 * @param string[]            $notes    What Google did to its figures.
	 * @param int                 $rate     The counter's sampling (1 in $rate).
	 */
	public static function render( array $t, string $from, string $to, ?float $expected, array $notes, int $rate ): string {
		$pct = static fn( ?float $v ): string => null === $v ? '—' : number_format_i18n( $v * 100, 0 ) . '%';
		$num = static fn( int $v ): string => number_format_i18n( $v );
		if ( null === $t['ratio'] ) {
			return '<p class="description">' . esc_html__( 'Google had no views of posts the counter counts on these days: nothing to compare.', 'precision-analytics' ) . '</p>';
		}
		$lead = sprintf(
			/* translators: 1: first day, 2: last day, 3: a number of posts, 4: a percentage, 5: a number of views, 6: a number of views. */
			__( '%1$s – %2$s, for Google\'s %3$s most-viewed posts: the counter counted %4$s of Google\'s views (%5$s against %6$s).', 'precision-analytics' ),
			AdBlockReport::dayLabel( $from ),
			AdBlockReport::dayLabel( $to ),
			$num( $t['posts'] ),
			$pct( $t['ratio'] ),
			$num( $t['counter'] ),
			$num( $t['google'] )
		);
		if ( $t['ratio'] > 1 ) {
			/* translators: %s: a number (of every 100 views). */
			$lead .= ' ' . sprintf( __( 'GA4 saw about %s of every 100 views of these posts that the counter counted.', 'precision-analytics' ), $num( (int) round( 100 / $t['ratio'] ) ) );
		}
		$out = '<p class="pa-gap__lead">' . esc_html( $lead ) . '</p>';

		$more = [];
		if ( null !== $expected ) {
			/* translators: %s: a percentage. */
			$more[] = sprintf( __( 'Readers blocking Google\'s tag alone (above, the same days) would put it near %s.', 'precision-analytics' ), $pct( $expected ) );
			if ( $t['ratio'] > $expected + 0.05 ) {
				$more[] = __( 'The rest is views GA4 misses for other reasons — a blocker that lets Google\'s tag load but stops what it sends, or a reader who leaves before it sends — or views the counter counts and GA4 leaves out, such as bots that run JavaScript.', 'precision-analytics' );
			}
		}
		if ( $t['ratio'] < Health::WARN ) {
			/* translators: %s: a percentage. */
			$more[] = sprintf( __( 'Under %s, the counter is likely losing views (Settings → Reporting → Counter health says where to look), so this can\'t say what GA4 misses.', 'precision-analytics' ), $pct( Health::WARN ) );
		}
		if ( intdiv( $t['counter'], max( 1, $rate ) ) < Health::FEW ) {
			$more[] = __( 'Rough: the counter\'s figure rests on few counted requests.', 'precision-analytics' );
		}
		if ( $more ) {
			$out .= '<p>' . esc_html( implode( ' ', $more ) ) . '</p>';
		}

		// The share leads, so a phone shows it without scrolling the table.
		$head = '<thead><tr><th scope="col">%s</th><th scope="col" class="num">' . esc_html__( 'Counter ÷ Google', 'precision-analytics' ) . '</th><th scope="col" class="num">' . esc_html__( 'Google', 'precision-analytics' ) . '</th><th scope="col" class="num">' . esc_html__( 'Counter', 'precision-analytics' ) . '</th></tr></thead>';
		$row  = static fn( string $label, array $r ): string => '<tr><th scope="row">' . esc_html( $label ) . '</th><td class="num"><strong>' . esc_html( $pct( $r['ratio'] ) ) . '</strong></td><td class="num">' . esc_html( $num( $r['google'] ) ) . '</td><td class="num">' . esc_html( $num( $r['counter'] ) ) . '</td></tr>';

		$bands = '';
		foreach ( $t['bands'] as $band ) {
			/* translators: 1: a rank, 2: a rank (posts 1–20 by Google's views). */
			$bands .= $row( sprintf( __( 'Posts %1$s–%2$s', 'precision-analytics' ), $num( $band['from'] ), $num( $band['to'] ) ), $band );
		}
		$out .= '<div class="pa-table-wrap"><table class="pa-table pa-gap__bands">' . sprintf( $head, esc_html__( 'By Google\'s rank', 'precision-analytics' ) ) . '<tbody>' . $bands . '</tbody></table></div>';

		$days   = '';
		$shares = [];
		foreach ( $t['days'] as $day => $d ) {
			$days .= $row( AdBlockReport::dayLabel( (string) $day ), $d );
			if ( null !== $d['ratio'] ) {
				$shares[] = $d['ratio'];
			}
		}
		$summary = $shares
			/* translators: 1: a percentage, 2: a percentage. */
			? sprintf( __( 'By day: from %1$s to %2$s', 'precision-analytics' ), $pct( min( $shares ) ), $pct( max( $shares ) ) )
			: __( 'By day', 'precision-analytics' );
		$out    .= '<details class="pa-gap__days"><summary>' . esc_html( $summary ) . '</summary><div class="pa-table-wrap"><table class="pa-table">' . sprintf( $head, esc_html__( 'Day', 'precision-analytics' ) ) . '<tbody>' . $days . '</tbody></table></div></details>';

		$notes[] = sprintf(
			/* translators: 1: a number of days, 2: a number of days, 3: a number (1 in N). */
			__( 'Both are views of the same posts, matched post by post; the counter\'s are estimates from its sample (1 in %3$s). Google\'s last %1$s days aren\'t compared, as its figures can still be filling in, and the counter keeps %2$s days.', 'precision-analytics' ),
			$num( self::SETTLING ),
			$num( Store::KEEP_DAYS ),
			$num( $rate )
		);
		foreach ( $notes as $note ) {
			$out .= '<p class="description">' . esc_html( (string) $note ) . '</p>';
		}
		return $out;
	}

	/**
	 * The section on Reports → Ad blocking for the report's range: a
	 * placeholder the comparison is loaded into, or why there is none.
	 *
	 * @param array{from:string,to:string} $range
	 */
	public function section( array $range ): string {
		if ( ! $this->options->bool( 'counter.enabled' ) || ! Store::exists() ) {
			return '';
		}
		$head = '<h3>' . esc_html__( 'GA4 against the site\'s own count', 'precision-analytics' ) . '</h3>';
		if ( ! ( new Reports( $this->options ) )->isConfigured() ) {
			return $head . '<p class="description">' . esc_html__( 'Connect reporting (Settings → Reporting) to compare Google\'s figures with the counter\'s.', 'precision-analytics' ) . '</p>';
		}
		$window = self::window( $range['from'], $range['to'], self::today() );
		if ( null === $window ) {
			return $head . '<p class="description">' . esc_html(
				sprintf(
					/* translators: 1: a number of days, 2: a number of days. */
					__( 'Pick days within the last %1$s, ending %2$s days ago at the latest, to compare Google\'s figures with the counter\'s.', 'precision-analytics' ),
					number_format_i18n( Store::KEEP_DAYS - 2 ),
					number_format_i18n( self::SETTLING )
				)
			) . '</p>';
		}
		$config = [
			'url'    => admin_url( 'admin-ajax.php' ),
			'action' => self::ACTION,
			'nonce'  => wp_create_nonce( self::ACTION ),
			'from'   => $window[0],
			'to'     => $window[1],
			'failed' => __( 'Couldn\'t reach this site to ask Google. Reload the page to try again.', 'precision-analytics' ),
		];
		return $head . '<div id="pa-gap" class="pa-gap" role="status"><p class="description">' . esc_html__( 'Comparing Google\'s figures with the counter\'s…', 'precision-analytics' ) . '</p></div>'
			. wp_get_inline_script_tag(
				'(function(){var c=' . wp_json_encode( $config ) . ',box=document.getElementById("pa-gap");if(!box||!window.fetch){return;}'
				. 'function fail(){box.innerHTML="";var p=document.createElement("p");p.className="pa-warn";p.textContent=c.failed;box.appendChild(p);}'
				. 'fetch(c.url,{method:"POST",credentials:"same-origin",body:new URLSearchParams({action:c.action,nonce:c.nonce,from:c.from,to:c.to})}).then(function(r){return r.json();})'
				. '.then(function(j){if(j&&j.success&&j.data&&typeof j.data.html==="string"){box.innerHTML=j.data.html;}else{fail();}}).catch(fail);})();',
				[ 'id' => 'precision-analytics-gap' ]
			);
	}

	/** The comparison (admin-ajax): {html}. */
	public function handle(): void {
		if ( ! current_user_can( ReportsPage::capability() ) ) {
			wp_send_json_error( [], 403 );
		}
		check_ajax_referer( self::ACTION, 'nonce' );
		$range = AdBlockReport::range(
			[
				'range' => 'custom',
				'from'  => isset( $_POST['from'] ) && is_string( $_POST['from'] ) ? sanitize_text_field( wp_unslash( $_POST['from'] ) ) : '',
				'to'    => isset( $_POST['to'] ) && is_string( $_POST['to'] ) ? sanitize_text_field( wp_unslash( $_POST['to'] ) ) : '',
			],
			self::today()
		);
		wp_send_json_success( [ 'html' => $this->html( $range['from'], $range['to'] ) ] );
	}

	/** The comparison for these days (clipped to window()), or why there is none, as HTML. */
	public function html( string $from, string $to ): string {
		$window = self::window( $from, $to, self::today() );
		if ( null === $window ) {
			return '';
		}
		[ $from, $to ] = $window;
		$key           = 'precision_analytics_gap_' . md5( ( defined( 'PRECISION_ANALYTICS_VERSION' ) ? PRECISION_ANALYTICS_VERSION : '' ) . '|' . $from . '|' . $to );
		$kept          = get_transient( $key );
		if ( is_string( $kept ) && '' !== $kept ) {
			return $kept;
		}

		$reports  = new Reports( $this->options );
		$explorer = new Explorer( $this->options, $reports );
		if ( '' !== $explorer->samplingNote() ) {
			return '<p class="description">' . esc_html__( 'GA4 sampling is on, so Google counts only some visitors: its figures can\'t be compared with the counter\'s.', 'precision-analytics' ) . '</p>';
		}
		$top = $explorer->rangePosts( $from, $to, self::POSTS, Counter::postTypes() );
		if ( ! $top['views'] ) {
			return '<p class="pa-warn">' . esc_html( $top['error'] instanceof \WP_Error ? ReportsPage::publicMessage( $top['error'] ) : __( 'Google had no views of posts the counter counts on these days: nothing to compare.', 'precision-analytics' ) ) . '</p>';
		}
		$by_day = $explorer->pathsByDay( array_merge( ...array_values( $top['paths'] ) ), $from, $to );

		$days   = AdBlockReport::between( $from, $to );
		$bounds = self::dayBounds( $days, '' !== $top['tz'] ? $top['tz'] : Reports::hoursZone() );
		$first  = Store::hourOf( $bounds[ $from ][0] );
		$last   = Store::hourOf( $bounds[ $to ][1] ) - 3600;
		$ids    = array_keys( $top['views'] );
		$spans  = Store::spans( array_fill_keys( $ids, [ $first, $last ] ) );
		$hourly = Store::hoursOf( $ids, $first, $last );
		if ( null === $hourly ) {
			return '<p class="pa-warn">' . esc_html__( 'The counter\'s figures couldn\'t be read. Reload the page to try again.', 'precision-analytics' ) . '</p>';
		}
		$tally = self::tally(
			$top['views'],
			array_map( static fn( array $s ): int => $s['views'], $spans ),
			is_array( $by_day['data'] ) ? $by_day['data'] : [],
			self::byDay( $hourly, $bounds ),
			$days
		);
		$html = self::render( $tally, $from, $to, self::expected( $this->options, $from, $to ), array_values( array_unique( array_merge( $top['notes'], $by_day['notes'] ) ) ), Counter::rate( $this->options ) );
		if ( ! $top['error'] && ! $by_day['error'] ) {
			set_transient( $key, $html, self::KEEP );
		}
		return $html;
	}

	/**
	 * What readers blocking Google's tag alone would put the counter at
	 * against Google over these days: 1 / (1 − that share). Null without the
	 * measurement or with too few views.
	 */
	private static function expected( Options $options, string $from, string $to ): ?float {
		if ( ! $options->bool( 'counter.adblock' ) || ! AdBlockStore::exists() ) {
			return null;
		}
		$days = AdBlockReport::between( $from, $to );
		$all  = AdBlockReport::summarize( (array) AdBlockStore::rows( $from, $to ), $days )['all'];
		return $all['ga_checked'] >= 100 && $all['ga_blocked'] < $all['ga_checked'] ? 1 / ( 1 - $all['ga_blocked'] / $all['ga_checked'] ) : null;
	}

	/** Today on the GA4 property's calendar, Y-m-d. */
	private static function today(): string {
		return ( new \DateTimeImmutable( '@' . time() ) )->setTimezone( Explorer::zone( Reports::hoursZone() ) )->format( 'Y-m-d' );
	}
}
