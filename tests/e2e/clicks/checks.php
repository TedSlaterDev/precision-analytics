<?php
/**
 * HTTP-level checks for the Clicks E2E site (PHP 8.4+, for Dom\HTMLDocument).
 *
 *   php tests/e2e/clicks/checks.php <scratch-dir>
 *
 * Renders real pages, posts real beacons through WordPress's REST routing,
 * and reads the real wp_pa_clicks rows over the scratch socket. Run it once
 * on a fresh setup.sh site (it expects the clicks table NOT to exist yet —
 * the repair path is part of what it proves). Exits non-zero on any FAIL.
 */

$E  = $argv[1] ?? exit( "usage: checks.php <scratch-dir>\n" );
$fx = json_decode( (string) file_get_contents( "$E/fixtures.json" ), true ) ?: exit( "no fixtures.json\n" );

const UA    = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0.0.0 Safari/537.36';
const WPCLI = '/Applications/Local.app/Contents/Resources/extraResources/bin/wp-cli/wp-cli.phar';

$home  = $fx['home'];
$ep    = $fx['endpoint'];
$urls  = $fx['urls'];
$posts = $fx['posts'];
$fails = 0;

function ok( bool $cond, string $label, string $detail = '' ): void {
	global $fails;
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $label . ( $cond || '' === $detail ? '' : "  [$detail]" ) . "\n";
	$fails += $cond ? 0 : 1;
}

/** @return array{status:int, headers:array<string,string>, cookies:array<string,string>, body:string} */
function http( string $method, string $url, ?string $body = null, array $headers = [], ?string $ua = UA, array $cookies = [] ): array {
	$out = [ 'status' => 0, 'headers' => [], 'cookies' => [], 'body' => '' ];
	$ch  = curl_init( $url );
	$h   = $headers;
	if ( $cookies ) {
		$h[] = 'Cookie: ' . implode( '; ', array_map( static fn( $k, $v ) => "$k=$v", array_keys( $cookies ), $cookies ) );
	}
	curl_setopt_array(
		$ch,
		[
			CURLOPT_CUSTOMREQUEST  => $method,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_HTTPHEADER     => $h,
			CURLOPT_TIMEOUT        => 30,
			CURLOPT_HEADERFUNCTION => static function ( $ch, $line ) use ( &$out ) {
				if ( preg_match( '/^([^:]+):\s*(.*?)\s*$/', $line, $m ) ) {
					$name                    = strtolower( $m[1] );
					$out['headers'][ $name ] = $m[2];
					if ( 'set-cookie' === $name && preg_match( '/^([^=]+)=([^;]*)/', $m[2], $c ) && 'deleted' !== $c[2] ) {
						$out['cookies'][ $c[1] ] = $c[2];
					}
				}
				return strlen( $line );
			},
		]
	);
	if ( null !== $ua ) {
		curl_setopt( $ch, CURLOPT_USERAGENT, $ua );
	}
	if ( null !== $body ) {
		curl_setopt( $ch, CURLOPT_POSTFIELDS, $body );
	}
	$out['body']   = (string) curl_exec( $ch );
	$out['status'] = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
	return $out;
}

/**
 * Send a beacon exactly as the inline script does; returns the X-PA-Click
 * reason. $headers overrides the browser-like defaults (null drops one).
 *
 * @param array<string,?string> $headers
 */
function beacon( int $post, string $url, ?string $ua = UA, ?string $raw = null, array $headers = [] ): string {
	global $ep, $home;
	$body = $raw ?? json_encode( [ 'p' => $post, 'u' => $url, 'n' => bin2hex( random_bytes( 5 ) ) ], JSON_UNESCAPED_SLASHES );
	$set  = array_merge( [ 'Content-Type' => 'text/plain;charset=UTF-8', 'Origin' => $home, 'Referer' => $home . '/' ], $headers );
	$list = [];
	foreach ( array_filter( $set, static fn( $v ) => null !== $v ) as $name => $value ) {
		$list[] = "$name: $value";
	}
	$r = http( 'POST', $ep, $body, $list, $ua );
	return $r['headers']['x-pa-click'] ?? ( 'HTTP ' . $r['status'] );
}

/** A sampled view beacon from a page sampling 1 in $rate, as the inline script sends it. */
function view( int $post, ?string $ua = UA, int $rate = 1 ): string {
	return beacon( $post, '', $ua, json_encode( [ 'p' => $post, 'v' => 1, 'r' => $rate, 'n' => bin2hex( random_bytes( 5 ) ) ] ) );
}

/** Run PHP inside the scratch WordPress (WP-CLI eval); returns its output. */
function wp_eval( string $code ): string {
	global $E;
	exec( escapeshellarg( PHP_BINARY ) . ' -d display_errors=stderr ' . escapeshellarg( WPCLI ) . ' --path=' . escapeshellarg( "$E/wp" ) . ' eval ' . escapeshellarg( $code ) . ' 2>/dev/null', $out, $rc );
	if ( 0 !== $rc ) {
		exit( "wp-cli eval failed ($rc)\n" );
	}
	return implode( "\n", $out );
}

/** Patch the stored clicks settings through WP-CLI (no settings screen involved). */
function set_clicks( array $patch ): void {
	wp_eval( '$o = get_option( "precision_analytics" ); $o["clicks"] = array_merge( $o["clicks"], ' . var_export( $patch, true ) . ' ); update_option( "precision_analytics", $o );' );
}

/** Set a test switch read by fixtures/pa-e2e-site.php. */
function set_option( string $name, mixed $value ): void {
	wp_eval( 'update_option( ' . var_export( $name, true ) . ', ' . var_export( $value, true ) . ' );' );
}

/** The per-network caps used by the harness unless a section lowers one. */
const HIGH_LIMITS = [ 'net_link_clicks' => 100000, 'net_clicks' => 100000, 'net_views' => 100000 ];

/** @return array<int, array{href:string, mark:?string, in:string}> Every <a>, with its mark and nearest classed ancestor. */
function anchors( string $html ): array {
	$doc = \Dom\HTMLDocument::createFromString( $html, LIBXML_NOERROR );
	$out = [];
	foreach ( $doc->querySelectorAll( 'a[href]' ) as $a ) {
		$in = '';
		for ( $n = $a->parentElement; $n && '' === $in; $n = $n->parentElement ) {
			$in = (string) $n->getAttribute( 'class' );
		}
		$out[] = [ 'href' => (string) $a->getAttribute( 'href' ), 'mark' => $a->getAttribute( 'data-pa-click' ), 'in' => $in ];
	}
	return $out;
}

function marked( string $html ): array {
	return array_values( array_filter( anchors( $html ), static fn( $a ) => null !== $a['mark'] ) );
}

function db(): mysqli {
	global $E;
	static $db;
	return $db ??= new mysqli( 'localhost', 'root', '', 'wp', 0, "$E/m.sock" );
}

function table_exists( string $table = 'wp_pa_clicks' ): bool {
	return (bool) db()->query( "SHOW TABLES LIKE '$table'" )->num_rows;
}

/** @return array<int,array{views:int,samples:int}> post_id => today's views row */
function views(): array {
	$out = [];
	if ( table_exists( 'wp_pa_views' ) ) {
		foreach ( db()->query( 'SELECT post_id, views, samples FROM wp_pa_views' ) as $row ) {
			$out[ (int) $row['post_id'] ] = [ 'views' => (int) $row['views'], 'samples' => (int) $row['samples'] ];
		}
	}
	return $out;
}

/** @return array<string,int> "post_id|url" => clicks */
function counts(): array {
	$out = [];
	if ( table_exists() ) {
		foreach ( db()->query( 'SELECT post_id, url, clicks FROM wp_pa_clicks' ) as $row ) {
			$out[ $row['post_id'] . '|' . $row['url'] ] = (int) $row['clicks'];
		}
	}
	return $out;
}

$pid = (int) $posts['promoted']['id'];
$tid = (int) $posts['tagged']['id'];
$rid = (int) $posts['rate']['id'];
$nid = (int) $posts['nolinks']['id'];

echo "== Rendering (logged out) ==\n";
$page = http( 'GET', $posts['promoted']['url'] );
ok( 200 === $page['status'], 'promoted post renders', (string) $page['status'] );
$want = [ 'amazon', 'goldco', 'image', 'item123', 'shortcode', 'block' ];
$got  = array_map( static fn( $a ) => $a['href'], marked( $page['body'] ) );
foreach ( $want as $key ) {
	ok( in_array( $urls[ $key ], $got, true ), "marked: $key" );
}
ok( count( $got ) === count( $want ), 'marked exactly ' . count( $want ) . ' anchors', implode( ' , ', $got ) );
ok( [] === array_filter( marked( $page['body'] ), static fn( $a ) => (string) $pid !== $a['mark'] ), "every mark carries post ID $pid" );
foreach ( [ 'tweet', 'internal', 'sharebar', 'facebook', 'widget' ] as $key ) {
	ok( ! in_array( $urls[ $key ], $got, true ), "not marked: $key" );
}
$footer = array_filter( anchors( $page['body'] ), static fn( $a ) => str_contains( $a['in'], 'e2e-footer-ad' ) );
ok( 1 === count( $footer ) && null === array_values( $footer )[0]['mark'], 'footer ad with an authored URL stays unmarked (outside the_content)' );
ok( 1 === substr_count( $page['body'], 'id="precision-analytics-clicks"' ), 'beacon script printed once' );
ok( str_contains( $page['body'], json_encode( $ep ) ), 'script targets the REST endpoint' );
ok( str_contains( $page['body'], 'var r=1,' ) && str_contains( $page['body'], "x({p:$pid,v:1,r:r})" ), 'script samples views for this post (1 in 1 here)' );

$page = http( 'GET', $posts['nolinks']['url'] );
ok( [] === marked( $page['body'] ) && str_contains( $page['body'], "x({p:$nid,v:1,r:r})" ), 'in-scope post with no outbound links: no marks, but views still counted' );

$page = http( 'GET', $posts['tagged']['url'] );
$m    = marked( $page['body'] );
ok( 1 === count( $m ) && $urls['tagged'] === $m[0]['href'] && (string) $tid === $m[0]['mark'], 'tag-scoped post: its partner link is marked' );

$page = http( 'GET', $posts['rate']['url'] );
ok( 35 === count( marked( $page['body'] ) ), '35-offer post: 35 links marked' );

foreach (
	[
		'regular (out-of-scope) post' => $posts['regular']['url'],
		'home page'                   => $home . '/',
		'feed'                        => $home . '/feed/',
		'REST post content'           => $home . '/wp-json/wp/v2/posts/' . $pid,
		'author archive'              => $home . '/author/promotedpost/',
	] as $label => $url
) {
	$r = http( 'GET', $url );
	ok( 200 === $r['status'] && ! str_contains( $r['body'], 'data-pa-click' ) && ! str_contains( $r['body'], 'precision-analytics-clicks' ), "$label: no marks, no script", (string) $r['status'] );
}

echo "== Logged in (staff are not counted by default) ==\n";
$token = trim( (string) file_get_contents( "$E/login-token" ) );
$login = http( 'GET', $home . '/?pa_e2e_login=' . $token );
$jar   = $login['cookies'];
ok( 302 === $login['status'] && count( $jar ) >= 2, 'token login set auth cookies' );
$page = http( 'GET', $posts['promoted']['url'], null, [], UA, $jar );
ok( str_contains( $page['body'], 'wp-admin-bar' ) && [] === marked( $page['body'] ), 'promoted post, logged in: no marks' );

echo "== Endpoint ==\n";
$probe = http( 'POST', $ep, '{"probe":1,"n":1}', [ 'Content-Type: text/plain', 'Origin: ' . $home ] );
ok( 200 === $probe['status'] && 'probe' === ( $probe['headers']['x-pa-click'] ?? '' ), 'probe → 200 probe' );
ok( '0' === ( $probe['headers']['x-accel-expires'] ?? '' ), 'X-Accel-Expires: 0' );
ok( str_contains( $probe['headers']['cache-control'] ?? '', 'no-store' ), 'Cache-Control: no-store' );
ok( '{"ok":true}' === $probe['body'], 'body never reveals the outcome' );
ok( 'direct' === ( $probe['headers']['x-pa-client'] ?? '' ), 'probe: visitors can be told apart (public address)', $probe['headers']['x-pa-client'] ?? '' );

ok( ! table_exists(), 'table absent before the first click (clicks enabled outside the settings screen)' );
$ua_a = UA . ' E2E-A';
ok( 'counted' === ( $r = beacon( $pid, $urls['amazon'], $ua_a ) ), 'first click counted — missing table repaired on the fly', $r );
ok( table_exists(), 'table now exists' );
ok( 'duplicate' === ( $r = beacon( $pid, $urls['amazon'], $ua_a ) ), 'same visitor, same link → duplicate', $r );
foreach ( [ 'goldco', 'image', 'item123', 'shortcode', 'block' ] as $key ) {
	ok( 'counted' === ( $r = beacon( $pid, $urls[ $key ], $ua_a ) ), "counted: $key", $r );
}
ok( 'counted' === ( $r = beacon( $pid, str_replace( '&', '&amp;', $urls['amazon'] ), UA . ' E2E-B' ) ), 'second visitor, entity-encoded href → counted', $r );
ok( 'counted' === ( $r = beacon( $tid, $urls['tagged'], $ua_a ) ), 'tag-scoped post → counted', $r );

ok( 'untracked-link' === ( $r = beacon( $pid, 'https://shop.example.com/item?id=12', $ua_a ) ), 'prefix of an authored URL → untracked-link', $r );
foreach ( [ 'sharebar', 'facebook', 'widget', 'tweet', 'internal' ] as $key ) {
	ok( 'untracked-link' === ( $r = beacon( $pid, $urls[ $key ], $ua_a ) ), "untracked-link: $key", $r );
}
ok( 'untracked-link' === ( $r = beacon( $pid, $urls['tagged'], $ua_a ) ), "another post's link → untracked-link", $r );
ok( 'out-of-scope' === ( $r = beacon( (int) $posts['regular']['id'], $urls['other'], $ua_a ) ), 'regular post → out-of-scope', $r );
ok( 'out-of-scope' === ( $r = beacon( (int) $posts['draft']['id'], $urls['draft'], $ua_a ) ), 'draft promoted post → out-of-scope', $r );
ok( 'no-post' === ( $r = beacon( 999999, $urls['amazon'], $ua_a ) ), 'unknown post → no-post', $r );
ok( 'invalid' === ( $r = beacon( 0, '', $ua_a, 'not json' ) ), 'garbage body → invalid', $r );
ok( 'invalid' === ( $r = beacon( 0, '', $ua_a, '{"p":' . $pid . '}' ) ), 'missing URL → invalid', $r );
foreach ( [ 'Googlebot' => 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', 'curl' => 'curl/8.7.1', 'HeadlessChrome' => str_replace( 'Chrome/', 'HeadlessChrome/', UA ), 'empty UA' => '' ] as $label => $ua ) {
	ok( 'bot' === ( $r = beacon( $pid, $urls['amazon'], $ua ) ), "$label → bot", $r );
}
$get = http( 'GET', $ep );
ok( 404 === $get['status'] || 405 === $get['status'], 'GET is not routed', (string) $get['status'] );

$ua_r  = UA . ' E2E-RATE';
$tally = [];
for ( $i = 1; $i <= 35; $i++ ) {
	$reason           = beacon( $rid, 'https://rate.example.com/r/' . $i, $ua_r );
	$tally[ $reason ] = ( $tally[ $reason ] ?? 0 ) + 1;
}
ok( 30 === ( $tally['counted'] ?? 0 ) && 5 === ( $tally['rate-limited'] ?? 0 ), 'one visitor: 30 counted, then rate-limited', json_encode( $tally ) );

echo "== Where beacons may come from ==\n";
ok( 'cross-origin' === ( $r = beacon( $tid, $urls['tagged'], UA . ' E2E-X1', null, [ 'Sec-Fetch-Site' => 'cross-site' ] ) ), 'Sec-Fetch-Site: cross-site → refused', $r );
ok( 'cross-origin' === ( $r = beacon( $tid, $urls['tagged'], UA . ' E2E-X2', null, [ 'Origin' => 'https://evil.example', 'Referer' => null ] ) ), 'another site\'s Origin → refused', $r );
ok( 'counted' === ( $r = beacon( $tid, $urls['tagged'], UA . ' E2E-NULL', null, [ 'Origin' => 'null', 'Referer' => null ] ) ), 'Origin: null (no-referrer page) → allowed', $r );

echo "== Per-network caps (a browser name is the client's to choose) ==\n";
set_option( 'pa_e2e_limits', [ 'net_link_clicks' => 3 ] + HIGH_LIMITS );
$tally = [];
for ( $i = 1; $i <= 5; $i++ ) {
	$reason           = beacon( $rid, 'https://rate.example.com/r/35', UA . ' E2E-ROT/' . $i );
	$tally[ $reason ] = ( $tally[ $reason ] ?? 0 ) + 1;
}
ok( 3 === ( $tally['counted'] ?? 0 ) && 2 === ( $tally['rate-limited'] ?? 0 ), 'five "different browsers" on one network clicking one link: 3 counted, then capped', json_encode( $tally ) );

echo "== Behind a proxy address (the server sees only 127.0.0.1) ==\n";
set_option( 'pa_e2e_client_ip', '' );
$probe = http( 'POST', $ep, '{"probe":1,"n":3}', [ 'Content-Type: text/plain', 'Origin: ' . $home ] );
ok( 'shared' === ( $probe['headers']['x-pa-client'] ?? '' ), 'probe says the address is shared', $probe['headers']['x-pa-client'] ?? '' );
$tally = [];
for ( $i = 1; $i <= 5; $i++ ) {
	$reason           = beacon( $rid, 'https://rate.example.com/r/34', UA . ' E2E-PROXY/' . $i );
	$tally[ $reason ] = ( $tally[ $reason ] ?? 0 ) + 1;
}
ok( 5 === ( $tally['counted'] ?? 0 ), 'five readers behind the proxy clicking one link: all counted (caps per visitor)', json_encode( $tally ) );
ok( 'duplicate' === ( $r = beacon( $rid, 'https://rate.example.com/r/34', UA . ' E2E-PROXY/1' ) ), '…and each still counts once', $r );
ok( 5 === ( counts()[ "$rid|https://rate.example.com/r/34" ] ?? 0 ), 'r/34 = 5 in the table' );
db()->query( "DELETE FROM wp_pa_clicks WHERE url = 'https://rate.example.com/r/34'" ); // Keep the totals below as they were.
set_option( 'pa_e2e_client_ip', '203.0.113.50' );
set_option( 'pa_e2e_limits', HIGH_LIMITS );

echo "== X-PA-Click outside debugging ==\n";
set_option( 'pa_e2e_debug', '0' );
ok( 'ok' === ( $r = beacon( $pid, 'https://evil.example/', UA . ' E2E-ND' ) ), 'a rejected click reads "ok"', $r );
$probe = http( 'POST', $ep, '{"probe":1,"n":2}', [ 'Content-Type: text/plain', 'Origin: ' . $home ] );
ok( 'probe' === ( $probe['headers']['x-pa-click'] ?? '' ), 'the probe still reads "probe"' );
set_option( 'pa_e2e_debug', '' );

echo "== Views (sampled) ==\n";
ok( table_exists( 'wp_pa_views' ), 'views table was created with the clicks table' );
set_option( 'pa_e2e_limits', [ 'net_views' => 5 ] + HIGH_LIMITS );
$tally = [];
for ( $i = 1; $i <= 7; $i++ ) {
	$reason           = view( $nid, UA . ' E2E-VROT/' . $i );
	$tally[ $reason ] = ( $tally[ $reason ] ?? 0 ) + 1;
}
ok( 5 === ( $tally['viewed'] ?? 0 ) && 2 === ( $tally['rate-limited'] ?? 0 ), 'view beacons are capped per network, whatever the browser', json_encode( $tally ) );
set_option( 'pa_e2e_limits', HIGH_LIMITS );
$ua_v = UA . ' E2E-V';
$got  = [ view( $pid, $ua_v ), view( $pid, $ua_v ), view( $pid, $ua_v ) ];
ok( [ 'viewed', 'viewed', 'viewed' ] === $got, 'three page views of the promoted post → three views (page views, not deduplicated)', implode( ',', $got ) );
ok( 'viewed' === ( $r = view( $nid, $ua_v ) ), 'no-links post view counted', $r );
ok( 'out-of-scope' === ( $r = view( (int) $posts['regular']['id'], $ua_v ) ), 'regular post view → out-of-scope', $r );
ok( 'out-of-scope' === ( $r = view( (int) $posts['draft']['id'], $ua_v ) ), 'draft view → out-of-scope', $r );
ok( 'no-post' === ( $r = view( 999999, $ua_v ) ), 'unknown post view → no-post', $r );
ok( 'bot' === ( $r = view( $pid, 'Mozilla/5.0 (compatible; bingbot/2.0)' ) ), 'bot view → bot', $r );
ok( 'invalid' === ( $r = beacon( 0, '', $ua_v, '{"v":1,"r":1}' ) ), 'view without a post → invalid', $r );
ok( 'invalid' === ( $r = beacon( 0, '', $ua_v, '{"p":' . $pid . ',"v":1}' ) ), 'view without the page\'s rate → invalid', $r );
ok( 'untracked-link' === ( $r = beacon( 0, '', $ua_v, '{"p":' . $pid . ',"v":1,"r":1,"u":"https://evil.example/"}' ) ), 'a URL makes it a click (and this one is rejected)', $r );

set_clicks( [ 'view_sample' => 10 ] );
ok( str_contains( http( 'GET', $posts['promoted']['url'] )['body'], 'var r=10,' ), 'pages now sample 1 in 10' );
ok( 'viewed' === ( $r = view( $pid, $ua_v, 10 ) ), 'a 1-in-10 page\'s view is accepted', $r );
ok( 'viewed' === ( $r = view( $pid, $ua_v, 1 ) ), 'a page cached at 1-in-1 still reports', $r );
ok( 'viewed' === ( $r = view( $pid, $ua_v, 1000 ) ), 'a client claiming 1-in-1000', $r );
$v = views();
ok( 24 === ( $v[ $pid ]['views'] ?? 0 ) && 6 === ( $v[ $pid ]['samples'] ?? 0 ), 'weights: 3×1 + 10 + 1 (stale page) + 10 (claim capped at the setting) = 24 from 6 beacons', json_encode( $v[ $pid ] ?? null ) );

set_clicks( [ 'view_sample' => 0 ] );
ok( 'views-off' === ( $r = view( $pid, $ua_v ) ), 'views off → views-off', $r );
$page = http( 'GET', $posts['promoted']['url'] );
ok( str_contains( $page['body'], 'precision-analytics-clicks' ) && ! str_contains( $page['body'], 'v:1' ), 'views off: click script stays, view code gone' );
ok( ! str_contains( http( 'GET', $posts['nolinks']['url'] )['body'], 'precision-analytics-clicks' ), 'views off: a post with no tracked links gets no script at all' );
set_clicks( [ 'view_sample' => 1 ] );

$v = views();
ok( 6 === ( $v[ $nid ]['views'] ?? 0 ) && 6 === ( $v[ $nid ]['samples'] ?? 0 ), 'no-links post: 5 + 1 views, every one counted', json_encode( $v[ $nid ] ?? null ) );
$with_views = array_keys( array_filter( $v, static fn( $row ) => $row['views'] > 0 ) );
sort( $with_views );
$expect = [ $pid, $nid ];
sort( $expect );
ok( $expect === $with_views, 'views only for the two posts that were viewed', json_encode( $v ) );
ok( [ 'views' => 0, 'samples' => 0 ] === ( $v[ $tid ] ?? null ) && [ 'views' => 0, 'samples' => 0 ] === ( $v[ $rid ] ?? null ), 'clicks marked their days as view-counting days (0/0 rows) for CTR', json_encode( $v ) );

echo "== Database ==\n";
$c = counts();
ok( 2 === ( $c[ "$pid|{$urls['amazon']}" ] ?? 0 ), 'amazon row = 2 (two visitors; duplicate not counted)', (string) ( $c[ "$pid|{$urls['amazon']}" ] ?? 'none' ) );
foreach ( [ 'goldco', 'image', 'item123', 'shortcode', 'block' ] as $key ) {
	ok( 1 === ( $c[ "$pid|{$urls[ $key ]}" ] ?? 0 ), "$key row = 1" );
}
ok( 2 === ( $c[ "$tid|{$urls['tagged']}" ] ?? 0 ), 'tagged row = 2 (incl. the Origin: null beacon)' );
ok( 31 === count( array_filter( array_keys( $c ), static fn( $k ) => str_starts_with( $k, "$rid|" ) ) ), '31 rate rows' );
ok( 3 === ( $c[ "$rid|https://rate.example.com/r/35" ] ?? 0 ), 'r/35 = 3 (the per-network cap)' );
ok( 38 === count( $c ) && 42 === array_sum( $c ), '38 rows, 42 clicks — nothing else written', count( $c ) . ' rows / ' . array_sum( $c ) );
$day   = db()->query( 'SELECT DISTINCT day, domain FROM wp_pa_clicks WHERE post_id = ' . $pid . " AND url LIKE 'https://www.amazon.com/dp/B0TEST%'" )->fetch_assoc();
$local = trim( wp_eval( 'echo wp_date( "Y-m-d" );' ) );
ok( $local === $day['day'] && 'amazon.com' === $day['domain'], "day is the SITE's date (UTC+14 here: $local, UTC " . gmdate( 'Y-m-d' ) . '), domain without www', json_encode( $day ) );
$ipcols = db()->query( "SHOW COLUMNS FROM wp_pa_clicks WHERE Field IN ('ip','ua','visitor')" )->num_rows;
ok( 0 === $ipcols, 'no visitor identity columns in the table' );

echo "== Admin report + CSV (as admin) ==\n";
$old    = http( 'GET', $home . '/wp-admin/admin.php?page=precision-analytics-clicks', null, [], UA, $jar );
ok( 302 === $old['status'] && str_contains( $old['headers']['location'] ?? '', 'page=precision-analytics-reports&tab=clicks' ), 'the old Clicks address redirects to Reports → Outgoing clicks', (string) $old['status'] );
$report = http( 'GET', $home . '/wp-admin/admin.php?page=precision-analytics-reports&tab=clicks', null, [], UA, $jar );
ok( 200 === $report['status'] && str_contains( $report['body'], 'Promoted: The Gold Kit Offer' ), 'report lists the promoted post', (string) $report['status'] );
ok( str_contains( $report['body'], 'deals.example.org' ) && str_contains( $report['body'], 'rate.example.com' ), 'report shows link URLs' );
ok( str_contains( $report['body'], 'click-through rate' ) && str_contains( $report['body'], 'Promoted: Words only' ), 'report shows views/CTR, including the post nobody clicked' );
ok( str_contains( $report['body'], '>≈30</strong>' ), 'total views ≈30 (24 + 6; "≈" because part of it is sampled)' );
$domains = http( 'GET', $home . '/wp-admin/admin.php?page=precision-analytics-reports&tab=clicks&view=domain', null, [], UA, $jar );
ok( 200 === $domains['status'] && str_contains( $domains['body'], 'amazon.com' ), 'by-domain view renders' );

preg_match( '/href="([^"]*action=precision_analytics_clicks_csv[^"]*level=posts[^"]*)"/', $report['body'], $posts_link );
ok( ! empty( $posts_link[1] ), 'posts CSV link present' );
if ( ! empty( $posts_link[1] ) ) {
	$posts_url = html_entity_decode( $posts_link[1] );
	$csv       = http( 'GET', str_starts_with( $posts_url, 'http' ) ? $posts_url : $home . $posts_url, null, [], UA, $jar );
	$lines     = array_values( array_filter( explode( "\n", trim( $csv['body'] ) ) ) );
	ok( 'date,post_id,post_title,author,views,views_sampled,clicks,ctr_percent' === ( $lines[0] ?? '' ), 'posts CSV header', $lines[0] ?? '' );
	ok( 5 === count( $lines ), 'posts CSV: 4 posts with views or clicks today', (string) count( $lines ) );
	$row = array_values( array_filter( $lines, static fn( $l ) => ( str_getcsv( $l, ',', '"', '' )[1] ?? '' ) === (string) $pid ) )[0] ?? '';
	ok( str_ends_with( $row, ',24,6,7,29.17' ), 'promoted post: 24 views (6 beacons), 7 clicks, CTR 29.17%', $row );
	$row = array_values( array_filter( $lines, static fn( $l ) => ( str_getcsv( $l, ',', '"', '' )[1] ?? '' ) === (string) $nid ) )[0] ?? '';
	ok( str_ends_with( $row, ',6,6,0,0' ), 'no-links post: 6 views, 0 clicks, CTR 0', $row );
	$row = array_values( array_filter( $lines, static fn( $l ) => ( str_getcsv( $l, ',', '"', '' )[1] ?? '' ) === (string) $tid ) )[0] ?? '';
	ok( str_ends_with( $row, ',0,0,2,' ), 'tagged post with clicks but no views: CTR left blank', $row );
}

preg_match( '/href="([^"]*action=precision_analytics_clicks_csv[^"]*level=links[^"]*)"/', $report['body'], $csv_link );
ok( ! empty( $csv_link[1] ), 'links CSV link present' );
if ( ! empty( $csv_link[1] ) ) {
	$csv_url = html_entity_decode( $csv_link[1] );
	$csv     = http( 'GET', str_starts_with( $csv_url, 'http' ) ? $csv_url : $home . $csv_url, null, [], UA, $jar );
	$lines   = array_values( array_filter( explode( "\n", trim( $csv['body'] ) ) ) );
	ok( str_contains( $csv['headers']['content-type'] ?? '', 'text/csv' ), 'CSV content-type', $csv['headers']['content-type'] ?? '' );
	ok( str_starts_with( $lines[0] ?? '', 'date,post_id,post_title,author,url,domain,clicks' ), 'CSV header row', $lines[0] ?? '' );
	ok( 39 === count( $lines ), 'links CSV has 38 data rows', (string) count( $lines ) );
	$noauth = http( 'GET', str_starts_with( $csv_url, 'http' ) ? $csv_url : $home . $csv_url );
	ok( ! str_contains( $noauth['body'], 'rate.example.com' ), 'CSV refused without a login' );
	$nononce = http( 'GET', preg_replace( '/_wpnonce=[^&]+/', '_wpnonce=bad', str_starts_with( $csv_url, 'http' ) ? $csv_url : $home . $csv_url ), null, [], UA, $jar );
	ok( ! str_contains( $nononce['body'], 'rate.example.com' ), 'CSV refused with a bad nonce' );
}
$settings = http( 'GET', $home . '/wp-admin/admin.php?page=precision-analytics&tab=clicks', null, [], UA, $jar );
ok( str_contains( $settings['body'], 'Promoted Post' ) && str_contains( $settings['body'], 'ID ' . $fx['author'] ), 'Clicks tab resolves the author scope', '' );

echo "== Site view counter ==\n";

/** A post's permalink, from WordPress itself. */
function get_permalink_of( int $id ): string {
	return wp_eval( 'echo get_permalink( ' . $id . ' );' );
}

/** A site view counter beacon from a page sampling 1 in $rate, as Counter::script() sends it. */
function count_view( int $post, ?string $ua = UA, int $rate = 1, array $headers = [] ): string {
	return beacon( $post, '', $ua, json_encode( [ 'p' => $post, 'pv' => 1, 'r' => $rate, 'n' => bin2hex( random_bytes( 5 ) ) ] ), $headers );
}

/** @return array<int,array{hour:int,views:int,samples:int}[]> post_id => its hourly rows */
function pageviews(): array {
	$out = [];
	if ( table_exists( 'wp_pa_pageviews' ) ) {
		foreach ( db()->query( 'SELECT post_id, hour, views, samples FROM wp_pa_pageviews ORDER BY post_id, hour' ) as $row ) {
			$out[ (int) $row['post_id'] ][] = [ 'hour' => (int) $row['hour'], 'views' => (int) $row['views'], 'samples' => (int) $row['samples'] ];
		}
	}
	return $out;
}

/** Save fields through the real settings form (options.php), as a tab's Save button does. */
function save_settings( string $tab, array $fields ): array {
	global $home, $jar;
	$page = http( 'GET', $home . '/wp-admin/admin.php?page=precision-analytics&tab=' . $tab, null, [], UA, $jar );
	preg_match( '/name=.option_page. value=.precision_analytics_group..*?name="_wpnonce" value="([^"]+)"/s', $page['body'], $n );
	$body = http_build_query(
		[
			'option_page'         => 'precision_analytics_group',
			'action'              => 'update',
			'_wpnonce'            => $n[1] ?? '',
			'_wp_http_referer'    => '/wp-admin/admin.php?page=precision-analytics&tab=' . $tab,
			'precision_analytics' => $fields,
		]
	);
	return http( 'POST', $home . '/wp-admin/options.php', $body, [ 'Content-Type: application/x-www-form-urlencoded' ], UA, $jar );
}

$did = (int) $posts['draft']['id'];
$page = http( 'GET', $posts['promoted']['url'] );
ok( ! str_contains( $page['body'], 'precision-analytics-counter' ), 'counter off (the default): no counter script' );
ok( 'disabled' === count_view( $pid ), 'counter off: its beacons are refused', count_view( $pid ) );
ok( ! table_exists( 'wp_pa_pageviews' ), 'counter off: no table yet' );

$before = wp_eval( 'echo wp_json_encode( get_option( "precision_analytics" )["clicks"] );' );
$saved  = save_settings( 'reporting', [ 'counter' => [ 'enabled' => '1' ] ] );
ok( 302 === $saved['status'] && str_contains( $saved['headers']['location'] ?? '', 'settings-updated=true' ), 'turning the counter on through Settings → Reporting saves', (string) $saved['status'] );
ok( table_exists( 'wp_pa_pageviews' ), 'saving it on creates the wp_pa_pageviews table' );
ok( 1 === db()->query( "SHOW COLUMNS FROM wp_pa_pageviews LIKE 'nets'" )->num_rows, '…with the column for distinct networks (schema 2)' );
ok( $before === wp_eval( 'echo wp_json_encode( get_option( "precision_analytics" )["clicks"] );' ), 'saving one tab leaves the other settings as they were' );
save_settings( 'reporting', [ 'counter' => [ 'enabled' => '1', 'rate' => '77' ] ] );
ok( '1|77|100' === wp_eval( '$o = get_option( "precision_analytics" ); echo (int) $o["counter"]["enabled"], "|", $o["counter"]["rate"], "|", (int) ( $o["sampling"]["rate"] ?? 100 );' ), 'the counter rate (77) is saved from Reporting, leaving GA4 sampling alone' );
save_settings( 'reporting', [ 'counter' => [ 'enabled' => '1', 'rate' => '1' ] ] );

$page = http( 'GET', $posts['promoted']['url'] );
ok( 1 === substr_count( $page['body'], 'id="precision-analytics-counter"' ), 'a published post carries the counter script once' );
ok( str_contains( $page['body'], 'var r=1,e=' . json_encode( $ep ) ) && str_contains( $page['body'], "{p:$pid,pv:1,r:r," ), 'it counts this post, 1 in 1 here, at the shared endpoint' );
ok( str_contains( $page['body'], 'id="precision-analytics-clicks"' ), '…beside the click script' );
$page = http( 'GET', $home . '/' );
ok( ! str_contains( $page['body'], 'precision-analytics-counter' ), 'the homepage isn\'t a post: no counter' );
$page = http( 'GET', $posts['promoted']['url'], null, [], UA, $jar );
ok( ! str_contains( $page['body'], 'precision-analytics-counter' ), 'a logged-in administrator isn\'t counted (excluded from GA4 by default)' );

$hour = intdiv( time(), 3600 ) * 3600;
ok( 'counted-view' === count_view( $pid ), 'a counter beacon counts' );
ok( 'counted-view' === count_view( $pid, UA, 1000 ), 'a claimed rate above the setting counts as the setting' );
ok( 'counted-view' === count_view( $tid ), 'any published post counts, whatever the click scope' );
ok( 'not-counted' === count_view( $did ), 'a draft doesn\'t', count_view( $did ) );
ok( 'bot' === count_view( $pid, 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)' ), 'nor a bot' );
ok( 'cross-origin' === count_view( $pid, UA, 1, [ 'Origin' => 'https://evil.example', 'Sec-Fetch-Site' => 'cross-site' ] ), 'nor another site\'s page' );
ok( 'invalid' === count_view( $pid, UA, 0 ), 'r must be 1 or more' );
$rows = pageviews();
$at   = static fn( int $post ) => array_values( array_filter( $rows[ $post ] ?? [], static fn( $r ) => $r['hour'] >= $hour ) );
ok( [ [ 'hour' => $hour, 'views' => 2, 'samples' => 2 ] ] === $at( $pid ), 'the promoted post: 2 views from 2 beacons, in this UTC hour', json_encode( $rows[ $pid ] ?? null ) );
ok( 1 === ( $at( $tid )[0]['views'] ?? 0 ) && ! isset( $rows[ $did ] ), 'the tagged post 1; the draft none' );

set_clicks( [ 'enabled' => false ] );
ok( 'counted-view' === count_view( $pid ), 'with click tracking off, the counter still has its endpoint' );
ok( 'disabled' === beacon( $pid, $urls['amazon'] ), '…and clicks are refused' );
set_clicks( [ 'enabled' => true ] );

db()->query( sprintf( 'INSERT INTO wp_pa_pageviews (post_id, hour, views, samples) VALUES (%d, %d, 50, 1)', $pid, $hour - 40 * 86400 ) );
wp_eval( 'delete_option( "precision_analytics_counter_pruned" ); do_action( "precision_analytics_live_tally" );' );
$rows = pageviews();
ok( 1 === count( $rows[ $pid ] ?? [] ) && $hour === $rows[ $pid ][0]['hour'], 'the 5-minute cron prunes hours older than 35 days, once a day', json_encode( $rows[ $pid ] ?? null ) );
ok( ctype_digit( wp_eval( 'echo get_option( "precision_analytics_counter_pruned" );' ) ), '…and notes when' );

echo "== All-time view counts ([pa_views]) ==\n";
/** A post's all-time total (base + views), -1 when it has none. */
function view_total( int $post ): int {
	$row = db()->query( sprintf( 'SELECT base + views AS v FROM wp_pa_view_totals WHERE post_id = %d', $post ) )->fetch_assoc();
	return null === $row ? -1 : (int) $row['v'];
}
/** POST a View counts form (admin-post) the way its button does, with the nonce from the Shortcode builder tab. */
function views_form( string $action, array $fields = [] ): array {
	global $home, $jar;
	$vc_tab = http( 'GET', $home . '/wp-admin/admin.php?page=precision-analytics&tab=shortcodes', null, [], UA, $jar );
	preg_match( '/name="_wpnonce" value="([^"]+)"[^<]*<input type="hidden" name="_wp_http_referer"[^>]*><input type="hidden" name="action" value="' . preg_quote( $action, '/' ) . '"/', $vc_tab['body'], $n );
	return http( 'POST', $home . '/wp-admin/admin-post.php', http_build_query( [ '_wpnonce' => $n[1] ?? '', 'action' => $action ] + $fields ), [ 'Content-Type: application/x-www-form-urlencoded' ], UA, $jar );
}
ok( table_exists( 'wp_pa_view_totals' ) && '3' === wp_eval( 'echo get_option( "precision_analytics_counter_db" );' ), 'the counter keeps an all-time total per post too (schema 3)' );
ok( 3 === view_total( $pid ) && 1 === view_total( $tid ) && -1 === view_total( $did ), 'each counted view adds to its post\'s total (3 and 1; the draft none), and pruning the hours leaves it', json_encode( [ view_total( $pid ), view_total( $tid ) ] ) );

// An update from schema 2: the totals table is made and starts from the hours kept.
db()->query( sprintf( 'INSERT INTO wp_pa_pageviews (post_id, hour, views, samples) VALUES (%d, %d, 5, 5)', $tid, $hour - 3600 ) );
db()->query( 'DROP TABLE wp_pa_view_totals' );
wp_eval( 'update_option( "precision_analytics_counter_db", "2" ); \\OrchardGrove\\PrecisionAnalytics\\Counter\\Store::maybeInstall();' );
ok( 3 === view_total( $pid ) && 6 === view_total( $tid ) && '3' === wp_eval( 'echo get_option( "precision_analytics_counter_db" );' ), 'an update from schema 2 makes the totals table from the hours kept (3, and 1 + 5)', json_encode( [ view_total( $pid ), view_total( $tid ) ] ) );
db()->query( sprintf( 'DELETE FROM wp_pa_pageviews WHERE post_id = %d AND hour = %d', $tid, $hour - 3600 ) ); // Not for the trending checks below.

// Starting from WP Popular Posts' all-time counts (its wp_popularpostsdata table).
$vc_tab = http( 'GET', $home . '/wp-admin/admin.php?page=precision-analytics&tab=shortcodes', null, [], UA, $jar )['body'];
ok( str_contains( $vc_tab, 'id="pa-view-counts"' ) && ! str_contains( $vc_tab, 'precision_analytics_import_views' ), 'the Shortcode builder tab explains [pa_views]; no WP Popular Posts, nothing to copy' );
db()->query( 'CREATE TABLE wp_popularpostsdata (postid bigint(20) NOT NULL, day datetime NOT NULL, last_viewed datetime NOT NULL, pageviews bigint(20) DEFAULT 1, PRIMARY KEY (postid))' );
// Turned off two and a half hours before the counter's hour: its last view, in the site's time zone (UTC+14 here) as it writes them.
$vc_stop = $hour - 2 * 3600 - 1800;
$vc_last = wp_eval( 'echo wp_date( "Y-m-d H:i:s", ' . $vc_stop . ' );' );
db()->query( sprintf( "INSERT INTO wp_popularpostsdata VALUES (%d, '%s', '%s', 1000), (%d, '%s', '%s', 500), (999999, '%s', '%s', 40)", $pid, $vc_last, $vc_last, $tid, $vc_last, gmdate( 'Y-m-d H:i:s', $vc_stop - 86400 ), $vc_last, $vc_last ) );
// The counter's hours for the promoted post around then: 7 views before it stopped, 10 in the hour it stopped in (half way), 20 after — and 1 this hour.
db()->query( sprintf( 'INSERT INTO wp_pa_pageviews (post_id, hour, views, samples) VALUES (%1$d, %2$d, 7, 7), (%1$d, %3$d, 10, 10), (%1$d, %4$d, 20, 20)', $tid, $hour - 4 * 3600, $hour - 3 * 3600, $hour - 2 * 3600 ) );
$vc_imported = views_form( 'precision_analytics_import_views' );
ok( 302 === $vc_imported['status'] && str_contains( $vc_imported['headers']['location'] ?? '', 'pa_views_import=done' ), 'with WP Popular Posts there, "Start from WP Popular Posts\' counts" copies them', ( $vc_imported['headers']['location'] ?? '' ) . ' ' . $vc_imported['status'] );
ok( 1003 === view_total( $pid ) && 526 === view_total( $tid ) && -1 === view_total( 999999 ), 'its count becomes each post\'s base, and the counter\'s views after its last recorded view stay: 1000 + 3, 500 + 5 (the later half of the hour it stopped in) + 20 + 1 — the 7 before go; a post this site doesn\'t have is skipped', json_encode( [ view_total( $pid ), view_total( $tid ) ] ) );
$vc_note = http( 'GET', $home . '/wp-admin/admin.php?page=precision-analytics&tab=shortcodes', null, [], UA, $jar )['body'];
ok( $vc_stop === (int) wp_eval( 'echo get_option( "precision_analytics_views_imported" )["from"] ?? 0;' ) && str_contains( $vc_note, 'WP Popular Posts had stopped counting' ), '…read in the site\'s time zone, and the tab says when it stopped', wp_eval( 'echo wp_json_encode( get_option( "precision_analytics_views_imported" ) );' ) );
// Copied while it is still counting (its last view now — a clock a little ahead never counts as later): the counter's own views for its posts go.
$vc_now = wp_eval( 'echo wp_date( "Y-m-d H:i:s", time() + 60 );' );
db()->query( sprintf( "UPDATE wp_popularpostsdata SET last_viewed = '%s' WHERE postid = %d", $vc_now, $pid ) );
views_form( 'precision_analytics_import_views' );
ok( 1000 === view_total( $pid ) && 500 === view_total( $tid ), 'copied again while it is still counting, its counts stand alone (WP Popular Posts had the counter\'s views too)', json_encode( [ view_total( $pid ), view_total( $tid ) ] ) );
db()->query( sprintf( 'DELETE FROM wp_pa_pageviews WHERE post_id = %d AND hour < %d', $tid, $hour ) ); // Not for the trending checks below.
ok( str_contains( http( 'GET', $home . '/wp-admin/admin.php?page=precision-analytics&tab=shortcodes', null, [], UA, $jar )['body'], 'all-time counts for 2 posts, copied' ), '…and the tab says so' );
count_view( $tid ); // The promoted post has had its 3 beacons from this network this hour (the cap).
ok( 501 === view_total( $tid ), 'a view after that adds to it' );

// What readers see: [pa_views] in a post, and /views for the page's refresh.
$vc_post = (int) wp_eval( 'echo wp_insert_post( [ "post_title" => "Counted story", "post_status" => "publish", "post_content" => "<p>By line [pa_views id=\\"' . $pid . '\\"] — card [pa_views id=\\"' . $pid . '\\" short=\\"yes\\" label=\\"no\\"]</p>" ] );' );
$vc_body = http( 'GET', get_permalink_of( $vc_post ) )['body'];
ok( (bool) preg_match( '~<span class="pa-views-count" data-pa-views-id="' . $pid . '"><svg[^>]+>.*?</svg> <span class="pa-views-count__n">1,000</span> <span class="pa-views-count__label">views</span></span>~s', $vc_body ), 'a byline count: the eye, "1,000 views"' );
ok( str_contains( $vc_body, 'data-pa-views-short><svg' ) && str_contains( $vc_body, '<span class="pa-views-count__n">1k</span>' ) && 1 === substr_count( $vc_body, 'id="precision-analytics-views"' ), 'a card count, "1k" — and the page\'s refresh script once' );
$vc_json = json_decode( http( 'GET', $home . '/wp-json/precision-analytics/v1/views?ids=' . $pid . ',' . $did . ',999999' )['body'], true );
ok( [ (string) $pid => [ 'full' => '1,000', 'short' => '1k', 'label' => 'views' ] ] === ( $vc_json['views'] ?? null ), '/views answers for the published post only (not a draft, nor a post that isn\'t there)', json_encode( $vc_json ) );

// A starting extra for new posts' shown counts (and only those).
$vc_saved = views_form( 'precision_analytics_views_extra', [ 'pa_extra_min' => '63', 'pa_extra_max' => '99' ] );
ok( 302 === $vc_saved['status'] && str_ends_with( $vc_saved['headers']['location'] ?? '', '#pa-view-counts' ), '"New posts start at 63–99 views" saves' );
$vc_new   = (int) wp_eval( 'echo wp_insert_post( [ "post_title" => "Brand new", "post_status" => "publish", "post_content" => "x" ] );' );
$vc_fresh = json_decode( http( 'GET', $home . '/wp-json/precision-analytics/v1/views?ids=' . $pid . ',' . $vc_new )['body'], true )['views'] ?? [];
$vc_start = (int) str_replace( ',', '', $vc_fresh[ (string) $vc_new ]['full'] ?? '-1' );
ok( $vc_start >= 63 && $vc_start <= 99 && '1,000' === ( $vc_fresh[ (string) $pid ]['full'] ?? '' ), 'a post published since starts from a number in the range; an older one doesn\'t change', json_encode( $vc_fresh ) );
ok( -1 === view_total( $vc_new ), '…and nothing is added to the counter\'s own totals (reports and trending)' );
views_form( 'precision_analytics_views_extra', [ 'pa_extra_min' => '0', 'pa_extra_max' => '0' ] );
ok( '0' === ( json_decode( http( 'GET', $home . '/wp-json/precision-analytics/v1/views?ids=' . $vc_new . '&v=2' )['body'], true )['views'][ (string) $vc_new ]['full'] ?? '' ), '0 and 0 turns it off' );
db()->query( 'DROP TABLE wp_popularpostsdata' );

echo "== Settings tabs ==\n";
foreach ( [ 'sampling' => 'general#pa-sampling', 'consent' => 'advanced#pa-consent' ] as $old => $anchor ) {
	$r = http( 'GET', $home . '/wp-admin/admin.php?page=precision-analytics&tab=' . $old, null, [], UA, $jar );
	ok( 302 === $r['status'] && str_ends_with( $r['headers']['location'] ?? '', 'page=precision-analytics&tab=' . $anchor ), "the old $old tab opens its section ($anchor)", ( $r['headers']['location'] ?? '' ) );
}
$adv = http( 'GET', $home . '/wp-admin/admin.php?page=precision-analytics&tab=advanced', null, [], UA, $jar )['body'];
ok( 7 === substr_count( $adv, 'class="pa-tab ' ), 'seven tabs: General, Attributes, Reporting, Clicks, Reader features, Shortcode builder, Advanced', (string) substr_count( $adv, 'class="pa-tab ' ) );
foreach ( [ 'pa-consent', 'pa-tuning', 'pa-events', 'pa-debug', 'pa-data' ] as $id ) {
	ok( str_contains( $adv, 'id="' . $id . '"' ) && str_contains( $adv, 'href="#' . $id . '"' ), "Advanced has the $id section, linked from its index" );
}
foreach ( [ 'consent][enabled', 'general][debug_mode', 'reporting][sync_interval' ] as $field ) {
	ok( str_contains( $adv, 'name="precision_analytics[' . $field . ']"' ), "Advanced has $field" );
}
$gen = http( 'GET', $home . '/wp-admin/admin.php?page=precision-analytics&tab=general', null, [], UA, $jar )['body'];
ok( str_contains( $gen, 'name="precision_analytics[sampling][exclude_roles][]"' ) && ! str_contains( $gen, 'debug_mode' ), 'General has who isn\'t tracked, and no longer debug mode' );
ok( str_contains( $gen, 'id="pa-sampling"' ) && str_contains( $gen, 'name="precision_analytics[sampling][enabled]"' ) && ! str_contains( $adv, 'sampling][enabled' ), 'GA4 sampling is on General, with GA4\'s settings, not Advanced' );
$clk = http( 'GET', $home . '/wp-admin/admin.php?page=precision-analytics&tab=clicks', null, [], UA, $jar )['body'];
ok( str_contains( $clk, 'name="precision_analytics[clicks][view_sample]"' ) && str_contains( $clk, 'name="precision_analytics[clicks][count_logged_in]"' ) && ! str_contains( $adv, 'clicks][' ), 'click tracking\'s view rate and logged-in switch are on Clicks, not Advanced' );
$rep = http( 'GET', $home . '/wp-admin/admin.php?page=precision-analytics&tab=reporting', null, [], UA, $jar )['body'];
ok( str_contains( $rep, 'name="precision_analytics[counter][enabled]"' ) && str_contains( $rep, 'name="precision_analytics[counter][rate]"' ) && str_contains( $rep, 'id="pa-counter-probe"' ), 'Reporting has the counter switch, its rate and its endpoint check' );
ok( ! str_contains( $adv, 'counter][rate' ), '…and Advanced no longer has the counter rate' );
$probe = http( 'POST', $ep, '{"probe":1}', [ 'Content-Type: text/plain' ], UA );
ok( 'probe' === ( $probe['headers']['x-pa-click'] ?? '' ), 'the endpoint answers a logged-out probe' );

echo "== Reader features ==\n";

// Six stories by the admin (two about the border), all just published.
$made = json_decode( wp_eval( '$ids = []; foreach ( [ "Border deal collapses after late talks", "Border sheriff testifies to panel", "Wall section completed early", "Council delays parking vote", "Farmers brace for dry month", "Veterans restore memorial" ] as $t ) { $ids[] = wp_insert_post( [ "post_title" => $t, "post_content" => "<p>Words.</p>", "post_status" => "publish", "post_author" => 1 ] ); } echo wp_json_encode( $ids );' ), true );
[ $aid, $bid, $cid, $did, $eid, $fid ] = array_map( 'intval', $made );
$gid  = (int) $posts['regular']['id'];
$hour = intdiv( time(), 3600 ) * 3600;
foreach ( [ [ $aid, 900 ], [ $bid, 600 ], [ $gid, 200 ], [ $did, 100 ], [ $eid, 90 ], [ $fid, 80 ], [ $cid, 50 ], [ $pid, 5000 ], [ $nid, 300 ] ] as [ $post, $views ] ) {
	db()->query( sprintf( 'INSERT INTO wp_pa_pageviews (post_id, hour, views, samples, nets) VALUES (%d, %d, %d, %d, %d) ON DUPLICATE KEY UPDATE views = %d, samples = %d, nets = %d', $post, $hour, $views, $views, $views, $views, $views, $views ) );
}
// A story pushed by a couple of networks sending thousands of counter requests.
$tagged_raw = (int) $posts['tagged']['id'];
db()->query( sprintf( 'INSERT INTO wp_pa_pageviews (post_id, hour, views, samples, nets) VALUES (%d, %d, 50000, 50000, 2) ON DUPLICATE KEY UPDATE views = 50000, samples = 50000, nets = 2', $tagged_raw, $hour ) );
$saved = save_settings( 'reader', [ 'reader' => [ 'enabled' => '1', 'exclude_authors' => 'promotedpost', 'search_boost' => '1' ] ] );
ok( 302 === $saved['status'], 'Reader features saved on from their tab', (string) $saved['status'] );
$snap = json_decode( wp_eval( 'echo wp_json_encode( get_option( "precision_analytics_trending" ) );' ), true ) ?: [];
ok( [ $aid, $bid ] === array_slice( $snap['trending'] ?? [], 0, 2 ) && ! in_array( $pid, $snap['trending'] ?? [], true ) && ! in_array( $cid, $snap['trending'] ?? [], true ), 'saving works out what\'s trending at once: the two border stories lead; the excluded author\'s 5,000 and a 50 don\'t trend', json_encode( $snap['trending'] ?? null ) );
ok( ! in_array( $tagged_raw, array_column( $snap['ranked'] ?? [], 0 ), true ), '50,000 views from just two networks don\'t make a story trending, or even listed', json_encode( $snap['ranked'] ?? null ) );

$page = http( 'GET', get_permalink_of( $aid ) );
$body = $page['body'];
ok( 1 === substr_count( $body, 'class="pa-kicker"' ) && strpos( $body, 'class="pa-kicker"' ) < strpos( $body, '<h1' ), 'a trending article: the TRENDING kicker sits above its headline (GeneratePress hook)' );
ok( str_contains( $body, 'class="pa-trending pa-trending--cards"' ) && str_contains( $body, 'data-pa-current="' . $aid . '"' ), 'Trending Now (cards) follows the article text' );
preg_match( '/pa-trending--cards.*?<\/ol>/s', $body, $box );
ok( ! empty( $box[0] ) && ! str_contains( $box[0], 'data-pa-id="' . $aid . '"' ) && str_contains( $box[0], 'data-pa-id="' . $bid . '"' ), '…without the story on screen' );
ok( str_contains( $body, 'class="pa-author-reads"' ) && str_contains( $body, 'More from ' ), 'then More from the author' );
ok( str_contains( $body, 'id="precision-analytics-reader"' ) && str_contains( $body, 'assets/front/reader.css' ), 'the page carries the reader stylesheet and its one small script' );
$plain = http( 'GET', get_permalink_of( $cid ) );
ok( str_contains( $plain['body'], 'class="pa-kicker pa-kicker--off" data-pa-kicker="' . $cid . '"' ), 'a recent story that isn\'t trending keeps the row with its badge hidden, for the page to show if it starts trending' );

$now = http( 'GET', $home . '/wp-json/precision-analytics/v1/now?v=' . intdiv( time(), 60 ) );
$json = json_decode( $now['body'], true ) ?: [];
ok( 200 === $now['status'] && ( $now['headers']['x-accel-expires'] ?? '' ) === '60' && str_contains( $now['headers']['cache-control'] ?? '', 'max-age=60' ), 'the site-wide JSON answers, cacheable for a minute', ( $now['headers']['cache-control'] ?? '' ) );
ok( array_slice( array_column( $json['items'] ?? [], 'id' ), 0, 2 ) === [ $aid, $bid ] && 'Border deal collapses after late talks' === ( $json['items'][0]['title'] ?? '' ), '…listing the ranked stories with titles and links', json_encode( array_column( $json['items'] ?? [], 'id' ) ) );

$search = http( 'GET', $home . '/?s=border' );
$sb     = $search['body'];
$pa     = strpos( $sb, 'Border deal collapses' );
$pb     = strpos( $sb, 'Border sheriff testifies' );
ok( false !== $pa && false !== $pb && $pa < $pb, 'search: the most viewed trending match comes first on page 1' );
ok( substr_count( $sb, 'class="pa-badge"' ) >= 2, '…and trending results are badged' );

$nf = http( 'GET', $home . '/no-such-page-' . bin2hex( random_bytes( 3 ) ) . '/' );
ok( 404 === $nf['status'] && str_contains( $nf['body'], 'pa-trending--list' ), 'the 404 page lists what\'s trending (GeneratePress hook)', (string) $nf['status'] );

// An ad plugin's [pa_trending] line in the_content, on a page whose SEO plugin
// first makes three excerpts in <head> (each running the_content again).
wp_eval( 'update_option( "pa_e2e_ad_line", 1 );' );
$adl = http( 'GET', get_permalink_of( $did ) )['body'];
wp_eval( 'delete_option( "pa_e2e_ad_line" );' );
preg_match_all( '/<strong class="pa-trending-plain".*?<\/strong>/s', $adl, $lines );
preg_match_all( '/<meta name="e2e-excerpt-[a-z]+" content="([^"]*)"/', $adl, $excerpts );
ok( 3 === count( $excerpts[1] ) && 1 === count( $lines[0] ) && str_contains( $lines[0][0], 'class="mostpopular-' . $aid . '"' ) && str_contains( $lines[0][0], 'utm_source=e2e_trending1"' ), 'a [pa_trending] line in the article still shows the top story after an SEO plugin made three excerpts first', json_encode( [ count( $excerpts[1] ), $lines[0] ] ) );
ok( 3 === count( $excerpts[1] ) && [] === array_filter( $excerpts[1], static fn( $e ) => str_contains( $e, 'Trending' ) ), '…and the excerpts don\'t pick up its text', json_encode( $excerpts[1] ) );

// All time, from the second place, with authors: [pa_trending window="all"] reads the all-time totals (real MySQL).
db()->query( sprintf( 'INSERT INTO wp_pa_view_totals (post_id, base, views) VALUES (%d, 70000, 5), (%d, 0, 60000), (%d, 50000, 0) ON DUPLICATE KEY UPDATE base = VALUES(base), views = VALUES(views)', $cid, $did, $eid ) );
$at_page = (int) wp_eval( 'echo wp_insert_post( [ "post_type" => "page", "post_title" => "Most read ever", "post_status" => "publish", "post_content" => "[pa_trending window=\\"all\\" published=\\"0\\" count=\\"2\\" offset=\\"1\\" author=\\"yes\\" views=\\"after\\" images=\\"no\\" title=\\"\\"]" ] );' );
$at_body = http( 'GET', get_permalink_of( $at_page ) )['body'];
preg_match( '/<section class="pa-trending[^"]*"[^>]*data-pa-src="all\.0"[^>]*>.*?<\/ol>/s', $at_body, $at_box );
preg_match_all( '/data-pa-id="(\d+)"/', $at_box[0] ?? '', $at_ids );
$at_by = 'by ' . wp_eval( 'echo get_the_author_meta( "display_name", 1 );' );
ok( [ (string) $did, (string) $eid ] === $at_ids[1] && str_contains( $at_box[0] ?? '', ' data-pa-offset="1" data-pa-author ' ) && str_contains( $at_box[0] ?? '', '>60,000 views<' ), 'window="all": the most viewed of all time, from the totals (70,005, 60,000, 50,000), here from the second place', json_encode( $at_ids[1] ) );
ok( 2 === substr_count( $at_box[0] ?? '', '<span class="pa-trending__author" data-pa-f="author">' . htmlspecialchars( $at_by ) . '</span>' ), '…each with its author under the headline', $at_by );
$at_json = json_decode( http( 'GET', $home . '/wp-json/precision-analytics/v1/now?v=' . intdiv( time(), 60 ) . '&w=all.0&a=1' )['body'], true ) ?: [];
$at_list = $at_json['lists']['all.0'] ?? [];
ok( array_slice( array_column( $at_list, 'id' ), 0, 3 ) === [ $cid, $did, $eid ] && $at_by === ( $at_list[0]['author'] ?? '' ), '/now serves the all-time list a page shows, with authors when asked', json_encode( array_slice( $at_list, 0, 3 ) ) );
wp_eval( 'wp_delete_post( ' . $at_page . ', true );' );

// An author's counted views per post over a span, in one grouped query (the "(other)" stand-in for "Your posts"),
// credited by network breadth: one network's beacons count at most 1 in N per post-hour, however many it sends.
db()->query( sprintf( 'INSERT INTO wp_pa_pageviews (post_id, hour, views, samples, nets) VALUES (%d, %d, 300, 3, 1)', $eid, $hour - 3600 ) );
$span = json_decode( wp_eval( 'echo wp_json_encode( \\OrchardGrove\\PrecisionAnalytics\\Counter\\Store::authorSpan( 1, ' . $hour . ', ' . ( $hour + 3600 ) . ', 100 ) );' ), true ) ?: [];
ok( 900 === ( $span[ $aid ]['views'] ?? null ) && $hour === ( $span[ $aid ]['first'] ?? null ) && 600 === ( $span[ $bid ]['views'] ?? null ) && ! isset( $span[ $pid ] ), 'Store::authorSpan(): an author\'s posts\' views this hour (and the first hour counted), theirs only (real MySQL)', json_encode( $span ) );
$credited = json_decode( wp_eval( 'echo wp_json_encode( [ \\OrchardGrove\\PrecisionAnalytics\\Counter\\Store::authorSpan( 1, ' . ( $hour - 3600 ) . ', ' . $hour . ', 100 ), \\OrchardGrove\\PrecisionAnalytics\\Counter\\Store::spans( [ ' . $eid . ' => [ ' . ( $hour - 3600 ) . ', ' . ( $hour - 3600 ) . ' ] ], 100 ), \\OrchardGrove\\PrecisionAnalytics\\Counter\\Store::authorSpan( 1, ' . ( $hour - 3600 ) . ', ' . $hour . ' ) ] );' ), true ) ?: [];
ok( 100 === ( $credited[0][ $eid ]['views'] ?? null ) && 100 === ( $credited[1][ $eid ]['views'] ?? null ) && 300 === ( $credited[2][ $eid ]['views'] ?? null ), '…credited by network: one network\'s 300 counts as 100 (spans() too); uncredited, 300', json_encode( $credited ) );
ok( '[]' === wp_eval( 'echo wp_json_encode( \\OrchardGrove\\PrecisionAnalytics\\Counter\\Store::authorSpan( 1, ' . ( $hour + 3600 ) . ', ' . ( $hour + 7200 ) . ' ) );' ), '…and nothing for an hour with none' );
db()->query( sprintf( 'DELETE FROM wp_pa_pageviews WHERE post_id = %d AND hour = %d', $eid, $hour - 3600 ) );

wp_eval( 'update_option( "widget_pa_trending", [ 2 => [ "title" => "Trending Now", "count" => 3 ], "_multiwidget" => 1 ] ); $s = get_option( "sidebars_widgets" ); $s["sidebar-1"] = array_merge( [ "pa_trending-2" ], (array) ( $s["sidebar-1"] ?? [] ) ); update_option( "sidebars_widgets", $s );' );
$page = http( 'GET', get_permalink_of( $aid ) )['body'];
preg_match( '/pa-trending--list pa-hide-small.*?<\/ol>/s', $page, $side );
preg_match_all( '/data-pa-id="(\d+)"/', $box[0] ?? '', $endIds );
preg_match_all( '/data-pa-id="(\d+)"/', $side[0] ?? '', $sideIds );
ok( ! empty( $side[0] ) && [] === array_intersect( $endIds[1], $sideIds[1] ), 'the sidebar widget shows the stories after the end-of-article box (and hides on small screens)', json_encode( [ $endIds[1], $sideIds[1] ] ) );

$ids = wp_eval( 'echo wp_json_encode( pa_popular_post_ids( [ "window" => "3h", "count" => 3, "exclude_authors" => [ "promotedpost" ] ] ) );' );
ok( json_encode( [ $aid, $bid, $gid ] ) === $ids, 'pa_popular_post_ids() for the newsletter: most read, excluded author left out', $ids );

save_settings( 'reader', [ 'reader' => [ 'box_after_content' => '0', 'author_enabled' => '0' ] ] );
$off = http( 'GET', get_permalink_of( $aid ) )['body'];
ok( ! str_contains( $off, 'pa-trending--cards' ) && ! str_contains( $off, 'pa-author-reads' ) && str_contains( $off, 'class="pa-kicker"' ), 'each feature switches off on its own' );
preg_match( '/<script[^>]*id="precision-analytics-reader[^"]*"[^>]*>(.*?)<\/script>/s', $off, $live );
save_settings( 'reader', [ 'reader' => [ 'live_refresh' => '0' ] ] );
$asis = http( 'GET', get_permalink_of( $aid ) )['body'];
preg_match( '/<script[^>]*id="precision-analytics-reader[^"]*"[^>]*>(.*?)<\/script>/s', $asis, $still );
ok( str_contains( $live[1] ?? '', 'fetch(u,' ) && str_contains( $asis, 'class="pa-kicker"' ) && str_contains( $still[1] ?? '', 'place();' ) && ! str_contains( $still[1] ?? '', 'fetch(' ), '"Keep cached pages current" off: a trending story keeps its badge, and the page script never asks /now', json_encode( [ strlen( $live[1] ?? '' ), strlen( $still[1] ?? '' ) ] ) );
ok( ! str_contains( http( 'GET', get_permalink_of( $cid ) )['body'], 'pa-kicker' ), '…and a story not trending has no hidden badge row waiting for the page to show it' );
save_settings( 'reader', [ 'reader' => [ 'live_refresh' => '1' ] ] );
save_settings( 'reader', [ 'reader' => [ 'enabled' => '0' ] ] );
$off = http( 'GET', get_permalink_of( $aid ) )['body'];
ok( ! str_contains( $off, 'pa-kicker' ) && ! str_contains( $off, 'pa-trending' ) && ! str_contains( $off, 'reader.css' ), 'and the master switch turns them all off, widget included' );
ok( '' === wp_eval( 'echo do_shortcode( "[pa_trending][pa_author_most_read]" );' ), 'with it off, the shortcodes print nothing (not their raw text)' );
$gone = http( 'GET', $home . '/wp-json/precision-analytics/v1/now?v=' . intdiv( time(), 60 ) . '&w=6h.1&c=1&a=1' );
$gj   = json_decode( $gone['body'], true );
ok( 200 === $gone['status'] && is_array( $gj ) && 0 === ( $gj['at'] ?? null ) && [] === ( $gj['items'] ?? null ) && [] === ( $gj['lists'] ?? null ) && '60' === ( $gone['headers']['x-accel-expires'] ?? '' ) && str_contains( $gone['headers']['cache-control'] ?? '', 'max-age=60' ), '…and /now still answers pages cached while they were on: nothing to show, cacheable for a minute (not an uncached 404)', $gone['status'] . ' ' . substr( $gone['body'], 0, 200 ) );
http( 'GET', $home . '/wp-admin/widgets.php', null, [], UA, $jar );
ok( str_contains( wp_eval( 'echo wp_json_encode( get_option( "sidebars_widgets" )["sidebar-1"] ?? [] );' ), 'pa_trending-2' ), '…and the widget stays in its sidebar after the Widgets screen is opened' );
// Leave the site as the later suites expect it: without these stories or the widget.
wp_eval( 'foreach ( ' . var_export( $made, true ) . ' as $id ) { wp_delete_post( (int) $id, true ); } $s = get_option( "sidebars_widgets" ); $s["sidebar-1"] = array_values( array_diff( (array) ( $s["sidebar-1"] ?? [] ), [ "pa_trending-2" ] ) ); update_option( "sidebars_widgets", $s );' );
db()->query( 'DELETE FROM wp_pa_pageviews WHERE post_id IN (' . implode( ',', array_map( 'intval', $made ) ) . ')' );
db()->query( 'DELETE FROM wp_pa_view_totals WHERE post_id IN (' . implode( ',', array_map( 'intval', $made ) ) . ')' );

echo "== Ad blocking ==\n";
/** A site view counter beacon carrying the ad-block checks' flags, as Counter::script() sends it once they're in. */
function count_ab( int $post, mixed $ab, string $ua ): string {
	return beacon( $post, '', $ua, json_encode( [ 'p' => $post, 'pv' => 1, 'r' => 1, 'n' => bin2hex( random_bytes( 5 ) ), 'ab' => $ab ] ) );
}
/** @return array<int,array{0:string,1:int,2:int,3:int}> [day, device, flags, samples], by device then flags. */
function adblock_rows(): array {
	$out = [];
	if ( table_exists( 'wp_pa_adblock' ) ) {
		foreach ( db()->query( 'SELECT day, device, flags, samples FROM wp_pa_adblock ORDER BY day, device, flags' ) as $row ) {
			$out[] = [ (string) $row['day'], (int) $row['device'], (int) $row['flags'], (int) $row['samples'] ];
		}
	}
	return $out;
}
/** The counter's inline script on a page. */
function counter_js( string $html ): string {
	return preg_match( '/<script[^>]*id="precision-analytics-counter"[^>]*>(.*?)<\/script>/s', $html, $m ) ? $m[1] : '';
}
$phone  = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1';
$tablet = 'Mozilla/5.0 (iPad; CPU OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1';
$probe  = 'https://pagead2.googlesyndication.com/pagead/show_ads.js';
// Fresh posts: one network may add only 3 counted views to a post an hour, and the sections above used those of the fixtures.
$abp = array_map( static fn( $i ) => (int) wp_eval( 'echo wp_insert_post( [ "post_title" => "Ad-block check ' . $i . '", "post_status" => "publish", "post_content" => "Text." ] );' ), [ 1, 2, 3, 4 ] );

save_settings( 'reporting', [ 'counter' => [ 'enabled' => '1', 'rate' => '1' ] ] );
$js = counter_js( http( 'GET', $posts['promoted']['url'] )['body'] );
ok( '' !== $js && ! str_contains( $js, 'visibilitychange' ) && ! str_contains( $js, 'googlesyndication' ), 'off (the default): the counter script runs no checks', substr( $js, 0, 120 ) );
ok( 'counted-view' === count_ab( $abp[0], 9, UA . ' AB-0' ) && ! table_exists( 'wp_pa_adblock' ), 'off: a page cached while it was on still counts its view; its flags are dropped (no table)' );

$saved = save_settings( 'reporting', [ 'counter' => [ 'enabled' => '1', 'rate' => '1', 'adblock' => '1', 'adblock_cookie' => 'member=1' ] ] );
ok( 302 === $saved['status'] && table_exists( 'wp_pa_adblock' ) && '1' === wp_eval( 'echo get_option( "precision_analytics_adblock_db" );' ), 'turning it on in Settings → Reporting saves and creates wp_pa_adblock (schema 1)', (string) $saved['status'] );
$keys = [];
foreach ( db()->query( "SHOW INDEX FROM wp_pa_adblock WHERE Key_name = 'PRIMARY'" ) as $row ) {
	$keys[] = $row['Column_name'];
}
ok( [ 'day', 'device', 'flags' ] === $keys, '…keyed by day, device and flags', json_encode( $keys ) );
$tab = http( 'GET', $home . '/wp-admin/admin.php?page=precision-analytics&tab=reporting', null, [], UA, $jar )['body'];
ok( (bool) preg_match( '/name="precision_analytics\[counter\]\[adblock\]"[^>]*checked/', $tab ) && str_contains( $tab, 'value="member=1"' ), 'the Reporting tab shows both settings as saved' );

$js = counter_js( http( 'GET', $posts['promoted']['url'] )['body'] );
ok( str_contains( $js, 'Banner300x250 Ad728x90' ) && str_contains( $js, json_encode( $probe ) ) && str_contains( $js, ',P2=' . json_encode( 'https://tpc.googlesyndication.com/sodar/sodar2.js' ) . ',' ) && str_contains( $js, ',C="member=1";' ) && str_contains( $js, '(b,s);' ), 'on: the counter script carries the checks — the bait, both ad requests, the cookie — and sends through them', substr( $js, 0, 160 ) );
ok( ! preg_match( '/adsbygoogle/i', $js ) && ! str_contains( $js, 'getOwnPropertyDescriptor' ), '…never spelling what an anti-adblock rule aborts inline scripts on' );

$day = wp_eval( 'echo wp_date( "Y-m-d" );' );
$got = [
	count_ab( $abp[0], 9, UA . ' AB-1' ),
	count_ab( $abp[1], 9, UA . ' AB-2' ),
	count_ab( $abp[1], 0, $phone . ' AB-3' ),
	count_ab( $abp[2], 2 | 8 | 16, $tablet . ' AB-4' ),
	count_ab( $abp[2], 16, UA . ' AB-5' ),
	count_ab( $abp[3], '9', UA . ' AB-6' ),
	count_ab( $abp[3], 128, UA . ' AB-7' ),
	count_view( $abp[3], UA . ' AB-8' ),
];
ok( array_fill( 0, 8, 'counted-view' ) === $got, 'every view counts, valid flags or not', json_encode( $got ) );
$drafted = [ count_ab( (int) $posts['draft']['id'], 9, UA . ' AB-9' ), count_ab( $abp[3], 9, 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)' ) ];
ok( [ 'not-counted', 'bot' ] === $drafted, 'a draft\'s and a bot\'s aren\'t counted', json_encode( $drafted ) );
ok( [ [ $day, 0, 9, 2 ], [ $day, 1, 0, 1 ], [ $day, 2, 26, 1 ] ] === adblock_rows(), 'the tally: valid flag sets of counted views only, by the site\'s day and the device the browser names (real MySQL)', json_encode( adblock_rows() ) );

// The report: no Google needed. 3 of 4 block ads (two hid the bait, one refused the request); 1 of the 3 with Google's tag blocked it.
$report = http( 'GET', $home . '/wp-admin/admin.php?page=precision-analytics-reports&tab=adblock&range=7', null, [], UA, $jar )['body'];
ok( str_contains( $report, '<div class="pa-card pa-adblock">' ) && str_contains( $report, '<strong>75.0%</strong> block ads' ) && str_contains( $report, '<strong>33.3%</strong> block Google' ), 'Reports → Ad blocking shows the shares', '' );
ok( str_contains( $report, '<strong>75.0%</strong> block ads <span class="description">(likely 30.1–95.4%)</span>' ) && str_contains( $report, '<p class="pa-few">Too few views to go on yet' ), '…with the likely range (Wilson, 3 of 4), and a "too few views" note under 30' );
ok( str_contains( $report, '<th scope="row">Desktop</th><td class="num">2</td><td class="num" title="Likely 34.2–100.0%"><strong>100.0%</strong></td>' ) && str_contains( $report, '<th scope="row">Phone</th><td class="num">1</td><td class="num" title="Likely 0.0–79.3%"><strong>0.0%</strong></td>' ) && str_contains( $report, '<th scope="row">Tablet</th><td class="num">1</td><td class="num" title="Likely 20.7–100.0%"><strong>100.0%</strong></td>' ), '…by device, each with its likely range on hover' );
ok( str_contains( $report, '<th scope="row">All</th><td class="num pa-hide-sm">4</td><td class="num" title="0 views">0.0%</td><td class="num" title="2 views">50.0%</td><td class="num" title="1 view">25.0%</td><td class="num" title="1 view">25.0%</td></tr>' ) && str_contains( $report, '<th scope="row">Brave</th><td class="num pa-hide-sm">0</td><td class="num">—</td>' ) && str_contains( $report, '<h3>Brave and other browsers</h3>' ), '…which check caught them (two by the bait alone, one by the request alone), and Brave apart' );
ok( str_contains( $report, 'With “member=1”' ) && 5 === substr_count( $report, '<svg class="pa-bars"' ) && 7 === substr_count( $report, '<rect ' ) / 5, '…the cookie segment, and a bar a day for each signal', (string) substr_count( $report, '<rect ' ) );

// The endpoint puts back a table that went missing, as the counter's own does.
db()->query( 'DROP TABLE wp_pa_adblock' );
ok( 'counted-view' === count_ab( $abp[2], 1, UA . ' AB-10' ) && [ [ $day, 0, 1, 1 ] ] === adblock_rows(), 'a dropped table is remade by the next view, and that view tallied', json_encode( adblock_rows() ) );

// Pruned with the counter's hours, by the 5-minute cron, once a day: 400 days kept.
$old  = wp_eval( 'echo wp_date( "Y-m-d", time() - 401 * 86400 );' );
$kept = wp_eval( 'echo wp_date( "Y-m-d", time() - 399 * 86400 );' );
table_exists( 'wp_pa_adblock' ) && db()->query( "INSERT INTO wp_pa_adblock (day, device, flags, samples) VALUES ('$old', 0, 0, 5), ('$kept', 0, 0, 6)" );
wp_eval( 'delete_option( "precision_analytics_adblock_pruned" ); do_action( "precision_analytics_live_tally" );' );
$days = array_column( adblock_rows(), 0 );
ok( ! in_array( $old, $days, true ) && in_array( $kept, $days, true ) && ctype_digit( wp_eval( 'echo get_option( "precision_analytics_adblock_pruned" );' ) ), 'the cron prunes days older than 400, once a day', json_encode( $days ) );

// A version change (an update) or activation makes the table when it's on.
db()->query( 'DROP TABLE wp_pa_adblock' );
wp_eval( 'delete_option( "precision_analytics_adblock_db" ); \\OrchardGrove\\PrecisionAnalytics\\Plugin::activate();' );
ok( table_exists( 'wp_pa_adblock' ) && '1' === wp_eval( 'echo get_option( "precision_analytics_adblock_db" );' ), 'activating with it on creates the table' );

// Leave it off for the clicks browser suite (its counter beacons stay immediate); the ad-block browser suite turns it on itself.
save_settings( 'reporting', [ 'counter' => [ 'enabled' => '1', 'rate' => '1', 'adblock' => '0', 'adblock_cookie' => 'member=1' ] ] );
ok( ! str_contains( counter_js( http( 'GET', $posts['promoted']['url'] )['body'] ), 'visibilitychange' ), 'turned off again: the checks go from the page' );
wp_eval( 'foreach ( ' . var_export( $abp, true ) . ' as $id ) { wp_delete_post( (int) $id, true ); }' );
db()->query( 'DELETE FROM wp_pa_pageviews WHERE post_id IN (' . implode( ',', $abp ) . ')' );
db()->query( 'DELETE FROM wp_pa_view_totals WHERE post_id IN (' . implode( ',', $abp ) . ')' );

echo "== PHP errors ==\n";
$log  = is_file( "$E/debug.log" ) ? (string) file_get_contents( "$E/debug.log" ) : '';
$ours = array_filter( explode( "\n", $log ), static fn( $l ) => str_contains( $l, 'precision-analytics' ) && ! str_contains( $l, "wp_pa_clicks' doesn't exist" ) && ! str_contains( $l, "wp_pa_adblock' doesn't exist" ) );
ok( [] === $ours, 'no PHP notices/warnings from the plugin', implode( "\n", array_slice( $ours, 0, 5 ) ) );

echo $fails ? "\n$fails FAILED\n" : "\nALL PASSED\n";
exit( $fails ? 1 : 0 );
