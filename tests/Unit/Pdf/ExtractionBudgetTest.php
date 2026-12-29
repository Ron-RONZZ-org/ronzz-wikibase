<?php

declare( strict_types = 1 );

namespace Tests\Unit\Pdf;

use LibreScienceTools\Pdf\ExtractionBudget;
use PHPUnit\Framework\TestCase;

/**
 * @covers \LibreScienceTools\Pdf\ExtractionBudget
 * @license GPL-2.0-or-later
 */
final class ExtractionBudgetTest extends TestCase {

	public function testRemainingIsNullWithoutADeadline(): void {
		$this->assertNull( ExtractionBudget::remaining( null, 100.0 ) );
		$this->assertFalse( ExtractionBudget::expired( null, 100.0 ) );
		$this->assertTrue( ExtractionBudget::hasTimeFor( null, 30.0, 100.0 ) );
		$this->assertSame( 45.0, ExtractionBudget::clampTimeout( 45.0, null, 100.0 ) );
	}

	public function testRemainingAndExpiryUseTheInjectedClock(): void {
		$this->assertSame( 30.0, ExtractionBudget::remaining( 130.0, 100.0 ) );
		$this->assertFalse( ExtractionBudget::expired( 130.0, 100.0 ) );
		$this->assertTrue( ExtractionBudget::expired( 130.0, 130.0 ) );
		$this->assertTrue( ExtractionBudget::expired( 130.0, 130.5 ) );
	}

	public function testHasTimeForRequiresAtLeastTheMinimumSplitWindow(): void {
		$this->assertTrue(
			ExtractionBudget::hasTimeFor( 100.0 + 30.0, ExtractionBudget::MIN_SPLIT_SECONDS, 100.0 )
		);
		$this->assertFalse(
			ExtractionBudget::hasTimeFor( 100.0 + 29.9, ExtractionBudget::MIN_SPLIT_SECONDS, 100.0 )
		);
		$this->assertTrue( ExtractionBudget::hasTimeFor( 100.0 + 5.0, 5.0, 100.0 ) );
	}

	public function testClampTimeoutOnlyShortens(): void {
		$this->assertSame(
			10.0,
			ExtractionBudget::clampTimeout( 10.0, 100.0 + 30.0, 100.0 )
		);
		$this->assertSame(
			30.0,
			ExtractionBudget::clampTimeout( 180.0, 100.0 + 30.0, 100.0 )
		);
		// A sub-second remainder clamps to 1 s (0 s means "no cURL timeout").
		$this->assertSame(
			1.0,
			ExtractionBudget::clampTimeout( 180.0, 100.0 + 0.2, 100.0 )
		);
	}
}
