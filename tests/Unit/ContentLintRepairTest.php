<?php

declare( strict_types = 1 );

namespace Tests\Unit;

use LibreScienceTools\Spec\ContentLintRepair;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../extensions/LibreScienceTools/includes/Spec/ContentLintRepair.php';

/**
 * Pure-PHP tests for the content lint "Repair" target helpers: rule list,
 * offending line span, section lookup over Parser::getFlatSectionInfo's
 * shape.
 *
 * @covers \LibreScienceTools\Spec\ContentLintRepair
 * @license GPL-2.0-or-later
 */
final class ContentLintRepairTest extends TestCase {

	/** @return array<int,array<string,mixed>> */
	private static function problems(): array {
		return [
			[ 'rule' => 'theme-literal', 'line' => 4, 'offset' => 20 ],
			[ 'rule' => 'style-important', 'line' => 5, 'offset' => 42 ],
			[ 'rule' => 'theme-literal', 'line' => 9, 'offset' => 80 ],
		];
	}

	/** @return array<int,array<string,mixed>> */
	private static function sections(): array {
		return [
			[ 'index' => 0, 'offset' => 0 ],
			[ 'index' => 1, 'offset' => 10 ],
			[ 'index' => 2, 'offset' => 50 ],
		];
	}

	public function testRulesAreDistinctInReportOrder(): void {
		$this->assertSame(
			[ 'theme-literal', 'style-important' ],
			ContentLintRepair::rules( self::problems() )
		);
		$this->assertSame( [], ContentLintRepair::rules( [] ) );
	}

	public function testLinesAreTheContiguousFirstToLastSpan(): void {
		$this->assertSame( [ 4, 9 ], ContentLintRepair::lines( self::problems() ) );
		$this->assertNull( ContentLintRepair::lines( [] ) );
	}

	public function testSectionForOffsetPicksTheLastSectionAtOrBefore(): void {
		$sections = self::sections();
		$this->assertSame( 0, ContentLintRepair::sectionForOffset( $sections, 0 )['index'] );
		$this->assertSame( 0, ContentLintRepair::sectionForOffset( $sections, 9 )['index'] );
		$this->assertSame( 1, ContentLintRepair::sectionForOffset( $sections, 10 )['index'] );
		$this->assertSame( 2, ContentLintRepair::sectionForOffset( $sections, 500 )['index'] );
		$this->assertNull( ContentLintRepair::sectionForOffset( [], 3 ) );
	}

	public function testSingleSectionOnlyWhenEveryProblemIsInIt(): void {
		$sections = self::sections();
		$one = [
			[ 'rule' => 'theme-literal', 'line' => 2, 'offset' => 12 ],
			[ 'rule' => 'style-important', 'line' => 3, 'offset' => 30 ],
		];
		$this->assertSame( 1, ContentLintRepair::singleSection( $sections, $one )['index'] );
		// Spans section 1 (offset 12) and section 2 (offset 80).
		$this->assertNull( ContentLintRepair::singleSection( $sections, self::problems() ) );
		// No sections at all → full-page fallback.
		$this->assertNull( ContentLintRepair::singleSection( [], $one ) );
		$this->assertNull( ContentLintRepair::singleSection( $sections, [] ) );
	}

	public function testLineAtOffsetIsOneBased(): void {
		$this->assertSame( 1, ContentLintRepair::lineAtOffset( "a\nb\nc", 0 ) );
		$this->assertSame( 2, ContentLintRepair::lineAtOffset( "a\nb\nc", 2 ) );
		$this->assertSame( 3, ContentLintRepair::lineAtOffset( "a\nb\nc", 4 ) );
		$this->assertSame( 3, ContentLintRepair::lineAtOffset( "a\nb\nc", 999 ) );
	}
}
