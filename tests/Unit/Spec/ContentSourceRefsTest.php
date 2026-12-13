<?php

declare( strict_types = 1 );

namespace Tests\Unit\Spec;

use EmbeddableContent\Spec\ContentSourceRefs;
use PHPUnit\Framework\TestCase;

/**
 * @covers \EmbeddableContent\Spec\ContentSourceRefs
 * @license GPL-2.0-or-later
 */
class ContentSourceRefsTest extends TestCase {

	public function testExtractsCiteIdsFromRefs(): void {
		$this->assertSame(
			[ 'Q4666' ],
			ContentSourceRefs::extract( 'History<ref>{{#cite:Q4666}}</ref>' )
		);
	}

	public function testExtractsSeveralRefsAndDeduplicates(): void {
		$text = '<ref>{{#cite:Q1}}</ref><ref name="a">{{#cite:Q2}}</ref>'
			. '<ref>{{#cite:Q1}}</ref>';
		$this->assertSame( [ 'Q1', 'Q2' ], ContentSourceRefs::extract( $text ) );
	}

	public function testAcceptsPipeArgumentsAndLowercaseIds(): void {
		$this->assertSame(
			[ 'Q9' ],
			ContentSourceRefs::extract( '<ref>{{#cite:q9|loc=p. 3}}</ref>' )
		);
	}

	public function testCombinesSeveralTextsInFirstSeenOrder(): void {
		$this->assertSame(
			[ 'Q1', 'Q2', 'Q3' ],
			ContentSourceRefs::extract(
				'<ref>{{#cite:Q1}}</ref>',
				'<ref>{{#cite:Q2}}</ref>',
				'<ref>{{#cite:Q3}}</ref>'
			)
		);
	}

	public function testIgnoresBareCiteWithoutRef(): void {
		$this->assertSame( [], ContentSourceRefs::extract( 'Bare {{#cite:Q5}}' ) );
	}

	public function testIgnoresSelfClosingAndCitationlessRefs(): void {
		$this->assertSame( [], ContentSourceRefs::extract( '<ref name="a" />' ) );
		$this->assertSame( [], ContentSourceRefs::extract( '<ref>plain note</ref>' ) );
	}

	public function testEmptyInput(): void {
		$this->assertSame( [], ContentSourceRefs::extract() );
		$this->assertSame( [], ContentSourceRefs::extract( '' ) );
	}

}
