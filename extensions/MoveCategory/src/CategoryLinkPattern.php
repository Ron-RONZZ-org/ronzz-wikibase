<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\MoveCategory;

use RuntimeException;

/**
 * Builds the PCRE pattern that finds `[[Category:Old…]]` links while
 * leaving sort keys, surrounding whitespace and unrelated text untouched.
 *
 * The pattern is shared by the wikitext preview query (ReplaceText's
 * Search::doSearchQuery regex mode) and the background job's replacement.
 *
 * @license GPL-2.0-or-later
 */
final class CategoryLinkPattern {

	/**
	 * @param string $fromTitleText Category name without the namespace prefix
	 * @param string[] $namespaceNames Localized/canonical Category namespace names
	 * @return string PCRE pattern without delimiters; captures:
	 *   1 = link prefix, 2 = trailing whitespace plus `|…` or `]]`
	 */
	public static function build( string $fromTitleText, array $namespaceNames ): string {
		$names = array_values( array_filter( array_unique( $namespaceNames ), static fn ( $n ) => $n !== '' ) );
		if ( $names === [] ) {
			$names = [ 'Category' ];
		}
		$namespacePatterns = [];
		foreach ( $names as $name ) {
			$namespacePatterns[] = '(?i:' . self::nameLikePattern( $name ) . ')';
		}
		return '(\[\[\s*(?:' . implode( '|', $namespacePatterns ) . ')\s*:\s*)'
			. self::titlePattern( $fromTitleText )
			. '(\s*(?:\||\]\]))';
	}

	/**
	 * Replace all matches. The new title is inserted literally between the
	 * captured prefix and trailing sort key / closing brackets.
	 *
	 * @return array{text:string,count:int}
	 */
	public static function replace( string $text, string $pattern, string $toTitleText ): array {
		$replacement = '$1' . self::escapeReplacement( $toTitleText ) . '$2';
		$count = 0;
		$new = preg_replace( '/' . $pattern . '/Uu', $replacement, $text, -1, $count );
		if ( $new === null ) {
			throw new RuntimeException(
				'MoveCategory category-link replacement failed: ' . preg_last_error_msg()
			);
		}
		return [ 'text' => $new, 'count' => $count ];
	}

	/**
	 * A short plain-text excerpt around the first match for the preview.
	 */
	public static function snippet( string $text, string $pattern, int $radius = 70 ): string {
		$match = [];
		$found = preg_match( '/' . $pattern . '/Uu', $text, $match, PREG_OFFSET_CAPTURE );
		if ( $found !== 1 ) {
			$start = 0;
			$length = $radius * 3;
		} else {
			$offset = (int)$match[0][1];
			$matchLength = strlen( (string)$match[0][0] );
			$start = max( 0, $offset - $radius );
			$length = min( strlen( $text ) - $start, $matchLength + $radius * 2 );
		}
		$chunk = mb_strcut( $text, $start, $length, 'UTF-8' );
		$chunk = trim( (string)preg_replace( '/\s+/u', ' ', $chunk ) );
		if ( $start > 0 ) {
			$chunk = '...' . $chunk;
		}
		if ( $start + $length < strlen( $text ) ) {
			$chunk .= '...';
		}
		return $chunk;
	}

	private static function titlePattern( string $titleText ): string {
		$parts = preg_split( '/[ _]+/u', trim( $titleText ) ) ?: [];
		$parts = array_values( array_filter( $parts, static fn ( $part ) => $part !== '' ) );
		if ( $parts === [] ) {
			return '';
		}
		$first = array_shift( $parts );
		$pattern = self::firstCharPattern( mb_substr( $first, 0, 1 ) )
			. preg_quote( mb_substr( $first, 1 ), '/' );
		foreach ( $parts as $part ) {
			$pattern .= '[ _]+' . preg_quote( $part, '/' );
		}
		return $pattern;
	}

	private static function firstCharPattern( string $char ): string {
		$lower = mb_strtolower( $char );
		$upper = mb_strtoupper( $char );
		if ( $lower === $upper ) {
			return preg_quote( $char, '/' );
		}
		return '(?:' . preg_quote( $upper, '/' ) . '|' . preg_quote( $lower, '/' ) . ')';
	}

	private static function nameLikePattern( string $name ): string {
		$parts = preg_split( '/[ _]+/u', trim( $name ) ) ?: [];
		$parts = array_values( array_filter( $parts, static fn ( $part ) => $part !== '' ) );
		if ( $parts === [] ) {
			return '';
		}
		return implode( '[ _]+', array_map( static fn ( $part ) => preg_quote( $part, '/' ), $parts ) );
	}

	private static function escapeReplacement( string $text ): string {
		return str_replace( [ '\\', '$' ], [ '\\\\', '\\$' ], $text );
	}
}
