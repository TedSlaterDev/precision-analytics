<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Support;

use OrchardGrove\PrecisionAnalytics\Counter\AdBlockReport;

defined( 'ABSPATH' ) || exit;

/**
 * A count day by day as one line (pure apart from translation and dates;
 * unit-tested through its callers): the `.pa-trend` chart of Reports → Ad
 * blocking with a single series. Its last stretch is dashed when it ends
 * today (still under way); a hover column a day carries that day's tooltip;
 * the same figures follow as a table. Used by Outgoing clicks and AI readers.
 */
final class LineChart {

	/** The drawing box; the page stretches it to the card. */
	private const PLOT_W = 1000;
	private const PLOT_H = 200;

	/**
	 * The y-axis for a count: [top, step], the step a whole 1, 2, 2.5 or 5
	 * times a power of ten, five steps or fewer to a top at or above $max.
	 *
	 * @return array{0:int,1:int}
	 */
	public static function scale( int $max ): array {
		if ( $max < 1 ) {
			return [ 1, 1 ];
		}
		$rough = $max / 5;
		$mag   = max( 1, 10 ** (int) floor( log10( $rough ) ) );
		$step  = 10 * $mag;
		foreach ( [ 1, 2, 2.5, 5 ] as $f ) {
			if ( 2.5 === $f && $mag < 10 ) {
				continue; // 2.5 is no step for a count.
			}
			if ( $f * $mag >= $rough ) {
				$step = $f * $mag;
				break;
			}
		}
		$step = (int) round( $step );
		return [ (int) ( ceil( $max / $step ) * $step ), $step ];
	}

	/** A day in the site's date format, saying so when it is today and still under way. */
	public static function dayName( string $day, string $today ): string {
		return AdBlockReport::dayLabel( $day ) . ( $day === $today ? ' ' . __( '(so far)', 'precision-analytics' ) : '' );
	}

	/**
	 * The chart. Nothing under two days, or when every day is 0.
	 *
	 * @param string                $title  What the line counts ("Clicks per day"); the chart's visible caption.
	 * @param array<string,int>     $values Y-m-d => count, every day, oldest first.
	 * @param array<string,string>  $tips   Y-m-d => the day's tooltip (plain text; lines split by "\n").
	 * @param string                $today  Y-m-d: that day, still under way, is dashed and says so.
	 * @param string                $note   Plain text added to the note under the chart ('' for none).
	 * @param string[]              $head   The table's column headings, the day's first.
	 * @param array<string,string[]> $rows  Y-m-d => the cells after the day (plain text).
	 */
	public static function render( string $title, array $values, array $tips, string $today, string $note, array $head, array $rows ): string {
		$count = count( $values );
		$max   = $count > 0 ? (int) max( $values ) : 0;
		if ( $count < 2 || $max < 1 ) {
			return '';
		}
		[ $top, $step ] = self::scale( $max );
		$x              = static fn( int $i ): float => $i * self::PLOT_W / ( $count - 1 );
		$y              = static fn( int $v ): float => self::PLOT_H * ( 1 - $v / $top );
		$num            = static fn( float $v ): string => (string) round( $v, 1 );
		$keys           = array_map( 'strval', array_keys( $values ) );
		$sofar          = $keys[ $count - 1 ] === $today;
		$points         = [];
		foreach ( $keys as $i => $day ) {
			$points[] = $num( $x( $i ) ) . ' ' . $num( $y( (int) $values[ $day ] ) );
		}

		// The plot: gridlines, the line (today's stretch dashed), a dot at its end, then a hover column a day.
		$svg = '<svg class="pa-trend__svg" viewBox="0 0 ' . self::PLOT_W . ' ' . self::PLOT_H . '" preserveAspectRatio="none">';
		for ( $v = 0; $v <= $top; $v += $step ) {
			$svg .= '<path class="pa-trend__grid' . ( 0 === $v ? ' pa-trend__base' : '' ) . '" d="M0 ' . $num( $y( $v ) ) . 'H' . self::PLOT_W . '" vector-effect="non-scaling-stroke"/>';
		}
		$svg .= '<path class="pa-trend__line pa-trend__s1" d="M' . implode( 'L', $sofar ? array_slice( $points, 0, -1 ) : $points ) . '" vector-effect="non-scaling-stroke"/>';
		if ( $sofar ) {
			$svg .= '<path class="pa-trend__line pa-trend__sofar pa-trend__s1" d="M' . $points[ $count - 2 ] . 'L' . $points[ $count - 1 ] . '" vector-effect="non-scaling-stroke"/>';
		}
		$end  = 'M' . $points[ $count - 1 ] . 'h0';
		$svg .= '<path class="pa-trend__ring" d="' . $end . '" vector-effect="non-scaling-stroke"/><path class="pa-trend__dot pa-trend__s1" d="' . $end . '" vector-effect="non-scaling-stroke"/>';
		$dx   = self::PLOT_W / ( $count - 1 );
		foreach ( $keys as $i => $day ) {
			$from = max( 0.0, $x( $i ) - $dx / 2 );
			$to   = min( (float) self::PLOT_W, $x( $i ) + $dx / 2 );
			$svg .= '<g class="pa-trend__day"><rect x="' . $num( $from ) . '" y="0" width="' . $num( $to - $from ) . '" height="' . self::PLOT_H . '"/>'
				. '<path class="pa-trend__cross" d="M' . $num( $x( $i ) ) . ' 0V' . self::PLOT_H . '" vector-effect="non-scaling-stroke"/>'
				. '<title>' . esc_html( (string) ( $tips[ $day ] ?? self::dayName( $day, $today ) ) ) . '</title></g>';
		}
		$svg .= '</svg>';

		$ticks = '';
		for ( $v = $top; $v >= 0; $v -= $step ) {
			$ticks .= '<span style="top:' . $num( $y( $v ) - 8 ) . 'px">' . esc_html( number_format_i18n( $v ) ) . '</span>';
		}

		// The dates under the plot: the first, the last and (from five days) the middle one.
		$dates = '<span class="pa-trend__x0">' . esc_html( AdBlockReport::shortDay( $keys[0] ) ) . '</span>';
		if ( $count >= 5 ) {
			$mid    = intdiv( $count - 1, 2 );
			$dates .= '<span class="pa-trend__xm" style="left:' . $num( $mid / ( $count - 1 ) * 100 ) . '%">' . esc_html( AdBlockReport::shortDay( $keys[ $mid ] ) ) . '</span>';
		}
		$dates .= '<span class="pa-trend__x1">' . esc_html( AdBlockReport::shortDay( $keys[ $count - 1 ] ) ) . '</span>';

		$html = '<figure class="pa-trend pa-trend--one"><figcaption class="pa-trend__title">' . esc_html( $title )
			. '<span class="screen-reader-text"> ' . esc_html(
				sprintf(
					/* translators: 1: first day, 2: last day. */
					__( '(%1$s – %2$s). Every day\'s figures are in the table below the chart.', 'precision-analytics' ),
					AdBlockReport::dayLabel( $keys[0] ),
					AdBlockReport::dayLabel( $keys[ $count - 1 ] )
				)
			) . '</span></figcaption>'
			. '<div class="pa-trend__chart" aria-hidden="true">'
			. '<div class="pa-trend__y">' . $ticks . '</div>'
			. '<div class="pa-trend__plot">' . $svg . '</div>'
			. '<div class="pa-trend__x">' . $dates . '</div>'
			. '</div>';

		$text = __( 'Hover a day for its figures.', 'precision-analytics' );
		if ( $sofar ) {
			$text .= ' ' . __( 'The dashed end is today, still under way.', 'precision-analytics' );
		}
		if ( '' !== $note ) {
			$text .= ' ' . $note;
		}
		$html .= '<p class="description">' . esc_html( $text ) . '</p>';

		// The same figures as a table: the chart's text twin.
		$cols = '';
		foreach ( array_values( $head ) as $i => $label ) {
			$cols .= '<th scope="col"' . ( $i > 0 ? ' class="num"' : '' ) . '>' . esc_html( $label ) . '</th>';
		}
		$body = '';
		foreach ( $keys as $day ) {
			$body .= '<tr><th scope="row">' . esc_html( self::dayName( $day, $today ) ) . '</th>';
			foreach ( $rows[ $day ] ?? [] as $cell ) {
				$body .= '<td class="num">' . esc_html( (string) $cell ) . '</td>';
			}
			$body .= '</tr>';
		}
		return $html . '<details class="pa-trend__table"><summary>' . esc_html__( 'Every day\'s figures', 'precision-analytics' ) . '</summary>'
			. '<div class="pa-table-wrap"><table class="pa-table"><thead><tr>' . $cols . '</tr></thead>'
			. '<tbody>' . $body . '</tbody></table></div></details></figure>';
	}
}
