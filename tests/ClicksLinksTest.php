<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\PrecisionAnalytics\Clicks\Links;
use OrchardGrove\PrecisionAnalytics\Settings\Options;

/**
 * The "does this link count?" predicate. Every rule here protects sponsor
 * numbers: only outbound, non-ignored links that the post itself contains.
 */
final class ClicksLinksTest extends TestCase {

	private const SITE   = 'thegatewaypundit.com';
	private const IGNORE = [ 'x.com', 'facebook.com', 'truthsocial.com' ];

	private function tracked( string $href, string $content ): bool {
		return Links::isTracked( $href, Links::haystack( $content ), self::SITE, self::IGNORE );
	}

	public function testAuthoredOutboundLinkIsTracked(): void {
		$content = '<p>Get it <a href="https://www.mypillow.com/go?c=tgp">here</a>.</p>';
		$this->assertTrue( $this->tracked( 'https://www.mypillow.com/go?c=tgp', $content ) );
	}

	public function testShareButtonUrlNotInContentIsNotTracked(): void {
		// The share-button plugin's URL is in the rendered page, never in post_content.
		$content = '<p>Get it <a href="https://www.mypillow.com/go">here</a>.</p>';
		$this->assertFalse( $this->tracked( 'https://www.yrxtrk.com/share?u=1', $content ) );
	}

	public function testInternalLinksNeverCount_includingWwwAndSubdomains(): void {
		$content = 'https://www.thegatewaypundit.com/2026/10/x/ https://thegatewaypundit.com/y https://cdn.thegatewaypundit.com/z.jpg';
		$this->assertFalse( $this->tracked( 'https://www.thegatewaypundit.com/2026/10/x/', $content ) );
		$this->assertFalse( $this->tracked( 'https://thegatewaypundit.com/y', $content ) );
		$this->assertFalse( $this->tracked( 'https://cdn.thegatewaypundit.com/z.jpg', $content ) );
	}

	public function testIgnoredDomainsAndSubdomainsNeverCount(): void {
		$content = '<a href="https://x.com/tgp">X</a> <a href="https://m.facebook.com/tgp">FB</a>';
		$this->assertFalse( $this->tracked( 'https://x.com/tgp', $content ) );
		$this->assertFalse( $this->tracked( 'https://m.facebook.com/tgp', $content ) );
	}

	public function testIgnoreMatchesWholeLabelsOnly(): void {
		// "notx.com" must not be swallowed by the "x.com" ignore entry.
		$content = '<a href="https://notx.com/deal">deal</a>';
		$this->assertTrue( $this->tracked( 'https://notx.com/deal', $content ) );
	}

	public function testNonHttpSchemesNeverCount(): void {
		$content = '<a href="mailto:ads@example.com">mail</a> <a href="javascript:void(0)">js</a> <a href="/relative">r</a>';
		$this->assertFalse( $this->tracked( 'mailto:ads@example.com', $content ) );
		$this->assertFalse( $this->tracked( 'javascript:void(0)', $content ) );
		$this->assertFalse( $this->tracked( '/relative', $content ) );
	}

	public function testPrefixOfARealLinkIsRejected(): void {
		// Content links ?id=123; a forged report of ?id=12 must not mint a row.
		$content = '<a href="https://aff.example/x?id=123">buy</a>';
		$this->assertFalse( $this->tracked( 'https://aff.example/x?id=12', $content ) );
		$this->assertTrue( $this->tracked( 'https://aff.example/x?id=123', $content ) );
	}

	public function testEntityAndJsonEscapedForms(): void {
		// Classic editor stores &amp; / &#038;; block attributes store & and \/.
		$this->assertTrue( $this->tracked( 'https://aff.example/?a=1&b=2', '<a href="https://aff.example/?a=1&#038;b=2">x</a>' ) );
		$this->assertTrue( $this->tracked( 'https://aff.example/?a=1&b=2', '<a href="https://aff.example/?a=1&amp;b=2">x</a>' ) );
		$this->assertTrue( $this->tracked( 'https://aff.example/?a=1&b=2', '<!-- wp:button {"url":"https:\/\/aff.example\/?a=1&b=2"} /-->' ) );
		// The browser may hand us the entity-encoded attribute form too.
		$this->assertTrue( $this->tracked( 'https://aff.example/?a=1&amp;b=2', '<a href="https://aff.example/?a=1&amp;b=2">x</a>' ) );
	}

	public function testBlockJsonAsSavedByAnAuthor(): void {
		// The block serializer stores & and -- as JSON unicode escapes; for
		// users without unfiltered_html, kses ALSO entity-encodes the
		// attribute first, so & is stored as an escaped "&amp;" (seen on a
		// real install, E2E).
		$url = 'https://deals.example/x?a=1&b=2&ref=tgp--promo';
		$this->assertTrue( $this->tracked( $url, '<!-- wp:x/cta {"url":"https://deals.example/x?a=1\\u0026b=2\\u0026ref=tgp\\u002d\\u002dpromo"} /-->' ) );
		$this->assertTrue( $this->tracked( $url, '<!-- wp:x/cta {"url":"https://deals.example/x?a=1\\u0026amp;b=2\\u0026amp;ref=tgp\\u002d\\u002dpromo"} /-->' ) );
		// An escaped quote still bounds the URL.
		$this->assertTrue( $this->tracked( 'https://deals.example/y', '<!-- wp:x/cta {"html":"\\u003ca href=\\u0022https://deals.example/y\\u0022\\u003e"} /-->' ) );
	}

	public function testShortcodeAttributeAndPlainTextUrls(): void {
		$this->assertTrue( $this->tracked( 'https://aff.example/go', '[button url="https://aff.example/go"]Buy[/button]' ) );
		$this->assertTrue( $this->tracked( 'https://aff.example/go', "Visit https://aff.example/go today" ) );
		// Unquoted attribute values (raw HTML from unfiltered_html users, shortcodes).
		$this->assertTrue( $this->tracked( 'https://aff.example/go', '<a href=https://aff.example/go>Buy</a>' ) );
		$this->assertTrue( $this->tracked( 'https://aff.example/go', '[button url=https://aff.example/go]' ) );
	}

	public function testUrlNestedInsideAnotherLinkIsNotALink(): void {
		// Only the redirector is a link; a forged beacon for the nested target must not mint a row.
		$content = '<a href="https://track.example/r?u=https://competitor.example/">deal</a>';
		$this->assertFalse( $this->tracked( 'https://competitor.example/', $content ) );
		$this->assertTrue( $this->tracked( 'https://track.example/r?u=https://competitor.example/', $content ) );
	}

	public function testUrlQueryParameterIsNotAnAttribute(): void {
		// "url=" / "href=" only open a value at the start of an attribute.
		foreach ( [ '?url=', '&url=', '&amp;url=', '?URL=', '?href=', 'data-url=', '_href=' ] as $param ) {
			$content = '<a href="https://track.example/r' . $param . 'https://competitor.example/">deal</a>';
			$this->assertFalse( $this->tracked( 'https://competitor.example/', $content ), $param );
		}
		$this->assertTrue( $this->tracked( 'https://aff.example/go', '[url=https://aff.example/go]Buy[/url]' ) );
		$this->assertTrue( $this->tracked( 'https://aff.example/go', "<a\nHREF=https://aff.example/go>Buy</a>" ) );
	}

	public function testImageSourcesAreNotLinks(): void {
		$content = '<img src="https://cdn.sponsor.example/hero.jpg" srcset="https://cdn.sponsor.example/hero-600.jpg 600w, https://cdn.sponsor.example/hero-1200.jpg 1200w" alt="">'
			. '<video poster="https://cdn.sponsor.example/poster.jpg"></video>';
		foreach ( [ 'hero.jpg', 'hero-600.jpg', 'hero-1200.jpg', 'poster.jpg' ] as $file ) {
			$this->assertFalse( $this->tracked( 'https://cdn.sponsor.example/' . $file, $content ), $file );
		}
		// A linked image still counts as a link: the href is kept.
		$this->assertTrue( $this->tracked( 'https://shop.example/p', '<a href="https://shop.example/p"><img src="https://cdn.sponsor.example/hero.jpg"></a>' ) );
	}

	public function testProtocolRelativeLinksAreTracked(): void {
		$content = '<a href="//www.mypillow.com/go?c=tgp">here</a>';
		$this->assertTrue( $this->tracked( '//www.mypillow.com/go?c=tgp', $content ), 'The browser reports the href as written.' );
		$this->assertSame( 'https://www.mypillow.com/go?c=tgp', Links::normalize( '//www.mypillow.com/go?c=tgp' ), 'Stored with a scheme.' );
		$this->assertFalse( $this->tracked( '//www.thegatewaypundit.com/about/', '<a href="//www.thegatewaypundit.com/about/">x</a>' ), 'Still same-site.' );
		$this->assertFalse( $this->tracked( '//x.com/tgp', '<a href="//x.com/tgp">x</a>' ), 'Still ignore-listed.' );
	}

	public function testOverlongUrlsAreRejected(): void {
		$long = 'https://aff.example/' . str_repeat( 'a', Links::MAX_URL );
		$this->assertFalse( $this->tracked( $long, '<a href="' . $long . '">x</a>' ) );
	}

	public function testHostNormalisation(): void {
		$this->assertSame( 'mypillow.com', Links::host( 'https://WWW.MyPillow.com/x' ) );
		$this->assertNull( Links::host( 'not a url' ) );
	}

	public function testIgnoreDomainsSettingAcceptsUrlsAndWww(): void {
		Functions\when( 'get_option' )->justReturn( [ 'clicks' => [ 'ignore_domains' => "https://www.Facebook.com/share\nx.com, t.me\n\n" ] ] );
		$links = new Links( new Options() );
		$this->assertSame( [ 'facebook.com', 'x.com', 't.me' ], $links->ignoreDomains() );
	}
}
