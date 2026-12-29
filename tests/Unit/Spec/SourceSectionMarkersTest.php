<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Tests\Unit\Spec;

use EmbeddableContent\Spec\SourceSectionMarkers;
use PHPUnit\Framework\TestCase;

/**
 * @covers \EmbeddableContent\Spec\SourceSectionMarkers
 * @license GPL-2.0-or-later
 */
final class SourceSectionMarkersTest extends TestCase {

	private const TEXT = "Preamble before sections\n"
		. "<!-- wb-section:intro (1) Introduction -->\nIntro text\n\n"
		. "<!-- wb-section:methods (2) Methods -- with a note -->\nMethods text\n\n"
		. "<!-- wb-section:results (3) Results -->\nResults text\n";

	public function testParseReadsAnchorNumberTitleAndOffset(): void {
		$sections = SourceSectionMarkers::parse( self::TEXT );
		$this->assertCount( 3, $sections );
		$this->assertSame( 'intro', $sections[0]['anchor'] );
		$this->assertSame( 1, $sections[0]['n'] );
		$this->assertSame( 'Introduction', $sections[0]['title'] );
		$this->assertSame( 'methods', $sections[1]['anchor'] );
		$this->assertSame( 2, $sections[1]['n'] );
		$this->assertStringContainsString( 'Methods', $sections[1]['title'] );
		$this->assertGreaterThan( $sections[0]['offset'], $sections[1]['offset'] );
		$this->assertGreaterThan( $sections[1]['offset'], $sections[2]['offset'] );
	}

	public function testNoMarkersParsesToEmpty(): void {
		$this->assertSame( [], SourceSectionMarkers::parse( "Just text\n" ) );
		$this->assertFalse( SourceSectionMarkers::hasMarkers( "Just text\n" ) );
		$this->assertSame( 0, SourceSectionMarkers::max( [] ) );
		$this->assertTrue( SourceSectionMarkers::hasMarkers( self::TEXT ) );
		$this->assertSame( 3, SourceSectionMarkers::max( SourceSectionMarkers::parse( self::TEXT ) ) );
	}

	public function testMarkerSanitisesTitleAndAnchor(): void {
		$marker = SourceSectionMarkers::marker( 'a b/c', 6, "The determinant -- of a 2 x 2 matrix" );
		$this->assertSame(
			'<!-- wb-section:a-b-c (6) The determinant – of a 2 x 2 matrix -->',
			$marker
		);
		$this->assertSame( 6, SourceSectionMarkers::max( SourceSectionMarkers::parse( $marker ) ) );
	}

	public function testOutlineIsSortedBySequentialNumber(): void {
		$text = "<!-- wb-section:b (2) Second -->\nB\n"
			. "<!-- wb-section:a (1) First -->\nA\n";
		$this->assertSame(
			[
				[ 'n' => 1, 'title' => 'First' ],
				[ 'n' => 2, 'title' => 'Second' ],
			],
			SourceSectionMarkers::outline( SourceSectionMarkers::parse( $text ) )
		);
	}

	public function testSliceReturnsRequestedBlocksAndKeepsMarkers(): void {
		$slice = SourceSectionMarkers::slice( self::TEXT, 2, 3 );
		$this->assertStringContainsString( 'Methods text', $slice );
		$this->assertStringContainsString( 'Results text', $slice );
		$this->assertStringNotContainsString( 'Intro text', $slice );
		$this->assertStringNotContainsString( 'Preamble before sections', $slice );
		$this->assertStringContainsString( '<!-- wb-section:methods (2)', $slice );

		$single = SourceSectionMarkers::slice( self::TEXT, 1, 1 );
		$this->assertStringContainsString( 'Intro text', $single );
		$this->assertStringNotContainsString( 'Methods text', $single );
	}

	public function testSliceWithNoMatchingSectionsIsEmpty(): void {
		$this->assertSame( '', SourceSectionMarkers::slice( self::TEXT, 7, 9 ) );
		$this->assertSame( '', SourceSectionMarkers::slice( "plain text\n", 1, 1 ) );
	}
}
