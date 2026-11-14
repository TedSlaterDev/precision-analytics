<?php
/**
 * Prints the site view counter's inline script with the ad-block checks on,
 * exactly as Counter::script() builds it, for filterlists.py to test against
 * the filter lists' anti-adblock rules. No WordPress needed.
 *
 *   php tests/e2e/adblock/print-counter-script.php [cookie]
 */

define( 'ABSPATH', __DIR__ . '/' );

function wp_json_encode( $value ) {
	return json_encode( $value );
}

function apply_filters( $hook, $value ) {
	return $value;
}

$src = dirname( __DIR__, 3 ) . '/src';
require $src . '/ModuleInterface.php';
require $src . '/Counter/AdBlock.php';
require $src . '/Counter/Counter.php';

use OrchardGrove\PrecisionAnalytics\Counter\AdBlock;
use OrchardGrove\PrecisionAnalytics\Counter\Counter;

echo Counter::script(
	'https://www.example.com/wp-json/precision-analytics/v1/c',
	1234,
	100,
	[
		'probe'  => AdBlock::probeUrl(),
		'probe2' => AdBlock::probe2Url(),
		'cookie' => $argv[1] ?? 'member=1',
	]
);
