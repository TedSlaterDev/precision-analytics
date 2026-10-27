<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Reporting;

use OrchardGrove\PrecisionAnalytics\Clicks\ReportPage as ClicksReport;
use OrchardGrove\PrecisionAnalytics\ModuleInterface;
use OrchardGrove\PrecisionAnalytics\Settings\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Wires up the reporting layer: the sync cron, the consumers that read its
 * cache (dashboard widget, shortcode, block), and in wp-admin the Reports page
 * and the authors' numbers (Explorer's short-lived, on-demand queries).
 */
final class Reporting implements ModuleInterface {

	private Sync $sync;
	private Reports $reports;

	public function __construct( private Options $options ) {
		$this->sync    = new Sync( $options );
		$this->reports = new Reports( $options );
	}

	public function register(): void {
		$this->sync->register();

		( new Shortcode( $this->options, $this->reports ) )->register();
		( new Block( $this->options, $this->reports ) )->register();

		// A half-copied plugin folder (an SFTP upload in progress) skips Reports
		// instead of breaking every wp-admin request.
		if ( is_admin() && class_exists( ReportsPage::class ) && class_exists( Explorer::class ) && class_exists( AuthorViews::class ) && class_exists( ClicksReport::class ) ) {
			$explorer = new Explorer( $this->options, $this->reports );
			( new ReportsPage( $this->options, $this->reports, $explorer, new ClicksReport( $this->options ) ) )->register();
			( new Widget( $this->options, $this->reports ) )->register();
			( new AuthorViews( $this->options, $this->reports, $explorer ) )->register();
		}
	}

	public function reports(): Reports {
		return $this->reports;
	}
}
