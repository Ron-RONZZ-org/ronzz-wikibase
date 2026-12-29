<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Tests\Unit\Spec;

use EmbeddableContent\Spec\SourceSectionMarkers;
use EmbeddableContent\Spec\TexSectionMarkers;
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

	public function testSlugRule(): void {
		$this->assertSame( 'the-determinant', SourceSectionMarkers::slug( 'The Determinant', 1 ) );
		$this->assertSame( 'a-2-b', SourceSectionMarkers::slug( '  A  2 --- B!  ', 3 ) );
		$this->assertSame( 'sec-4', SourceSectionMarkers::slug( '!!!', 4 ) );
		$this->assertSame( 'sec-5', SourceSectionMarkers::slug( '', 5 ) );
		$long = SourceSectionMarkers::slug( str_repeat( 'abcdefghij ', 10 ), 6 );
		$this->assertSame( 48, strlen( $long ) );
		$this->assertStringStartsNotWith( '-', $long );
		$this->assertStringEndsNotWith( '-', $long );
	}

	public function testInsertFromMarkdownHeadingsAddsOneMarkerPerHeading(): void {
		$markdown = "# Introduction\nIntro text.\n\n"
			. "## The Determinant -- a note\nBody.\n\n"
			. "### Sub point ###\nMore.\n";
		$expected = "<!-- wb-section:introduction (1) Introduction -->\n"
			. "# Introduction\nIntro text.\n\n"
			. "<!-- wb-section:the-determinant-a-note (2) The Determinant – a note -->\n"
			. "## The Determinant -- a note\nBody.\n\n"
			. "<!-- wb-section:sub-point (3) Sub point -->\n"
			. "### Sub point ###\nMore.\n";
		$this->assertSame( $expected, SourceSectionMarkers::insertFromMarkdownHeadings( $markdown ) );
		$this->assertSame( 3, SourceSectionMarkers::max(
			SourceSectionMarkers::parse( SourceSectionMarkers::insertFromMarkdownHeadings( $markdown ) )
		) );
	}

	public function testInsertFromMarkdownHeadingsSkipsFencedCodeBlocks(): void {
		$markdown = "# Real heading\n"
			. "```sh\n"
			. "# not a heading\n"
			. "## also not\n"
			. "```\n"
			. "## Second heading\n"
			. "~~~\n"
			. "# tilde fenced, not a heading\n"
			. "~~~\n";
		$out = SourceSectionMarkers::insertFromMarkdownHeadings( $markdown );
		$this->assertStringContainsString( '<!-- wb-section:real-heading (1) Real heading -->', $out );
		$this->assertStringContainsString( '<!-- wb-section:second-heading (2) Second heading -->', $out );
		$this->assertStringNotContainsString( 'not-a-heading', $out );
		$this->assertStringNotContainsString( 'also-not', $out );
		$this->assertStringNotContainsString( 'tilde-fenced', $out );
		$this->assertSame( 2, SourceSectionMarkers::max( SourceSectionMarkers::parse( $out ) ) );
	}

	public function testInsertFromMarkdownHeadingsLeavesAnAlreadyMarkedTextUnchanged(): void {
		$this->assertSame( self::TEXT, SourceSectionMarkers::insertFromMarkdownHeadings( self::TEXT ) );
	}

	public function testInsertFromMarkdownHeadingsIgnoresNonHeadings(): void {
		$markdown = "Just text\n#NoSpace is not a heading\n####### seven hashes\n";
		$this->assertSame( $markdown, SourceSectionMarkers::insertFromMarkdownHeadings( $markdown ) );
		$this->assertFalse( SourceSectionMarkers::hasMarkers(
			SourceSectionMarkers::insertFromMarkdownHeadings( $markdown )
		) );
	}

	public function testInsertFromMarkdownHeadingsFallsBackForNonAsciiHeadings(): void {
		$out = SourceSectionMarkers::insertFromMarkdownHeadings( "# 数学\nText.\n" );
		$this->assertStringContainsString( '<!-- wb-section:sec-1 (1) 数学 -->', $out );
	}

	public function testInsertedMarkersAreParsedAndSliced(): void {
		$out = SourceSectionMarkers::insertFromMarkdownHeadings(
			"# One\nFirst.\n## Two\nSecond.\n"
		);
		$slice = SourceSectionMarkers::slice( $out, 2, 2 );
		$this->assertStringContainsString( 'Second.', $slice );
		$this->assertStringNotContainsString( 'First.', $slice );
	}

	private const TEX = "\\documentclass{article}\n\\begin{document}\n"
		. "% wb-section:intro (1) Introduction\n"
		. "\\section{Introduction}\nIntro text.\n\n"
		. "  % wb-section:methods (2) Methods – with a note\n"
		. "\\section{Methods}\nMethods text.\n\n"
		. "% wb-section:results (3) Results\n"
		. "\\section{Results}\nResults text.\n"
		. "\\end{document}\n";

	public function testParseReadsTexCommentMarkers(): void {
		$this->assertTrue( SourceSectionMarkers::hasMarkers( self::TEX ) );
		$sections = SourceSectionMarkers::parse( self::TEX );
		$this->assertCount( 3, $sections );
		$this->assertSame( 'intro', $sections[0]['anchor'] );
		$this->assertSame( 1, $sections[0]['n'] );
		$this->assertSame( 'Introduction', $sections[0]['title'] );
		$this->assertSame( 'methods', $sections[1]['anchor'] );
		$this->assertSame( 2, $sections[1]['n'] );
		$this->assertSame( 'Methods – with a note', $sections[1]['title'] );
		$this->assertSame( 'results', $sections[2]['anchor'] );
		$this->assertSame( 3, $sections[2]['n'] );
		$this->assertSame( 3, SourceSectionMarkers::max( $sections ) );
		$this->assertGreaterThan( $sections[0]['offset'], $sections[1]['offset'] );
		$this->assertGreaterThan( $sections[1]['offset'], $sections[2]['offset'] );
		// The offset is the start of the marker line.
		$this->assertStringStartsWith(
			'% wb-section:intro (1) Introduction',
			substr( self::TEX, $sections[0]['offset'] )
		);
		// An indented `%` line is still a marker at the start of its line.
		$this->assertStringStartsWith(
			"  % wb-section:methods (2) Methods – with a note",
			substr( self::TEX, $sections[1]['offset'] )
		);
	}

	public function testTexMarkerOutlineAndSlices(): void {
		$sections = SourceSectionMarkers::parse( self::TEX );
		$this->assertSame(
			[
				[ 'n' => 1, 'title' => 'Introduction' ],
				[ 'n' => 2, 'title' => 'Methods – with a note' ],
				[ 'n' => 3, 'title' => 'Results' ],
			],
			SourceSectionMarkers::outline( $sections )
		);

		$slice = SourceSectionMarkers::slice( self::TEX, 2, 2 );
		$this->assertStringContainsString( '% wb-section:methods (2) Methods – with a note', $slice );
		$this->assertStringContainsString( '\\section{Methods}', $slice );
		$this->assertStringContainsString( 'Methods text.', $slice );
		$this->assertStringNotContainsString( 'Intro text.', $slice );
		$this->assertStringNotContainsString( 'Results text.', $slice );

		$range = SourceSectionMarkers::slice( self::TEX, 1, 3 );
		$this->assertStringContainsString( 'Intro text.', $range );
		$this->assertStringContainsString( 'Methods text.', $range );
		$this->assertStringContainsString( 'Results text.', $range );
		$this->assertStringNotContainsString( '\\documentclass', $range );
	}

	public function testTexMarkersInjectedFromLatexAreParsedBack(): void {
		$tex = "\\begin{document}\n"
			. "\\section{The determinant}\n\\label{sec:determinant}\nBody.\n"
			. "\\subsection*{Proof}\nMore.\n"
			. "\\end{document}\n";
		$injected = TexSectionMarkers::injectComments( $tex );
		$this->assertTrue( SourceSectionMarkers::hasMarkers( $injected ) );
		$sections = SourceSectionMarkers::parse( $injected );
		$this->assertCount( 2, $sections );
		$this->assertSame( 'sec-determinant', $sections[0]['anchor'] );
		$this->assertSame( 'The determinant', $sections[0]['title'] );
		$this->assertSame( 'proof', $sections[1]['anchor'] );
		$this->assertSame( 'Proof', $sections[1]['title'] );
		$this->assertStringContainsString( 'Body.', SourceSectionMarkers::slice( $injected, 1, 1 ) );
		$this->assertStringContainsString( 'More.', SourceSectionMarkers::slice( $injected, 2, 2 ) );
	}

	public function testTexAndHtmlMarkersInOneTextAreBothParsedInOrder(): void {
		$text = "<!-- wb-section:a (1) First -->\nFirst.\n"
			. "% wb-section:b (2) Second\nSecond.\n";
		$sections = SourceSectionMarkers::parse( $text );
		$this->assertCount( 2, $sections );
		$this->assertSame( [ 'a', 'b' ], array_column( $sections, 'anchor' ) );
		$this->assertSame( [ 1, 2 ], array_column( $sections, 'n' ) );
		$this->assertStringContainsString( 'Second.', SourceSectionMarkers::slice( $text, 2, 2 ) );
		$this->assertStringNotContainsString( 'First.', SourceSectionMarkers::slice( $text, 2, 2 ) );
	}

	public function testTexMarkerMidLineIsNotASection(): void {
		$tex = "Text mentioning % wb-section:not (1) a marker\nBody.\n";
		$this->assertFalse( SourceSectionMarkers::hasMarkers( $tex ) );
		$this->assertSame( [], SourceSectionMarkers::parse( $tex ) );
	}
}
