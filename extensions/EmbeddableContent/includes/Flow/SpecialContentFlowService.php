<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Flow;

use DataValues\MonolingualTextValue;
use DataValues\StringValue;
use DataValues\TimeValue;
use EmbeddableContent\Content\MathRenderer;
use EmbeddableContent\Spec\AdditionalStatements;
use EmbeddableContent\Spec\ContentSourceRefs;
use EmbeddableContent\Content\PayloadCodec;
use EmbeddableContent\EmbeddableContentConfig;
use EmbeddableContent\PropertyIdFactory;
use EmbeddableContent\Spec\TranslationList;
use Wikibase\DataModel\DataValue;
use Wikibase\DataModel\Entity\EntityIdValue;
use Wikibase\DataModel\Entity\Item;
use Wikibase\DataModel\Entity\ItemId;
use Wikibase\DataModel\Services\Statement\GuidGenerator;
use Wikibase\DataModel\Snak\PropertyValueSnak;
use Wikibase\DataModel\Statement\StatementList;

/**
 * The entity-mode special-content pipeline (quotation / math / code-snippet)
 * — the logic the action=addspecialcontent API module (and through it the
 * MCP embeddable-add-special-content tool) runs. Pure PHP, unit-testable.
 * Field exposure is owned by SpecialContentFieldMap; the payload escaping
 * and math delimiter stripping mirror the Special:AddQuotation / AddMath /
 * AddCodeSnippet forms, and content items create no classic page.
 *
 * @license GPL-2.0-or-later
 */
final class SpecialContentFlowService {

	/** Browser-form-only record keys the API contract does not expose. */
	private const INTERNAL_FIELDS = [ 'additionalStatements', 'inferredSource' ];

	public const ERROR_TITLE_REQUIRED = 'label is required when creating a content item.';
	public const ERROR_PAYLOAD_REQUIRED = 'content is required when creating a content item.';
	public const ERROR_ATTRIBUTION_REQUIRED = 'attributedTo or source is required for quotations.';

	/**
	 * @param \Closure(string $messageKey, string[] $params): string $message
	 */
	public function __construct(
		private readonly EmbeddableContentConfig $config,
		private readonly \Closure $message
	) {
	}

	/**
	 * Validates and normalizes a record. Returns an error string, or null
	 * after mutating $record (escaped payload, stripped math delimiters).
	 *
	 * @param array<string,mixed> $record
	 */
	public function prepare( string $kind, array &$record, bool $creating ): ?string {
		if ( !in_array( $kind, SpecialContentFieldMap::KINDS, true ) ) {
			return "kind {$kind} is not one of " . implode( ', ', SpecialContentFieldMap::KINDS ) . '.';
		}
		$unknown = array_diff( array_keys( $record ), array_merge( SpecialContentFieldMap::ALL_FIELDS, self::INTERNAL_FIELDS ) );
		if ( $unknown !== [] ) {
			return 'unknown field(s): ' . implode( ', ', $unknown ) . '.';
		}
		$provided = array_filter( $record, static fn ( $v ) => $v !== null && $v !== '' );
		$disallowed = array_diff( array_keys( $provided ), array_merge( SpecialContentFieldMap::fieldsForKind( $kind ), self::INTERNAL_FIELDS ) );
		if ( $disallowed !== [] ) {
			return "kind {$kind} does not accept the field(s) " . implode( ', ', $disallowed )
				. '. Its fields are ' . implode( ', ', SpecialContentFieldMap::fieldsForKind( $kind ) ) . '.';
		}

		// Sources cited in the content itself: a `<ref>{{#cite:Q…}}</ref>`
		// in the payload or a math note names a source work. Add those items
		// to the source statements, so the author does not have to enter the
		// same fact twice. `inferredSource` stays an internal key; the public
		// field vocabulary is unchanged.
		$inferred = self::inferSources( $kind, $record );
		if ( $inferred !== [] ) {
			$record['inferredSource'] = $inferred;
		}

		if ( $creating ) {
			foreach ( SpecialContentFieldMap::requiredOnCreate( $kind ) as $required ) {
				if ( !isset( $provided[$required] ) ) {
					if ( $required === 'label' ) {
						return self::ERROR_TITLE_REQUIRED;
					}
					if ( $required === 'content' ) {
						return self::ERROR_PAYLOAD_REQUIRED;
					}
					return self::ERROR_ATTRIBUTION_REQUIRED;
				}
			}
			foreach ( SpecialContentFieldMap::requiredAnyOf( $kind ) as $group ) {
				$present = false;
				foreach ( $group as $field ) {
					if ( isset( $provided[$field] ) ) {
						$present = true;
						break;
					}
					// A quotation citing a source inline is attributed.
					if ( $field === 'source' && $inferred !== [] ) {
						$present = true;
						break;
					}
				}
				if ( !$present ) {
					return self::ERROR_ATTRIBUTION_REQUIRED;
				}
			}
		}

		$payload = trim( (string)( $record['content'] ?? '' ) );
		if ( $kind === 'math' && !self::isTruthy( $record['contentIsWikitext'] ?? false ) ) {
			// Free-wikitext content (a formula table, links, $…$) is not
			// LaTeX: keep the payload verbatim instead of stripping a math
			// delimiter. The marker itself is written by statementSpecs().
			$payload = MathRenderer::stripDelimiters( $payload );
		}
		if ( $payload !== '' ) {
			$record['content'] = PayloadCodec::escape( $payload );
		}

		// The math accompanying notes are rich wikitext (links, media, $…$):
		// stored escaped-at-rest like every multi-line payload, decoded at
		// render. `note` renders below the expression, `preNote` above it.
		$note = trim( (string)( $record['note'] ?? '' ) );
		if ( $note !== '' ) {
			$record['note'] = PayloadCodec::escape( $note );
		}
		$preNote = trim( (string)( $record['preNote'] ?? '' ) );
		if ( $preNote !== '' ) {
			$record['preNote'] = PayloadCodec::escape( $preNote );
		}

		$language = (string)( $record['language'] ?? 'en' );
		if ( $kind === 'quotation' && !preg_match( '/^[a-z]{2,8}(?:-[a-z0-9]{2,8})*$/i', $language ) ) {
			return "language \"{$language}\" is not a valid language code.";
		}

		// Quotation translations (the AddQuotation "Add translation" field):
		// a list of {language, content} rows stored as monolingual `translation`
		// claims. An empty-but-present list clears the translations on update;
		// an absent key leaves them untouched (no-clobber).
		if ( array_key_exists( 'translations', $record ) ) {
			$baseLanguage = isset( $record['language'] ) ? (string)$record['language'] : null;
			$normalized = TranslationList::normalize( $record['translations'], $baseLanguage );
			if ( is_string( $normalized ) ) {
				return $normalized;
			}
			$record['translations'] = $normalized;
		}

		$labelLanguage = (string)( $record['labelLanguage'] ?? 'en' );
		if ( !preg_match( '/^[a-z]{2,8}(?:-[a-z0-9]{2,8})*$/i', $labelLanguage ) ) {
			return "labelLanguage \"{$labelLanguage}\" is not a valid language code.";
		}

		foreach ( [ 'programmingLanguage' ] as $entityField ) {
			$value = trim( (string)( $record[$entityField] ?? '' ) );
			if ( $value !== '' && preg_match( '/^[QqPp][1-9]\d*$/', $value ) !== 1 ) {
				return "{$entityField} \"{$value}\" is not an item ID.";
			}
		}
		// `attributedTo` is a list (the author panel confirms several names;
		// the API accepts a comma-separated string too).
		foreach ( $this->splitItemIds( (string)( $record['attributedTo'] ?? '' ) ) as $id ) {
			// Authors are ITEMS (a P-id would reach ItemId() and throw).
			if ( preg_match( '/^Q[1-9]\d*$/i', $id ) !== 1 ) {
				return "attributedTo contains \"{$id}\", which is not an item ID.";
			}
		}
		// `source` is a LIST too (a quotation can cite several works).
		foreach ( [ 'source', 'describes', 'implementationOf' ] as $listField ) {
			foreach ( $this->splitItemIds( (string)( $record[$listField] ?? '' ) ) as $id ) {
				if ( preg_match( '/^Q[1-9]\d*$/', $id ) !== 1 ) {
					return "{$listField} contains \"{$id}\", which is not an item ID.";
				}
			}
		}

		$sourceUrl = trim( (string)( $record['sourceUrl'] ?? '' ) );
		if ( $sourceUrl !== '' && !$this->isHttpUrl( $sourceUrl ) ) {
			return "sourceUrl \"{$sourceUrl}\" is not an http(s) URL.";
		}

		$date = trim( (string)( $record['date'] ?? '' ) );
		if ( $date !== '' && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) !== 1 ) {
			return "date \"{$date}\" is not YYYY-MM-DD.";
		}

		if ( array_key_exists( 'additionalStatements', $record ) ) {
			if ( !is_array( $record['additionalStatements'] ) ) {
				return 'additionalStatements must be a list of {property, value} rows.';
			}
			$managed = array_keys( $this->statementSpecs( $kind, $record ) );
			$managed[] = $this->config->instanceOfPropertyId();
			$built = AdditionalStatements::dataValues(
				$record['additionalStatements'],
				array_values( array_unique( $managed ) )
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
		$classId = $this->config->classIds()[SpecialContentFieldMap::formKey( $kind )] ?? null;
		if ( $classId !== null ) {
			$specs[$this->config->instanceOfPropertyId()] = new EntityIdValue( new ItemId( $classId ) );
		}

		$payloadPropertyId = $this->config->payloadPropertyIds()[SpecialContentFieldMap::formKey( $kind )] ?? null;
		if ( $payloadPropertyId !== null && isset( $record['content'] ) && $record['content'] !== '' ) {
			if ( $kind === 'quotation' ) {
				$specs[$payloadPropertyId] = new MonolingualTextValue(
					(string)( $record['language'] ?? 'en' ),
					(string)$record['content']
				);
			} else {
				$specs[$payloadPropertyId] = new StringValue( (string)$record['content'] );
			}
		}

		if ( $kind === 'code-snippet' && !empty( $record['programmingLanguage'] ) ) {
			$specs[$this->config->programmingLanguagePropertyId()] = new EntityIdValue(
				new ItemId( strtoupper( (string)$record['programmingLanguage'] ) )
			);
		}

		// Quotation translations: one monolingual `translation` claim per
		// language. The key's PRESENCE (even an empty list) manages the
		// property — a partial update that omits it keeps the existing
		// translations (no-clobber), while a present-but-empty list clears
		// them.
		if ( $kind === 'quotation' && array_key_exists( 'translations', $record ) ) {
			$translationPropertyId = $this->config->translationPropertyId();
			if ( $translationPropertyId !== null ) {
				$specs[$translationPropertyId] = [];
				foreach ( $record['translations'] as $row ) {
					$specs[$translationPropertyId][] = new MonolingualTextValue(
						(string)$row['language'],
						(string)$row['content']
					);
				}
			}
		}

		// The math accompanying notes (rich wikitext, escaped-at-rest):
		// `note` renders below the expression, `preNote` above it.
		$noteProperties = [
			'note' => $this->config->notePropertyId(),
			'preNote' => $this->config->preNotePropertyId(),
		];
		if ( $kind === 'math' ) {
			foreach ( $noteProperties as $field => $notePropertyId ) {
				if ( $notePropertyId !== null && isset( $record[$field] ) && $record[$field] !== '' ) {
					$specs[$notePropertyId] = new StringValue( (string)$record[$field] );
				}
			}
			// The free-wikitext marker: a string "yes" (the `international`
			// precedent — the instance has no boolean datatype). The key's
			// presence means the form managed the checkbox: an unchecked
			// submit emits an EMPTY spec, which removes a previously-set
			// marker on update.
			$wikitextPropertyId = $this->config->contentIsWikitextPropertyId();
			if ( $wikitextPropertyId !== null && array_key_exists( 'contentIsWikitext', $record ) ) {
				$specs[$wikitextPropertyId] = self::isTruthy( $record['contentIsWikitext'] )
					? new StringValue( 'yes' )
					: [];
			}
		}

		$provenance = $this->config->provenancePropertyIds();
		// `attributedTo` is multi-value: one `attributed to` statement per
		// confirmed author (WikibaseStatement order preserved).
		$authorIds = $this->splitItemIds( (string)( $record['attributedTo'] ?? '' ) );
		if ( $authorIds !== [] && isset( $provenance['attributedTo'] ) ) {
			$specs[$provenance['attributedTo']] = array_map(
				static fn ( string $id ): EntityIdValue => new EntityIdValue( new ItemId( strtoupper( $id ) ) ),
				$authorIds
			);
		}
		$sourceIds = array_values( array_unique( array_merge(
			$this->splitItemIds( (string)( $record['source'] ?? '' ) ),
			self::inferredSourceIds( $record )
		) ) );
		if ( $sourceIds !== [] && isset( $provenance['source'] ) ) {
			$specs[$provenance['source']] = array_map(
				static fn ( string $id ): EntityIdValue => new EntityIdValue( new ItemId( strtoupper( $id ) ) ),
				$sourceIds
			);
		}
		$sourceUrl = trim( (string)( $record['sourceUrl'] ?? '' ) );
		if ( $sourceUrl !== '' && isset( $provenance['sourceUrl'] ) && $this->isHttpUrl( $sourceUrl ) ) {
			$specs[$provenance['sourceUrl']] = new StringValue( $sourceUrl );
		}
		$date = trim( (string)( $record['date'] ?? '' ) );
		if ( $date !== '' && isset( $provenance['date'] ) && preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m ) === 1 ) {
			$specs[$provenance['date']] = new TimeValue(
				sprintf( '+%04d-%02d-%02dT00:00:00Z', (int)$m[1], (int)$m[2], (int)$m[3] ),
				0, 0, 0,
				TimeValue::PRECISION_DAY,
				'http://www.wikidata.org/entity/Q1985727'
			);
		}

		$subjectSpecs = [
			'math' => [ 'describes', $this->config->describesPropertyId() ],
			'code-snippet' => [ 'implementationOf', $this->config->implementationOfPropertyId() ],
		];
		if ( isset( $subjectSpecs[$kind] ) ) {
			[$field, $propertyId] = $subjectSpecs[$kind];
			if ( $propertyId !== null ) {
				foreach ( $this->splitItemIds( (string)( $record[$field] ?? '' ) ) as $id ) {
					$specs[$propertyId][] = new EntityIdValue( new ItemId( $id ) );
				}
			}
		}

		return $specs;
	}

	/** @param array<string,mixed> $record */
	public function buildItem( string $kind, array $record ): Item {
		$item = new Item();
		$labelLanguage = (string)( $record['labelLanguage'] ?? 'en' );
		$item->setLabel( $labelLanguage, (string)( $record['label'] ?? '' ) );
		foreach ( $this->statementSpecs( $kind, $record ) as $propertyId => $value ) {
			foreach ( is_array( $value ) ? $value : [ $value ] as $single ) {
				$item->getStatements()->addNewStatement(
					new PropertyValueSnak( PropertyIdFactory::create( $propertyId ), $single )
				);
			}
		}
		$additional = $record['additionalStatements'] ?? [];
		if ( is_array( $additional ) && $additional !== [] ) {
			$managed = array_keys( $this->statementSpecs( $kind, $record ) );
			$managed[] = $this->config->instanceOfPropertyId();
			$built = AdditionalStatements::dataValues(
				$additional,
				array_values( array_unique( $managed ) )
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
	 * `$clearProperties` is the explicit-clear list computed by the Update*
	 * form from its page-open statement snapshot: those properties are
	 * removed even though the record carries no new value for them. The API/
	 * MCP partial update never passes it, so its no-clobber contract is
	 * unchanged.
	 *
	 * @param array<string,mixed> $record
	 * @param string[] $clearProperties statement properties to remove
	 */
	public function applyUpdate( string $kind, Item $item, array $record, array $clearProperties = [] ): void {
		// Inferred sources are ADDITIVE. When the caller did not provide a
		// `source` field (an API partial update), merge the item's existing
		// sources into the record so the managed source list keeps them and
		// only appends the refs. A provided `source` (the form always sends
		// its prefilled value) stays authoritative.
		if ( !empty( $record['inferredSource'] ) && !array_key_exists( 'source', $record ) ) {
			$sourceProperty = $this->config->provenancePropertyIds()['source'] ?? null;
			// An explicit form clear (the page-open snapshot) is authoritative
			// even when the content has refs: only the refs are re-added.
			$clearingSource = $sourceProperty !== null
				&& in_array( $sourceProperty, $clearProperties, true );
			if ( !$clearingSource ) {
				$existing = $this->entityIdsForProperty( $item, $sourceProperty );
				if ( $existing !== [] ) {
					$record['source'] = implode( ', ', $existing );
				}
			}
		}
		$provided = array_filter( $record, static fn ( $v ) => $v !== null && $v !== '' );
		$managed = [];
		foreach ( $this->statementSpecs( $kind, $provided ) as $propertyId => $_ ) {
			$managed[] = $propertyId;
		}
		foreach ( $clearProperties as $propertyId ) {
			if ( $propertyId !== '' ) {
				$managed[] = (string)$propertyId;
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
			$additionalManaged = $managed;
			$additionalManaged[] = $this->config->instanceOfPropertyId();
			$error = AdditionalStatements::applyDiff(
				$item,
				$additional,
				array_values( array_unique( $additionalManaged ) )
			);
			if ( $error !== null ) {
				throw new \InvalidArgumentException( $error );
			}
			StatementGuidAssigner::ensureGuids( $item, new GuidGenerator() );
		}
		$label = trim( (string)( $record['label'] ?? '' ) );
		if ( $label !== '' ) {
			$item->setLabel( (string)( $record['labelLanguage'] ?? 'en' ), $label );
		}
	}

	/** @return string[] */
	private function splitItemIds( string $value ): array {
		$out = [];
		foreach ( preg_split( '/[,;]/', $value ) ?: [] as $part ) {
			$part = trim( $part );
			if ( $part !== '' && !in_array( $part, $out, true ) ) {
				$out[] = $part;
			}
		}
		return $out;
	}

	/**
	 * The distinct source items cited by `<ref>{{#cite:Q…}}</ref>` in the
	 * payload, the math notes and the quotation translations. Code snippets
	 * have no citation surface, so they are skipped.
	 *
	 * @param array<string,mixed> $record
	 * @return string[]
	 */
	private static function inferSources( string $kind, array $record ): array {
		if ( $kind !== 'math' && $kind !== 'quotation' ) {
			return [];
		}
		$texts = [
			(string)( $record['content'] ?? '' ),
			(string)( $record['note'] ?? '' ),
			(string)( $record['preNote'] ?? '' ),
		];
		if ( $kind === 'quotation' && is_array( $record['translations'] ?? null ) ) {
			foreach ( $record['translations'] as $row ) {
				if ( is_array( $row ) ) {
					$texts[] = (string)( $row['content'] ?? '' );
				}
			}
		}
		return ContentSourceRefs::extract( ...$texts );
	}

	/**
	 * @param array<string,mixed> $record
	 * @return string[]
	 */
	private static function inferredSourceIds( array $record ): array {
		$value = $record['inferredSource'] ?? [];
		if ( is_string( $value ) ) {
			return array_values( array_filter( preg_split( '/[,;]/', $value ) ?: [] ) );
		}
		if ( !is_array( $value ) ) {
			return [];
		}
		$out = [];
		foreach ( $value as $id ) {
			$id = trim( (string)$id );
			if ( $id !== '' && !in_array( $id, $out, true ) ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	/**
	 * The distinct item ids of one entity-valued property on an item.
	 *
	 * @return string[]
	 */
	private function entityIdsForProperty( Item $item, ?string $propertyId ): array {
		if ( $propertyId === null || $propertyId === '' ) {
			return [];
		}
		$ids = [];
		foreach ( $item->getStatements()->getByPropertyId( PropertyIdFactory::create( $propertyId ) ) as $statement ) {
			$value = $statement->getMainSnak()->getDataValue();
			if ( $value instanceof EntityIdValue ) {
				$id = $value->getEntityId()->getSerialization();
				if ( !in_array( $id, $ids, true ) ) {
					$ids[] = $id;
				}
			}
		}
		return $ids;
	}

	private function isHttpUrl( string $url ): bool {
		return preg_match( '#^https?://\S+$#i', $url ) === 1;
	}

	/**
	 * A submitted flag as a boolean: the checkbox submits "1", the API may
	 * send "yes"/"true"/"on", an unchecked box is "".
	 *
	 * @param mixed $value
	 */
	private static function isTruthy( $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		return in_array( strtolower( trim( (string)$value ) ), [ '1', 'yes', 'true', 'on' ], true );
	}

}
