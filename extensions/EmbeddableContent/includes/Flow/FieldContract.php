<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Flow;

use MediaWiki\Extension\Animations\Flow\AnimationFieldMap;
use MediaWiki\Extension\Lego\LegoFieldMap;

/**
 * The canonical machine-readable field contract of the entity-mode Add* flows.
 *
 * One emitter aggregates the per-flow field maps (SpecialContentFieldMap,
 * SourceFieldMap, SemanticEntityFieldMap, MediaFieldMap/AnimationFieldMap and
 * LegoFieldMap) — the single authoring source — into a versioned JSON document
 * consumed by downstream clients (the MediaWiki MCP server compiles it into its
 * tool input schemas). Every field is described by a JSON Schema draft 2020-12
 * fragment (its `$defs` entry); every kind/class carries the JSON Schema rules
 * that apply on create. The document is pure JSON Schema so that clients can
 * validate it with Ajv without a translation layer.
 *
 * Because the JSON is a projection of the maps, a field added to a map without
 * re-emitting is caught by FieldContractTest, and a client that pins the JSON
 * cannot silently drift from the wiki.
 *
 * Pure PHP (no MediaWiki runtime) — the maps carry no MW dependency, so the
 * contract can be emitted and reviewed anywhere.
 *
 * @license GPL-2.0-or-later
 */
final class FieldContract {

	/** Bumped when the document's SHAPE changes (not when a field is added). */
	public const VERSION = 3;

	/**
	 * @return array<string,mixed>
	 */
	public static function toArray(): array {
		return [
			'version' => self::VERSION,
			'generator' => 'EmbeddableContent maintenance/emitFieldContract.php',
			'flows' => [
				'special-content' => self::flow(
					'kinds',
					SpecialContentFieldMap::KINDS,
					[ SpecialContentFieldMap::class, 'fieldsForKind' ],
					SpecialContentFieldMap::fieldSchemas(),
					static function ( string $kind ): array {
						$rule = [ 'create' => [ 'required' => [ 'label', 'content' ] ] ];
						if ( $kind === 'quotation' ) {
							$rule['wikiOnly'] = [
								'A quotation must name attributedTo or source, but a source cited inline in content via <ref>{{#cite:Q…}}</ref> also satisfies it; checked by the wiki only.',
							];
						}
						return $rule;
					},
					[ 'programmingLanguage' => 'resolve-item-label' ]
				),
				'citation-source' => self::flow(
					'classes',
					SourceFieldMap::CLASS_KEYS,
					[ SourceFieldMap::class, 'fieldsForClass' ],
					SourceFieldMap::fieldSchemas(),
					static function ( string $classKey ): array {
						$create = [ 'required' => SourceFieldMap::requiredOnCreate( $classKey ) ];
						if (
							SourceFieldMap::acceptsField( $classKey, 'language' )
							&& SourceFieldMap::acceptsField( $classKey, 'otherLanguage' )
						) {
							$create['if'] = [
								'required' => [ 'language' ],
								'properties' => [ 'language' => [ 'const' => 'Other' ] ],
							];
							$create['then'] = [ 'required' => [ 'otherLanguage' ] ];
						}
						return [ 'create' => $create ];
					},
					[ 'accessFile' => 'upload-access-file' ]
				),
				'semantic-entity' => self::flow(
					'kinds',
					SemanticEntityFieldMap::KINDS,
					[ SemanticEntityFieldMap::class, 'fieldsForKind' ],
					SemanticEntityFieldMap::fieldSchemas(),
					static function ( string $kind ): array {
						switch ( $kind ) {
							case 'person':
							case 'fictional-character':
								$create = [
									'anyOf' => [
										[ 'required' => [ 'givenName' ] ],
										[ 'required' => [ 'familyName' ] ],
									],
								];
								break;
							case 'collective':
								$create = [
									'anyOf' => [
										[ 'required' => [ 'label' ] ],
										[ 'required' => [ 'members' ] ],
									],
								];
								break;
							case 'other':
								$create = [ 'required' => [ 'label', 'instanceOf' ] ];
								break;
							default:
								$create = [ 'required' => [ 'label' ] ];
						}
						return [ 'create' => $create ];
					},
					[ 'programmingLanguage' => 'resolve-item-label' ]
				),
				// An Animation: page + its item (the MCP animation tools).
				'animation' => self::flow(
					'kinds',
					[ 'animation' ],
					static fn ( string $kind ): array => AnimationFieldMap::ALL_FIELDS,
					AnimationFieldMap::fieldSchemas(),
					static fn ( string $kind ): array => [
						'create' => [ 'required' => AnimationFieldMap::requiredOnCreate() ],
					],
					[],
					AnimationFieldMap::CLEARABLE_FIELDS
				),
				// A Lego: set page + its LEGO-set item + HTML manual + access files.
				'lego' => self::flow(
					'kinds',
					[ 'lego-set' ],
					static fn ( string $kind ): array => LegoFieldMap::ALL_FIELDS,
					LegoFieldMap::fieldSchemas(),
					static fn ( string $kind ): array => [
						'create' => [ 'required' => LegoFieldMap::requiredOnCreate() ],
					],
					[],
					LegoFieldMap::CLEARABLE_FIELDS
				),
			],
		];
	}

	/**
	 * The exact bytes of the committed contract file.
	 */
	public static function toJson(): string {
		return json_encode( self::toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n";
	}

	/**
	 * One flow: `$defs` (the field schemas, one per field the flow uses), the
	 * per-kind/class entries (properties + create rules), optional hooks and
	 * optional clearableFields.
	 *
	 * @param string[] $keys
	 * @param callable(string): string[] $fields
	 * @param array<string,array<string,mixed>> $fieldSchemas
	 * @param callable(string): array<string,mixed> $rules
	 * @param array<string,string> $hooks
	 * @param string[]|null $clearableFields
	 * @return array<string,mixed>
	 */
	private static function flow(
		string $groupKey,
		array $keys,
		callable $fields,
		array $fieldSchemas,
		callable $rules,
		array $hooks = [],
		?array $clearableFields = null
	): array {
		$defs = [];
		foreach ( $keys as $key ) {
			foreach ( $fields( $key ) as $field ) {
				if ( isset( $defs[$field] ) ) {
					continue;
				}
				if ( !isset( $fieldSchemas[$field] ) ) {
					throw new \LogicException(
						"field {$field} has no field schema in the {$groupKey} contract"
					);
				}
				$defs[$field] = $fieldSchemas[$field];
			}
		}

		$entries = [];
		foreach ( $keys as $key ) {
			$properties = [];
			foreach ( $fields( $key ) as $field ) {
				$properties[$field] = [ '$ref' => '#/$defs/' . $field ];
			}
			$entry = [ 'properties' => $properties ];
			foreach ( $rules( $key ) as $ruleKey => $ruleValue ) {
				if ( $ruleValue === [] || $ruleValue === null ) {
					continue;
				}
				$entry[$ruleKey] = $ruleValue;
			}
			$entries[$key] = $entry;
		}

		$flow = [
			'$defs' => $defs,
			$groupKey => $entries,
		];
		if ( $hooks !== [] ) {
			$flow['hooks'] = $hooks;
		}
		if ( $clearableFields !== null ) {
			$flow['clearableFields'] = array_values( $clearableFields );
		}
		return $flow;
	}
}
