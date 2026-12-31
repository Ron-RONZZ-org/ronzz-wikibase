<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\RawHtmlSandboxRenderer;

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
final class DocumentMetadata {

	/** Bytes of the document scanned for metadata. */
	public const HEAD_LIMIT = 16384;

	public const TITLE_LIMIT = 200;

	public const DESCRIPTION_LIMIT = 300;

	/** Id of the injected centering stylesheet (also the idempotence marker). */
	public const CENTERING_STYLE_ID = 'wb-animation-center';

	/** Id of the injected CSP `<meta>` (also the idempotence marker). */
	public const CSP_META_ID = 'wb-animation-csp';

	/** Id of the injected "Animation info" link (also the idempotence marker). */
	public const PAGE_LINK_ID = 'wb-animation-page-link';

	/** Id of the injected in-frame authorship line (also the idempotence marker). */
	public const FRAME_CREDIT_ID = 'wb-animation-credit';

	/** Id of the injected in-frame authorship stylesheet. */
	public const FRAME_CREDIT_STYLE_ID = 'wb-animation-credit-style';

	/** Id of the injected empty favicon link (also the idempotence marker). */
	public const FAVICON_LINK_ID = 'wb-animation-favicon';

	/**
	 * The in-frame authorship line is an overlay: the animation documents
	 * frequently set `html,body{height:100%;overflow:hidden}`, so an in-flow
	 * footer would be clipped. The bar never blocks the animation; only the
	 * link itself takes pointer events.
	 */
	public const FRAME_CREDIT_CSS = '#wb-animation-credit{position:fixed;left:0;right:0;bottom:0;z-index:2147483647;padding:4px 10px;font:12px/1.4 system-ui,-apple-system,\'Segoe UI\',Roboto,sans-serif;text-align:center;background:rgba(0,0,0,.72);color:#fff;pointer-events:none}#wb-animation-credit a{color:#9cc7ff;text-decoration:none;pointer-events:auto}#wb-animation-credit a:hover{text-decoration:underline}';

	/**
	 * Centre the document in the viewport: the browser full-size tab and the
	 * downloaded source otherwise render it at the top-left of a large window.
	 * `safe` keeps a document larger than the viewport anchored at the start
	 * edge instead of clipping it; `flex: none` stops a fixed-width body from
	 * being shrunk by the flex container.
	 */
	public const CENTERING_CSS = 'html{min-height:100%;display:flex;align-items:safe center;justify-content:safe center}body{margin:auto;flex:none}';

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

	/**
	 * Suppress the browser's automatic `/favicon.ico` request: the frame
	 * document carries an empty `data:` icon link. Inserted before `</head>`;
	 * a document without a head gets it after the opening `<body>`, or at the
	 * start as a last resort. Idempotent: a second call is a no-op.
	 */
	public static function withEmptyIcon( string $html ): string {
		if ( str_contains( $html, self::FAVICON_LINK_ID ) ) {
			return $html;
		}
		$link = '<link id="' . self::FAVICON_LINK_ID . '" rel="icon" href="data:,">';
		$headEnd = stripos( $html, '</head>' );
		if ( $headEnd !== false ) {
			return substr_replace( $html, $link, $headEnd, 0 );
		}
		if ( preg_match( '~<body\b[^>]*>~i', $html, $match, PREG_OFFSET_CAPTURE ) === 1 ) {
			$offset = $match[0][1] + strlen( $match[0][0] );
			return substr_replace( $html, $link, $offset, 0 );
		}
		return $link . $html;
	}

	/**
	 * Centre the document on screen (the full-size tab and the downloaded
	 * source). The style is inserted before `</head>`; a document without a
	 * head gets it after the opening `<body>`, or at the start as a last
	 * resort. Idempotent: a second call is a no-op.
	 */
	public static function withCenteringStyle( string $html ): string {
		if ( str_contains( $html, self::CENTERING_STYLE_ID ) ) {
			return $html;
		}
		$style = '<style id="' . self::CENTERING_STYLE_ID . '">' . self::CENTERING_CSS . '</style>';
		$headEnd = stripos( $html, '</head>' );
		if ( $headEnd !== false ) {
			return substr_replace( $html, $style, $headEnd, 0 );
		}
		if ( preg_match( '~<body\b[^>]*>~i', $html, $match, PREG_OFFSET_CAPTURE ) === 1 ) {
			$offset = $match[0][1] + strlen( $match[0][0] );
			return substr_replace( $html, $style, $offset, 0 );
		}
		return $style . $html;
	}

	/**
	 * Inject the frame CSP as a `<meta http-equiv="Content-Security-Policy">`.
	 *
	 * The edit-page PREVIEW renders the unsaved document through an iframe
	 * `srcdoc` (no response headers), so the policy the real frame gets from
	 * Special:AnimationFrame must ride inside the document. Inserted before
	 * `</head>`; a document without a head gets a head, or (last resort) a
	 * wrapper. Idempotent: a second call is a no-op.
	 */
	public static function withCspMeta( string $html, string $csp ): string {
		if ( str_contains( $html, self::CSP_META_ID ) ) {
			return $html;
		}
		$meta = '<meta id="' . self::CSP_META_ID . '" http-equiv="Content-Security-Policy" content="'
			. htmlspecialchars( $csp, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) . '">';
		$headEnd = stripos( $html, '</head>' );
		if ( $headEnd !== false ) {
			return substr_replace( $html, $meta, $headEnd, 0 );
		}
		if ( preg_match( '~<head\b[^>]*>~i', $html, $match, PREG_OFFSET_CAPTURE ) === 1 ) {
			$offset = $match[0][1] + strlen( $match[0][0] );
			return substr_replace( $html, $meta, $offset, 0 );
		}
		if ( preg_match( '~<html\b[^>]*>~i', $html, $match, PREG_OFFSET_CAPTURE ) === 1 ) {
			$offset = $match[0][1] + strlen( $match[0][0] );
			return substr_replace( $html, '<head>' . $meta . '</head>', $offset, 0 );
		}
		return '<!DOCTYPE html><html><head>' . $meta . '</head><body>' . $html . '</body></html>';
	}

	/**
	 * Append the "Animation info" link below the document (the full-size
	 * view has no wiki chrome). The link is static and centred in the flow,
	 * so it sits under the animation; a document without a `</body>` gets it
	 * appended at the end. Idempotent: a second call is a no-op.
	 *
	 * @param string $url the Animation: page URL
	 * @param string $label the already-localized link text
	 */
	public static function withPageLink( string $html, string $url, string $label ): string {
		if ( str_contains( $html, self::PAGE_LINK_ID ) ) {
			return $html;
		}
		$safeUrl = htmlspecialchars( $url, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$safeLabel = htmlspecialchars( $label, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$link = '<p id="' . self::PAGE_LINK_ID . '" class="wb-animation-page-link" style="'
			. 'text-align:center;margin:1em 0 0;font-family:inherit;font-size:0.9em;'
			. '">'
			. '<a href="' . $safeUrl . '" target="_top" style="'
			. 'display:inline-block;padding:0.35em 0.9em;'
			. 'border:1px solid #a2a9b1;border-radius:2px;'
			. 'background:#f8f9fa;color:#202122;text-decoration:none;'
			. '">' . $safeLabel . '</a></p>';
		$bodyEnd = stripos( $html, '</body>' );
		if ( $bodyEnd !== false ) {
			return substr_replace( $html, $link, $bodyEnd, 0 );
		}
		return $html . $link;
	}

	/**
	 * Inject the in-frame authorship line (author(s) (year) — licence) as a
	 * fixed overlay at the bottom of the document. `$creditHtml` is already
	 * escaped by LibreScienceTools; the stylesheet is inserted before
	 * `</head>` and the line before `</body>` (a document without those gets
	 * them appended). Idempotent: a second call is a no-op.
	 */
	public static function withFrameCredit( string $html, string $creditHtml ): string {
		if ( $creditHtml === '' || str_contains( $html, 'id="' . self::FRAME_CREDIT_ID . '"' ) ) {
			return $html;
		}
		$style = '<style id="' . self::FRAME_CREDIT_STYLE_ID . '">'
			. self::FRAME_CREDIT_CSS . '</style>';
		$line = '<div id="' . self::FRAME_CREDIT_ID . '">' . $creditHtml . '</div>';
		$headEnd = stripos( $html, '</head>' );
		if ( $headEnd !== false ) {
			$html = substr_replace( $html, $style, $headEnd, 0 );
		} elseif ( preg_match( '~<body\b[^>]*>~i', $html, $match, PREG_OFFSET_CAPTURE ) === 1 ) {
			$offset = $match[0][1] + strlen( $match[0][0] );
			$html = substr_replace( $html, $style, $offset, 0 );
		} else {
			$html = $style . $html;
		}
		$bodyEnd = stripos( $html, '</body>' );
		return $bodyEnd !== false
			? substr_replace( $html, $line, $bodyEnd, 0 )
			: $html . $line;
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
		if ( !DocumentEmbed::isValidSize( $width ) || !DocumentEmbed::isValidSize( $height ) ) {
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
