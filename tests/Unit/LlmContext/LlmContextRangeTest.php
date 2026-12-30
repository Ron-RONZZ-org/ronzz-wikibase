<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Tests\Unit\LlmContext;

use LibreScienceTools\LlmContext\LlmContextRange;
use PHPUnit\Framework\TestCase;

/**
 * @covers \LibreScienceTools\LlmContext\LlmContextRange
 * @license GPL-2.0-or-later
 */
final class LlmContextRangeTest extends TestCase {

	public function testNoParamsIsTheEmptyRange(): void {
		$range = LlmContextRange::fromParams( null, null, null, null );
		$this->assertTrue( $range->isNone() );
		$this->assertNull( $range->kind );
		$this->assertNull( $range->error );
		$this->assertTrue( LlmContextRange::fromParams( '', '  ', '', null )->isNone() );
	}

	public function testPageAndSectionParamsParseRanges(): void {
		$page = LlmContextRange::fromParams( '3', '5', null, null );
		$this->assertSame( 'page', $page->kind );
		$this->assertSame( 3, $page->from );
		$this->assertSame( 5, $page->to );
		$this->assertNull( $page->error );

		$single = LlmContextRange::fromParams( '2', null, null, null );
		$this->assertSame( 2, $single->from );
		$this->assertSame( 2, $single->to );

		$section = LlmContextRange::fromParams( null, null, '4', '6' );
		$this->assertSame( 'section', $section->kind );
		$this->assertSame( 4, $section->from );
		$this->assertSame( 6, $section->to );
	}

	public function testPageAndSectionTogetherAreTheBothError(): void {
		$range = LlmContextRange::fromParams( '1', null, '1', null );
		$this->assertSame( 'both', $range->error );
		$this->assertNull( $range->kind );
	}

	public function testNonNumericBoundIsTheNumberErrorAndNamesTheKind(): void {
		$page = LlmContextRange::fromParams( 'abc', null, null, null );
		$this->assertSame( 'number', $page->error );
		$this->assertSame( 'page', $page->failedKind );

		$to = LlmContextRange::fromParams( '1', 'x', null, null );
		$this->assertSame( 'number', $to->error );
		$this->assertSame( 'page', $to->failedKind );

		$section = LlmContextRange::fromParams( null, null, '2', '3.5' );
		$this->assertSame( 'number', $section->error );
		$this->assertSame( 'section', $section->failedKind );

		$missingStart = LlmContextRange::fromParams( null, '2', null, null );
		$this->assertSame( 'number', $missingStart->error );
		$this->assertSame( 'page', $missingStart->failedKind );
	}

	public function testFromSuffixParamWrapsSourceTextSuffix(): void {
		$range = LlmContextRange::fromSuffixParam( 'File:X.pdf/page/2-4' );
		$this->assertSame( 'page', $range->kind );
		$this->assertSame( 2, $range->from );
		$this->assertSame( 4, $range->to );
		$both = LlmContextRange::fromSuffixParam( 'File:X.pdf/page/1/section/1' );
		$this->assertSame( 'both', $both->error );
	}

	public function testToParsedArrayMatchesSourceRawTextViewInputs(): void {
		$parsed = LlmContextRange::fromParams( '1', '2', null, null )->toParsedArray();
		$this->assertSame(
			[ 'kind' => 'page', 'from' => 1, 'to' => 2, 'error' => null, 'failedKind' => null ],
			$parsed
		);
	}
}
