<?php

declare( strict_types = 1 );

namespace Tests\Unit\Pdf;

use LibreScienceTools\Pdf\PageDelimitedMarkdown;
use PHPUnit\Framework\TestCase;

/**
 * @covers \LibreScienceTools\Pdf\PageDelimitedMarkdown
 * @license GPL-2.0-or-later
 */
final class PageDelimitedMarkdownTest extends TestCase {

	public function testWrapHtmlPagesNumbersEachPageDiv(): void {
		$html = '<body><div class="page"><p>One</p></div>'
			. '<div class="page"><p>Two</p></div></body>';
		$wrapped = PageDelimitedMarkdown::wrapHtmlPages( $html );
		$this->assertSame( 2, $wrapped['pageCount'] );
		$this->assertStringContainsString( 'WBPAGEMARK1END', $wrapped['html'] );
		$this->assertStringContainsString( 'WBPAGEMARK2END', $wrapped['html'] );
	}

	public function testWrapHtmlPagesWithoutPageDivs(): void {
		$wrapped = PageDelimitedMarkdown::wrapHtmlPages( '<p>No pages</p>' );
		$this->assertSame( 0, $wrapped['pageCount'] );
		$this->assertSame( '<p>No pages</p>', $wrapped['html'] );
	}

	public function testNormalizeMarkersFromTikaMarkdown(): void {
		// Tika converts the document <title> before the first injected marker.
		$markdown = "Book Title\n\nWBPAGEMARK1END\n\nChapter one\n\n"
			. "WBPAGEMARK2END\n\nChapter two\n";
		$normalized = PageDelimitedMarkdown::normalizeMarkers( $markdown );
		$this->assertSame( 2, $normalized['pageCount'] );
		$this->assertStringStartsWith( '<!-- wb-page:1 -->', $normalized['markdown'] );
		$this->assertStringContainsString( "<!-- wb-page:2 -->\nChapter two", $normalized['markdown'] );
		$this->assertStringContainsString( 'Book Title', $normalized['markdown'] );

		$pages = PageDelimitedMarkdown::splitPages( $normalized['markdown'] );
		$this->assertSame( [ 1, 2 ], array_keys( $pages ) );
		$this->assertStringContainsString( 'Book Title', $pages[1] );
		$this->assertStringContainsString( 'Chapter one', $pages[1] );
		$this->assertSame( 'Chapter two', $pages[2] );
	}

	public function testNormalizeMarkersWithoutMarkersKeepsOnePage(): void {
		$normalized = PageDelimitedMarkdown::normalizeMarkers( "Just text\n" );
		$this->assertSame( 1, $normalized['pageCount'] );
		$this->assertSame(
			"<!-- wb-page:1 -->\nJust text",
			$normalized['markdown']
		);
		$this->assertTrue( PageDelimitedMarkdown::hasPageMarkers( $normalized['markdown'] ) );
	}

	public function testSplitPagesWithoutMarkersTreatsWholeTextAsPageOne(): void {
		$pages = PageDelimitedMarkdown::splitPages( "Old flat extraction\n" );
		$this->assertSame( [ 1 => 'Old flat extraction' ], $pages );
		$this->assertSame( 1, PageDelimitedMarkdown::pageCount( 'anything' ) );
	}

	public function testSliceKeepsOnlyRequestedPagesAndMarkers(): void {
		$text = "<!-- wb-page:1 -->\nOne\n\n<!-- wb-page:2 -->\nTwo\n\n"
			. "<!-- wb-page:3 -->\nThree\n";
		$this->assertSame(
			"<!-- wb-page:2 -->\nTwo",
			PageDelimitedMarkdown::slice( $text, 2, 2 )
		);
		$this->assertSame(
			"<!-- wb-page:2 -->\nTwo\n\n<!-- wb-page:3 -->\nThree",
			PageDelimitedMarkdown::slice( $text, 2, 3 )
		);
	}

	public function testOffsetMarkersRenumbersChunkPages(): void {
		$chunk = "<!-- wb-page:1 -->\nOne\n\n<!-- wb-page:2 -->\nTwo\n";
		$this->assertSame(
			"<!-- wb-page:26 -->\nOne\n\n<!-- wb-page:27 -->\nTwo\n",
			PageDelimitedMarkdown::offsetMarkers( $chunk, 25 )
		);
		$this->assertSame( $chunk, PageDelimitedMarkdown::offsetMarkers( $chunk, 0 ) );
	}

	public function testParseFileParamPageSuffixes(): void {
		$this->assertSame(
			[ 'file' => 'File:Book.pdf', 'from' => null, 'to' => null ],
			PageDelimitedMarkdown::parseFileParam( 'File:Book.pdf' )
		);
		$this->assertSame(
			[ 'file' => 'File:Book.pdf', 'from' => 3, 'to' => 3 ],
			PageDelimitedMarkdown::parseFileParam( 'File:Book.pdf/page/3' )
		);
		$this->assertSame(
			[ 'file' => 'File:Book.pdf', 'from' => 3, 'to' => 5 ],
			PageDelimitedMarkdown::parseFileParam( 'File:Book.pdf/page/3-5' )
		);
	}
}
