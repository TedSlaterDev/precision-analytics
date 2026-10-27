<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Tests;

use RuntimeException;

/** Thrown by the wp_send_json_* / wp_safe_redirect stubs, which end the request in WordPress. */
final class RequestEnded extends RuntimeException {
	/** @param array<string,mixed> $data */
	public function __construct( public string $kind, public mixed $data = null, public ?int $status = null ) {
		parent::__construct( $kind );
	}
}
