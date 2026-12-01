<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Flow;

/**
 * The machine-facing field vocabulary of an Animation: page's item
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
 *
 * @license GPL-2.0-or-later
 */
final class AnimationFieldMap {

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
	];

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
