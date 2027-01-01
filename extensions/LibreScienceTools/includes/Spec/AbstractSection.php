<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Spec;

/**
 * The `== Abstract ==` wikitext section helpers shared by the backfill
 * script (it reads the legacy page prose into the statement and rewrites the
 * section to the `{{#source-abstract:}}` parser-function call) and its unit
 * tests. Pure string handling.
 *
 * @license GPL-2.0-or-later
 */
final class AbstractSection {

	/** The heading line that starts the section. */
	private const HEADING = '/^==[ \t]*Abstract[ \t]*==[ \t]*$/i';

	/** The parser-function call that replaces the prose body. */
	public const CALL = '{{#source-abstract:}}';

	/**
	 * The section body (prose) of the first `== Abstract ==` section, or null
	 * when the page has no such section / the section is empty.
	 */
	public static function extract( string $wikitext ): ?string {
		$lines = explode( "\n", $wikitext );
		$range = self::bodyRange( $lines );
		if ( $range === null ) {
			return null;
		}
		[ $start, $end ] = $range;
		$body = trim( implode( "\n", array_slice( $lines, $start, $end - $start ) ) );
		return $body === '' ? null : $body;
	}

	/**
	 * Whether a section body is already the parser-function call (nothing
	 * else).
	 */
	public static function isParserCall( string $body ): bool {
		return trim( $body ) === self::CALL;
	}

	/**
	 * Rewrites the `== Abstract ==` section body to the parser-function call,
	 * leaving the heading and the rest of the page untouched. Returns null
	 * when the page has no abstract heading.
	 */
	public static function replaceBody( string $wikitext, string $replacement = self::CALL ): ?string {
		$lines = explode( "\n", $wikitext );
		$range = self::bodyRange( $lines );
		if ( $range === null ) {
			return null;
		}
		[ $start, $end ] = $range;
		$before = array_slice( $lines, 0, $start );
		$after = array_slice( $lines, $end );
		$replaced = array_merge( $before, [ '', $replacement, '' ], $after );
		return implode( "\n", $replaced );
	}

	/**
	 * The line range [start, end) of the first `== Abstract ==` body. The
	 * section ends at the next level-2 heading (or EOF); trailing blank
	 * lines belong to the body.
	 *
	 * @param string[] $lines
	 * @return array{0:int,1:int}|null
	 */
	private static function bodyRange( array $lines ): ?array {
		$count = count( $lines );
		for ( $i = 0; $i < $count; $i++ ) {
			if ( preg_match( self::HEADING, trim( $lines[$i] ) ) !== 1 ) {
				continue;
			}
			$start = $i + 1;
			$end = $count;
			for ( $j = $start; $j < $count; $j++ ) {
				if ( preg_match( '/^==[^=].*==\s*$/', trim( $lines[$j] ) ) === 1 ) {
					$end = $j;
					break;
				}
			}
			return [ $start, $end ];
		}
		return null;
	}
}
