<?php
/**
 * PHPUnit bootstrap. Tests use Brain Monkey to stub WordPress functions, so no
 * WordPress install is required — run with `composer install && composer test`.
 *
 * @package OrchardGrove\PrecisionAnalytics
 */

declare( strict_types=1 );

// Plugin source files guard on ABSPATH; define it so they load under PHPUnit.
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
if ( ! defined( 'PRECISION_ANALYTICS_VERSION' ) ) {
	define( 'PRECISION_ANALYTICS_VERSION', 'test' );
}

require dirname( __DIR__ ) . '/vendor/autoload.php';

// Minimal stubs for the WordPress classes used in type hints / instanceof.
if ( ! class_exists( 'WP_Post' ) ) {
	// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound
	class WP_Post {
		public int $ID              = 0;
		public string $post_type    = 'post';
		public int $post_author     = 0;
		public string $post_status  = 'publish';
		public string $post_content = '';
		public string $post_title   = '';
		public string $post_password = '';
		public string $post_date_gmt = '0000-00-00 00:00:00';

		/** @param array<string,mixed> $props */
		public function __construct( array $props = [] ) {
			foreach ( $props as $key => $value ) {
				$this->$key = $value;
			}
		}
	}
}

if ( ! class_exists( 'WP_Term' ) ) {
	// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound
	class WP_Term {
		public int $term_id    = 0;
		public string $name     = '';
		public string $taxonomy = 'category';
		public string $slug     = '';
	}
}

if ( ! class_exists( 'WP_User' ) ) {
	// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound
	class WP_User {
		public int $ID = 0;
		public string $display_name = '';
		/** @var string[] */
		public array $roles = [];
	}
}

if ( ! class_exists( 'WP_Error' ) ) {
	// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound
	class WP_Error {
		public function __construct(
			public string $code = '',
			public string $message = '',
			public mixed $data = ''
		) {}

		public function get_error_code(): string {
			return $this->code;
		}

		public function get_error_message(): string {
			return $this->message;
		}

		public function get_error_data(): mixed {
			return $this->data;
		}
	}
}

if ( ! class_exists( 'WP_REST_Request' ) ) {
	// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound
	class WP_REST_Request {
		/** @var array<string,string> */
		private array $headers = [];
		private string $body   = '';

		/** @var array<string,mixed> */
		private array $params = [];

		public function set_param( string $key, mixed $value ): void {
			$this->params[ $key ] = $value;
		}

		public function get_param( string $key ): mixed {
			return $this->params[ $key ] ?? null;
		}

		public function set_body( string $body ): void {
			$this->body = $body;
		}

		public function get_body(): string {
			return $this->body;
		}

		/** Header names normalised as core does: lowercase, '-' → '_'. */
		public function set_header( string $key, string $value ): void {
			$this->headers[ str_replace( '-', '_', strtolower( $key ) ) ] = $value;
		}

		public function get_header( string $key ): ?string {
			return $this->headers[ str_replace( '-', '_', strtolower( $key ) ) ] ?? null;
		}
	}
}

if ( ! class_exists( 'WP_REST_Response' ) ) {
	// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound
	class WP_REST_Response {
		/** @var array<string,string> */
		private array $headers = [];

		public function __construct( public mixed $data = null, public int $status = 200 ) {}

		public function header( string $key, string $value ): void {
			$this->headers[ $key ] = $value;
		}

		/** @return array<string,string> */
		public function get_headers(): array {
			return $this->headers;
		}
	}
}

if ( ! class_exists( 'WP_Query' ) ) {
	// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound
	class WP_Query {
		/** @var array<string,mixed> */
		public array $query = [];

		public bool $search = false;
		public bool $feed   = false;
		public bool $main   = false;

		/** @param array<string,mixed> $vars */
		public function __construct( public array $query_vars = [] ) {
			$this->query = $query_vars;
		}

		public function get( string $key, mixed $default = '' ): mixed {
			return array_key_exists( $key, $this->query_vars ) ? $this->query_vars[ $key ] : $default;
		}

		public function is_search(): bool {
			return $this->search;
		}

		public function is_feed(): bool {
			return $this->feed;
		}

		public function is_main_query(): bool {
			return $this->main;
		}
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( mixed $thing ): bool {
		return $thing instanceof WP_Error;
	}
}

if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( string $url, int $component = -1 ) {
		return parse_url( $url, $component );
	}
}

if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
	define( 'MINUTE_IN_SECONDS', 60 );
}

if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}
