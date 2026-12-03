<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\PrecisionAnalytics\Counter\Store;

/**
 * Starting all-time counts from WP Popular Posts' (Store::importWpp()), run
 * as real SQL on an in-memory SQLite database: copying again keeps the views
 * the counter added since, and a first copy made after the hours it needs
 * were pruned is refused rather than losing views.
 *
 * @requires extension pdo_sqlite
 */
final class WppImportTest extends TestCase {

	private const DAY = 86400;

	/** @var array<string,mixed> */
	private array $stored = [];

	private int $t0;

	protected function setUp(): void {
		parent::setUp();
		$this->stored = [ Store::DB_VERSION_OPTION => Store::DB_VERSION ];
		Functions\when( 'get_option' )->alias( fn( $key, $default = false ) => $this->stored[ $key ] ?? $default );
		Functions\when( 'update_option' )->alias(
			function ( $key, $value ) {
				$this->stored[ $key ] = $value;
				return true;
			}
		);
		$GLOBALS['wpdb'] = new SqliteWpdb();
		$this->t0        = Store::hourOf( time() ) - 100 * self::DAY;
		$GLOBALS['wpdb']->pdo->exec( "INSERT INTO wp_posts VALUES (10, 'post', 'publish', '')" );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	/** WP Popular Posts' count for post 10, its last view a second before $at. */
	private function wppStoppedAt( int $at, int $count = 50000 ): void {
		$GLOBALS['wpdb']->pdo->exec( 'DELETE FROM wp_popularpostsdata' );
		$GLOBALS['wpdb']->pdo->exec( "INSERT INTO wp_popularpostsdata VALUES (10, {$count}, '" . gmdate( 'Y-m-d H:i:s', $at - 1 ) . "')" );
	}

	/** The counter counting 100 views a day of post 10 for $days days from $from, pruning daily as on a live site. */
	private function countDaily( int $from, int $days ): void {
		for ( $d = 0; $d < $days; $d++ ) {
			$t = $from + $d * self::DAY + 7200;
			Store::add( Store::hourOf( $t ), 10, 100 );
			Store::maybePrune( $t );
		}
	}

	public function testCopyingAgainLongAfterWpPopularPostsStoppedKeepsTheViewsCountedSince(): void {
		$this->wppStoppedAt( $this->t0 );
		$this->assertSame( 1, Store::importWpp( $this->t0 ) );
		$this->countDaily( $this->t0, 60 );
		$this->assertSame( [ 10 => 56000 ], Store::allTime( [ 10 ] ), '50,000 from WP Popular Posts, 6,000 counted since.' );

		$now = $this->t0 + 60 * self::DAY + 3600;
		Store::maybePrune( $now );
		$this->assertSame( 1, Store::importWpp( $now ), 'Copied again 60 days on: the hours of the first 25 days are gone.' );
		$this->assertSame( [ 10 => 56000 ], Store::allTime( [ 10 ] ), 'The views counted since it stopped are kept.' );
	}

	public function testCopyingAgainAfterWpPopularPostsCountedMoreStillDropsTheViewsItCountedToo(): void {
		$this->wppStoppedAt( $this->t0 );
		Store::importWpp( $this->t0 );
		$this->countDaily( $this->t0, 20 ); // Both counting for 20 days…
		$this->wppStoppedAt( $this->t0 + 10 * self::DAY, 51000 ); // …WP Popular Posts' last view 10 days in, 1,000 more.
		$now = $this->t0 + 20 * self::DAY + 3600;
		$this->assertSame( 1, Store::importWpp( $now ) );
		$this->assertSame( [ 10 => 52000 ], Store::allTime( [ 10 ] ), '51,000 from WP Popular Posts, and only the 1,000 counted after its last view.' );
	}

	public function testAFirstCopyMadeAfterTheHoursItNeedsWerePrunedIsRefused(): void {
		$this->countDaily( $this->t0 - 20 * self::DAY, 80 ); // The counter ran alongside WP Popular Posts, then on alone.
		$this->wppStoppedAt( $this->t0 );
		$before = Store::allTime( [ 10 ] );
		$now    = $this->t0 + 60 * self::DAY;
		$this->assertSame( Store::TOO_LATE, Store::importWpp( $now ), 'Stopped 60 days ago; the counter keeps 35 days of hours.' );
		$this->assertSame( $before, Store::allTime( [ 10 ] ), 'Nothing copied, nothing lost.' );
		$this->assertArrayNotHasKey( Store::IMPORTED_OPTION, $this->stored );

		$this->assertSame( 1, Store::importWpp( $this->t0 + 30 * self::DAY ), 'Within the 35 days it copies.' );
	}
}

/**
 * $wpdb on an in-memory SQLite database, translating the little MySQL the
 * counter's store uses: SHOW TABLES LIKE, IF(), ON DUPLICATE KEY UPDATE and
 * VALUES(), DELETE … LIMIT.
 */
final class SqliteWpdb {

	public string $prefix     = 'wp_';
	public string $posts      = 'wp_posts';
	public string $last_error = '';
	public \PDO $pdo;

	public function __construct() {
		$this->pdo = new \PDO( 'sqlite::memory:' );
		$this->pdo->setAttribute( \PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION );
		$this->pdo->exec( 'CREATE TABLE wp_pa_pageviews (post_id INT, hour INT, views INT DEFAULT 0, samples INT DEFAULT 0, nets INT DEFAULT 0, PRIMARY KEY (post_id, hour))' );
		$this->pdo->exec( 'CREATE TABLE wp_pa_view_totals (post_id INT PRIMARY KEY, base INT DEFAULT 0, views INT DEFAULT 0)' );
		$this->pdo->exec( 'CREATE TABLE wp_popularpostsdata (postid INT PRIMARY KEY, pageviews INT, last_viewed TEXT)' );
		$this->pdo->exec( "CREATE TABLE wp_posts (ID INT PRIMARY KEY, post_type TEXT, post_status TEXT, post_password TEXT DEFAULT '')" );
	}

	public function esc_like( string $text ): string {
		return $text;
	}

	public function prepare( string $query, ...$args ): string {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$i = 0;
		return (string) preg_replace_callback(
			'/%[dsfF]/',
			function ( array $m ) use ( &$i, $args ): string {
				$v = $args[ $i++ ];
				return '%d' === $m[0] ? (string) (int) $v : ( '%s' === $m[0] ? $this->pdo->quote( (string) $v ) : sprintf( '%F', $v ) );
			},
			$query
		);
	}

	private function sqlite( string $query ): string {
		if ( preg_match( '/^SHOW TABLES LIKE (.*)$/', $query, $m ) ) {
			return "SELECT name FROM sqlite_master WHERE type = 'table' AND name = {$m[1]}";
		}
		$query = str_replace( 'IF(', 'IIF(', $query );
		if ( preg_match( '/^(INSERT INTO \S+ .*?) ON DUPLICATE KEY UPDATE (.*)$/s', $query, $m ) ) {
			$insert = $m[1] . ( false !== stripos( $m[1], ' SELECT ' ) ? ' AND 1' : '' ); // SQLite needs a WHERE before ON CONFLICT after a SELECT.
			$query  = $insert . ' ON CONFLICT DO UPDATE SET ' . preg_replace( '/VALUES\((\w+)\)/', 'excluded.$1', $m[2] );
		}
		return (string) preg_replace( '/^(DELETE FROM \S+ WHERE .*) LIMIT \d+$/', '$1', $query );
	}

	public function query( string $query ) {
		try {
			return $this->pdo->exec( $this->sqlite( $query ) );
		} catch ( \Throwable $e ) {
			$this->last_error = $e->getMessage();
			return false;
		}
	}

	public function get_var( string $query ) {
		$value = $this->pdo->query( $this->sqlite( $query ) )->fetchColumn();
		return false === $value ? null : $value;
	}

	public function get_results( string $query, $output = null ): array {
		return $this->pdo->query( $this->sqlite( $query ) )->fetchAll( \PDO::FETCH_ASSOC );
	}
}
