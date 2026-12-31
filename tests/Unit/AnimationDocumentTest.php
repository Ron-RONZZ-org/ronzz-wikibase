<?php

declare( strict_types = 1 );

namespace Tests\Unit;

use MediaWiki\Extension\RawHtmlSandboxRenderer\DocumentMetadata;
use PHPUnit\Framework\TestCase;

/**
 * Pure-PHP tests for the metadata an animation page declares about itself.
 *
 * @covers \MediaWiki\Extension\RawHtmlSandboxRenderer\DocumentMetadata
 * @license GPL-2.0-or-later
 */
final class AnimationDocumentTest extends TestCase {

	public function testHtmlPagesGetHtml(): void {
		$this->assertSame( 'text/html; charset=utf-8', DocumentMetadata::mimeFor( 'PolymerBasics/Newman' ) );
	}

	public function testJsPagesGetJavascript(): void {
		$this->assertSame(
			'text/javascript; charset=utf-8',
			DocumentMetadata::mimeFor( 'Lib/gsap-1.19.0.js' )
		);
		$this->assertSame(
			'text/javascript; charset=utf-8',
			DocumentMetadata::mimeFor( 'Lib/UPPER.JS' )
		);
	}

	public function testTitleIsExtracted(): void {
		$this->assertSame(
			'Butane Newman projections',
			DocumentMetadata::extractTitle(
				'<!DOCTYPE html><html><head><title>Butane Newman projections</title></head></html>'
			)
		);
	}

	public function testTitleIsEntityDecodedAndWhitespaceCollapsed(): void {
		$this->assertSame(
			'Shape, size & structure',
			DocumentMetadata::extractTitle(
				"<title>\n  Shape, size &amp;\n  structure\n</title>"
			)
		);
	}

	public function testTitleIgnoresInnerMarkup(): void {
		$this->assertSame(
			'Plain',
			DocumentMetadata::extractTitle( '<title><b>Plain</b></title>' )
		);
	}

	public function testMissingTitleIsNull(): void {
		$this->assertNull( DocumentMetadata::extractTitle( '<html><body>no head</body></html>' ) );
		$this->assertNull( DocumentMetadata::extractTitle( '<title>   </title>' ) );
	}

	public function testLongTitleIsTruncated(): void {
		$title = DocumentMetadata::extractTitle(
			'<title>' . str_repeat( 'a', DocumentMetadata::TITLE_LIMIT + 50 ) . '</title>'
		);
		$this->assertSame( DocumentMetadata::TITLE_LIMIT, mb_strlen( (string)$title ) );
	}

	public function testDescriptionIsExtracted(): void {
		$this->assertSame(
			'An interactive torsion-angle demo.',
			DocumentMetadata::extractDescription(
				'<meta name="description" content="An interactive torsion-angle demo.">'
			)
		);
	}

	public function testDescriptionAcceptsReversedAttributeOrder(): void {
		$this->assertSame(
			'reversed',
			DocumentMetadata::extractDescription( "<meta content='reversed' name='description'>" )
		);
	}

	public function testDescriptionAcceptsOtherMetaTagsFirst(): void {
		$this->assertSame(
			'the one',
			DocumentMetadata::extractDescription(
				'<meta charset="utf-8"><meta name="viewport" content="width=device-width">'
				. '<meta name="description" content="the one">'
			)
		);
	}

	public function testMissingDescriptionIsNull(): void {
		$this->assertNull( DocumentMetadata::extractDescription( '<meta charset="utf-8">' ) );
		$this->assertNull( DocumentMetadata::extractDescription( '<meta name="description" content="">' ) );
	}

	public function testViewportIsExtracted(): void {
		$this->assertSame(
			[ 720, 520 ],
			DocumentMetadata::extractViewport( '<meta name="animation-viewport" content="720x520">' )
		);
		$this->assertSame(
			[ 680, 420 ],
			DocumentMetadata::extractViewport( '<meta name="animation-viewport" content=" 680 × 420 ">' )
		);
	}

	public function testInvalidViewportIsNull(): void {
		$this->assertNull( DocumentMetadata::extractViewport( '<meta charset="utf-8">' ) );
		$this->assertNull(
			DocumentMetadata::extractViewport( '<meta name="animation-viewport" content="auto">' )
		);
		$this->assertNull(
			DocumentMetadata::extractViewport( '<meta name="animation-viewport" content="9999x520">' )
		);
		$this->assertNull(
			DocumentMetadata::extractViewport( '<meta name="animation-viewport" content="0x0">' )
		);
	}

	public function testLooksLikeHtmlDetectsACompleteDocument(): void {
		$this->assertTrue( DocumentMetadata::looksLikeHtml( '<!DOCTYPE html><html><body>x</body></html>' ) );
		$this->assertTrue( DocumentMetadata::looksLikeHtml( '<HTML>' ) );
		$this->assertFalse( DocumentMetadata::looksLikeHtml( 'window.x = 1;' ) );
		$this->assertFalse( DocumentMetadata::looksLikeHtml( 'Just a docs page.' ) );
	}

	public function testDownloadNameNormalisesTheDbKey(): void {
		$this->assertSame(
			'PolymerBasics_Synthesis.html',
			DocumentMetadata::downloadName( 'PolymerBasics/Synthesis' )
		);
		$this->assertSame(
			'Lib_gsap-1.19.0.js',
			DocumentMetadata::downloadName( 'Lib/gsap-1.19.0.js' )
		);
		$this->assertSame( 'Foo.html', DocumentMetadata::downloadName( 'Foo' ) );
		$this->assertSame( 'animation.html', DocumentMetadata::downloadName( '' ) );
	}

	public function testCenteringStyleIsInsertedBeforeTheHeadEnd(): void {
		$html = '<!DOCTYPE html><html><head><title>x</title></head><body>x</body></html>';
		$out = DocumentMetadata::withCenteringStyle( $html );
		$this->assertStringContainsString( 'id="wb-animation-center"', $out );
		$this->assertLessThan( strpos( $out, '</head>' ), strpos( $out, 'wb-animation-center' ) );
		$this->assertStringContainsString( DocumentMetadata::CENTERING_CSS, $out );
	}

	public function testCenteringStyleIsIdempotent(): void {
		$html = '<!DOCTYPE html><html><head></head><body>x</body></html>';
		$once = DocumentMetadata::withCenteringStyle( $html );
		$this->assertSame( $once, DocumentMetadata::withCenteringStyle( $once ) );
		$this->assertSame( 1, substr_count( $once, 'id="wb-animation-center"' ) );
	}

	public function testCenteringStyleFallsBackToAfterBodyOrTheStart(): void {
		$out = DocumentMetadata::withCenteringStyle( '<!DOCTYPE html><html><body>x</body></html>' );
		$this->assertLessThan( strpos( $out, '>x<' ), strpos( $out, 'wb-animation-center' ) );

		$out = DocumentMetadata::withCenteringStyle( '<div>x</div>' );
		$this->assertStringStartsWith( '<style id="wb-animation-center">', $out );
	}

	public function testCspMetaIsInsertedBeforeTheHeadEnd(): void {
		$out = DocumentMetadata::withCspMeta(
			'<!DOCTYPE html><html><head><title>x</title></head><body>y</body></html>',
			"default-src 'none'; script-src 'unsafe-inline'"
		);
		$this->assertStringContainsString( 'id="wb-animation-csp"', $out );
		$this->assertStringContainsString(
			'content="default-src &apos;none&apos;; script-src &apos;unsafe-inline&apos;"',
			$out
		);
		$this->assertLessThan( strpos( $out, '</head>' ), strpos( $out, 'wb-animation-csp' ) );
	}

	public function testCspMetaIsIdempotent(): void {
		$once = DocumentMetadata::withCspMeta( '<html><head></head></html>', "default-src 'none'" );
		$twice = DocumentMetadata::withCspMeta( $once, "default-src 'none'" );
		$this->assertSame( $once, $twice );
	}

	public function testCspMetaAddsAHeadToAHeadlessDocument(): void {
		$out = DocumentMetadata::withCspMeta( '<html><body>x</body></html>', "default-src 'none'" );
		$this->assertStringContainsString( '<head><meta id="wb-animation-csp"', $out );
	}

	public function testPageLinkIsInsertedBeforeTheBodyEndAndEscaped(): void {
		$out = DocumentMetadata::withPageLink(
			'<!DOCTYPE html><html><body>x</body></html>',
			'https://wiki.example/Animation:A?x=1&y=2',
			'Animation info'
		);
		$this->assertStringContainsString( 'id="wb-animation-page-link"', $out );
		$this->assertStringContainsString( 'href="https://wiki.example/Animation:A?x=1&amp;y=2"', $out );
		$this->assertStringContainsString( '>Animation info</a>', $out );
		$this->assertLessThan( strpos( $out, '</body>' ), strpos( $out, 'wb-animation-page-link' ) );
	}

	public function testPageLinkIsIdempotentAndAppendsWithoutABody(): void {
		$once = DocumentMetadata::withPageLink( '<div>x</div>', '/wiki/Animation:X', 'Animation info' );
		$this->assertStringEndsWith( '</a></p>', $once );
		$this->assertSame( $once, DocumentMetadata::withPageLink( $once, '/wiki/Animation:X', 'Animation info' ) );
		$this->assertSame( 1, substr_count( $once, 'id="wb-animation-page-link"' ) );
	}

	public function testFrameCreditIsInjectedIntoHeadAndBody(): void {
		$out = DocumentMetadata::withFrameCredit(
			'<!DOCTYPE html><html><head><title>x</title></head><body><p>x</p></body></html>',
			'<a href="/wiki/Animation:A" target="_blank">Rong (2026) — CC BY-NC-SA 4.0</a>'
		);
		$this->assertStringContainsString( 'id="wb-animation-credit-style"', $out );
		$this->assertStringContainsString( 'id="wb-animation-credit"', $out );
		$this->assertStringContainsString( 'target="_blank"', $out );
		$this->assertLessThan( strpos( $out, '</head>' ), strpos( $out, 'wb-animation-credit-style' ) );
		$this->assertLessThan( strpos( $out, '</body>' ), strpos( $out, 'wb-animation-credit"' ) );
	}

	public function testFrameCreditIsIdempotentAndAppendsWithoutABody(): void {
		$once = DocumentMetadata::withFrameCredit( '<div>x</div>', '<a href="/x">A — L</a>' );
		$this->assertStringContainsString( 'id="wb-animation-credit"', $once );
		$this->assertSame( $once, DocumentMetadata::withFrameCredit( $once, '<a href="/x">A — L</a>' ) );
		$this->assertSame( 1, substr_count( $once, 'id="wb-animation-credit"' ) );
		$this->assertStringEndsWith( '</div>', $once );
	}

	public function testFrameCreditDoesNothingWithoutACredit(): void {
		$html = '<html><head></head><body>x</body></html>';
		$this->assertSame( $html, DocumentMetadata::withFrameCredit( $html, '' ) );
	}

	public function testEmptyFaviconLinkIsInsertedInTheHead(): void {
		$out = DocumentMetadata::withEmptyIcon( '<html><head><title>x</title></head><body>y</body></html>' );
		$this->assertStringContainsString( 'id="wb-animation-favicon" rel="icon" href="data:,"', $out );
		$this->assertLessThan( strpos( $out, '</head>' ), strpos( $out, 'wb-animation-favicon' ) );
	}

	public function testEmptyFaviconLinkIsIdempotentAndHandlesNoHead(): void {
		$once = DocumentMetadata::withEmptyIcon( '<div>x</div>' );
		$this->assertStringContainsString( 'rel="icon" href="data:,"', $once );
		$this->assertSame( $once, DocumentMetadata::withEmptyIcon( $once ) );
		$this->assertSame( 1, substr_count( $once, 'wb-animation-favicon' ) );
		$body = DocumentMetadata::withEmptyIcon( '<html><body>x</body></html>' );
		$this->assertLessThan( strpos( $body, '</body>' ), strpos( $body, 'wb-animation-favicon' ) );
	}

	public function testMetadataBeyondTheHeadLimitIsIgnored(): void {
		$padding = str_repeat( 'x', DocumentMetadata::HEAD_LIMIT );
		$this->assertNull(
			DocumentMetadata::extractTitle( $padding . '<title>too late</title>' )
		);
		$this->assertNull(
			DocumentMetadata::extractDescription(
				$padding . '<meta name="description" content="too late">'
			)
		);
	}
}
