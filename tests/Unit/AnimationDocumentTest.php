<?php

declare( strict_types = 1 );

namespace Tests\Unit;

use MediaWiki\Extension\Animations\AnimationDocument;
use PHPUnit\Framework\TestCase;

/**
 * Pure-PHP tests for the metadata an animation page declares about itself.
 *
 * @covers \MediaWiki\Extension\Animations\AnimationDocument
 * @license GPL-2.0-or-later
 */
final class AnimationDocumentTest extends TestCase {

	public function testHtmlPagesGetHtml(): void {
		$this->assertSame( 'text/html; charset=utf-8', AnimationDocument::mimeFor( 'PolymerBasics/Newman' ) );
	}

	public function testJsPagesGetJavascript(): void {
		$this->assertSame(
			'text/javascript; charset=utf-8',
			AnimationDocument::mimeFor( 'Lib/gsap-1.19.0.js' )
		);
		$this->assertSame(
			'text/javascript; charset=utf-8',
			AnimationDocument::mimeFor( 'Lib/UPPER.JS' )
		);
	}

	public function testTitleIsExtracted(): void {
		$this->assertSame(
			'Butane Newman projections',
			AnimationDocument::extractTitle(
				'<!DOCTYPE html><html><head><title>Butane Newman projections</title></head></html>'
			)
		);
	}

	public function testTitleIsEntityDecodedAndWhitespaceCollapsed(): void {
		$this->assertSame(
			'Shape, size & structure',
			AnimationDocument::extractTitle(
				"<title>\n  Shape, size &amp;\n  structure\n</title>"
			)
		);
	}

	public function testTitleIgnoresInnerMarkup(): void {
		$this->assertSame(
			'Plain',
			AnimationDocument::extractTitle( '<title><b>Plain</b></title>' )
		);
	}

	public function testMissingTitleIsNull(): void {
		$this->assertNull( AnimationDocument::extractTitle( '<html><body>no head</body></html>' ) );
		$this->assertNull( AnimationDocument::extractTitle( '<title>   </title>' ) );
	}

	public function testLongTitleIsTruncated(): void {
		$title = AnimationDocument::extractTitle(
			'<title>' . str_repeat( 'a', AnimationDocument::TITLE_LIMIT + 50 ) . '</title>'
		);
		$this->assertSame( AnimationDocument::TITLE_LIMIT, mb_strlen( (string)$title ) );
	}

	public function testDescriptionIsExtracted(): void {
		$this->assertSame(
			'An interactive torsion-angle demo.',
			AnimationDocument::extractDescription(
				'<meta name="description" content="An interactive torsion-angle demo.">'
			)
		);
	}

	public function testDescriptionAcceptsReversedAttributeOrder(): void {
		$this->assertSame(
			'reversed',
			AnimationDocument::extractDescription( "<meta content='reversed' name='description'>" )
		);
	}

	public function testDescriptionAcceptsOtherMetaTagsFirst(): void {
		$this->assertSame(
			'the one',
			AnimationDocument::extractDescription(
				'<meta charset="utf-8"><meta name="viewport" content="width=device-width">'
				. '<meta name="description" content="the one">'
			)
		);
	}

	public function testMissingDescriptionIsNull(): void {
		$this->assertNull( AnimationDocument::extractDescription( '<meta charset="utf-8">' ) );
		$this->assertNull( AnimationDocument::extractDescription( '<meta name="description" content="">' ) );
	}

	public function testViewportIsExtracted(): void {
		$this->assertSame(
			[ 720, 520 ],
			AnimationDocument::extractViewport( '<meta name="animation-viewport" content="720x520">' )
		);
		$this->assertSame(
			[ 680, 420 ],
			AnimationDocument::extractViewport( '<meta name="animation-viewport" content=" 680 × 420 ">' )
		);
	}

	public function testInvalidViewportIsNull(): void {
		$this->assertNull( AnimationDocument::extractViewport( '<meta charset="utf-8">' ) );
		$this->assertNull(
			AnimationDocument::extractViewport( '<meta name="animation-viewport" content="auto">' )
		);
		$this->assertNull(
			AnimationDocument::extractViewport( '<meta name="animation-viewport" content="9999x520">' )
		);
		$this->assertNull(
			AnimationDocument::extractViewport( '<meta name="animation-viewport" content="0x0">' )
		);
	}

	public function testLooksLikeHtmlDetectsACompleteDocument(): void {
		$this->assertTrue( AnimationDocument::looksLikeHtml( '<!DOCTYPE html><html><body>x</body></html>' ) );
		$this->assertTrue( AnimationDocument::looksLikeHtml( '<HTML>' ) );
		$this->assertFalse( AnimationDocument::looksLikeHtml( 'window.x = 1;' ) );
		$this->assertFalse( AnimationDocument::looksLikeHtml( 'Just a docs page.' ) );
	}

	public function testDownloadNameNormalisesTheDbKey(): void {
		$this->assertSame(
			'PolymerBasics_Synthesis.html',
			AnimationDocument::downloadName( 'PolymerBasics/Synthesis' )
		);
		$this->assertSame(
			'Lib_gsap-1.19.0.js',
			AnimationDocument::downloadName( 'Lib/gsap-1.19.0.js' )
		);
		$this->assertSame( 'Foo.html', AnimationDocument::downloadName( 'Foo' ) );
		$this->assertSame( 'animation.html', AnimationDocument::downloadName( '' ) );
	}

	public function testMetadataBeyondTheHeadLimitIsIgnored(): void {
		$padding = str_repeat( 'x', AnimationDocument::HEAD_LIMIT );
		$this->assertNull(
			AnimationDocument::extractTitle( $padding . '<title>too late</title>' )
		);
		$this->assertNull(
			AnimationDocument::extractDescription(
				$padding . '<meta name="description" content="too late">'
			)
		);
	}
}
