<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Spec;

/**
 * Parse the Special:SourceText `raw/` subpage parameter into the addressed
 * target kind and its optional range suffix:
 *
 *   raw/File:X.pdf[/page/N[-M] | /section/N[-M]]    kind = file
 *   raw/item/<Qid>[/page/N[-M] | /section/N[-M]]    kind = item
 *
 * The Source-item route addresses the canonical Source-level LLM context
 * (`SourceText\SourceTextResolver`) by item id, so the URL survives a rename
 * of the companion File; the File route keeps addressing one access file
 * directly.
 *
 * Pure PHP (no MediaWiki runtime) — unit-tested by
 * tests/Unit/Spec/SourceTextRouteTest.php.
 *
 * @license GPL-2.0-or-later
 */
final class SourceTextRoute {

	/** Addresses one access File page. */
	public const KIND_FILE = 'file';

	/** Addresses a Source item's canonical LLM context. */
	public const KIND_ITEM = 'item';

	/** Subpage prefix of the Source-item route. */
	private const ITEM_PREFIX = 'item/';

	/**
	 * @return array{
	 *   kind:string,
	 *   target:string,
	 *   suffix:array{
	 *     file:string,kind:?string,from:?int,to:?int,error:?string,failedKind:?string
	 *   }
	 * }
	 */
	public static function parse( string $rawSubPage ): array {
		$rest = trim( $rawSubPage );
		if ( self::isItemRoute( $rest ) ) {
			$suffix = SourceTextSuffix::parse( substr( $rest, strlen( self::ITEM_PREFIX ) ) );
			return [
				'kind' => self::KIND_ITEM,
				'target' => trim( $suffix['file'] ),
				'suffix' => $suffix,
			];
		}
		$suffix = SourceTextSuffix::parse( $rest );
		return [
			'kind' => self::KIND_FILE,
			'target' => trim( $suffix['file'] ),
			'suffix' => $suffix,
		];
	}

	/** Whether a raw subpage addresses a Source item rather than a file. */
	public static function isItemRoute( string $rawSubPage ): bool {
		return stripos( trim( $rawSubPage ), self::ITEM_PREFIX ) === 0;
	}
}
