<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\PrecisionAnalytics\Reporting\AiSources;

/**
 * Which sessions count as sent by an AI service, how they group into
 * services, and the AI readers report's figures.
 */
final class AiSourcesTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'number_format_i18n' )->alias( static fn( $n, $d = 0 ) => number_format( (float) $n, $d ) );
	}

	/** GA4's pattern, as PHP reads it (RE2 and PCRE agree on this much). */
	private static function isAi( string $source ): bool {
		return 1 === preg_match( '/' . str_replace( '/', '\/', AiSources::SOURCE_PATTERN ) . '/i', $source );
	}

	public function testTheSourcesSeenOnABusySiteAllCount(): void {
		foreach ( [ 'chatgpt.com', 'chat.openai.com', 'cr.m365copilotapp.svc.cloud.microsoft', 'copilot.microsoft.com', 'edgeservices.bing.com', 'gemini', 'gemini.google.com', 'perplexity', 'perplexity.ai', 'claude.ai', 'l.meta.ai', 'grok.com', 'chat.deepseek.com', 'chat.mistral.ai', 'duck.ai', 'ChatGPT.com' ] as $source ) {
			$this->assertTrue( self::isAi( $source ), $source );
		}
	}

	public function testSearchSocialAndLookalikesDoNot(): void {
		foreach ( [ 'google', 'bing', 'bing.com', 'duckduckgo', 'facebook.com', 'm.youtube.com', 'gemini.com', 'news.google.com', '(direct)', 'claudes-blog.example' ] as $source ) {
			$this->assertFalse( self::isAi( $source ), $source );
		}
	}

	public function testTheFilterIsGooglesChannelOrAKnownSource(): void {
		$or = AiSources::filter()['orGroup']['expressions'];
		$this->assertSame( [ 'fieldName' => 'sessionDefaultChannelGroup', 'stringFilter' => [ 'matchType' => 'EXACT', 'value' => 'AI Assistant' ] ], $or[0]['filter'] );
		$this->assertSame( [ 'matchType' => 'PARTIAL_REGEXP', 'value' => AiSources::SOURCE_PATTERN, 'caseSensitive' => false ], $or[1]['filter']['stringFilter'] );
		$this->assertSame( 'sessionSource', $or[1]['filter']['fieldName'] );
	}

	public function testSourcesGroupIntoServices(): void {
		$this->assertSame( 'ChatGPT', AiSources::service( 'chatgpt.com' ) );
		$this->assertSame( 'ChatGPT', AiSources::service( 'chat.openai.com' ) );
		$this->assertSame( 'Copilot', AiSources::service( 'cr.m365copilotapp.svc.cloud.microsoft' ) );
		$this->assertSame( 'Copilot', AiSources::service( 'edgeservices.bing.com' ) );
		$this->assertSame( 'Gemini', AiSources::service( 'gemini' ) );
		$this->assertSame( 'Perplexity', AiSources::service( 'perplexity.ai' ) );
		$this->assertSame( 'Claude', AiSources::service( 'claude.ai' ) );
		$this->assertSame( 'Meta AI', AiSources::service( 'l.meta.ai' ) );
		$this->assertSame( 'you.com', AiSources::service( 'you.com' ), 'One only Google files as AI keeps its own name.' );
		$this->assertSame( '(not set)', AiSources::service( '' ) );
	}

	/** A GA4 row: dimension values then metric values. */
	private static function row( array $dims, array $metrics ): array {
		return [
			'dimensionValues' => array_map( static fn( $v ) => [ 'value' => (string) $v ], $dims ),
			'metricValues'    => array_map( static fn( $v ) => [ 'value' => (string) $v ], $metrics ),
		];
	}

	public function testTheFiguresAddUpByDayAndService(): void {
		$daily   = [ 'rows' => [
			self::row( [ '20261207', 'chatgpt.com' ], [ 50 ] ),
			self::row( [ '20261207', 'chat.openai.com' ], [ 2 ] ),
			self::row( [ '20261207', 'gemini' ], [ 10 ] ),
			self::row( [ '20261209', 'cr.m365copilotapp.svc.cloud.microsoft' ], [ 8 ] ),
			self::row( [ '20261209', 'chatgpt.com' ], [ 30 ] ),
			self::row( [ '20261130', 'chatgpt.com' ], [ 99 ] ), // Before even the comparison: left out.
		] ];
		$sources = [
			'rows'   => [
				self::row( [ 'chatgpt.com' ], [ 80, 70, 120 ] ),
				self::row( [ 'gemini' ], [ 10, 9, 11 ] ),
				self::row( [ 'cr.m365copilotapp.svc.cloud.microsoft' ], [ 8, 8, 9 ] ),
				self::row( [ 'chat.openai.com' ], [ 2, 2, 2 ] ),
			],
			'totals' => [ self::row( [ 'RESERVED_TOTAL' ], [ 100, 85, 142 ] ) ],
		];
		$all     = [ 'rows' => [ self::row( [ '20261207' ], [ 40000 ] ), self::row( [ '20261208' ], [ 50000 ] ), self::row( [ '20261209' ], [ 10000 ] ) ] ];
		$pages   = [ 'rows' => [ self::row( [ '/a/' ], [ 60, 90 ] ), self::row( [ '(not set)' ], [ 3, 0 ] ) ], 'totals' => [ self::row( [ 'RESERVED_TOTAL' ], [ 100, 142 ] ) ] ];

		$out = AiSources::summarize( $daily, $sources, $all, $pages, '2026-12-09', 3 );

		$this->assertSame( '2026-12-09', $out['today'] );
		$this->assertSame(
			[
				'2026-12-07' => [ 'sessions' => 62, 'all' => 40000, 'services' => [ 'ChatGPT' => 52, 'Gemini' => 10 ], 'sources' => [ 'chatgpt.com' => 50, 'gemini' => 10, 'chat.openai.com' => 2 ] ],
				'2026-12-08' => [ 'sessions' => 0, 'all' => 50000, 'services' => [], 'sources' => [] ],
				'2026-12-09' => [ 'sessions' => 38, 'all' => 10000, 'services' => [ 'ChatGPT' => 30, 'Copilot' => 8 ], 'sources' => [ 'chatgpt.com' => 30, 'cr.m365copilotapp.svc.cloud.microsoft' => 8 ] ],
			],
			$out['days'],
			'Every day of the range, a day without AI sessions as 0; chatgpt.com and chat.openai.com are one service.'
		);
		$this->assertSame( [ 'ChatGPT', 'Gemini', 'Copilot' ], array_column( $out['services'], 'name' ) );
		$this->assertSame( [ 82, 122, 0.82, [ 'chatgpt.com', 'chat.openai.com' ] ], [ $out['services'][0]['sessions'], $out['services'][0]['views'], $out['services'][0]['share'], $out['services'][0]['sources'] ] );
		$this->assertSame( [ 100, 85, 142, 100000, 100 ], [ $out['sessions'], $out['users'], $out['views'], $out['all'], $out['in_days'] ] );
		$this->assertSame( [ [ 'path' => '/a/', 'sessions' => 60, 'views' => 90 ], [ 'path' => '(not set)', 'sessions' => 3, 'views' => 0 ] ], $out['pages'] );
		$this->assertSame( 100, $out['landing_total'], 'Google\'s total for every landing page, not just the rows it sent.' );
	}

	public function testTheRangeIsComparedWithTheDaysBeforeItTodayLeftOut(): void {
		// Three days to 9 December: the whole days are 7–8 December, compared with 5–6 December; the 9th, still under way, with nothing.
		$daily = [ 'rows' => [
			self::row( [ '20261204', 'chatgpt.com' ], [ 1000 ] ), // Too early for either.
			self::row( [ '20261205', 'chatgpt.com' ], [ 30 ] ),
			self::row( [ '20261206', 'gemini' ], [ 10 ] ),
			self::row( [ '20261207', 'chatgpt.com' ], [ 50 ] ),
			self::row( [ '20261208', 'gemini' ], [ 5 ] ),
			self::row( [ '20261208', 'perplexity.ai' ], [ 7 ] ),
			self::row( [ '20261209', 'chatgpt.com' ], [ 900 ] ), // Today: in the chart, not the comparison.
		] ];
		$all     = [ 'rows' => array_map( static fn( $d ) => self::row( [ $d ], [ 1000 ] ), [ '20261204', '20261205', '20261206', '20261207', '20261208', '20261209' ] ) ];
		$sources = [ 'rows' => [ self::row( [ 'chatgpt.com' ], [ 950, 1, 1 ] ), self::row( [ 'gemini' ], [ 5, 1, 1 ] ), self::row( [ 'perplexity.ai' ], [ 7, 1, 1 ] ) ] ];

		$out = AiSources::summarize( $daily, $sources, $all, [], '2026-12-09', 3 );

		$this->assertSame( [ 'sessions' => 40, 'all' => 2000 ], $out['before'] );
		$this->assertSame( [ 'sessions' => 62, 'all' => 2000 ], $out['now'] );
		$this->assertSame( 2, $out['compare_days'] );
		$this->assertSame( [ 'ChatGPT' => [ 30, 50 ], 'Perplexity' => [ 0, 7 ], 'Gemini' => [ 10, 5 ] ], array_combine( array_column( $out['services'], 'name' ), array_map( null, array_column( $out['services'], 'before' ), array_column( $out['services'], 'now' ) ) ) );
		$this->assertSame( [ '2026-12-07', '2026-12-08', '2026-12-09' ], array_keys( $out['days'] ), 'The chart is the range only.' );
		$this->assertSame( 3000, $out['all'], 'The share\'s denominator is the range\'s days.' );

		$this->assertSame( '+55%', AiSources::change( 40, 62 ) );
		$this->assertSame( '−50%', AiSources::change( 10, 5 ) );
		$this->assertSame( '0%', AiSources::change( 7, 7 ) );
		$this->assertSame( 'new', AiSources::change( 0, 7 ) );
		$this->assertSame( '', AiSources::change( 0, 0 ) );
	}

	public function testNoAnswerGivesEmptyDaysNotAnError(): void {
		$out = AiSources::summarize( [], [], [], [], '2026-12-09', 7 );
		$this->assertCount( 7, $out['days'] );
		$this->assertSame( '2026-12-03', array_key_first( $out['days'] ) );
		$this->assertSame( [ 0, 0, 0, 0, [], 0 ], [ $out['sessions'], $out['users'], $out['views'], $out['all'], $out['services'], $out['landing_total'] ] );
	}

	public function testTheOwnersListsAreCleanedPlainSources(): void {
		$this->assertSame( [ 'you.com', 'poe.com', '(not set)' ], AiSources::lines( " You.com \r\npoe.com\n\nyou.com\n(not set)\nkagi\u{2019}s.com\n" . str_repeat( 'a', 101 ) ) );
		$this->assertCount( 50, AiSources::lines( implode( "\n", array_map( static fn( $i ) => "s{$i}.ai", range( 1, 80 ) ) ) ) );
		$this->assertSame( "you.com\npoe.com", AiSources::clean( "you.com\r\npoe.com\r\n" ) );
	}

	public function testAnAddedSourceCoversItsSubdomainsAndIsNeverAPattern(): void {
		$also = [ 'you.com', '.*', 'a+b' ];
		$this->assertTrue( AiSources::counts( 'you.com', 'Referral', $also ) );
		$this->assertTrue( AiSources::counts( 'www.you.com', 'Referral', $also ) );
		$this->assertFalse( AiSources::counts( 'notyou.com', 'Referral', $also ) );
		$this->assertFalse( AiSources::counts( 'you.com.evil', 'Referral', $also ) );
		$this->assertFalse( AiSources::counts( 'google', 'Organic Search', $also ), '".*" is two characters, not "anything".' );
		$this->assertTrue( AiSources::counts( '.*', 'Referral', $also ) );
		$this->assertTrue( AiSources::counts( 'a+b', 'Referral', $also ) );
		$this->assertFalse( AiSources::counts( 'aab', 'Referral', $also ) );
		$this->assertSame( '(^|\.)(you\.com|\.\*|a\+b)$', AiSources::sourcePattern( $also ) );
	}

	public function testALeftOutSourceBeatsGooglesChannelAndTheKnownList(): void {
		$never = [ 'copilot-newsletter', 'gemini' ];
		$this->assertTrue( AiSources::counts( 'copilot-newsletter', 'Email' ), 'Counted by name without the list…' );
		$this->assertFalse( AiSources::counts( 'copilot-newsletter', 'Email', [], $never ), '…and not with it.' );
		$this->assertFalse( AiSources::counts( 'gemini', 'AI Assistant', [], $never ), 'Even in Google\'s own AI channel.' );
		$this->assertTrue( AiSources::counts( 'gemini.google.com', 'AI Assistant', [], $never ), 'Only that source, and its subdomains.' );
		$this->assertTrue( AiSources::counts( 'chatgpt.com', 'AI Assistant', [], $never ) );
	}

	public function testTheFilterCarriesTheListsAndOneServicesSources(): void {
		$this->assertArrayHasKey( 'orGroup', AiSources::filter(), 'No lists: just channel or known source.' );

		$f = AiSources::filter( [ 'you.com' ], [ 'copilot-newsletter' ], [ 'chatgpt.com', 'chat.openai.com' ] );
		$e = $f['andGroup']['expressions'];
		$this->assertCount( 3, $e );
		$this->assertCount( 3, $e[0]['orGroup']['expressions'], 'Channel, known sources, added sources.' );
		$this->assertSame( [ 'matchType' => 'PARTIAL_REGEXP', 'value' => '(^|\.)(you\.com)$', 'caseSensitive' => false ], $e[0]['orGroup']['expressions'][2]['filter']['stringFilter'] );
		$this->assertSame( '(^|\.)(copilot\-newsletter)$', $e[1]['notExpression']['filter']['stringFilter']['value'] );
		$this->assertSame( [ 'fieldName' => 'sessionSource', 'inListFilter' => [ 'values' => [ 'chatgpt.com', 'chat.openai.com' ], 'caseSensitive' => true ] ], $e[2]['filter'] );
	}

	public function testSharesReadWellWhenTiny(): void {
		$this->assertSame( '0.06%', AiSources::percent( 11013, 18983907 ) );
		$this->assertSame( '<0.01%', AiSources::percent( 1, 100000 ) );
		$this->assertSame( '0.00%', AiSources::percent( 0, 100 ) );
		$this->assertSame( '2.4%', AiSources::percent( 24, 1000 ) );
		$this->assertSame( '—', AiSources::percent( 5, 0 ) );
	}
}
