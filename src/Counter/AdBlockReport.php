<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Counter;

use OrchardGrove\PrecisionAnalytics\Reporting\ReportsPage;
use OrchardGrove\PrecisionAnalytics\Settings\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Reports → Ad blocking: the share of sampled views whose reader blocks ads
 * (and Google's tag), from AdBlockStore — overall, by device, by signal, for
 * readers with the comparison cookie, and day by day, for the last 7, 30 or
 * 90 days or any dates kept, with a CSV of the days. This site's own data:
 * it needs neither Google nor reporting connected.
 */
final class AdBlockReport {

	/** The ranges offered: the last N days, or 'custom' (from and to). */
	private const RANGES = [ '7', '30', '90', 'custom' ];

	/** The admin-post action (and nonce) of the CSV. */
	public const CSV = 'precision_analytics_adblock_csv';

	/** The bait warning compares the last FADE_RECENT days with the FADE_BEFORE days before them… */
	public const FADE_RECENT = 7;
	public const FADE_BEFORE = 30;

	/** …once each has this many views (other than Brave) with an ad request refused. */
	public const FADE_MIN = 100;

	public function __construct( private Options $options ) {}

	/** A fresh tally ('unchecked': counted views whose checks didn't run or finish; in no share). */
	private static function zero(): array {
		return [ 'n' => 0, 'blocking' => 0, 'decoy' => 0, 'request' => 0, 'both' => 0, 'decoy_only' => 0, 'request_only' => 0, 'brave' => 0, 'ga_checked' => 0, 'ga_blocked' => 0, 'ga_ads_only' => 0, 'ga_tag_only' => 0, 'ga_stand_in' => 0, 'unchecked' => 0 ];
	}

	/**
	 * Sum rows into tallies (pure; unit-tested): all views, each device,
	 * with and without the cookie, Brave and other browsers, and each day of
	 * $days (every one present, empty or not). "Blocking" is the bait hidden
	 * or either ad request refused — Brave alone isn't (its Shields can be
	 * down for a site); "both", "decoy_only" and "request_only" split it by
	 * which check caught the reader. Of the views whose page had Google's tag,
	 * "ga_ads_only" blocked ads but not the tag (GA4 can count a view whose ads
	 * were blocked) and "ga_tag_only" the tag but not ads (GA4 can't count a
	 * view whose ads weren't blocked). "ga_blocked" includes "ga_stand_in":
	 * Brave views with ads blocked whose tag the check saw load. With Shields
	 * up, Brave answers Google's tag with a stand-in that loads but never
	 * runs, so GA4 never gets the view; Shields up is what blocks the ads.
	 * Views not checked (AdBlock::UNCHECKED)
	 * count only as 'unchecked' — overall, by device and by day; whether
	 * their reader has the cookie or uses Brave isn't known.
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
		$unchecked = defined( AdBlock::class . '::UNCHECKED' ) ? AdBlock::UNCHECKED : 128; // Absent while an upload is still copying files.
		foreach ( $rows as $row ) {
			$flags = (int) $row['flags'];
			$n     = (int) $row['samples'];
			if ( $n > 0 && ( $flags & $unchecked ) ) {
				$out['all']['unchecked'] += $n;
				if ( isset( $out['devices'][ (int) $row['device'] ] ) ) {
					$out['devices'][ (int) $row['device'] ]['unchecked'] += $n;
				}
				if ( isset( $out['days'][ $row['day'] ] ) ) {
					$out['days'][ $row['day'] ]['unchecked'] += $n;
				}
				continue;
			}
			if ( $n <= 0 || ! AdBlock::isValid( $flags ) ) {
				continue;
			}
			$decoy   = (bool) ( $flags & AdBlock::DECOY );
			$request = (bool) ( $flags & ( AdBlock::REQUEST | AdBlock::REQUEST2 ) );
			$ads     = $decoy || $request;
			$standIn = ( $flags & AdBlock::BRAVE ) && $ads && ( $flags & AdBlock::GA_CHECKED ) && ! ( $flags & AdBlock::GA_BLOCKED );
			$tag     = $standIn || ( $flags & AdBlock::GA_BLOCKED ); // GA_BLOCKED only ever with GA_CHECKED (isValid).
			$add     = [
				'n'            => $n,
				'blocking'     => $ads ? $n : 0,
				'decoy'        => $decoy ? $n : 0,
				'request'      => $request ? $n : 0,
				'both'         => $decoy && $request ? $n : 0,
				'decoy_only'   => $decoy && ! $request ? $n : 0,
				'request_only' => $request && ! $decoy ? $n : 0,
				'brave'        => $flags & AdBlock::BRAVE ? $n : 0,
				'ga_checked'   => $flags & AdBlock::GA_CHECKED ? $n : 0,
				'ga_blocked'   => $tag ? $n : 0,
				'ga_ads_only'  => $ads && ! $tag && ( $flags & AdBlock::GA_CHECKED ) ? $n : 0,
				'ga_tag_only'  => $tag && ! $ads ? $n : 0,
				'ga_stand_in'  => $standIn ? $n : 0,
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

	/** @return string[] The days from $from to $to (Y-m-d, both included), oldest first. */
	public static function between( string $from, string $to ): array {
		$days = [];
		for ( $day = new \DateTimeImmutable( $from . ' 12:00', new \DateTimeZone( 'UTC' ) ); $day->format( 'Y-m-d' ) <= $to && count( $days ) <= AdBlockStore::KEEP_DAYS; $day = $day->modify( '+1 day' ) ) {
			$days[] = $day->format( 'Y-m-d' );
		}
		return $days;
	}

	/**
	 * The requested range (pure apart from $today): the last 7, 30 (the
	 * default) or 90 days, or 'custom' from one date to another — swapped if
	 * backwards, ending today at the latest, and reaching back no further
	 * than the days kept.
	 *
	 * @param array<string,mixed> $query range, from, to.
	 * @return array{preset:string,from:string,to:string}
	 */
	public static function range( array $query, string $today ): array {
		$preset = in_array( (string) ( $query['range'] ?? '' ), self::RANGES, true ) ? (string) $query['range'] : '30';
		$day    = static fn( int $back ): string => gmdate( 'Y-m-d', (int) strtotime( $today . ' -' . $back . ' days UTC' ) );
		if ( 'custom' !== $preset ) {
			return [ 'preset' => $preset, 'from' => $day( (int) $preset - 1 ), 'to' => $today ];
		}
		$date = static fn( mixed $raw ): ?string => is_string( $raw ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $raw ) && checkdate( (int) substr( $raw, 5, 2 ), (int) substr( $raw, 8, 2 ), (int) substr( $raw, 0, 4 ) ) ? $raw : null;
		$from = $date( $query['from'] ?? null ) ?? $day( 29 );
		$to   = $date( $query['to'] ?? null ) ?? $today;
		if ( $from > $to ) {
			[ $from, $to ] = [ $to, $from ];
		}
		$to   = min( $to, $today );
		$from = min( $to, max( $from, $day( AdBlockStore::KEEP_DAYS - 1 ) ) );
		return [ 'preset' => 'custom', 'from' => $from, 'to' => $to ];
	}

	/**
	 * Whether the bait seems to have stopped working (pure; unit-tested):
	 * among views other than Brave's with an ad request refused — readers
	 * who block ads by any measure — the share whose bait was hidden too
	 * fell by more than a third from the earlier days to the recent ones,
	 * each with FADE_MIN such views or more. A filter list that stops hiding
	 * the bait's class names shows this way; a real change in how readers
	 * block can too, so it is a notice only. [recent %, earlier %] when it
	 * fell, else null.
	 *
	 * @param array<string,int> $recent  A tally (summarize()'s browsers.other) of the recent days.
	 * @param array<string,int> $earlier The same for the days before them.
	 * @return array{0:float,1:float}|null
	 */
	public static function baitFading( array $recent, array $earlier ): ?array {
		if ( $recent['request'] < self::FADE_MIN || $earlier['request'] < self::FADE_MIN ) {
			return null;
		}
		$now  = $recent['both'] / $recent['request'];
		$then = $earlier['both'] / $earlier['request'];
		return $now < $then * 2 / 3 ? [ $now * 100, $then * 100 ] : null;
	}

	/** The query's range (from $_GET). */
	private static function requested(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filter.
		$query = [];
		foreach ( [ 'range', 'from', 'to' ] as $key ) {
			$query[ $key ] = isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		return self::range( $query, wp_date( 'Y-m-d' ) );
	}

	public function render(): void {
		$range  = self::requested();
		$labels = [
			'7'  => __( 'Last 7 days', 'precision-analytics' ),
			'30' => __( 'Last 30 days', 'precision-analytics' ),
			'90' => __( 'Last 90 days', 'precision-analytics' ),
		];

		echo '<div class="pa-card pa-adblock">';
		echo '<nav class="pa-range" aria-label="' . esc_attr__( 'Date range', 'precision-analytics' ) . '">';
		foreach ( $labels as $value => $label ) {
			$on = (string) $value === $range['preset'];
			echo '<a href="' . esc_url( ReportsPage::url( 'adblock', [ 'range' => (string) $value ] ) ) . '" class="' . ( $on ? 'is-active' : '' ) . '"' . ( $on ? ' aria-current="true"' : '' ) . '>' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';
		$this->dateForm( $range );

		$on = $this->options->bool( 'counter.enabled' ) && $this->options->bool( 'counter.adblock' );
		if ( ! $on ) {
			$this->offNotice();
		} elseif ( AdBlock::waitsForConsent( $this->options ) ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( '“Load Google’s tag only after consent” is on, so the checks make no requests to Google\'s ad servers: from then on only the bait element shows ad blocking, which misses blockers that filter requests alone (DNS blockers, Brave, strict browser settings).', 'precision-analytics' ) . '</p></div>';
		}

		$days   = self::between( $range['from'], $range['to'] );
		$exists = AdBlockStore::exists();
		$rows   = $exists ? AdBlockStore::rows( $range['from'], $range['to'] ) : null;
		$sum    = self::summarize( (array) $rows, $days );
		$all    = $sum['all'];
		if ( 0 === $all['n'] ) {
			echo '<p>' . esc_html( $on ? __( 'No sampled views checked in this range yet. Purge the page cache if you just turned this on: cached pages run the checks only once they are rebuilt.', 'precision-analytics' ) : __( 'Nothing measured in this range.', 'precision-analytics' ) ) . '</p>';
			if ( $all['unchecked'] > 0 ) {
				/* translators: %s: a number of views. */
				echo '<p class="description">' . esc_html( sprintf( _n( '%s sampled view was counted without the checks.', '%s sampled views were counted without the checks.', $all['unchecked'], 'precision-analytics' ), number_format_i18n( $all['unchecked'] ) ) ) . '</p>';
			}
			echo '</div>';
			return;
		}

		$rate    = Counter::rate( $this->options );
		$sampled = $all['n'] + $all['unchecked'];
		echo '<p class="pa-hours">' . esc_html(
			sprintf(
				/* translators: 1: first day, 2: last day, 3: a number of views, 4: a number of views, 5: a percentage, 6: a number (1 in N). */
				_n(
					'%1$s – %2$s: %3$s of %4$s sampled view checked (%5$s; the site view counter samples 1 in %6$s views).',
					'%1$s – %2$s: %3$s of %4$s sampled views checked (%5$s; the site view counter samples 1 in %6$s views).',
					$sampled,
					'precision-analytics'
				),
				self::dayLabel( $range['from'] ),
				self::dayLabel( $range['to'] ),
				number_format_i18n( $all['n'] ),
				number_format_i18n( $sampled ),
				number_format_i18n( (float) self::share( $all['n'], $sampled ), 1 ) . '%',
				number_format_i18n( $rate )
			)
		) . ' <a href="' . esc_url( $this->csvUrl( $range ) ) . '">' . esc_html__( 'Download the days as CSV', 'precision-analytics' ) . '</a></p>';

		echo self::trend( $sum['days'], wp_date( 'Y-m-d' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- trend() escapes.
		$this->headline( $all );
		$this->fadeNotice( $exists );
		if ( $all['n'] >= 50 && $all['request'] >= 0.9 * $all['n'] ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Nearly every view shows an ad request refused. That is more likely this site than its readers: a Content-Security-Policy that doesn\'t allow the requests (add pagead2.googlesyndication.com and tpc.googlesyndication.com to connect-src), or most readers on a network that blocks ads for everyone (an office or a school). A developer can also point the checks elsewhere with the precision_analytics/adblock_probe_url and precision_analytics/adblock_probe2_url filters.', 'precision-analytics' ) . '</p></div>';
		}
		if ( class_exists( Gap::class ) ) {
			echo ( new Gap( $this->options ) )->section( $range ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- section() escapes.
		}
		echo self::gaCounts( $all ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- gaCounts() escapes.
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
		echo '<p class="description">' . esc_html__( 'Brave blocks ads by default, but its standard Shields let the first ad request through and leave the bait alone: the second ad request is the one they refuse. A Brave reader who counts as not blocking most likely has Shields down for this site, or was checked before the second request was added (version 0.10.4). With Shields up, Brave also answers Google\'s tag with a stand-in that never runs, so its views with ads blocked count as blocking Google\'s tag.', 'precision-analytics' ) . '</p>';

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
		$this->caveats( $all );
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

	/**
	 * A date form for any range kept (the presets' dates filled in), sent as
	 * 'custom'.
	 *
	 * @param array{preset:string,from:string,to:string} $range
	 */
	private function dateForm( array $range ): void {
		echo '<form method="get" class="pa-click-filters">'
			. '<input type="hidden" name="page" value="' . esc_attr( ReportsPage::SLUG ) . '" />'
			. '<input type="hidden" name="tab" value="adblock" />'
			. '<input type="hidden" name="range" value="custom" />'
			. '<label>' . esc_html__( 'From', 'precision-analytics' ) . ' <input type="date" name="from" value="' . esc_attr( $range['from'] ) . '" /></label> '
			. '<label>' . esc_html__( 'To', 'precision-analytics' ) . ' <input type="date" name="to" value="' . esc_attr( $range['to'] ) . '" /></label> '
			. '<button type="submit" class="button">' . esc_html__( 'Show', 'precision-analytics' ) . '</button>'
			. '</form>';
	}

	/** @param array{preset:string,from:string,to:string} $range */
	private function csvUrl( array $range ): string {
		return wp_nonce_url(
			add_query_arg(
				[
					'action' => self::CSV,
					'from'   => $range['from'],
					'to'     => $range['to'],
				],
				admin_url( 'admin-post.php' )
			),
			self::CSV
		);
	}

	/**
	 * The bait warning (baitFading()), over fixed days whatever the range:
	 * the last FADE_RECENT days against the FADE_BEFORE before them.
	 */
	private function fadeNotice( bool $exists ): void {
		$days = self::days( self::FADE_RECENT + self::FADE_BEFORE );
		$rows = $exists ? AdBlockStore::rows( $days[0], $days[ count( $days ) - 1 ] ) : null;
		if ( ! $rows ) {
			return;
		}
		$split   = self::FADE_BEFORE;
		$recent  = self::summarize( array_filter( $rows, static fn( array $r ): bool => $r['day'] >= $days[ $split ] ), [] )['browsers']['other'];
		$earlier = self::summarize( array_filter( $rows, static fn( array $r ): bool => $r['day'] < $days[ $split ] ), [] )['browsers']['other'];
		$fading  = self::baitFading( $recent, $earlier );
		if ( null === $fading ) {
			return;
		}
		echo '<div class="notice notice-warning inline"><p>' . esc_html(
			sprintf(
				/* translators: 1: a percentage, 2: a number of days, 3: a percentage, 4: a number of days. */
				__( 'The bait may have stopped working: of the readers whose browser refused an ad request (Brave aside), %1$s also hid the bait in the last %2$s days, against %3$s in the %4$s days before. A blocker\'s filter list may no longer hide its class names. A developer can check them against the lists and change them with the precision_analytics/adblock_bait_classes filter. Until then, “Bait hidden” reads low.', 'precision-analytics' ),
				number_format_i18n( $fading[0], 1 ) . '%',
				number_format_i18n( self::FADE_RECENT ),
				number_format_i18n( $fading[1], 1 ) . '%',
				number_format_i18n( self::FADE_BEFORE )
			)
		) . '</p></div>';
	}

	/**
	 * Reports → Ad blocking's CSV: one row a day from 'from' to 'to', with
	 * the counts and the shares, then the total.
	 */
	public function handleCsv(): void {
		if ( ! current_user_can( ReportsPage::capability() ) ) {
			wp_die( '-1', '', [ 'response' => 403 ] );
		}
		check_admin_referer( self::CSV );
		$range = self::range(
			[
				'range' => 'custom',
				'from'  => isset( $_GET['from'] ) && is_string( $_GET['from'] ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : '',
				'to'    => isset( $_GET['to'] ) && is_string( $_GET['to'] ) ? sanitize_text_field( wp_unslash( $_GET['to'] ) ) : '',
			],
			wp_date( 'Y-m-d' )
		);
		$days  = self::between( $range['from'], $range['to'] );
		$rows  = AdBlockStore::exists() ? AdBlockStore::rows( $range['from'], $range['to'] ) : null;
		$sum   = self::summarize( (array) $rows, $days );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="ad-blocking-' . $range['from'] . '-to-' . $range['to'] . '.csv"' );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		foreach ( self::csvRows( $sum ) as $cells ) {
			fputcsv( $out, $cells, ',', '"', '' ); // Explicit escape '': RFC 4180, and no PHP 8.4+ deprecation.
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}

	/**
	 * The CSV's rows (pure; unit-tested): a header, one row a day, the
	 * total. Counts, then shares of the views checked (Google's tag: of the
	 * views where it was checked); a share with nothing to divide is empty.
	 *
	 * @param array{all:array<string,int>,days:array<string,array<string,int>>} $sum summarize()'s.
	 * @return array<int,array<int,string|int|float>>
	 */
	public static function csvRows( array $sum ): array {
		$pct  = static fn( int $part, int $whole ): string => $whole > 0 ? (string) round( $part / $whole * 100, 2 ) : '';
		$line = static fn( string $label, array $t ): array => [
			$label,
			$t['n'] + $t['unchecked'],
			$t['n'],
			$t['unchecked'],
			$t['blocking'],
			$t['decoy'],
			$t['request_only'],
			$t['brave'],
			$t['ga_checked'],
			$t['ga_blocked'],
			$pct( $t['blocking'], $t['n'] ),
			$pct( $t['decoy'], $t['n'] ),
			$pct( $t['request_only'], $t['n'] ),
			$pct( $t['ga_blocked'], $t['ga_checked'] ),
			$t['ga_ads_only'],
			$t['ga_tag_only'],
			$pct( $t['ga_ads_only'], $t['ga_checked'] - $t['ga_blocked'] ),
			$pct( $t['ga_tag_only'], self::adsOpen( $t ) ),
			$t['ga_stand_in'],
		];
		$out = [ [ 'date', 'views_sampled', 'views_checked', 'views_not_checked', 'block_ads', 'bait_hidden', 'request_refused_only', 'brave', 'google_tag_checked', 'google_tag_blocked', 'block_ads_percent', 'bait_hidden_percent', 'request_refused_only_percent', 'google_tag_blocked_percent', 'ads_blocked_google_tag_loaded', 'google_tag_blocked_ads_not', 'ads_blocked_percent_of_google_tag_loaded', 'google_tag_blocked_percent_of_ads_not', 'google_tag_blocked_brave_stand_in' ] ];
		foreach ( $sum['days'] as $day => $t ) {
			$out[] = $line( (string) $day, $t );
		}
		$out[] = $line( 'total', $sum['all'] );
		return $out;
	}

	/** @param array<string,int> $all */
	private function headline( array $all ): void {
		$pct    = static fn( ?float $v ): string => null === $v ? '—' : number_format_i18n( $v, 1 ) . '%';
		$likely = static fn( int $part ): string => esc_html(
			/* translators: %s: a range of percentages, such as 5.5–17.4%. */
			sprintf( __( '(likely %s)', 'precision-analytics' ), self::rangeLabel( self::interval( $part, $all['n'] ) ) )
		);
		$tip    = esc_attr__( 'The true share is in this range 95% of the time, given how many views were sampled. It narrows as more views are checked.', 'precision-analytics' );
		echo '<div class="pa-grid">';
		echo '<p class="pa-big" title="' . $tip . '"><strong>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
			. esc_html( $pct( self::share( $all['blocking'], $all['n'] ) ) ) . '</strong> '
			. esc_html__( 'block ads', 'precision-analytics' ) . ' <span class="description">' . $likely( $all['blocking'] ) . '</span></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $likely escapes.
		echo '<p class="pa-big" title="' . $tip . '"><strong>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
			. esc_html( $pct( self::share( $all['decoy'], $all['n'] ) ) ) . '</strong> '
			. esc_html__( 'hide the bait: an ad-blocking extension', 'precision-analytics' ) . ' <span class="description">' . $likely( $all['decoy'] ) . '</span></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $likely escapes.
		echo '<p class="pa-big" title="' . $tip . '"><strong>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
			. esc_html( $pct( self::share( $all['request_only'], $all['n'] ) ) ) . '</strong> '
			. esc_html__( 'only refuse ad requests: private windows, strict protection, DNS blockers, Brave', 'precision-analytics' ) . ' <span class="description">' . $likely( $all['request_only'] ) . '</span></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $likely escapes.
		echo '</div>';
		echo '<p class="description">' . esc_html__( 'The first figure is the other two together. To compare with an ad-recovery vendor\'s figure, use “hide the bait” for the same dates: a vendor\'s script usually sees ad-blocking extensions only. And these figures are from post pages only; a vendor\'s are usually from every page.', 'precision-analytics' ) . '</p>';
		echo '<div class="pa-grid">';
		echo '<p class="pa-big"><strong>' . esc_html( $pct( self::share( $all['ga_blocked'], $all['ga_checked'] ) ) ) . '</strong> '
			. esc_html__( 'block Google\'s tag', 'precision-analytics' ) . ' <span class="description">'
			. esc_html( $all['ga_checked'] > 0 ? __( '(views GA4 never sees)', 'precision-analytics' ) : __( '(no page had Google\'s tag)', 'precision-analytics' ) ) . '</span></p>';
		echo '<p class="pa-big"><strong>' . esc_html( $pct( self::share( $all['brave'], $all['n'] ) ) ) . '</strong> '
			. esc_html__( 'use Brave', 'precision-analytics' ) . '</p>';
		echo '</div>';
		echo self::standInNote( $all ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- standInNote() escapes.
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

	/** The over-time chart's plot: its height (px, fixed) and its width in the viewBox (it stretches to the card). */
	private const PLOT_H = 200;
	private const PLOT_W = 1000;

	/** The least distance (px) between two of its end labels: their line height and a little air. */
	public const LABEL_GAP = 18;

	/**
	 * The over-time chart's lines in their fixed order (each keeps its
	 * colour whichever lines have data): tally key => [ label, the tally key
	 * it is a share of ]. The second and third add up to the first.
	 *
	 * @return array<string,array{0:string,1:string}>
	 */
	private static function trendSeries(): array {
		return [
			'blocking'     => [ __( 'Block ads', 'precision-analytics' ), 'n' ],
			'decoy'        => [ __( 'Hide the bait', 'precision-analytics' ), 'n' ],
			'request_only' => [ __( 'Only refuse ad requests', 'precision-analytics' ), 'n' ],
			'ga_blocked'   => [ __( 'Block Google\'s tag', 'precision-analytics' ), 'ga_checked' ],
		];
	}

	/**
	 * The over-time chart's y-axis (pure): its top, the first round step
	 * above the highest share (so no line runs along the top; 100% at most),
	 * and the step: 10 points up to 50%, 20 above.
	 *
	 * @return array{0:int,1:int} [top, step]
	 */
	public static function scale( float $max ): array {
		$step = $max > 50 ? 20 : 10;
		return [ (int) min( 100, $step * ( floor( $max / $step ) + 1 ) ), $step ];
	}

	/**
	 * End labels moved apart (pure): each at least $gap below the one above
	 * it, none above 0 or below $height, each as near its own line's end as
	 * that allows. Keys kept.
	 *
	 * @param array<string,float> $ys Each label's own y (px down from the top).
	 * @return array<string,float>
	 */
	public static function spread( array $ys, float $gap, float $height ): array {
		asort( $ys );
		$keys = array_keys( $ys );
		$at   = array_values( $ys );
		$last = count( $at ) - 1;
		for ( $i = 0; $i <= $last; $i++ ) {
			$at[ $i ] = max( $at[ $i ], $i > 0 ? $at[ $i - 1 ] + $gap : 0.0 );
		}
		for ( $i = $last; $i >= 0; $i-- ) {
			$at[ $i ] = min( $at[ $i ], $i < $last ? $at[ $i + 1 ] - $gap : $height );
		}
		return array_combine( $keys, $at );
	}

	/** A day in the site's date format, saying so when it is today and still under way. */
	private static function dayName( string $day, string $today ): string {
		return self::dayLabel( $day ) . ( $day === $today ? ' ' . __( '(so far)', 'precision-analytics' ) : '' );
	}

	/** A day as a short date for the chart's axis ("Nov 3"). */
	public static function shortDay( string $day ): string {
		try {
			$noon = new \DateTimeImmutable( $day . ' 12:00', wp_timezone() );
		} catch ( \Exception $e ) {
			return $day;
		}
		/* translators: a short date under a chart, as a PHP date format: see https://www.php.net/manual/datetime.format.php */
		return wp_date( __( 'M j', 'precision-analytics' ), $noon->getTimestamp() );
	}

	/**
	 * A day's tooltip on the chart: the day, every line's share (rough ones
	 * too), and the views checked.
	 *
	 * @param array<string,int> $t The day's tally.
	 */
	private static function dayTip( string $day, array $t, string $today ): string {
		$lines = [ self::dayName( $day, $today ) ];
		if ( 0 === $t['n'] ) {
			$lines[] = __( 'No views checked', 'precision-analytics' );
			return implode( "\n", $lines );
		}
		foreach ( self::trendSeries() as $key => [ $label, $of ] ) {
			$share   = self::share( $t[ $key ], $t[ $of ] );
			$lines[] = sprintf(
				/* translators: 1: what is measured (such as Block ads), 2: a percentage. */
				__( '%1$s: %2$s', 'precision-analytics' ),
				$label,
				null === $share ? '—' : number_format_i18n( $share, 1 ) . '%'
			);
		}
		$lines[] = sprintf(
			$t['n'] < self::FEW
				/* translators: %s: a number of views. */
				? _n( '%s view checked: too few to chart', '%s views checked: too few to chart', $t['n'], 'precision-analytics' )
				/* translators: %s: a number of views. */
				: _n( '%s view checked', '%s views checked', $t['n'], 'precision-analytics' ),
			number_format_i18n( $t['n'] )
		);
		return implode( "\n", $lines );
	}

	/**
	 * The chart at the top of the report (pure apart from translation and
	 * dates; unit-tested): a line for each share — of each day's views
	 * checked, Google's tag of those where it was checked — a day with fewer
	 * than FEW of them left out of the line as too rough (a gap); each line
	 * labelled at its end, a tooltip a day with every share, and every day's
	 * figures in a table beneath. Nothing for a single day; a sentence when
	 * no day has enough views.
	 *
	 * @param array<string,array<string,int>> $days  Y-m-d => tally (summarize()'s days), oldest first.
	 * @param string                          $today Y-m-d: that day, still under way, says so.
	 */
	public static function trend( array $days, string $today ): string {
		$chart = $days;
		$early = array_key_last( $chart ) === $today && $chart[ $today ]['n'] < self::FEW;
		if ( $early ) {
			array_pop( $chart ); // Today has barely begun: the lines end at yesterday, not short of the edge.
		}
		$count = count( $chart );
		if ( $count < 2 ) {
			return '';
		}
		$series = self::trendSeries();
		$points = array_fill_keys( array_keys( $series ), [] );
		$max    = 0.0;
		$i      = 0;
		foreach ( $chart as $t ) {
			foreach ( $series as $key => [ , $of ] ) {
				if ( $t[ $of ] >= self::FEW ) {
					$points[ $key ][ $i ] = $t[ $key ] / $t[ $of ] * 100;
					$max                  = max( $max, $points[ $key ][ $i ] );
				}
			}
			++$i;
		}
		$points = array_filter( $points );
		if ( ! $points ) {
			return '<p class="description">' . esc_html(
				sprintf(
					/* translators: %s: a number of views. */
					__( 'The chart of the shares day by day needs a day with %s views checked or more: no day here has that many yet.', 'precision-analytics' ),
					number_format_i18n( self::FEW )
				)
			) . '</p>';
		}

		[ $top, $step ] = self::scale( $max );
		$x              = static fn( int $i ): float => $i * self::PLOT_W / ( $count - 1 );
		$y              = static fn( float $v ): float => self::PLOT_H * ( 1 - $v / $top );
		$num            = static fn( float $v ): string => (string) round( $v, 1 );
		$pct            = static fn( float $v ): string => number_format_i18n( $v, 1 ) . '%';
		$slot           = static fn( string $key ): string => 'pa-trend__s' . ( (int) array_search( $key, array_keys( $series ), true ) + 1 );
		$dots           = static fn( string $class, string $d ): string => '<path class="' . $class . '" d="' . $d . '" vector-effect="non-scaling-stroke"/>';
		$day_keys       = array_keys( $chart );

		// The plot: gridlines, the lines, their end dots (and lone days' dots), then a hover column a day.
		$svg = '<svg class="pa-trend__svg" viewBox="0 0 ' . self::PLOT_W . ' ' . self::PLOT_H . '" preserveAspectRatio="none">';
		for ( $v = 0; $v <= $top; $v += $step ) {
			$svg .= '<path class="pa-trend__grid' . ( 0 === $v ? ' pa-trend__base' : '' ) . '" d="M0 ' . $num( $y( $v ) ) . 'H' . self::PLOT_W . '" vector-effect="non-scaling-stroke"/>';
		}
		$marks = '';
		foreach ( $points as $key => $line ) {
			$d    = '';
			$lone = '';
			foreach ( $line as $i => $v ) {
				$joined = isset( $line[ $i - 1 ] );
				$d     .= ( $joined ? 'L' : 'M' ) . $num( $x( $i ) ) . ' ' . $num( $y( $v ) );
				if ( ! $joined && ! isset( $line[ $i + 1 ] ) ) {
					$lone .= 'M' . $num( $x( $i ) ) . ' ' . $num( $y( $v ) ) . 'h0';
				}
			}
			$svg  .= '<path class="pa-trend__line ' . $slot( $key ) . '" d="' . $d . '" vector-effect="non-scaling-stroke"/>';
			$end   = array_key_last( $line );
			$lone .= 'M' . $num( $x( $end ) ) . ' ' . $num( $y( $line[ $end ] ) ) . 'h0';
			$marks .= $dots( 'pa-trend__ring', $lone ) . $dots( 'pa-trend__dot ' . $slot( $key ), $lone );
		}
		$svg .= $marks;
		$dx   = self::PLOT_W / ( $count - 1 );
		foreach ( $day_keys as $i => $day ) {
			$from = max( 0.0, $x( $i ) - $dx / 2 );
			$to   = min( (float) self::PLOT_W, $x( $i ) + $dx / 2 );
			$svg .= '<g class="pa-trend__day"><rect x="' . $num( $from ) . '" y="0" width="' . $num( $to - $from ) . '" height="' . self::PLOT_H . '"/>'
				. '<path class="pa-trend__cross" d="M' . $num( $x( $i ) ) . ' 0V' . self::PLOT_H . '" vector-effect="non-scaling-stroke"/>'
				. '<title>' . esc_html( self::dayTip( (string) $day, $chart[ $day ], $today ) ) . '</title></g>';
		}
		$svg .= '</svg>';

		// The y-axis, and the end labels with a leader to each line's end.
		$ticks = '';
		for ( $v = $top; $v >= 0; $v -= $step ) {
			$ticks .= '<span style="top:' . $num( $y( $v ) - 8 ) . 'px">' . esc_html( number_format_i18n( $v ) . '%' ) . '</span>';
		}
		$ends = [];
		foreach ( $points as $key => $line ) {
			$ends[ $key ] = $y( $line[ array_key_last( $line ) ] );
		}
		$at      = self::spread( $ends, self::LABEL_GAP, self::PLOT_H );
		$leaders = '';
		$labels  = '';
		foreach ( $points as $key => $line ) {
			$leaders .= '<path class="' . $slot( $key ) . '" d="M0 ' . $num( $ends[ $key ] ) . 'H4L12 ' . $num( $at[ $key ] ) . 'H16"/>';
			$labels  .= '<span class="' . $slot( $key ) . '" style="top:' . $num( $at[ $key ] - 8 ) . 'px"><strong>' . esc_html( $pct( $line[ array_key_last( $line ) ] ) ) . '</strong> ' . esc_html( $series[ $key ][0] ) . '</span>';
		}

		// The dates under the plot: the first, the last and (from five days) the middle one.
		$dates = '<span class="pa-trend__x0">' . esc_html( self::shortDay( (string) $day_keys[0] ) ) . '</span>';
		if ( $count >= 5 ) {
			$mid    = intdiv( $count - 1, 2 );
			$dates .= '<span class="pa-trend__xm" style="left:' . $num( $mid / ( $count - 1 ) * 100 ) . '%">' . esc_html( self::shortDay( (string) $day_keys[ $mid ] ) ) . '</span>';
		}
		$dates .= '<span class="pa-trend__x1">' . esc_html( self::shortDay( (string) $day_keys[ $count - 1 ] ) ) . '</span>';

		$html = '<figure class="pa-trend"><figcaption class="screen-reader-text">' . esc_html(
			sprintf(
				/* translators: 1: first day, 2: last day. */
				__( 'The shares day by day, %1$s – %2$s. Every day\'s figures are in the table below the chart.', 'precision-analytics' ),
				self::dayLabel( (string) array_key_first( $days ) ),
				self::dayLabel( (string) array_key_last( $days ) )
			)
		) . '</figcaption><ul class="pa-trend__legend">';
		foreach ( array_keys( $points ) as $key ) {
			$html .= '<li class="' . $slot( $key ) . '"><span class="pa-trend__key"></span>' . esc_html( $series[ $key ][0] ) . '</li>';
		}
		$html .= '</ul><div class="pa-trend__chart" aria-hidden="true">'
			. '<div class="pa-trend__y">' . $ticks . '</div>'
			. '<div class="pa-trend__plot">' . $svg . '</div>'
			. '<svg class="pa-trend__leaders" viewBox="0 0 16 ' . self::PLOT_H . '" width="16" height="' . self::PLOT_H . '">' . $leaders . '</svg>'
			. '<div class="pa-trend__ends">' . $labels . '</div>'
			. '<div class="pa-trend__x">' . $dates . '</div>'
			. '</div>';

		$note = __( 'Hover a day for its figures.', 'precision-analytics' );
		foreach ( $points as $line ) {
			if ( count( $line ) < $count ) {
				/* translators: %s: a number of views. */
				$note .= ' ' . sprintf( __( 'A gap is a day with fewer than %s views checked: too few to go on.', 'precision-analytics' ), number_format_i18n( self::FEW ) );
				break;
			}
		}
		if ( $early ) {
			/* translators: %s: a number of views. */
			$note .= ' ' . sprintf( __( 'Today joins the chart once it has %s views checked.', 'precision-analytics' ), number_format_i18n( self::FEW ) );
		}
		$html .= '<p class="description">' . esc_html( $note ) . '</p>';

		// The same figures as a table: the chart's text twin.
		$head = '<th scope="col">' . esc_html__( 'Day', 'precision-analytics' ) . '</th><th scope="col" class="num">' . esc_html__( 'Views checked', 'precision-analytics' ) . '</th>';
		foreach ( $series as [ $label ] ) {
			$head .= '<th scope="col" class="num">' . esc_html( $label ) . '</th>';
		}
		$rows = '';
		foreach ( $days as $day => $t ) {
			$rows .= '<tr><th scope="row">' . esc_html( self::dayName( (string) $day, $today ) ) . '</th><td class="num">' . esc_html( number_format_i18n( $t['n'] ) ) . '</td>';
			foreach ( $series as $key => [ , $of ] ) {
				$share = self::share( $t[ $key ], $t[ $of ] );
				$rows .= '<td class="num">' . esc_html( null === $share ? '—' : $pct( $share ) ) . '</td>';
			}
			$rows .= '</tr>';
		}
		return $html . '<details class="pa-trend__table"><summary>' . esc_html__( 'Every day\'s figures', 'precision-analytics' ) . '</summary>'
			. '<div class="pa-table-wrap"><table class="pa-table"><thead><tr>' . $head . '</tr></thead><tbody>' . $rows . '</tbody></table></div></details></figure>';
	}

	/**
	 * How much of "block Google's tag" is Brave's stand-in (pure apart from
	 * translation; unit-tested): empty when none of it is.
	 *
	 * @param array<string,int> $all The range's tally.
	 */
	public static function standInNote( array $all ): string {
		if ( $all['ga_stand_in'] <= 0 || $all['ga_blocked'] <= 0 ) {
			return '';
		}
		return '<p class="description">' . esc_html(
			sprintf(
				/* translators: 1: a percentage, 2: a number of views. */
				_n(
					'That includes Brave with Shields up: %1$s of the views blocking Google\'s tag (%2$s view). Brave answers Google\'s tag with a stand-in that loads but never runs, so GA4 never gets those views, though the tag seems to load.',
					'That includes Brave with Shields up: %1$s of the views blocking Google\'s tag (%2$s views). Brave answers Google\'s tag with a stand-in that loads but never runs, so GA4 never gets those views, though the tag seems to load.',
					$all['ga_stand_in'],
					'precision-analytics'
				),
				number_format_i18n( $all['ga_stand_in'] / $all['ga_blocked'] * 100, 1 ) . '%',
				number_format_i18n( $all['ga_stand_in'] )
			)
		) . '</p>';
	}

	/**
	 * What GA4 misses, from the range's "block Google's tag" (pure apart
	 * from translation; unit-tested): with views checked enough, that share
	 * worked through — GA4 saw about (100 − it) of every 100, so the real
	 * number is GA4's × 1 / (1 − it); else the rule alone.
	 *
	 * @param array<string,int> $all The range's tally.
	 */
	public static function gaShortfall( array $all ): string {
		$share = $all['ga_checked'] >= self::FEW && $all['ga_blocked'] < $all['ga_checked'] ? $all['ga_blocked'] / $all['ga_checked'] : null;
		$text  = __( '“Block Google\'s tag” is tracker blocking, not ad blocking: Google\'s tag never loads for those views, so GA4 never counts them, and GA4\'s figures for posts run short by about that share.', 'precision-analytics' );
		if ( null !== $share ) {
			$text .= ' ' . sprintf(
				/* translators: 1: a percentage, 2: a number of views (out of 100), 3: a number such as 1.22. */
				__( 'At %1$s here, GA4 saw about %2$s of every 100 post views: the real number is about %3$s times GA4\'s.', 'precision-analytics' ),
				number_format_i18n( $share * 100, 1 ) . '%',
				number_format_i18n( round( 100 - $share * 100 ) ),
				number_format_i18n( 1 / ( 1 - $share ), 2 )
			);
		}
		return $text . ' ' . __( 'Likely a little more: a blocker that lets the tag load but stops what it sends keeps views from GA4 without showing here. The share is of the views on pages that had Google\'s tag; Settings → Reporting → Counter health compares the site\'s own count with GA4\'s directly. Loading Google\'s tag through a path on this site (Settings → General → Google tag gateway) makes it harder to block: this share falls and GA4\'s figures rise. Leave it off where only views with ads not blocked should count (pay per view, a share of ad revenue): most of the readers it adds block ads.', 'precision-analytics' );
	}

	/**
	 * Of the views whose page had Google's tag, those where ads weren't
	 * blocked: ga_checked less the views that blocked ads, with the tag
	 * loading (ga_ads_only) or blocked too (ga_blocked − ga_tag_only).
	 *
	 * @param array<string,int> $t A tally.
	 */
	public static function adsOpen( array $t ): int {
		return $t['ga_checked'] - $t['ga_ads_only'] - ( $t['ga_blocked'] - $t['ga_tag_only'] );
	}

	/**
	 * "What GA4 counts": GA4 counts a view when Google's tag loads, whether
	 * or not the ads were blocked. Where only views with ads not blocked
	 * should count (pay per view, a share of ad revenue), how far GA4 is from
	 * that, from the checked views on pages with Google's tag, as 2 × 2.
	 *
	 * @param array<string,int> $all The range's tally.
	 */
	public static function gaCounts( array $all ): string {
		$out = '<h3>' . esc_html__( 'What GA4 counts', 'precision-analytics' ) . '</h3>'
			. '<p class="description">' . esc_html__( 'GA4 counts a view when Google\'s tag loads, whether or not the ads were blocked: many ad blockers let the tag through, and some privacy tools stop the tag but leave the ads. Where only views with ads not blocked should count (pay per view, a share of ad revenue), this is how GA4 compares, from the checked views on pages with Google\'s tag.', 'precision-analytics' ) . '</p>';
		$checked = $all['ga_checked'];
		if ( $checked <= 0 ) {
			return $out . '<p>' . esc_html__( 'No checked view in this range was on a page with Google\'s tag, so there is nothing to compare.', 'precision-analytics' ) . '</p>';
		}
		$loads  = $checked - $all['ga_blocked']; // GA4 can count these.
		$open   = self::adsOpen( $all );          // Ads not blocked.
		$pct    = static fn( ?float $v ): string => null === $v ? '—' : number_format_i18n( $v, 1 ) . '%';
		$likely = static fn( int $part, int $whole ): string => $whole > 0 ? ' <span class="description">' . esc_html(
			/* translators: %s: a range of percentages, such as 5.5–17.4%. */
			sprintf( __( '(likely %s)', 'precision-analytics' ), self::rangeLabel( self::interval( $part, $whole ) ) )
		) . '</span>' : '';
		$tip    = esc_attr__( 'The true share is in this range 95% of the time, given how many views were sampled. It narrows as more views are checked.', 'precision-analytics' );

		$out .= '<div class="pa-grid">'
			. '<p class="pa-big" title="' . $tip . '"><strong>' . esc_html( $pct( self::share( $all['ga_ads_only'], $loads ) ) ) . '</strong> '
			. esc_html__( 'of the views GA4 can count had ads blocked', 'precision-analytics' ) . $likely( $all['ga_ads_only'], $loads ) . '</p>'
			. '<p class="pa-big" title="' . $tip . '"><strong>' . esc_html( $pct( self::share( $all['ga_tag_only'], $open ) ) ) . '</strong> '
			. esc_html__( 'of the views with ads not blocked had Google\'s tag blocked: GA4 can\'t count them', 'precision-analytics' ) . $likely( $all['ga_tag_only'], $open ) . '</p>'
			. '<p class="pa-big"><strong>' . esc_html( $open > 0 ? number_format_i18n( $loads / $open * 100 ) : '—' ) . '</strong> '
			. esc_html__( 'views GA4 can count for every 100 with ads not blocked', 'precision-analytics' ) . '</p>'
			. '</div>';

		$cell = static fn( int $part ): string => '<td class="num" title="' . esc_attr(
			/* translators: %s: a number of views. */
			sprintf( _n( '%s view', '%s views', $part, 'precision-analytics' ), number_format_i18n( $part ) )
		) . '">' . esc_html( number_format_i18n( (float) self::share( $part, $checked ), 1 ) . '%' ) . '</td>';
		$out .= '<div class="pa-table-wrap"><table class="pa-table pa-ga-counts"><caption class="screen-reader-text">' . esc_html__( 'Checked views on pages with Google\'s tag, by whether the tag loaded and whether ads were blocked', 'precision-analytics' ) . '</caption><thead><tr>'
			. '<th scope="col"><span class="screen-reader-text">' . esc_html__( 'Google\'s tag', 'precision-analytics' ) . '</span></th>'
			. '<th scope="col" class="num">' . esc_html__( 'Ads not blocked', 'precision-analytics' ) . '</th>'
			. '<th scope="col" class="num">' . esc_html__( 'Ads blocked', 'precision-analytics' ) . '</th>'
			. '</tr></thead><tbody>'
			. '<tr><th scope="row">' . esc_html__( 'Google\'s tag loads: GA4 can count', 'precision-analytics' ) . '</th>' . $cell( $loads - $all['ga_ads_only'] ) . $cell( $all['ga_ads_only'] ) . '</tr>'
			. '<tr><th scope="row">' . esc_html__( 'Google\'s tag blocked: GA4 can\'t', 'precision-analytics' ) . '</th>' . $cell( $all['ga_tag_only'] ) . $cell( $all['ga_blocked'] - $all['ga_tag_only'] ) . '</tr>'
			. '</tbody></table></div>';

		if ( $checked < self::FEW ) {
			$out .= '<p class="pa-few">' . esc_html(
				sprintf(
					/* translators: %s: a number of views. */
					__( 'Too few views to go on yet: with fewer than %s checked, every figure here can be far off, as the wide likely range shows. Give it a few days, or a longer range.', 'precision-analytics' ),
					number_format_i18n( self::FEW )
				)
			) . '</p>';
		}
		return $out . '<p class="description">' . esc_html__( 'Shares of the checked views on pages with Google\'s tag; hover one for its count. These come from the checks alone, so “can count” is the most GA4 counts: it also misses views the checks can\'t see, such as a reader who leaves before the tag sends the view, or a blocker that lets the tag load but stops what it sends (“GA4 against the site\'s own count”, above, compares the two directly). Brave with Shields up counts under “Google\'s tag blocked”: it answers the tag with a stand-in that never sends the view. “Ads blocked” is this report\'s measure, the bait hidden or an ad request refused; an ad-recovery vendor\'s script may count fewer. The checks don\'t record which post a view was on, so there is no split by post or author.', 'precision-analytics' ) . '</p>';
	}

	/** @param array<string,int> $all The range's tally. */
	private function caveats( array $all ): void {
		echo '<div class="pa-inline-notice pa-callout"><p><strong>' . esc_html__( 'Reading these figures', 'precision-analytics' ) . '</strong></p><ul class="ul-disc">';
		foreach (
			[
				__( '“Block ads” is a reader whose browser hid the bait element or refused either of two requests to Google\'s ad servers. Readers who allow ads on this site (an exception, or a blocker turned off here) count as not blocking.', 'precision-analytics' ),
				__( 'Firefox\'s strict tracking protection and private windows, and Edge\'s strict setting, refuse those ad requests too, so they count as blocking. So do DNS-level blockers (Pi-hole, NextDNS, some VPNs) — they show only as a refused request.', 'precision-analytics' ),
				__( 'Brave\'s standard Shields leave the bait element alone and let the first ad request through, but refuse the second. Brave alone isn\'t counted as blocking: Shields can be down for a site. Views checked before version 0.10.4 had only the first request, so they count most Brave readers as not blocking. With Shields up, Brave answers Google\'s tag with a stand-in that loads but never runs: the check sees the tag load, but GA4 never gets the view. So Brave views with ads blocked count as blocking Google\'s tag; those checked before 0.10.4 mostly count as loading it.', 'precision-analytics' ),
				self::gaShortfall( $all ),
				__( 'Each figure is from the views the site view counter samples. A reader who leaves before the bait element is read (1.2 seconds) is still counted as a view, but without the checks, so isn\'t in these figures; one who leaves after it counts with what was known by then, a request still unanswered counting as not blocked. Views checked before version 0.10.6 left out readers who don\'t block and left between 1.2 and 2.5 seconds, which nudged the shares up.', 'precision-analytics' ),
				__( '“Not checked” views — the reader left before the bait was read, or the page was cached before the measurement was on or before an update changed the checks — are in no share; the line at the top says how many there were. They are counted from version 0.11.0 on: earlier days show every view as checked.', 'precision-analytics' ),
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
