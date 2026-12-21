<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Flow;

use DataValues\StringValue;
use DataValues\TimeValue;
use EmbeddableContent\EmbeddableContentConfig;
use EmbeddableContent\PropertyIdFactory;
use EmbeddableContent\Spec\AdditionalStatements;
use EmbeddableContent\Spec\EntityLabelText;
use EmbeddableContent\Spec\GroupLabel;
use EmbeddableContent\Spec\WikibaseTime;
use Wikibase\DataModel\DataValue;
use Wikibase\DataModel\Entity\EntityIdValue;
use Wikibase\DataModel\Entity\Item;
use Wikibase\DataModel\Entity\ItemId;
use Wikibase\DataModel\Services\Lookup\EntityLookup;
use Wikibase\DataModel\Services\Statement\GuidGenerator;
use Wikibase\DataModel\Snak\PropertyValueSnak;
use Wikibase\DataModel\Statement\StatementList;
use Wikibase\DataModel\Term\TermList;

/**
 * The entity-mode semantic-entity pipeline (person / software / collective /
 * fictional-character / other) — the logic the action=addsemanticentity API
 * module (and through it the MCP embeddable-add-semantic-entity tool) runs.
 * Pure PHP, unit-testable. Field exposure is owned by SemanticEntityFieldMap;
 * the label derivation (person given/family, fictional-character suffix) and
 * the fictional-character auto-description mirror the forms. Portraits and
 * logos (image uploads) stay browser-only, and kind=other takes no raw
 * statements (use wbeditentity for those).
 *
 * @license GPL-2.0-or-later
 */
final class SemanticEntityFlowService {

	public const ERROR_LABEL_REQUIRED = 'label is required when creating a %s item.';
	public const ERROR_NAME_REQUIRED = 'givenName or familyName is required when creating a person / fictional-character item.';
	public const ERROR_INSTANCE_OF_REQUIRED = 'instanceOf is required when creating an other item.';

	/** BCP-47-ish language-code shape (the SourceFlowService pattern). */
	private const LANGUAGE_CODE_PATTERN = '/^[a-z]{2,8}(?:-[a-z0-9]{2,8})*$/i';

	/** The AddCollective picker presets: preset key => agentClasses() key. */
	private const COLLECTIVE_PRESETS = [
		'organization' => 'organization',
		'group-of-humans' => 'groupOfHumans',
		'private-company' => 'privateCompany',
		'public-company' => 'publicCompany',
		'non-profit-organization' => 'nonProfitOrganization',
		'governmental-agency' => 'governmentalAgency',
		'music-band' => 'musicBand',
		'educational-institution' => 'educationalInstitution',
		'research-institute' => 'researchInstitute',
		'political-party' => 'politicalParty',
		'trade-union' => 'tradeUnion',
		'religious-organization' => 'religiousOrganization',
		'sports-team' => 'sportsTeam',
	];

	/**
	 * Record keys the API contract does not expose but the browser forms
	 * feed in: the OSM place external-ids (the forms' osm-places model) and
	 * the uploaded portrait/logo file URL. Accepted by prepare (no exposure
	 * check) and written by statementSpecs.
	 */
	private const INTERNAL_FIELDS = [
		'placeOfBirthOsm', 'placeOfDeathOsm',
		// Human-readable display labels of the OSM places (osm-places
		// follow-up): the value picked from Nominatim at creation/update,
		// written as parallel string statements.
		'placeOfBirthLabel', 'placeOfDeathLabel',
		'imageFileUrl', 'imageFileUrls',
		'additionalStatements',
	];

	/**
	 * @param \Closure(string $messageKey, string[] $params): string $message
	 */
	public function __construct(
		private readonly EmbeddableContentConfig $config,
		private readonly EntityLookup $lookup,
		private readonly \Closure $message
	) {
	}

	/**
	 * Validates and normalizes a record. Returns an error string, or null
	 * after mutating $record (collectiveClass resolved to an item id, the
	 * fictional-character description auto-generated, person label parts
	 * kept as-is).
	 *
	 * @param array<string,mixed> $record
	 */
	public function prepare( string $kind, array &$record, bool $creating ): ?string {
		if ( !in_array( $kind, SemanticEntityFieldMap::KINDS, true ) ) {
			return "kind {$kind} is not one of " . implode( ', ', SemanticEntityFieldMap::KINDS ) . '.';
		}
		$unknown = array_diff( array_keys( $record ), array_merge( SemanticEntityFieldMap::ALL_FIELDS, self::INTERNAL_FIELDS ) );
		if ( $unknown !== [] ) {
			return 'unknown field(s): ' . implode( ', ', $unknown ) . '.';
		}
		$provided = array_filter( $record, static fn ( $v ) => $v !== null && $v !== '' );
		$disallowed = array_diff(
			array_keys( $provided ),
			array_merge( SemanticEntityFieldMap::fieldsForKind( $kind ), self::INTERNAL_FIELDS )
		);
		if ( $disallowed !== [] ) {
			return "kind {$kind} does not accept the field(s) " . implode( ', ', $disallowed )
				. '. Its fields are ' . implode( ', ', SemanticEntityFieldMap::fieldsForKind( $kind ) ) . '.';
		}

		if ( $creating ) {
			$required = SemanticEntityFieldMap::requiredOnCreate( $kind );
			$hasMembers = $kind === 'collective' && trim( (string)( $record['members'] ?? '' ) ) !== '';
			if ( in_array( 'label', $required, true ) && !isset( $provided['label'] ) && !$hasMembers ) {
				return sprintf( self::ERROR_LABEL_REQUIRED, $kind );
			}
			if ( in_array( 'givenName', $required, true )
				&& !isset( $provided['givenName'] ) && !isset( $provided['familyName'] )
			) {
				return self::ERROR_NAME_REQUIRED;
			}
			if ( in_array( 'instanceOf', $required, true ) && !isset( $provided['instanceOf'] ) ) {
				return self::ERROR_INSTANCE_OF_REQUIRED;
			}
		}

		foreach ( [ 'dateOfBirth', 'dateOfDeath' ] as $dateField ) {
			$date = trim( (string)( $record[$dateField] ?? '' ) );
			if ( $date !== '' && !WikibaseTime::isSignedDay( $date ) ) {
				return "{$dateField} \"{$date}\" is not YYYY-MM-DD (or -YYYY-MM-DD for BCE).";
			}
		}
		foreach ( [ 'officialWebsite', 'sourceCodeRepository', 'documentationUrl' ] as $urlField ) {
			$url = trim( (string)( $record[$urlField] ?? '' ) );
			if ( $url !== '' && !$this->isHttpUrl( $url ) ) {
				return "{$urlField} \"{$url}\" is not an http(s) URL.";
			}
		}
		// Single- and multi-valued entity fields: the software facts
		// (developer/license/operating-system/user-interface/has-use) accept
		// comma-separated item ids (one statement per id), the rest are
		// single ids.
		$multiEntityFields = [
			'developer', 'license', 'operatingSystem', 'userInterface',
			'hasUse', 'affiliatedWith', 'members', 'parentOrganization',
		];
		foreach ( [ 'placeOfBirth', 'placeOfDeath', 'instanceOf' ] as $entityField ) {
			$id = trim( (string)( $record[$entityField] ?? '' ) );
			if ( $id !== '' && preg_match( '/^Q[1-9]\d*$/', $id ) !== 1 ) {
				return "{$entityField} \"{$id}\" is not an item ID.";
			}
		}
		foreach ( $multiEntityFields as $entityField ) {
			foreach ( $this->splitItemIds( (string)( $record[$entityField] ?? '' ) ) as $id ) {
				if ( preg_match( '/^Q[1-9]\d*$/', $id ) !== 1 ) {
					return "{$entityField} contains \"{$id}\", which is not an item ID.";
				}
			}
		}

		// The term language the label/description/aliases are stored under
		// (default `en`): the SEPARATE `labelLanguage` field (the AddSource
		// contract, extended to every semantic-entity kind).
		$labelLanguage = trim( (string)( $record['labelLanguage'] ?? '' ) );
		if ( $labelLanguage !== '' && preg_match( self::LANGUAGE_CODE_PATTERN, $labelLanguage ) !== 1 ) {
			return "labelLanguage \"{$labelLanguage}\" is not a valid language code.";
		}

		if ( $kind === 'collective' ) {
			$class = trim( (string)( $record['collectiveClass'] ?? '' ) );
			if ( $class === '' ) {
				$record['collectiveClass'] = $this->config->agentClasses()['organization'] ?? '';
			} elseif ( preg_match( '/^Q[1-9]\d*$/', $class ) !== 1 ) {
				// A picker preset key, or an agent-class key.
				$presetKey = self::COLLECTIVE_PRESETS[$class] ?? $class;
				$record['collectiveClass'] = $this->config->agentClasses()[$presetKey] ?? '';
				if ( $record['collectiveClass'] === '' ) {
					return "collectiveClass \"{$class}\" is neither an item ID nor a known preset.";
				}
			}
			$groupClass = $this->config->agentClasses()['groupOfHumans'] ?? null;
			$members = trim( (string)( $record['members'] ?? '' ) );
			if ( $members !== '' && $groupClass !== null && $record['collectiveClass'] !== $groupClass ) {
				return 'members is only valid for the group of humans class.';
			}
			if ( $members !== '' && trim( (string)( $record['label'] ?? '' ) ) === '' ) {
				$labels = [];
				foreach ( $this->splitItemIds( $members ) as $memberId ) {
					$item = $this->lookup->getEntity( new ItemId( $memberId ) );
					$labels[] = $item instanceof Item ? ( EntityLabelText::of( $item ) ?? $memberId ) : $memberId;
				}
				$record['label'] = GroupLabel::fromMembers( $labels );
			}
		}

		foreach ( [ 'presentInWork' ] as $listField ) {
			foreach ( $this->splitItemIds( (string)( $record[$listField] ?? '' ) ) as $id ) {
				if ( preg_match( '/^Q[1-9]\d*$/', $id ) !== 1 ) {
					return "{$listField} contains \"{$id}\", which is not an item ID.";
				}
			}
		}

		if ( $kind === 'fictional-character' && trim( (string)( $record['description'] ?? '' ) ) === '' ) {
			$record['description'] = $this->fictionalDescription( (string)( $record['presentInWork'] ?? '' ) );
		}

		if ( array_key_exists( 'additionalStatements', $record ) ) {
			if ( !is_array( $record['additionalStatements'] ) ) {
				return 'additionalStatements must be a list of {property, value} rows.';
			}
			$built = AdditionalStatements::dataValues(
				$record['additionalStatements'],
				array_keys( $this->statementSpecs( $kind, $record ) )
			);
			if ( $built['error'] !== null ) {
				return $built['error'];
			}
		}

		return null;
	}

	/**
	 * @param array<string,mixed> $record
	 * @return array<string, DataValue|DataValue[]>
	 */
	public function statementSpecs( string $kind, array $record ): array {
		$specs = [];
		switch ( $kind ) {
			case 'person':
			case 'fictional-character':
				// The given/family name statements the citation engine reads
				// for author rendering (the forms write them too).
				$citation = $this->config->citationMetadataPropertyIds();
				foreach ( [ 'givenName', 'familyName' ] as $nameField ) {
					$value = trim( (string)( $record[$nameField] ?? '' ) );
					if ( $value !== '' && isset( $citation[$nameField] ) ) {
						$specs[$citation[$nameField]] = new StringValue( $value );
					}
				}
				break;
		}
		switch ( $kind ) {
			case 'person':
				$person = $this->config->personPropertyIds();
				$personClass = $this->config->agentClasses()['person'] ?? null;
				if ( $personClass !== null ) {
					$specs[$this->config->instanceOfPropertyId()] = new EntityIdValue( new ItemId( $personClass ) );
				}
				foreach ( [ 'dateOfBirth' => 'dateOfBirth', 'dateOfDeath' => 'dateOfDeath' ] as $field => $key ) {
					$date = trim( (string)( $record[$field] ?? '' ) );
					if ( $date !== '' && isset( $person[$key] ) && WikibaseTime::isSignedDay( $date ) ) {
						$specs[$person[$key]] = $this->dayTime( $date );
					}
				}
				foreach ( [ 'placeOfBirthOsm' => 'placeOfBirthOsm', 'placeOfDeathOsm' => 'placeOfDeathOsm' ] as $field => $key ) {
					$osmId = trim( (string)( $record[$field] ?? '' ) );
					if ( $osmId !== '' && isset( $person[$key] ) && \EmbeddableContent\Spec\OsmPlace::isValidId( $osmId ) ) {
						$specs[$person[$key]] = new StringValue( $osmId );
					}
				}
				// The parallel human-readable display labels of the OSM
				// places: written alongside the external-id only when BOTH
				// are present (a label without an id is dropped; the
				// Template:Person row shows the id as the fallback text).
				foreach ( [ 'placeOfBirthLabel' => 'placeOfBirthLabel', 'placeOfDeathLabel' => 'placeOfDeathLabel' ] as $field => $key ) {
					$label = trim( (string)( $record[$field] ?? '' ) );
					$labelOf = $field === 'placeOfBirthLabel' ? 'placeOfBirthOsm' : 'placeOfDeathOsm';
					$osmId = trim( (string)( $record[$labelOf] ?? '' ) );
					if ( $label !== '' && isset( $person[$key] )
						&& \EmbeddableContent\Spec\OsmPlace::isValidId( $osmId )
					) {
						$specs[$person[$key]] = new StringValue( $label );
					}
				}
				foreach ( [ 'orcid' => 'orcid', 'viafId' => 'viaf', 'isni' => 'isni', 'wikidataId' => 'wikidata', 'openalexAuthorId' => 'openalexAuthor' ] as $field => $key ) {
					$value = trim( (string)( $record[$field] ?? '' ) );
					$property = $this->config->externalIdPropertyIds()[$key] ?? null;
					if ( $value !== '' && $property !== null ) {
						$specs[$property] = new StringValue( $value );
					}
				}
				$website = trim( (string)( $record['officialWebsite'] ?? '' ) );
				if ( $website !== '' && isset( $person['officialWebsite'] ) ) {
					$specs[$person['officialWebsite']] = new StringValue( $website );
				}
				// Affiliation is multi-value (one statement per collective).
				if ( isset( $person['affiliatedWith'] ) ) {
					foreach ( $this->splitItemIds( (string)( $record['affiliatedWith'] ?? '' ) ) as $id ) {
						$specs[$person['affiliatedWith']][] = new EntityIdValue( new ItemId( $id ) );
					}
				}
				$imageUrls = $this->imageUrls( $record );
				if ( ( $imageUrls !== [] || array_key_exists( 'imageFileUrls', $record ) )
					&& isset( $person['image'] )
				) {
					$specs[$person['image']] = $imageUrls === []
						? []
						: array_map(
							static fn ( string $url ): StringValue => new StringValue( $url ),
							$imageUrls
						);
				}
				break;

			case 'agent':
				$agent = $this->config->agentPropertyIds();
				$agentClass = $this->config->agentClasses()['agent'] ?? null;
				if ( $agentClass !== null ) {
					$specs[$this->config->instanceOfPropertyId()] = new EntityIdValue( new ItemId( $agentClass ) );
				}
				foreach ( $this->splitItemIds( (string)( $record['developer'] ?? '' ) ) as $id ) {
					if ( isset( $agent['developer'] ) ) {
						$specs[$agent['developer']][] = new EntityIdValue( new ItemId( $id ) );
					}
				}
				$website = trim( (string)( $record['officialWebsite'] ?? '' ) );
				if ( $website !== '' && isset( $agent['officialWebsite'] ) ) {
					$specs[$agent['officialWebsite']] = new StringValue( $website );
				}
				$wikidata = trim( (string)( $record['wikidataId'] ?? '' ) );
				$wikidataProp = $this->config->externalIdPropertyIds()['wikidata'] ?? null;
				if ( $wikidata !== '' && $wikidataProp !== null ) {
					$specs[$wikidataProp] = new StringValue( $wikidata );
				}
				$imageUrls = $this->imageUrls( $record );
				if ( ( $imageUrls !== [] || array_key_exists( 'imageFileUrls', $record ) )
					&& isset( $agent['image'] )
				) {
					$specs[$agent['image']] = $imageUrls === []
						? []
						: array_map(
							static fn ( string $url ): StringValue => new StringValue( $url ),
							$imageUrls
						);
				}
				break;

			case 'software':
				$foss = $this->config->fossPropertyIds();
				// The item class FOLLOWS the page kind (FOSS:/Software: split):
				// a Software: page means the item is NOT free/open-source, so
				// it must not carry the FOSS class. The pageKind is resolved
				// by the caller (the form's beforeCreate / the API module)
				// before statement building.
				$classId = ( $record['pageKind'] ?? '' ) === 'software'
					? ( $this->config->softwareClasses()['software'] ?? null )
					: ( $this->config->fossClasses()['foss'] ?? null );
				if ( $classId !== null ) {
					$specs[$this->config->instanceOfPropertyId()] = new EntityIdValue( new ItemId( $classId ) );
				}
				foreach ( [ 'developer', 'license', 'operatingSystem', 'userInterface', 'hasUse' ] as $field ) {
					$ids = $this->splitItemIds( (string)( $record[$field] ?? '' ) );
					if ( $ids !== [] && isset( $foss[$field] ) ) {
						foreach ( $ids as $id ) {
							$specs[$foss[$field]][] = new EntityIdValue( new ItemId( $id ) );
						}
					}
				}
				$language = trim( (string)( $record['programmingLanguage'] ?? '' ) );
				if ( $language !== '' && preg_match( '/^Q[1-9]\d*$/', $language ) === 1 ) {
					$specs[$this->config->programmingLanguagePropertyId()] = new EntityIdValue( new ItemId( $language ) );
				}
				foreach ( [ 'sourceCodeRepository' => 'sourceRepository', 'documentationUrl' => 'documentationUrl', 'officialWebsite' => 'officialWebsite' ] as $field => $key ) {
					$url = trim( (string)( $record[$field] ?? '' ) );
					if ( $url !== '' && isset( $foss[$key] ) ) {
						$specs[$foss[$key]] = new StringValue( $url );
					}
				}
				$wikidata = trim( (string)( $record['wikidataId'] ?? '' ) );
				$wikidataProp = $this->config->externalIdPropertyIds()['wikidata'] ?? null;
				if ( $wikidata !== '' && $wikidataProp !== null ) {
					$specs[$wikidataProp] = new StringValue( $wikidata );
				}
				$imageUrls = $this->imageUrls( $record );
				if ( ( $imageUrls !== [] || array_key_exists( 'imageFileUrls', $record ) )
					&& isset( $foss['image'] )
				) {
					$specs[$foss['image']] = $imageUrls === []
						? []
						: array_map(
							static fn ( string $url ): StringValue => new StringValue( $url ),
							$imageUrls
						);
				}
				break;

			case 'collective':
				$collective = $this->config->collectivePropertyIds();
				$class = trim( (string)( $record['collectiveClass'] ?? '' ) );
				if ( $class !== '' && preg_match( '/^Q[1-9]\d*$/', $class ) === 1 ) {
					$specs[$this->config->instanceOfPropertyId()] = new EntityIdValue( new ItemId( $class ) );
				}
				$parentIds = $this->splitItemIds( (string)( $record['parentOrganization'] ?? '' ) );
				if ( $parentIds !== [] && isset( $collective['parentOrganization'] ) ) {
					$specs[$collective['parentOrganization']] = array_map(
						static fn ( string $id ): EntityIdValue => new EntityIdValue( new ItemId( $id ) ),
						$parentIds
					);
				}
				if ( array_key_exists( 'members', $record ) && isset( $collective['hasMember'] ) ) {
					$groupClass = $this->config->agentClasses()['groupOfHumans'] ?? null;
					$class = trim( (string)( $record['collectiveClass'] ?? '' ) );
					if ( $groupClass !== null && $class === $groupClass ) {
						$specs[$collective['hasMember']] = array_map(
							static fn ( string $id ): EntityIdValue => new EntityIdValue( new ItemId( $id ) ),
							$this->splitItemIds( (string)( $record['members'] ?? '' ) )
						);
					}
				}
				$website = trim( (string)( $record['officialWebsite'] ?? '' ) );
				if ( $website !== '' && isset( $collective['officialWebsite'] ) ) {
					$specs[$collective['officialWebsite']] = new StringValue( $website );
				}
				$wikidata = trim( (string)( $record['wikidataId'] ?? '' ) );
				$wikidataProp = $this->config->externalIdPropertyIds()['wikidata'] ?? null;
				if ( $wikidata !== '' && $wikidataProp !== null ) {
					$specs[$wikidataProp] = new StringValue( $wikidata );
				}
				$imageUrls = $this->imageUrls( $record );
				if ( ( $imageUrls !== [] || array_key_exists( 'imageFileUrls', $record ) )
					&& isset( $collective['image'] )
				) {
					$specs[$collective['image']] = $imageUrls === []
						? []
						: array_map(
							static fn ( string $url ): StringValue => new StringValue( $url ),
							$imageUrls
						);
				}
				break;

			case 'fictional-character':
				$characterClass = $this->config->fictionalCharacterClasses()['fictionalCharacter'] ?? null;
				if ( $characterClass !== null ) {
					$specs[$this->config->instanceOfPropertyId()] = new EntityIdValue( new ItemId( $characterClass ) );
				}
				$appearsIn = $this->config->fictionalCharacterPropertyIds()['appearsIn'] ?? null;
				if ( $appearsIn !== null ) {
					foreach ( $this->splitItemIds( (string)( $record['presentInWork'] ?? '' ) ) as $id ) {
						$specs[$appearsIn][] = new EntityIdValue( new ItemId( $id ) );
					}
				}
				break;

			case 'lego-set':
				$props = $this->config->legoPropertyIds();
				$provenance = $this->config->provenancePropertyIds();
				$classId = $this->config->legoClasses()['legoSet'] ?? null;
				if ( $classId !== null ) {
					$specs[$this->config->instanceOfPropertyId()] = new EntityIdValue( new ItemId( $classId ) );
				}
				if ( isset( $props['designer'] ) ) {
					foreach ( $this->splitItemIds( (string)( $record['designer'] ?? '' ) ) as $id ) {
						$specs[$props['designer']][] = new EntityIdValue( new ItemId( $id ) );
					}
				}
				$pieces = trim( (string)( $record['pieces'] ?? '' ) );
				if ( $pieces !== '' && isset( $props['pieceCount'] ) && ctype_digit( $pieces ) ) {
					$specs[$props['pieceCount']] = \DataValues\QuantityValue::newFromNumber( (int)$pieces );
				}
				foreach ( [ 'brickSystem' => 'brickSystem', 'intendedAge' => 'intendedAge', 'setNumber' => 'setNumber', 'image' => 'image', 'licenseInfo' => 'licenseInfo' ] as $field => $key ) {
					$value = trim( (string)( $record[$field] ?? '' ) );
					if ( $value !== '' && isset( $props[$key] ) ) {
						$specs[$props[$key]] = new StringValue( $value );
					}
				}
				foreach ( [ 'modelFile' => 'modelFile', 'designPackage' => 'designPackage', 'license' => 'license' ] as $field => $key ) {
					$value = trim( (string)( $record[$field] ?? '' ) );
					if ( preg_match( '/^Q[1-9]\d*$/', $value ) === 1 && isset( $props[$key] ) ) {
						$specs[$props[$key]] = new EntityIdValue( new ItemId( $value ) );
					}
				}
				$year = trim( (string)( $record['year'] ?? '' ) );
				if ( preg_match( '/^\d{4}$/', $year ) === 1 && isset( $provenance['date'] ) ) {
					$specs[$provenance['date']] = new TimeValue(
						sprintf( '+%04d-00-00T00:00:00Z', (int)$year ), 0, 0, 0,
						TimeValue::PRECISION_YEAR, 'http://www.wikidata.org/entity/Q1985727'
					);
				}
				$sourceUrl = trim( (string)( $record['sourceUrl'] ?? '' ) );
				if ( $sourceUrl !== '' && isset( $provenance['sourceUrl'] ) ) {
					$specs[$provenance['sourceUrl']] = new StringValue( $sourceUrl );
				}
				break;

			case 'other':
				$instanceOf = trim( (string)( $record['instanceOf'] ?? '' ) );
				if ( $instanceOf !== '' && preg_match( '/^Q[1-9]\d*$/', $instanceOf ) === 1 ) {
					$specs[$this->config->instanceOfPropertyId()] = new EntityIdValue( new ItemId( $instanceOf ) );
				}
				break;
		}
		return $specs;
	}

	/** @param array<string,mixed> $record */
	public function labelFor( string $kind, array $record ): string {
		switch ( $kind ) {
			case 'person':
				$given = trim( (string)( $record['givenName'] ?? '' ) );
				$family = trim( (string)( $record['familyName'] ?? '' ) );
				return trim( $given . ' ' . $family );
			case 'fictional-character':
				$given = trim( (string)( $record['givenName'] ?? '' ) );
				$family = trim( (string)( $record['familyName'] ?? '' ) );
				$name = trim( $given . ' ' . $family );
				return $name === '' ? '' : $name . ' (fictional character)';
			default:
				return trim( (string)( $record['label'] ?? '' ) );
		}
	}

	/** @param array<string,mixed> $record */
	public function buildItem( string $kind, array $record ): Item {
		$item = new Item();
		$language = self::termLanguage( $record );
		$item->setLabel( $language, $this->labelFor( $kind, $record ) );
		$description = trim( (string)( $record['description'] ?? '' ) );
		if ( $description !== '' ) {
			$item->setDescription( $language, $description );
		}
		$aliases = self::splitAliases( (string)( $record['alias'] ?? '' ) );
		if ( $aliases !== [] ) {
			$item->setAliases( $language, $aliases );
		}
		foreach ( $this->statementSpecs( $kind, $record ) as $propertyId => $value ) {
			foreach ( is_array( $value ) ? $value : [ $value ] as $single ) {
				$item->getStatements()->addNewStatement(
					new PropertyValueSnak( PropertyIdFactory::create( $propertyId ), $single )
				);
			}
		}
		$additional = $record['additionalStatements'] ?? [];
		if ( is_array( $additional ) && $additional !== [] ) {
			$built = AdditionalStatements::dataValues(
				$additional,
				array_keys( $this->statementSpecs( $kind, $record ) )
			);
			if ( $built['error'] !== null ) {
				throw new \InvalidArgumentException( $built['error'] );
			}
			foreach ( $built['values'] as $propertyId => $values ) {
				foreach ( $values as $single ) {
					$item->getStatements()->addNewStatement(
						new PropertyValueSnak( PropertyIdFactory::create( $propertyId ), $single )
					);
				}
			}
		}
		return $item;
	}

	/**
	 * No-clobber update: replaces statements for provided fields, keeps the
	 * rest, never changes the class. Mutates $item; the caller persists.
	 *
	 * @param array<string,mixed> $record
	 */
	public function applyUpdate( string $kind, Item $item, array $record ): void {
		$provided = array_filter( $record, static fn ( $v ) => $v !== null && $v !== '' );
		$managed = [];
		foreach ( $this->statementSpecs( $kind, $provided ) as $propertyId => $_ ) {
			$managed[] = $propertyId;
		}
		if ( $kind === 'collective' && array_key_exists( 'members', $record ) ) {
			$hasMember = $this->config->collectivePropertyIds()['hasMember'] ?? null;
			if ( $hasMember !== null ) {
				$managed[] = $hasMember;
			}
		}
		$managed = array_values( array_unique( $managed ) );
		if ( $managed !== [] ) {
			$kept = new StatementList();
			foreach ( $item->getStatements() as $statement ) {
				if ( !in_array( $statement->getPropertyId()->getSerialization(), $managed, true ) ) {
					$kept->addStatement( $statement );
				}
			}
			$item->setStatements( $kept );
			foreach ( $this->statementSpecs( $kind, $record ) as $propertyId => $value ) {
				foreach ( is_array( $value ) ? $value : [ $value ] as $single ) {
					$item->getStatements()->addNewStatement(
						new PropertyValueSnak( PropertyIdFactory::create( $propertyId ), $single )
					);
				}
			}
			// The item id is known on updates — assign GUIDs to the newly
			// added statements now (the entity-page client matches statements
			// to the DOM by GUID; a GUID-less statement renders as an empty
			// edit-mode row for logged-in users).
			StatementGuidAssigner::ensureGuids( $item, new GuidGenerator() );
		}
		$additional = $record['additionalStatements'] ?? [];
		if ( is_array( $additional ) && $additional !== [] ) {
			$error = AdditionalStatements::applyDiff( $item, $additional, $managed );
			if ( $error !== null ) {
				throw new \InvalidArgumentException( $error );
			}
			StatementGuidAssigner::ensureGuids( $item, new GuidGenerator() );
		}
		$language = trim( (string)( $record['labelLanguage'] ?? '' ) );
		$oldLanguage = self::labelLanguage( $item );
		if ( $language === '' ) {
			// No-clobber: a blank labelLanguage keeps the item's current
			// term language (an update must never silently re-language an
			// item the caller did not touch).
			$language = $oldLanguage;
		}
		$label = $this->labelFor( $kind, $record );
		if ( $label !== '' ) {
			$item->setLabel( $language, $label );
			self::moveTerm( $item->getLabels(), $oldLanguage, $language );
		}
		$description = trim( (string)( $record['description'] ?? '' ) );
		if ( $description !== '' ) {
			$item->setDescription( $language, $description );
			self::moveTerm( $item->getDescriptions(), $oldLanguage, $language );
		}
		// Aliases: no-clobber — only a NON-empty alias field replaces the
		// stored set (a blank field keeps the existing aliases). The set is
		// stored under the chosen term language and the previous language's
		// group is dropped (the chosen-language-only contract).
		$aliases = self::splitAliases( (string)( $record['alias'] ?? '' ) );
		if ( $aliases !== [] ) {
			$item->setAliases( $language, $aliases );
			if ( $oldLanguage !== $language && $item->getAliasGroups()->hasGroupForLanguage( $oldLanguage ) ) {
				$item->getAliasGroups()->removeByLanguage( $oldLanguage );
			}
		}
	}

	/** "fictional character in {labels…}" from the present-in-work items. */
	private function fictionalDescription( string $presentInWork ): string {
		$labels = [];
		foreach ( $this->splitItemIds( $presentInWork ) as $id ) {
			$work = $this->lookup->getEntity( new ItemId( $id ) );
			if ( $work instanceof Item ) {
				$label = EntityLabelText::of( $work );
				if ( $label !== null && $label !== '' ) {
					$labels[] = $label;
				}
			}
		}
		return $labels !== [] ? 'fictional character in ' . implode( ', ', $labels ) : '';
	}

	/**
	 * A day-precision TimeValue from a signed day string. BCE dates use the
	 * proleptic Julian calendar model (the Wikidata convention for dates
	 * before 1582, `Q1985786`); CE dates keep the instance's existing
	 * proleptic Gregorian model (`Q1985727`).
	 */
	private function dayTime( string $date ): TimeValue {
		$parts = WikibaseTime::parts( $date );
		if ( $parts === null ) {
			throw new \InvalidArgumentException( "invalid day date \"{$date}\"" );
		}
		$sign = $parts['negative'] ? '-' : '+';
		$calendar = $parts['negative']
			? 'http://www.wikidata.org/entity/Q1985786'
			: 'http://www.wikidata.org/entity/Q1985727';
		return new TimeValue(
			sprintf(
				'%s%04d-%02d-%02dT00:00:00Z',
				$sign,
				$parts['year'],
				$parts['month'],
				$parts['day']
			),
			0, 0, 0,
			TimeValue::PRECISION_DAY,
			$calendar
		);
	}

	/** @return string[] */
	/**
	 * The record's image file URLs: the multi-image list first, then the
	 * legacy single `imageFileUrl` (deduplicated).
	 *
	 * @param array<string,mixed> $record
	 * @return string[]
	 */
	private function imageUrls( array $record ): array {
		$urls = [];
		if ( isset( $record['imageFileUrls'] ) && is_array( $record['imageFileUrls'] ) ) {
			foreach ( $record['imageFileUrls'] as $url ) {
				$url = trim( (string)$url );
				if ( $url !== '' && $this->isHttpUrl( $url ) ) {
					$urls[] = $url;
				}
			}
		}
		$single = trim( (string)( $record['imageFileUrl'] ?? '' ) );
		if ( $single !== '' && $this->isHttpUrl( $single ) ) {
			$urls[] = $single;
		}
		return array_values( array_unique( $urls ) );
	}

	private function splitItemIds( string $value ): array {
		$out = [];
		foreach ( preg_split( '/[,;]/', $value ) ?: [] as $part ) {
			$part = trim( $part );
			if ( $part !== '' ) {
				$out[] = $part;
			}
		}
		return $out;
	}

	/**
	 * Split a comma/semicolon-separated alias field into unique, trimmed
	 * values (order preserved). Pure — shared by the flow service and the
	 * Update* form path.
	 *
	 * @return string[]
	 */
	public static function splitAliases( string $value ): array {
		$out = [];
		foreach ( preg_split( '/[,;]/', $value ) ?: [] as $part ) {
			$part = trim( $part );
			if ( $part !== '' && !in_array( $part, $out, true ) ) {
				$out[] = $part;
			}
		}
		return $out;
	}

	private function isHttpUrl( string $url ): bool {
		return preg_match( '#^https?://\S+$#i', $url ) === 1;
	}

	/**
	 * The term language a record's label/description/aliases are stored
	 * under: the dedicated `labelLanguage` field (default `en`). The one
	 * contract create, update and the browser forms share.
	 *
	 * @param array<string,mixed> $record
	 */
	public static function termLanguage( array $record ): string {
		$language = trim( (string)( $record['labelLanguage'] ?? '' ) );
		return $language !== '' ? $language : 'en';
	}

	/** The language of an item's (first) label, or `en` when it has none. */
	private static function labelLanguage( Item $item ): string {
		$language = array_key_first( $item->getLabels()->toTextArray() );
		return is_string( $language ) ? $language : 'en';
	}

	/**
	 * Moves a term from `$from` to `$to` (the new term is already written
	 * under `$to`): removes the old-language term so the label/description
	 * lives ONLY in the selected language. A no-op when the language did not
	 * change or the old term is absent (the SourceFlowService contract).
	 *
	 * @param TermList $terms
	 */
	private static function moveTerm( TermList $terms, string $from, string $to ): void {
		if ( $from !== $to && $terms->hasTermForLanguage( $from ) ) {
			$terms->removeByLanguage( $from );
		}
	}

}
