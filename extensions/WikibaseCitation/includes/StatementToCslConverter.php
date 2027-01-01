<?php

declare( strict_types = 1 );

namespace WikibaseCitation;

use DataValues\StringValue;
use DataValues\TimeValue;
use Wikibase\DataModel\Entity\EntityIdValue;
use Wikibase\DataModel\Entity\Item;
use Wikibase\DataModel\Entity\ItemId;
use Wikibase\DataModel\Services\Lookup\EntityLookup;
use Wikibase\DataModel\Snak\PropertyValueSnak;
use Wikibase\DataModel\Statement\Statement;

/**
 * Converts a content item's statements into CSL-JSON using the citation
 * property map (CSL field => local property id). Deterministic; missing
 * fields are omitted, never fatal (issue #6 §7).
 *
 * Issue #7 additions:
 *  - CSL type follows the SOURCE class (content-class × source-class aware)
 *  - source-level fields (container-title/publisher/page/volume/issue/DOI/
 *    ISBN) are read from the `source` item via the source property map;
 *    an unset container-title falls back to the `part of` target's label,
 *    then to the source item's own label for books (where the container IS
 *    the item)
 *
 * Issue #24 (cite-by-QID) addition: self-cite — when the cited item itself
 * belongs to a configured source class (book / scholarly article / …) and
 * carries no `source` statement, it is treated as its own source, so the
 * source-level fields are read from the item itself (citing a source item
 * directly no longer omits publisher / page(s) / volume / issue / DOI /
 * ISBN).
 *
 * @license GPL-2.0-or-later
 */
class StatementToCslConverter {

	/** Source-level CSL fields resolved against the source item. */
	private const SOURCE_LEVEL_FIELDS = [
		'container-title', 'publisher', 'page', 'volume', 'issue', 'DOI', 'ISBN',
		// The source language (the AddSource `language` field, a BCP-47 code)
		// — a CSL top-level field.
		'language',
		// Legal sources: authority (court), jurisdiction, pinpoint (reference
		// code) and number (case / legislation number).
		'authority', 'jurisdiction', 'section', 'number',
	];

	/**
	 * CSL types for which the source's `page(s)` value is a page RANGE or
	 * locator (CSL `page`). Every other type (book, report, thesis,
	 * manuscript, document, …) carries the item's total pagination in
	 * `page(s)` — CSL `number-of-pages` — which APA must not print as a
	 * locator ("(p. xvii, 519)" for a book).
	 */
	private const PAGE_RANGE_TYPES = [
		'article', 'article-journal', 'article-magazine', 'article-newspaper',
		'chapter', 'entry', 'entry-dictionary', 'entry-encyclopedia',
		'paper-conference', 'review', 'review-book',
	];

	/** @var EntityLookup */
	private $entityLookup;

	/** @var CitationMapLookup */
	private $propertyMap;

	/** @var CslTypeMapper */
	private $typeMapper;

	/** @var string|null instance-of property id (from extension config) */
	private $instanceOfPropertyId;

	/** @var string[] source class item ids (from extension config, default []) */
	private $sourceClasses;

	/** @var string|null `part of` property id (from extension config) */
	private $partOfPropertyId;

	/** @var string|null person class item id (from extension config) */
	private $personClassId;

	/** @var string|null legal-provision class item id */
	private $lawClassId;

	/** @var string|null reference-code property id */
	private $referenceCodePropertyId;

	/** @var string|null legislation-number property id */
	private $legislationNumberPropertyId;

	/**
	 * @param string[] $sourceClasses Class item ids that are sources themselves
	 *  (self-cite, issue #24). Default [] disables the self-cite behaviour.
	 * @param string|null $partOfPropertyId The `part of` property id, whose
	 *  target label supplies a missing container-title (a webpage's website,
	 *  a book excerpt's book). Default null disables the fallback.
	 * @param string|null $personClassId The person class item id. When set,
	 *  an item-typed author whose classes do NOT include it (a collective /
	 *  organization — Wikimedia Foundation, a band, an institution) renders
	 *  as a CSL literal name instead of a split given/family name. Null (or
	 *  an unclassified author item) keeps the legacy person-name treatment.
	 */
	public function __construct(
		EntityLookup $entityLookup,
		CitationMapLookup $propertyMap,
		CslTypeMapper $typeMapper,
		?string $instanceOfPropertyId = null,
		array $sourceClasses = [],
		?string $partOfPropertyId = null,
		?string $personClassId = null,
		?string $lawClassId = null,
		?string $referenceCodePropertyId = null,
		?string $legislationNumberPropertyId = null
	) {
		$this->entityLookup = $entityLookup;
		$this->propertyMap = $propertyMap;
		$this->typeMapper = $typeMapper;
		$this->instanceOfPropertyId = $instanceOfPropertyId;
		$this->sourceClasses = $sourceClasses;
		$this->partOfPropertyId = $partOfPropertyId;
		$this->personClassId = $personClassId;
		$this->lawClassId = $lawClassId;
		$this->referenceCodePropertyId = $referenceCodePropertyId;
		$this->legislationNumberPropertyId = $legislationNumberPropertyId;
	}

	/**
	 * Default label-language order when no preferred language is given
	 * (legacy behaviour, kept for API callers without a language context).
	 */
	private const DEFAULT_LABEL_LANGUAGES = [ 'fr', 'en', 'eo' ];

	/**
	 * @param string|null $preferredLanguage language code of the reader /
	 *  render context (user language for parser functions, request language
	 *  for the API). Labels are resolved in that language first, then the
	 *  default order, then any remaining label. Null keeps the legacy
	 *  fr-first order.
	 *
	 * @return array<string,mixed> CSL-JSON
	 */
	public function toCslJson( Item $item, ?string $preferredLanguage = null ): array {
		$sourceItem = $this->sourceItemOf( $item );
		$selfCited = false;
		if ( $sourceItem === null && $this->isSourceClass( $item ) ) {
			// Issue #24: a source-class item cited directly is its own source —
			// otherwise the source-level fields below would all be omitted.
			$sourceItem = $item;
			$selfCited = true;
		}
		$contentClassIds = $this->classIdsOf( $item );
		$sourceClassIds = $sourceItem !== null ? $this->classIdsOf( $sourceItem ) : [];

		$csl = [
			'type' => $this->typeMapper->getTypeForContentAndSource( $contentClassIds, $sourceClassIds ),
		];

		$label = $this->labelOf( $item, $preferredLanguage );
		if ( $label !== '' ) {
			$csl['title'] = $label;
		}
		// A legal provision cites by article: the title is "Article <n>",
		// the container is the parent law (set by the part-of fallback below),
		// and the reference code is the CSL section (pinpoint).
		if ( $this->lawClassId !== null
			&& in_array( $this->lawClassId, $contentClassIds, true )
			&& $this->referenceCodePropertyId !== null
		) {
			$reference = $this->stringOfProperty( $item, $this->referenceCodePropertyId );
			if ( $reference !== null ) {
				$csl['title'] = preg_match( '/^(Article|Art\.)\b/u', $reference ) === 1
					? $reference
					: 'Article ' . $reference;
				$csl['section'] = $reference;
			}
		}

		$this->addNameList( $item, $csl, 'author', $preferredLanguage );
		$this->addNameList( $item, $csl, 'editor', $preferredLanguage );
		$this->addFromStatement( $item, 'issued', static function ( $value ) {
			if ( !$value instanceof TimeValue ) {
				return [ 'literal' => (string)$value ];
			}
			$parts = self::dateParts( $value );
			return [ 'date-parts' => [ $parts !== [] ? $parts : [ 0 ] ] ];
		}, $csl, 'issued', $preferredLanguage );
		$this->addFromStatement( $item, 'URL', static function ( $value ) {
			return (string)$value;
		}, $csl, 'URL', $preferredLanguage );

		// Issue #7: source-level fields from the source item. `page(s)` is a
		// page range/locator for serial types and the item's total pagination
		// for monographic types (book "xvii, 519" must not render as an APA
		// "(p. …)" locator) — see PAGE_RANGE_TYPES.
		$cslType = (string)( $csl['type'] ?? '' );
		foreach ( self::SOURCE_LEVEL_FIELDS as $field ) {
			$targetField = $field;
			if ( $field === 'page' && !in_array( $cslType, self::PAGE_RANGE_TYPES, true ) ) {
				$targetField = 'number-of-pages';
			}
			$this->addFromSource( $sourceItem, $field, $csl, $preferredLanguage, $targetField );
		}
		// `number` is mapped to `case number`; a legislation has no case
		// number, so fall back to its `legislation number` (the official id).
		if ( !isset( $csl['number'] ) && $this->legislationNumberPropertyId !== null ) {
			$candidate = $sourceItem ?? $item;
			$number = $this->stringOfProperty( $candidate, $this->legislationNumberPropertyId );
			if ( $number === null ) {
				$parent = $this->partOfItem( $candidate );
				if ( $parent !== null ) {
					$number = $this->stringOfProperty( $parent, $this->legislationNumberPropertyId );
				}
			}
			if ( $number !== null ) {
				$csl['number'] = $number;
			}
		}
		// The citation year and URL read from the SOURCE item (issue
		// follow-up): a source cited directly (Source: page / self-cite)
		// carries its publication year under `date` and its address under the
		// `URL` property; the source's LAST edition (latest date) wins. A URL
		// already resolved from the content item's own `source URL` is kept.
		$this->addSourceIssued( $sourceItem, $csl );
		$this->addSourceUrl( $sourceItem, $csl );
		if ( $sourceItem !== null && !isset( $csl['container-title'] ) ) {
			// A `part of` target (a webpage's website, a book excerpt's book)
			// names the container; the book-label fallback below is the last
			// resort, and echoes the source item's own title for no class but
			// the book, where the container IS the item.
			$container = $this->partOfLabel( $sourceItem, $preferredLanguage );
			if ( $container !== null && $container !== '' ) {
				$csl['container-title'] = $container;
			} elseif ( $csl['type'] === 'book' && !$selfCited ) {
				// Books: the container IS the source item (label fallback).
				// A SELF-cited book must NOT echo its own label here — the
				// title is already the book's label, so the "In <label>"
				// clause duplicated it (the Q1982 "(Book) in (Book)" report).
				$sourceLabel = $this->labelOf( $sourceItem, $preferredLanguage );
				if ( $sourceLabel !== '' ) {
					$csl['container-title'] = $sourceLabel;
				}
			}
		}

		// Issue #25 (v2): quote-position locator — a `page(s)` QUALIFIER on
		// the content item's `source` statement is the exact quote location
		// and overrides the work-level page range read from the source item.
		$this->addSourceStatementQualifier( $item, $csl, $preferredLanguage );

		// Display labels carry the AddSource class-disambiguation suffix
		// (" (Book)", " (Website)", " (Scholarly article)") so the item keeps
		// a unique label. A citation must show the clean title/container — the
		// suffix is page-title disambiguation, not part of the work. The strip
		// mirrors `LibreScienceTools\Spec\LabelSanitizer::stripParentheticalSuffix`
		// (reimplemented locally to keep the two extensions decoupled; only a
		// single trailing parenthetical group is dropped, so a legitimate
		// title like "The Art of War (annotated)" is preserved).
		foreach ( [ 'title', 'container-title' ] as $field ) {
			if ( isset( $csl[$field] ) && is_string( $csl[$field] ) ) {
				$csl[$field] = $this->stripClassDisambiguationSuffix( $csl[$field] );
			}
		}

		return $csl;
	}

	/**
	 * Best string value of a property on an item, or null.
	 */
	private function partOfItem( Item $item ): ?Item {
		if ( $this->partOfPropertyId === null ) {
			return null;
		}
		$statement = $this->bestStatement( $item, $this->partOfPropertyId );
		if ( $statement === null ) {
			return null;
		}
		$snak = $statement->getMainSnak();
		if ( !$snak instanceof PropertyValueSnak ) {
			return null;
		}
		$value = $snak->getDataValue();
		if ( $value instanceof EntityIdValue ) {
			$value = $value->getEntityId();
		}
		if ( !$value instanceof ItemId ) {
			return null;
		}
		$parent = $this->entityLookup->getEntity( $value );
		return $parent instanceof Item ? $parent : null;
	}

	private function stringOfProperty( Item $item, string $propertyId ): ?string {
		$statement = $this->bestStatement( $item, $propertyId );
		if ( $statement === null ) {
			return null;
		}
		$snak = $statement->getMainSnak();
		if ( !$snak instanceof PropertyValueSnak ) {
			return null;
		}
		$value = $snak->getDataValue();
		if ( $value instanceof StringValue && trim( $value->getValue() ) !== '' ) {
			return trim( $value->getValue() );
		}
		return null;
	}

	/**
	 * Drops a single trailing parenthetical group from a display label, e.g.
	 * "Méditations poétiques (Book)" → "Méditations poétiques". Only ONE
	 * trailing group is removed; a label that is nothing but a parenthetical
	 * is returned unchanged.
	 */
	private function stripClassDisambiguationSuffix( string $label ): string {
		$label = trim( $label );
		$stripped = preg_replace( '/\s*\([^()]*\)\s*$/u', '', $label );
		if ( $stripped === null ) {
			return $label;
		}
		$stripped = trim( $stripped );
		return $stripped === '' ? $label : $stripped;
	}

	/**
	 * Resolves the `author` field (source map: content 'author' → property).
	 * An item-typed author (the normal case — a person item) is rendered
	 * from its harvested `given name` / `family name` statements, deriving
	 * a missing part from the label (e.g. given "Lucian" + label "Lucian of
	 * Samosata" → family "of Samosata"); plain-string authors keep the
	 * legacy deterministic label split. Empty values are omitted.
	 *
	 * @param array<string,mixed> $csl
	 */
	private function addNameList(
		Item $item,
		array &$csl,
		string $cslField,
		?string $preferredLanguage
	): void {
		$propertyId = $this->propertyMap->getPropertyForField( $cslField );
		if ( $propertyId === null ) {
			return;
		}
		// An author list is MANY statements on one property (the AddSource
		// authors field writes one `attributed to` statement per author).
		// `bestStatement()` would keep only the first — the Q2937 report:
		// 22 recorded authors, but APA/Vancouver/BibTeX/RIS/JSON all showed
		// one. Preserve the item's stored statement order: it is the byline
		// order (statement GUIDs are random, so never sort by them).
		$names = [];
		foreach ( $this->allStatements( $item, $propertyId ) as $statement ) {
			$snak = $statement->getMainSnak();
			if ( !$snak instanceof PropertyValueSnak ) {
				continue;
			}
			$value = $snak->getDataValue();
			if ( $value instanceof EntityIdValue ) {
				$value = $value->getEntityId();
			}
			$resolved = [];
			if ( $value instanceof ItemId ) {
				$authorItem = $this->entityLookup->getEntity( $value );
				if ( $authorItem instanceof Item ) {
					$resolved = $this->authorName( $authorItem, $preferredLanguage );
				} else {
					$value = $value->getSerialization();
				}
			} elseif ( $value instanceof StringValue ) {
				$value = $value->getValue();
			}
			if ( $resolved === [] && is_string( $value ) && $value !== '' ) {
				$resolved = $this->splitNameLabel( $value );
			}
			foreach ( $resolved as $name ) {
				$names[] = $name;
			}
		}
		if ( $names !== [] ) {
			$csl[$cslField] = $names;
		}
	}

	/**
	 * All non-deprecated statements for a property, in the item's stored
	 * order. Authors use this instead of `bestStatement()` because each
	 * statement is one author, not an alternative value.
	 *
	 * @return Statement[]
	 */
	private function allStatements( Item $item, string $propertyId ): array {
		$statements = [];
		foreach ( $item->getStatements() as $statement ) {
			$snak = $statement->getMainSnak();
			if ( !$snak instanceof PropertyValueSnak ) {
				continue;
			}
			if ( $snak->getPropertyId()->getSerialization() !== $propertyId ) {
				continue;
			}
			if ( $statement->getRank() === Statement::RANK_DEPRECATED ) {
				continue;
			}
			$statements[] = $statement;
		}
		return $statements;
	}

	/**
	 * Builds a CSL name for an author item: `given name` / `family name`
	 * statements (source map fields, the issue-#7 harvest) when present,
	 * deriving a missing part from the label (given-name prefix or
	 * family-name suffix); without statements, the legacy label split.
	 * A NON-person author (a collective / organization item — Wikimedia
	 * Foundation) renders as a FAMILY-ONLY name: treating it as a personal
	 * name split the label into given/family ("Wikimedia" / "Foundation"),
	 * which APA rendered as "Foundation, W.". A family-only name renders
	 * the full label as-is in every style. (The CSL `literal` name field
	 * would be the spec-correct form, but the in-process citeproc-php
	 * processor DROPS literal names entirely — verified v2.7.1 — so the
	 * family-only representation is what actually renders.)
	 *
	 * @return array<int,array<string,string>>
	 */
	private function authorName( Item $authorItem, ?string $preferredLanguage ): array {
		$label = $this->labelOf( $authorItem, $preferredLanguage );
		if ( $this->isNonPerson( $authorItem ) ) {
			return $label !== '' ? [ [ 'family' => $label ] ] : [];
		}

		$given = $this->statementValue( $authorItem, 'givenName', $preferredLanguage );
		$family = $this->statementValue( $authorItem, 'familyName', $preferredLanguage );
		if ( $given === null && $family === null ) {
			return $this->splitNameLabel( $label );
		}

		if ( $given === null || $given === '' ) {
			// Derive the given name from the label minus the family suffix.
			if ( $family !== null && $family !== '' && $label !== ''
				&& str_ends_with( $label, $family )
			) {
				$given = trim( substr( $label, 0, -strlen( $family ) ) );
			}
		}
		if ( $family === null || $family === '' ) {
			// Derive the family name from the label minus the given prefix.
			if ( $given !== null && $given !== '' && $label !== ''
				&& str_starts_with( $label, $given )
			) {
				$family = trim( substr( $label, strlen( $given ) ) );
			}
		}
		if ( $given !== '' || $family !== '' ) {
			return [ [ 'given' => $given ?? '', 'family' => $family ?? '' ] ];
		}
		return $this->splitNameLabel( $label );
	}

	/**
	 * True when an author item is classified as something OTHER than a
	 * person (a collective / organization / band / institution) — the signal
	 * to render a literal name. Requires the person class id to be
	 * configured; an item with NO class statements at all is treated as a
	 * person (legacy behaviour — no signal to contradict it).
	 */
	private function isNonPerson( Item $authorItem ): bool {
		if ( $this->personClassId === null ) {
			return false;
		}
		$classIds = $this->classIdsOf( $authorItem );
		if ( $classIds === [] ) {
			return false;
		}
		return !in_array( $this->personClassId, $classIds, true );
	}

	/**
	 * Legacy deterministic split: last word = family, the rest = given.
	 * Single-word names fall back to a family-only name (the citeproc-php
	 * processor drops CSL `literal` names, so the family form is what
	 * actually renders).
	 *
	 * @return array<int,array<string,string>>
	 */
	private function splitNameLabel( string $name ): array {
		if ( preg_match( '/^(.*?)\s+(\S+)$/u', $name, $m ) === 1 ) {
			return [ [ 'given' => $m[1], 'family' => $m[2] ] ];
		}
		return [ [ 'family' => $name ] ];
	}

	/**
	 * Best-ranked string value of a source-map field on the item, or null.
	 * Item-typed values fall back to their labels (preferred language).
	 */
	private function statementValue( Item $item, string $field, ?string $preferredLanguage ): ?string {
		$propertyId = $this->propertyMap->getSourcePropertyForField( $field );
		if ( $propertyId === null ) {
			return null;
		}
		$statement = $this->bestStatement( $item, $propertyId );
		if ( $statement === null ) {
			return null;
		}
		$snak = $statement->getMainSnak();
		if ( !$snak instanceof PropertyValueSnak ) {
			return null;
		}
		$value = $snak->getDataValue();
		if ( $value instanceof EntityIdValue ) {
			$value = $value->getEntityId();
		}
		if ( $value instanceof ItemId ) {
			$target = $this->entityLookup->getEntity( $value );
			return $target instanceof Item ? $this->labelOf( $target, $preferredLanguage ) : $value->getSerialization();
		}
		if ( $value instanceof StringValue ) {
			$value = $value->getValue();
		}
		return is_string( $value ) && $value !== '' ? $value : null;
	}

	/**
	 * Reads the `page(s)` qualifier of the content item's `source`
	 * statement into the CSL `page` locator (issue #25 v2). Item-typed
	 * qualifier values fall back to their labels; empty values are omitted.
	 *
	 * @param array<string,mixed> $csl
	 */
	private function addSourceStatementQualifier( Item $item, array &$csl, ?string $preferredLanguage ): void {
		$pagePropertyId = $this->propertyMap->getSourcePropertyForField( 'page' );
		$statement = $this->sourceStatement( $item );
		if ( $pagePropertyId === null || $statement === null ) {
			return;
		}
		foreach ( $statement->getQualifiers() as $snak ) {
			if ( !$snak instanceof PropertyValueSnak ) {
				continue;
			}
			if ( $snak->getPropertyId()->getSerialization() !== $pagePropertyId ) {
				continue;
			}
			$value = $snak->getDataValue();
			if ( $value instanceof EntityIdValue ) {
				$value = $value->getEntityId();
			}
			if ( $value instanceof ItemId ) {
				$target = $this->entityLookup->getEntity( $value );
				$value = $target instanceof Item ? $this->labelOf( $target, $preferredLanguage ) : $value->getSerialization();
			} elseif ( $value instanceof StringValue ) {
				$value = $value->getValue();
			}
			if ( $value === null || $value === '' ) {
				continue;
			}
			// The qualifier is the quote-level locator: it wins over the
			// work-level page range already read from the source item.
			$csl['page'] = $value;
			return;
		}
	}

	/**
	 * Resolves the `source` statement value to its item, or null. Public so
	 * the CitationEngine can reuse it for the {{#citations:}} bibliography
	 * accumulation (issue #24).
	 */
	public function sourceItemOf( Item $item ): ?Item {
		$statement = $this->sourceStatement( $item );
		if ( $statement === null ) {
			return null;
		}
		$snak = $statement->getMainSnak();
		if ( !$snak instanceof PropertyValueSnak ) {
			return null;
		}
		$value = $snak->getDataValue();
		if ( $value instanceof EntityIdValue ) {
			$value = $value->getEntityId();
		}
		if ( !$value instanceof ItemId ) {
			return null;
		}
		$target = $this->entityLookup->getEntity( $value );
		return $target instanceof Item ? $target : null;
	}

	/**
	 * The best-ranked `part of` target's label, or null when the property is
	 * unconfigured, the statement is absent, or the target is not an item
	 * with a label. Feeds the container-title fallback for child classes.
	 */
	private function partOfLabel( Item $sourceItem, ?string $preferredLanguage ): ?string {
		if ( $this->partOfPropertyId === null ) {
			return null;
		}
		$statement = $this->bestStatement( $sourceItem, $this->partOfPropertyId );
		if ( $statement === null ) {
			return null;
		}
		$snak = $statement->getMainSnak();
		if ( !$snak instanceof PropertyValueSnak ) {
			return null;
		}
		$value = $snak->getDataValue();
		if ( $value instanceof EntityIdValue ) {
			$value = $value->getEntityId();
		}
		if ( !$value instanceof ItemId ) {
			return null;
		}
		$target = $this->entityLookup->getEntity( $value );
		return $target instanceof Item ? $this->labelOf( $target, $preferredLanguage ) : null;
	}

	/**
	 * The best-ranked `source` statement of a content item, or null (the
	 * `source` property id is the map's `container-title` entry, issue #6 §7).
	 */
	private function sourceStatement( Item $item ): ?Statement {
		$sourcePropertyId = $this->propertyMap->getPropertyForField( 'container-title' );
		if ( $sourcePropertyId === null ) {
			return null;
		}
		return $this->bestStatement( $item, $sourcePropertyId );
	}

	/**
	 * Reads a source-level CSL field from the source item via the source
	 * property map; item-typed values fall back to their labels.
	 *
	 * @param array<string,mixed> $csl
	 */
	private function addFromSource(
		?Item $sourceItem,
		string $field,
		array &$csl,
		?string $preferredLanguage,
		?string $targetField = null
	): void {
		if ( $sourceItem === null ) {
			return;
		}
		$propertyId = $this->propertyMap->getSourcePropertyForField( $field );
		if ( $propertyId === null ) {
			return;
		}
		$statement = $this->bestStatement( $sourceItem, $propertyId );
		if ( $statement === null ) {
			return;
		}
		$snak = $statement->getMainSnak();
		if ( !$snak instanceof PropertyValueSnak ) {
			return;
		}

		$value = $snak->getDataValue();
		if ( $value instanceof EntityIdValue ) {
			$value = $value->getEntityId();
		}
		if ( $value instanceof ItemId ) {
			$target = $this->entityLookup->getEntity( $value );
			$value = $target instanceof Item ? $this->labelOf( $target, $preferredLanguage ) : $value->getSerialization();
		} elseif ( $value instanceof StringValue ) {
			$value = $value->getValue();
		}

		if ( $value === null || $value === '' ) {
			return;
		}
		$csl[$targetField ?? $field] = $value;
	}

	/**
	 * The citation year read from the SOURCE item — the LAST edition, i.e.
	 * the latest year among its `date` statements. Sets `issued` when the
	 * source carries at least one date; no-op otherwise.
	 *
	 * @param array<string,mixed> $csl
	 */
	private function addSourceIssued( ?Item $sourceItem, array &$csl ): void {
		if ( $sourceItem === null ) {
			return;
		}
		$propertyId = $this->propertyMap->getSourcePropertyForField( 'issued' );
		if ( $propertyId === null ) {
			return;
		}
		$years = [];
		foreach ( $sourceItem->getStatements() as $statement ) {
			$snak = $statement->getMainSnak();
			if ( !$snak instanceof PropertyValueSnak
				|| $snak->getPropertyId()->getSerialization() !== $propertyId
			) {
				continue;
			}
			$value = $snak->getDataValue();
			if ( $value instanceof TimeValue ) {
				$parts = self::dateParts( $value );
				if ( $parts !== [] && $parts[0] > 0 ) {
					$years[] = $parts;
				}
			}
		}
		if ( $years === [] ) {
			return;
		}
		// The LAST edition: the most recent year (with its month/day when the
		// statement carries day precision — a court decision date).
		usort( $years, static fn ( $a, $b ) => $a <=> $b );
		$csl['issued'] = [ 'date-parts' => [ end( $years ) ] ];
	}

	/**
	 * A Wikibase TimeValue as CSL date-parts (`[year, month, day]`, dropping
	 * a zero month/day so year-precision statements keep `[year]`).
	 *
	 * @return int[]
	 */
	private static function dateParts( TimeValue $value ): array {
		$time = ltrim( $value->getTime(), '+' );
		$year = (int)substr( $time, 0, 4 );
		if ( $year <= 0 ) {
			return [];
		}
		$parts = [ $year ];
		$month = (int)substr( $time, 5, 2 );
		$day = (int)substr( $time, 8, 2 );
		if ( $value->getPrecision() >= TimeValue::PRECISION_MONTH && $month > 0 ) {
			$parts[] = $month;
			if ( $value->getPrecision() >= TimeValue::PRECISION_DAY && $day > 0 ) {
				$parts[] = $day;
			}
		}
		return $parts;
	}

	/**
	 * The URL read from the SOURCE item's `URL` property (a self-cited
	 * webpage renders its address in the citation text). A URL already
	 * resolved from the content item's own `source URL` wins.
	 *
	 * @param array<string,mixed> $csl
	 */
	private function addSourceUrl( ?Item $sourceItem, array &$csl ): void {
		if ( $sourceItem === null || isset( $csl['URL'] ) ) {
			return;
		}
		$propertyId = $this->propertyMap->getSourcePropertyForField( 'URL' );
		if ( $propertyId === null ) {
			return;
		}
		$statement = $this->bestStatement( $sourceItem, $propertyId );
		if ( $statement === null ) {
			return;
		}
		$snak = $statement->getMainSnak();
		if ( !$snak instanceof PropertyValueSnak ) {
			return;
		}
		$value = $snak->getDataValue();
		if ( $value instanceof StringValue ) {
			$value = $value->getValue();
		}
		if ( is_string( $value ) && $value !== '' ) {
			$csl['URL'] = $value;
		}
	}

	/**
	 * Resolves the mapped property's best-ranked claim and adds the value
	 * (transformed by $transform) to $csl under $field.
	 *
	 * @param callable $transform callable(mixed $value): mixed
	 * @param array<string,mixed> $csl
	 */
	private function addFromStatement(
		Item $item,
		string $field,
		callable $transform,
		array &$csl,
		string $cslKey,
		?string $preferredLanguage
	): void {
		$propertyId = $this->propertyMap->getPropertyForField( $field );
		if ( $propertyId === null ) {
			return;
		}

		$statement = $this->bestStatement( $item, $propertyId );
		if ( $statement === null ) {
			return;
		}
		$snak = $statement->getMainSnak();
		if ( !$snak instanceof PropertyValueSnak ) {
			return;
		}

		$value = $snak->getDataValue();
		if ( $value instanceof EntityIdValue ) {
			$value = $value->getEntityId();
		}

		// Author values are items; fall back to their labels.
		if ( $value instanceof ItemId ) {
			$target = $this->entityLookup->getEntity( $value );
			$value = $target instanceof Item ? $this->labelOf( $target, $preferredLanguage ) : $value->getSerialization();
		} elseif ( $value instanceof StringValue ) {
			$value = $value->getValue();
		}

		if ( $value === null || $value === '' ) {
			return;
		}
		$csl[$cslKey] = $transform( $value );
	}

	/**
	 * True when the item belongs to a configured source class (issue #24
	 * self-cite). Class membership is checked against the injected config
	 * list; an empty list disables the behaviour.
	 */
	public function isSourceClass( Item $item ): bool {
		if ( $this->sourceClasses === [] ) {
			return false;
		}
		$sourceClasses = array_flip( $this->sourceClasses );
		foreach ( $this->classIdsOf( $item ) as $classId ) {
			if ( isset( $sourceClasses[$classId] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @return string[] all instance-of class ids (rank-ordered)
	 */
	private function classIdsOf( Item $item ): array {
		if ( $this->instanceOfPropertyId === null ) {
			return [];
		}
		$classIds = [];
		foreach ( $item->getStatements() as $statement ) {
			$snak = $statement->getMainSnak();
			if ( !$snak instanceof PropertyValueSnak ) {
				continue;
			}
			if ( $snak->getPropertyId()->getSerialization() !== $this->instanceOfPropertyId ) {
				continue;
			}
			$value = $snak->getDataValue();
			if ( $value instanceof EntityIdValue ) {
				$value = $value->getEntityId();
			}
			if ( $value instanceof ItemId ) {
				$classIds[] = $value->getSerialization();
			}
		}
		return $classIds;
	}

	/**
	 * Picks the best-ranked statement for a property: preferred > normal,
	 * deprecated statements are skipped (issue #6 §7).
	 */
	private function bestStatement( Item $item, string $propertyId ): ?Statement {
		$best = null;
		$bestRank = null;
		foreach ( $item->getStatements() as $statement ) {
			$snak = $statement->getMainSnak();
			if ( !$snak instanceof PropertyValueSnak ) {
				continue;
			}
			if ( $snak->getPropertyId()->getSerialization() !== $propertyId ) {
				continue;
			}
			$rank = $statement->getRank();
			if ( $rank === Statement::RANK_DEPRECATED ) {
				continue;
			}
			if ( $best === null || ( $rank === Statement::RANK_PREFERRED && $bestRank !== Statement::RANK_PREFERRED ) ) {
				$best = $statement;
				$bestRank = $rank;
			}
		}
		return $best;
	}

	private function labelOf( Item $item, ?string $preferredLanguage ): string {
		$labels = $item->getFingerprint()->getLabels()->toTextArray();
		if ( $preferredLanguage !== null && $preferredLanguage !== '' ) {
			if ( isset( $labels[$preferredLanguage] ) ) {
				return $labels[$preferredLanguage];
			}
		}
		foreach ( self::DEFAULT_LABEL_LANGUAGES as $code ) {
			if ( $code === $preferredLanguage ) {
				continue;
			}
			if ( isset( $labels[$code] ) ) {
				return $labels[$code];
			}
		}
		return $labels === [] ? '' : reset( $labels );
	}
}
