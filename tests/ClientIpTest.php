<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\PrecisionAnalytics\Support\ClientIp;
use PHPUnit\Framework\Attributes\DataProvider;

final class ClientIpTest extends TestCase {

	protected function tearDown(): void {
		unset( $_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_CF_CONNECTING_IP'] );
		parent::tearDown();
	}

	/** @return array<string,array{0:string,1:bool}> */
	public static function edges(): array {
		return [
			'IPv4 /13 first'      => [ '104.16.0.0', true ],
			'IPv4 /13 last'       => [ '104.23.255.255', true ],
			'IPv4 below /13'      => [ '104.15.255.255', false ],
			'IPv4 /17 last'       => [ '198.41.255.255', true ],
			'IPv4 below /17'      => [ '198.41.127.255', false ],
			'IPv4 /22 last'       => [ '131.0.75.255', true ],
			'IPv4 past /22'       => [ '131.0.76.0', false ],
			'resolver, not edge'  => [ '1.1.1.1', false ],
			'IPv6 /29 last'       => [ '2a06:98c7:ffff:ffff:ffff:ffff:ffff:ffff', true ],
			'IPv6 past /29'       => [ '2a06:98c8::', false ],
			'IPv6 /32'            => [ '2606:4700:3033::6815:1', true ],
			'IPv6 neighbour'      => [ '2606:4701::1', false ],
			'mapped IPv4 differs' => [ '::ffff:104.16.0.1', false ],
			'garbage'             => [ 'not-an-ip', false ],
			'empty'               => [ '', false ],
		];
	}

	#[DataProvider( 'edges' )]
	public function testCloudflareRanges( string $ip, bool $expected ): void {
		$this->assertSame( $expected, ClientIp::isCloudflare( $ip ) );
	}

	public function testShared(): void {
		foreach ( [ '10.0.0.1', '172.16.5.5', '192.168.0.9', '127.0.0.1', '169.254.1.1', '::1', 'fd00::5', '', 'x' ] as $ip ) {
			$this->assertTrue( ClientIp::isShared( $ip ), $ip );
		}
		foreach ( [ '203.0.113.9', '8.8.8.8', '2001:4860::1', '100.64.0.1', '172.64.0.9', '2a06:98c0:3600::103' ] as $ip ) {
			$this->assertFalse( ClientIp::isShared( $ip ), $ip . ' (a Cloudflare address alone — Worker requests come from these — is one client).' );
		}
	}

	public function testACloudflareEdgeWithoutTheVisitorHeaderIsShared(): void {
		$_SERVER['REMOTE_ADDR'] = '172.64.0.9';
		$this->assertTrue( ClientIp::edgeWithoutVisitor( ClientIp::get() ) );
		$this->assertTrue( ClientIp::sharedRequest() );
		$_SERVER['HTTP_CF_CONNECTING_IP'] = '2a06:98c0:3600::103'; // A Worker, as its own client.
		$this->assertFalse( ClientIp::edgeWithoutVisitor( ClientIp::get() ) );
		$this->assertFalse( ClientIp::sharedRequest() );
		$_SERVER['REMOTE_ADDR'] = '2a06:98c0:3600::103'; // nginx restored it into REMOTE_ADDR too.
		$this->assertFalse( ClientIp::sharedRequest() );
		unset( $_SERVER['HTTP_CF_CONNECTING_IP'] );
		$_SERVER['REMOTE_ADDR'] = '10.0.0.1';
		$this->assertTrue( ClientIp::sharedRequest() );
	}

	public function testTheVisitorHeaderIsTrustedOnlyFromCloudflare(): void {
		$_SERVER['HTTP_CF_CONNECTING_IP'] = '198.51.100.7';
		$_SERVER['REMOTE_ADDR']           = '203.0.113.9';
		$this->assertSame( '203.0.113.9', ClientIp::get() );
		$_SERVER['REMOTE_ADDR'] = '162.158.1.1';
		$this->assertSame( '198.51.100.7', ClientIp::get() );
		$_SERVER['HTTP_CF_CONNECTING_IP'] = '198.51.100.7, 10.0.0.1';
		$this->assertSame( '162.158.1.1', ClientIp::get(), 'A malformed header is ignored.' );
	}

	public function testTheFilterWinsOnlyWithAValidAddress(): void {
		$_SERVER['REMOTE_ADDR'] = '10.0.0.2';
		$seen                   = [];
		Functions\when( 'apply_filters' )->alias(
			function ( $hook, $ip, $remote ) use ( &$seen, &$answer ) {
				$seen = [ $hook, $ip, $remote ];
				return $answer;
			}
		);
		$answer = '198.51.100.30';
		$this->assertSame( '198.51.100.30', ClientIp::get() );
		$this->assertSame( [ 'precision_analytics/client_ip', '10.0.0.2', '10.0.0.2' ], $seen );
		foreach ( [ 'nonsense', '', null, [ '1.2.3.4' ] ] as $answer ) {
			$this->assertSame( '10.0.0.2', ClientIp::get() );
		}
	}
}
