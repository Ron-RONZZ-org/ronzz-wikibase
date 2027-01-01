<?php

declare( strict_types = 1 );

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use WikibaseCitation\CitationFormatter;

/**
 * End-to-end formatting tests with real citeproc-php + the vendored CSL
 * styles (requires composer dev deps, no MediaWiki).
 *
 * @license GPL-2.0-or-later
 */
class CitationFormatterTest extends TestCase {

	private const STYLE_DIR = __DIR__ . '/../../extensions/WikibaseCitation/styles';

	private CitationFormatter $formatter;

	protected function setUp(): void {
		$this->formatter = new CitationFormatter( self::STYLE_DIR );
	}

	private function sampleCsl(): array {
		return [
			'type' => 'article',
			'title' => 'The Analytical Engine has no pretensions whatever to originate anything',
			'author' => [ [ 'given' => 'Ada', 'family' => 'Lovelace' ] ],
			'container-title' => 'Notes by the Translator',
			'issued' => [ 'date-parts' => [ [ 1843 ] ] ],
			'URL' => 'https://librescience.org/wiki/Item:Q5',
		];
	}

	public function testJsonStyleReturnsCslJson(): void {
		$out = $this->formatter->format( $this->sampleCsl(), 'json' );
		$this->assertJson( $out );
		$decoded = json_decode( $out, true );
		$this->assertSame( 'article', $decoded['type'] );
	}

	public function testApaStyleRendersAuthorAndTitle(): void {
		$out = $this->formatter->format( $this->sampleCsl(), 'apa', 'text' );
		$this->assertStringContainsString( 'Lovelace', $out );
		$this->assertStringContainsString( 'Analytical Engine', $out );
	}

	public function testApaHtmlFormatKeepsMarkup(): void {
		$out = $this->formatter->format( $this->sampleCsl(), 'apa', 'html' );
		$this->assertStringContainsString( '<', $out );
	}

	public function testLegalCitationUsesTheDeterministicFormat(): void {
		$csl = [
			'type' => 'legislation',
			'title' => 'Article L 111-1',
			'container-title' => "Code de l'éducation",
			'number' => 'LEGITEXT000006071191',
		];
		$this->assertSame(
			"Article L 111-1, in Code de l'éducation, LEGITEXT000006071191.",
			$this->formatter->format( $csl, 'apa', 'text' )
		);
		$this->assertStringContainsString(
			'wikibasecitation-legal',
			$this->formatter->format( $csl, 'vancouver', 'html' )
		);
	}

	public function testChapterWithEditorsRendersApaAndBibtex(): void {
		// The Atkinson & Shiffrin chapter case: a book chapter with editors,
		// authors and a page range.
		$csl = [
			'type' => 'chapter',
			'title' => 'Human memory: A proposed system and its control processes',
			'container-title' => 'The psychology of learning and motivation',
			'author' => [
				[ 'given' => 'R. C.', 'family' => 'Atkinson' ],
				[ 'given' => 'R. M.', 'family' => 'Shiffrin' ],
			],
			'editor' => [
				[ 'given' => 'K. W.', 'family' => 'Spence' ],
				[ 'given' => 'J. T.', 'family' => 'Spence' ],
			],
			'page' => '89-195',
			'issued' => [ 'date-parts' => [ [ 1968 ] ] ],
			'publisher' => 'Academic Press',
		];
		$apa = $this->formatter->format( $csl, 'apa', 'text' );
		$this->assertStringContainsString( 'In K. W. Spence & J. T. Spence (Eds.),', $apa );
		$this->assertStringContainsString( 'Atkinson', $apa );
		$this->assertStringContainsString( 'Shiffrin', $apa );

		$bibtex = $this->formatter->format( $csl, 'bibtex' );
		$this->assertStringStartsWith( '@incollection{', $bibtex );
		$this->assertStringContainsString( 'editor = {Spence, K. W. and Spence, J. T.}', $bibtex );

		$ris = $this->formatter->format( $csl, 'ris' );
		$this->assertStringContainsString( "TY  - CHAP", $ris );
		$this->assertStringContainsString( "A2  - Spence, K. W.", $ris );
	}

	public function testVancouverStyleRenders(): void {
		$out = $this->formatter->format( $this->sampleCsl(), 'vancouver', 'text' );
		$this->assertStringContainsString( 'Lovelace', $out );
		$this->assertStringContainsString( 'Analytical Engine', $out );
	}

	public function testBibtexAndRisArePlainText(): void {
		$this->assertStringStartsWith( '@article{', $this->formatter->format( $this->sampleCsl(), 'bibtex' ) );
		$this->assertStringStartsWith( 'TY  - JOUR', $this->formatter->format( $this->sampleCsl(), 'ris' ) );
	}

	/**
	 * A journal article with 22 authors: APA 7 keeps the first 19 + an
	 * ellipsis + the last, Vancouver keeps the first 6 + et al., and the
	 * native serializers list every author. The type must be
	 * `article-journal` for the serial container to render (the source type
	 * map maps "scholarly article" to it).
	 */
	public function testJournalArticleWithManyAuthors(): void {
		$authors = [];
		for ( $i = 1; $i <= 22; $i++ ) {
			$authors[] = [ 'given' => 'G', 'family' => 'Family' . $i ];
		}
		$csl = [
			'type' => 'article-journal',
			'title' => 'Early identification of autism spectrum disorder',
			'author' => $authors,
			'container-title' => 'Pediatrics',
			'volume' => '136',
			'issue' => 'Supplement_1',
			'page' => 'S10-S40',
			'issued' => [ 'date-parts' => [ [ 2015 ] ] ],
			'DOI' => '10.1542/peds.2014-3667c',
		];

		$apa = $this->formatter->format( $csl, 'apa', 'text' );
		$this->assertStringContainsString( 'Family19', $apa );
		$this->assertStringNotContainsString( 'Family20', $apa );
		$this->assertStringContainsString( 'Family22', $apa );
		$this->assertStringContainsString( 'Pediatrics, 136(Supplement_1)', $apa );
		$this->assertStringNotContainsString( 'In Pediatrics', $apa );

		$vancouver = $this->formatter->format( $csl, 'vancouver', 'text' );
		$this->assertStringContainsString( 'Family6', $vancouver );
		$this->assertStringNotContainsString( 'Family7', $vancouver );
		$this->assertStringContainsString( 'et al', $vancouver );

		$bibtex = $this->formatter->format( $csl, 'bibtex', 'text' );
		$this->assertStringContainsString( 'Family22', $bibtex );
		$this->assertStringContainsString( ' and ', $bibtex );

		$ris = $this->formatter->format( $csl, 'ris', 'text' );
		$this->assertStringContainsString( 'AU  - Family22', $ris );
	}

	public function testUnknownStyleThrows(): void {
		$this->expectException( \RuntimeException::class );
		$this->formatter->format( $this->sampleCsl(), 'nonsense' );
	}

	public function testLegalCaseCitationUsesTheCorpusLabelAsIs(): void {
		$csl = [
			'type' => 'legal_case',
			'title' => 'Conseil constitutionnel, décision n° 85-197 DC du 23 août 1985',
			'authority' => 'Conseil constitutionnel',
			'number' => '85-197',
			'issued' => [ 'date-parts' => [ [ 1985, 8, 23 ] ] ],
		];
		$out = $this->formatter->format( $csl, 'apa', 'text' );
		$this->assertSame( 'Conseil constitutionnel, décision n° 85-197 DC du 23 août 1985.', $out );
	}

	public function testManualLegalCaseComposesTheFrenchCitation(): void {
		$csl = [
			'type' => 'legal_case',
			'title' => 'Loi sur la Nouvelle-Calédonie',
			'authority' => 'Conseil constitutionnel',
			'number' => '85-197',
			'issued' => [ 'date-parts' => [ [ 1985, 8, 23 ] ] ],
		];
		$out = $this->formatter->format( $csl, 'apa', 'text' );
		$this->assertSame(
			'Conseil constitutionnel, n° 85-197, du 23 août 1985, Loi sur la Nouvelle-Calédonie.',
			$out
		);
	}
}
