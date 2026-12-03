<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics;

defined( 'ABSPATH' ) || exit;

/**
 * Precision Analytics' own look on its admin screens (Reports, Settings):
 * the "Orchard Signal" tree and the outlined wordmark as the heading, the
 * tagline and version, and the admin menu's icon. Colours are the brand's
 * forest #355E43, ink #263E2C, cream #F8F3E9 and apricot #D99A47 (as an
 * accent only; assets/admin/admin.css). What readers see — the reader box,
 * the popular-posts block, the widget — keeps the site's own colours.
 */
final class Brand {

	/**
	 * The tree's four shapes on a 400 × 400 grid, back to front: the tall
	 * canopy (forest), the middle one (sage), the small one (apricot), the
	 * trunk (bark).
	 */
	private const TREE = [
		'#355E43' => 'M116 124c7-50 61-82 112-82 84 0 145 69 145 150 0 53-22 85-60 85-14-53-32-96-65-124-37-39-85-62-132-29',
		'#91A87B' => 'M55 213c17-53 64-80 115-80 65 0 108 56 128 144l-48-2c-42-1-48-22-67-43-35-42-81-48-128-19',
		'#D99A47' => 'M20 302c6-41 42-84 90-86 37-2 64 16 80 42-32 2-48 20-73 30-28 11-48-13-97 14',
		'#695032' => 'M167 281c25-18 45-7 53 17 11-13 28-14 50-12-30 17-38 40 5 66q-54-9-128 2c31-17 47-40 36-60q-6-9-16-13',
	];

	/**
	 * The tree drawn for small sizes (the brand kit's 16 px master: fuller
	 * canopies, a broader trunk), for the admin menu at 20 px.
	 */
	private const TREE_SMALL = [
		'M114 122c7-51 60-86 114-86 85 0 150 71 150 156 0 58-26 89-60 89-18-61-35-102-68-131-40-38-87-59-136-28',
		'M51 217c18-55 66-83 117-83 64 0 110 56 128 144l-46-2c-40 0-48-21-67-41-37-41-84-45-132-18',
		'M17 307c6-43 44-84 93-86 37-2 61 14 76 39-29 4-45 23-71 32-27 9-50-11-98 15',
		'M168 294q38-17 54 16 20-16 47-10-41 27 4 60H148c37-18 45-44 20-66',
	];

	/** The wordmark (assets/admin/wordmark.svg): its viewBox, for the <img>'s size. */
	private const WORDMARK_W = 1248.8;
	private const WORDMARK_H = 156.1;

	/**
	 * The admin menu's icon: the small tree in the menu's grey; WordPress
	 * repaints the fill for each admin colour scheme and on hover.
	 */
	public static function menuIcon(): string {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 400 400">';
		foreach ( self::TREE_SMALL as $d ) {
			$svg .= '<path fill="#a7aaad" d="' . $d . '"/>';
		}
		$svg .= '</svg>';
		return 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- how WordPress takes an SVG menu icon.
	}

	/** The tree in colour (decorative: the heading beside it names the plugin). */
	public static function tree( int $size ): string {
		$svg = '<svg viewBox="0 0 400 400" width="' . $size . '" height="' . $size . '" aria-hidden="true" focusable="false">';
		foreach ( self::TREE as $fill => $d ) {
			$svg .= '<path fill="' . $fill . '" d="' . $d . '"/>';
		}
		return $svg . '</svg>';
	}

	/**
	 * The top of a screen, in place of its <h1>: the tree, then the wordmark
	 * and the screen's name as the heading ("Precision Analytics Reports"),
	 * the tagline under them, the version on the right.
	 */
	public static function header( string $screen, string $tagline ): void {
		$height = 30;
		$width  = (int) round( $height * self::WORDMARK_W / self::WORDMARK_H );
		?>
		<div class="pa-header">
			<div class="pa-brand">
				<span class="pa-mark"><?php echo self::tree( 46 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup built from constants. ?></span>
				<div class="pa-brand-text">
					<h1 class="pa-wordmark"><img src="<?php echo esc_url( PRECISION_ANALYTICS_URL . 'assets/admin/wordmark.svg?ver=' . PRECISION_ANALYTICS_VERSION ); ?>" width="<?php echo (int) $width; ?>" height="<?php echo (int) $height; ?>" alt="<?php esc_attr_e( 'Precision Analytics', 'precision-analytics' ); ?>"> <span class="pa-screen"><?php echo esc_html( $screen ); ?></span></h1>
					<p class="pa-tagline"><?php echo esc_html( $tagline ); ?></p>
				</div>
			</div>
			<span class="pa-version">v<?php echo esc_html( PRECISION_ANALYTICS_VERSION ); ?></span>
		</div>
		<hr class="wp-header-end" />
		<?php
	}
}
