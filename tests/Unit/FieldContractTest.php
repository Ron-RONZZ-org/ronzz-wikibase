<?php

declare( strict_types = 1 );

namespace Tests\Unit;

use EmbeddableContent\Flow\FieldContract;
use EmbeddableContent\Flow\MediaFieldMap;
use EmbeddableContent\Flow\SemanticEntityFieldMap;
use EmbeddableContent\Flow\SourceFieldMap;
use EmbeddableContent\Flow\SpecialContentFieldMap;
use MediaWiki\Extension\Lego\LegoFieldMap;
use PHPUnit\Framework\TestCase;

/**
 * The canonical field-contract artifact: the committed JSON must be the
 * EXACT projection of the field maps, so a field added to a map without
 * re-emitting fails here (CI) instead of silently drifting away from the
 * clients that compile the contract.
 *
 * @license GPL-2.0-or-later
 */
class FieldContractTest extends TestCase {

	private const CONTRACT_PATH = __DIR__ . '/../../extensions/EmbeddableContent/contract/field-contract.json';

	/** Hook ids the MCP implements (the closed vocabulary of the meta-schema). */
	private const HOOK_IDS = [ 'resolve-item-label', 'upload-access-file' ];

	/** Fields the MCP deliberately does not expose; still part of the contract. */
	private const CLIENT_HIDDEN_FIELDS = [ 'pageKind' ];

	public function testCommittedContractIsTheFieldMapProjection(): void {
		$this->assertFileExists(
			self::CONTRACT_PATH,
			'the canonical contract file is missing — run maintenance/emitFieldContract.php'
		);
		$this->assertSame(
			FieldContract::toJson(),
			file_get_contents( self::CONTRACT_PATH ),
			'contract/field-contract.json is stale — run maintenance/emitFieldContract.php and commit it'
		);
	}

	public function testContractIsVersionedAndCarriesAllFlows(): void {
		$contract = json_decode( FieldContract::toJson(), true );
		$this->assertIsArray( $contract );
		$this->assertSame( FieldContract::VERSION, $contract['version'] );
		$this->assertSame( 3, FieldContract::VERSION );
		$this->assertSame(
			[ 'special-content', 'citation-source', 'semantic-entity', 'animation', 'lego' ],
			array_keys( $contract['flows'] )
		);
	}

	public function testEveryFlowIsJsonSchemaWithFieldDefsAndCreateRules(): void {
		$contract = json_decode( FieldContract::toJson(), true );
		foreach ( $contract['flows'] as $flowName => $flow ) {
			$this->assertArrayHasKey( '$defs', $flow, $flowName );
			$this->assertNotEmpty( $flow['$defs'], $flowName );
			$groupKey = isset( $flow['kinds'] ) ? 'kinds' : 'classes';
			$this->assertArrayHasKey( $groupKey, $flow, $flowName );
			$group = $flow[$groupKey];
			$this->assertNotEmpty( $group, $flowName );
			foreach ( $group as $key => $entry ) {
				$this->assertNotEmpty( $entry['properties'], "$flowName/$key properties" );
				$this->assertIsArray( $entry['create'], "$flowName/$key create" );
				foreach ( $entry['properties'] as $field => $prop ) {
					$this->assertSame( [ '$ref' => '#/$defs/' . $field ], $prop, "$flowName/$key/$field" );
					$this->assertArrayHasKey( $field, $flow['$defs'], "$flowName/$field has a \$def" );
				}
			}
			foreach ( $flow['$defs'] as $field => $schema ) {
				$this->assertIsArray( $schema, "$flowName/$field" );
				$this->assertArrayHasKey( 'type', $schema, "$flowName/$field has a type" );
				$this->assertNotEmpty( $schema['description'] ?? '', "$flowName/$field has a description" );
				$this->assertAllowedKeywords( $schema, "$flowName/$field" );
			}
			foreach ( $group as $key => $entry ) {
				$this->assertAllowedKeywords( $entry['create'], "$flowName/$key/create" );
			}
			foreach ( $flow['hooks'] ?? [] as $field => $hookId ) {
				$this->assertArrayHasKey( $field, $flow['$defs'], "$flowName hook names field $field" );
				$this->assertContains( $hookId, self::HOOK_IDS, "$flowName hook $hookId is known" );
			}
			foreach ( $flow['clearableFields'] ?? [] as $field ) {
				$this->assertArrayHasKey( $field, $flow['$defs'], "$flowName clearable $field is a field" );
			}
		}
	}

	public function testEveryFlowFieldMapSchemaMatchesTheFieldsKindsExpose(): void {
		$flows = [
			'special-content' => [
				SpecialContentFieldMap::fieldSchemas(),
				SpecialContentFieldMap::KINDS,
				[ SpecialContentFieldMap::class, 'fieldsForKind' ],
			],
			'citation-source' => [
				SourceFieldMap::fieldSchemas(),
				SourceFieldMap::CLASS_KEYS,
				[ SourceFieldMap::class, 'fieldsForClass' ],
			],
			'semantic-entity' => [
				SemanticEntityFieldMap::fieldSchemas(),
				SemanticEntityFieldMap::KINDS,
				[ SemanticEntityFieldMap::class, 'fieldsForKind' ],
			],
			'animation' => [
				MediaFieldMap::fieldSchemas(),
				[ 'animation' ],
				static fn ( string $kind ): array => MediaFieldMap::ALL_FIELDS,
			],
			'lego' => [
				LegoFieldMap::fieldSchemas(),
				[ 'lego-set' ],
				static fn ( string $kind ): array => LegoFieldMap::ALL_FIELDS,
			],
		];
		foreach ( $flows as $flowName => [ $schemas, $keys, $fieldsOf ] ) {
			$used = [];
			foreach ( $keys as $key ) {
				foreach ( $fieldsOf( $key ) as $field ) {
					$used[$field] = true;
				}
			}
			$this->assertSame(
				[],
				array_diff( array_keys( $used ), array_keys( $schemas ) ),
				"$flowName: fields without a schema"
			);
			$this->assertSame(
				[],
				array_diff( array_keys( $schemas ), array_keys( $used ) ),
				"$flowName: schemas for fields no kind exposes"
			);
		}
	}

	public function testCreateRulesExpressTheDisjunctionsAndConditionals(): void {
		$flows = json_decode( FieldContract::toJson(), true )['flows'];

		// person/fictional-character: givenName OR familyName (not both).
		foreach ( [ 'person', 'fictional-character' ] as $kind ) {
			$this->assertSame(
				[ 'anyOf' => [ [ 'required' => [ 'givenName' ] ], [ 'required' => [ 'familyName' ] ] ] ],
				$flows['semantic-entity']['kinds'][$kind]['create'],
				$kind
			);
		}
		// collective: label unless members are given.
		$this->assertSame(
			[ 'anyOf' => [ [ 'required' => [ 'label' ] ], [ 'required' => [ 'members' ] ] ] ],
			$flows['semantic-entity']['kinds']['collective']['create']
		);
		// citation-source: language "Other" requires otherLanguage.
		$source = $flows['citation-source']['classes']['book']['create'];
		$this->assertSame( [ 'title' ], $source['required'] );
		$this->assertSame( [ 'const' => 'Other' ], $source['if']['properties']['language'] );
		$this->assertSame( [ 'otherLanguage' ], $source['then']['required'] );
		// citation-source: a public access file requires a licence.
		$accessFile = $flows['citation-source']['$defs']['accessFile'];
		$this->assertSame( [ 'filepath' ], $accessFile['required'] );
		$this->assertSame( [ 'const' => false ], $accessFile['if']['properties']['internal'] );
		$this->assertSame( [ 'license' ], $accessFile['then']['required'] );
		// legal provision: referenceCode + content + parent.
		$this->assertSame(
			[ 'referenceCode', 'content', 'parent' ],
			$flows['citation-source']['classes']['law']['create']['required']
		);
		// quotation attribution is wiki-only (inline #cite inference).
		$this->assertSame(
			[ 'label', 'content' ],
			$flows['special-content']['kinds']['quotation']['create']['required']
		);
		$this->assertNotEmpty( $flows['special-content']['kinds']['quotation']['wikiOnly'] );
		// hooks.
		$this->assertSame(
			[ 'programmingLanguage' => 'resolve-item-label' ],
			$flows['semantic-entity']['hooks']
		);
		$this->assertSame(
			[ 'accessFile' => 'upload-access-file' ],
			$flows['citation-source']['hooks']
		);
	}

	public function testSemanticEntityApiParamFieldsAreTheMapMinusTypedParams(): void {
		$apiFields = SemanticEntityFieldMap::apiParamFields();
		$this->assertSame(
			array_values( array_diff( SemanticEntityFieldMap::ALL_FIELDS, SemanticEntityFieldMap::API_TYPED_FIELDS ) ),
			$apiFields
		);
		// Regression: alias (the fictional-character aliases) must be an
		// accepted API param — it was advertised by the discovery endpoint but
		// silently dropped by action=addsemanticentity.
		$this->assertContains( 'alias', $apiFields );
		// pageKind is a typed enum param, not a generic string field.
		$this->assertNotContains( 'pageKind', $apiFields );
		// `statements` is not a supported flow field — a ghost in the old map.
		$this->assertNotContains( 'statements', SemanticEntityFieldMap::ALL_FIELDS );
	}

	/**
	 * The contract uses only JSON Schema draft 2020-12 keywords Ajv 2020 +
	 * ajv-formats validate natively (no custom keywords, no custom formats).
	 *
	 * @param array<string,mixed> $schema
	 */
	private function assertAllowedKeywords( array $schema, string $path ): void {
		$allowed = [
			'$ref', 'type', 'description', 'enum', 'const', 'pattern', 'format',
			'minLength', 'maxLength', 'minimum', 'maximum', 'exclusiveMinimum',
			'exclusiveMaximum', 'multipleOf', 'minProperties', 'maxProperties',
			'minItems', 'maxItems', 'uniqueItems', 'properties', 'patternProperties',
			'required', 'additionalProperties', 'propertyNames', 'items', 'prefixItems',
			'contains', 'anyOf', 'allOf', 'oneOf', 'not', 'if', 'then', 'else',
			'dependentRequired', 'dependentSchemas',
		];
		$schemaListKeywords = [ 'anyOf', 'allOf', 'oneOf', 'prefixItems' ];
		$schemaMapKeywords = [ 'properties', 'patternProperties', 'dependentSchemas' ];
		$schemaSingleKeywords = [
			'items', 'contains', 'not', 'if', 'then', 'else', 'propertyNames', 'additionalProperties',
		];
		foreach ( array_keys( $schema ) as $keyword ) {
			$this->assertContains( $keyword, $allowed, "unsupported keyword {$keyword} at {$path}" );
		}
		foreach ( $schema as $keyword => $value ) {
			if ( in_array( $keyword, $schemaListKeywords, true ) ) {
				$this->assertIsArray( $value, "{$path}.{$keyword}" );
				foreach ( $value as $i => $item ) {
					$this->assertIsArray( $item, "{$path}.{$keyword}[{$i}]" );
					$this->assertAllowedKeywords( $item, "{$path}.{$keyword}[{$i}]" );
				}
			} elseif ( in_array( $keyword, $schemaMapKeywords, true ) ) {
				$this->assertIsArray( $value, "{$path}.{$keyword}" );
				foreach ( $value as $name => $item ) {
					$this->assertIsArray( $item, "{$path}.{$keyword}.{$name}" );
					$this->assertAllowedKeywords( $item, "{$path}.{$keyword}.{$name}" );
				}
			} elseif ( in_array( $keyword, $schemaSingleKeywords, true ) && is_array( $value ) ) {
				$this->assertAllowedKeywords( $value, "{$path}.{$keyword}" );
			}
		}
	}
}
