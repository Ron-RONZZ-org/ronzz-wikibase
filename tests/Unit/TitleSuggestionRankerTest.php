<?php

declare( strict_types = 1 );

namespace Tests\Unit;

use EmbeddableContent\Search\TitleSuggestionRanker;
use PHPUnit\Framework\TestCase;

/**
 * Pure title-suggestion ranking (CONTAINS matches, exact > prefix >
 * contains, earlier position / shorter title tie-breaks). No database.
 *
 * @covers \EmbeddableContent\Search\TitleSuggestionRanker
 * @license GPL-2.0-or-later
 */
final class TitleSuggestionRankerTest extends TestCase {

	private function rows(): array {
		return [
			[ 'title' => 'Shannon information entropy', 'namespace' => 0, 'url' => '/wiki/Shannon_information_entropy' ],
			[ 'title' => 'Entropy', 'namespace' => 0, 'url' => '/wiki/Entropy' ],
			[ 'title' => 'Thermodynamic entropy', 'namespace' => 0, 'url' => '/wiki/Thermodynamic_entropy' ],
			[ 'title' => 'Entropy (disambiguation)', 'namespace' => 0, 'url' => '/wiki/Entropy_(disambiguation)' ],
			[ 'title' => 'Shannon entropy', 'namespace' => 0, 'url' => '/wiki/Shannon_entropy' ],
			[ 'title' => 'Unrelated page', 'namespace' => 0, 'url' => '/wiki/Unrelated_page' ],
		];
	}

	public function testPartialTitleMatchesRankedExactPrefixThenContains(): void {
		$ranked = TitleSuggestionRanker::rank( $this->rows(), 'entropy', 10 );
		$titles = array_column( $ranked, 'title' );
		$this->assertSame( 'Entropy', $titles[0] );
		$this->assertSame( 'Entropy (disambiguation)', $titles[1] );
		$this->assertContains( 'Thermodynamic entropy', $titles );
		$this->assertContains( 'Shannon information entropy', $titles );
		$this->assertContains( 'Shannon entropy', $titles );
		$this->assertNotContains( 'Unrelated page', $titles );
		// A mid-title match is not dropped just because the title does not
		// start with the query letter.
		$this->assertLessThan(
			array_search( 'Thermodynamic entropy', $titles, true ),
			-1
		);
	}

	public function testShorterEarlierPositionWinsWithinContainsTier(): void {
		$ranked = TitleSuggestionRanker::rank( $this->rows(), 'entropy', 10 );
		$titles = array_column( $ranked, 'title' );
		$posShort = array_search( 'Shannon entropy', $titles, true );
		$posLong = array_search( 'Shannon information entropy', $titles, true );
		$this->assertLessThan( $posLong, $posShort );
	}

	public function testLimitAndEmptyTerm(): void {
		$this->assertSame( [ 'Entropy' ], array_column(
			TitleSuggestionRanker::rank( $this->rows(), 'entropy', 1 ), 'title'
		) );
		$this->assertSame( [], TitleSuggestionRanker::rank( $this->rows(), '   ', 10 ) );
	}

	public function testCaseInsensitiveMatch(): void {
		$ranked = TitleSuggestionRanker::rank( $this->rows(), 'SHANNON', 10 );
		$this->assertNotEmpty( $ranked );
		$this->assertSame( 'Shannon entropy', $ranked[0]['title'] );
	}
}
