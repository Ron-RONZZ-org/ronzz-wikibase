<?php

declare( strict_types = 1 );

namespace Tests\Unit\Spec;

use EmbeddableContent\Spec\TexSectionMarkers;
use PHPUnit\Framework\TestCase;

/**
 * @covers \EmbeddableContent\Spec\TexSectionMarkers
 * @license GPL-2.0-or-later
 */
final class TexSectionMarkersTest extends TestCase {

	public function testInsertsCommentsBeforeSectioningCommandsWithLabelAnchor(): void {
		$tex = "\\begin{document}\n"
			. "\\section{The determinant}\n"
			. "\\label{sec:determinant}\n"
			. "Body text.\n"
			. "\\subsection*{Proof}\n"
			. "More text.\n";
		$this->assertSame(
			"\\begin{document}\n"
			. "% wb-section:sec-determinant (1) The determinant\n"
			. "\\section{The determinant}\n"
			. "\\label{sec:determinant}\n"
			. "Body text.\n"
			. "% wb-section:proof (2) Proof\n"
			. "\\subsection*{Proof}\n"
			. "More text.\n",
			TexSectionMarkers::injectComments( $tex )
		);
	}

	public function testNumbersEverySectioningLevelInDocumentOrder(): void {
		$tex = "\\part{One}\n\\chapter{Two}\n\\section{Three}\n"
			. "\\subsection{Four}\n\\subsubsection{Five}\n";
		$out = TexSectionMarkers::injectComments( $tex );
		$lines = explode( "\n", $out );
		$markers = array_values( array_filter( $lines, static fn ( string $l ): bool => str_starts_with( $l, '% wb-section:' ) ) );
		$this->assertCount( 5, $markers );
		$this->assertStringContainsString( '(1) One', $markers[0] );
		$this->assertStringContainsString( '(2) Two', $markers[1] );
		$this->assertStringContainsString( '(3) Three', $markers[2] );
		$this->assertStringContainsString( '(4) Four', $markers[3] );
		$this->assertStringContainsString( '(5) Five', $markers[4] );
		foreach ( $markers as $marker ) {
			// No \label follows, so the anchor is the heading slug.
			$this->assertMatchesRegularExpression( '/^% wb-section:(one|two|three|four|five) \(\d+\) /', $marker );
		}
	}

	public function testLabelOnTheSameLineWins(): void {
		$out = TexSectionMarkers::injectComments(
			"\\section{Introduction}\\label{introduction} % a comment\nBody.\n"
		);
		$this->assertStringStartsWith(
			"% wb-section:introduction (1) Introduction\n\\section{Introduction}\\label{introduction}",
			$out
		);
	}

	public function testLabelIsTakenFromTheFirstNonEmptyLineOnly(): void {
		$out = TexSectionMarkers::injectComments(
			"\\section{Introduction}\n\n\n  \\label{intro}\nBody.\n"
		);
		$this->assertStringContainsString( '% wb-section:intro (1) Introduction', $out );

		// A label further down (after body text) is NOT this section's label.
		$out = TexSectionMarkers::injectComments(
			"\\section{Introduction}\n\\label{intro}\nBody.\n\\label{other}\n"
		);
		$this->assertStringContainsString( '% wb-section:intro (1) Introduction', $out );
		$this->assertStringNotContainsString( 'wb-section:other', $out );
	}

	public function testTitleStripsMarkupButKeepsMath(): void {
		$out = TexSectionMarkers::injectComments(
			"\\section{The \\emph{determinant} of $2\\times2$ matrices}\n"
		);
		$this->assertStringContainsString(
			'% wb-section:the-determinant-of-2-times2-matrices (1) '
			. 'The determinant of $2\times2$ matrices',
			$out
		);
	}

	public function testTitleSanitisesDashesAndWhitespace(): void {
		$out = TexSectionMarkers::injectComments( "\\section{A -- B}\n" );
		$this->assertStringContainsString( '% wb-section:a-b (1) A – B', $out );
	}

	public function testEmptyHeadingFallsBackToASequentialSlug(): void {
		$out = TexSectionMarkers::injectComments( "\\section{}\nBody.\n" );
		$this->assertStringContainsString( '% wb-section:sec-1 (1) ', $out );
	}

	public function testTextWithoutSectioningCommandsIsUnchanged(): void {
		$tex = "Just a paragraph with \\section inside a line.\n";
		$this->assertSame( $tex, TexSectionMarkers::injectComments( $tex ) );
	}

	public function testInjectionIsIdempotent(): void {
		$tex = "\\section{Introduction}\nBody.\n";
		$once = TexSectionMarkers::injectComments( $tex );
		$this->assertSame( $once, TexSectionMarkers::injectComments( $once ) );
	}

	public function testCommandInsideACommentLineIsNotASection(): void {
		$tex = "% \\section{Commented out}\nBody.\n";
		$this->assertSame( $tex, TexSectionMarkers::injectComments( $tex ) );
	}

	public function testNestedBracesAndOptionalShortTitle(): void {
		$out = TexSectionMarkers::injectComments(
			"\\section[Short]{The \\textbf{nested {group}} title}\n"
		);
		$this->assertStringContainsString( '% wb-section:the-nested-group-title (1) The nested group title', $out );
	}

	public function testPlainTitleKeepsEscapedCharacters(): void {
		$this->assertSame( 'Costs of 5% & more', TexSectionMarkers::plainTitle( 'Costs of 5\\% \\& more' ) );
		$this->assertSame( 'A non breaking space', TexSectionMarkers::plainTitle( 'A non~breaking space' ) );
	}
}
