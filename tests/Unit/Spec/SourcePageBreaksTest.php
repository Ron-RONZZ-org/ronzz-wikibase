<?php

declare( strict_types = 1 );

namespace Tests\Unit\Spec;

use EmbeddableContent\Pdf\PageDelimitedMarkdown;
use EmbeddableContent\Spec\SourcePageBreaks;
use PHPUnit\Framework\TestCase;

/**
 * @covers \EmbeddableContent\Spec\SourcePageBreaks
 * @license GPL-2.0-or-later
 */
final class SourcePageBreaksTest extends TestCase {

	public function testHasPageBreaksDetectsPbElementsOnly(): void {
		$this->assertTrue( SourcePageBreaks::hasPageBreaks( '<article><pb/></article>' ) );
		$this->assertTrue( SourcePageBreaks::hasPageBreaks( '<p>text</p><pb n="3"/>' ) );
		$this->assertFalse( SourcePageBreaks::hasPageBreaks( '<article><p>text</p></article>' ) );
		$this->assertFalse( SourcePageBreaks::hasPageBreaks( '<pbx/>' ) );
	}

	public function testPlaceholdersUseTheNAttributeOrSequence(): void {
		$xml = '<article><p>one</p><pb n="4"/><p>two</p><pb/><p>three</p><pb/></article>';
		$injected = SourcePageBreaks::injectPlaceholders( $xml );
		$this->assertStringContainsString( 'WBPAGEBREAK4END', $injected );
		$this->assertStringContainsString( 'WBPAGEBREAK5END', $injected );
		$this->assertStringContainsString( 'WBPAGEBREAK6END', $injected );
		$this->assertStringNotContainsString( '<pb', $injected );
	}

	public function testSequentialNumbersStartAtOneWithoutNAttributes(): void {
		$injected = SourcePageBreaks::injectPlaceholders( '<pb/><pb/>' );
		$this->assertSame( 'WBPAGEBREAK1ENDWBPAGEBREAK2END', $injected );
	}

	public function testThePairedFormIsReplacedToo(): void {
		$injected = SourcePageBreaks::injectPlaceholders( '<pb n="2"></pb>' );
		$this->assertSame( 'WBPAGEBREAK2END', $injected );
	}

	public function testReplacePlaceholdersEmitsCanonicalPageMarkers(): void {
		$markdown = "WBPAGEBREAK4END\n\nOne\n\nWBPAGEBREAK5END\n\nTwo\n";
		$replaced = SourcePageBreaks::replacePlaceholders( $markdown );
		$this->assertSame(
			"<!-- wb-page:4 -->\n\nOne\n\n<!-- wb-page:5 -->\n\nTwo\n",
			$replaced
		);
		// The output is page-delimited canonical text.
		$pages = PageDelimitedMarkdown::splitPages( $replaced );
		$this->assertSame( [ 4, 5 ], array_keys( $pages ) );
		$this->assertSame( 'One', $pages[4] );
		$this->assertSame( 'Two', $pages[5] );
	}

	public function testPlaceholdersSurviveAnInlineInjectionPoint(): void {
		$xml = '<article><p>before<pb n="2"/>after</p></article>';
		$injected = SourcePageBreaks::injectPlaceholders( $xml );
		$this->assertSame( '<article><p>beforeWBPAGEBREAK2ENDafter</p></article>', $injected );
		$replaced = SourcePageBreaks::replacePlaceholders( 'beforeWBPAGEBREAK2ENDafter' );
		$this->assertSame( "before\n\n<!-- wb-page:2 -->\n\nafter\n", $replaced );
	}

	public function testReplacePlaceholdersWithoutAPlaceholderIsANoOp(): void {
		$markdown = "# A heading\n\ntext\n";
		$this->assertSame( $markdown, SourcePageBreaks::replacePlaceholders( $markdown ) );
	}

	public function testTheRoundTripIsIdempotentForReplace(): void {
		$replaced = SourcePageBreaks::replacePlaceholders( "A\nWBPAGEBREAK2END\nB\n" );
		$this->assertSame( $replaced, SourcePageBreaks::replacePlaceholders( $replaced ) );
	}
}
