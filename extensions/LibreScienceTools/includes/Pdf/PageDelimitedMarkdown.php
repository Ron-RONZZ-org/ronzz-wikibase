<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Pdf;

/**
 * Canonical page-delimited Markdown for extracted PDF text.
 *
 * The companion `.extracted.txt` stores its Markdown with one page marker
 * line per page:
 *
 *   <!-- wb-page:1 -->
 *   page 1 text
 *
 *   <!-- wb-page:2 -->
 *   page 2 text
 *
 * Tika's Markdown output has no page boundaries, so extraction requests
 * Tika's HTML output (one `<div class="page">` per PDF page), injects a
 * unique text marker after each page div, converts that HTML to Markdown
 * through the same Tika pipeline and normalizes the markers into the
 * canonical form above. The marker count is the physical page count.
 *
 * Pure PHP (no MediaWiki runtime) — unit-tested by
 * tests/Unit/Pdf/PageDelimitedMarkdownTest.php.
 *
 * @license GPL-2.0-or-later
 */
final class PageDelimitedMarkdown {

	/** Opening of a canonical page marker line. */
	public const MARKER_PREFIX = '<!-- wb-page:';

	/** Closing of a canonical page marker line. */
	public const MARKER_SUFFIX = ' -->';

	/** Matches a canonical page marker anywhere in the text. */
	public const MARKER_REGEX = '/<!-- wb-page:(\d+) -->/';

	/** Matches a trailing `/page/N` or `/page/N-M` suffix. */
	private const PAGE_SUFFIX_REGEX = '#^(.+)/page/(\d+)(?:-(\d+))?$#';

	/** The temporary marker injected into Tika's HTML output. */
	private const RAW_MARKER_REGEX = '/WBPAGEMARK(\d+)END/';

	/**
	 * Inject a numbered marker after every Tika `<div class="page">` page
	 * wrapper. Returns the modified HTML and the number of pages found.
	 *
	 * @return array{html:string,pageCount:int}
	 */
	public static function wrapHtmlPages( string $html ): array {
		$count = 0;
		$wrapped = preg_replace_callback(
			'/<div\s+class="page"\s*>/i',
			static function ( array $match ) use ( &$count ): string {
				$count++;
				return $match[0] . '<p>WBPAGEMARK' . $count . 'END</p>';
			},
			$html
		);
		return [
			'html' => is_string( $wrapped ) ? $wrapped : $html,
			'pageCount' => $count,
		];
	}

	/**
	 * Convert Tika's HTML→Markdown output (carrying the temporary
	 * `WBPAGEMARK<n>END` markers) into the canonical marker form.
	 *
	 * Text before the first temporary marker (Tika's document title heading)
	 * is kept on page 1. When no temporary marker is present the whole text
	 * becomes page 1.
	 *
	 * @return array{markdown:string,pageCount:int}
	 */
	public static function normalizeMarkers( string $markdown ): array {
		if ( preg_match( self::RAW_MARKER_REGEX, $markdown ) !== 1 ) {
			$text = trim( $markdown );
			if ( $text === '' ) {
				return [ 'markdown' => '', 'pageCount' => 0 ];
			}
			return [
				'markdown' => self::MARKER_PREFIX . '1' . self::MARKER_SUFFIX . "\n" . $text,
				'pageCount' => 1,
			];
		}

		$parts = preg_split( self::RAW_MARKER_REGEX, $markdown, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( !is_array( $parts ) ) {
			return [ 'markdown' => trim( $markdown ), 'pageCount' => 1 ];
		}
		$leading = trim( (string)( $parts[0] ?? '' ) );
		$pages = [];
		for ( $i = 1; $i + 1 < count( $parts ); $i += 2 ) {
			$number = (int)$parts[$i];
			$content = (string)( $parts[$i + 1] ?? '' );
			if ( $number < 1 ) {
				continue;
			}
			if ( isset( $pages[$number] ) ) {
				$pages[$number] .= $content;
			} else {
				$pages[$number] = $content;
			}
		}
		if ( isset( $pages[1] ) ) {
			$firstPage = trim( $pages[1] );
			$pages[1] = $leading === '' ? $firstPage : $leading . "\n\n" . $firstPage;
		} elseif ( $leading !== '' ) {
			$pages[1] = $leading;
		}
		ksort( $pages );

		$out = '';
		$pageCount = 0;
		foreach ( $pages as $content ) {
			$pageCount++;
			$out .= ( $out === '' ? '' : "\n\n" )
				. self::MARKER_PREFIX . $pageCount . self::MARKER_SUFFIX
				. "\n" . trim( $content );
		}
		return [
			'markdown' => $out === '' ? '' : trim( $out ) . "\n",
			'pageCount' => $pageCount,
		];
	}

	/** Whether the text carries at least one canonical page marker. */
	public static function hasPageMarkers( string $text ): bool {
		return preg_match( self::MARKER_REGEX, $text ) === 1;
	}

	/**
	 * Renumber every canonical page marker by `$offset` (used when a chunked
	 * extraction batch starting at physical page N+1 returns markers 1..M).
	 */
	public static function offsetMarkers( string $text, int $offset ): string {
		if ( $offset === 0 ) {
			return $text;
		}
		$result = preg_replace_callback(
			self::MARKER_REGEX,
			static function ( array $match ) use ( $offset ): string {
				return self::MARKER_PREFIX . ( (int)$match[1] + $offset ) . self::MARKER_SUFFIX;
			},
			$text
		);
		return is_string( $result ) ? $result : $text;
	}

	/**
	 * Split canonical page-delimited text into pages keyed by physical page
	 * number (1-based). Text without markers is treated as page 1.
	 *
	 * @return array<int,string>
	 */
	public static function splitPages( string $text ): array {
		$matchCount = preg_match_all( self::MARKER_REGEX, $text, $matches, PREG_OFFSET_CAPTURE );
		if ( !is_int( $matchCount ) || $matchCount === 0 ) {
			$trimmed = trim( $text );
			return $trimmed === '' ? [] : [ 1 => $trimmed ];
		}
		$leading = trim( substr( $text, 0, (int)$matches[0][0][1] ) );
		$pages = [];
		for ( $i = 0; $i < $matchCount; $i++ ) {
			$number = (int)$matches[1][$i][0];
			$start = (int)$matches[0][$i][1] + strlen( (string)$matches[0][$i][0] );
			$end = $i + 1 < $matchCount
				? (int)$matches[0][$i + 1][1]
				: strlen( $text );
			$content = trim( substr( $text, $start, $end - $start ) );
			if ( $i === 0 && $leading !== '' ) {
				$content = trim( $leading . "\n" . $content );
			}
			$pages[$number] = isset( $pages[$number] )
				? trim( $pages[$number] . "\n" . $content )
				: $content;
		}
		ksort( $pages );
		return $pages;
	}

	/** The physical page count of canonical text (1 for unmarked text). */
	public static function pageCount( string $text ): int {
		return count( self::splitPages( $text ) );
	}

	/**
	 * Extract the requested physical page range from canonical text, keeping
	 * the canonical page markers in the output. The caller validates the
	 * range against pageCount() first.
	 */
	public static function slice( string $text, int $from, int $to ): string {
		$pages = self::splitPages( $text );
		$out = '';
		for ( $number = $from; $number <= $to; $number++ ) {
			if ( !isset( $pages[$number] ) ) {
				continue;
			}
			$out .= ( $out === '' ? '' : "\n\n" )
				. self::MARKER_PREFIX . $number . self::MARKER_SUFFIX
				. "\n" . $pages[$number];
		}
		return $out;
	}

	/**
	 * Parse a file parameter with an optional trailing `/page/N` or
	 * `/page/N-M` suffix.
	 *
	 * @return array{file:string,from:?int,to:?int}
	 */
	public static function parseFileParam( string $param ): array {
		$param = trim( $param );
		$from = null;
		$to = null;
		if ( preg_match( self::PAGE_SUFFIX_REGEX, $param, $matches ) === 1 ) {
			$param = $matches[1];
			$from = (int)$matches[2];
			$to = isset( $matches[3] ) && $matches[3] !== '' ? (int)$matches[3] : $from;
		}
		return [ 'file' => $param, 'from' => $from, 'to' => $to ];
	}
}
