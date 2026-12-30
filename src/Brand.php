<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics;

defined( 'ABSPATH' ) || exit;

/**
 * Precision Analytics' own look on its admin screens (Reports, Settings):
 * the ginkgo-leaf logo as the heading, the tagline and version, and the admin
 * menu's icon. Colours are the Day palette of the brand kit (0.11.9): ink
 * #193D37, accent #38624A, Paper #F9F6ED (assets/admin/admin.css). What
 * readers see (the reader box, the popular-posts block, the widget) keeps the
 * site's own colours.
 */
final class Brand {

	/** The kit's drawing for the admin menu at 20 px: three bold wedges on a 128 x 128 grid. */
	private const MENU_ICON = [
		'M5 50 Q7 29 25 23 L57 77Z M32 17 Q40 6 53 9 L61 76Z',
		'M66 78 L74 10 Q94 9 100 21 Q113 21 117 35 Q125 45 122 53Z',
		'M4 55 Q31 65 64 85 Q105 65 124 59 C120 84 68 75 61 120 H50 Q65 93 46 87 C26 80 7 80 4 55Z',
	];

	/** The logo (assets/admin/logo.svg, 962 x 130), for the <img>'s size. */
	private const LOGO_W = 296;
	private const LOGO_H = 40;

	/**
	 * The admin menu's icon, in the menu's grey; WordPress repaints the fill
	 * for each admin colour scheme and on hover.
	 */
	public static function menuIcon(): string {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 128 128">';
		foreach ( self::MENU_ICON as $d ) {
			$svg .= '<path fill="#a7aaad" fill-rule="evenodd" d="' . $d . '"/>';
		}
		$svg .= '</svg>';
		return 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- how WordPress takes an SVG menu icon.
	}

	/**
	 * The top of a screen, in place of its <h1>: the logo and the
	 * screen's name as the heading ("Precision Analytics Reports"), the tagline
	 * under them, the version on the right.
	 */
	public static function header( string $screen, string $tagline ): void {
		?>
		<div class="pa-header">
			<div class="pa-brand">
				<div class="pa-brand-text">
					<h1 class="pa-logo"><img src="<?php echo esc_url( PRECISION_ANALYTICS_URL . 'assets/admin/logo.svg?ver=' . PRECISION_ANALYTICS_VERSION ); ?>" width="<?php echo (int) self::LOGO_W; ?>" height="<?php echo (int) self::LOGO_H; ?>" alt="<?php esc_attr_e( 'Precision Analytics', 'precision-analytics' ); ?>"> <span class="pa-screen"><?php echo esc_html( $screen ); ?></span></h1>
					<p class="pa-tagline"><?php echo esc_html( $tagline ); ?></p>
				</div>
			</div>
			<span class="pa-version">v<?php echo esc_html( PRECISION_ANALYTICS_VERSION ); ?></span>
		</div>
		<hr class="wp-header-end" />
		<?php
	}
}
