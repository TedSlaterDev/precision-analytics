<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Typed accessor over the single autoloaded option row (`precision_analytics`).
 *
 * Stored values are deep-merged over defaults once and read by dotted path:
 *   $options->str( 'general.measurement_id' );
 *   $options->bool( 'attributes.author' );
 */
final class Options {

	public const OPTION = 'precision_analytics';

	private array $data;
	private ?array $merged = null;

	public function __construct() {
		$stored     = get_option( self::OPTION, [] );
		$this->data = is_array( $stored ) ? $stored : [];
	}

	public function defaults(): array {
		$defaults = [
			'general'    => [
				'measurement_id' => '',     // G-XXXXXXXXXX.
				'transport'      => 'gtag', // 'gtag' | 'gtm'.
				'gtm_id'         => '',     // GTM-XXXXXXX (transport = gtm).
				'debug_mode'     => false,  // Sends debug_mode → GA4 DebugView.
				'tag_path'       => '',     // Google tag gateway path (e.g. /metrics); '' = googletagmanager.com.
			],
			'attributes' => [
				// Which post/viewer facts to send as GA4 event parameters.
				'author'         => true,
				'post_type'      => true,
				'category'       => true,
				'tags'           => false,
				'post_id'        => true,
				'page_type'      => true,
				'logged_in'      => true,
				'user_role'      => false,
				'published_year' => false,
				// Optional per-attribute GA4 parameter-name overrides (key => name),
				// e.g. author => 'author' to keep a MonsterInsights dimension flowing.
				'params'         => [],
			],
			'sampling'   => [
				'enabled'           => false,           // Off = track every visitor.
				'rate'              => 100,             // Global send-rate (1–100).
				'exclude_logged_in' => false,
				'exclude_roles'     => [ 'administrator' ],
				'exclude_user_ids'  => '',              // Comma-separated IDs.
				'rules'             => '',              // One per line: attribute:value:rate.
			],
			'consent'    => [
				// Off by default: built for US sites/audiences, where GA4 should
				// collect from everyone. Turn on only for EEA/UK/CH visitors with
				// a consent banner. When on, "EEA only" keeps US visitors tracked.
				'enabled'           => false,           // Emit Consent Mode v2 defaults.
				'analytics_default' => 'denied',        // 'granted' | 'denied' (EEA default when on).
				'ad_default'        => 'denied',
				'eea_only'          => true,            // Restrict denied defaults to the EEA; grant elsewhere.
				'until_granted'     => false,           // Load Google's tag only once analytics consent is granted ("basic" mode).
				'url_passthrough'   => true,
				'wait_for_update'   => 500,             // ms before the tag gives up waiting.
			],
			'reporting'  => [
				'enabled'              => false,
				'property_id'          => '',                 // GA4 numeric property ID.
				'auth_method'          => 'service_account',  // 'service_account' | 'oauth'.
				'service_account_json' => '',                 // Or PA_GA4_SERVICE_ACCOUNT_JSON constant.
				'oauth_client_id'      => '',                 // Or PA_GA4_OAUTH_CLIENT_ID constant.
				'oauth_client_secret'  => '',                 // Or PA_GA4_OAUTH_CLIENT_SECRET constant.
				'sync_interval'        => 900,                // Seconds between cron syncs.
				'widget_enabled'       => true,
				'host_filter'          => true,                // Reports count only this site's hostname.
				'ai_also'              => '',                  // AI readers: more sources to count, one a line (and their subdomains).
				'ai_never'             => '',                  // AI readers: sources never to count, one a line.
			],
			'clicks'     => [
				// Outbound-click tracking for selected posts (the Clicks report).
				'enabled'         => false,
				'authors'         => '',  // User IDs, logins or nicenames, comma-separated.
				'categories'      => '',  // Category slugs, comma-separated.
				'tags'            => '',  // Tag slugs, comma-separated.
				'ignore_domains'  => "facebook.com\nx.com\ntwitter.com\ntruthsocial.com\ngettr.com\nt.me\ntelegram.me\nlinkedin.com\npinterest.com\nreddit.com\nwhatsapp.com\nwa.me",
				'count_logged_in' => false, // Staff clicks don't count by default.
				'view_sample'     => 10,    // Count 1 in N page views of tracked posts (0 = no views/CTR).
			],
			'counter'    => [
				// The site view counter: this site's own sampled count of post views.
				'enabled'        => false,
				'rate'           => 100,   // Count 1 in N views (1 = every view).
				'adblock'        => false, // Counted views also check for ad blocking (Reports → Ad blocking).
				'adblock_cookie' => '',    // …and whether the reader has this cookie (e.g. member=1), to compare.
			],
			'reader'     => [
				// Reader features: what's trending, from the site view counter.
				'enabled'            => false, // Master switch: nothing shows until it is on.
				'window_hours'       => 3,     // Trending = most views in the last N hours (1, 3, 6 or 24).
				'count'              => 5,     // At most this many stories trend.
				'floor_pct'          => 25,    // …each with at least this % of the top story's views.
				'max_age_days'       => 7,     // Only stories published within this many days.
				'exclude_authors'    => '',    // Usernames, slugs or IDs (e.g. sponsored posts).
				'exclude_categories' => '',    // Category slugs.
				'badge_single'       => true,  // TRENDING above the headline of a trending story.
				'badge_cards'        => true,  // pa_trending_badge() prints on post cards.
				'box_after_content'  => true,  // Trending Now box after the article text…
				'box_where'          => '',    // …or moved before | prepend | append | after the element below.
				'box_target'         => '',    // A CSS selector, e.g. #comments.
				'box_404'            => true,  // …and on the 404 page.
				'box_counts'         => false, // Show each story's view count in the boxes.
				'reading_enabled'    => false, // "1,200+ reading now" (Google's live report).
				'reading_min'        => 100,   // …only from this many readers up.
				'author_enabled'     => true,  // The author's most read this week, after the article…
				'author_where'       => '',    // …or moved before | prepend | append | after the element below.
				'author_target'      => '',    // A CSS selector, e.g. .author-box.
				'search_boost'       => false, // Trending matches first on search page 1.
				'live_refresh'       => true,  // Cached pages ask /now once a view for what's trending now (off: as rendered).
			],
			'events'     => [
				'enabled'        => false,
				'outbound_links' => true,
				'file_downloads' => true,
				'download_exts'  => 'pdf,doc,docx,xls,xlsx,ppt,pptx,zip,csv,mp3,mp4',
				'scroll_depth'   => false,
			],
			'advanced'   => [
				'delete_data_on_uninstall' => false,
			],
		];

		return apply_filters( 'precision_analytics/default_options', $defaults );
	}

	public function get( string $path, mixed $default = null ): mixed {
		$value = $this->merged();
		foreach ( explode( '.', $path ) as $segment ) {
			if ( is_array( $value ) && array_key_exists( $segment, $value ) ) {
				$value = $value[ $segment ];
			} else {
				return $default;
			}
		}
		return $value;
	}

	public function bool( string $path ): bool {
		return (bool) $this->get( $path, false );
	}

	public function str( string $path, string $default = '' ): string {
		$value = $this->get( $path, $default );
		return is_scalar( $value ) ? (string) $value : $default;
	}

	public function int( string $path, int $default = 0 ): int {
		return (int) $this->get( $path, $default );
	}

	public function arr( string $path ): array {
		$value = $this->get( $path, [] );
		return is_array( $value ) ? $value : [];
	}

	public function all(): array {
		return $this->merged();
	}

	public function raw(): array {
		return $this->data;
	}

	public function save( array $data ): void {
		$this->data   = $data;
		$this->merged = null;
		update_option( self::OPTION, $data, true );
	}

	public function seedDefaults(): void {
		if ( false === get_option( self::OPTION, false ) ) {
			add_option( self::OPTION, [], '', 'yes' );
		}
	}

	private function merged(): array {
		return $this->merged ??= self::deepMerge( $this->defaults(), $this->data );
	}

	private static function deepMerge( array $base, array $over ): array {
		foreach ( $over as $key => $value ) {
			if (
				is_array( $value )
				&& isset( $base[ $key ] )
				&& is_array( $base[ $key ] )
				&& self::isAssoc( $base[ $key ] )
			) {
				$base[ $key ] = self::deepMerge( $base[ $key ], $value );
			} else {
				$base[ $key ] = $value;
			}
		}
		return $base;
	}

	private static function isAssoc( array $array ): bool {
		if ( [] === $array ) {
			return true;
		}
		return array_keys( $array ) !== range( 0, count( $array ) - 1 );
	}
}
