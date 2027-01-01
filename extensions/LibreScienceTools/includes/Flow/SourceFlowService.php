<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Flow;

use DataValues\MonolingualTextValue;
use DataValues\QuantityValue;
use DataValues\StringValue;
use DataValues\TimeValue;
use LibreScienceTools\Content\PayloadCodec;
use LibreScienceTools\Duration;
use LibreScienceTools\LibreScienceToolsConfig;
use LibreScienceTools\EntityClassFilter;
use LibreScienceTools\Fetch\YouTubeProvider;
use LibreScienceTools\PropertyIdFactory;
use LibreScienceTools\Spec\AccessEntries;
use LibreScienceTools\Spec\AccessFileRequest;
use LibreScienceTools\Spec\AbstractValue;
use LibreScienceTools\Spec\ContentProvenance;
use LibreScienceTools\Spec\AdditionalStatements;
use LibreScienceTools\Spec\EntityLabelText;
use LibreScienceTools\Spec\GroupMembers;
use LibreScienceTools\Spec\ItemIdList;
use LibreScienceTools\Spec\JurisdictionList;
use LibreScienceTools\Spec\LabelSanitizer;
use LibreScienceTools\Spec\TranslationList;
use Wikibase\DataModel\DataValue;
use Wikibase\DataModel\Entity\EntityIdValue;
use Wikibase\DataModel\Entity\Item;
use Wikibase\DataModel\Entity\ItemId;
use Wikibase\DataModel\Services\Lookup\EntityLookup;
use Wikibase\DataModel\Services\Statement\GuidGenerator;
use Wikibase\DataModel\Snak\PropertyValueSnak;
use Wikibase\DataModel\Statement\Statement;
use Wikibase\DataModel\Statement\StatementList;
use Wikibase\DataModel\Term\TermList;

/**
 * The entity-mode AddSource pipeline — the logic the action=addsource API
 * module (and through it the MCP embeddable-add-citation-source tool) runs.
 * Pure PHP: no MediaWiki runtime, unit-testable. Mirrors the Special:AddSource
 * validation and statement building for the machine-facing contract, with the
 * field exposure owned by SourceFieldMap so the API surface, the discovery
 * endpoint and the MCP tool can never drift apart.
 *
 * The classic Source: page + sitelink step is MediaWiki-bound and lives in
 * ClassicPageCreator, which the API module calls after a successful create.
 *
 * @license GPL-2.0-or-later
 */
final class SourceFlowService {

	public const ERROR_TITLE_REQUIRED = 'title is required when creating a source item.';
	public const ERROR_NO_AUTHOR = 'At least one author item ID is required (except book-excerpt, which copies the parent book\'s authors when blank). Resolve author names with wikibase-search-entities and pass the item IDs.';
	public const ERROR_PARENT_REQUIRED = 'classKey %s requires parent: an existing item of class %s.';
	public const ERROR_PARENT_CLASS = 'parent "%s" is not an item of class %s.';
	public const ERROR_PARENT_MISSING = 'parent "%s" does not exist.';
	public const ERROR_AUTHOR_CLASS = 'author "%s" is not an agent-class item.';
	public const ERROR_EDITOR_CLASS = 'editor "%s" is not an agent-class item.';
	public const ERROR_REFERENCE_REQUIRED = 'referenceCode is required when creating a legal provision.';
	public const ERROR_CONTENT_REQUIRED = 'content is required when creating a legal provision.';

	/**
	 * The `language` field's sentinel for a language not in the ISO catalog:
	 * the free-text `otherLanguage` value is then the statement value (the
	 * term language is the separate `labelLanguage` field). Chosen as the
	 * (English) word "Other" so the combobox shows a readable value after
	 * the pick (the OOUI combobox displays the option's data, not its label).
	 */
	public const OTHER_LANGUAGE = 'Other';

	/** A BCP-47-ish code: 2-8 letters, optional `-`-separated subtags. */
	private const LANGUAGE_CODE_PATTERN = '/^[a-z]{2,8}(?:-[a-z0-9]{2,8})*$/i';

	/**
	 * Record keys the API contract does not expose but the browser forms'
	 * access flow feeds in (the uploaded file's URL and the license entity).
	 * Accepted by prepare (no exposure check) and written by statementSpecs.
	 */
	private const INTERNAL_FIELDS = [
		'license', 'accessFileUrl', 'additionalStatements', 'accessEntries',
		// Q-ids that were explicitly declared as collectives (an ORG: row in
		// the author panel). They bypass the legacy group-of-humans name-list
		// guard; no form checkbox is needed.
		'collectiveAuthorIds',
		// The page-skeleton prose key: API callers pass `bookSummary`
		// (because `summary` is the edit summary); ApiAddSource maps it to
		// `summary` before prepare/page creation. The browser form already
		// uses `summary` directly for the page body.
		'summary',
		// Page-prose provenance map (content key => provenance), fed by the
		// browser forms and ApiAddSource's keywordsProvenance; never a
		// statement.
		'contentSources',
	];

	/**
	 * @param \Closure(string $messageKey, string[] $params): string $message
	 *  Formats i18n messages for CONTENT (the book-excerpt auto-description,
	 *  the class-label disambiguation suffix); validation errors are plain
	 *  English strings returned by this service.
	 */
	public function __construct(
		private readonly LibreScienceToolsConfig $config,
		private readonly EntityLookup $lookup,
		private readonly \Closure $message
	) {
	}

	/**
	 * Validates and normalizes a record for create or update. Returns an
	 * error string, or null after mutating $record (durationSeconds,
	 * book-excerpt year/authors/description, derived YouTube ids).
	 *
	 * @param array<string,mixed> $record
	 */
	public function prepare( string $classKey, array &$record, bool $creating ): ?string {
		if ( !in_array( $classKey, SourceFieldMap::CLASS_KEYS, true ) ) {
			return "classKey {$classKey} is not one of " . implode( ', ', SourceFieldMap::CLASS_KEYS ) . '.';
		}

		$unknown = array_diff( array_keys( $record ), array_merge( SourceFieldMap::ALL_FIELDS, self::INTERNAL_FIELDS ) );
		if ( $unknown !== [] ) {
			return 'unknown field(s): ' . implode( ', ', $unknown ) . '.';
		}
		$provided = array_filter(
			$record,
			static fn ( $v ) => $v !== null && $v !== '',
		);
		$disallowed = array_diff(
			array_keys( $provided ),
			array_merge( SourceFieldMap::fieldsForClass( $classKey ), self::INTERNAL_FIELDS )
		);
		if ( $disallowed !== [] ) {
			return "classKey {$classKey} does not expose the field(s) " . implode( ', ', $disallowed )
				. '. Its fields are ' . implode( ', ', SourceFieldMap::fieldsForClass( $classKey ) ) . '.';
		}

		if ( $creating ) {
			foreach ( SourceFieldMap::requiredOnCreate( $classKey ) as $required ) {
				if ( !isset( $provided[$required] ) ) {
					if ( $required === 'title' ) {
						return self::ERROR_TITLE_REQUIRED;
					}
					if ( $required === 'authors' ) {
						return self::ERROR_NO_AUTHOR;
					}
					if ( $required === 'referenceCode' ) {
						return self::ERROR_REFERENCE_REQUIRED;
					}
					if ( $required === 'content' ) {
						return self::ERROR_CONTENT_REQUIRED;
					}
					return self::ERROR_PARENT_REQUIRED;
				}
			}
		}

		$duration = trim( (string)( $record['duration'] ?? '' ) );
		if ( $duration !== '' ) {
			$seconds = Duration::parseSeconds( $duration );
			if ( $seconds === null ) {
				return "duration \"{$duration}\" is not MM:SS or HH:MM:SS.";
			}
			$record['durationSeconds'] = $seconds;
		}

		$year = trim( (string)( $record['year'] ?? '' ) );
		if ( $year !== '' && preg_match( '/^\d{4}$/', $year ) !== 1 ) {
			return "year \"{$year}\" is not a four-digit year.";
		}

		// The source language(s): the primary `language` (a BCP-47 code, or
		// the "Other" sentinel resolved from `otherLanguage` free text) plus
		// the comma/semicolon-separated `additionalLanguages` codes. Written
		// as one `language` statement per code; the item label/description
		// term language is the SEPARATE `labelLanguage` field (default en).
		$language = trim( (string)( $record['language'] ?? '' ) );
		if ( $language === self::OTHER_LANGUAGE ) {
			if ( trim( (string)( $record['otherLanguage'] ?? '' ) ) === '' ) {
				return 'the "Other" source language needs a value in otherLanguage.';
			}
		} elseif ( $language !== '' && preg_match( self::LANGUAGE_CODE_PATTERN, $language ) !== 1 ) {
			return "language \"{$language}\" is not a valid language code.";
		}
		foreach ( self::additionalLanguageList( $record ) as $code ) {
			if ( preg_match( self::LANGUAGE_CODE_PATTERN, $code ) !== 1 ) {
				return "additional language \"{$code}\" is not a valid language code.";
			}
		}
		$labelLanguage = trim( (string)( $record['labelLanguage'] ?? '' ) );
		if ( $labelLanguage !== '' && preg_match( self::LANGUAGE_CODE_PATTERN, $labelLanguage ) !== 1 ) {
			return "labelLanguage \"{$labelLanguage}\" is not a valid language code.";
		}

		// The abstract: normalized to {language, text, provenance} rows (the
		// flat string shorthand is stored in the source language). Written
		// one monolingual-text statement per language — the statement is the
		// storage, the Source: page section renders it.
		if ( array_key_exists( 'abstract', $record ) ) {
			$abstractRows = AbstractValue::normalize(
				$record['abstract'],
				AbstractValue::defaultLanguage( $record )
			);
			if ( is_string( $abstractRows ) ) {
				return $abstractRows;
			}
			$record['abstract'] = $abstractRows;
		}

		// The keywords provenance (page prose attribution, like `keywords`):
		// a known provider key, an http(s) URL, or a short free text.
		if ( array_key_exists( 'keywordsProvenance', $record ) ) {
			$provenance = trim( (string)$record['keywordsProvenance'] );
			if ( !ContentProvenance::isValid( $provenance ) ) {
				return "keywordsProvenance \"{$provenance}\" is not a valid provenance value.";
			}
		}

		foreach ( [ 'url', 'accessUrl' ] as $urlField ) {
			$url = trim( (string)( $record[$urlField] ?? '' ) );
			if ( $url !== '' && !$this->isHttpUrl( $url ) ) {
				return "{$urlField} \"{$url}\" is not an http(s) URL.";
			}
		}

		// The append-only access file (one File: page per call). This
		// normalizes the shape only; the File: page and the licence item are
		// checked in the MW-bound step, before any write.
		if ( array_key_exists( 'accessFile', $record ) ) {
			$entry = AccessFileRequest::normalize( $record['accessFile'] );
			if ( is_string( $entry ) ) {
				return $entry;
			}
			$record['accessFile'] = $entry;
		}

		$error = $this->fillBookExcerptFromParent( $classKey, $record );
		if ( $error !== null ) {
			return $error;
		}

		$error = $this->prepareLaw( $classKey, $record );
		if ( $error !== null ) {
			return $error;
		}

		$error = $this->expandAuthorGroups( $record );
		if ( $error !== null ) {
			return $error;
		}

		$error = $this->validateAuthors( $classKey, $record, $creating );
		if ( $error !== null ) {
			return $error;
		}
		$error = $this->validateAgentField( $classKey, $record, 'editors', 'editor' );
		if ( $error !== null ) {
			return $error;
		}

		// Derive the YouTube identifier from the URL when not typed.
		$formKey = SourceFieldMap::formKey( $classKey );
		if ( $formKey === 'youtubeChannel' && empty( $record['youtubeChannelId'] ) ) {
			$record['youtubeChannelId'] = YouTubeProvider::extractChannelId( (string)( $record['url'] ?? '' ) ) ?? '';
		}
		if ( $formKey === 'youtubeVideo' && empty( $record['youtubeVideoId'] ) ) {
			$record['youtubeVideoId'] = YouTubeProvider::extractVideoId( (string)( $record['url'] ?? '' ) ) ?? '';
		}

		$parentError = $this->validateParent( $classKey, $record, $creating );
		if ( $parentError !== null ) {
			return $parentError;
		}

		if ( array_key_exists( 'accessEntries', $record ) ) {
			$entries = AccessEntries::normalize( $record['accessEntries'] );
			$accessError = AccessEntries::validate( $entries, $this->config );
			if ( $accessError !== null ) {
				return $accessError;
			}
			$record['accessEntries'] = $entries;
		}

		if ( array_key_exists( 'additionalStatements', $record ) ) {
			if ( !is_array( $record['additionalStatements'] ) ) {
				return 'additionalStatements must be a list of {property, value} rows.';
			}
			$managed = $this->managedPropertyIds( $classKey, $record );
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
	 * Statement specs (property id => DataValue or DataValue[]) for the
	 * entity-mode record, mirroring Special:AddSource::statementSpecs for the
	 * fields the API accepts (no file/download access — those are browser
	 * uploads). The caller persists them.
	 *
	 * @param array<string,mixed> $record
	 * @return array<string, DataValue|DataValue[]>
	 */
	public function statementSpecs( string $classKey, array $record ): array {
		$specs = $this->externalIdStatements( $classKey, $record )
			+ $this->citationMetadataStatements( $classKey, $record );
		$props = $this->config->sourcePropertyIds();
		$formKey = SourceFieldMap::formKey( $classKey );

		// The source language(s): one string statement per code — the primary
		// `language` (or the "Other" free text) plus every
		// `additionalLanguages` code. A legal provision does NOT carry a
		// `language` statement — its language is inherited from the parent
		// legislation and is used only for the payload claim / term language.
		$languages = self::languageCodes( $record );
		if ( $formKey !== 'law' && $languages !== [] && isset( $props['language'] ) ) {
			$specs[$props['language']] = array_map(
				static fn ( string $code ): StringValue => new StringValue( $code ),
				$languages
			);
		}

		// A legal provision (law): reference code + monolingual clause text
		// + added translations (the AddQuotation storage shape).
		if ( $formKey === 'law' ) {
			// The clause text language is inherited from the parent
			// legislation (prepareLaw sets it) — never set by the client.
			$language = trim( (string)( $record['language'] ?? '' ) );
			$referenceCode = trim( (string)( $record['referenceCode'] ?? '' ) );
			if ( $referenceCode !== '' && isset( $props['referenceCode'] ) ) {
				$specs[$props['referenceCode']] = new StringValue( $referenceCode );
			}
			$content = trim( (string)( $record['content'] ?? '' ) );
			$contentProperty = $this->config->payloadPropertyIds()['quotation'] ?? null;
			if ( $content !== '' && $contentProperty !== null ) {
				$specs[$contentProperty] = new MonolingualTextValue( $language, $content );
			}
			// The key's PRESENCE (even an empty list) manages the property:
			// a present-but-empty list clears the translations on update, an
			// absent key preserves them (no-clobber).
			if ( array_key_exists( 'translations', $record ) ) {
				$translationProperty = $this->config->translationPropertyId();
				if ( $translationProperty !== null ) {
					$specs[$translationProperty] = [];
					foreach ( (array)$record['translations'] as $row ) {
						$specs[$translationProperty][] = new MonolingualTextValue(
							(string)$row['language'],
							(string)$row['content']
						);
					}
				}
			}
		}

		$publisherItem = $this->parseItemId( (string)( $record['publisher'] ?? '' ) );
		$publisherProp = $this->config->citationMetadataPropertyIds()['publisher'] ?? null;
		if ( $publisherItem !== null && $publisherProp !== null ) {
			$specs[$publisherProp] = new EntityIdValue( $publisherItem );
		}

		$journalItem = $this->parseItemId( (string)( $record['journal'] ?? '' ) );
		$journalProp = $this->config->citationMetadataPropertyIds()['journal'] ?? null;
		if ( $journalItem !== null && $journalProp !== null ) {
			$specs[$journalProp] = new EntityIdValue( $journalItem );
		}

		if ( !empty( $record['durationSeconds'] ) && isset( $props['duration'] ) ) {
			$specs[$props['duration']] = QuantityValue::newFromNumber( (int)$record['durationSeconds'] );
		}

		if ( !empty( $record['chapters'] ) && isset( $props['chapters'] ) ) {
			$specs[$props['chapters']] = new StringValue( (string)$record['chapters'] );
		}

		$tableOfContents = trim( (string)( $record['tableOfContents'] ?? '' ) );
		if ( $tableOfContents !== '' && isset( $props['tableOfContents'] ) ) {
			// Wikibase string values reject vertical whitespace: store the
			// multiline text escaped-at-rest (PayloadCodec), decoded by the
			// {{#source-toc:}} renderer, the Update form prefill and the
			// raw-text endpoint.
			$specs[$props['tableOfContents']] = new StringValue(
				PayloadCodec::escape( $tableOfContents )
			);
		}

		// Legal/official-document facts (Zotero-aligned batch).
		$courtItem = $this->parseItemId( (string)( $record['court'] ?? '' ) );
		if ( $courtItem !== null && isset( $props['court'] ) ) {
			$specs[$props['court']] = new EntityIdValue( $courtItem );
		}
		// International legal texts: a string marker (value "yes") REPLACES
		// the territorial jurisdiction (no jurisdiction statement is written
		// while it is set). The key's PRESENCE (even empty) means the form
		// managed the checkbox — an unchecked submit emits an EMPTY spec,
		// which removes a previously-set marker on update (buildItem adds
		// nothing). A `boolean` datatype would be cleaner, but Wikibase does
		// not support it (the value fails to serialize).
		if ( array_key_exists( 'international', $record ) && isset( $props['international'] ) ) {
			$specs[$props['international']] = !empty( $record['international'] )
				? new StringValue( 'yes' )
				: [];
		}
		if ( empty( $record['international'] ) ) {
			// Territorial jurisdiction mirrors the OSM place-of-birth
			// pattern, extended to MULTIPLE jurisdictions: one external-id
			// statement per id, plus the parallel JSON label map
			// (id => display name) written only alongside its ids.
			$jurisdictionIds = JurisdictionList::split(
				(string)( $record['territorialJurisdiction'] ?? '' )
			);
			if ( $jurisdictionIds !== [] && isset( $props['territorialJurisdictionOsm'] ) ) {
				$specs[$props['territorialJurisdictionOsm']] = array_map(
					static fn ( string $id ): StringValue => new StringValue( $id ),
					$jurisdictionIds
				);
				$labels = JurisdictionList::labels(
					(string)( $record['territorialJurisdictionLabel'] ?? '' ),
					$jurisdictionIds
				);
				if ( $labels !== [] && isset( $props['territorialJurisdictionLabel'] ) ) {
					$specs[$props['territorialJurisdictionLabel']] = new StringValue(
						JurisdictionList::encodeLabels( $labels )
					);
				}
			}
		} else {
			// The marker REPLACES the jurisdiction: emit the property keys
			// with no values so an UPDATE removes stale jurisdiction
			// statements (buildItem simply adds nothing).
			if ( isset( $props['territorialJurisdictionOsm'] ) ) {
				$specs[$props['territorialJurisdictionOsm']] = [];
			}
			if ( isset( $props['territorialJurisdictionLabel'] ) ) {
				$specs[$props['territorialJurisdictionLabel']] = [];
			}
		}
		foreach ( [
			'caseNumber' => 'caseNumber',
			'patentNumber' => 'patentNumber',
			'reportNumber' => 'reportNumber',
			'legislationNumber' => 'legislationNumber',
		] as $field => $propKey ) {
			$value = trim( (string)( $record[$field] ?? '' ) );
			if ( $value !== '' && isset( $props[$propKey] ) ) {
				$specs[$props[$propKey]] = new StringValue( $value );
			}
		}

		$year = (int)( $record['year'] ?? 0 );
		if ( $year > 0 ) {
			$dateProp = $this->config->provenancePropertyIds()['date'] ?? null;
			if ( $dateProp !== null ) {
				$specs[$dateProp] = new TimeValue(
					sprintf( '+%04d-00-00T00:00:00Z', $year ),
					0, 0, 0,
					TimeValue::PRECISION_YEAR,
					'http://www.wikidata.org/entity/Q1985727'
				);
			}
		}

		$url = trim( (string)( $record['url'] ?? '' ) );
		if ( $url !== '' && isset( $props['url'] ) && $this->isHttpUrl( $url ) ) {
			$specs[$props['url']] = new StringValue( $url );
		}
		if ( !empty( $record['youtubeChannelId'] ) && isset( $props['youtubeChannelId'] ) ) {
			$specs[$props['youtubeChannelId']] = new StringValue( (string)$record['youtubeChannelId'] );
		}
		if ( !empty( $record['youtubeVideoId'] ) && isset( $props['youtubeVideoId'] ) ) {
			$specs[$props['youtubeVideoId']] = new StringValue( (string)$record['youtubeVideoId'] );
		}
		// Multi-access entries own the access URL/file/license statements;
		// when the record carries the key (even an empty list), the legacy
		// single-access fields are not written.
		if ( !array_key_exists( 'accessEntries', $record ) ) {
			$accessUrl = trim( (string)( $record['accessUrl'] ?? '' ) );
			if ( $accessUrl !== '' && isset( $props['accessUrl'] ) && $this->isHttpUrl( $accessUrl ) ) {
				$specs[$props['accessUrl']] = new StringValue( $accessUrl );
			}
			// Access facts from the browser forms (the uploaded file's URL and
			// the license entity) — internal record keys, not part of the API
			// contract.
			$fileUrl = trim( (string)( $record['accessFileUrl'] ?? '' ) );
			if ( $fileUrl !== '' && isset( $props['file'] ) && $this->isHttpUrl( $fileUrl ) ) {
				$specs[$props['file']] = new StringValue( $fileUrl );
			}
			$licenseId = trim( (string)( $record['license'] ?? '' ) );
			if ( $licenseId !== '' && isset( $props['license'] ) && preg_match( '/^Q[1-9]\d*$/', $licenseId ) === 1 ) {
				$specs[$props['license']] = new EntityIdValue( new ItemId( $licenseId ) );
			}
		}

		$authorIds = ItemIdList::split( (string)( $record['authors'] ?? '' ) );
		$attributedTo = $this->config->provenancePropertyIds()['attributedTo'] ?? null;
		if ( $authorIds !== [] && $attributedTo !== null ) {
			foreach ( $authorIds as $authorId ) {
				$specs[$attributedTo][] = new EntityIdValue( new ItemId( $authorId ) );
			}
		}

		$editorIds = ItemIdList::split( (string)( $record['editors'] ?? '' ) );
		if ( $editorIds !== [] && isset( $props['editors'] ) ) {
			foreach ( $editorIds as $editorId ) {
				if ( preg_match( '/^Q[1-9]\d*$/', $editorId ) === 1 ) {
					$specs[$props['editors']][] = new EntityIdValue( new ItemId( $editorId ) );
				}
			}
		}

		$parentIds = ItemIdList::split( (string)( $record['parent'] ?? '' ) );
		if ( $parentIds !== [] && isset( $props['partOf'] ) ) {
			$values = [];
			foreach ( $parentIds as $parentId ) {
				if ( preg_match( '/^Q[1-9]\d*$/', $parentId ) === 1 ) {
					$values[] = new EntityIdValue( new ItemId( $parentId ) );
				}
			}
			if ( $values !== [] ) {
				$specs[$props['partOf']] = $values;
			}
		}

		return $specs;
	}

	/**
	 * The item's label for a record: the title, disambiguated with the
	 * English class suffix ("The Hobbit" → "The Hobbit (Book)"). Updates
	 * keep the stored label verbatim (no suffix), matching the Update* flow.
	 *
	 * @param array<string,mixed> $record
	 */
	public function labelFor( string $classKey, array $record, bool $suffixed = true ): string {
		// A legal provision has no title field — its label is derived from
		// the reference code + the parent legislation (never suffixed).
		if ( SourceFieldMap::formKey( $classKey ) === 'law' ) {
			return $this->lawLabel( $record );
		}
		$title = LabelSanitizer::stripMarkup( trim( (string)( $record['title'] ?? '' ) ) );
		if ( !$suffixed ) {
			return $title;
		}
		$suffix = $this->classLabelSuffix( $classKey );
		if ( $suffix === '' || $title === '' ) {
			return $title;
		}
		if ( str_ends_with( strtolower( $title ), strtolower( $suffix ) ) ) {
			return $title;
		}
		return $title . $suffix;
	}

	/**
	 * The classic Source: page spec for a class, or null when the class key
	 * is unknown or has no page template. Every source class has a page —
	 * book-excerpt included (its page shows the parent book via `part of`
	 * and lets prose mention the excerpt with the author-year marker).
	 */
	public function pageSpecFor( string $classKey ): ?ClassicPageSpec {
		if ( !defined( 'NS_SOURCE' ) ) {
			return null;
		}
		$formKey = SourceFieldMap::formKey( $classKey );
		$templates = [
			'book' => 'Book',
			'bookExcerpt' => 'BookExcerpt',
			'scholarlyArticle' => 'ScholarlyArticle',
			'website' => 'Website',
			'song' => 'Song',
			'film' => 'Film',
			'video' => 'Video',
			'youtubeChannel' => 'YouTubeChannel',
			'youtubeVideo' => 'YouTubeVideo',
			'webpage' => 'Webpage',
			// Zotero-aligned batch.
			'newspaperArticle' => 'NewspaperArticle',
			'magazineArticle' => 'MagazineArticle',
			'conferencePaper' => 'ConferencePaper',
			'report' => 'Report',
			'document' => 'Document',
			'thesis' => 'Thesis',
			'manuscript' => 'Manuscript',
			'patent' => 'Patent',
			'legalCase' => 'LegalCase',
			'legislation' => 'Legislation',
			'bill' => 'Bill',
			'treaty' => 'Treaty',
			'interview' => 'Interview',
			'map' => 'Map',
			'presentation' => 'Presentation',
			'dataset' => 'Dataset',
			// The form already gives these classes a Source: page; the API
			// path must not silently skip it.
			'transcript' => 'Transcript',
			'text' => 'Text',
			'law' => 'Law',
		];
		$template = $templates[$formKey] ?? '';
		if ( $template === '' ) {
			return null;
		}
		return new ClassicPageSpec( NS_SOURCE, $template, '__EXTERNAL_LINK_PENDING__', $formKey );
	}

	// ------------------------------------------------------------- building

	/** Builds a new Item from a prepared record (label + description + specs). */
	public function buildItem( string $classKey, array $record ): Item {
		$item = new Item();
		$language = self::termLanguage( $record );
		$item->setLabel( $language, $this->labelFor( $classKey, $record ) );
		$description = trim( (string)( $record['description'] ?? '' ) );
		if ( $description !== '' ) {
			$item->setDescription( $language, $description );
		}
		foreach ( $this->statementSpecs( $classKey, $record ) as $propertyId => $value ) {
			foreach ( is_array( $value ) ? $value : [ $value ] as $single ) {
				$item->getStatements()->addNewStatement(
					new PropertyValueSnak( PropertyIdFactory::create( $propertyId ), $single )
				);
			}
		}
		if ( array_key_exists( 'accessEntries', $record ) ) {
			AccessEntries::addStatements(
				$item,
				AccessEntries::normalize( $record['accessEntries'] ),
				$this->config
			);
		}
		$classItemId = $this->config->sourceClasses()[SourceFieldMap::formKey( $classKey )] ?? null;
		if ( $classItemId !== null ) {
			$item->getStatements()->addNewStatement(
				new PropertyValueSnak(
					PropertyIdFactory::create( $this->config->instanceOfPropertyId() ),
					new EntityIdValue( new ItemId( $classItemId ) )
				)
			);
		}
		// The abstract: one monolingual-text statement per language, with
		// the provider qualifier when the row carries one (not part of
		// statementSpecs because of the qualifier).
		$abstractProperty = $this->config->sourcePropertyIds()['abstract'] ?? null;
		if ( $abstractProperty !== null ) {
			AbstractValue::addStatements(
				$item,
				$this->abstractRows( $record ),
				$abstractProperty,
				$this->config->sourcePropertyIds()['contentSource'] ?? null
			);
		}
		$additional = $record['additionalStatements'] ?? [];
		if ( is_array( $additional ) && $additional !== [] ) {
			$managed = $this->managedPropertyIds( $classKey, $record );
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
	 * The managed properties an update touches: the statement properties for
	 * fields provided with a new non-empty value. Blank fields keep the
	 * existing statements (no-clobber, matching the Update* flow).
	 *
	 * @param array<string,mixed> $record
	 * @return string[] property ids to replace on update
	 */
	public function managedPropertyIds( string $classKey, array $record ): array {
		$provided = array_filter( $record, static fn ( $v ) => $v !== null && $v !== '' );
		$ids = [];
		foreach ( $this->statementSpecs( $classKey, $provided ) as $propertyId => $_ ) {
			$ids[] = $propertyId;
		}
		if ( array_key_exists( 'accessEntries', $record ) ) {
			$ids = array_merge( $ids, AccessEntries::managedPropertyIds( $this->config ) );
		}
		// The abstract is managed separately (replace-by-language with a
		// provenance qualifier), but it IS a managed property — an update
		// that names it, and the additionalStatements guard, must know.
		$abstractProperty = $this->config->sourcePropertyIds()['abstract'] ?? null;
		if ( $abstractProperty !== null && array_key_exists( 'abstract', $record ) ) {
			$ids[] = $abstractProperty;
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * The normalized abstract rows a record carries (empty when absent or a
	 * blank shorthand).
	 *
	 * @param array<string,mixed> $record
	 * @return array<int,array{language:string,text:string,source:string}>
	 */
	public function abstractRows( array $record ): array {
		if ( !array_key_exists( 'abstract', $record ) ) {
			return [];
		}
		$normalized = AbstractValue::normalize(
			$record['abstract'],
			AbstractValue::defaultLanguage( $record )
		);
		return is_array( $normalized ) ? $normalized : [];
	}

	/**
	 * Drop every statement on a property by rebuilding the statement list
	 * (works for GUID-less statements too).
	 */
	private function removeStatementsForProperty( Item $item, string $propertyId ): void {
		$kept = new \Wikibase\DataModel\Statement\StatementList();
		foreach ( $item->getStatements() as $statement ) {
			if ( $statement->getPropertyId()->getSerialization() !== $propertyId ) {
				$kept->addStatement( $statement );
			}
		}
		$item->setStatements( $kept );
	}

	/**
	 * Replace the abstract statements for the languages the rows name, one
	 * language at a time: a listed language with text is replaced, a listed
	 * language with a blank text is removed, and a language the rows do not
	 * name keeps its statement. The row's provenance is authoritative: a
	 * blank provenance writes the statement WITHOUT the qualifier (it never
	 * carries a previous qualifier over).
	 *
	 * @param array<int,array{language:string,text:string,provenance?:string}> $rows
	 */
	private function applyAbstractUpdate(
		Item $item,
		array $rows,
		string $propertyId,
		?string $sourcePropertyId
	): void {
		$property = PropertyIdFactory::create( $propertyId );
		$targets = [];
		foreach ( $rows as $row ) {
			$code = strtolower( trim( (string)( $row['language'] ?? '' ) ) );
			if ( $code !== '' ) {
				$targets[$code] = $row;
			}
		}
		if ( $targets === [] ) {
			return;
		}
		// Drop the named languages' current statements by rebuilding the
		// list (setStatements works for legacy GUID-less statements too).
		$kept = new \Wikibase\DataModel\Statement\StatementList();
		foreach ( $item->getStatements() as $statement ) {
			$drop = false;
			if ( $statement->getPropertyId()->getSerialization() === $property->getSerialization() ) {
				$snak = $statement->getMainSnak();
				if ( $snak instanceof PropertyValueSnak
					&& $snak->getDataValue() instanceof MonolingualTextValue
				) {
					$language = strtolower( (string)$snak->getDataValue()->getLanguageCode() );
					$drop = isset( $targets[$language] );
				}
			}
			if ( !$drop ) {
				$kept->addStatement( $statement );
			}
		}
		$item->setStatements( $kept );
		foreach ( $targets as $code => $row ) {
			$text = trim( (string)( $row['text'] ?? '' ) );
			if ( $text === '' ) {
				continue; // an explicit clear
			}
			$provenance = trim( (string)( $row['provenance'] ?? '' ) );
			AbstractValue::addStatements(
				$item,
				[ [ 'language' => $row['language'], 'text' => $text, 'provenance' => $provenance ] ],
				$propertyId,
				$sourcePropertyId
			);
		}
	}

	/**
	 * Applies an update to an existing item, no-clobber: statements on the
	 * managed properties (those the record provides a new non-empty value
	 * for) are replaced, every other statement is kept, and the class
	 * (instance-of) is never changed. The en label and description are
	 * replaced when title / description are provided (a blank description
	 * keeps the existing one). Mutates $item in place; the caller persists.
	 *
	 * @param array<string,mixed> $record
	 */
	public function applyUpdate( string $classKey, Item $item, array $record ): void {
		// The abstract is replaced PER LANGUAGE (a listed language is
		// replaced — a blank text clears it — an unlisted language is kept),
		// so it is excluded from the whole-property replacement below.
		$abstractProperty = $this->config->sourcePropertyIds()['abstract'] ?? null;
		$abstractRows = $abstractProperty !== null && array_key_exists( 'abstract', $record )
			? $this->abstractRows( $record )
			: null;
		$managed = $this->managedPropertyIds( $classKey, $record );
		if ( $abstractProperty !== null ) {
			$managed = array_values( array_diff( $managed, [ $abstractProperty ] ) );
		}
		if ( $managed !== [] ) {
			// Rebuild the list without the managed properties (setStatements
			// is stable across data-model versions; removeStatement is not).
			$kept = new \Wikibase\DataModel\Statement\StatementList();
			foreach ( $item->getStatements() as $statement ) {
				if ( !in_array( $statement->getPropertyId()->getSerialization(), $managed, true ) ) {
					$kept->addStatement( $statement );
				}
			}
			$item->setStatements( $kept );
			foreach ( $this->statementSpecs( $classKey, $record ) as $propertyId => $value ) {
				foreach ( is_array( $value ) ? $value : [ $value ] as $single ) {
					$item->getStatements()->addNewStatement(
						new PropertyValueSnak( PropertyIdFactory::create( $propertyId ), $single )
					);
				}
			}
			if ( array_key_exists( 'accessEntries', $record ) ) {
				AccessEntries::addStatements(
					$item,
					AccessEntries::normalize( $record['accessEntries'] ),
					$this->config,
					new GuidGenerator()
				);
			}
		}
		if ( $abstractProperty !== null && $abstractRows !== null ) {
			if ( $abstractRows === [] ) {
				// A present-but-empty list clears every abstract statement
				// (the shared present-empty-clears contract of the other
				// managed list fields).
				$this->removeStatementsForProperty( $item, $abstractProperty );
			} else {
				$this->applyAbstractUpdate(
					$item,
					$abstractRows,
					$abstractProperty,
					$this->config->sourcePropertyIds()['contentSource'] ?? null
				);
			}
		}
		// The item id is known on updates — assign GUIDs to the newly
		// added statements now (the entity-page client matches statements
		// to the DOM by GUID; a GUID-less statement renders as an empty
		// edit-mode row for logged-in users).
		StatementGuidAssigner::ensureGuids( $item, new GuidGenerator() );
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
		$newLanguage = self::termLanguage( $record );
		$oldLanguage = self::labelLanguage( $item );
		$title = trim( (string)( $record['title'] ?? '' ) );
		if ( $title !== '' ) {
			$item->setLabel( $newLanguage, $this->labelFor( $classKey, $record, false ) );
			self::moveTerm( $item->getLabels(), $oldLanguage, $newLanguage );
		}
		$description = trim( (string)( $record['description'] ?? '' ) );
		if ( $description !== '' ) {
			$item->setDescription( $newLanguage, $description );
			self::moveTerm( $item->getDescriptions(), $oldLanguage, $newLanguage );
		}
	}

	/**
	 * The term language a record's label/description are stored under: the
	 * dedicated `labelLanguage` field (default `en`). The source `language`
	 * field is citable metadata (the work's language), NOT the term language —
	 * a French-language book can carry an English label.
	 *
	 * @param array<string,mixed> $record
	 */
	public static function termLanguage( array $record ): string {
		$language = trim( (string)( $record['labelLanguage'] ?? '' ) );
		return $language !== '' ? $language : 'en';
	}

	/**
	 * Every language code a record declares, in order and de-duplicated: the
	 * primary `language` (resolving the `OTHER_LANGUAGE` sentinel to its
	 * free-text `otherLanguage` value) followed by the
	 * `additionalLanguages` list (comma/semicolon-separated).
	 *
	 * @param array<string,mixed> $record
	 * @return string[]
	 */
	public static function languageCodes( array $record ): array {
		$codes = [];
		$primary = trim( (string)( $record['language'] ?? '' ) );
		if ( $primary === self::OTHER_LANGUAGE ) {
			$primary = trim( (string)( $record['otherLanguage'] ?? '' ) );
		}
		if ( $primary !== '' ) {
			$codes[] = $primary;
		}
		foreach ( self::additionalLanguageList( $record ) as $code ) {
			$codes[] = $code;
		}
		return array_values( array_unique( $codes ) );
	}

	/**
	 * The `additionalLanguages` field parsed into codes (comma/semicolon
	 * separated, trimmed, blanks dropped). The primary `language` is NOT
	 * included.
	 *
	 * @param array<string,mixed> $record
	 * @return string[]
	 */
	public static function additionalLanguageList( array $record ): array {
		$raw = (string)( $record['additionalLanguages'] ?? '' );
		$segments = preg_split( '/[,;]/', $raw );
		if ( $segments === false ) {
			return [];
		}
		$codes = [];
		foreach ( $segments as $segment ) {
			$segment = trim( $segment );
			if ( $segment !== '' ) {
				$codes[] = $segment;
			}
		}
		return array_values( array_unique( $codes ) );
	}

	/** The language of an item's (first) label, or `en` when it has none. */
	private static function labelLanguage( Item $item ): string {
		$language = array_key_first( $item->getLabels()->toTextArray() );
		return is_string( $language ) ? $language : 'en';
	}

	/**
	 * Moves a term from `$from` to `$to` (both already written under `$to`):
	 * removes the old-language term so the label/description lives ONLY in
	 * the selected language (the "chosen language only" contract). A no-op
	 * when the language did not change or the old term is absent.
	 *
	 * @param TermList $terms
	 */
	private static function moveTerm( TermList $terms, string $from, string $to ): void {
		if ( $from !== $to && $terms->hasTermForLanguage( $from ) ) {
			$terms->removeByLanguage( $from );
		}
	}

	// ------------------------------------------------------------- validation

	/**
	 * @param array<string,mixed> $record
	 */
	/**
	 * A group-of-humans author is replaced by its `has member` Persons. A
	 * group without members is blocked when its label is a name list —
	 * unless the Q-id was explicitly declared as a collective (an ORG: row
	 * in the author panel).
	 *
	 * @param array<string,mixed> $record
	 */
	private function expandAuthorGroups( array &$record ): ?string {
		$ids = ItemIdList::split( (string)( $record['authors'] ?? '' ) );
		if ( $ids === [] ) {
			return null;
		}
		$members = new GroupMembers( $this->config, $this->lookup );
		$allowed = ItemIdList::split( (string)( $record['collectiveAuthorIds'] ?? '' ) );
		$expansion = $members->expand( $ids, $allowed );
		if ( $expansion['blocked'] !== [] ) {
			$blocked = $expansion['blocked'][0];
			return "author \"{$blocked['label']}\" ({$blocked['qid']}) is a group-of-humans name list "
				. 'without members; add its members or declare it with ORG:.';
		}
		$record['authors'] = implode( ', ', $expansion['ids'] );
		return null;
	}

	private function validateAuthors( string $classKey, array &$record, bool $creating ): ?string {
		return $this->validateAgentField( $classKey, $record, 'authors', 'author' );
	}

	/**
	 * Validate a comma-separated list of agent-class item ids (authors or
	 * editors): every supplied id must be an existing agent-class item. The
	 * field is optional — a blank value validates nothing (an empty list is
	 * legitimate and a blank update keeps the existing statements).
	 *
	 * @param array<string,mixed> $record
	 */
	private function validateAgentField( string $classKey, array $record, string $field, string $label ): ?string {
		if ( !SourceFieldMap::acceptsField( $classKey, $field ) ) {
			return null;
		}
		if ( empty( $record[$field] ) ) {
			return null;
		}
		$agentIds = array_values( $this->config->agentClasses() );
		foreach ( ItemIdList::split( (string)$record[$field] ) as $id ) {
			if ( preg_match( '/^Q[1-9]\d*$/', $id ) !== 1 ) {
				return "{$label} \"{$id}\" is not an item ID.";
			}
			$entity = $this->lookup->getEntity( new ItemId( $id ) );
			if ( !$entity instanceof Item ) {
				return "{$label} \"{$id}\" does not exist.";
			}
			if ( !$this->itemHasClass( $entity, $agentIds ) ) {
				return sprintf( $field === 'editors' ? self::ERROR_EDITOR_CLASS : self::ERROR_AUTHOR_CLASS, $id );
			}
		}
		return null;
	}

	/**
	 * @param array<string,mixed> $record
	 */
	private function validateParent( string $classKey, array &$record, bool $creating ): ?string {
		$expectedFormKey = SourceFieldMap::PARENT_CLASS[$classKey] ?? null;
		if ( $expectedFormKey === null ) {
			return null; // not a child class
		}
		$parentIds = ItemIdList::split( (string)( $record['parent'] ?? '' ) );
		if ( $parentIds === [] ) {
			if ( $creating ) {
				return sprintf(
					self::ERROR_PARENT_REQUIRED,
					$classKey,
					$this->classLabel( $expectedFormKey )
				);
			}
			return null; // update without parent keeps the existing part-of
		}
		$parentClassId = $this->config->sourceClasses()[$expectedFormKey] ?? null;
		foreach ( $parentIds as $parentId ) {
			if ( preg_match( '/^Q[1-9]\d*$/', $parentId ) !== 1 ) {
				return "parent \"{$parentId}\" is not an item ID.";
			}
			$parent = $this->lookup->getEntity( new ItemId( $parentId ) );
			if ( !$parent instanceof Item ) {
				return sprintf( self::ERROR_PARENT_MISSING, $parentId );
			}
			if ( $parentClassId !== null && !$this->itemHasClass( $parent, [ $parentClassId ] ) ) {
				return sprintf( self::ERROR_PARENT_CLASS, $parentId, $this->classLabel( $expectedFormKey ) );
			}
		}
		return null;
	}

	/**
	 * book-excerpt: auto-generate the description from pages/volume + the
	 * parent book label, and infer year/authors from the parent book's own
	 * statements when blank (mirrors Special:AddSource::fillBookExcerptFromParent).
	 *
	 * @param array<string,mixed> $record
	 */
	private function fillBookExcerptFromParent( string $classKey, array &$record ): ?string {
		if ( SourceFieldMap::formKey( $classKey ) !== 'bookExcerpt' ) {
			return null;
		}
		$parentIds = ItemIdList::split( (string)( $record['parent'] ?? '' ) );
		$parentId = $parentIds[0] ?? '';
		if ( preg_match( '/^Q[1-9]\d*$/', $parentId ) !== 1 ) {
			return null; // missing/invalid parent is validateParent's error
		}
		$parent = $this->lookup->getEntity( new ItemId( $parentId ) );
		if ( !$parent instanceof Item ) {
			return null;
		}

		if ( trim( (string)( $record['description'] ?? '' ) ) === '' ) {
			$parts = [];
			$pages = trim( (string)( $record['pages'] ?? '' ) );
			if ( $pages !== '' ) {
				$parts[] = $this->message( 'libresciencetools-source-bookexcerpt-desc-pages', [ $pages ] );
			}
			$volume = trim( (string)( $record['volume'] ?? '' ) );
			if ( $volume !== '' ) {
				$parts[] = $this->message( 'libresciencetools-source-bookexcerpt-desc-volume', [ $volume ] );
			}
			$parentLabel = EntityLabelText::of( $parent ) ?? '';
			if ( $parts !== [] && $parentLabel !== '' ) {
				$record['description'] = $this->message(
					'libresciencetools-source-bookexcerpt-desc',
					[ implode( ' ', $parts ), $parentLabel ]
				);
			}
		}

		if ( empty( $record['year'] ) ) {
			$year = $this->yearOf( $parent, $this->config->provenancePropertyIds()['date'] ?? null );
			if ( $year !== null ) {
				$record['year'] = (string)$year;
			}
		}
		if ( empty( $record['authors'] ) ) {
			$attributedTo = $this->config->provenancePropertyIds()['attributedTo'] ?? null;
			if ( $attributedTo !== null ) {
				$parentAuthors = $this->entityValuesFor( $parent, $attributedTo );
				if ( $parentAuthors !== [] ) {
					$record['authors'] = implode( ', ', $parentAuthors );
				}
			}
		}
		return null;
	}

	/**
	 * law: normalize the clause payload and the added translations, and set
	 * the content language from the parent legislation (the language is
	 * INHERITED — never set by the client; it drives the payload claim
	 * language AND the item label/description term language, per the ADR).
	 *
	 * @param array<string,mixed> $record
	 */
	private function prepareLaw( string $classKey, array &$record ): ?string {
		if ( SourceFieldMap::formKey( $classKey ) !== 'law' ) {
			return null;
		}
		$content = trim( (string)( $record['content'] ?? '' ) );
		if ( $content !== '' ) {
			$record['content'] = PayloadCodec::escape( $content );
		}
		$parentIds = ItemIdList::split( (string)( $record['parent'] ?? '' ) );
		$parentId = $parentIds[0] ?? '';
		$language = $this->parentLanguage( $parentId );
		$record['language'] = $language;
		// The inherited language is also the term language the label/
		// description are stored under (the law form has no language fields).
		$record['labelLanguage'] = $language;
		// A blank description auto-generates as "provision of {parent}".
		if ( trim( (string)( $record['description'] ?? '' ) ) === '' ) {
			$parent = $this->itemById( $parentId );
			$parentLabel = $parent !== null ? ( EntityLabelText::of( $parent ) ?? '' ) : '';
			if ( $parentLabel !== '' ) {
				$record['description'] = $this->message(
					'libresciencetools-source-law-desc',
					[ $parentLabel ]
				);
			}
		}
		if ( array_key_exists( 'translations', $record ) ) {
			$normalized = TranslationList::normalize( $record['translations'], $language );
			if ( is_string( $normalized ) ) {
				return $normalized;
			}
			$record['translations'] = $normalized;
		}
		return null;
	}

	/**
	 * The parent legislation's `language` statement value (a BCP-47 code),
	 * or `en` when the parent is missing / carries no language.
	 */
	private function parentLanguage( string $parentId ): string {
		$parent = $this->itemById( $parentId );
		$property = $this->config->sourcePropertyIds()['language'] ?? null;
		if ( $parent === null || $property === null ) {
			return 'en';
		}
		foreach ( $parent->getStatements()->getByPropertyId( PropertyIdFactory::create( $property ) ) as $statement ) {
			$value = $statement->getMainSnak()->getDataValue();
			if ( $value instanceof StringValue && $value->getValue() !== '' ) {
				return $value->getValue();
			}
		}
		return 'en';
	}

	/** The item for an id, or null when the id is malformed / missing. */
	private function itemById( string $itemId ): ?Item {
		if ( preg_match( '/^Q[1-9]\d*$/', $itemId ) !== 1 ) {
			return null;
		}
		$item = $this->lookup->getEntity( new ItemId( $itemId ) );
		return $item instanceof Item ? $item : null;
	}

	/**
	 * A law's label: `{reference code} of {parent legislation label}`
	 * (falling back to whichever part is available). The parent
	 * disambiguates the provision, so no class suffix is appended.
	 *
	 * @param array<string,mixed> $record
	 */
	private function lawLabel( array $record ): string {
		$reference = LabelSanitizer::stripMarkup( trim( (string)( $record['referenceCode'] ?? '' ) ) );
		$parentIds = ItemIdList::split( (string)( $record['parent'] ?? '' ) );
		$item = $this->itemById( $parentIds[0] ?? '' );
		$parentLabel = $item !== null ? ( EntityLabelText::of( $item ) ?? '' ) : '';
		if ( $reference === '' ) {
			return $parentLabel;
		}
		return $parentLabel !== '' ? $reference . ' of ' . $parentLabel : $reference;
	}

	// ------------------------------------------------------------- statement helpers

	/**
	 * @param array<string,mixed> $record
	 * @return array<string, DataValue>
	 */
	private function externalIdStatements( string $classKey, array $record ): array {
		$specs = [];
		foreach ( $this->externalIdRecordMap() as $key => $field ) {
			$propertyId = $this->config->externalIdPropertyIds()[$key] ?? null;
			if ( $propertyId === null || empty( $record[$field] ) ) {
				continue;
			}
			$specs[$propertyId] = new StringValue( (string)$record[$field] );
		}
		return $specs;
	}

	/**
	 * @param array<string,mixed> $record
	 * @return array<string, DataValue>
	 */
	private function citationMetadataStatements( string $classKey, array $record ): array {
		$specs = [];
		$map = [
			'givenName' => 'givenName',
			'familyName' => 'familyName',
			'publishedIn' => 'containerTitle',
			'publisher' => 'publisher',
			'pages' => 'pages',
			'volume' => 'volume',
			'issue' => 'issue',
		];
		foreach ( $map as $key => $field ) {
			if ( in_array( $key, $this->citationMetadataFieldExclusions( $classKey ), true ) ) {
				continue;
			}
			$propertyId = $this->config->citationMetadataPropertyIds()[$key] ?? null;
			if ( $propertyId === null || empty( $record[$field] ) ) {
				continue;
			}
			$specs[$propertyId] = new StringValue( (string)$record[$field] );
		}
		return $specs;
	}

	/** The publisher and journal are written as ENTITY values, not strings. */
	private function citationMetadataFieldExclusions( string $classKey ): array {
		return [ 'publisher', 'publishedIn' ];
	}

	/** @return array<string,string> config key => record field */
	private function externalIdRecordMap(): array {
		return [
			'wikidata' => 'wikidataId',
			'isbn' => 'isbn',
			'doi' => 'doi',
			'openalex' => 'openalexWorkId',
			'pubmed' => 'pubmedId',
		];
	}

	private function parseItemId( string $value ): ?ItemId {
		$value = trim( $value );
		if ( preg_match( '/^Q[1-9]\d*$/', $value ) !== 1 ) {
			return null;
		}
		return new ItemId( $value );
	}

	private function itemHasClass( Item $item, array $classItemIds ): bool {
		return EntityClassFilter::hasAnyClass( $item, $classItemIds, $this->config->instanceOfPropertyId() );
	}

	private function yearOf( Item $item, ?string $dateProperty ): ?int {
		if ( $dateProperty === null ) {
			return null;
		}
		foreach ( $item->getStatements()->getByPropertyId( PropertyIdFactory::create( $dateProperty ) ) as $statement ) {
			$value = $statement->getMainSnak()->getDataValue();
			if ( $value instanceof TimeValue ) {
				return (int)substr( $value->getTime(), 1, 4 );
			}
		}
		return null;
	}

	/** @return string[] entity ids of the item's statements on the property */
	private function entityValuesFor( Item $item, string $propertyId ): array {
		$out = [];
		foreach ( $item->getStatements()->getByPropertyId( PropertyIdFactory::create( $propertyId ) ) as $statement ) {
			$value = $statement->getMainSnak()->getDataValue();
			if ( $value instanceof EntityIdValue ) {
				$out[] = $value->getEntityId()->getSerialization();
			}
		}
		return $out;
	}

	/** The " (Class label)" English suffix for a class, or ''. */
	private function classLabelSuffix( string $classKey ): string {
		$label = $this->classLabel( $classKey );
		return $label === '' ? '' : ' (' . $label . ')';
	}

	private function classLabel( string $classKey ): string {
		return $this->message( 'libresciencetools-source-class-' . SourceFieldMap::formKey( $classKey ), [] );
	}

	private function isHttpUrl( string $url ): bool {
		return preg_match( '#^https?://\S+$#i', $url ) === 1;
	}

	private function message( string $key, array $params ): string {
		return ( $this->message )( $key, $params );
	}

}
