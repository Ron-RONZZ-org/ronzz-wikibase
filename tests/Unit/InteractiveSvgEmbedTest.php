<?php

declare( strict_types = 1 );

namespace Tests\Unit;

use MediaWiki\Extension\InteractiveSvg\InteractiveSvgEmbed;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../extensions/InteractiveSvg/src/InteractiveSvgEmbed.php';

/**
 * Pure-PHP tests for the InteractiveSvg argument parser + markup builders.
 * The parser-function hook, credit line and ResourceLoader wiring are covered
 * by tests/e2e/run_interactivesvg_e2e.py.
 *
 * @license GPL-2.0-or-later
 */
final class InteractiveSvgEmbedTest extends TestCase {

	public function testDefaultsCenterWithNaturalWidth(): void {
		$parsed = InteractiveSvgEmbed::parseArgs( [] );
		$this->assertNull( $parsed['width'] );
		$this->assertSame( 'center', $parsed['align'] );
		$this->assertSame( '', $parsed['caption'] );
		$this->assertNull( $parsed['error'] );
	}

	public function testWidthAcceptsPxAndBareNumbers(): void {
		$this->assertSame( 300, InteractiveSvgEmbed::parseArgs( [ '300px' ] )['width'] );
		$this->assertSame( 300, InteractiveSvgEmbed::parseArgs( [ '300' ] )['width'] );
		$this->assertSame( 300, InteractiveSvgEmbed::parseArgs( [ '300PX' ] )['width'] );
	}

	public function testLastWidthAndAlignWin(): void {
		$parsed = InteractiveSvgEmbed::parseArgs( [ 'left', '200px', 'right', '300' ] );
		$this->assertSame( 300, $parsed['width'] );
		$this->assertSame( 'right', $parsed['align'] );
	}

	public function testAlignKeywordsAndCase(): void {
		foreach ( [ 'center', 'left', 'right', 'none' ] as $align ) {
			$parsed = InteractiveSvgEmbed::parseArgs( [ strtoupper( $align ) ] );
			$this->assertSame( $align, $parsed['align'] );
		}
	}

	public function testOptionsAreOrderIndependentAndLastCaptionWins(): void {
		$parsed = InteractiveSvgEmbed::parseArgs( [ 'Caption text', '250px', 'left' ] );
		$this->assertSame( 250, $parsed['width'] );
		$this->assertSame( 'left', $parsed['align'] );
		$this->assertSame( 'Caption text', $parsed['caption'] );

		// Core's image parser keeps the last unnamed token as the caption.
		$parsed = InteractiveSvgEmbed::parseArgs( [ 'first', 'center', 'second' ] );
		$this->assertSame( 'second', $parsed['caption'] );
	}

	public function testSizeBoundsError(): void {
		$this->assertSame( 'size', InteractiveSvgEmbed::parseArgs( [ '0' ] )['error'] );
		$this->assertSame( 'size', InteractiveSvgEmbed::parseArgs( [ '4001px' ], 4000 )['error'] );
		$this->assertSame( '4001px', InteractiveSvgEmbed::parseArgs( [ '4001px' ], 4000 )['errorValue'] );
		$this->assertNull( InteractiveSvgEmbed::parseArgs( [ '4000' ], 4000 )['error'] );
	}

	public function testActionsAreEscapedAndOpenInNewTab(): void {
		$html = InteractiveSvgEmbed::buildActions(
			'https://example.org/a.svg?x=1&y=2',
			'/wiki/File:A.svg',
			'Open <full> size',
			'File & page'
		);
		$this->assertStringContainsString( 'class="isvg-caption-actions noprint"', $html );
		$this->assertStringContainsString(
			'href="https://example.org/a.svg?x=1&amp;y=2"',
			$html
		);
		$this->assertStringContainsString( 'target="_blank"', $html );
		$this->assertStringContainsString( 'rel="nofollow noopener noreferrer"', $html );
		$this->assertStringContainsString( 'Open &lt;full&gt; size', $html );
		$this->assertStringContainsString( 'File &amp; page', $html );
		$this->assertStringContainsString( 'href="/wiki/File:A.svg"', $html );
	}

	public function testBuildHtmlWithoutWidth(): void {
		$html = InteractiveSvgEmbed::buildHtml(
			'File:My Figure.svg',
			null,
			'center',
			'',
			'<span class="actions"></span>',
			'',
			'Warning: JS.'
		);
		$this->assertStringContainsString( 'class="interactive-svg isvg-align-center"', $html );
		$this->assertStringContainsString( 'data-interactive-svg="File:My Figure.svg"', $html );
		$this->assertStringNotContainsString( 'data-isvg-width', $html );
		$this->assertStringNotContainsString( 'style=', $html );
		$this->assertStringContainsString(
			'<span class="isvg-warning" role="note">Warning: JS.</span>',
			$html
		);
		$this->assertStringContainsString( '<p class="isvg-caption">', $html );
	}

	public function testBuildHtmlWithWidthAndCaption(): void {
		$html = InteractiveSvgEmbed::buildHtml(
			'File:A & B.svg',
			300,
			'left',
			'<span class="isvg-caption-text">Caption</span>',
			'<span class="isvg-caption-actions"></span>',
			'<span class="isvg-credit">Image: A</span>',
			'Warning: <JS>.'
		);
		$this->assertStringContainsString( 'class="interactive-svg isvg-align-left"', $html );
		$this->assertStringContainsString( 'data-interactive-svg="File:A &amp; B.svg"', $html );
		$this->assertStringContainsString( 'data-isvg-width="300"', $html );
		$this->assertStringContainsString( 'style="width: 300px;"', $html );
		$this->assertStringContainsString( 'Warning: &lt;JS&gt;.', $html );
		$this->assertStringContainsString( 'isvg-caption-text', $html );
		$this->assertStringContainsString( 'isvg-credit', $html );
	}

	public function testBuildHtmlCarriesVersionedSvgSource(): void {
		$html = InteractiveSvgEmbed::buildHtml(
			'File:A & B.svg',
			null,
			'center',
			'',
			'',
			'',
			'Warning',
			'https://example.org/images/a/a1/A_%26_B.svg?_=20261221111656'
		);
		$this->assertStringContainsString(
			'data-isvg-src="https://example.org/images/a/a1/A_%26_B.svg?_=20261221111656"',
			$html
		);

		// The source URL is escaped like every other attribute.
		$html = InteractiveSvgEmbed::buildHtml(
			'File:A.svg', null, 'center', '', '', '', 'Warning',
			'https://example.org/a.svg?x=1&y=2'
		);
		$this->assertStringContainsString(
			'data-isvg-src="https://example.org/a.svg?x=1&amp;y=2"',
			$html
		);
	}

	public function testBuildHtmlWithoutSourceOmitsAttribute(): void {
		$html = InteractiveSvgEmbed::buildHtml(
			'File:A.svg', null, 'center', '', '', '', 'Warning'
		);
		$this->assertStringNotContainsString( 'data-isvg-src', $html );
	}

	public function testInvalidAlignFallsBackToCenter(): void {
		$html = InteractiveSvgEmbed::buildHtml(
			'File:A.svg', null, 'diagonal', '', '', '', 'Warning'
		);
		$this->assertStringContainsString( 'isvg-align-center', $html );
	}

	public function testEmptyCaptionRowIsOmitted(): void {
		$this->assertSame( '', InteractiveSvgEmbed::buildCaption( '', '', '' ) );
		$this->assertSame(
			'<p class="isvg-caption">x</p>',
			InteractiveSvgEmbed::buildCaption( 'x', '', '' )
		);
	}

	public function testInteractiveHotspotsDetection(): void {
		$hotspot = '<svg xmlns="http://www.w3.org/2000/svg" '
			. 'xmlns:inkscape="http://www.inkscape.org/namespaces/inkscape">'
			. '<g inkscape:label="hotspot-a"><circle r="4"/></g></svg>';
		$this->assertTrue( InteractiveSvgEmbed::hasInteractiveHotspots( $hotspot ) );

		// Single quotes, whitespace around `=`, multiline tags, and multiple
		// attributes before the label all match the contract.
		$this->assertTrue( InteractiveSvgEmbed::hasInteractiveHotspots(
			"<svg><g id=\"x\" inkscape:label = 'hotspot-a'/></svg>"
		) );
		$this->assertTrue( InteractiveSvgEmbed::hasInteractiveHotspots(
			"<svg>\n<g\n  fill=\"#fff\"\n  inkscape:label=\"hotspot-a\">\n</g></svg>"
		) );
		// The client restores xmlns:inkscape after DOMPurify, so an undeclared
		// prefix still works and must be detected.
		$this->assertTrue( InteractiveSvgEmbed::hasInteractiveHotspots(
			'<svg><g inkscape:label="hotspot-a"/></svg>'
		) );
	}

	public function testNonInteractiveSvgIsNotDetected(): void {
		// Bubble-only, bare `label`, wrong value, non-inkscape attr.
		$this->assertFalse( InteractiveSvgEmbed::hasInteractiveHotspots(
			'<svg><g inkscape:label="bubble-a"/></svg>'
		) );
		$this->assertFalse( InteractiveSvgEmbed::hasInteractiveHotspots(
			'<svg><g label="hotspot-a"/></svg>'
		) );
		$this->assertFalse( InteractiveSvgEmbed::hasInteractiveHotspots(
			'<svg><g inkscape:label="hotspot"/></svg>'
		) );
		$this->assertFalse( InteractiveSvgEmbed::hasInteractiveHotspots(
			'<svg><g inkscape:label="Hotspot-a"/></svg>'
		) );
		// Commented-out markup, CDATA and text content do not count.
		$this->assertFalse( InteractiveSvgEmbed::hasInteractiveHotspots(
			'<svg><!-- <g inkscape:label="hotspot-a"/> --></svg>'
		) );
		$this->assertFalse( InteractiveSvgEmbed::hasInteractiveHotspots(
			'<svg><style><![CDATA[ g inkscape:label="hotspot-a" ]]></style></svg>'
		) );
		$this->assertFalse( InteractiveSvgEmbed::hasInteractiveHotspots(
			'<svg><text>inkscape:label="hotspot-a"</text></svg>'
		) );
		$this->assertFalse( InteractiveSvgEmbed::hasInteractiveHotspots( '<svg></svg>' ) );
	}
}
