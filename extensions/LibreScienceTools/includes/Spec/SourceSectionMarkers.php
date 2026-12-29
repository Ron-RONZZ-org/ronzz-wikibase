<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Spec;

/**
 * Section markers in canonical source text.
 *
 * A section marker opens a section and comes in two equivalent forms:
 *
 *   <!-- wb-section:3-2 (6) The determinant of a 2 x 2 matrix -->
 *   % wb-section:sec-determinant (6) The determinant of a 2 x 2 matrix
 *
 * The HTML comment is the canonical form for Markdown companions; the TeX
 * line comment is the same marker in a native `.tex` companion
 * (`Spec\TexSectionMarkers`), where a `%` comment keeps the source
 * compilable. Both are parsed identically — a TeX companion therefore has
 * the same numbered outline and `/section/N[-M]` ranges as a Markdown one.
 * A TeX marker line may carry leading whitespace before its `%`; the marker
 * line itself is kept in slices.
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

	/**
	 * Matches a canonical section marker in either form anywhere in the text:
	 * an HTML comment (`<!-- wb-section:<anchor> (<n>) <title> -->`), or a
	 * TeX line comment (`% wb-section:<anchor> (<n>) <title>`) at the start
	 * of a line (leading whitespace allowed; the title runs to the end of
	 * the line).
	 */
	public const MARKER_REGEX = '/'
		. '<!-- wb-section:(?<htmlAnchor>\S+) \((?<htmlNumber>\d+)\) ?(?<htmlTitle>.*?) -->'
		. '|'
		. '^[ \t]*%[ \t]*wb-section:(?<texAnchor>\S+) \((?<texNumber>\d+)\) ?(?<texTitle>.*?)[ \t]*$'
		. '/m';

	/**
	 * The canonical marker line for one section (sanitised title), in its
	 * HTML-comment form. `Spec\TexSectionMarkers` writes the TeX `%`-comment
	 * form of the same marker for a native `.tex` companion.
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

	/** The longest a derived heading slug may be. */
	public const SLUG_MAX_LENGTH = 48;

	/**
	 * The anchor of a section derived from its heading text: lower-case,
	 * every run outside `[a-z0-9]` collapsed to `-`, trimmed and cut to
	 * `SLUG_MAX_LENGTH`; `sec-<n>` when nothing is left (a heading that is
	 * only punctuation or non-ASCII text).
	 */
	public static function slug( string $title, int $number ): string {
		$slug = strtolower( $title );
		$slug = preg_replace( '/[^a-z0-9]+/', '-', $slug ) ?? '';
		$slug = trim( $slug, '-' );
		if ( strlen( $slug ) > self::SLUG_MAX_LENGTH ) {
			$slug = rtrim( substr( $slug, 0, self::SLUG_MAX_LENGTH ), '-' );
		}
		if ( $slug === '' ) {
			return 'sec-' . max( 1, $number );
		}
		return $slug;
	}

	/**
	 * Derive section markers from a Markdown document's ATX headings.
	 *
	 * A text that already carries a section marker is returned unchanged (a
	 * converted document must never be re-marked twice). Otherwise every ATX
	 * heading (`#` … `######`) outside a fenced code block gets a marker line
	 * immediately before it: `n` counts the headings 1-based in document
	 * order, the anchor is `slug( heading, n )` and the title is the heading
	 * text (sanitised by `marker()`).
	 *
	 * Fenced code blocks (` ``` ` / `~~~`) are skipped, so a `# comment` in a
	 * shell snippet is never a section. Everything else is left verbatim —
	 * only the marker lines are added.
	 */
	public static function insertFromMarkdownHeadings( string $markdown ): string {
		if ( self::hasMarkers( $markdown ) ) {
			return $markdown;
		}
		$lines = explode( "\n", $markdown );
		$out = [];
		$number = 0;
		$fenceChar = '';
		$fenceLength = 0;
		foreach ( $lines as $line ) {
			if ( $fenceChar !== '' ) {
				$out[] = $line;
				if ( self::closesFence( $line, $fenceChar, $fenceLength ) ) {
					$fenceChar = '';
					$fenceLength = 0;
				}
				continue;
			}
			if ( preg_match( '/^ {0,3}(`{3,}|~{3,})/', $line, $fence ) === 1 ) {
				$fenceChar = $fence[1][0];
				$fenceLength = strlen( $fence[1] );
				$out[] = $line;
				continue;
			}
			if ( preg_match( '/^(#{1,6})\s+(.+?)\s*#*\s*$/', $line, $heading ) === 1 ) {
				$number++;
				$title = trim( (string)$heading[2] );
				$out[] = self::marker( self::slug( $title, $number ), $number, $title );
			}
			$out[] = $line;
		}
		return implode( "\n", $out );
	}

	/** Whether a line closes the code fence opened with $fenceChar × $fenceLength. */
	private static function closesFence( string $line, string $fenceChar, int $fenceLength ): bool {
		$pattern = '/^ {0,3}' . preg_quote( $fenceChar, '/' )
			. '{' . max( 3, $fenceLength ) . ',}\s*$/';
		return preg_match( $pattern, $line ) === 1;
	}

	/**
	 * Parse every section marker in document order — either form (HTML
	 * comment or TeX line comment), both yielding the same row shape.
	 *
	 * @return array<int,array{anchor:string,n:int,title:string,offset:int,start:int}>
	 */
	public static function parse( string $text ): array {
		$count = preg_match_all(
			self::MARKER_REGEX,
			$text,
			$matches,
			PREG_OFFSET_CAPTURE | PREG_SET_ORDER
		);
		if ( !is_int( $count ) || $count === 0 ) {
			return [];
		}
		$sections = [];
		foreach ( $matches as $match ) {
			$isTex = (string)( $match['texAnchor'][0] ?? '' ) !== '';
			$anchor = (string)( $isTex ? $match['texAnchor'][0] : $match['htmlAnchor'][0] );
			$number = (int)( $isTex ? $match['texNumber'][0] : $match['htmlNumber'][0] );
			$title = (string)( $isTex ? $match['texTitle'][0] : $match['htmlTitle'][0] );
			if ( $number < 1 ) {
				continue;
			}
			$offset = (int)$match[0][1];
			$sections[] = [
				'anchor' => $anchor,
				'n' => $number,
				'title' => trim( $title ),
				'offset' => $offset,
				'start' => $offset + strlen( (string)$match[0][0] ),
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
