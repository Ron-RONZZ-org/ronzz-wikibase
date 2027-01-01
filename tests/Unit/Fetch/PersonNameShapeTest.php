<?php

declare( strict_types = 1 );

namespace Tests\Unit\Fetch;

use LibreScienceTools\Fetch\PersonNameShape;
use PHPUnit\Framework\TestCase;

/**
 * Name-shape helpers behind the initials-aware person search.
 *
 * @license GPL-2.0-or-later
 */
final class PersonNameShapeTest extends TestCase {

	public function testSplitSeparatesGivenTokensFromTheFamilyName(): void {
		$this->assertSame(
			[ 'given' => [ 'richard', 'c' ], 'family' => 'atkinson' ],
			PersonNameShape::split( 'Richard C. Atkinson' )
		);
		$this->assertSame(
			[ 'given' => [ 'r', 'c' ], 'family' => 'atkinson' ],
			PersonNameShape::split( 'R.C. Atkinson' )
		);
		$this->assertSame( [ 'given' => [], 'family' => 'plato' ], PersonNameShape::split( 'Plato' ) );
	}

	public function testInitialsQueryDetectsBareInitials(): void {
		$this->assertTrue( PersonNameShape::isInitialsQuery( 'R.C. Atkinson' ) );
		$this->assertTrue( PersonNameShape::isInitialsQuery( 'J. Smith' ) );
		$this->assertFalse( PersonNameShape::isInitialsQuery( 'Richard C. Atkinson' ) );
		$this->assertFalse( PersonNameShape::isInitialsQuery( 'Atkinson' ) );
	}

	public function testIsFullNameRejectsInitialsStubs(): void {
		$this->assertTrue( PersonNameShape::isFullName( 'Richard C. Atkinson' ) );
		$this->assertFalse( PersonNameShape::isFullName( 'R.C. Atkinson' ) );
		$this->assertFalse( PersonNameShape::isFullName( 'Atkinson' ) );
	}

	public function testMatchesInitialsComparesFamilyAndEveryGivenToken(): void {
		$this->assertTrue( PersonNameShape::matchesInitials( 'Richard C. Atkinson', 'R.C. Atkinson' ) );
		$this->assertTrue( PersonNameShape::matchesInitials( 'Robert C. Atkinson', 'R.C. Atkinson' ) );
		// A different family, a missing middle initial, or a non-initial letter:
		$this->assertFalse( PersonNameShape::matchesInitials( 'Richard C. Atkinson', 'R.C. Smith' ) );
		$this->assertFalse( PersonNameShape::matchesInitials( 'Richard Atkinson', 'R.C. Atkinson' ) );
		$this->assertFalse( PersonNameShape::matchesInitials( 'Roger Atkinson', 'R.C. Atkinson' ) );
	}
}
