<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Reporting;

use OrchardGrove\PrecisionAnalytics\ModuleInterface;
use OrchardGrove\PrecisionAnalytics\Settings\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Dashboard widget for editors and up: the Reports page's Live panel — active
 * users in the last 30 minutes, the pages being read now, devices and
 * countries. It loads after the dashboard does and refreshes every minute
 * while it is on screen (viewers share Explorer's one-minute Live copy).
 */
final class Widget implements ModuleInterface {

	public function __construct(
		private Options $options,
		private Reports $reports
	) {}

	public function register(): void {
		if ( ! $this->options->bool( 'reporting.widget_enabled' ) ) {
			return;
		}
		add_action( 'wp_dashboard_setup', [ $this, 'add' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'assets' ] );
	}

	public function add(): void {
		if ( ! $this->visible() ) {
			return;
		}
		wp_add_dashboard_widget(
			'precision_analytics_widget',
			__( 'Precision Analytics — Live', 'precision-analytics' ),
			[ $this, 'render' ]
		);
	}

	public function assets( string $hook ): void {
		if ( 'index.php' === $hook && $this->visible() ) {
			wp_enqueue_style( 'precision-analytics-admin', PRECISION_ANALYTICS_URL . 'assets/admin/admin.css', [], PRECISION_ANALYTICS_VERSION );
		}
	}

	/**
	 * Editors and up see it once GA4 is connected; before that, only
	 * administrators (who can connect it) get the prompt.
	 */
	private function visible(): bool {
		return current_user_can( ReportsPage::capability() ) && ( $this->reports->isConfigured() || current_user_can( 'manage_options' ) );
	}

	public function render(): void {
		if ( ! $this->reports->isConfigured() ) {
			if ( ! current_user_can( 'manage_options' ) ) {
				echo '<p>' . esc_html__( 'Google Analytics isn\'t connected yet.', 'precision-analytics' ) . '</p>';
				return;
			}
			$url = admin_url( 'admin.php?page=precision-analytics&tab=reporting' );
			printf(
				'<p>%s</p>',
				wp_kses_post(
					sprintf(
						/* translators: %s: settings page URL. */
						__( 'Connect a GA4 property in <a href="%s">Precision Analytics → Reporting</a> to see data here.', 'precision-analytics' ),
						esc_url( $url )
					)
				)
			);
			return;
		}
		echo '<p id="pa-live-widget-status" class="pa-live-status pa-warn" role="status"></p><div id="pa-live-widget" class="pa-live-widget"><p class="description">' . esc_html__( 'Loading…', 'precision-analytics' ) . '</p></div>';
		ReportsPage::liveScript( 'pa-live-widget', true, true );
	}
}
