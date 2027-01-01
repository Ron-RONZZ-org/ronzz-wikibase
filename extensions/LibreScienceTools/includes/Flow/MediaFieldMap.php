<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Flow;

/**
 * The generic machine-facing field vocabulary of a media page's item
 * (action=addanimation / addanimation-fields, and the MCP animation tools).
 *
 * `page` is the Animation: page title (namespace implied) and `content` the
 * complete HTML document (or an SVG, normalized by the caller); every other
 * field is a fact statement on the sitelinked item:
 *
 *   author        free-text author name (the shared `author name` property)
 *   attributedTo  author/creator entities (`attributed to`, list)
 *   source        source-work entities (`source`, list)
 *   sourceUrl     the source page URL (`source URL`)
 *   year          the year, stored as a year-precision `date`
 *   license       the licence entity (the shared `license` property)
 *   licenseInfo   additional licence information
 *   topic         what the animation is about (`topic`, list)
 *   caption       wikitext caption (monolingual text, one claim per language)
 *   captionLang   language code for `caption` (default content language)
 *
 * @license GPL-2.0-or-later
 */
class MediaFieldMap {

	public const ALL_FIELDS = [
		'page',
		'content',
		'description',
		'attributedTo',
		'author',
		'source',
		'sourceUrl',
		'year',
		'license',
		'licenseInfo',
		'topic',
		'caption',
		'captionLang',
	];

	/** The fields a `clear` list may remove on update. */
	public const CLEARABLE_FIELDS = [
		'attributedTo',
		'author',
		'source',
		'sourceUrl',
		'year',
		'license',
		'licenseInfo',
		'topic',
		'caption',
		'captionLang',
	];

	/**
	 * The machine-readable field schemas (JSON Schema draft 2020-12, emitted
	 * into the contract's `$defs`).
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function fieldSchemas(): array {
		return [
			'page' => [
				'type' => 'string',
				'minLength' => 1,
				'maxLength' => 255,
				'description' => 'The Animation: page name (the namespace is implied), e.g. "PolymerBasics/Newman".',
			],
			'content' => [
				'type' => 'string',
				'minLength' => 1,
				'description' => 'The animation document: a complete HTML document, or an SVG document (wrapped into the minimal HTML shell by the wiki).',
			],
			'description' => [
				'type' => 'string',
				'maxLength' => 2000,
				'description' => 'The item description. Defaults to the document\'s <meta name="description">.',
			],
			'attributedTo' => [
				'type' => 'string',
				'description' => 'Comma/semicolon-separated author/creator item IDs (attributed to).',
			],
			'author' => [
				'type' => 'string',
				'maxLength' => 250,
				'description' => 'Free-text author name (the author name property), for an unlinked author.',
			],
			'source' => [
				'type' => 'string',
				'description' => 'Comma/semicolon-separated source-work item IDs (source).',
			],
			'sourceUrl' => [
				'type' => 'string',
				'format' => 'uri',
				'description' => 'The source page URL (http/https).',
			],
			'year' => [
				'type' => 'string',
				'pattern' => '^\d{4}$',
				'description' => 'The year, stored as a year-precision date.',
			],
			'license' => [
				'type' => 'string',
				'pattern' => '^[Qq][1-9]\d*$',
				'description' => 'The licence item ID (the shared license property).',
			],
			'licenseInfo' => [
				'type' => 'string',
				'maxLength' => 250,
				'description' => 'Additional licence information, free text.',
			],
			'topic' => [
				'type' => 'string',
				'description' => 'Comma/semicolon-separated item IDs for the topic the animation is about.',
			],
			'caption' => [
				'type' => 'string',
				'maxLength' => 2000,
				'description' => 'Wikitext caption for the embed and the Animation: page ($…$/$$…$$ math, links, [[File:…]] allowed); one claim per language.',
			],
			'captionLang' => [
				'type' => 'string',
				'pattern' => '^[a-z][a-z0-9-]{0,15}$',
				'description' => 'Language code for caption (e.g. en, fr, eo); defaults to the page content language.',
			],
		];
	}

	/** @return string[] required on create (never on update) */
	public static function requiredOnCreate(): array {
		return [ 'page', 'content' ];
	}

	/** @return string[] entity-list fields (comma/semicolon-separated item ids) */
	public static function entityListFields(): array {
		return [ 'attributedTo', 'source', 'topic' ];
	}

	/** @return string[] single entity-id fields */
	public static function singleEntityFields(): array {
		return [ 'license' ];
	}

}
