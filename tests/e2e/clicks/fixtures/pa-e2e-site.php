<?php
/**
 * Plugin Name: PA Clicks E2E fixtures
 * Description: Stand-ins for what a real news site adds around post content —
 * share bars and widget links on both sides of Precision Analytics' filter,
 * a sidebar ad, a shortcode button and a dynamic block whose URL lives only
 * in block-comment JSON. Plus a token login for the throwaway admin.
 * Copied into mu-plugins by setup.sh; never shipped.
 */

// Share bar BEFORE the marker (priority 20) and a widget AFTER it (1000).
// Neither URL is in any post's saved content, so neither may be marked.
add_filter(
	'the_content',
	static function ( $html ) {
		return $html . '<div class="e2e-share-early">'
			. '<a href="https://www.facebook.com/sharer/sharer.php?u=x">Share</a> '
			. '<a href="https://www.amazon.com/dp/B0SHAREBAR">Share-bar shop</a></div>';
	},
	20
);
add_filter(
	'the_content',
	static function ( $html ) {
		return $html . '<div class="e2e-widget-late"><a href="https://recs.example.net/widget?p=1">Recommended</a></div>';
	},
	1000
);

// A sidebar/footer ad pointing at a URL the promoted post DOES contain:
// outside the_content, so it must stay unmarked.
add_action(
	'wp_footer',
	static function () {
		echo '<aside class="e2e-footer-ad"><a href="https://www.amazon.com/dp/B0TEST1234?tag=tgp-20&amp;linkCode=ll1">Footer ad</a></aside>';
	},
	5
);

add_shortcode(
	'pa_e2e_button',
	static function ( $atts ) {
		$atts = shortcode_atts( [ 'url' => '' ], $atts );
		return '<a class="e2e-sc-button" href="' . esc_url( $atts['url'] ) . '">Shortcode offer</a>';
	}
);

add_action(
	'init',
	static function () {
		register_block_type(
			'pa-e2e/cta',
			[
				'attributes'      => [ 'url' => [ 'type' => 'string' ] ],
				'render_callback' => static function ( $attrs ) {
					return '<p><a class="e2e-block-cta" href="' . esc_url( $attrs['url'] ?? '' ) . '">Block offer</a></p>';
				},
			]
		);
	}
);

// Test switches, set by seed.php / checks.php through options.
add_filter(
	'precision_analytics/clicks_limits',
	static function ( $limits ) {
		$override = get_option( 'pa_e2e_limits' );
		return is_array( $override ) ? array_merge( $limits, $override ) : $limits;
	}
);
// Every request here comes from 127.0.0.1, which the plugin rightly treats as
// a proxy address; pa_e2e_client_ip stands in for a real visitor's public one.
add_filter(
	'precision_analytics/client_ip',
	static function ( $ip ) {
		$override = (string) get_option( 'pa_e2e_client_ip', '' );
		return '' === $override ? $ip : $override;
	}
);
add_filter(
	'precision_analytics/clicks_debug',
	static function ( $debug ) {
		$override = get_option( 'pa_e2e_debug', '' );
		return '' === $override ? $debug : (bool) $override;
	}
);

// With pa_e2e_ad_line on: an ad plugin's block with a [pa_trending] line
// after the article text, and an SEO plugin making the description, social
// tags and schema from the excerpt — three more runs of the_content in <head>.
add_filter(
	'the_content',
	static function ( $html ) {
		return get_option( 'pa_e2e_ad_line' ) ? $html . '<p>' . do_shortcode( '[pa_trending window="3h" published="1" layout="plain" utm_source="e2e_trending"]' ) . '</p>' : $html;
	},
	30
);
add_action(
	'wp_head',
	static function () {
		if ( ! get_option( 'pa_e2e_ad_line' ) || ! is_singular() ) {
			return;
		}
		foreach ( [ 'description', 'social', 'schema' ] as $use ) {
			echo '<meta name="e2e-excerpt-' . esc_attr( $use ) . '" content="' . esc_attr( get_the_excerpt( get_queried_object() ) ) . '">' . "\n";
		}
	}
);

// /?pa_e2e_login=<token from <scratch>/login-token> logs in as the admin
// (or as &pa_e2e_user=<login>).
add_action(
	'init',
	static function () {
		if ( ! defined( 'PA_E2E_LOGIN_TOKEN' ) || ! isset( $_GET['pa_e2e_login'] ) ) {
			return;
		}
		if ( ! hash_equals( PA_E2E_LOGIN_TOKEN, (string) $_GET['pa_e2e_login'] ) ) {
			return;
		}
		$user = isset( $_GET['pa_e2e_user'] ) ? get_user_by( 'login', (string) $_GET['pa_e2e_user'] ) : false;
		wp_set_auth_cookie( $user ? $user->ID : 1 );
		wp_safe_redirect( admin_url( isset( $_GET['to'] ) ? (string) $_GET['to'] : '' ) );
		exit;
	},
	1
);
