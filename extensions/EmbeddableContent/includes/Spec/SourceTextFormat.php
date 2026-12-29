<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Spec;

/**
 * Classifies a source file (a `File:` title or a plain file name) by how its
 * text becomes the canonical LLM-context companion, as a preference tier:
 *
 *   tier 1 — native:     `.md`, `.markdown`, `.txt`, `.tex`
 *   tier 2 — convertible: `.html`, `.htm`, `.xhtml`, `.xml`, `.epub`
 *   tier 3 — pdf:        `.pdf`
 *
 * The tier is the preference order of `SourceText\SourceTextBuilder`: a
 * Source's own Markdown/TeX text wins over a format that needs a converter,
 * which in turn wins over a PDF extraction — native text is the author's own
 * bytes, never a lossy round trip.
 *
 * The classification is by file extension only (the pure part). Whether a
 * tier-2 `.xml` really is JATS is a content question the converter answers
 * (`Spec\PandocCommand::inputFormatFor`), not this class.
 *
 * Pure PHP (no MediaWiki runtime) — unit-tested by
 * tests/Unit/Spec/SourceTextFormatTest.php.
 *
 * @license GPL-2.0-or-later
 */
final class SourceTextFormat {

	/** Text a Source already holds natively (no conversion). */
	public const TIER_NATIVE = 1;

	/** Formats converted to Markdown by pandoc. */
	public const TIER_CONVERTIBLE = 2;

	/** Extracted from an attached PDF (Apache Tika). */
	public const TIER_PDF = 3;

	public const NATIVE_EXTENSIONS = [ 'md', 'markdown', 'txt', 'tex' ];

	public const CONVERTIBLE_EXTENSIONS = [ 'html', 'htm', 'xhtml', 'xml', 'epub' ];

	public const PDF_EXTENSIONS = [ 'pdf' ];

	/**
	 * The lower-case extension of a file title or file name (`''` when the
	 * name has no extension).
	 */
	public static function extension( string $fileName ): string {
		$name = trim( $fileName );
		if ( $name === '' ) {
			return '';
		}
		$dot = strrpos( $name, '.' );
		if ( $dot === false || $dot === strlen( $name ) - 1 ) {
			return '';
		}
		return strtolower( substr( $name, $dot + 1 ) );
	}

	/**
	 * The tier constant of a file title or name, or null when its format is
	 * not a companion text source.
	 */
	public static function tier( string $fileName ): ?int {
		$extension = self::extension( $fileName );
		if ( $extension === '' ) {
			return null;
		}
		if ( in_array( $extension, self::NATIVE_EXTENSIONS, true ) ) {
			return self::TIER_NATIVE;
		}
		if ( in_array( $extension, self::CONVERTIBLE_EXTENSIONS, true ) ) {
			return self::TIER_CONVERTIBLE;
		}
		if ( in_array( $extension, self::PDF_EXTENSIONS, true ) ) {
			return self::TIER_PDF;
		}
		return null;
	}

	/**
	 * The index of the file name that should be tried first: the first one in
	 * the given order whose tier is the best (lowest) among all candidates,
	 * or null when no candidate is a text source.
	 *
	 * Within one tier the caller's order wins (the Source item's statement
	 * order), so the rule is "best tier first, then document order".
	 *
	 * @param string[] $fileNames
	 */
	public static function choose( array $fileNames ): ?int {
		$bestIndex = null;
		$bestTier = null;
		foreach ( array_values( $fileNames ) as $index => $fileName ) {
			$tier = self::tier( (string)$fileName );
			if ( $tier === null ) {
				continue;
			}
			if ( $bestTier === null || $tier < $bestTier ) {
				$bestTier = $tier;
				$bestIndex = $index;
			}
		}
		return $bestIndex;
	}
}
