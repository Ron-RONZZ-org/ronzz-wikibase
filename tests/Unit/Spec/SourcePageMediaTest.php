<?php

declare( strict_types = 1 );

namespace Tests\Unit\Spec;

use EmbeddableContent\Spec\SourcePageMedia;
use PHPUnit\Framework\TestCase;

/**
 * @covers \EmbeddableContent\Spec\SourcePageMedia
 * @license GPL-2.0-or-later
 */
final class SourcePageMediaTest extends TestCase {

	private const TEXT = "<!-- wb-page:1 -->\nIntroduction text.\n\n"
		. "<!-- wb-page:2 -->\nFigure 3.2: A chart\nSome prose after the figure.\n\n"
		. "<!-- wb-page:3 -->\nTable 2.1: Results\n";

	public function testOutlineMarkersGoToTheStartOfTheirPageBlocksInOrder(): void {
		$outline = [
			[ 'level' => 1, 'title' => 'Introduction', 'page' => 1 ],
			[ 'level' => 2, 'title' => 'Methods', 'page' => 2 ],
			[ 'level' => 2, 'title' => 'Results', 'page' => 2 ],
			[ 'level' => 1, 'title' => 'No page entry', 'page' => null ],
		];
		$result = SourcePageMedia::insertOutlineMarkers( self::TEXT, $outline );
		$this->assertStringContainsString(
			"<!-- wb-page:1 -->\n<!-- wb-section:introduction (1) Introduction -->\nIntroduction text.",
			$result
		);
		$this->assertStringContainsString(
			"<!-- wb-page:2 -->\n"
			. "<!-- wb-section:methods (2) Methods -->\n"
			. "<!-- wb-section:results (3) Results -->\n"
			. "Figure 3.2: A chart",
			$result
		);
		// The page-3 block has no outline entry: unchanged.
		$this->assertStringContainsString( "<!-- wb-page:3 -->\nTable 2.1: Results\n", $result );
		// The skipped entry consumes no number.
		$this->assertStringNotContainsString( '(4)', $result );
	}

	public function testOutlineMarkersLeaveAPageWithoutAnEntryAlone(): void {
		$result = SourcePageMedia::insertOutlineMarkers(
			self::TEXT,
			[ [ 'level' => 1, 'title' => 'Only page three', 'page' => 3 ] ]
		);
		$this->assertStringContainsString(
			"<!-- wb-page:3 -->\n<!-- wb-section:only-page-three (1) Only page three -->\nTable 2.1",
			$result
		);
		$this->assertStringNotContainsString( 'wb-section', substr( $result, 0, 60 ) );
	}

	public function testOutlineMarkersAreNoOpOnEmptyOutlineOrAlreadyMarkedText(): void {
		$this->assertSame( self::TEXT, SourcePageMedia::insertOutlineMarkers( self::TEXT, [] ) );
		$marked = "<!-- wb-page:1 -->\n<!-- wb-section:x (1) X -->\nText\n";
		$outline = [ [ 'level' => 1, 'title' => 'Other', 'page' => 1 ] ];
		$this->assertSame( $marked, SourcePageMedia::insertOutlineMarkers( $marked, $outline ) );
	}

	public function testOutlineMarkersSkipUnknownPageAndBlankTitle(): void {
		$outline = [
			[ 'level' => 1, 'title' => '  ', 'page' => 1 ],
			[ 'level' => 1, 'title' => 'Missing page', 'page' => 99 ],
		];
		$this->assertSame( self::TEXT, SourcePageMedia::insertOutlineMarkers( self::TEXT, $outline ) );
	}

	public function testMediaTokenIsInsertedAtTheTopOfThePageBlockWithoutCaption(): void {
		$token = SourcePageMedia::imageToken( 'fig-p2-1', 'Figure on p. 2' );
		$result = SourcePageMedia::insertMediaToken( self::TEXT, 2, $token, null );
		$this->assertStringContainsString(
			"<!-- wb-page:2 -->\n\n![Figure on p. 2](media/fig-p2-1)\nFigure 3.2: A chart",
			$result
		);
		// Other pages are untouched.
		$this->assertStringContainsString( "<!-- wb-page:1 -->\nIntroduction text.\n", $result );
		$this->assertStringContainsString( "<!-- wb-page:3 -->\nTable 2.1: Results\n", $result );
	}

	public function testMediaTokenFollowsTheCaptionWhenFoundInItsPageBlock(): void {
		$token = SourcePageMedia::imageToken( 'fig-3-2', 'Figure 3.2: A chart' );
		$result = SourcePageMedia::insertMediaToken(
			self::TEXT,
			2,
			$token,
			'Figure 3.2: A chart'
		);
		$this->assertStringContainsString(
			"<!-- wb-page:2 -->\nFigure 3.2: A chart\n\n![Figure 3.2: A chart](media/fig-3-2)\nSome prose after the figure.",
			$result
		);
	}

	public function testCaptionAbsentFromThePageBlockFallsBackToTheBlockTop(): void {
		$token = SourcePageMedia::imageToken( 'tab-2-1', 'Table 2.1: Results' );
		$result = SourcePageMedia::insertMediaToken(
			self::TEXT,
			1,
			$token,
			'Table 2.1: Results'
		);
		$this->assertStringContainsString(
			"<!-- wb-page:1 -->\n\n![Table 2.1: Results](media/tab-2-1)\nIntroduction text.",
			$result
		);
	}

	public function testUnknownPageAppendsTheToken(): void {
		$token = SourcePageMedia::imageToken( 'fig-p9-1', 'Figure on p. 9' );
		$result = SourcePageMedia::insertMediaToken( self::TEXT, 9, $token, 'nope' );
		$this->assertStringEndsWith( "\n\n![Figure on p. 9](media/fig-p9-1)\n", $result );
	}

	public function testAnExistingTokenIsNotInsertedTwice(): void {
		$token = SourcePageMedia::imageToken( 'fig-p2-1', 'Figure on p. 2' );
		$once = SourcePageMedia::insertMediaToken( self::TEXT, 2, $token, null );
		$twice = SourcePageMedia::insertMediaToken( $once, 2, $token, null );
		$this->assertSame( $once, $twice );
	}

	public function testAltTextFallsBackByKind(): void {
		$this->assertSame( 'Figure 3.2: A chart', SourcePageMedia::altText( '  Figure 3.2: A chart ', 'figure', 2 ) );
		$this->assertSame( 'Figure on p. 5', SourcePageMedia::altText( '', 'figure', 5 ) );
		$this->assertSame( 'Table on p. 5', SourcePageMedia::altText( '', 'table', 5 ) );
	}

	public function testImageTokenStripsCaptionBrackets(): void {
		$this->assertSame(
			'![Figure 1: A x chart](media/fig-1)',
			SourcePageMedia::imageToken( 'fig-1', 'Figure 1: A [x] chart' )
		);
		$this->assertSame(
			'![Figure 1: A x chart](media/fig-1)',
			SourcePageMedia::imageToken( 'fig-1', "Figure 1:\nA [x] chart" )
		);
	}
}
