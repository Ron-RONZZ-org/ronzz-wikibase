<?php

declare( strict_types = 1 );

namespace Tests\Unit;

use EmbeddableContent\Flow\FieldContract;
use EmbeddableContent\Flow\SemanticEntityFieldMap;
use MediaWiki\Extension\Lego\LegoFieldMap;
use PHPUnit\Framework\TestCase;

/**
 * The LEGO set field vocabulary carries the cover facts (intended age, set
 * number) through action=addlego, the semantic-entity flow and the contract.
 *
 * @license GPL-2.0-or-later
 */
class LegoFieldMapTest extends TestCase {

	public function testIntendedAgeAndSetNumberAreStringCoverFields(): void {
		foreach ( [ 'intendedAge', 'setNumber' ] as $field ) {
			$this->assertContains( $field, LegoFieldMap::ALL_FIELDS );
			$this->assertContains( $field, LegoFieldMap::CLEARABLE_FIELDS );
			$this->assertContains( $field, SemanticEntityFieldMap::ALL_FIELDS );
			$this->assertContains( $field, SemanticEntityFieldMap::fieldsForKind( 'lego-set' ) );
			$this->assertFalse( SemanticEntityFieldMap::isEntityTyped( $field ) );
		}
		$contract = FieldContract::toArray();
		foreach ( [ 'intendedAge', 'setNumber' ] as $field ) {
			$this->assertArrayHasKey( $field, $contract['flows']['lego']['kinds']['lego-set']['properties'] );
			$this->assertContains( $field, $contract['flows']['lego']['clearableFields'] );
			$this->assertArrayHasKey(
				$field,
				$contract['flows']['semantic-entity']['kinds']['lego-set']['properties']
			);
		}
	}
}
