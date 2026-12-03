<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Clicks;

use OrchardGrove\PrecisionAnalytics\Counter\AdBlockReport;
use OrchardGrove\PrecisionAnalytics\ModuleInterface;
use OrchardGrove\PrecisionAnalytics\Reporting\Explorer;
use OrchardGrove\PrecisionAnalytics\Reporting\ReportsPage;
use OrchardGrove\PrecisionAnalytics\Settings\Options;

defined( 'ABSPATH' ) || exit;

/**
 * The Outgoing clicks tab of Reports: the Jetpack-style report.
 *
 * "By post" lists tracked posts busiest first with views (a sampled estimate),
 * clicks and click-through rate, each expanding into the links that were
 * clicked; "By destination" groups clicks by domain, expanding into URLs.
 * Date range presets + custom, and two CSV exports (daily per post; daily
 * per link) for sponsor reporting. Reads only the aggregate tables — no GA4.
 *
 * Its own page (SLUG) moved into Reports in 0.8.0; old links redirect there
 * (see ReportsPage::redirectOldClicks()).
 */
final class ReportPage implements ModuleInterface {

	public const SLUG = 'precision-analytics-clicks';

	public const PRESETS = [ 'today', 'yesterday', '7', '30', '90', 'custom' ];

	/** The daily chart's drawing box; the page stretches it to the card. */
	private const PLOT_W = 1000;
	private const PLOT_H = 200;

	/** Each view's sortable columns, and the order a first click on one gives. */
	private const SORTS = [
		'post'   => [ 'title' => 'asc', 'views' => 'desc', 'clicks' => 'desc', 'ctr' => 'desc' ],
		'domain' => [ 'domain' => 'asc', 'clicks' => 'desc' ],
	];

	public function __construct( private Options $options ) {}

	public function register(): void {
		add_action( 'admin_post_precision_analytics_clicks_csv', [ $this, 'handleCsv' ] );
	}

	public static function capability(): string {
		/**
		 * Capability required to view the Outgoing clicks report and export it.
		 *
		 * @param string $capability Default: the Reports capability (editors and up).
		 */
		return (string) apply_filters( 'precision_analytics/clicks_capability', ReportsPage::capability() );
	}

	/**
	 * Resolve the requested range to [from, to] (Y-m-d, site timezone).
	 * Pure apart from "today"; unit-tested via $today.
	 *
	 * @param array<string,mixed> $query
	 * @return array{preset:string,from:string,to:string}
	 */
	public static function range( array $query, string $today ): array {
		$preset = isset( $query['range'] ) && in_array( (string) $query['range'], self::PRESETS, true ) ? (string) $query['range'] : '7';
		$day    = static fn( string $offset ) => gmdate( 'Y-m-d', (int) strtotime( $today . ' ' . $offset . ' UTC' ) );

		switch ( $preset ) {
			case 'today':
				return [ 'preset' => $preset, 'from' => $today, 'to' => $today ];
			case 'yesterday':
				$y = $day( '-1 day' );
				return [ 'preset' => $preset, 'from' => $y, 'to' => $y ];
			case 'custom':
				$from = self::date( (string) ( $query['from'] ?? '' ) ) ?? $day( '-6 days' );
				$to   = self::date( (string) ( $query['to'] ?? '' ) ) ?? $today;
				if ( $from > $to ) {
					[ $from, $to ] = [ $to, $from ];
				}
				return [ 'preset' => $preset, 'from' => $from, 'to' => $to ];
			default: // Last N days, including today.
				return [ 'preset' => $preset, 'from' => $day( '-' . ( (int) $preset - 1 ) . ' days' ), 'to' => $today ];
		}
	}

	private static function date( string $raw ): ?string {
		return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $raw ) && checkdate( (int) substr( $raw, 5, 2 ), (int) substr( $raw, 8, 2 ), (int) substr( $raw, 0, 4 ) ) ? $raw : null;
	}

/** The report body (inside the Reports page's Outgoing clicks tab). */
	public function render(): void {
		if ( ! current_user_can( self::capability() ) ) {
			return;
		}
		self::repairTables();

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only report filters.
		$query = [
			'range' => isset( $_GET['range'] ) ? sanitize_key( wp_unslash( $_GET['range'] ) ) : '7',
			'from'  => isset( $_GET['from'] ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : '',
			'to'    => isset( $_GET['to'] ) ? sanitize_text_field( wp_unslash( $_GET['to'] ) ) : '',
		];
		$view  = isset( $_GET['view'] ) && 'domain' === sanitize_key( wp_unslash( $_GET['view'] ) ) ? 'domain' : 'post';
		$sort  = self::sort( wp_unslash( $_GET ), $view );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$today   = wp_date( 'Y-m-d' );
		$range   = self::range( $query, $today );
		$ready   = Store::exists();
		$total   = $ready ? Store::total( $range['from'], $range['to'] ) : 0;
		$views   = $ready ? Store::viewsTotal( $range['from'], $range['to'] ) : [ 'views' => 0, 'samples' => 0 ];
		$rows    = $ready ? self::postRows( $range['from'], $range['to'] ) : [];
		$enabled = $this->options->bool( 'clicks.enabled' );
		?>
			<?php if ( ! $enabled ) : ?>
				<div class="notice notice-warning"><p>
					<?php esc_html_e( 'Click tracking is off — no new clicks are being recorded.', 'precision-analytics' ); ?>
					<?php if ( current_user_can( 'manage_options' ) ) : ?>
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=precision-analytics&tab=clicks' ) ); ?>"><?php esc_html_e( 'Turn it on in Settings → Clicks.', 'precision-analytics' ); ?></a>
					<?php endif; ?>
				</p></div>
			<?php endif; ?>

			<div class="pa-card">
				<?php self::renderViewTabs( $range, $view ); ?>
				<?php $this->renderFilters( $range, $view, $sort ); ?>
				<p class="pa-click-total">
					<strong><?php echo esc_html( number_format_i18n( $total ) ); ?></strong> <?php esc_html_e( 'clicks', 'precision-analytics' ); ?>
					<?php if ( $views['views'] > 0 ) : ?>
						· <strong title="<?php echo esc_attr( self::viewsTitle( $views['views'], $views['samples'] ) ); ?>"><?php echo esc_html( self::viewsLabel( $views['views'], $views['samples'] ) ); ?></strong> <?php esc_html_e( 'views', 'precision-analytics' ); ?>
						· <strong><?php echo esc_html( self::ctrLabel( self::clicksWithViews( $rows ), $views['views'] ) ); ?></strong> <?php esc_html_e( 'click-through rate', 'precision-analytics' ); ?>
					<?php endif; ?>
					<span class="pa-click-range">
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: start date, 2: end date. */
								__( '%1$s – %2$s', 'precision-analytics' ),
								$range['from'],
								$range['to']
							)
						);
						?>
						<?php if ( $total > 0 || $views['views'] > 0 ) : ?>
							· <?php esc_html_e( 'Export:', 'precision-analytics' ); ?>
							<a href="<?php echo esc_url( $this->csvUrl( $range, 'posts' ) ); ?>"><?php esc_html_e( 'posts CSV', 'precision-analytics' ); ?></a>,
							<a href="<?php echo esc_url( $this->csvUrl( $range, 'links' ) ); ?>"><?php esc_html_e( 'links CSV', 'precision-analytics' ); ?></a>
						<?php endif; ?>
					</span>
				</p>
				<?php
				if ( $ready ) {
					echo self::dailyChartFor( $range, $today ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- dailyChart() escapes.
				}
				if ( ! $ready ) {
					echo '<p>' . esc_html__( 'No click data yet.', 'precision-analytics' ) . '</p>';
				} elseif ( 'domain' === $view ) {
					$this->renderByDomain( $range, $sort );
				} else {
					$this->renderByPost( $range, $rows, $sort );
				}
				?>
			</div>
		<?php
	}

	/**
	 * "By post" / "By destination" as tabs: links that keep the date range,
	 * so switching shows the other report straight away.
	 *
	 * @param array{preset:string,from:string,to:string} $range
	 */
	private static function renderViewTabs( array $range, string $view ): void {
		$keep = self::keepRange( $range );
		$tabs = [
			'post'   => __( 'By post', 'precision-analytics' ),
			'domain' => __( 'By destination', 'precision-analytics' ),
		];
		echo '<nav class="pa-subtabs" aria-label="' . esc_attr__( 'Group clicks', 'precision-analytics' ) . '">';
		foreach ( $tabs as $value => $label ) {
			$current = $value === $view;
			echo '<a href="' . esc_url( ReportsPage::url( 'clicks', $keep + [ 'view' => $value ] ) ) . '" class="pa-subtab' . ( $current ? ' is-active' : '' ) . '"' . ( $current ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';
	}

	/**
	 * The query args that keep a date range in a link.
	 *
	 * @param array{preset:string,from:string,to:string} $range
	 * @return array<string,string>
	 */
	private static function keepRange( array $range ): array {
		$keep = [ 'range' => $range['preset'] ];
		if ( 'custom' === $range['preset'] ) {
			$keep += [ 'from' => $range['from'], 'to' => $range['to'] ];
		}
		return $keep;
	}

	/**
	 * The sort asked for (?sort=…&order=…) for a view — a column it has, and
	 * asc or desc (else that column's natural order) — or clicks, most first.
	 *
	 * @param array<string,mixed> $query
	 * @return array{by:string,order:string}
	 */
	public static function sort( array $query, string $view ): array {
		$columns = self::SORTS[ $view ] ?? self::SORTS['post'];
		$by      = is_string( $query['sort'] ?? null ) ? strtolower( $query['sort'] ) : '';
		if ( ! isset( $columns[ $by ] ) ) {
			return [ 'by' => 'clicks', 'order' => 'desc' ];
		}
		$order = is_string( $query['order'] ?? null ) ? strtolower( $query['order'] ) : '';
		return [ 'by' => $by, 'order' => in_array( $order, [ 'asc', 'desc' ], true ) ? $order : $columns[ $by ] ];
	}

	/**
	 * By-post rows in the order asked for. Titles sort case-insensitively, as
	 * read; a CTR with no views to divide by, and a post with no views, go last
	 * either way; ties keep the busiest first.
	 *
	 * @param array<int,array{post_id:int,clicks:int,views:int,samples:int,ctr_clicks:int}> $rows
	 * @param array{by:string,order:string}                                                  $sort
	 * @param array<int,string>                                                              $titles Post ID => title.
	 * @return array<int,array{post_id:int,clicks:int,views:int,samples:int,ctr_clicks:int}>
	 */
	public static function sortPosts( array $rows, array $sort, array $titles ): array {
		$dir = 'asc' === $sort['order'] ? 1 : -1;
		$key = static function ( array $row ) use ( $sort, $titles ) {
			return match ( $sort['by'] ) {
				'title' => self::sortableText( $titles[ $row['post_id'] ] ?? '' ),
				'ctr'   => self::ctr( $row['ctr_clicks'], $row['views'] ),
				'views' => $row['views'] > 0 ? $row['views'] : null,
				default => $row['clicks'],
			};
		};
		usort(
			$rows,
			static function ( $a, $b ) use ( $key, $dir ) {
				$x   = $key( $a );
				$y   = $key( $b );
				$cmp = ( null === $x ) <=> ( null === $y ); // Nothing to sort by: last.
				if ( 0 === $cmp && null !== $x ) {
					$cmp = $dir * ( is_string( $x ) ? strnatcasecmp( $x, (string) $y ) : $x <=> $y );
				}
				return 0 !== $cmp ? $cmp : [ $b['clicks'], $b['views'], $b['post_id'] ] <=> [ $a['clicks'], $a['views'], $a['post_id'] ];
			}
		);
		return $rows;
	}

	/**
	 * Destinations in the order asked for; ties by name.
	 *
	 * @param array<int,array{domain:string,clicks:int,urls:array}> $domains
	 * @param array{by:string,order:string}                         $sort
	 * @return array<int,array{domain:string,clicks:int,urls:array}>
	 */
	public static function sortDomains( array $domains, array $sort ): array {
		$dir = 'asc' === $sort['order'] ? 1 : -1;
		usort(
			$domains,
			static function ( $a, $b ) use ( $sort, $dir ) {
				$cmp = 'domain' === $sort['by'] ? $dir * strnatcasecmp( $a['domain'], $b['domain'] ) : $dir * ( $a['clicks'] <=> $b['clicks'] );
				return 0 !== $cmp ? $cmp : strnatcasecmp( $a['domain'], $b['domain'] );
			}
		);
		return $domains;
	}

	/** A title as read, for sorting: entities decoded, leading quotes and marks dropped. */
	private static function sortableText( string $title ): string {
		return (string) preg_replace( '/^[\s"\'“”‘’«»¡¿(\[]+/u', '', html_entity_decode( strip_tags( $title ), ENT_QUOTES, 'UTF-8' ) );
	}

	/**
	 * Column headings that sort the list. The sorted one shows its direction;
	 * clicking it turns the order round, clicking another sorts by that one.
	 *
	 * @param array{preset:string,from:string,to:string} $range
	 * @param array{by:string,order:string}              $sort
	 * @param array<string,string>                       $columns Column => label; the first names the rows, the rest are figures.
	 */
	private static function sortHeadings( array $range, string $view, array $sort, array $columns ): void {
		$first = (string) array_key_first( $columns );
		echo '<div class="pa-click-cols" role="group" aria-label="' . esc_attr__( 'Sort by', 'precision-analytics' ) . '">';
		foreach ( $columns as $column => $label ) {
			$active = $column === $sort['by'];
			$order  = $active ? ( 'asc' === $sort['order'] ? 'desc' : 'asc' ) : self::SORTS[ $view ][ $column ];
			$state  = '';
			if ( $active ) {
				$state = '<span class="pa-sort-arrow" aria-hidden="true">' . ( 'asc' === $sort['order'] ? '▲' : '▼' ) . '</span><span class="screen-reader-text"> '
					. esc_html( 'asc' === $sort['order'] ? __( '(sorted ascending)', 'precision-analytics' ) : __( '(sorted descending)', 'precision-analytics' ) ) . '</span>';
			}
			if ( $column === $first ) {
				echo '<span class="pa-click-sortname">';
			} elseif ( array_key_first( array_slice( $columns, 1, null, true ) ) === $column ) {
				echo '<span class="pa-click-nums">';
			}
			echo '<a href="' . esc_url( ReportsPage::url( 'clicks', self::keepRange( $range ) + [ 'view' => $view, 'sort' => $column, 'order' => $order ] ) ) . '"' . ( $active ? ' class="is-sorted"' : '' ) . '>' . esc_html( $label ) . $state . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $state is built from escaped parts.
			if ( $column === $first ) {
				echo '</span>';
			}
		}
		echo count( $columns ) > 1 ? '</span></div>' : '</div>';
	}

	/**
	 * @param array{preset:string,from:string,to:string} $range
	 * @param array{by:string,order:string}              $sort
	 */
	private function renderFilters( array $range, string $view, array $sort ): void {
		$labels = [
			'today'     => __( 'Today', 'precision-analytics' ),
			'yesterday' => __( 'Yesterday', 'precision-analytics' ),
			'7'         => __( 'Last 7 days', 'precision-analytics' ),
			'30'        => __( 'Last 30 days', 'precision-analytics' ),
			'90'        => __( 'Last 90 days', 'precision-analytics' ),
			'custom'    => __( 'Custom range', 'precision-analytics' ),
		];
		?>
		<form method="get" class="pa-click-filters">
			<input type="hidden" name="page" value="<?php echo esc_attr( ReportsPage::SLUG ); ?>" />
			<input type="hidden" name="tab" value="clicks" />
			<label>
				<span class="screen-reader-text"><?php esc_html_e( 'Date range', 'precision-analytics' ); ?></span>
				<select name="range">
					<?php foreach ( $labels as $value => $label ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $range['preset'], $value ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<label><?php esc_html_e( 'From', 'precision-analytics' ); ?> <input type="date" name="from" value="<?php echo esc_attr( $range['from'] ); ?>" /></label>
			<label><?php esc_html_e( 'To', 'precision-analytics' ); ?> <input type="date" name="to" value="<?php echo esc_attr( $range['to'] ); ?>" /></label>
			<input type="hidden" name="view" value="<?php echo esc_attr( $view ); ?>" /><?php // Show keeps the tab… ?>
			<?php if ( 'clicks' !== $sort['by'] || 'desc' !== $sort['order'] ) : // …and the sort. ?>
				<input type="hidden" name="sort" value="<?php echo esc_attr( $sort['by'] ); ?>" />
				<input type="hidden" name="order" value="<?php echo esc_attr( $sort['order'] ); ?>" />
			<?php endif; ?>
			<?php submit_button( __( 'Show', 'precision-analytics' ), 'secondary', '', false ); ?>
			<p class="description"><?php esc_html_e( 'Custom dates apply when "Custom range" is selected.', 'precision-analytics' ); ?></p>
		</form>
		<?php
	}

	/**
	 * @param array{preset:string,from:string,to:string}                    $range
	 * @param array<int,array{post_id:int,clicks:int,views:int,samples:int}> $posts mergePosts() rows.
	 * @param array{by:string,order:string}                                  $sort
	 */
	private function renderByPost( array $range, array $posts, array $sort ): void {
		if ( ! $posts ) {
			echo '<p>' . esc_html__( 'No clicks or views in this range.', 'precision-analytics' ) . '</p>';
			return;
		}
		$ids = array_column( $posts, 'post_id' );
		if ( function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( $ids, false, false );
		}
		$titles = [];
		foreach ( $ids as $post_id ) {
			$post               = get_post( $post_id );
			$titles[ $post_id ] = $post ? get_the_title( $post ) : sprintf( /* translators: %d: post ID. */ __( '(deleted post #%d)', 'precision-analytics' ), $post_id );
		}
		$posts = self::sortPosts( $posts, $sort, $titles );
		$links = Store::linksFor( $ids, $range['from'], $range['to'] );

		self::sortHeadings(
			$range,
			'post',
			$sort,
			[
				'title'  => __( 'Post', 'precision-analytics' ),
				'views'  => __( 'Views', 'precision-analytics' ),
				'clicks' => __( 'Clicks', 'precision-analytics' ),
				'ctr'    => __( 'CTR', 'precision-analytics' ),
			]
		);
		echo '<div class="pa-click-list">';
		foreach ( $posts as $row ) {
			$post_id = $row['post_id'];
			$post    = get_post( $post_id );
			$title   = $titles[ $post_id ];
			$meta    = $post ? Explorer::authorName( $post ) . ' · ' . get_the_date( '', $post ) : '';

			echo '<details class="pa-click-row"><summary>';
			echo '<span class="pa-click-name">' . esc_html( '' !== $title ? $title : '#' . $post_id ) . ( '' !== $meta ? ' <span class="pa-click-meta">' . esc_html( $meta ) . '</span>' : '' ) . '</span>';
			echo '<span class="pa-click-nums">'
				. '<span title="' . esc_attr( self::viewsTitle( $row['views'], $row['samples'] ) ) . '"><span class="screen-reader-text">' . esc_html__( 'Views:', 'precision-analytics' ) . ' </span>' . esc_html( self::viewsLabel( $row['views'], $row['samples'] ) ) . '</span>'
				. '<span class="pa-click-n"><span class="screen-reader-text">' . esc_html__( 'Clicks:', 'precision-analytics' ) . ' </span>' . esc_html( number_format_i18n( $row['clicks'] ) ) . '</span>'
				. '<span title="' . esc_attr( self::ctrTitle( $row['clicks'], $row['ctr_clicks'] ) ) . '"><span class="screen-reader-text">' . esc_html__( 'Click-through rate:', 'precision-analytics' ) . ' </span>' . esc_html( self::ctrLabel( $row['ctr_clicks'], $row['views'] ) ) . '</span>'
				. '</span>';
			echo '</summary><div class="pa-click-sub">';
			if ( $post ) {
				echo '<p class="pa-click-actions"><a href="' . esc_url( (string) get_permalink( $post ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'View post', 'precision-analytics' ) . '</a></p>';
			}
			if ( empty( $links[ $post_id ] ) ) {
				echo '<p class="description">' . esc_html__( 'No link clicks yet.', 'precision-analytics' ) . '</p>';
			}
			foreach ( $links[ $post_id ] ?? [] as $link ) {
				$this->linkLine( $link['url'], $link['clicks'], $row['views'], $link['ctr_clicks'] );
			}
			echo '</div></details>';
		}
		echo '</div>';
	}

	/**
	 * @param array{preset:string,from:string,to:string} $range
	 * @param array{by:string,order:string}              $sort
	 */
	private function renderByDomain( array $range, array $sort ): void {
		$domains = Store::byDomain( $range['from'], $range['to'] ); // The busiest 200.
		if ( ! $domains ) {
			echo '<p>' . esc_html__( 'No clicks in this range.', 'precision-analytics' ) . '</p>';
			return;
		}
		self::sortHeadings(
			$range,
			'domain',
			$sort,
			[
				'domain' => __( 'Destination', 'precision-analytics' ),
				'clicks' => __( 'Clicks', 'precision-analytics' ),
			]
		);
		echo '<div class="pa-click-list">';
		foreach ( self::sortDomains( $domains, $sort ) as $d ) {
			echo '<details class="pa-click-row"><summary>';
			echo '<span class="pa-click-name">' . esc_html( $d['domain'] ) . '</span>';
			echo '<span class="pa-click-nums"><span class="pa-click-n">' . esc_html( number_format_i18n( $d['clicks'] ) ) . '</span></span>';
			echo '</summary><div class="pa-click-sub">';
			foreach ( $d['urls'] as $u ) {
				$this->linkLine( $u['url'], $u['clicks'] );
			}
			echo '</div></details>';
		}
		echo '</div>';
	}

	/**
	 * One link: its clicks, and — in the by-post view, given the post's views
	 * and the link's clicks on view-counting days — its CTR.
	 */
	private function linkLine( string $url, int $clicks, ?int $views = null, int $ctr_clicks = 0 ): void {
		echo '<div class="pa-click-link"><a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer" title="' . esc_attr( $url ) . '">' . esc_html( $url ) . '</a>';
		if ( null === $views ) {
			echo '<span class="pa-click-n">' . esc_html( number_format_i18n( $clicks ) ) . '</span></div>';
			return;
		}
		echo '<span class="pa-click-nums"><span></span>'
			. '<span class="pa-click-n">' . esc_html( number_format_i18n( $clicks ) ) . '</span>'
			. '<span title="' . esc_attr( self::ctrTitle( $clicks, $ctr_clicks ) ) . '">' . esc_html( self::ctrLabel( $ctr_clicks, $views ) ) . '</span></span></div>';
	}

	/** Repair missing tables when tracking is on, or when there is data to keep readable. */
	private function repairTables(): void {
		if ( $this->options->bool( 'clicks.enabled' ) || Store::anyExists() ) {
			Store::repair();
		}
	}

	/** @param array{preset:string,from:string,to:string} $range */
	private function csvUrl( array $range, string $level ): string {
		return wp_nonce_url(
			add_query_arg(
				[
					'action' => 'precision_analytics_clicks_csv',
					'level'  => $level,
					'from'   => $range['from'],
					'to'     => $range['to'],
				],
				admin_url( 'admin-post.php' )
			),
			'precision_analytics_clicks_csv'
		);
	}

	/**
	 * Report rows for the by-post view: every post with clicks OR views (a
	 * sponsored post nobody clicks is exactly what a CTR report must show),
	 * busiest first — by clicks, then views. ctr_clicks is the CTR
	 * numerator: the post's clicks on days its views were being counted.
	 *
	 * @param array<int,array{post_id:int,clicks:int}>  $clicks     Store::byPost().
	 * @param array<int,array{views:int,samples:int}>   $views      Store::viewsByPost(), keyed by post ID.
	 * @param array<int,int>                            $ctr_clicks Store::clicksOnViewDays(), keyed by post ID.
	 * @return array<int,array{post_id:int,clicks:int,views:int,samples:int,ctr_clicks:int}>
	 */
	public static function mergePosts( array $clicks, array $views, array $ctr_clicks = [] ): array {
		$blank = [ 'clicks' => 0, 'views' => 0, 'samples' => 0, 'ctr_clicks' => 0 ];
		$rows  = [];
		foreach ( $clicks as $c ) {
			$rows[ $c['post_id'] ] = [ 'post_id' => $c['post_id'] ] + $blank;

			$rows[ $c['post_id'] ]['clicks'] = $c['clicks'];
		}
		foreach ( $views as $post_id => $v ) {
			$rows[ $post_id ] ??= [ 'post_id' => (int) $post_id ] + $blank;

			$rows[ $post_id ]['views']   = $v['views'];
			$rows[ $post_id ]['samples'] = $v['samples'];
		}
		foreach ( $rows as $post_id => $row ) {
			$rows[ $post_id ]['ctr_clicks'] = min( $row['clicks'], (int) ( $ctr_clicks[ $post_id ] ?? 0 ) );
		}
		$rows = array_values( $rows );
		usort( $rows, static fn( $a, $b ) => [ $b['clicks'], $b['views'], $b['post_id'] ] <=> [ $a['clicks'], $a['views'], $a['post_id'] ] );
		return $rows;
	}

	/**
	 * The by-post rows for a range (mergePosts()): the top 500 posts by
	 * clicks and by views, and for a post in only one of those lists its
	 * other figure looked up — so no row shows a false 0, which sorting by
	 * views or CTR would bring to the top.
	 *
	 * @return array<int,array{post_id:int,clicks:int,views:int,samples:int,ctr_clicks:int}>
	 */
	private static function postRows( string $from, string $to ): array {
		$clicks = Store::byPost( $from, $to );
		$views  = Store::viewsByPost( $from, $to );
		$listed = array_column( $clicks, 'post_id' );
		foreach ( Store::clicksFor( $from, $to, array_diff( array_keys( $views ), $listed ) ) as $id => $count ) {
			$clicks[] = [ 'post_id' => (int) $id, 'clicks' => $count ];
		}
		$views += Store::viewsFor( $from, $to, array_diff( $listed, array_keys( $views ) ) );
		return self::mergePosts( $clicks, $views, Store::clicksOnViewDays( $from, $to ) );
	}

	/**
	 * The numerator for the headline CTR: clicks made on days views were
	 * being counted. Clicks from a period when views were off would
	 * otherwise inflate the rate.
	 *
	 * @param array<int,array{post_id:int,clicks:int,views:int,samples:int,ctr_clicks:int}> $rows mergePosts() rows.
	 */
	public static function clicksWithViews( array $rows ): int {
		return (int) array_sum( array_column( $rows, 'ctr_clicks' ) );
	}

	/** Tooltip text for a CTR based on fewer clicks than shown, or ''. */
	private static function ctrTitle( int $clicks, int $ctr_clicks ): string {
		if ( $ctr_clicks >= $clicks ) {
			return '';
		}
		return sprintf(
			/* translators: %s: number of clicks. */
			__( 'Based on the %s clicks made while views were being counted.', 'precision-analytics' ),
			number_format_i18n( $ctr_clicks )
		);
	}

	/** Click-through rate in percent, or null with no views to divide by. */
	public static function ctr( int $clicks, int $views ): ?float {
		return $views > 0 ? 100 * $clicks / $views : null;
	}

	/**
	 * Typical relative error (one standard deviation) of a sampled view
	 * estimate: sqrt((1 − p) / samples), where p = samples / views is the
	 * fraction of views that sent a beacon. 0 when every view was counted;
	 * null with nothing counted.
	 */
	public static function viewError( int $views, int $samples ): ?float {
		if ( $samples < 1 || $views < 1 ) {
			return null;
		}
		$p = min( 1.0, $samples / $views );
		return sqrt( ( 1 - $p ) / $samples );
	}

	/**
	 * The chart for a range: from the first day with figures (when the range
	 * starts earlier) to today at the latest.
	 *
	 * @param array{preset:string,from:string,to:string} $range
	 */
	private static function dailyChartFor( array $range, string $today ): string {
		$first = Store::firstDay();
		if ( null === $first ) {
			return '';
		}
		$from = max( $range['from'], $first );
		$to   = min( $range['to'], $today );
		if ( $from >= $to ) {
			return '';
		}
		return self::dailyChart( self::days( Store::daily( $from, $to ), $from, $to ), $today, $from > $range['from'] ? $from : null );
	}

	/**
	 * Every day from $from to $to (Y-m-d), with its figures from $daily or
	 * none (pure; unit-tested).
	 *
	 * @param array<string,array{clicks:int,ctr_clicks:int,views:int,samples:int}> $daily Store::daily().
	 * @return array<string,array{clicks:int,ctr_clicks:int,views:int,samples:int}>
	 */
	public static function days( array $daily, string $from, string $to ): array {
		$out = [];
		try {
			$day  = new \DateTimeImmutable( $from, new \DateTimeZone( 'UTC' ) );
			$last = new \DateTimeImmutable( $to, new \DateTimeZone( 'UTC' ) );
		} catch ( \Exception $e ) {
			return $out;
		}
		for ( ; $day <= $last; $day = $day->modify( '+1 day' ) ) {
			$key         = $day->format( 'Y-m-d' );
			$out[ $key ] = $daily[ $key ] ?? [ 'clicks' => 0, 'ctr_clicks' => 0, 'views' => 0, 'samples' => 0 ];
		}
		return $out;
	}

	/**
	 * The y-axis for a count (pure; unit-tested): [top, step], the step a
	 * whole 1, 2, 2.5 or 5 times a power of ten, five steps or fewer to a
	 * top at or above $max.
	 *
	 * @return array{0:int,1:int}
	 */
	public static function countScale( int $max ): array {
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
	private static function dayName( string $day, string $today ): string {
		return AdBlockReport::dayLabel( $day ) . ( $day === $today ? ' ' . __( '(so far)', 'precision-analytics' ) : '' );
	}

	/**
	 * A day's tooltip on the chart: its clicks and, once views were counted,
	 * its views and click-through rate.
	 *
	 * @param array{clicks:int,ctr_clicks:int,views:int,samples:int} $d
	 */
	private static function dayTip( string $day, array $d, string $today ): string {
		/* translators: %s: a number of clicks. */
		$lines = [ self::dayName( $day, $today ), sprintf( _n( '%s click', '%s clicks', $d['clicks'], 'precision-analytics' ), number_format_i18n( $d['clicks'] ) ) ];
		if ( $d['views'] > 0 ) {
			/* translators: %s: a number of views, "≈" first when estimated. */
			$lines[] = sprintf( _n( '%s view', '%s views', $d['views'], 'precision-analytics' ), self::viewsLabel( $d['views'], $d['samples'] ) );
			/* translators: %s: a percentage. */
			$lines[] = sprintf( __( '%s click-through rate', 'precision-analytics' ), self::ctrLabel( $d['ctr_clicks'], $d['views'] ) );
		}
		return implode( "\n", $lines );
	}

	/**
	 * Clicks day by day (pure apart from translation and dates; unit-tested):
	 * one line, its last stretch dashed when it ends today (still under way);
	 * a tooltip a day with its clicks, views and click-through rate; every
	 * day's figures in a table beneath. Nothing under two days, or with no
	 * click at all.
	 *
	 * @param array<string,array{clicks:int,ctr_clicks:int,views:int,samples:int}> $days  Y-m-d => figures, every day, oldest first.
	 * @param string                                                                $today Y-m-d.
	 * @param string|null                                                           $since The first day with figures, when the range starts before it.
	 */
	public static function dailyChart( array $days, string $today, ?string $since = null ): string {
		$count = count( $days );
		$max   = $count > 0 ? (int) max( array_column( $days, 'clicks' ) ) : 0;
		if ( $count < 2 || $max < 1 ) {
			return '';
		}
		[ $top, $step ] = self::countScale( $max );
		$x              = static fn( int $i ): float => $i * self::PLOT_W / ( $count - 1 );
		$y              = static fn( int $v ): float => self::PLOT_H * ( 1 - $v / $top );
		$num            = static fn( float $v ): string => (string) round( $v, 1 );
		$keys           = array_keys( $days );
		$sofar          = $keys[ $count - 1 ] === $today;
		$points         = [];
		foreach ( $keys as $i => $day ) {
			$points[] = $num( $x( $i ) ) . ' ' . $num( $y( $days[ $day ]['clicks'] ) );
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
				. '<title>' . esc_html( self::dayTip( (string) $day, $days[ $day ], $today ) ) . '</title></g>';
		}
		$svg .= '</svg>';

		$ticks = '';
		for ( $v = $top; $v >= 0; $v -= $step ) {
			$ticks .= '<span style="top:' . $num( $y( $v ) - 8 ) . 'px">' . esc_html( number_format_i18n( $v ) ) . '</span>';
		}

		// The dates under the plot: the first, the last and (from five days) the middle one.
		$dates = '<span class="pa-trend__x0">' . esc_html( AdBlockReport::shortDay( (string) $keys[0] ) ) . '</span>';
		if ( $count >= 5 ) {
			$mid    = intdiv( $count - 1, 2 );
			$dates .= '<span class="pa-trend__xm" style="left:' . $num( $mid / ( $count - 1 ) * 100 ) . '%">' . esc_html( AdBlockReport::shortDay( (string) $keys[ $mid ] ) ) . '</span>';
		}
		$dates .= '<span class="pa-trend__x1">' . esc_html( AdBlockReport::shortDay( (string) $keys[ $count - 1 ] ) ) . '</span>';

		$html = '<figure class="pa-trend pa-trend--one"><figcaption class="pa-trend__title">' . esc_html__( 'Clicks per day', 'precision-analytics' )
			. '<span class="screen-reader-text"> ' . esc_html(
				sprintf(
					/* translators: 1: first day, 2: last day. */
					__( '(%1$s – %2$s). Every day\'s figures are in the table below the chart.', 'precision-analytics' ),
					AdBlockReport::dayLabel( (string) $keys[0] ),
					AdBlockReport::dayLabel( (string) $keys[ $count - 1 ] )
				)
			) . '</span></figcaption>'
			. '<div class="pa-trend__chart" aria-hidden="true">'
			. '<div class="pa-trend__y">' . $ticks . '</div>'
			. '<div class="pa-trend__plot">' . $svg . '</div>'
			. '<div class="pa-trend__x">' . $dates . '</div>'
			. '</div>';

		$note = __( 'Hover a day for its figures.', 'precision-analytics' );
		if ( $sofar ) {
			$note .= ' ' . __( 'The dashed end is today, still under way.', 'precision-analytics' );
		}
		if ( null !== $since ) {
			/* translators: %s: a date. */
			$note .= ' ' . sprintf( __( 'The chart starts on %s, the first day with figures.', 'precision-analytics' ), AdBlockReport::dayLabel( $since ) );
		}
		$html .= '<p class="description">' . esc_html( $note ) . '</p>';

		// The same figures as a table: the chart's text twin.
		$rows = '';
		foreach ( $days as $day => $d ) {
			$rows .= '<tr><th scope="row">' . esc_html( self::dayName( (string) $day, $today ) ) . '</th>'
				. '<td class="num">' . esc_html( number_format_i18n( $d['clicks'] ) ) . '</td>'
				. '<td class="num">' . esc_html( self::viewsLabel( $d['views'], $d['samples'] ) ) . '</td>'
				. '<td class="num">' . esc_html( self::ctrLabel( $d['ctr_clicks'], $d['views'] ) ) . '</td></tr>';
		}
		return $html . '<details class="pa-trend__table"><summary>' . esc_html__( 'Every day\'s figures', 'precision-analytics' ) . '</summary>'
			. '<div class="pa-table-wrap"><table class="pa-table"><thead><tr><th scope="col">' . esc_html__( 'Day', 'precision-analytics' ) . '</th>'
			. '<th scope="col" class="num">' . esc_html__( 'Clicks', 'precision-analytics' ) . '</th>'
			. '<th scope="col" class="num">' . esc_html__( 'Views', 'precision-analytics' ) . '</th>'
			. '<th scope="col" class="num">' . esc_html__( 'Click-through rate', 'precision-analytics' ) . '</th></tr></thead>'
			. '<tbody>' . $rows . '</tbody></table></div></details></figure>';
	}

	private static function ctrLabel( int $clicks, int $views ): string {
		$ctr = self::ctr( $clicks, $views );
		return null === $ctr ? '—' : number_format_i18n( $ctr, $ctr < 10 ? 2 : 1 ) . '%';
	}

	/** "≈1,230" for a sampled estimate, "1,230" when every view was counted. */
	private static function viewsLabel( int $views, int $samples ): string {
		if ( $views < 1 ) {
			return '—';
		}
		return ( $samples < $views ? '≈' : '' ) . number_format_i18n( $views );
	}

	private static function viewsTitle( int $views, int $samples ): string {
		$error = self::viewError( $views, $samples );
		if ( null === $error ) {
			return __( 'No views counted in this range.', 'precision-analytics' );
		}
		if ( $error <= 0.0 ) {
			return __( 'Every view counted.', 'precision-analytics' );
		}
		return sprintf(
			/* translators: 1: number of sampled views, 2: typical error in percent. */
			__( 'Estimated from %1$s sampled views; typically within ±%2$s%%.', 'precision-analytics' ),
			number_format_i18n( $samples ),
			number_format_i18n( 100 * $error, 1 )
		);
	}

	public function handleCsv(): void {
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( '-1', '', [ 'response' => 403 ] );
		}
		check_admin_referer( 'precision_analytics_clicks_csv' );

		$range = self::range(
			[
				'range' => 'custom',
				'from'  => isset( $_GET['from'] ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : '',
				'to'    => isset( $_GET['to'] ) ? sanitize_text_field( wp_unslash( $_GET['to'] ) ) : '',
			],
			wp_date( 'Y-m-d' )
		);
		$posts = isset( $_GET['level'] ) && 'posts' === sanitize_key( wp_unslash( $_GET['level'] ) );
		$this->repairTables();
		$ready = Store::exists();

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . ( $posts ? 'post-clicks-' : 'link-clicks-' ) . $range['from'] . '-to-' . $range['to'] . '.csv"' );

		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( $posts ) {
			// Daily per post. "views" is the estimate; "views_sampled" how many
			// view beacons it rests on (equal = every view counted).
			self::csvRow( $out, [ 'date', 'post_id', 'post_title', 'author', 'views', 'views_sampled', 'clicks', 'ctr_percent' ] );
			foreach ( $ready ? Store::dailyPosts( $range['from'], $range['to'] ) : [] as $r ) {
				$ctr = self::ctr( $r['clicks'], $r['views'] );
				self::csvRow( $out, array_merge( [ $r['day'], $r['post_id'] ], self::postLabels( $r['post_id'] ), [ $r['views'], $r['samples'], $r['clicks'], null === $ctr ? '' : round( $ctr, 2 ) ] ) );
			}
		} else {
			self::csvRow( $out, [ 'date', 'post_id', 'post_title', 'author', 'url', 'domain', 'clicks' ] );
			foreach ( $ready ? Store::rows( $range['from'], $range['to'] ) : [] as $r ) {
				self::csvRow( $out, array_merge( [ $r['day'], $r['post_id'] ], self::postLabels( $r['post_id'] ), [ $r['url'], $r['domain'], $r['clicks'] ] ) );
			}
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}

	/** @param resource $out */
	private static function csvRow( $out, array $cells ): void {
		// Explicit escape '' = RFC 4180 output, and avoids PHP 8.4+'s deprecation of the implicit default.
		fputcsv( $out, array_map( [ self::class, 'csvCell' ], $cells ), ',', '"', '' );
	}

	/** @return array{0:string,1:string} [title, author], memoized per export. */
	private static function postLabels( int $post_id ): array {
		static $cache = [];
		if ( ! isset( $cache[ $post_id ] ) ) {
			$post              = get_post( $post_id );
			$cache[ $post_id ] = $post
				? [ html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' ), Explorer::authorName( $post ) ]
				: [ '', '' ];
		}
		return $cache[ $post_id ];
	}

	/**
	 * Neutralise spreadsheet formula injection: a cell an editor controls
	 * (titles, URLs) that starts with = + - @ or a tab/CR is prefixed with a
	 * quote so Excel/Sheets show it as text instead of evaluating it.
	 */
	public static function csvCell( mixed $value ): mixed {
		if ( is_string( $value ) && '' !== $value && str_contains( "=+-@\t\r", $value[0] ) ) {
			return "'" . $value;
		}
		return $value;
	}
}
