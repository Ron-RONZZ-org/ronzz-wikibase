<?php

declare( strict_types = 1 );

namespace Tests\Unit\Spec;

use LibreScienceTools\Spec\AbstractValue;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the source-abstract row vocabulary (AbstractValue).
 *
 * @covers \LibreScienceTools\Spec\AbstractValue
 * @license GPL-2.0-or-later
 */
final class AbstractValueTest extends TestCase {

	public function testFlatStringIsShorthandForTheDefaultLanguage(): void {
		$this->assertSame(
			[ [ 'language' => 'en', 'text' => 'The abstract.', 'provenance' => '' ] ],
			AbstractValue::normalize( 'The abstract.', 'en' )
		);
		$this->assertSame(
			[ [ 'language' => 'fr', 'text' => 'Le résumé.', 'provenance' => '' ] ],
			AbstractValue::normalize( '  Le résumé.  ', 'fr' )
		);
	}

	public function testJsonArrayStringDecodesToRows(): void {
		$rows = AbstractValue::normalize(
			'[{"language":"en","text":"One."},{"language":"fr","text":"Deux."}]',
			'en'
		);
		$this->assertSame( 'One.', $rows[0]['text'] );
		$this->assertSame( 'Deux.', $rows[1]['text'] );
	}

	public function testTextStartingWithBracketStaysShorthand(): void {
		$rows = AbstractValue::normalize( '[1] A bracket-ish abstract.', 'en' );
		$this->assertSame( 'en', $rows[0]['language'] );
		$this->assertSame( '[1] A bracket-ish abstract.', $rows[0]['text'] );
	}

	public function testEmptyAndUntouchedRows(): void {
		$this->assertSame( [], AbstractValue::normalize( '', 'en' ) );
		$this->assertSame( [], AbstractValue::normalize( null, 'en' ) );
		$rows = AbstractValue::normalize(
			[
				[ 'language' => '', 'text' => '' ],
				[ 'language' => 'en', 'text' => 'Kept.' ],
			],
			'en'
		);
		$this->assertCount( 1, $rows );
		$this->assertSame( 'Kept.', $rows[0]['text'] );
	}

	public function testBlankTextWithALanguageIsAClearInstruction(): void {
		$rows = AbstractValue::normalize( [ [ 'language' => 'fr', 'text' => '' ] ], 'en' );
		$this->assertSame( [ [ 'language' => 'fr', 'text' => '', 'provenance' => '' ] ], $rows );
	}

	public function testRejectsInvalidLanguageDuplicatesAndOrphanText(): void {
		$this->assertIsString(
			AbstractValue::normalize( [ [ 'language' => 'not a code', 'text' => 'X' ] ], 'en' )
		);
		$this->assertIsString(
			AbstractValue::normalize(
				[
					[ 'language' => 'en', 'text' => 'One' ],
					[ 'language' => 'EN', 'text' => 'Two' ],
				],
				'en'
			)
		);
		$this->assertIsString(
			AbstractValue::normalize( [ [ 'language' => '', 'text' => 'Orphan' ] ], 'en' )
		);
		$this->assertIsString(
			AbstractValue::normalize( [ [ 'language' => 'en', 'text' => 'X', 'provenance' => "bad\nsource" ] ], 'en' )
		);
		// The HTMLForm cloner's kind+detail pair is composed and validated.
		$composed = AbstractValue::normalize(
			[ [
				'language' => 'en',
				'text' => 'X',
				'provenanceKind' => 'url',
				'provenanceDetail' => 'https://example.org/paper',
			] ],
			'en'
		);
		$this->assertSame( 'https://example.org/paper', $composed[0]['provenance'] );
		$this->assertIsString(
			AbstractValue::normalize(
				[ [
					'language' => 'en',
					'text' => 'X',
					'provenanceKind' => 'url',
					'provenanceDetail' => 'not a url',
				] ],
				'en'
			)
		);
		$this->assertIsString(
			AbstractValue::normalize(
				[ [
					'language' => 'en',
					'text' => 'X',
					'provenanceKind' => 'other',
					'provenanceDetail' => 'https://example.org/a',
				] ],
				'en'
			)
		);
	}

	public function testDefaultLanguagePrefersTheSourceLanguageThenLabelLanguage(): void {
		$this->assertSame( 'fr', AbstractValue::defaultLanguage( [ 'language' => 'fr', 'labelLanguage' => 'de' ] ) );
		// The "Other" sentinel is not a code — fall back to the label language.
		$this->assertSame( 'de', AbstractValue::defaultLanguage( [ 'language' => 'Other', 'labelLanguage' => 'de' ] ) );
		$this->assertSame( 'en', AbstractValue::defaultLanguage( [] ) );
		$this->assertSame( 'en', AbstractValue::defaultLanguage( [ 'language' => 'Other' ] ) );
	}
}
