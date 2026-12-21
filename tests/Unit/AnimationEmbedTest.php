<?php

declare( strict_types = 1 );

namespace Tests\Unit;

use MediaWiki\Extension\RawHtmlSandboxRenderer\DocumentEmbed;
use PHPUnit\Framework\TestCase;

/**
 * Pure-PHP tests for the `{{#animation:}}` embed contract.
 *
 * The MediaWiki-bound paths (the parser function, the special page, the
 * response headers) are covered by tests/e2e/run_animations_e2e.py — this
 * suite has no MediaWiki runtime.
 *
 * @covers \MediaWiki\Extension\RawHtmlSandboxRenderer\DocumentEmbed
 * @license GPL-2.0-or-later
 */
final class AnimationEmbedTest extends TestCase {

	private const BASE = '/wiki/Special:AnimationFrame';

	public function testFrameSrcPinsTheRevision(): void {
		$this->assertSame(
			self::BASE . '/PolymerBasics/Newman?rev=42',
			DocumentEmbed::frameSrc( self::BASE, 'PolymerBasics/Newman', 42 )
		);
	}

	public function testFrameSrcWithoutRevisionHasNoQuery(): void {
		$this->assertSame(
			self::BASE . '/PolymerBasics/Newman',
			DocumentEmbed::frameSrc( self::BASE, 'PolymerBasics/Newman' )
		);
		$this->assertSame(
			self::BASE . '/Foo',
			DocumentEmbed::frameSrc( self::BASE, 'Foo', 0 )
		);
	}

	public function testFrameSrcEncodesEachTitleSegment(): void {
		$this->assertSame(
			self::BASE . '/Polymer%20Basics/Butane%20Newman?rev=7',
			DocumentEmbed::frameSrc( self::BASE, 'Polymer Basics/Butane Newman', 7 )
		);
	}

	public function testFrameSrcSupportsAnIndexPhpBase(): void {
		// $wgArticlePath = "index.php?title=$1" is a legitimate configuration:
		// the subpage extends the title value and the revision joins with `&`.
		$this->assertSame(
			'/index.php?title=Special:AnimationFrame/Tests/E2E&rev=9',
			DocumentEmbed::frameSrc( '/index.php?title=Special:AnimationFrame', 'Tests/E2E', 9 )
		);
		$this->assertSame(
			'/index.php?title=Special:AnimationFrame/Foo',
			DocumentEmbed::frameSrc( '/index.php?title=Special:AnimationFrame', 'Foo' )
		);
	}

	public function testFrameSrcToleratesATrailingSlashOnTheBase(): void {
		$this->assertSame(
			self::BASE . '/Foo',
			DocumentEmbed::frameSrc( self::BASE . '/', 'Foo' )
		);
	}

	public function testIframeCarriesTheIsolationContract(): void {
		$attribs = DocumentEmbed::iframeAttributes(
			'/wiki/Special:AnimationFrame/Foo?rev=1',
			720,
			520,
			DocumentEmbed::SANDBOX,
			'Butane'
		);

		$this->assertSame( 'animation-frame', $attribs['class'] );
		$this->assertSame( '720', $attribs['width'] );
		$this->assertSame( '520', $attribs['height'] );
		// iframe width/height attributes carry no intrinsic ratio; the inline
		// aspect-ratio is what keeps the declared shape when CSS sets
		// width:100% (otherwise the height collapses to the 150px default).
		$this->assertSame( 'aspect-ratio: 720 / 520', $attribs['style'] );
		$this->assertSame( 'lazy', $attribs['loading'] );
		$this->assertSame( 'no-referrer', $attribs['referrerpolicy'] );
		$this->assertSame( 'Butane', $attribs['title'] );
		$this->assertSame( '/wiki/Special:AnimationFrame/Foo?rev=1', $attribs['src'] );
		// The injected authorship line's target=_blank link needs popups; the
		// opaque origin (no allow-same-origin) is still the isolation model.
		$this->assertSame( 'allow-scripts allow-popups', DocumentEmbed::SANDBOX );
		$this->assertSame( DocumentEmbed::SANDBOX, $attribs['sandbox'] );
		$this->assertStringNotContainsString( 'allow-same-origin', $attribs['sandbox'] );
	}

	public function testContainerStyleCapsAtTheNativeWidthAndCentres(): void {
		$this->assertSame(
			'max-width: 580px; margin-inline: auto;',
			DocumentEmbed::containerStyle( 580 )
		);
	}

	public function testSandboxNeverGrantsSameOrigin(): void {
		// The opaque origin is the whole isolation model: same-origin would give
		// the animation the reader's cookies and the wiki DOM.
		$this->assertStringNotContainsString( 'allow-same-origin', DocumentEmbed::SANDBOX );
		// allow-popups is only for the injected authorship line's
		// target=_blank link; the popup inherits the sandbox (no
		// allow-popups-to-escape-sandbox).
		$this->assertSame( 'allow-scripts allow-popups', DocumentEmbed::SANDBOX );
	}

	public function testSizeUsesTheArgumentFirst(): void {
		$this->assertSame(
			[ 640, 400 ],
			DocumentEmbed::resolveSize( 640, 400, [ 800, 600 ], 720, 520 )
		);
	}

	public function testSizeFallsBackToTheDeclaredViewport(): void {
		$this->assertSame(
			[ 800, 600 ],
			DocumentEmbed::resolveSize( null, null, [ 800, 600 ], 720, 520 )
		);
	}

	public function testSizeFallsBackToTheInstanceDefaults(): void {
		$this->assertSame(
			[ 720, 520 ],
			DocumentEmbed::resolveSize( null, null, null, 720, 520 )
		);
	}

	public function testSizeMixesArgumentViewportAndDefault(): void {
		$this->assertSame(
			[ 640, 600 ],
			DocumentEmbed::resolveSize( 640, null, [ 800, 600 ], 720, 520 )
		);
		$this->assertSame(
			[ 800, 400 ],
			DocumentEmbed::resolveSize( null, 400, [ 800, 600 ], 720, 520 )
		);
	}

	/**
	 * @dataProvider sizeBoundsProvider
	 */
	public function testSizeBounds( int $size, bool $expected ): void {
		$this->assertSame( $expected, DocumentEmbed::isValidSize( $size ) );
	}

	/** @return array<string,array{0:int,1:bool}> */
	public static function sizeBoundsProvider(): array {
		return [
			'zero is invalid' => [ 0, false ],
			'negative is invalid' => [ -1, false ],
			'one pixel is valid' => [ 1, true ],
			'the maximum is valid' => [ DocumentEmbed::MAX_SIZE, true ],
			'above the maximum is invalid' => [ DocumentEmbed::MAX_SIZE + 1, false ],
		];
	}
}
