<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Spec;

/**
 * Parse the Special:SourceText `raw/` subpage parameter into the addressed
 * target kind and its optional range suffix:
 *
 *   raw/File:X.pdf[/page/N[-M] | /section/N[-M]]    kind = file
 *   raw/item/<Qid>[/page/N[-M] | /section/N[-M]]    kind = item
 *   raw/item/<Qid>/media/                           the media manifest (JSON)
 *   raw/item/<Qid>/media/<id>                       one media File's bytes
 *   raw/File:<name>/media                           the raw bytes of a File
 *
 * The Source-item route addresses the canonical Source-level LLM context
 * (`SourceText\SourceTextResolver`) by item id, so the URL survives a rename
 * of the companion File; the File route keeps addressing one access file
 * directly. The `media/` sub-routes serve the Source's media companions
 * (`SourceText\MediaStore`) and a File page's original bytes under the same
 * gate as the file.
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

	/** Addresses a Source item's media manifest (JSON). */
	public const KIND_ITEM_MEDIA_MANIFEST = 'item-media-manifest';

	/** Addresses one media companion File of a Source item. */
	public const KIND_ITEM_MEDIA_FILE = 'item-media-file';

	/** Addresses a File page's original bytes (`File:<name>/media`). */
	public const KIND_FILE_MEDIA = 'file-media';

	/** Subpage prefix of the Source-item route. */
	private const ITEM_PREFIX = 'item/';

	/** Subpage segment of the media sub-route. */
	private const MEDIA_SEGMENT = 'media';

	/** `File:<name>/media` (the File page's original bytes). */
	private const FILE_MEDIA_REGEX = '#^File:(.+)/media/?$#i';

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

	/**
	 * Parse the Source-item media sub-route, or null when the subpage is not
	 * a media route (it is then handled by `parse()`).
	 *
	 * `item/<Qid>/media` and `item/<Qid>/media/` address the manifest;
	 * `item/<Qid>/media/<id>` addresses one media File by its id.
	 *
	 * @return array{kind:string,target:string,mediaId:string}|null
	 */
	public static function parseItemMedia( string $rawSubPage ): ?array {
		$rest = trim( $rawSubPage );
		if ( !self::isItemRoute( $rest ) ) {
			return null;
		}
		$rest = substr( $rest, strlen( self::ITEM_PREFIX ) );
		$segments = explode( '/', $rest, 2 );
		$qid = trim( (string)$segments[0] );
		if ( $qid === '' || !isset( $segments[1] ) ) {
			return null;
		}
		$tail = $segments[1];
		if ( $tail !== self::MEDIA_SEGMENT && !str_starts_with( $tail, self::MEDIA_SEGMENT . '/' ) ) {
			return null;
		}
		$mediaId = trim( substr( $tail, strlen( self::MEDIA_SEGMENT ) ), '/' );
		if ( $mediaId === '' ) {
			return [
				'kind' => self::KIND_ITEM_MEDIA_MANIFEST,
				'target' => $qid,
				'mediaId' => '',
			];
		}
		return [
			'kind' => self::KIND_ITEM_MEDIA_FILE,
			'target' => $qid,
			'mediaId' => $mediaId,
		];
	}

	/**
	 * Parse the File-page raw media sub-route (`File:<name>/media`), or null
	 * when the subpage is not one (it is then handled by `parse()`).
	 *
	 * @return array{kind:string,target:string}|null
	 */
	public static function parseFileMedia( string $rawSubPage ): ?array {
		$rest = trim( $rawSubPage );
		if ( preg_match( self::FILE_MEDIA_REGEX, $rest, $m ) !== 1 ) {
			return null;
		}
		$name = trim( (string)$m[1] );
		if ( $name === '' ) {
			return null;
		}
		return [
			'kind' => self::KIND_FILE_MEDIA,
			'target' => 'File:' . $name,
		];
	}
}
