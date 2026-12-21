<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Flow;

/**
 * The entity-mode field vocabulary of the Add* special-content flow
 * (quotation / math / code-snippet) — the contract the action=addspecialcontent
 * API module accepts and the discovery endpoint reports. Mirrors
 * SourceFieldMap: the machine-facing vocabulary, separate from the browser
 * form's own review fields.
 *
 * @license GPL-2.0-or-later
 */
final class SpecialContentFieldMap {

	public const KINDS = [ 'quotation', 'math', 'code-snippet' ];

	/** The API kind as the config / Special:Add* flow spells it. */
	private const FORM_KEYS = [ 'code-snippet' => 'code' ];

	/** The config kind key for an API kind (identity for the plain ones). */
	public static function formKey( string $kind ): string {
		return self::FORM_KEYS[$kind] ?? $kind;
	}

	public const ALL_FIELDS = [
		'label',
		'content',
		'note',
		'preNote',
		'contentIsWikitext',
		'labelLanguage',
		'language',
		'programmingLanguage',
		'describes',
		'implementationOf',
		'attributedTo',
		'source',
		'sourceUrl',
		'date',
		// Quotation only: the added translations, a list of
		// { language: string, content: string } rows (the AddQuotation
		// "Add translation" field).
		'translations',
	];

	/** Fields whose value is an item id (Q-number). */
	private const ENTITY_FIELDS = [
		'programmingLanguage',
		'describes',
		'implementationOf',
		'attributedTo',
		'source',
	];

	/** kind => fields the flow accepts for it. */
	private const KIND_FIELDS = [
		'quotation' => [ 'label', 'content', 'labelLanguage', 'language', 'translations', 'attributedTo', 'source', 'sourceUrl', 'date' ],
		'math' => [ 'label', 'content', 'note', 'preNote', 'contentIsWikitext', 'labelLanguage', 'describes', 'attributedTo', 'source', 'sourceUrl', 'date' ],
		'code-snippet' => [ 'label', 'content', 'labelLanguage', 'programmingLanguage', 'implementationOf', 'attributedTo', 'source', 'sourceUrl', 'date' ],
	];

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

	/** A BCP-47 language code, as the flow service validates it. */
	private const LANGUAGE_PATTERN = '^[A-Za-z]{2,8}(?:-[A-Za-z0-9]{2,8})*$';

	/** A single item ID (Q-number). */
	private const ITEM_ID_PATTERN = '^[Qq][1-9]\d*$';

	/** Comma/semicolon-separated item IDs (one statement per id). */
	private const ITEM_ID_LIST_PATTERN = '^\s*[Qq][1-9]\d*(\s*[,;]\s*[Qq][1-9]\d*)*\s*$';

	/**
	 * The machine-readable field schemas (JSON Schema draft 2020-12, emitted
	 * into the contract's `$defs`): the single source for the client-side
	 * validation of every field of the AddSpecialContent flow. Only keywords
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
				'description' => 'A short title for the item, e.g. "E = mc²" or the quotation\'s first words. Required when creating; on update it replaces the label in labelLanguage.',
			],
			'content' => [
				'type' => 'string',
				'minLength' => 1,
				'description' => 'The payload: the quotation text (quotation), LaTeX source (math — enclosing $…$, $$…$$, \\(…\\) or \\[…\\] delimiters are stripped on save), or the source code (code-snippet). Required when creating. Multi-line content is stored backslash-escaped (\\n, \\t, \\r, \\\\) because the wiki\'s string values reject the raw whitespace, and decoded at render time by the wiki. Content items carry no description field.',
			],
			'note' => [
				'type' => 'string',
				'description' => 'Accepted for kind=math only: a wikitext note rendered below the expression (the post-content note). Rich wikitext (links, media and $…$ math render); multi-line notes are stored backslash-escaped like the payload. Ignored for the other kinds.',
			],
			'preNote' => [
				'type' => 'string',
				'description' => 'Accepted for kind=math only: a wikitext note rendered above the expression (the pre-content note). Rich wikitext (links, media and $…$ math render); multi-line notes are stored backslash-escaped like the payload. Ignored for the other kinds.',
			],
			'contentIsWikitext' => [
				'type' => 'string',
				'description' => 'Accepted for kind=math only: set to "1" (or "yes") to store the content as FREE WIKITEXT — parsed as wikitext (tables, links, $…$ math) rather than LaTeX. Use it for case-wise formula tables; the payload is kept verbatim instead of having math delimiters stripped. Ignored for the other kinds.',
			],
			'labelLanguage' => [
				'type' => 'string',
				'pattern' => self::LANGUAGE_PATTERN,
				'description' => 'Language code for the label. Defaults to en.',
			],
			'language' => [
				'type' => 'string',
				'pattern' => self::LANGUAGE_PATTERN,
				'description' => 'Language code of the quotation text. Accepted for kind=quotation only; ignored otherwise. Defaults to en.',
			],
			'programmingLanguage' => [
				'type' => 'string',
				'minLength' => 1,
				'description' => 'Accepted for kind=code-snippet only: the programming language, as an item ID (Q57) or an English label resolved against the wiki\'s items (e.g. "Python").',
			],
			'describes' => [
				'type' => 'string',
				'pattern' => self::ITEM_ID_LIST_PATTERN,
				'description' => 'Accepted for kind=math only: comma/semicolon-separated item IDs (Q99) for the concepts the expression is about. Each element must be an item ID; any invalid element errors the call.',
			],
			'implementationOf' => [
				'type' => 'string',
				'pattern' => self::ITEM_ID_LIST_PATTERN,
				'description' => 'Accepted for kind=code-snippet only: comma/semicolon-separated item IDs for the algorithm or concept the code implements. Same strictness as describes.',
			],
			'attributedTo' => [
				'type' => 'string',
				'pattern' => self::ITEM_ID_LIST_PATTERN,
				'description' => 'Comma/semicolon-separated item IDs (Q94) of the people/works the content is attributed to — one `attributed to` statement per id. A quotation needs attributedTo OR source; when only sources are given, the union of every source\'s authors is inherited.',
			],
			'source' => [
				'type' => 'string',
				'pattern' => self::ITEM_ID_LIST_PATTERN,
				'description' => 'Comma/semicolon-separated item IDs (Q96) of the book/article(s) this item is cited from — one `source` statement per id. A quotation may cite several works; their authors are inherited when attributedTo is blank.',
			],
			'sourceUrl' => [
				'type' => 'string',
				'format' => 'uri',
				'description' => 'The page or document this content comes from, as an http(s) URL.',
			],
			'date' => [
				'type' => 'string',
				'pattern' => '^\d{4}-\d{2}-\d{2}$',
				'description' => 'When the content was created or published, as YYYY-MM-DD at day precision.',
			],
			'translations' => [
				'type' => 'string',
				'description' => 'Accepted for kind=quotation only: added translations as a JSON array of {"language":"fr","content":"…"} rows (the AddQuotation "Add translation" field). The original stays in content/language. A blank language, a duplicate, a translation in the original language, or an invalid JSON shape is rejected by the wiki.',
			],
		];
	}

	/**
	 * @return string[] required on create (never on update)
	 */
	public static function requiredOnCreate( string $kind ): array {
		return [ 'label', 'content' ];
	}

	/**
	 * Groups of fields where at least ONE member is required on create.
	 * A quotation needs an author OR a source; when only sources are given,
	 * the union of their authors is inherited (QuotationSourceAuthor).
	 *
	 * @return string[][]
	 */
	public static function requiredAnyOf( string $kind ): array {
		return $kind === 'quotation' ? [ [ 'attributedTo', 'source' ] ] : [];
	}
}
