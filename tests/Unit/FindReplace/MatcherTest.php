<?php

declare( strict_types = 1 );

namespace Tests\Unit\FindReplace;

use MediaWiki\Extension\FindReplace\Matcher;
use PHPUnit\Framework\TestCase;

/**
 * The pure occurrence/case engine behind Special:FindReplace.
 *
 * @license GPL-2.0-or-later
 */
final class MatcherTest extends TestCase {

	public function testFindsEveryExactOccurrence(): void {
		$matches = Matcher::find( 'a number sequence and a number sequence', 'number sequence', false, false );
		$this->assertCount( 2, $matches );
		$this->assertSame( 2, $matches[0]['start'] );
		$this->assertSame( 'number sequence', $matches[0]['matched'] );
		$this->assertSame( Matcher::VARIANT_LOWER, $matches[0]['variant'] );
	}

	public function testIgnoreCaseFindsCapitalisedOccurrences(): void {
		$matches = Matcher::find( 'Number sequence then NUMBER SEQUENCE', 'number sequence', false, true );
		$this->assertCount( 2, $matches );
		$this->assertSame( Matcher::VARIANT_CAPITALIZED, $matches[0]['variant'] );
		$this->assertSame( Matcher::VARIANT_UPPER, $matches[1]['variant'] );
	}

	public function testCaseSensitiveMissesOtherCases(): void {
		$this->assertCount( 1, Matcher::find( 'Number sequence and number sequence', 'number sequence', false, false ) );
	}

	public function testRegexMatches(): void {
		$matches = Matcher::find( 'number sequence', 'num\\w+ sequence', true, false );
		$this->assertCount( 1, $matches );
		$this->assertSame( 'number sequence', $matches[0]['matched'] );
	}

	public function testFuzzyFindsAnApproximateWindow(): void {
		$matches = Matcher::find( 'a number sequense', 'number sequence', false, true, 80 );
		$this->assertNotEmpty( $matches );
		$this->assertGreaterThanOrEqual( 80, $matches[0]['score'] );
	}

	public function testAutoCapitalisationFollowsTheMatchedCase(): void {
		$this->assertSame(
			'scalar sequence',
			Matcher::replacementFor( 'number sequence', 'number sequence', 'scalar sequence', true )
		);
		$this->assertSame(
			'Scalar sequence',
			Matcher::replacementFor( 'Number sequence', 'number sequence', 'scalar sequence', true )
		);
		$this->assertSame(
			'SCALAR SEQUENCE',
			Matcher::replacementFor( 'NUMBER SEQUENCE', 'number sequence', 'scalar sequence', true )
		);
	}

	public function testPartialCaseNeedsManualResolution(): void {
		$this->assertNull(
			Matcher::replacementFor( 'Number Sequence', 'number sequence', 'scalar sequence', true )
		);
		$this->assertSame(
			'scalar sequence',
			Matcher::replacementFor( 'Number Sequence', 'number sequence', 'scalar sequence', false )
		);
	}
}
