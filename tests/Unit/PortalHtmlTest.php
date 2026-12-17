<?php

declare( strict_types = 1 );

namespace Tests\Unit;

use MediaWiki\Extension\Portal\PortalHtml;
use PHPUnit\Framework\TestCase;

/**
 * Pure-PHP tests for the Portal HTML fragment escaping.
 *
 * @covers \MediaWiki\Extension\Portal\PortalHtml
 * @license GPL-2.0-or-later
 */
final class PortalHtmlTest extends TestCase {

	public function testSearchFormEscapesLabelsAndAction(): void {
		$html = PortalHtml::searchForm(
			'/wiki/Special:Search?a="b"',
			'Search "Ronzz"',
			'Go <now>',
			true
		);
		$this->assertStringContainsString( 'wb-portal-search--home', $html );
		$this->assertStringContainsString( 'name="search"', $html );
		$this->assertStringContainsString( '&quot;Ronzz&quot;', $html );
		$this->assertStringContainsString( 'Go &lt;now&gt;', $html );
		$this->assertStringNotContainsString( '<now>', $html );
		$this->assertStringContainsString( 'action="/wiki/Special:Search?a=&quot;b&quot;"', $html );
	}

	public function testTileAndCardEscapeLabels(): void {
		$icon = '<svg></svg>';
		$tile = PortalHtml::tile( '/wiki/Special:Browse/A"B', '<script>x</script>', $icon );
		$this->assertStringContainsString( '&lt;script&gt;x&lt;/script&gt;', $tile );
		$this->assertStringNotContainsString( '<script>x</script>', $tile );
		$this->assertStringContainsString( 'A&quot;B', $tile );
		$this->assertStringContainsString( $icon, $tile );

		$card = PortalHtml::card( '/wiki/Page', 'A & B', $icon );
		$this->assertStringContainsString( 'A &amp; B', $card );
	}

	public function testEmptyGridRendersNothing(): void {
		$this->assertSame( '', PortalHtml::grid( [] ) );
		$this->assertStringContainsString(
			'wb-portal-card-grid',
			PortalHtml::grid( [ '<a></a>' ], 'wb-portal-card-grid' )
		);
	}
}
