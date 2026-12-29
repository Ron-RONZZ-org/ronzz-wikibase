<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Spec;

/**
 * Pure text edits on page-delimited canonical Markdown: insert the outline's
 * section markers at page-block starts and insert media tokens beside (or
 * at the top of) the owning page block.
 *
 * A page block is the canonical `<!-- wb-page:N -->` marker line plus the
 * text up to the next marker (or the end of the text) —
 * `Pdf\PageDelimitedMarkdown` owns that format; everything here keeps the
 * original text byte-identical outside the inserted lines.
 *
 * Media tokens:
 *   ![<caption or "Figure on p. N">](media/<id>)
 * inserted right after the caption's line when the caption was found in the
 * owning page block, else at the top of the block (after the page marker).
 * A text without a marker for the owning page gets the token appended.
 *
 * Pure PHP (no MediaWiki runtime) — unit-tested by
 * tests/Unit/Spec/SourcePageMediaTest.php.
 *
 * @license GPL-2.0-or-later
 */
final class SourcePageMedia {

	/** Matches a canonical page marker (mirrors `Pdf\PageDelimitedMarkdown`). */
	public const PAGE_MARKER_REGEX = '/<!-- wb-page:(\d+) -->/';

	/** The canonical page marker line of one physical page. */
	public static function pageMarker( int $page ): string {
		return '<!-- wb-page:' . $page . ' -->';
	}

	/**
	 * Insert the outline's section markers at the start of their page blocks,
	 * in outline order.
	 *
	 * Each entry is `['title' => string, 'page' => int|null]` (the pdf-media
	 * service's outline shape). Entries without a page (or with a blank
	 * title) are skipped; the sequential marker number counts the retained
	 * entries 1-based in outline order; the anchor is
	 * `SourceSectionMarkers::slug()` and the title is sanitised by
	 * `SourceSectionMarkers::marker()`. A text that already carries a section
	 * marker is returned unchanged (never re-marked). A page whose marker is
	 * absent from the text gets no marker inserted.
	 *
	 * @param array<int,array<string,mixed>> $outline
	 */
	public static function insertOutlineMarkers( string $text, array $outline ): string {
		if ( $outline === [] || SourceSectionMarkers::hasMarkers( $text ) ) {
			return $text;
		}
		$byPage = [];
		$number = 0;
		foreach ( $outline as $entry ) {
			if ( !is_array( $entry ) ) {
				continue;
			}
			$title = trim( (string)( $entry['title'] ?? '' ) );
			$page = isset( $entry['page'] ) && is_numeric( $entry['page'] )
				? (int)$entry['page']
				: 0;
			if ( $title === '' || $page < 1 ) {
				continue;
			}
			$number++;
			$byPage[$page][] = SourceSectionMarkers::marker(
				SourceSectionMarkers::slug( $title, $number ),
				$number,
				$title
			);
		}
		if ( $byPage === [] ) {
			return $text;
		}
		$matches = [];
		if ( preg_match_all( self::PAGE_MARKER_REGEX, $text, $matches, PREG_OFFSET_CAPTURE ) < 1 ) {
			return $text;
		}
		$out = '';
		$cursor = 0;
		$done = [];
		foreach ( $matches[0] as $index => $match ) {
			$page = (int)$matches[1][$index][0];
			if ( isset( $done[$page] ) || !isset( $byPage[$page] ) ) {
				continue;
			}
			$lineEnd = (int)$match[1] + strlen( (string)$match[0] );
			if ( substr( $text, $lineEnd, 1 ) === "\n" ) {
				$lineEnd++;
			}
			if ( $lineEnd < $cursor ) {
				continue;
			}
			$out .= substr( $text, $cursor, $lineEnd - $cursor );
			$out .= implode( "\n", $byPage[$page] ) . "\n";
			$cursor = $lineEnd;
			$done[$page] = true;
		}
		$out .= substr( $text, $cursor );
		return $out;
	}

	/** The Markdown image token for a media id and its alt text. */
	public static function imageToken( string $id, string $alt ): string {
		$alt = trim( preg_replace( '/\s+/', ' ', $alt ) ?? $alt );
		$alt = str_replace( [ '[', ']' ], '', $alt );
		return '![' . $alt . '](media/' . trim( $id ) . ')';
	}

	/**
	 * The alt text of a media token: the caption when there is one, else
	 * "Figure on p. N" / "Table on p. N".
	 */
	public static function altText( string $caption, string $kind, int $page ): string {
		$caption = trim( preg_replace( '/\s+/', ' ', $caption ) ?? $caption );
		if ( $caption !== '' ) {
			return $caption;
		}
		$label = strtolower( trim( $kind ) ) === SourceMedia::KIND_TABLE ? 'Table' : 'Figure';
		return $label . ' on p. ' . max( 1, $page );
	}

	/**
	 * Insert a media token in the owning page block: right after the line
	 * holding the caption when the caption is found verbatim in that block,
	 * else at the top of the block (right after the page marker line). A
	 * text without a marker for that page gets the token appended. A token
	 * already present in the text is a no-op.
	 */
	public static function insertMediaToken(
		string $text,
		int $page,
		string $token,
		?string $caption = null
	): string {
		$token = trim( $token );
		if ( $token === '' || str_contains( $text, $token ) ) {
			return $text;
		}
		$block = self::locatePageBlock( $text, $page );
		if ( $block === null ) {
			$base = rtrim( $text );
			return ( $base === '' ? '' : $base . "\n\n" ) . $token . "\n";
		}
		[ $blockStart, $blockLength ] = $block;
		$content = substr( $text, $blockStart, $blockLength );
		$insertAt = null;
		$caption = trim( (string)$caption );
		if ( $caption !== '' ) {
			$position = strpos( $content, $caption );
			if ( $position !== false ) {
				$lineEnd = strpos( $content, "\n", $position + strlen( $caption ) );
				$insertAt = $lineEnd === false ? strlen( $content ) : $lineEnd;
			}
		}
		if ( $insertAt === null ) {
			$markerEnd = strpos( $content, "\n" );
			$insertAt = $markerEnd === false ? strlen( $content ) : $markerEnd;
		}
		$updated = substr( $content, 0, $insertAt ) . "\n\n" . $token
			. substr( $content, $insertAt );
		return substr( $text, 0, $blockStart ) . $updated
			. substr( $text, $blockStart + $blockLength );
	}

	/**
	 * The page block of $page: `[start, length]` relative to $text, starting
	 * at the page marker and ending at the next marker (or the text end);
	 * null when the text carries no marker for that page.
	 *
	 * @return array{0:int,1:int}|null
	 */
	private static function locatePageBlock( string $text, int $page ): ?array {
		if ( $page < 1 ) {
			return null;
		}
		$matches = [];
		$count = preg_match_all( self::PAGE_MARKER_REGEX, $text, $matches, PREG_OFFSET_CAPTURE );
		if ( !is_int( $count ) || $count === 0 ) {
			return null;
		}
		for ( $i = 0; $i < $count; $i++ ) {
			if ( (int)$matches[1][$i][0] !== $page ) {
				continue;
			}
			$start = (int)$matches[0][$i][1];
			$end = $i + 1 < $count ? (int)$matches[0][$i + 1][1] : strlen( $text );
			return [ $start, $end - $start ];
		}
		return null;
	}
}
