<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Spec;

/**
 * Page markers inferred from JATS/TEI `<pb>` page-break elements.
 *
 * A JATS or TEI XML article marks its page breaks with `<pb/>` (optionally
 * `<pb n="12"/>`); pandoc does not turn those into a canonical
 * `<!-- wb-page:N -->` marker, so a converted companion had no page
 * boundaries. The pipeline is two small pure passes around pandoc:
 *
 *   1. `injectPlaceholders( $xml )` replaces every `<pb …>` element with the
 *      plain-text placeholder `WBPAGEBREAK<n>END` BEFORE pandoc runs — a
 *      literal ASCII token survives conversion (an XML element may not);
 *   2. `replacePlaceholders( $markdown )` turns each placeholder back into a
 *      canonical page marker line after pandoc.
 *
 * The page number is the element's `n` attribute when it carries a positive
 * integer (`n="12"`), else the next sequential number (1-based). EPUB
 * page-list / pagebreak-span markers are NOT handled here (deferred — see
 * docs/decisions/source-media.md).
 *
 * Pure PHP (no MediaWiki runtime) — unit-tested by
 * tests/Unit/Spec/SourcePageBreaksTest.php.
 *
 * @license GPL-2.0-or-later
 */
final class SourcePageBreaks {

	/** Prefix of the placeholder token injected before pandoc. */
	public const PLACEHOLDER_PREFIX = 'WBPAGEBREAK';

	/** Suffix of the placeholder token injected before pandoc. */
	public const PLACEHOLDER_SUFFIX = 'END';

	/** Matches a placeholder token in the converted Markdown. */
	public const PLACEHOLDER_REGEX = '/WBPAGEBREAK(\d+)END/';

	/** Matches a `<pb …>` / `<pb>…</pb>` page-break element. */
	private const PB_ELEMENT_REGEX = '/<pb\b[^>]*>(?:\s*<\/pb>)?/i';

	/** The literal placeholder token for one page number. */
	public static function placeholder( int $page ): string {
		return self::PLACEHOLDER_PREFIX . $page . self::PLACEHOLDER_SUFFIX;
	}

	/** Whether the XML carries at least one `<pb>` element. */
	public static function hasPageBreaks( string $xml ): bool {
		return preg_match( self::PB_ELEMENT_REGEX, $xml ) === 1;
	}

	/**
	 * Replace every `<pb …>` element with a literal placeholder token.
	 * The page number is the element's `n` attribute when it is a positive
	 * integer, else the next sequential number.
	 */
	public static function injectPlaceholders( string $xml ): string {
		$next = 1;
		$result = preg_replace_callback(
			self::PB_ELEMENT_REGEX,
			static function ( array $match ) use ( &$next ): string {
				$number = null;
				if ( preg_match( '/\bn\s*=\s*["\']?\s*([0-9]+)/i', (string)$match[0], $attr ) === 1 ) {
					$number = (int)$attr[1];
				}
				if ( $number === null || $number < 1 ) {
					$number = $next;
				}
				$next = $number + 1;
				return self::placeholder( $number );
			},
			$xml
		);
		return is_string( $result ) ? $result : $xml;
	}

	/**
	 * Turn every placeholder token in the converted Markdown back into a
	 * canonical `<!-- wb-page:N -->` marker line (its own paragraph). Text
	 * without a placeholder is returned unchanged.
	 */
	public static function replacePlaceholders( string $markdown ): string {
		if ( preg_match( self::PLACEHOLDER_REGEX, $markdown ) !== 1 ) {
			return $markdown;
		}
		$result = preg_replace_callback(
			self::PLACEHOLDER_REGEX,
			static function ( array $match ): string {
				return "\n\n<!-- wb-page:" . (int)$match[1] . " -->\n\n";
			},
			$markdown
		);
		if ( !is_string( $result ) ) {
			return $markdown;
		}
		$result = preg_replace( "/\n{3,}(<!-- wb-page:\d+ -->)\n{3,}/", "\n\n$1\n\n", $result )
			?? $result;
		$result = preg_replace( "/\n{3,}/", "\n\n", $result ) ?? $result;
		$result = trim( $result );
		return $result === '' ? '' : $result . "\n";
	}
}
