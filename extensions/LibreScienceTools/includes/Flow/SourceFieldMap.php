<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Flow;

/**
 * The entity-mode field vocabulary of the AddSource flow — the contract the
 * action=addsource API module accepts and the action=addsource-fields
 * discovery endpoint reports. One source of truth for class→field exposure
 * and required-on-create rules, so the API module, the discovery endpoint
 * and the MCP describe tool can never drift apart (the 
 * "webpage rejects authors yet demands one" bug of 2026-08-30 was exactly
 * that drift).
 *
 * The browser form's own review-field vocabulary (issuedYear, publishedIn,
 * accessMode, …) is separate and stays with SpecialAddSource; this map is
 * the machine-facing contract.
 *
 * @license GPL-2.0-or-later
 */
final class SourceFieldMap {

	/** Every class the AddSource flow can create. */
	public const CLASS_KEYS = [
		'book',
		'scholarly-article',
		'website',
		'webpage',
		'song',
		'film',
		'video',
		'youtube-channel',
		'youtube-video',
		'book-excerpt',
		// Zotero/CSL-aligned batch.
		'newspaper-article',
		'magazine-article',
		'conference-paper',
		'report',
		'document',
		'thesis',
		'manuscript',
		'patent',
		'legal-case',
		'legislation',
		'bill',
		'treaty',
		'interview',
		'map',
		'presentation',
		'dataset',
		// A written record of spoken/audiovisual content (metadata-only: the
		// transcript itself is linked through the access field).
		'transcript',
		// Catch-all (historical texts, inscriptions, …).
		'text',
		// A particular clause/provision of a legislation (child of
		// legislation; carries a monolingual payload + translations).
		'law',
	];

	/** Every field the entity-mode vocabulary knows. */
	public const ALL_FIELDS = [
		'title',
		'description',
		'authors',
		// The editors of a collective work / book chapter: one item-typed
		// statement per editor (P98-aligned), accepted for book and
		// book-excerpt.
		'editors',
		'publisher',
		'journal',
		'volume',
		'issue',
		'pages',
		'chapters',
		'tableOfContents',
		'year',
		'isbn',
		'doi',
		'wikidataId',
		'openalexWorkId',
		'pubmedId',
		'url',
		'duration',
		'youtubeChannelId',
		'youtubeVideoId',
		'accessUrl',
		// Attach ONE File: page as an access file of the source (append-only;
		// the browser form's multi-entry editor uses `accessEntries`, which is
		// an internal replace-list field and is NOT part of this contract).
		// Accepted by every citable class except `law` (a provision inherits
		// its legislation's access).
		'accessFile',
		'parent',
		// Zotero/CSL-aligned batch: legal/official-document facts.
		'court',
		'territorialJurisdiction',
		'territorialJurisdictionLabel',
		'caseNumber',
		'patentNumber',
		'reportNumber',
		'legislationNumber',
		// International legal texts (a boolean marker replacing territorial
		// jurisdiction).
		'international',
		// The language(s) of the source (BCP-47 codes): written as one
		// `language` string statement per code. `language` is the primary
		// (or the `__other__` sentinel, resolved from `otherLanguage` free
		// text); `additionalLanguages` is a comma-separated code list.
		// `labelLanguage` is the SEPARATE term language the item label/
		// description are stored under (default `en`) — a French-language
		// book can carry an English label.
		'language',
		'additionalLanguages',
		'otherLanguage',
		'labelLanguage',
		// A legal provision's identifier within its legislation, plus the
		// clause text (monolingual, inherited language) and its added
		// translations (the AddQuotation shape).
		'referenceCode',
		'content',
		'translations',
		// `abstract` is a monolingual-text STATEMENT (one claim per language);
		// the Source: page section renders it. `bookSummary` is still page
		// prose — the API-safe name for a book's Summary (the `summary` API
		// parameter is the edit summary; the service maps bookSummary → the
		// page-skeleton `summary` key).
		'abstract',
		'bookSummary',
		// `keywords` is page prose (the == Key words == section) and
		// `keywordsProvenance` its attribution line — the API counterpart of
		// the review form's keywords + provenance fields.
		'keywords',
		'keywordsProvenance',
	];

	/** The parent class key each child class requires. */
	public const PARENT_CLASS = [
		'webpage' => 'website',
		'youtube-video' => 'youtube-channel',
		'book-excerpt' => 'book',
		// A legal provision belongs to its legislation.
		'law' => 'legislation',
	];

	/** The API class keys as the Special:AddSource flow spells them. */
	private const FORM_KEYS = [
		'scholarly-article' => 'scholarlyArticle',
		'youtube-channel' => 'youtubeChannel',
		'youtube-video' => 'youtubeVideo',
		'book-excerpt' => 'bookExcerpt',
		'newspaper-article' => 'newspaperArticle',
		'magazine-article' => 'magazineArticle',
		'conference-paper' => 'conferencePaper',
		'legal-case' => 'legalCase',
	];

	/** The API class key for a form class key (identity for the plain ones). */
	public static function formKey( string $classKey ): string {
		return self::FORM_KEYS[$classKey] ?? $classKey;
	}

	/** The form class key for an API class key (identity for the plain ones). */
	public static function apiKey( string $formKey ): string {
		$apiKey = array_search( $formKey, self::FORM_KEYS, true );
		return $apiKey !== false ? $apiKey : $formKey;
	}

	/** Fields whose value is an entity id (Q-number), never a bare string. */
	private const ENTITY_FIELDS = [ 'authors', 'editors', 'publisher', 'journal', 'parent', 'court' ];

	/** The fields each class exposes. Kept in step with the Special:AddSource
	 *  review form: every class has an authors field (required except for
	 *  book-excerpt), child classes carry parent, website carries no year. */
	private const CLASS_FIELDS = [
		'book' => [ 'title', 'description', 'language', 'additionalLanguages', 'otherLanguage', 'labelLanguage', 'authors', 'editors', 'publisher', 'pages', 'year', 'isbn', 'accessUrl', 'wikidataId', 'bookSummary', 'keywords', 'keywordsProvenance', 'tableOfContents' ],
		'scholarly-article' => [ 'title', 'description', 'language', 'additionalLanguages', 'otherLanguage', 'labelLanguage', 'authors', 'journal', 'publisher', 'volume', 'issue', 'pages', 'year', 'doi', 'accessUrl', 'wikidataId', 'openalexWorkId', 'pubmedId', 'abstract', 'keywords', 'keywordsProvenance', 'tableOfContents' ],
		'website' => [ 'title', 'description', 'language', 'additionalLanguages', 'otherLanguage', 'labelLanguage', 'authors', 'url', 'wikidataId' ],
		'webpage' => [ 'title', 'description', 'language', 'additionalLanguages', 'otherLanguage', 'labelLanguage', 'authors', 'url', 'year', 'parent', 'wikidataId', 'keywords', 'keywordsProvenance' ],
		'song' => [ 'title', 'description', 'language', 'additionalLanguages', 'otherLanguage', 'labelLanguage', 'authors', 'year', 'duration', 'accessUrl' ],
		'film' => [ 'title', 'description', 'language', 'additionalLanguages', 'otherLanguage', 'labelLanguage', 'authors', 'year', 'duration', 'accessUrl', 'tableOfContents' ],
		'video' => [ 'title', 'description', 'language', 'additionalLanguages', 'otherLanguage', 'labelLanguage', 'authors', 'year', 'duration', 'url', 'keywords', 'keywordsProvenance', 'tableOfContents' ],
		'youtube-channel' => [ 'title', 'description', 'language', 'additionalLanguages', 'otherLanguage', 'labelLanguage', 'authors', 'year', 'url', 'youtubeChannelId' ],
		'youtube-video' => [ 'title', 'description', 'language', 'additionalLanguages', 'otherLanguage', 'labelLanguage', 'authors', 'year', 'duration', 'url', 'youtubeVideoId', 'parent', 'keywords', 'keywordsProvenance', 'tableOfContents' ],
		'book-excerpt' => [ 'title', 'description', 'language', 'additionalLanguages', 'otherLanguage', 'labelLanguage', 'authors', 'editors', 'pages', 'volume', 'chapters', 'year', 'doi', 'accessUrl', 'parent', 'tableOfContents', 'abstract' ],
		// Zotero/CSL-aligned batch. authors is omitted where it is not
		// meaningful (legal texts) — requiredOnCreate follows the exposure.
		'newspaper-article' => [ 'title', 'description', 'language', 'additionalLanguages', 'otherLanguage', 'labelLanguage', 'authors', 'publisher', 'pages', 'year', 'url', 'accessUrl', 'wikidataId' ],
		'magazine-article' => [ 'title', 'description', 'language', 'additionalLanguages', 'otherLanguage', 'labelLanguage', 'authors', 'publisher', 'volume', 'issue', 'pages', 'year', 'url', 'accessUrl', 'wikidataId' ],
		'conference-paper' => [ 'title', 'description', 'language', 'additionalLanguages', 'otherLanguage', 'labelLanguage', 'authors', 'publisher', 'pages', 'year', 'doi', 'url', 'accessUrl', 'wikidataId', 'openalexWorkId', 'abstract', 'tableOfContents' ],
		'report' => [ 'title', 'description', 'language', 'additionalLanguages', 'otherLanguage', 'labelLanguage', 'authors', 'publisher', 'reportNumber', 'year', 'url', 'accessUrl', 'wikidataId', 'tableOfContents' ],
		'document' => [ 'title', 'description', 'language', 'additionalLanguages', 'otherLanguage', 'labelLanguage', 'authors', 'publisher', 'reportNumber', 'year', 'url', 'accessUrl', 'wikidataId', 'tableOfContents' ],
		'thesis' => [ 'title', 'description', 'language', 'additionalLanguages', 'otherLanguage', 'labelLanguage', 'authors', 'publisher', 'year', 'url', 'accessUrl', 'wikidataId', 'tableOfContents' ],
		'manuscript' => [ 'title', 'description', 'language', 'additionalLanguages', 'otherLanguage', 'labelLanguage', 'authors', 'year', 'url', 'accessUrl', 'wikidataId', 'tableOfContents' ],
		'patent' => [ 'title', 'description', 'language', 'additionalLanguages', 'otherLanguage', 'labelLanguage', 'authors', 'patentNumber', 'year', 'url', 'wikidataId' ],
		'legal-case' => [ 'title', 'description', 'language', 'additionalLanguages', 'otherLanguage', 'labelLanguage', 'court', 'territorialJurisdiction', 'territorialJurisdictionLabel', 'caseNumber', 'international', 'year', 'url', 'wikidataId' ],
		'legislation' => [ 'title', 'description', 'language', 'additionalLanguages', 'otherLanguage', 'labelLanguage', 'territorialJurisdiction', 'territorialJurisdictionLabel', 'legislationNumber', 'international', 'year', 'url', 'wikidataId', 'tableOfContents' ],
		'bill' => [ 'title', 'description', 'language', 'additionalLanguages', 'otherLanguage', 'labelLanguage', 'territorialJurisdiction', 'territorialJurisdictionLabel', 'legislationNumber', 'international', 'year', 'url', 'wikidataId', 'tableOfContents' ],
		'treaty' => [ 'title', 'description', 'language', 'additionalLanguages', 'otherLanguage', 'labelLanguage', 'territorialJurisdiction', 'territorialJurisdictionLabel', 'international', 'year', 'url', 'wikidataId', 'tableOfContents' ],
		'interview' => [ 'title', 'description', 'language', 'additionalLanguages', 'otherLanguage', 'labelLanguage', 'authors', 'publisher', 'year', 'url', 'wikidataId', 'tableOfContents' ],
		'map' => [ 'title', 'description', 'language', 'additionalLanguages', 'otherLanguage', 'labelLanguage', 'authors', 'publisher', 'year', 'url', 'accessUrl', 'wikidataId' ],
		'presentation' => [ 'title', 'description', 'language', 'additionalLanguages', 'otherLanguage', 'labelLanguage', 'authors', 'year', 'url', 'wikidataId', 'tableOfContents' ],
		'dataset' => [ 'title', 'description', 'language', 'additionalLanguages', 'otherLanguage', 'labelLanguage', 'authors', 'publisher', 'year', 'url', 'accessUrl', 'wikidataId' ],
		// A transcript: a written record of spoken/audiovisual content. The
		// transcript itself is an external resource — the access field links
		// the URL/download/file; no publisher/URL/Wikidata field (the
		// requested metadata-only shape, similar to `document`).
		'transcript' => [ 'title', 'description', 'language', 'additionalLanguages', 'otherLanguage', 'labelLanguage', 'authors', 'year', 'accessUrl', 'tableOfContents' ],
		// Catch-all: any text — historical texts, inscriptions, documents of
		// uncertain nature.
		'text' => [ 'title', 'description', 'language', 'additionalLanguages', 'otherLanguage', 'labelLanguage', 'authors', 'year', 'url', 'accessUrl', 'wikidataId', 'tableOfContents' ],
		// A legal provision: the clause text is the payload (monolingual,
		// language inherited from the parent legislation — never set by the
		// client), with optional added translations. It carries NO title
		// field: the label is derived (reference code + parent label) and
		// there is no `language` field (inherited).
		'law' => [ 'referenceCode', 'content', 'translations', 'description', 'parent' ],
	];

	/**
	 * Fields every citable class accepts, whatever its metadata shape: a work
	 * can always carry an access copy.
	 */
	private const UNIVERSAL_FIELDS = [ 'accessFile' ];

	/** @return string[] */
	public static function fieldsForClass( string $classKey ): array {
		$fields = self::CLASS_FIELDS[$classKey] ?? [];
		// A legal provision is a clause of its legislation: the access copy
		// belongs to the parent act, not to the clause.
		if ( $classKey === 'law' ) {
			return $fields;
		}
		return array_values( array_unique( array_merge( $fields, self::UNIVERSAL_FIELDS ) ) );
	}

	public static function acceptsField( string $classKey, string $field ): bool {
		return in_array( $field, self::fieldsForClass( $classKey ), true );
	}

	public static function isEntityTyped( string $field ): bool {
		return in_array( $field, self::ENTITY_FIELDS, true );
	}

	public static function isChildClass( string $classKey ): bool {
		return isset( self::PARENT_CLASS[$classKey] );
	}

	/**
	 * Fields that must be present when creating (never on update — update
	 * replaces only the statements for provided fields).
	 *
	 * Title is the ONLY universally required field: every other fact
	 * (authors, year, publisher, …) can genuinely be unknown (e.g. a text
	 * of unknown authorship). Child classes additionally require their
	 * parent — a part-of relation is structural, not bibliographic metadata.
	 *
	 * @return string[]
	 */
	/** A BCP-47 language code, as the flow service validates it. */
	private const LANGUAGE_PATTERN = '^[A-Za-z]{2,8}(?:-[A-Za-z0-9]{2,8})*$';

	/** The primary source language: a BCP-47 code or the "Other" sentinel. */
	private const SOURCE_LANGUAGE_PATTERN = '^(?:[A-Za-z]{2,8}(?:-[A-Za-z0-9]{2,8})*|Other)$';

	/** A single item ID (Q-number). */
	private const ITEM_ID_PATTERN = '^[Qq][1-9]\d*$';

	/**
	 * The machine-readable field schemas (JSON Schema draft 2020-12, emitted
	 * into the contract's `$defs`): the single source for the client-side
	 * validation of every field of the AddSource flow. Only keywords Ajv 2020
	 * + ajv-formats validate natively are used.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function fieldSchemas(): array {
		return [
			'title' => [
				'type' => 'string',
				'minLength' => 1,
				'maxLength' => 250,
				'description' => 'The work\'s title; becomes the item label. Required when creating.',
			],
			'description' => [
				'type' => 'string',
				'maxLength' => 2000,
				'description' => 'A short description; becomes the item\'s English description.',
			],
			'abstract' => [
				'type' => [ 'string', 'array' ],
				'items' => [
					'type' => 'object',
					'required' => [ 'language', 'text' ],
					'properties' => [
						'language' => [ 'type' => 'string', 'description' => 'BCP-47 language code of this abstract.' ],
						'text' => [ 'type' => 'string', 'description' => 'The abstract text in this language; a blank text clears that language on update.' ],
						'provenance' => [ 'type' => 'string', 'description' => 'Provenance of this abstract (the statement\'s `content source` qualifier): openalex, crossref, wikipedia, an http(s) URL, or a short single-line free text. Blank writes no qualifier; on update the submitted row provenance is authoritative (a blank removes the qualifier).' ],
					],
				],
				'description' => 'The work\'s abstract, as one monolingual-text statement per language (the Source: page section renders it). A flat string is shorthand for a single row in the source language (the `language` field when it is one BCP-47 code, else labelLanguage, default en). The array form writes each {language, text, provenance} row; on update a listed language is replaced (a blank text clears it) and an unlisted language is kept. Accepted for scholarly-article, conference-paper and book-excerpt.',
			],
			'bookSummary' => [
				'type' => 'string',
				'description' => 'A book\'s summary; written as the == Summary == section of the classic Source: page on create. The API field is bookSummary because summary is the edit-summary parameter. Page prose, not an item statement.',
			],
			'keywords' => [
				'type' => 'string',
				'description' => 'Key words written as the == Key words == section of the classic Source: page. Page prose, not an item statement. Accepted for scholarly-article, book, webpage, video and youtube-video.',
			],
			'keywordsProvenance' => [
				'type' => 'string',
				'description' => 'Provenance of the keywords attribution line (write it with `keywords`): openalex, crossref, wikipedia, an http(s) URL, or a short single-line free text; blank means no attribution line.',
			],
			'language' => [
				'type' => 'string',
				'pattern' => self::SOURCE_LANGUAGE_PATTERN,
				'description' => 'The primary source language as an ISO 639 code (e.g. fr), or the literal "Other" paired with otherLanguage. Stored as a language statement (citable metadata); the item label and description term language is the separate labelLanguage field.',
			],
			'additionalLanguages' => [
				'type' => 'string',
				'description' => 'Comma/semicolon-separated additional ISO 639 language codes for a source available in several languages; the wiki writes one language statement per code.',
			],
			'otherLanguage' => [
				'type' => 'string',
				'maxLength' => 100,
				'description' => 'The free-text language used when language is "Other" (a language outside the ISO 639 list); stored verbatim as the language statement.',
			],
			'labelLanguage' => [
				'type' => 'string',
				'pattern' => self::LANGUAGE_PATTERN,
				'description' => 'The language the item label and description are stored in (default en). Independent of the source language(s).',
			],
			'authors' => [
				'type' => 'string',
				'description' => 'Comma/semicolon-separated item IDs of the authors or creators (agent-class items, e.g. Q6 person items). Prefer authorNames for a pasted author list.',
			],
			'editors' => [
				'type' => 'string',
				'description' => 'Comma/semicolon-separated item IDs of the editors of a collective work or book chapter (agent-class items, e.g. Person items); one statement per editor. Accepted for book and book-excerpt. Prefer editorNames for a pasted editor list.',
			],
			'publisher' => [
				'type' => 'string',
				'pattern' => self::ITEM_ID_PATTERN,
				'description' => 'The publisher, as an item ID (entity-only on this flow). Accepted for book and scholarly-article.',
			],
			'journal' => [
				'type' => 'string',
				'pattern' => self::ITEM_ID_PATTERN,
				'description' => 'The journal, as an item ID (entity-only). Accepted for scholarly-article only.',
			],
			'volume' => [
				'type' => 'string',
				'description' => 'Volume (scholarly-article, magazine-article, book-excerpt).',
			],
			'issue' => [
				'type' => 'string',
				'description' => 'Issue (scholarly-article, magazine-article).',
			],
			'pages' => [
				'type' => 'string',
				'description' => 'Page range or count (book, scholarly-article, newspaper-article, magazine-article, conference-paper).',
			],
			'chapters' => [
				'type' => 'string',
				'description' => 'Chapter count or range (book-excerpt only).',
			],
			'tableOfContents' => [
				'type' => 'string',
				'description' => 'A multiline table of contents of a long source (one entry per line); stored as a string statement and shown in a collapsible section on the Source: page. Used by the raw-text endpoint for large files when no page range is requested.',
			],
			'year' => [
				'type' => 'string',
				'pattern' => '^\d{4}$',
				'description' => 'Publication or creation year; stored on the date property at year precision. Omitted on website (dynamic).',
			],
			'isbn' => [
				'type' => 'string',
				'description' => 'ISBN-13 (book only).',
			],
			'doi' => [
				'type' => 'string',
				'description' => 'DOI (scholarly-article, conference-paper, book-excerpt).',
			],
			'wikidataId' => [
				'type' => 'string',
				'description' => 'The corresponding Wikidata entity ID, e.g. Q571, stored as a Wikidata ID statement.',
			],
			'openalexWorkId' => [
				'type' => 'string',
				'description' => 'OpenAlex Work ID, stored bare (scholarly-article, conference-paper).',
			],
			'pubmedId' => [
				'type' => 'string',
				'description' => 'PubMed ID (scholarly-article).',
			],
			'url' => [
				'type' => 'string',
				'format' => 'uri',
				'description' => 'The work\'s URL (website, webpage, video, youtube-channel, youtube-video and the document classes), as an http(s) URL.',
			],
			'duration' => [
				'type' => 'string',
				'description' => 'Runtime as MM:SS or HH:MM:SS, stored as whole seconds (song, film, video, youtube-video).',
			],
			'youtubeChannelId' => [
				'type' => 'string',
				'description' => 'The channel ID, e.g. UC… (youtube-channel).',
			],
			'youtubeVideoId' => [
				'type' => 'string',
				'description' => 'The video ID (youtube-video).',
			],
			'accessUrl' => [
				'type' => 'string',
				'format' => 'uri',
				'description' => 'A non-direct access URL for the work, as an http(s) URL (the classes that expose an access field).',
			],
			'accessFile' => [
				'type' => 'object',
				'required' => [ 'filepath' ],
				'properties' => [
					'filepath' => [
						'type' => 'string',
						'minLength' => 1,
						'description' => 'Path of the file inside an allowed upload directory — e.g. a chat attachment path from list_chat_files (the OWUI store path the writer mounts read-only).',
					],
					'internal' => [
						'type' => 'boolean',
						'description' => 'Internal use only (default true): gates the bytes to logged-in readers and records "All rights reserved". Set false only for a public-domain/open-licensed copy AND pass license.',
					],
					'license' => [
						'type' => 'string',
						'pattern' => self::ITEM_ID_PATTERN,
						'description' => 'Licence item id; required when internal is false.',
					],
					'language' => [
						'type' => 'string',
						'description' => 'BCP-47 language of this access copy (defaults to the source language).',
					],
					'description' => [
						'type' => 'string',
						'maxLength' => 2000,
						'description' => 'File page description.',
					],
				],
				'if' => [
					'required' => [ 'internal' ],
					'properties' => [ 'internal' => [ 'const' => false ] ],
				],
				'then' => [ 'required' => [ 'license' ] ],
				'description' => 'Attach ONE file as the source access file (the Special:AddSource access editor). The bytes are uploaded through the wiki action=accessupload (the server names the file from the source label and sets the internal-use marker), then the access-file item and the has access file statement are written. Internal use is the default; a public file requires a licence Q-id. Idempotent: an already-linked file is a no-op (alreadyLinked). When the upload succeeds but the attach fails, the result is marked partial with the File: title.',
			],
			'parent' => [
				'type' => 'string',
				'description' => 'One or more parent-class items, comma-separated, written as part of statements: the website for a webpage, the channel for a youtube-video, the book for a book-excerpt, the legislation for a legal-provision. Required when creating those classes; each must be an existing item of the parent class.',
			],
			'court' => [
				'type' => 'string',
				'pattern' => self::ITEM_ID_PATTERN,
				'description' => 'The court, as an item ID (legal-case).',
			],
			'territorialJurisdiction' => [
				'type' => 'string',
				'description' => 'Comma-separated OpenStreetMap ids (node|way|relation/<id>) for the territorial jurisdiction (the legal texts). Multi-value — the wiki writes one statement per id.',
			],
			'territorialJurisdictionLabel' => [
				'type' => 'string',
				'description' => 'A JSON object mapping each territorialJurisdiction id to its human-readable label (the hidden label sibling of the jurisdiction combobox).',
			],
			'caseNumber' => [
				'type' => 'string',
				'description' => 'The case number (legal-case).',
			],
			'patentNumber' => [
				'type' => 'string',
				'description' => 'The patent number (patent).',
			],
			'reportNumber' => [
				'type' => 'string',
				'description' => 'The report number (report, document).',
			],
			'legislationNumber' => [
				'type' => 'string',
				'description' => 'The legislation number (legislation, bill).',
			],
			'international' => [
				'type' => 'string',
				'description' => 'A marker (value \'yes\') for an international legal text (legal-case, legislation, bill, treaty); it replaces the territorial jurisdiction.',
			],
			'referenceCode' => [
				'type' => 'string',
				'maxLength' => 250,
				'description' => 'The provision\'s identifier within its legislation, e.g. "Article 5" or "§ 3" (legal-provision only). Required when creating a legal-provision.',
			],
			'content' => [
				'type' => 'string',
				'description' => 'The clause text of a legal-provision (monolingual; its language is INHERITED from the parent legislation). Required when creating a legal-provision.',
			],
			'translations' => [
				'type' => 'array',
				'items' => [
					'type' => 'object',
					'required' => [ 'language', 'content' ],
					'properties' => [
						'language' => [ 'type' => 'string', 'description' => 'BCP-47 language code of the translation.' ],
						'content' => [ 'type' => 'string', 'description' => 'The translated clause text.' ],
					],
				],
				'description' => 'Added translations of a legal-provision, one {language, content} row per language (the AddQuotation shape). The original clause stays in content; each row is stored as a monolingual translation claim.',
			],
		];
	}

	public static function requiredOnCreate( string $classKey ): array {
		// A legal provision has no title field: its label is derived from
		// the reference code + the parent legislation, and the clause text
		// is the payload. Required: the reference code, the clause content
		// (a provision with no text is meaningless) and the parent.
		if ( $classKey === 'law' ) {
			return [ 'referenceCode', 'content', 'parent' ];
		}
		$required = [ 'title' ];
		if ( self::isChildClass( $classKey ) ) {
			$required[] = 'parent';
		}
		return $required;
	}
}
