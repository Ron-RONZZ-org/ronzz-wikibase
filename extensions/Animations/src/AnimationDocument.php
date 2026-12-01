<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Animations;

/**
 * Reads the metadata an animation page declares about itself.
 *
 * An animation page is a complete HTML document. Its `<title>` and
 * `<meta name="description">` become the embed's iframe `title`, its visible
 * caption and the frame document's own metadata; its
 * `<meta name="animation-viewport" content="720x520">` sets the default size.
 * Declaring these once in the page means an embed is just
 * `{{#animation:Page}}`.
 *
 * Only the head is scanned (a bounded prefix), so a large animation body is
 * never read twice.
 *
 * No MediaWiki runtime dependencies — unit-tested by
 * tests/Unit/AnimationDocumentTest.php.
 *
 * @license GPL-2.0-or-later
 */
final class AnimationDocument {

	/** Bytes of the document scanned for metadata. */
	public const HEAD_LIMIT = 16384;

	public const TITLE_LIMIT = 200;

	public const DESCRIPTION_LIMIT = 300;

	/**
	 * `*.js` pages are the animation libraries (Animation:Lib/gsap-1.19.0.js);
	 * everything else is an HTML document.
	 */
	public static function mimeFor( string $pageDbKey ): string {
		return str_ends_with( strtolower( $pageDbKey ), '.js' )
			? 'text/javascript; charset=utf-8'
			: 'text/html; charset=utf-8';
	}

	/**
	 * Whether the page text is a complete HTML document (an animation) rather
	 * than a `.js` library or a plain docs page. Only the head is scanned.
	 */
	public static function looksLikeHtml( string $text ): bool {
		return stripos( substr( $text, 0, self::HEAD_LIMIT ), '<html' ) !== false;
	}

	/**
	 * A safe download filename for the page source: the db key with path
	 * separators and filesystem-illegal characters normalised, plus `.html`
	 * for an animation document (`*.js` libraries keep their extension).
	 */
	public static function downloadName( string $pageDbKey ): string {
		$name = preg_replace( '~[\\\\/:*?"<>|\x00-\x1F]+~', '_', $pageDbKey ) ?? '';
		$name = preg_replace( '~_+~', '_', $name ) ?? '';
		$name = trim( $name, '_' );
		if ( $name === '' ) {
			$name = 'animation';
		}
		return str_ends_with( strtolower( $pageDbKey ), '.js' ) ? $name : $name . '.html';
	}

	public static function extractTitle( string $html ): ?string {
		$head = substr( $html, 0, self::HEAD_LIMIT );
		if ( preg_match( '~<title\b[^>]*>(.*?)</title>~is', $head, $match ) !== 1 ) {
			return null;
		}
		return self::clean( strip_tags( $match[1] ), self::TITLE_LIMIT );
	}

	public static function extractDescription( string $html ): ?string {
		return self::metaContent( substr( $html, 0, self::HEAD_LIMIT ), 'description', self::DESCRIPTION_LIMIT );
	}

	/**
	 * `<meta name="animation-viewport" content="720x520">` (or "720×520").
	 *
	 * @return array{0:int,1:int}|null
	 */
	public static function extractViewport( string $html ): ?array {
		$value = self::metaContent( substr( $html, 0, self::HEAD_LIMIT ), 'animation-viewport', null );
		if ( $value === null ) {
			return null;
		}
		if ( preg_match( '~^(\d{1,5})\s*[x×]\s*(\d{1,5})$~u', $value, $match ) !== 1 ) {
			return null;
		}
		$width = (int)$match[1];
		$height = (int)$match[2];
		if ( !AnimationEmbed::isValidSize( $width ) || !AnimationEmbed::isValidSize( $height ) ) {
			return null;
		}
		return [ $width, $height ];
	}

	/**
	 * Content of the first `<meta name="…">` tag, accepting either attribute
	 * order and single or double quotes.
	 */
	private static function metaContent( string $html, string $name, ?int $limit ): ?string {
		if ( preg_match_all( '~<meta\b([^>]*)>~i', $html, $tags ) === 0 ) {
			return null;
		}
		foreach ( $tags[1] as $attributes ) {
			if ( preg_match( '~\bname\s*=\s*(["\'])(.*?)\1~i', $attributes, $nameMatch ) !== 1 ) {
				continue;
			}
			if ( strcasecmp( trim( $nameMatch[2] ), $name ) !== 0 ) {
				continue;
			}
			if ( preg_match( '~\bcontent\s*=\s*(["\'])(.*?)\1~i', $attributes, $contentMatch ) !== 1 ) {
				return null;
			}
			return self::clean( $contentMatch[2], $limit );
		}
		return null;
	}

	private static function clean( string $value, ?int $limit ): ?string {
		$value = html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$value = preg_replace( '~\s+~u', ' ', $value ) ?? '';
		$value = trim( $value );
		if ( $value === '' ) {
			return null;
		}
		return $limit === null ? $value : mb_substr( $value, 0, $limit );
	}
}
