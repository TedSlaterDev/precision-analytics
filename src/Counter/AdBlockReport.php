<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Counter;

use OrchardGrove\PrecisionAnalytics\Reporting\ReportsPage;
use OrchardGrove\PrecisionAnalytics\Settings\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Reports → Ad blocking: the share of sampled views whose reader blocks ads
 * (and Google's tag), from AdBlockStore — overall, by device, by signal, for
 * readers with the comparison cookie, and day by day. This site's own data:
 * it needs neither Google nor reporting connected.
 */
final class AdBlockReport {

	/** Range (days) => label. */
	private const RANGES = [ '7', '30', '90' ];

	public function __construct( private Options $options ) {}

	/** A fresh tally. */
	private static function zero(): array {
		return [ 'n' => 0, 'blocking' => 0, 'decoy' => 0, 'request' => 0, 'both' => 0, 'decoy_only' => 0, 'request_only' => 0, 'brave' => 0, 'ga_checked' => 0, 'ga_blocked' => 0 ];
	}

	/**
	 * Sum rows into tallies (pure; unit-tested): all views, each device,
	 * with and without the cookie, Brave and other browsers, and each day of
	 * $days (every one present, empty or not). "Blocking" is the bait hidden
	 * or either ad request refused — Brave alone isn't (its Shields can be
	 * down for a site); "both", "decoy_only" and "request_only" split it by
	 * which check caught the reader.
	 *
	 * @param array<int,array{day:string,device:int,flags:int,samples:int}> $rows
	 * @param string[]                                                       $days Y-m-d, oldest first.
	 * @return array{all:array<string,int>,devices:array<int,array<string,int>>,cookie:array{with:array<string,int>,without:array<string,int>},browsers:array{brave:array<string,int>,other:array<string,int>},days:array<string,array<string,int>>}
	 */
	public static function summarize( array $rows, array $days ): array {
		$out = [
			'all'     => self::zero(),
			'devices' => [ AdBlock::DESKTOP => self::zero(), AdBlock::PHONE => self::zero(), AdBlock::TABLET => self::zero() ],
			'cookie'   => [ 'with' => self::zero(), 'without' => self::zero() ],
			'browsers' => [ 'brave' => self::zero(), 'other' => self::zero() ],
			'days'     => array_fill_keys( $days, self::zero() ),
		];
		foreach ( $rows as $row ) {
			$flags = (int) $row['flags'];
			$n     = (int) $row['samples'];
			if ( $n <= 0 || ! AdBlock::isValid( $flags ) ) {
				continue;
			}
			$decoy   = (bool) ( $flags & AdBlock::DECOY );
			$request = (bool) ( $flags & ( AdBlock::REQUEST | AdBlock::REQUEST2 ) );
			$add     = [
				'n'            => $n,
				'blocking'     => $decoy || $request ? $n : 0,
				'decoy'        => $decoy ? $n : 0,
				'request'      => $request ? $n : 0,
				'both'         => $decoy && $request ? $n : 0,
				'decoy_only'   => $decoy && ! $request ? $n : 0,
				'request_only' => $request && ! $decoy ? $n : 0,
				'brave'        => $flags & AdBlock::BRAVE ? $n : 0,
				'ga_checked'   => $flags & AdBlock::GA_CHECKED ? $n : 0,
				'ga_blocked'   => $flags & AdBlock::GA_BLOCKED ? $n : 0,
			];
			$device = (int) $row['device'];
			$keys   = [ [ 'all' ], [ 'cookie', $flags & AdBlock::COOKIE ? 'with' : 'without' ], [ 'browsers', $flags & AdBlock::BRAVE ? 'brave' : 'other' ] ];
			if ( isset( $out['devices'][ $device ] ) ) {
				$keys[] = [ 'devices', $device ];
			}
			if ( isset( $out['days'][ $row['day'] ] ) ) {
				$keys[] = [ 'days', $row['day'] ];
			}
			foreach ( $keys as $key ) {
				$tally = &$out;
				foreach ( $key as $part ) {
					$tally = &$tally[ $part ];
				}
				foreach ( $add as $k => $v ) {
					$tally[ $k ] += $v;
				}
				unset( $tally );
			}
		}
		return $out;
	}

	/** $part of $whole as a percentage, or null with nothing to divide. */
	public static function share( int $part, int $whole ): ?float {
		return $whole > 0 ? $part / $whole * 100 : null;
	}

	/** Under this many sampled views, the report says its figures are too rough to go on. */
	public const FEW = 30;

	/**
	 * The likely range (95%) of a share from $n samples, as percentages
	 * [low, high], or null with none. A Wilson score interval: unlike
	 * ± 1.96·√(p(1−p)/n) it stays honest with few samples and at 0% or 100%
	 * (none of 4 is 0–49%, not "± 0"), and it never runs below 0 or above 100.
	 *
	 * @return array{0:float,1:float}|null
	 */
	public static function interval( int $part, int $n ): ?array {
		if ( $n <= 0 ) {
			return null;
		}
		$z2   = 1.96 * 1.96;
		$p    = max( 0, min( $n, $part ) ) / $n;
		$den  = 1 + $z2 / $n;
		$mid  = ( $p + $z2 / ( 2 * $n ) ) / $den;
		$half = 1.96 * sqrt( $p * ( 1 - $p ) / $n + $z2 / ( 4 * $n * $n ) ) / $den;
		return [ max( 0.0, $mid - $half ) * 100, min( 1.0, $mid + $half ) * 100 ];
	}

	/** A likely range as "5.5–17.4%" (empty with none). */
	public static function rangeLabel( ?array $range ): string {
		if ( null === $range ) {
			return '';
		}
		/* translators: 1: the low end of a range of percentages, 2: the high end. */
		return sprintf( __( '%1$s–%2$s%%', 'precision-analytics' ), number_format_i18n( $range[0], 1 ), number_format_i18n( $range[1], 1 ) );
	}

	/**
	 * A day (Y-m-d, the site's calendar) in the site's date format, without
	 * any time some sites put in that format: these figures are per day.
	 */
	public static function dayLabel( string $day ): string {
		// Drop the time characters, then the separators and escaped words ("\a\t") they leave at the end.
		$format = (string) get_option( 'date_format', 'F j, Y' );
		$format = (string) preg_replace( '/(?<!\\\\)[aABgGhHisuveIOPpTZcrU]/', '', $format );
		$format = trim( (string) preg_replace( '/(?:[\s:,@-]|\\\\.)+$/', '', (string) preg_replace( '/\s{2,}/', ' ', $format ) ) );
		if ( '' === $format || ! preg_match( '/(?<!\\\\)[dDjlNSwzWFmMntLoXxyY]/', $format ) ) {
			$format = 'F j, Y';
		}
		try {
			$noon = new \DateTimeImmutable( $day . ' 12:00', wp_timezone() );
		} catch ( \Exception $e ) {
			return $day;
		}
		return wp_date( $format, $noon->getTimestamp() );
	}

	/** @return string[] The days of a range ending today (site time zone), oldest first. */
	public static function days( int $count, ?\DateTimeImmutable $today = null ): array {
		$today = $today ?? new \DateTimeImmutable( 'today', wp_timezone() );
		$days  = [];
		for ( $i = $count - 1; $i >= 0; $i-- ) {
			$days[] = $today->modify( "-{$i} days" )->format( 'Y-m-d' );
		}
		return $days;
	}

	public function render(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter.
		$range  = isset( $_GET['range'] ) ? sanitize_key( wp_unslash( $_GET['range'] ) ) : '30';
		$range  = in_array( $range, self::RANGES, true ) ? $range : '30';
		$labels = [
			'7'  => __( 'Last 7 days', 'precision-analytics' ),
			'30' => __( 'Last 30 days', 'precision-analytics' ),
			'90' => __( 'Last 90 days', 'precision-analytics' ),
		];

		echo '<div class="pa-card pa-adblock">';
		echo '<nav class="pa-range" aria-label="' . esc_attr__( 'Date range', 'precision-analytics' ) . '">';
		foreach ( $labels as $value => $label ) {
			$on = (string) $value === $range;
			echo '<a href="' . esc_url( ReportsPage::url( 'adblock', [ 'range' => (string) $value ] ) ) . '" class="' . ( $on ? 'is-active' : '' ) . '"' . ( $on ? ' aria-current="true"' : '' ) . '>' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';

		$on = $this->options->bool( 'counter.enabled' ) && $this->options->bool( 'counter.adblock' );
		if ( ! $on ) {
			$this->offNotice();
		}

		$days = self::days( (int) $range );
		$rows = AdBlockStore::exists() ? AdBlockStore::rows( $days[0], $days[ count( $days ) - 1 ] ) : null;
		$sum  = self::summarize( (array) $rows, $days );
		$all  = $sum['all'];
		if ( 0 === $all['n'] ) {
			echo '<p>' . esc_html( $on ? __( 'No sampled views checked in this range yet. Purge the page cache if you just turned this on: cached pages run the checks only once they are rebuilt.', 'precision-analytics' ) : __( 'Nothing measured in this range.', 'precision-analytics' ) ) . '</p>';
			echo '</div>';
			return;
		}

		$rate = Counter::rate( $this->options );
		echo '<p class="pa-hours">' . esc_html(
			sprintf(
				/* translators: 1: first day, 2: last day, 3: a number of views, 4: a number (1 in N). */
				_n(
					'%1$s – %2$s: %3$s sampled view checked (the site view counter samples 1 in %4$s views).',
					'%1$s – %2$s: %3$s sampled views checked (the site view counter samples 1 in %4$s views).',
					$all['n'],
					'precision-analytics'
				),
				self::dayLabel( $days[0] ),
				self::dayLabel( $days[ count( $days ) - 1 ] ),
				number_format_i18n( $all['n'] ),
				number_format_i18n( $rate )
			)
		) . '</p>';

		$this->headline( $all );
		if ( $all['n'] >= 50 && $all['request'] >= 0.9 * $all['n'] ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Nearly every view shows an ad request refused. That is more likely this site than its readers: a Content-Security-Policy that doesn\'t allow the requests (add pagead2.googlesyndication.com and tpc.googlesyndication.com to connect-src), or most readers on a network that blocks ads for everyone (an office or a school). A developer can also point the checks elsewhere with the precision_analytics/adblock_probe_url and precision_analytics/adblock_probe2_url filters.', 'precision-analytics' ) . '</p></div>';
		}
		echo '<h3>' . esc_html__( 'By device', 'precision-analytics' ) . '</h3>';
		$this->table(
			[
				__( 'All', 'precision-analytics' )     => $all,
				__( 'Desktop', 'precision-analytics' ) => $sum['devices'][ AdBlock::DESKTOP ],
				__( 'Phone', 'precision-analytics' )   => $sum['devices'][ AdBlock::PHONE ],
				__( 'Tablet', 'precision-analytics' )  => $sum['devices'][ AdBlock::TABLET ],
			]
		);

		echo '<h3>' . esc_html__( 'Brave and other browsers', 'precision-analytics' ) . '</h3>';
		$this->table(
			[
				__( 'Brave', 'precision-analytics' )          => $sum['browsers']['brave'],
				__( 'Other browsers', 'precision-analytics' ) => $sum['browsers']['other'],
			],
			false
		);
		echo '<p class="description">' . esc_html__( 'Brave blocks ads by default, but its standard Shields let the first ad request through and leave the bait alone: the second ad request is the one they refuse. A Brave reader who counts as not blocking most likely has Shields down for this site, or was checked before the second request was added (version 0.10.4).', 'precision-analytics' ) . '</p>';

		echo '<h3>' . esc_html__( 'Which check caught them', 'precision-analytics' ) . '</h3>';
		echo '<p class="description">' . esc_html__( 'Most ad-blocking extensions both hide the bait and refuse the ad request. A refused request alone usually means something that filters only requests: a DNS-level blocker, a private window or a strict tracking-protection setting. A hidden bait alone means something that hid page elements but let that request through.', 'precision-analytics' ) . '</p>';
		$this->mix(
			[
				__( 'All', 'precision-analytics' )            => $all,
				__( 'Desktop', 'precision-analytics' )        => $sum['devices'][ AdBlock::DESKTOP ],
				__( 'Phone', 'precision-analytics' )          => $sum['devices'][ AdBlock::PHONE ],
				__( 'Tablet', 'precision-analytics' )         => $sum['devices'][ AdBlock::TABLET ],
				__( 'Brave', 'precision-analytics' )          => $sum['browsers']['brave'],
				__( 'Other browsers', 'precision-analytics' ) => $sum['browsers']['other'],
			]
		);

		$cookie = trim( $this->options->str( 'counter.adblock_cookie' ) );
		if ( '' !== $cookie || $sum['cookie']['with']['n'] > 0 ) {
			echo '<h3>' . esc_html__( 'Readers with the cookie', 'precision-analytics' ) . '</h3>';
			$this->table(
				[
					/* translators: %s: the text looked for in readers' cookies (e.g. member=1). */
					( '' !== $cookie ? sprintf( __( 'With “%s”', 'precision-analytics' ), $cookie ) : __( 'With the cookie', 'precision-analytics' ) ) => $sum['cookie']['with'],
					__( 'Without', 'precision-analytics' ) => $sum['cookie']['without'],
				]
			);
		}

		echo '<h3>' . esc_html__( 'Day by day', 'precision-analytics' ) . '</h3>';
		echo '<p class="description">' . esc_html__( 'A day that jumps while the others hold steady is worth a look: a blocker\'s filter list changing, say, or a run of unusual traffic. Today is the darker bar, and isn\'t over.', 'precision-analytics' ) . '</p>';
		$this->daily( $sum['days'] );
		$this->caveats();
		echo '</div>';
	}

	private function offNotice(): void {
		$text = $this->options->bool( 'counter.enabled' )
			? __( 'Ad-blocking measurement is off.', 'precision-analytics' )
			: __( 'Ad-blocking measurement needs the site view counter, which is off.', 'precision-analytics' );
		echo '<div class="notice notice-info inline"><p>' . esc_html( $text ) . ' ';
		if ( current_user_can( 'manage_options' ) ) {
			echo '<a href="' . esc_url( admin_url( 'admin.php?page=precision-analytics&tab=reporting' ) ) . '">' . esc_html__( 'Turn it on under Settings → Reporting → Site view counter.', 'precision-analytics' ) . '</a>';
		} else {
			echo esc_html__( 'An administrator can turn it on under Settings → Reporting.', 'precision-analytics' );
		}
		echo '</p></div>';
	}

	/** @param array<string,int> $all */
	private function headline( array $all ): void {
		$pct   = static fn( ?float $v ): string => null === $v ? '—' : number_format_i18n( $v, 1 ) . '%';
		$range = self::rangeLabel( self::interval( $all['blocking'], $all['n'] ) );
		echo '<div class="pa-grid">';
		echo '<p class="pa-big" title="' . esc_attr__( 'The true share is in this range 95% of the time, given how many views were sampled. It narrows as more views are checked.', 'precision-analytics' ) . '"><strong>'
			. esc_html( $pct( self::share( $all['blocking'], $all['n'] ) ) ) . '</strong> '
			. esc_html__( 'block ads', 'precision-analytics' ) . ' <span class="description">'
			/* translators: %s: a range of percentages, such as 5.5–17.4%. */
			. esc_html( sprintf( __( '(likely %s)', 'precision-analytics' ), $range ) ) . '</span></p>';
		echo '<p class="pa-big"><strong>' . esc_html( $pct( self::share( $all['ga_blocked'], $all['ga_checked'] ) ) ) . '</strong> '
			. esc_html__( 'block Google\'s tag', 'precision-analytics' ) . ' <span class="description">'
			. esc_html( $all['ga_checked'] > 0 ? __( '(views GA4 never sees)', 'precision-analytics' ) : __( '(no page had Google\'s tag)', 'precision-analytics' ) ) . '</span></p>';
		echo '<p class="pa-big"><strong>' . esc_html( $pct( self::share( $all['brave'], $all['n'] ) ) ) . '</strong> '
			. esc_html__( 'use Brave', 'precision-analytics' ) . '</p>';
		echo '</div>';
		if ( $all['n'] < self::FEW ) {
			echo '<p class="pa-few">' . esc_html(
				sprintf(
					/* translators: %s: a number of views. */
					__( 'Too few views to go on yet: with fewer than %s checked, every figure here can be far off, as the wide likely range shows. Give it a few days, or a longer range.', 'precision-analytics' ),
					number_format_i18n( self::FEW )
				)
			) . '</p>';
		}
	}

	/**
	 * @param array<string,array<string,int>> $groups Label => tally.
	 * @param bool                            $brave  With the Brave column (not where the rows are Brave or not).
	 */
	private function table( array $groups, bool $brave = true ): void {
		$pct = static fn( int $part, int $whole ): string => null === self::share( $part, $whole ) ? '—' : number_format_i18n( (float) self::share( $part, $whole ), 1 ) . '%';
		echo '<div class="pa-table-wrap"><table class="pa-table"><thead><tr>'
			. '<th scope="col"><span class="screen-reader-text">' . esc_html__( 'Readers', 'precision-analytics' ) . '</span></th>'
			. '<th scope="col" class="num">' . esc_html__( 'Sampled views', 'precision-analytics' ) . '</th>'
			. '<th scope="col" class="num">' . esc_html__( 'Block ads', 'precision-analytics' ) . '</th>'
			. '<th scope="col" class="num pa-hide-sm">' . esc_html__( 'Bait hidden', 'precision-analytics' ) . '</th>'
			. '<th scope="col" class="num pa-hide-sm">' . esc_html__( 'Ad request refused', 'precision-analytics' ) . '</th>'
			. ( $brave ? '<th scope="col" class="num pa-hide-sm">' . esc_html__( 'Brave', 'precision-analytics' ) . '</th>' : '' )
			. '<th scope="col" class="num">' . esc_html__( 'Block Google\'s tag', 'precision-analytics' ) . '</th>'
			. '</tr></thead><tbody>';
		foreach ( $groups as $label => $t ) {
			echo '<tr><th scope="row">' . esc_html( (string) $label ) . '</th>'
				. '<td class="num">' . esc_html( number_format_i18n( $t['n'] ) ) . '</td>'
				. '<td class="num"' . ( $t['n'] > 0 ? ' title="' . esc_attr(
					/* translators: %s: a range of percentages, such as 5.5–17.4%. */
					sprintf( __( 'Likely %s', 'precision-analytics' ), self::rangeLabel( self::interval( $t['blocking'], $t['n'] ) ) )
				) . '"' : '' ) . '><strong>' . esc_html( $pct( $t['blocking'], $t['n'] ) ) . '</strong></td>'
				. '<td class="num pa-hide-sm">' . esc_html( $pct( $t['decoy'], $t['n'] ) ) . '</td>'
				. '<td class="num pa-hide-sm">' . esc_html( $pct( $t['request'], $t['n'] ) ) . '</td>'
				. ( $brave ? '<td class="num pa-hide-sm">' . esc_html( $pct( $t['brave'], $t['n'] ) ) . '</td>' : '' )
				. '<td class="num">' . esc_html( $pct( $t['ga_blocked'], $t['ga_checked'] ) ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	/**
	 * Which check caught the readers: both, the bait alone, the request
	 * alone, or neither, each as a share of the group's sampled views (the
	 * count on hover).
	 *
	 * @param array<string,array<string,int>> $groups Label => tally.
	 */
	private function mix( array $groups ): void {
		$cols = [
			'both'         => __( 'Both', 'precision-analytics' ),
			'decoy_only'   => __( 'Bait only', 'precision-analytics' ),
			'request_only' => __( 'Request only', 'precision-analytics' ),
			'neither'      => __( 'Neither', 'precision-analytics' ),
		];
		echo '<div class="pa-table-wrap"><table class="pa-table pa-mix"><thead><tr>'
			. '<th scope="col"><span class="screen-reader-text">' . esc_html__( 'Readers', 'precision-analytics' ) . '</span></th>'
			. '<th scope="col" class="num pa-hide-sm">' . esc_html__( 'Sampled views', 'precision-analytics' ) . '</th>';
		foreach ( $cols as $title ) {
			echo '<th scope="col" class="num">' . esc_html( $title ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $groups as $label => $t ) {
			$t['neither'] = $t['n'] - $t['blocking'];
			echo '<tr><th scope="row">' . esc_html( (string) $label ) . '</th>'
				. '<td class="num pa-hide-sm">' . esc_html( number_format_i18n( $t['n'] ) ) . '</td>';
			foreach ( array_keys( $cols ) as $key ) {
				$share = self::share( $t[ $key ], $t['n'] );
				echo '<td class="num"' . ( null === $share ? '' : ' title="' . esc_attr(
					/* translators: %s: a number of views. */
					sprintf( _n( '%s view', '%s views', $t[ $key ], 'precision-analytics' ), number_format_i18n( $t[ $key ] ) )
				) . '"' ) . '>' . esc_html( null === $share ? '—' : number_format_i18n( $share, 1 ) . '%' ) . '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table></div>';
	}

	/** @param array<string,array<string,int>> $days Y-m-d => tally. */
	private function daily( array $days ): void {
		$series = [
			'blocking'   => [ __( 'Block ads', 'precision-analytics' ), 'n' ],
			'decoy'      => [ __( 'Bait hidden', 'precision-analytics' ), 'n' ],
			'request'    => [ __( 'Ad request refused', 'precision-analytics' ), 'n' ],
			'ga_blocked' => [ __( 'Block Google\'s tag', 'precision-analytics' ), 'ga_checked' ],
		];
		$label  = static fn( string $day ): string => self::dayLabel( $day );
		echo '<div class="pa-grid pa-grid--two">';
		foreach ( $series as $key => [ $title, $of ] ) {
			$values = [];
			$tips   = [];
			foreach ( $days as $day => $t ) {
				$share    = self::share( $t[ $key ], $t[ $of ] );
				$values[] = (float) $share;
				/* translators: 1: a date, 2: a percentage, 3: a number of views. */
				$tips[] = null === $share ? sprintf( __( '%1$s: no views checked', 'precision-analytics' ), $label( $day ) ) : sprintf( __( '%1$s: %2$s of %3$s', 'precision-analytics' ), $label( $day ), number_format_i18n( $share, 1 ) . '%', number_format_i18n( $t[ $of ] ) );
			}
			echo '<div><h4>' . esc_html( $title ) . '</h4>' . self::bars( $values, $tips, $title ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- bars() escapes.
		}
		$values = [];
		$tips   = [];
		foreach ( $days as $day => $t ) {
			$values[] = (float) $t['n'];
			/* translators: 1: a date, 2: a number of views. */
			$tips[] = sprintf( __( '%1$s: %2$s sampled views', 'precision-analytics' ), $label( $day ), number_format_i18n( $t['n'] ) );
		}
		echo '<div><h4>' . esc_html__( 'Sampled views', 'precision-analytics' ) . '</h4>' . self::bars( $values, $tips, __( 'Sampled views', 'precision-analytics' ) ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- bars() escapes.
		echo '</div>';
	}

	/**
	 * A row of bars (an SVG), each with its own tooltip.
	 *
	 * @param float[]  $values
	 * @param string[] $tips
	 */
	public static function bars( array $values, array $tips, string $label ): string {
		$n = count( $values );
		if ( 0 === $n ) {
			return '';
		}
		$max = max( 0.000001, max( $values ) );
		$w   = 6;
		$gap = 2;
		$h   = 40;
		$svg = '<svg class="pa-bars" role="img" aria-label="' . esc_attr( $label ) . '" viewBox="0 0 ' . ( $n * ( $w + $gap ) ) . ' ' . $h . '" preserveAspectRatio="none">';
		foreach ( array_values( $values ) as $i => $v ) {
			$bh   = $v > 0 ? max( 1, (int) round( $v / $max * $h ) ) : 0;
			$svg .= '<rect x="' . ( $i * ( $w + $gap ) ) . '" y="' . ( $h - $bh ) . '" width="' . $w . '" height="' . $bh . '"><title>' . esc_html( (string) ( $tips[ $i ] ?? '' ) ) . '</title></rect>';
		}
		return $svg . '</svg>';
	}

	private function caveats(): void {
		echo '<div class="pa-inline-notice pa-callout"><p><strong>' . esc_html__( 'Reading these figures', 'precision-analytics' ) . '</strong></p><ul class="ul-disc">';
		foreach (
			[
				__( '“Block ads” is a reader whose browser hid the bait element or refused either of two requests to Google\'s ad servers. Readers who allow ads on this site (an exception, or a blocker turned off here) count as not blocking.', 'precision-analytics' ),
				__( 'Firefox\'s strict tracking protection and private windows, and Edge\'s strict setting, refuse those ad requests too, so they count as blocking. So do DNS-level blockers (Pi-hole, NextDNS, some VPNs) — they show only as a refused request.', 'precision-analytics' ),
				__( 'Brave\'s standard Shields leave the bait element alone and let the first ad request through, but refuse the second. Brave alone isn\'t counted as blocking: Shields can be down for a site. Views checked before version 0.10.4 had only the first request, so they count most Brave readers as not blocking.', 'precision-analytics' ),
				__( '“Block Google\'s tag” is tracker blocking, not ad blocking: those views never reach GA4. It is out of the views on pages that had Google\'s tag.', 'precision-analytics' ),
				__( 'Each figure is from the views the site view counter samples. A reader who leaves within about a second is still counted as a view, but without the checks, so isn\'t in these figures.', 'precision-analytics' ),
				__( 'A share from few views is rough: a device or a day with only a handful can be far off. Hover a “Block ads” figure in the tables for its likely range.', 'precision-analytics' ),
				__( 'Devices are told apart by the browser\'s user agent: an iPad asking for desktop sites counts as a desktop.', 'precision-analytics' ),
				__( 'Cached pages built before the measurement was turned on don\'t run the checks until the cache is purged.', 'precision-analytics' ),
			] as $line
		) {
			echo '<li>' . esc_html( $line ) . '</li>';
		}
		echo '</ul></div>';
	}
}
