<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Flow;

/**
 * The entity-mode field vocabulary of the Add* semantic-entity flow
 * (person / agent / software / collective / fictional-character / other) — the
 * contract the action=addsemanticentity API module accepts and the
 * discovery endpoint reports. Mirrors SourceFieldMap: the machine-facing
 * vocabulary, separate from the browser forms' own review fields.
 *
 * @license GPL-2.0-or-later
 */
final class SemanticEntityFieldMap {

	public const KINDS = [ 'person', 'agent', 'software', 'collective', 'fictional-character', 'lego-set', 'other' ];

	public const ALL_FIELDS = [
		'label',
		'description',
		// The SEPARATE term language the item label/description are stored
		// under (`en` default) — a collective/person whose name has no
		// English form keeps its native-language label (the AddSource
		// `labelLanguage` contract, extended to every semantic-entity kind).
		'labelLanguage',
		'givenName',
		'familyName',
		'alias',
		'dateOfBirth',
		'placeOfBirth',
		'dateOfDeath',
		'placeOfDeath',
		'orcid',
		'viafId',
		'isni',
		'wikidataId',
		'openalexAuthorId',
		'officialWebsite',
		'affiliatedWith',
		'developer',
		'license',
		'programmingLanguage',
		'operatingSystem',
		'userInterface',
		'hasUse',
		'sourceCodeRepository',
		'documentationUrl',
		'collectiveClass',
		'parentOrganization',
		'members',
		'presentInWork',
		'designer',
		'pieces',
		'brickSystem',
		'intendedAge',
		'setNumber',
		'modelFile',
		'designPackage',
		'image',
		'licenseInfo',
		'year',
		'sourceUrl',
		'instanceOf',
		// Page-kind decision (FOSS: vs Software: classic page) — a PAGE
		// attribute, not a statement field; it rides the software record so
		// the flow service can write the matching item class.
		'pageKind',
	];

	/**
	 * Fields the API accepts as a TYPED parameter rather than a generic
	 * string field: the module declares them explicitly in getAllowedParams.
	 * pageKind is a foss|software enum. Kept here (next to the contract)
	 * so fieldParams() can derive from ALL_FIELDS and the two can never
	 * drift — a field added to the map is accepted unless it is named here.
	 */
	public const API_TYPED_FIELDS = [ 'pageKind' ];

	/** Fields whose value is an item id (Q-number). */
	private const ENTITY_FIELDS = [
		'developer',
		'license',
		'programmingLanguage',
		'operatingSystem',
		'userInterface',
		'hasUse',
		'collectiveClass',
		'parentOrganization',
		'members',
		'affiliatedWith',
		'presentInWork',
		'designer',
		'pieces',
		'brickSystem',
		'modelFile',
		'designPackage',
		'image',
		'licenseInfo',
		'year',
		'sourceUrl',
		'instanceOf',
	];

	/** kind => fields the flow accepts for it. */
	private const KIND_FIELDS = [
		'person' => [ 'givenName', 'familyName', 'description', 'labelLanguage', 'dateOfBirth', 'placeOfBirth', 'dateOfDeath', 'placeOfDeath', 'orcid', 'viafId', 'isni', 'wikidataId', 'openalexAuthorId', 'officialWebsite', 'affiliatedWith' ],
		// A non-human, non-fictional agentic personality (an AI model, bot):
		// label-driven (no given/family), with its developer, website and
		// image. The class is fixed to the `agent` class.
		'agent' => [ 'label', 'description', 'labelLanguage', 'alias', 'developer', 'officialWebsite', 'wikidataId' ],
		'software' => [ 'label', 'description', 'labelLanguage', 'developer', 'license', 'programmingLanguage', 'operatingSystem', 'userInterface', 'hasUse', 'officialWebsite', 'sourceCodeRepository', 'documentationUrl', 'wikidataId', 'pageKind' ],
		'collective' => [ 'label', 'description', 'labelLanguage', 'collectiveClass', 'parentOrganization', 'members', 'officialWebsite', 'wikidataId' ],
		'fictional-character' => [ 'givenName', 'familyName', 'alias', 'description', 'labelLanguage', 'presentInWork' ],
		'lego-set' => [ 'label', 'description', 'labelLanguage', 'designer', 'pieces', 'brickSystem', 'intendedAge', 'setNumber', 'modelFile', 'designPackage', 'image', 'license', 'licenseInfo', 'year', 'sourceUrl' ],
		'other' => [ 'label', 'description', 'labelLanguage', 'instanceOf' ],
	];

	/** A BCP-47 language code, as the flow service validates it. */
	private const LANGUAGE_PATTERN = '^[A-Za-z]{2,8}(?:-[A-Za-z0-9]{2,8})*$';

	/** A single item ID (Q-number). */
	private const ITEM_ID_PATTERN = '^[Qq][1-9]\d*$';

	/** Comma/semicolon-separated item IDs (one statement per id). */
	private const ITEM_ID_LIST_PATTERN = '^\s*[Qq][1-9]\d*(\s*[,;]\s*[Qq][1-9]\d*)*\s*$';

	/**
	 * The machine-readable field schemas (JSON Schema draft 2020-12, emitted
	 * into the contract's `$defs`): the single source for the client-side
	 * validation of every field of the AddSemanticEntity flow. Only keywords
	 * Ajv 2020 + ajv-formats validate natively are used.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function fieldSchemas(): array {
		return [
			'label' => [
				'type' => 'string',
				'minLength' => 1,
				'maxLength' => 250,
				'description' => 'The item label. Required for software, collective, agent and other when creating; for person and fictional-character the label is built from givenName/familyName instead. On update it replaces the label.',
			],
			'description' => [
				'type' => 'string',
				'maxLength' => 2000,
				'description' => 'A short description; becomes the item\'s English description.',
			],
			'labelLanguage' => [
				'type' => 'string',
				'pattern' => self::LANGUAGE_PATTERN,
				'description' => 'The language the item label and description are stored in (default en). Some entities have no English name — pick the language of the name you enter.',
			],
			'givenName' => [
				'type' => 'string',
				'description' => 'The given (first) name (person, fictional-character).',
			],
			'familyName' => [
				'type' => 'string',
				'description' => 'The family (last) name (person, fictional-character).',
			],
			'alias' => [
				'type' => 'string',
				'description' => 'Comma/semicolon-separated alternative names (fictional-character, agent), written as item aliases. A blank field keeps the stored aliases on update.',
			],
			'dateOfBirth' => [
				'type' => 'string',
				'pattern' => '^-?\d{4}-\d{2}-\d{2}$',
				'description' => 'Date of birth at day precision (person), as YYYY-MM-DD (a leading minus for BCE years).',
			],
			'placeOfBirth' => [
				'type' => 'string',
				'pattern' => self::ITEM_ID_PATTERN,
				'description' => 'Place of birth as an item ID (person).',
			],
			'dateOfDeath' => [
				'type' => 'string',
				'pattern' => '^-?\d{4}-\d{2}-\d{2}$',
				'description' => 'Date of death at day precision (person), as YYYY-MM-DD (a leading minus for BCE years).',
			],
			'placeOfDeath' => [
				'type' => 'string',
				'pattern' => self::ITEM_ID_PATTERN,
				'description' => 'Place of death as an item ID (person).',
			],
			'orcid' => [
				'type' => 'string',
				'description' => 'ORCID iD (person).',
			],
			'viafId' => [
				'type' => 'string',
				'description' => 'VIAF ID (person).',
			],
			'isni' => [
				'type' => 'string',
				'description' => 'ISNI (person).',
			],
			'wikidataId' => [
				'type' => 'string',
				'description' => 'The corresponding Wikidata entity ID, e.g. Q5, stored as a Wikidata ID statement.',
			],
			'openalexAuthorId' => [
				'type' => 'string',
				'description' => 'OpenAlex author ID, stored bare (person).',
			],
			'officialWebsite' => [
				'type' => 'string',
				'format' => 'uri',
				'description' => 'The official website as an http(s) URL (person, software, collective, agent).',
			],
			'affiliatedWith' => [
				'type' => 'string',
				'pattern' => self::ITEM_ID_LIST_PATTERN,
				'description' => 'Comma/semicolon-separated item IDs of the collectives/organizations this person is affiliated with (person only). One statement per id.',
			],
			'developer' => [
				'type' => 'string',
				'pattern' => self::ITEM_ID_LIST_PATTERN,
				'description' => 'Comma/semicolon-separated item IDs of the developers (software).',
			],
			'license' => [
				'type' => 'string',
				'pattern' => self::ITEM_ID_LIST_PATTERN,
				'description' => 'Comma/semicolon-separated item IDs of the licenses (software).',
			],
			'programmingLanguage' => [
				'type' => 'string',
				'minLength' => 1,
				'description' => 'Programming language (software), as an item ID (Q57) or an English label resolved against the wiki\'s items (e.g. "Python").',
			],
			'operatingSystem' => [
				'type' => 'string',
				'pattern' => self::ITEM_ID_LIST_PATTERN,
				'description' => 'Comma/semicolon-separated item IDs of the operating systems (software).',
			],
			'userInterface' => [
				'type' => 'string',
				'pattern' => self::ITEM_ID_LIST_PATTERN,
				'description' => 'Comma/semicolon-separated item IDs of the user interfaces (software).',
			],
			'hasUse' => [
				'type' => 'string',
				'pattern' => self::ITEM_ID_LIST_PATTERN,
				'description' => 'Comma/semicolon-separated item IDs of the uses (software).',
			],
			'sourceCodeRepository' => [
				'type' => 'string',
				'format' => 'uri',
				'description' => 'The source code repository as an http(s) URL (software).',
			],
			'documentationUrl' => [
				'type' => 'string',
				'format' => 'uri',
				'description' => 'The documentation as an http(s) URL (software).',
			],
			'collectiveClass' => [
				'type' => 'string',
				'minLength' => 1,
				'description' => 'The collective\'s class (collective): one of the AddCollective picker presets (organization, group-of-humans, private-company, public-company, non-profit-organization, governmental-agency, music-band, educational-institution, research-institute, political-party, trade-union, religious-organization, sports-team) or any item ID. Defaults to organization.',
			],
			'parentOrganization' => [
				'type' => 'string',
				'pattern' => self::ITEM_ID_LIST_PATTERN,
				'description' => 'One or more parent organizations this collective is a subsidiary or subdivision of, comma-separated (each an organization item).',
			],
			'members' => [
				'type' => 'string',
				'pattern' => self::ITEM_ID_LIST_PATTERN,
				'description' => 'Comma/semicolon-separated Person item IDs; the individual members of a group-of-humans collective. A blank/omitted field keeps the existing members on update; an empty string removes them. A group with members is expanded to those Persons when used as a Source author.',
			],
			'presentInWork' => [
				'type' => 'string',
				'pattern' => self::ITEM_ID_LIST_PATTERN,
				'description' => 'Comma/semicolon-separated item IDs of the works the character appears in (fictional-character). The description auto-generates from their labels when left blank.',
			],
			'designer' => [
				'type' => 'string',
				'pattern' => self::ITEM_ID_LIST_PATTERN,
				'description' => 'Comma/semicolon-separated designer item IDs (lego-set).',
			],
			'pieces' => [
				'type' => 'string',
				'pattern' => '^\d+$',
				'description' => 'Number of pieces (lego-set), a non-negative whole number as text.',
			],
			'brickSystem' => [
				'type' => 'string',
				'description' => 'Brick/construction system text (lego-set).',
			],
			'intendedAge' => [
				'type' => 'string',
				'description' => 'Intended age for building the set, e.g. "8+" (lego-set).',
			],
			'setNumber' => [
				'type' => 'string',
				'description' => 'The set number, e.g. "10300" (lego-set).',
			],
			'modelFile' => [
				'type' => 'string',
				'pattern' => self::ITEM_ID_PATTERN,
				'description' => 'The model File item ID (lego-set).',
			],
			'designPackage' => [
				'type' => 'string',
				'pattern' => self::ITEM_ID_PATTERN,
				'description' => 'The design-package (ZIP) File item ID (lego-set).',
			],
			'image' => [
				'type' => 'string',
				'description' => 'Image URL (lego-set render).',
			],
			'licenseInfo' => [
				'type' => 'string',
				'maxLength' => 250,
				'description' => 'Additional licence information (lego-set).',
			],
			'year' => [
				'type' => 'string',
				'pattern' => '^\d{4}$',
				'description' => 'The year, stored as a year-precision date (lego-set).',
			],
			'sourceUrl' => [
				'type' => 'string',
				'description' => 'Source page URL (lego-set).',
			],
			'instanceOf' => [
				'type' => 'string',
				'pattern' => self::ITEM_ID_PATTERN,
				'description' => 'The class item for kind=other, e.g. Q163 for a software item. Required when creating with other.',
			],
			'pageKind' => [
				'type' => 'string',
				'enum' => [ 'foss', 'software' ],
				'description' => 'Page-kind decision (FOSS: vs Software: classic page) — a page attribute, not a statement field; not exposed to machine clients.',
			],
		];
	}

	/**
	 * The generic string fields the action=addsemanticentity module accepts —
	 * ALL_FIELDS minus the typed params (API_TYPED_FIELDS). The one contract
	 * the API params derive from.
	 *
	 * @return string[]
	 */
	public static function apiParamFields(): array {
		return array_values( array_diff( self::ALL_FIELDS, self::API_TYPED_FIELDS ) );
	}

	/** @return string[] */
	public static function fieldsForKind( string $kind ): array {
		return self::KIND_FIELDS[$kind] ?? [];
	}

	public static function acceptsField( string $kind, string $field ): bool {
		return in_array( $field, self::KIND_FIELDS[$kind] ?? [], true );
	}

	public static function isEntityTyped( string $field ): bool {
		return in_array( $field, self::ENTITY_FIELDS, true );
	}

	/**
	 * @return string[] required on create (never on update). The person /
	 * fictional-character rule is a disjunction (givenName OR familyName),
	 * expressed as two entries.
	 */
	public static function requiredOnCreate( string $kind ): array {
		switch ( $kind ) {
			case 'person':
			case 'fictional-character':
				return [ 'givenName', 'familyName' ];
			case 'other':
				return [ 'label', 'instanceOf' ];
			default:
				return [ 'label' ];
		}
	}
}
