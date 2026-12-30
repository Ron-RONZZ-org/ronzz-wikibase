<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Spec;

/**
 * Find and rewrite media references in the Markdown produced by pandoc from
 * a converted HTML/EPUB document.
 *
 * Pandoc's GFM output keeps `<figure>` blocks as raw HTML (an `<img>` plus a
 * `<figcaption>`) and writes inline images as Markdown `![alt](src)`; both
 * point at the files pandoc extracted with `--extract-media`. This class is
 * the pure text half: it scans those references with their byte spans and
 * captions, and rewrites chosen spans to canonical
 * `![<caption>](media/<id>)` tokens. The MediaWiki-bound half
 * (`SourceText\ConvertedMediaEnricher`) resolves the files, writes the media
 * companions and supplies the tokens.
 *
 * Pure PHP (no MediaWiki runtime) — unit-tested by
 * tests/Unit/Spec/ConvertedMediaMarkdownTest.php.
 *
 * @license GPL-2.0-or-later
 */
final class ConvertedMediaMarkdown {

	private const FIGURE_REGEX = '/<figure\b[^>]*>.*?<\/figure>/is';

	private const MARKDOWN_IMAGE_REGEX = '/!\[([^\]]*)\]\(\s*([^)\s]+)(?:\s+(?:"[^"]*"|\'[^\']*\'))?\s*\)/u';

	private const IMG_TAG_REGEX = '/<img\b[^>]*>/i';

	/**
	 * Every media reference in display order. Each entry:
	 * `{start, end, src, caption, alt, kind, wholeBlock}` — byte offsets in
	 * `$markdown`, the source path as written, the caption (figcaption or
	 * alt text), the alt text, `figure`|`table`, and whether the reference is
	 * a whole `<figure>…</figure>` block. Overlapping inner references are
	 * dropped in favour of the enclosing block.
	 *
	 * @return list<array{start:int,end:int,src:string,caption:string,alt:string,kind:string,wholeBlock:bool}>
	 */
	public static function scan( string $markdown ): array {
		$candidates = [];
		if ( preg_match_all( self::FIGURE_REGEX, $markdown, $matches, PREG_OFFSET_CAPTURE ) > 0 ) {
			foreach ( $matches[0] as $match ) {
				$block = (string)$match[0];
				$img = self::parseImgTag( $block );
				if ( $img === null ) {
					continue;
				}
				$caption = '';
				if ( preg_match(
					'/<figcaption\b[^>]*>(.*?)<\/figcaption>/is',
					$block,
					$captionMatch
				) === 1 ) {
					$caption = self::plainText( $captionMatch[1] );
				}
				$alt = $img['alt'];
				$candidates[] = [
					'start' => (int)$match[1],
					'end' => (int)$match[1] + strlen( $block ),
					'src' => $img['src'],
					'caption' => $caption,
					'alt' => $alt,
					'kind' => self::kindFor( $caption, $alt ),
					'wholeBlock' => true,
					'_priority' => 0,
				];
			}
		}
		if ( preg_match_all(
			self::MARKDOWN_IMAGE_REGEX,
			$markdown,
			$matches,
			PREG_OFFSET_CAPTURE
		) > 0 ) {
			foreach ( $matches[0] as $index => $match ) {
				$src = trim( (string)$matches[2][$index][0] );
				if ( $src === '' ) {
					continue;
				}
				$alt = self::plainText( (string)$matches[1][$index][0] );
				$candidates[] = [
					'start' => (int)$match[1],
					'end' => (int)$match[1] + strlen( (string)$match[0] ),
					'src' => $src,
					'caption' => $alt,
					'alt' => $alt,
					'kind' => self::kindFor( $alt, $alt ),
					'wholeBlock' => false,
					'_priority' => 1,
				];
			}
		}
		if ( preg_match_all( self::IMG_TAG_REGEX, $markdown, $matches, PREG_OFFSET_CAPTURE ) > 0 ) {
			foreach ( $matches[0] as $match ) {
				$img = self::parseImgTag( (string)$match[0] );
				if ( $img === null ) {
					continue;
				}
				$alt = $img['alt'];
				$candidates[] = [
					'start' => (int)$match[1],
					'end' => (int)$match[1] + strlen( (string)$match[0] ),
					'src' => $img['src'],
					'caption' => $alt,
					'alt' => $alt,
					'kind' => self::kindFor( $alt, $alt ),
					'wholeBlock' => false,
					'_priority' => 2,
				];
			}
		}
		usort(
			$candidates,
			static fn ( array $a, array $b ): int =>
				[ $a['start'], $a['_priority'] ] <=> [ $b['start'], $b['_priority'] ]
		);
		$selected = [];
		$lastEnd = -1;
		foreach ( $candidates as $candidate ) {
			if ( $candidate['start'] < $lastEnd ) {
				continue;
			}
			unset( $candidate['_priority'] );
			$selected[] = $candidate;
			$lastEnd = $candidate['end'];
		}
		return $selected;
	}

	/**
	 * Replace the selected reference spans with the supplied tokens (a map
	 * of scan index => token; a missing or null token keeps the original
	 * text). Consecutive blank lines are collapsed and the result trimmed.
	 *
	 * @param list<array{start:int,end:int,src:string,caption:string,alt:string,kind:string,wholeBlock:bool}> $matches
	 * @param array<int,?string> $tokens
	 */
	public static function rewrite( string $markdown, array $matches, array $tokens ): string {
		if ( $matches === [] ) {
			return $markdown;
		}
		$out = '';
		$cursor = 0;
		foreach ( $matches as $index => $match ) {
			$start = (int)$match['start'];
			$end = (int)$match['end'];
			if ( $start < $cursor ) {
				continue;
			}
			$out .= substr( $markdown, $cursor, $start - $cursor );
			$token = $tokens[$index] ?? null;
			if ( is_string( $token ) && trim( $token ) !== '' ) {
				$out .= trim( $token );
			} else {
				$out .= substr( $markdown, $start, $end - $start );
			}
			$cursor = $end;
		}
		$out .= substr( $markdown, $cursor );
		$out = preg_replace( "/\n{3,}/", "\n\n", $out ) ?? $out;
		return $out;
	}

	/** Strip tags/entities and collapse whitespace to one line. */
	public static function plainText( string $html ): string {
		$text = html_entity_decode( strip_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return trim( preg_replace( '/\s+/', ' ', $text ) ?? $text );
	}

	/** The media kind inferred from a caption/alt text. */
	public static function kindFor( string $caption, string $alt = '' ): string {
		$text = trim( $caption ) !== '' ? $caption : $alt;
		return preg_match( '/^\s*table\b/i', $text ) === 1
			? SourceMedia::KIND_TABLE
			: SourceMedia::KIND_FIGURE;
	}

	/**
	 * Parse one `<img>` tag (or the first `<img>` in a block) for its src and
	 * alt attributes.
	 *
	 * @return array{src:string,alt:string}|null
	 */
	private static function parseImgTag( string $html ): ?array {
		if ( preg_match( self::IMG_TAG_REGEX, $html, $tagMatch ) !== 1 ) {
			return null;
		}
		$tag = $tagMatch[0];
		$src = self::attribute( $tag, 'src' );
		if ( $src === '' ) {
			return null;
		}
		return [
			'src' => $src,
			'alt' => self::attribute( $tag, 'alt' ),
		];
	}

	/** One attribute value of a start tag, entity-decoded ('' when absent). */
	private static function attribute( string $tag, string $name ): string {
		if ( preg_match(
			'/\b' . preg_quote( $name, '/' ) . '\s*=\s*(["\'])(.*?)\1/is',
			$tag,
			$match
		) !== 1 ) {
			return '';
		}
		return trim( html_entity_decode( $match[2], ENT_QUOTES | ENT_XML1, 'UTF-8' ) );
	}
}
