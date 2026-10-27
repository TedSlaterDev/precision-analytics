<?php
/**
 * Seed the Clicks E2E site (wp eval-file). Prints fixtures as JSON.
 *
 * wp_insert_post() unslashes its input, so every array is wp_slash()ed —
 * otherwise block JSON like \u0026 loses its backslash.
 *
 * Posts are inserted AS their authors, so kses treats them exactly as it
 * would a real author saving in wp-admin (entity normalization, block
 * attribute filtering) — the stored forms the matcher must cope with.
 */

$home = untrailingslashit( home_url() );

$author_id = wp_insert_user(
	[
		'user_login'    => 'promotedpost',
		'user_nicename' => 'promotedpost',
		'display_name'  => 'Promoted Post',
		'user_email'    => 'promoted@example.test',
		'user_pass'     => wp_generate_password( 24 ),
		'role'          => 'author',
	]
);
if ( is_wp_error( $author_id ) ) {
	fwrite( STDERR, $author_id->get_error_message() );
	exit( 1 );
}

$urls = [
	'amazon'     => 'https://www.amazon.com/dp/B0TEST1234?tag=tgp-20&linkCode=ll1',
	'goldco'     => 'https://goldco.example.com/offer?utm_source=tgp&utm_medium=promoted',
	'image'      => 'https://www.amazon.com/dp/B0IMG00001',
	'item123'    => 'https://shop.example.com/item?id=123',
	'shortcode'  => 'https://track.example.net/click?id=987&sub=tgp',
	'block'      => 'https://deals.example.org/x?a=1&b=2&ref=tgp--promo',
	'tweet'      => 'https://twitter.com/intent/tweet?text=hi',
	'internal'   => $home . '/about/',
	'sharebar'   => 'https://www.amazon.com/dp/B0SHAREBAR',
	'widget'     => 'https://recs.example.net/widget?p=1',
	'facebook'   => 'https://www.facebook.com/sharer/sharer.php?u=x',
	'other'      => 'https://www.amazon.com/dp/B0OTHER000',
	'tagged'     => 'https://partner.example.com/deal?id=5',
	'draft'      => 'https://draft.example.com/x',
];

$block = serialize_block(
	[
		'blockName'    => 'pa-e2e/cta',
		'attrs'        => [ 'url' => $urls['block'] ],
		'innerBlocks'  => [],
		'innerHTML'    => '',
		'innerContent' => [],
	]
);

$promoted_content = <<<HTML
<!-- wp:paragraph -->
<p>Lead with an <a href="https://www.amazon.com/dp/B0TEST1234?tag=tgp-20&amp;linkCode=ll1">affiliate link</a> and a <a href="{$urls['goldco']}" target="_blank" rel="sponsored noopener">raw-ampersand offer</a>.</p>
<!-- /wp:paragraph -->

<!-- wp:paragraph -->
<p><a href="{$urls['image']}"><img src="/wp-includes/images/blank.gif" width="300" height="120" alt="Product photo" style="background:#ccc"></a></p>
<!-- /wp:paragraph -->

<!-- wp:paragraph -->
<p>Not tracked: <a href="{$urls['tweet']}">Tweet</a>, <a href="{$urls['internal']}">internal</a>, <a href="/about/">relative</a>, <a href="mailto:x@example.test">mail</a>.</p>
<!-- /wp:paragraph -->

<!-- wp:paragraph -->
<p>Item: <a href="{$urls['item123']}">item 123</a></p>
<!-- /wp:paragraph -->

<!-- wp:shortcode -->
[pa_e2e_button url="{$urls['shortcode']}"]
<!-- /wp:shortcode -->

{$block}
HTML;

wp_set_current_user( $author_id );
$promoted = wp_insert_post(
	wp_slash( [
		'post_title'   => 'Promoted: The Gold Kit Offer',
		'post_name'    => 'promoted-gold-kit',
		'post_content' => $promoted_content,
		'post_status'  => 'publish',
		'post_author'  => $author_id,
	] ),
	true
);
// 35 distinct affiliate links: enough to trip the 30-per-hour visitor cap.
$rate_links = '';
for ( $i = 1; $i <= 35; $i++ ) {
	$rate_links .= '<li><a href="https://rate.example.com/r/' . $i . '">offer ' . $i . '</a></li>';
}
$rate = wp_insert_post(
	wp_slash( [
		'post_title'   => 'Promoted: Thirty-five offers',
		'post_name'    => 'promoted-rate',
		'post_content' => '<ul>' . $rate_links . '</ul>',
		'post_status'  => 'publish',
		'post_author'  => $author_id,
	] ),
	true
);
// In scope but no outbound links: still counts views (a 0% CTR is a result).
$nolinks = wp_insert_post(
	wp_slash( [
		'post_title'   => 'Promoted: Words only',
		'post_name'    => 'promoted-no-links',
		'post_content' => '<p>No offers here, just <a href="/about/">an internal link</a>.</p>',
		'post_status'  => 'publish',
		'post_author'  => $author_id,
	] ),
	true
);
$draft = wp_insert_post(
	wp_slash( [
		'post_title'   => 'Promoted draft',
		'post_content' => '<p><a href="' . $urls['draft'] . '">draft offer</a></p>',
		'post_status'  => 'draft',
		'post_author'  => $author_id,
	] ),
	true
);

wp_set_current_user( 1 );
$regular = wp_insert_post(
	wp_slash( [
		'post_title'   => 'Regular news post',
		'post_name'    => 'regular-news',
		'post_content' => '<p>Reporting with a <a href="' . $urls['other'] . '">source link</a>.</p>',
		'post_status'  => 'publish',
		'post_author'  => 1,
	] ),
	true
);
$tagged = wp_insert_post(
	wp_slash( [
		'post_title'   => 'Tagged sponsor post',
		'post_name'    => 'tagged-sponsor',
		'post_content' => '<p>Partner <a href="' . esc_url( $urls['tagged'] ) . '">deal</a>.</p>',
		'post_status'  => 'publish',
		'post_author'  => 1,
		'tags_input'   => [ 'sponsored-deal' ],
	] ),
	true
);

foreach ( [ $promoted, $rate, $nolinks, $draft, $regular, $tagged ] as $id ) {
	if ( is_wp_error( $id ) ) {
		fwrite( STDERR, $id->get_error_message() );
		exit( 1 );
	}
}

// Settings exactly as the Clicks tab would store them (minus the table —
// enabling outside the settings screen is one of the paths under test).
$stored           = get_option( 'precision_analytics', [] );
$stored           = is_array( $stored ) ? $stored : [];
$stored['clicks'] = array_merge(
	$stored['clicks'] ?? [],
	[
		'enabled'         => true,
		'authors'         => 'promotedpost',
		'categories'      => '',
		'tags'            => 'sponsored-deal',
		'count_logged_in' => false,
		'view_sample'     => 1, // Every view, so counts are exact; checks.php changes it.
	]
);
update_option( 'precision_analytics', $stored, true );

// UTC+14: the site's date differs from the UTC date almost all day, so a
// write path that used gmdate() instead of wp_date() would be caught.
update_option( 'timezone_string', 'Pacific/Kiritimati' );

// Every request in this harness comes from 127.0.0.1, so the per-network
// caps would merge all the "visitors" the checks simulate with different
// user agents. Raise them here; checks.php lowers them to test the caps.
// (fixtures/pa-e2e-site.php feeds this option into the limits filter.)
update_option( 'pa_e2e_limits', [ 'net_link_clicks' => 100000, 'net_clicks' => 100000, 'net_views' => 100000 ] );
update_option( 'pa_e2e_client_ip', '203.0.113.50' ); // A public address, as on a real site (see the fixture).

echo wp_json_encode(
	[
		'home'     => $home,
		'author'   => $author_id,
		'posts'    => [
			'promoted' => [ 'id' => $promoted, 'url' => get_permalink( $promoted ) ],
			'rate'     => [ 'id' => $rate, 'url' => get_permalink( $rate ) ],
			'nolinks'  => [ 'id' => $nolinks, 'url' => get_permalink( $nolinks ) ],
			'draft'    => [ 'id' => $draft ],
			'regular'  => [ 'id' => $regular, 'url' => get_permalink( $regular ) ],
			'tagged'   => [ 'id' => $tagged, 'url' => get_permalink( $tagged ) ],
		],
		'urls'     => $urls,
		'stored'   => get_post_field( 'post_content', $promoted, 'raw' ),
		'endpoint' => rest_url( 'precision-analytics/v1/c' ),
	],
	JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
);
