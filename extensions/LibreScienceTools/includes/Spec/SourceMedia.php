<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Spec;

/**
 * Naming and metadata rules for a Source's LLM-context MEDIA companions
 * (figures and tables extracted from a PDF, or text blocks).
 *
 * A media companion is a File page named deterministically after the Source
 * item's English label, the media id and the extension:
 *
 *   File:<Source item English label> media <id>.<ext>
 *
 * The id is the figure/table caption key (`Figure 3.2` → `fig-3-2`,
 * `Table 2.1` → `tab-2-1`, mirroring the pdf-media service's own id rule)
 * or, for an uncaptioned graphic, an auto id `fig-p<page>-<ordinal>` /
 * `tab-p<page>-<ordinal>`. The extension is `png`/`jpg`/`webp` for images
 * and `txt`/`md` for text blocks.
 *
 * The File page prose is the media's manifest record: the id, kind, page,
 * caption and content type are written as `Key: value` lines and parsed
 * back (`parsePageText`), so the manifest needs no extra storage.
 *
 * Pure PHP (no MediaWiki runtime) — unit-tested by
 * tests/Unit/Spec/SourceMediaTest.php.
 *
 * @license GPL-2.0-or-later
 */
final class SourceMedia {

	/** Namespace prefix of a media File title. */
	public const TITLE_PREFIX = 'File:';

	/** A valid media id: lower-case alphanumerics, `_`, `.` and `-`. */
	public const ID_PATTERN = '/^[a-z0-9][a-z0-9._-]*$/';

	/** The longest media id (a File name component). */
	public const MAX_ID_LENGTH = 80;

	/** The world `media <id>.<ext>` sits in a media File title. */
	public const TITLE_WORD = 'media';

	public const KIND_FIGURE = 'figure';

	public const KIND_TABLE = 'table';

	public const KIND_TEXT = 'text';

	/** The extension used for a text-block media file by default. */
	public const DEFAULT_TEXT_EXTENSION = 'txt';

	/** The extension a rendered figure/table image is written with. */
	public const DEFAULT_IMAGE_EXTENSION = 'png';

	/** Image extensions a media companion may carry. */
	public const IMAGE_EXTENSIONS = [ 'png', 'jpg', 'jpeg', 'webp' ];

	/** Text-block extensions a media companion may carry. */
	public const TEXT_EXTENSIONS = [ 'txt', 'md' ];

	private const MIME_BY_EXTENSION = [
		'png' => 'image/png',
		'jpg' => 'image/jpeg',
		'jpeg' => 'image/jpeg',
		'webp' => 'image/webp',
		'txt' => 'text/plain; charset=utf-8',
		'md' => 'text/markdown; charset=utf-8',
	];

	private const EXTENSION_BY_MIME = [
		'image/png' => 'png',
		'image/jpeg' => 'jpg',
		'image/webp' => 'webp',
		'text/plain' => 'txt',
		'text/markdown' => 'md',
	];

	/** The `… media <id>.<ext>` tail of a media File page name. */
	private const TITLE_TAIL_REGEX = '/^(?:.*\s)?media[ ](?<id>[a-z0-9][a-z0-9._-]*)\.(?<ext>[a-z0-9]+)$/i';

	/**
	 * The caption→id rule of the pdf-media service: a caption starting with a
	 * figure/table/scheme/chart/diagram/plate label and a number yields
	 * `fig-<number>` / `tab-<number>` (lower-case, non-alphanumeric runs
	 * dash-joined: `Figure 3.2:` → `fig-3-2`, `Table 2.1:` → `tab-2-1`).
	 */
	// A boundary lookahead, not a required separator: "FIGURE 1.5 Caption"
	// (space after the number) must keep its decimal part; a required
	// [.:)] let the number backtrack to "1" and turned both FIGURE 1.5 and
	// FIGURE 1.6 into "fig-1".
	// Case-sensitive outside the kind word: the [A-Z] after the space must be
	// really upper-case, so a sentence mention ("Table 2 summarizes …") is
	// not a caption.
	private const CAPTION_ID_REGEX = '/^\s*(?<kind>(?i:figure|fig\.?|table|scheme|chart|diagram|plate))\s*'
		. '(?<number>[A-Za-z]?\d+(?:\s*[.\-\x{2013}\x{2014}]\s*\d+)*|[IVXLC]+)'
		. '(?=[.:)\]\-\x{2013}\x{2014}]|$|\s+[A-Z0-9(\[\x{201c}"\-\x{2013}\x{2014}])/u';

	/** Whether an id is a valid media id. */
	public static function isValidId( string $id ): bool {
		return strlen( $id ) <= self::MAX_ID_LENGTH
			&& preg_match( self::ID_PATTERN, $id ) === 1;
	}

	/** Whether an extension is a media extension (image or text block). */
	public static function isValidExtension( string $extension ): bool {
		return in_array( strtolower( trim( $extension ) ), self::IMAGE_EXTENSIONS, true )
			|| in_array( strtolower( trim( $extension ) ), self::TEXT_EXTENSIONS, true );
	}

	/** Whether an extension is an image extension. */
	public static function isImageExtension( string $extension ): bool {
		return in_array( strtolower( trim( $extension ) ), self::IMAGE_EXTENSIONS, true );
	}

	/** The content type of an extension (`application/octet-stream` unknown). */
	public static function contentTypeForExtension( string $extension ): string {
		return self::MIME_BY_EXTENSION[strtolower( trim( $extension ) )]
			?? 'application/octet-stream';
	}

	/** The media extension for a content type, or null when unsupported. */
	public static function extensionForContentType( string $contentType ): ?string {
		$base = strtolower( trim( explode( ';', $contentType )[0] ) );
		return self::EXTENSION_BY_MIME[$base] ?? null;
	}

	/** The extension a kind is written with: images `png`, text blocks `txt`. */
	public static function extensionForKind( string $kind ): string {
		return strtolower( trim( $kind ) ) === self::KIND_TEXT
			? self::DEFAULT_TEXT_EXTENSION
			: self::DEFAULT_IMAGE_EXTENSION;
	}

	/** The sanitized label base a media File title starts with (may be ''). */
	public static function titleBase( string $label ): string {
		return trim( LabelSanitizer::normalizeForTitle( $label ) );
	}

	/**
	 * The deterministic media File title of a Source label, media id and
	 * extension. An empty label yields `File:media <id>.<ext>`.
	 */
	public static function titleFor( string $label, string $id, string $extension ): string {
		$base = self::titleBase( $label );
		$extension = strtolower( trim( $extension ) );
		return self::TITLE_PREFIX
			. ( $base !== '' ? $base . ' ' : '' )
			. self::TITLE_WORD . ' ' . trim( $id ) . '.' . $extension;
	}

	/** Whether a prefixed page name (`File:…`) is a media companion title. */
	public static function isMediaTitle( string $prefixed ): bool {
		$prefixed = trim( $prefixed );
		if ( stripos( $prefixed, self::TITLE_PREFIX ) !== 0 ) {
			return false;
		}
		$name = substr( $prefixed, strlen( self::TITLE_PREFIX ) );
		if ( preg_match( self::TITLE_TAIL_REGEX, $name, $match ) !== 1 ) {
			return false;
		}
		return self::isValidId( $match['id'] )
			&& self::isValidExtension( $match['ext'] );
	}

	/** The media id of a prefixed media title, or null. */
	public static function mediaIdFromTitle( string $prefixed ): ?string {
		if ( !self::isMediaTitle( $prefixed ) ) {
			return null;
		}
		$name = substr( trim( $prefixed ), strlen( self::TITLE_PREFIX ) );
		preg_match( self::TITLE_TAIL_REGEX, $name, $match );
		return (string)$match['id'];
	}

	/** The extension of a prefixed media title, or null. */
	public static function mediaExtensionFromTitle( string $prefixed ): ?string {
		if ( !self::isMediaTitle( $prefixed ) ) {
			return null;
		}
		$name = substr( trim( $prefixed ), strlen( self::TITLE_PREFIX ) );
		preg_match( self::TITLE_TAIL_REGEX, $name, $match );
		return strtolower( (string)$match['ext'] );
	}

	/**
	 * The auto id of an uncaptioned graphic: `fig-p<page>-<ordinal>` or
	 * `tab-p<page>-<ordinal>` (tables take `tab`).
	 */
	public static function autoId( string $kind, int $page, int $ordinal ): string {
		$prefix = strtolower( trim( $kind ) ) === self::KIND_TABLE ? 'tab' : 'fig';
		return $prefix . '-p' . max( 1, $page ) . '-' . max( 1, $ordinal );
	}

	/**
	 * The media id derived from a caption (`Figure 3.2:` → `fig-3-2`,
	 * `Table 2.1:` → `tab-2-1`), or null when the caption carries no number.
	 */
	public static function idFromCaption( string $caption, string $kind ): ?string {
		if ( trim( $caption ) === '' ) {
			return null;
		}
		if ( preg_match( self::CAPTION_ID_REGEX, $caption, $match ) !== 1 ) {
			return null;
		}
		$number = strtolower( (string)$match['number'] );
		$number = preg_replace( '/[^0-9a-z]+/', '-', $number ) ?? '';
		$number = trim( $number, '-' );
		if ( $number === '' ) {
			return null;
		}
		$prefix = strtolower( trim( $kind ) ) === self::KIND_TABLE ? 'tab' : 'fig';
		$id = $prefix . '-' . $number;
		return self::isValidId( $id ) ? $id : null;
	}

	/**
	 * Make an id unique within one document: a duplicate gets `-2`, `-3`, …
	 * appended; the seen map is updated in place.
	 *
	 * @param array<string,bool> $seen
	 */
	public static function uniqueId( string $id, array &$seen ): string {
		$candidate = $id;
		$suffix = 2;
		while ( isset( $seen[$candidate] ) ) {
			$candidate = $id . '-' . $suffix;
			$suffix++;
		}
		$seen[$candidate] = true;
		return $candidate;
	}

	/**
	 * The media File page prose: the manifest record (id, kind, page, caption,
	 * content type) plus the provenance sentence the caller supplies verbatim.
	 */
	public static function pageText(
		string $itemId,
		string $id,
		string $kind,
		string $caption,
		int $page,
		string $contentType,
		string $provenance
	): string {
		$itemId = trim( $itemId );
		$lines = [];
		$lines[] = $itemId !== ''
			? 'LLM context media of the source item [[Item:' . $itemId . ']].'
			: 'LLM context media of a source item.';
		$lines[] = 'Media id: ' . trim( $id );
		$lines[] = 'Kind: ' . trim( $kind );
		$lines[] = 'Page: ' . max( 0, $page );
		$lines[] = 'Caption: ' . self::singleLine( $caption );
		$lines[] = 'Content type: ' . trim( $contentType );
		$provenance = self::singleLine( $provenance );
		if ( $provenance !== '' ) {
			$lines[] = $provenance;
		}
		return implode( "\n", $lines ) . "\n";
	}

	/**
	 * Parse a media File page's manifest record back.
	 *
	 * @return array{id:string,kind:string,page:int,caption:string,contentType:string}
	 */
	public static function parsePageText( string $text ): array {
		$fields = [
			'id' => '',
			'kind' => '',
			'page' => '',
			'caption' => '',
			'contentType' => '',
		];
		$prefixes = [
			'Media id: ' => 'id',
			'Kind: ' => 'kind',
			'Page: ' => 'page',
			'Caption: ' => 'caption',
			'Content type: ' => 'contentType',
		];
		foreach ( explode( "\n", $text ) as $line ) {
			foreach ( $prefixes as $prefix => $key ) {
				if ( str_starts_with( $line, $prefix ) ) {
					$fields[$key] = trim( substr( $line, strlen( $prefix ) ) );
					break;
				}
			}
		}
		return [
			'id' => $fields['id'],
			'kind' => $fields['kind'],
			'page' => max( 0, (int)$fields['page'] ),
			'caption' => $fields['caption'],
			'contentType' => $fields['contentType'],
		];
	}

	/**
	 * The manifest JSON of a media list. Each entry keeps the documented keys
	 * only (id, kind, caption, page, contentType).
	 *
	 * @param list<array<string,mixed>> $entries
	 */
	public static function manifestJson( array $entries ): string {
		$rows = [];
		foreach ( $entries as $entry ) {
			if ( !is_array( $entry ) ) {
				continue;
			}
			$rows[] = [
				'id' => (string)( $entry['id'] ?? '' ),
				'kind' => (string)( $entry['kind'] ?? '' ),
				'caption' => (string)( $entry['caption'] ?? '' ),
				'page' => (int)( $entry['page'] ?? 0 ),
				'contentType' => (string)( $entry['contentType'] ?? '' ),
			];
		}
		$json = json_encode(
			$rows,
			JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		);
		return is_string( $json ) ? $json . "\n" : "[]\n";
	}

	/** Collapse a value to one line so the manifest record stays parseable. */
	private static function singleLine( string $value ): string {
		return trim( preg_replace( '/\s+/', ' ', $value ) ?? $value );
	}
}
