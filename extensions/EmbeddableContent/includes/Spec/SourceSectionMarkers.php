<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Spec;

/**
 * Section markers in canonical source text.
 *
 * A section marker is an HTML comment line that opens a section:
 *
 *   <!-- wb-section:3-2 (6) The determinant of a 2 x 2 matrix -->
 *
 * - anchor: source id or slug (traceability only)
 * - (n): sequential 1-based section number in document order
 * - title: single-line heading text (`--` already sanitised by the converter)
 *
 * Sections are a flat sequence: block n runs from marker n up to the next
 * marker in document order. Pure PHP (no MediaWiki runtime) — unit-tested by
 * tests/Unit/Spec/SourceSectionMarkersTest.php.
 *
 * @license GPL-2.0-or-later
 */
final class SourceSectionMarkers {

	/** Matches a canonical section marker anywhere in the text. */
	public const MARKER_REGEX = '/<!-- wb-section:(\S+) \((\d+)\) ?(.*?) -->/';

	/**
	 * The canonical marker line for one section (sanitised title).
	 */
	public static function marker( string $anchor, int $number, string $title ): string {
		return '<!-- wb-section:' . self::sanitizeAnchor( $anchor ) . ' (' . $number . ') '
			. self::sanitizeTitle( $title ) . ' -->';
	}

	/** Replace `--` runs so the title cannot close the HTML comment. */
	public static function sanitizeTitle( string $title ): string {
		$title = trim( preg_replace( '/\s+/', ' ', $title ) ?? $title );
		$title = str_replace( '--', '–', $title );
		return $title;
	}

	public static function sanitizeAnchor( string $anchor ): string {
		$anchor = preg_replace( '/[^A-Za-z0-9_.-]+/', '-', $anchor ) ?? '';
		return trim( $anchor, '-' );
	}

	/**
	 * Parse every section marker in document order.
	 *
	 * @return array<int,array{anchor:string,n:int,title:string,offset:int,start:int}>
	 */
	public static function parse( string $text ): array {
		$count = preg_match_all( self::MARKER_REGEX, $text, $matches, PREG_OFFSET_CAPTURE );
		if ( !is_int( $count ) || $count === 0 ) {
			return [];
		}
		$sections = [];
		for ( $i = 0; $i < $count; $i++ ) {
			$number = (int)$matches[2][$i][0];
			if ( $number < 1 ) {
				continue;
			}
			$offset = (int)$matches[0][$i][1];
			$sections[] = [
				'anchor' => (string)$matches[1][$i][0],
				'n' => $number,
				'title' => trim( (string)$matches[3][$i][0] ),
				'offset' => $offset,
				'start' => $offset + strlen( (string)$matches[0][$i][0] ),
			];
		}
		return $sections;
	}

	/** Whether the text carries at least one canonical section marker. */
	public static function hasMarkers( string $text ): bool {
		return preg_match( self::MARKER_REGEX, $text ) === 1;
	}

	/**
	 * The highest section number in $sections (0 when there are none).
	 *
	 * @param array<int,array{n:int}> $sections
	 */
	public static function max( array $sections ): int {
		$max = 0;
		foreach ( $sections as $section ) {
			$max = max( $max, (int)$section['n'] );
		}
		return $max;
	}

	/**
	 * The outline rows in section-number order: [['n' => int, 'title' => string], …].
	 *
	 * @param array<int,array{n:int,title:string}> $sections
	 * @return array<int,array{n:int,title:string}>
	 */
	public static function outline( array $sections ): array {
		$rows = [];
		foreach ( $sections as $section ) {
			$rows[] = [ 'n' => (int)$section['n'], 'title' => (string)$section['title'] ];
		}
		usort( $rows, static fn ( array $a, array $b ): int => $a['n'] <=> $b['n'] );
		return $rows;
	}

	/**
	 * The text of sections $from…$to (inclusive, in document order), keeping
	 * the section markers. Text before the first marker is not returned.
	 * The caller validates the range against max(parse()).
	 */
	public static function slice( string $text, int $from, int $to ): string {
		$sections = self::parse( $text );
		$count = count( $sections );
		$out = '';
		for ( $i = 0; $i < $count; $i++ ) {
			$section = $sections[$i];
			if ( $section['n'] < $from || $section['n'] > $to ) {
				continue;
			}
			$end = $i + 1 < $count ? $sections[$i + 1]['offset'] : strlen( $text );
			$chunk = trim( substr( $text, $section['offset'], $end - $section['offset'] ) );
			// A page marker that sits between this section and the next one
			// belongs to the next section's page, not to this block.
			$chunk = trim( (string)preg_replace( '/(?:\n+<!-- wb-page:\d+ -->)+\s*$/', '', $chunk ) );
			if ( $chunk === '' ) {
				continue;
			}
			$out .= ( $out === '' ? '' : "\n\n" ) . $chunk;
		}
		return $out;
	}
}
