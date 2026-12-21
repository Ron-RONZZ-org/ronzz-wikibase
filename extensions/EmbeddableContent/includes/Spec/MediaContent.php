<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Spec;

/**
 * Generic normalization of a media page's content (HTML document or SVG).
 *
 * An animation page is a complete HTML document (the Animations extension
 * serves it into a sandboxed iframe). Machine clients — the Veramiko
 * Animator produces an animated SVG — may send an SVG document instead; this
 * helper wraps such a document into the minimal HTML shell the renderer
 * expects (title, description and viewport declared in `<head>`), and leaves
 * a complete HTML document untouched.
 *
 * Pure, unit-tested.
 *
 * @license GPL-2.0-or-later
 */
final class MediaContent {

	/** The viewport used when an SVG wrapper carries none. */
	public const DEFAULT_VIEWPORT = '720x520';

	public static function looksLikeHtml( string $content ): bool {
		return stripos( substr( $content, 0, 16384 ), '<html' ) !== false;
	}

	/**
	 * @param string $content a complete HTML document or an SVG document
	 * @param string $title the document/wrapper title
	 * @param string $description the meta description ('' = none)
	 * @param string|null $viewport "WxH" for the wrapper meta, or null
	 * @return string|null the page content, or null when it is neither HTML
	 *  nor SVG
	 */
	public static function normalize(
		string $content,
		string $title,
		string $description = '',
		?string $viewport = null
	): ?string {
		if ( self::looksLikeHtml( $content ) ) {
			return $content;
		}
		if ( preg_match( '/<svg\b/i', $content ) !== 1 ) {
			return null;
		}
		$head = '<meta charset="utf-8">';
		if ( trim( $description ) !== '' ) {
			$head .= '<meta name="description" content="'
				. htmlspecialchars( trim( $description ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) . '">';
		}
		$head .= '<meta name="animation-viewport" content="'
			. htmlspecialchars( $viewport ?? self::DEFAULT_VIEWPORT, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) . '">';
		return "<!DOCTYPE html>\n<html>\n<head>\n" . $head . "\n<title>"
			. htmlspecialchars( trim( $title ), ENT_QUOTES | ENT_HTML5, 'UTF-8' )
			. "</title>\n</head>\n<body>\n" . $content . "\n</body>\n</html>\n";
	}

	/**
	 * `<meta name="description" content="…">` from a document's head.
	 */
	public static function description( string $content ): ?string {
		$head = substr( $content, 0, 16384 );
		if ( preg_match_all( '~<meta\b([^>]*)>~i', $head, $tags ) === 0 ) {
			return null;
		}
		foreach ( $tags[1] as $attributes ) {
			if ( preg_match( '~\bname\s*=\s*(["\'])(.*?)\1~i', $attributes, $name ) !== 1
				|| strcasecmp( trim( $name[2] ), 'description' ) !== 0
			) {
				continue;
			}
			if ( preg_match( '~\bcontent\s*=\s*(["\'])(.*?)\1~i', $attributes, $value ) !== 1 ) {
				return null;
			}
			$text = trim( html_entity_decode( $value[2], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			return $text === '' ? null : mb_substr( $text, 0, 2000 );
		}
		return null;
	}

}
