<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Spec;

/**
 * EPUB page-list parsing for the canonical page markers.
 *
 * An EPUB3 container can describe its physical page boundaries in a nav
 * document (`<nav epub:type="page-list">`, one link per page pointing at a
 * fragment in a content document); EPUB2 carries the same information in
 * the NCX `<pageList><pageTarget>`. Pandoc drops both. This class parses the
 * container/package documents, resolves each page link to a content
 * document + fragment, and injects literal placeholders
 * (`WBPAGEBREAK<N>END`, the `SourcePageBreaks` token) at the target anchors
 * before conversion; the existing placeholder replacement turns them into
 * canonical `<!-- wb-page:N -->` markers afterwards.
 *
 * Pure PHP (no MediaWiki runtime, no zip access) — the EPUB zip handling
 * lives in `SourceText\PandocConverter`; unit-tested by
 * tests/Unit/Spec/EpubPageListTest.php.
 *
 * @license GPL-2.0-or-later
 */
final class EpubPageList {

	/** Parse `META-INF/container.xml` and return the OPF full-path, or null. */
	public static function containerRootfile( string $containerXml ): ?string {
		if ( preg_match(
			'/<rootfile\b[^>]*\bfull-path\s*=\s*(["\'])(.*?)\1/is',
			$containerXml,
			$match
		) === 1 ) {
			$path = trim( html_entity_decode( $match[2], ENT_QUOTES | ENT_XML1, 'UTF-8' ) );
			return $path !== '' ? self::normalizePath( $path ) : null;
		}
		return null;
	}

	/**
	 * Parse the OPF manifest for the navigation document (EPUB3, an item
	 * whose `properties` contains `nav`) and the NCX document (EPUB2,
	 * `media-type="application/x-dtbncx+xml"`).
	 *
	 * @return array{nav:?string,ncx:?string} hrefs exactly as written in the OPF
	 */
	public static function parseOpf( string $opfXml ): array {
		$result = [ 'nav' => null, 'ncx' => null ];
		if ( preg_match_all( '/<item\b[^>]*\/?>/is', $opfXml, $matches ) < 1 ) {
			return $result;
		}
		foreach ( $matches[0] as $tag ) {
			$attributes = self::attributes( $tag );
			$href = trim( $attributes['href'] ?? '' );
			if ( $href === '' ) {
				continue;
			}
			$properties = preg_split( '/\s+/', trim( $attributes['properties'] ?? '' ) ) ?: [];
			if ( $result['nav'] === null && in_array( 'nav', $properties, true ) ) {
				$result['nav'] = $href;
			}
			if ( $result['ncx'] === null
				&& strtolower( trim( $attributes['media-type'] ?? '' ) ) === 'application/x-dtbncx+xml'
			) {
				$result['ncx'] = $href;
			}
		}
		return $result;
	}

	/**
	 * Parse an EPUB3 nav document's `page-list` nav into a document map:
	 * `[content document path => [fragment id ('' for document start) => page number]]`.
	 *
	 * The nav document's own path (`$navPath`) is the base for relative hrefs.
	 * Only positive integer page labels are kept; roman/non-numeric labels
	 * are skipped (the canonical `/page/N` marker is numeric).
	 *
	 * @return array<string,array<string,int>>
	 */
	public static function parseNav( string $navXhtml, string $navPath ): array {
		$pages = [];
		if ( preg_match_all( '/<nav\b[^>]*>.*?<\/nav>/is', $navXhtml, $navs ) < 1 ) {
			return $pages;
		}
		foreach ( $navs[0] as $nav ) {
			$openEnd = strpos( $nav, '>' );
			$openTag = $openEnd === false ? $nav : substr( $nav, 0, $openEnd + 1 );
			if ( preg_match(
				'/\b(?:epub:)?type\s*=\s*(["\'])[^"\']*\bpage-list\b[^"\']*\1/i',
				$openTag
			) !== 1 ) {
				continue;
			}
			if ( preg_match_all(
				'/<a\b[^>]*\bhref\s*=\s*(["\'])(.*?)\1[^>]*>(.*?)<\/a>/is',
				$nav,
				$links,
				PREG_SET_ORDER
			) < 1 ) {
				continue;
			}
			foreach ( $links as $link ) {
				$label = trim( strip_tags(
					html_entity_decode( (string)$link[3], ENT_QUOTES | ENT_XML1, 'UTF-8' )
				) );
				$label = trim( preg_replace( '/\s+/', ' ', $label ) ?? $label );
				if ( preg_match( '/^\d+$/', $label ) !== 1 ) {
					continue;
				}
				$page = (int)$label;
				if ( $page < 1 ) {
					continue;
				}
				[ $path, $fragment ] = self::resolveHref( $navPath, (string)$link[2] );
				if ( $path !== '' ) {
					$pages[$path][$fragment] = $page;
				}
			}
		}
		return $pages;
	}

	/**
	 * Parse an EPUB2 NCX `<pageList>` into the same document map as
	 * `parseNav()`. `$ncxPath` is the base for the `<content src>` hrefs.
	 *
	 * @return array<string,array<string,int>>
	 */
	public static function parseNcx( string $ncxXml, string $ncxPath ): array {
		$pages = [];
		if ( preg_match_all(
			'/<pageTarget\b([^>]*)>(.*?)<\/pageTarget>/is',
			$ncxXml,
			$targets,
			PREG_SET_ORDER
		) < 1 ) {
			return $pages;
		}
		foreach ( $targets as $target ) {
			$attributes = self::attributes( '<x ' . $target[1] . '>' );
			$label = '';
			if ( preg_match(
				'/<text\b[^>]*>(.*?)<\/text>/is',
				$target[2],
				$textMatch
			) === 1 ) {
				$label = trim( strip_tags(
					html_entity_decode( $textMatch[1], ENT_QUOTES | ENT_XML1, 'UTF-8' )
				) );
			}
			$value = trim( $attributes['value'] ?? '' );
			$candidate = preg_match( '/^\d+$/', $value ) === 1 ? $value : $label;
			if ( preg_match( '/^\d+$/', $candidate ) !== 1 ) {
				continue;
			}
			$page = (int)$candidate;
			if ( $page < 1 ) {
				continue;
			}
			if ( preg_match(
				'/<content\b[^>]*\bsrc\s*=\s*(["\'])(.*?)\1/is',
				$target[2],
				$contentMatch
			) !== 1 ) {
				continue;
			}
			[ $path, $fragment ] = self::resolveHref( $ncxPath, (string)$contentMatch[2] );
			if ( $path !== '' ) {
				$pages[$path][$fragment] = $page;
			}
		}
		return $pages;
	}

	/**
	 * Resolve an href relative to the document containing it, returning
	 * `[zip path, fragment]`. Percent-encoding is decoded; `.`/`..` segments
	 * are normalised; a missing path uses the containing document.
	 *
	 * @return array{0:string,1:string}
	 */
	public static function resolveHref( string $basePath, string $href ): array {
		$href = trim( $href );
		$fragment = '';
		$hash = strpos( $href, '#' );
		if ( $hash !== false ) {
			$fragment = rawurldecode( substr( $href, $hash + 1 ) );
			$href = substr( $href, 0, $hash );
		}
		$href = rawurldecode( preg_replace( '/[?#].*$/', '', $href ) ?? $href );
		if ( $href === '' ) {
			return [ self::normalizePath( $basePath ), $fragment ];
		}
		if ( str_starts_with( $href, '/' ) ) {
			return [ self::normalizePath( $href ), $fragment ];
		}
		$baseDir = self::dirname( $basePath );
		$joined = $baseDir !== '' ? $baseDir . '/' . $href : $href;
		return [ self::normalizePath( $joined ), $fragment ];
	}

	/**
	 * Inject the page placeholders into one XHTML content document at the
	 * named fragment ids. A `''` fragment places the placeholder right after
	 * the `<body>` opening tag (or at the start when there is no body).
	 *
	 * @param array<string,int> $pagesByFragment fragment id => page number
	 */
	public static function injectPlaceholders( string $xhtml, array $pagesByFragment ): string {
		if ( $pagesByFragment === [] ) {
			return $xhtml;
		}
		$result = $xhtml;
		if ( isset( $pagesByFragment[''] ) ) {
			$token = SourcePageBreaks::placeholder( $pagesByFragment[''] );
			if ( preg_match( '/<body\b[^>]*>/i', $result, $bodyMatch ) === 1 ) {
				$result = preg_replace(
					'/<body\b[^>]*>/i',
					$bodyMatch[0] . $token,
					$result,
					1
				) ?? $result;
			} else {
				$result = $token . $result;
			}
		}
		$byId = $pagesByFragment;
		unset( $byId[''] );
		if ( $byId === [] ) {
			return $result;
		}
		$replaced = preg_replace_callback(
			'/<([A-Za-z][A-Za-z0-9:._-]*)((?:[^>"\']|"[^"]*"|\'[^\']*\')*?)(\/?)>/',
			static function ( array $match ) use ( $byId ): string {
				if ( preg_match(
					'/\bid\s*=\s*(["\'])(.*?)\1/is',
					$match[2],
					$idMatch
				) !== 1 ) {
					return $match[0];
				}
				$id = html_entity_decode( $idMatch[2], ENT_QUOTES | ENT_XML1, 'UTF-8' );
				if ( !isset( $byId[$id] ) ) {
					return $match[0];
				}
				$token = SourcePageBreaks::placeholder( (int)$byId[$id] );
				$start = '<' . $match[1] . $match[2] . '>';
				if ( $match[3] === '/' ) {
					return $start . $token . '</' . $match[1] . '>';
				}
				return $start . $token;
			},
			$result
		);
		return is_string( $replaced ) ? $replaced : $result;
	}

	/** Normalise a zip path (POSIX separators, no `.`/`..`/empty segments). */
	public static function normalizePath( string $path ): string {
		$parts = [];
		foreach ( explode( '/', str_replace( '\\', '/', trim( $path ) ) ) as $segment ) {
			if ( $segment === '' || $segment === '.' ) {
				continue;
			}
			if ( $segment === '..' ) {
				array_pop( $parts );
				continue;
			}
			$parts[] = $segment;
		}
		return implode( '/', $parts );
	}

	/** The directory portion of a normalised zip path ('' at the root). */
	private static function dirname( string $path ): string {
		$path = self::normalizePath( $path );
		$position = strrpos( $path, '/' );
		return $position === false ? '' : substr( $path, 0, $position );
	}

	/**
	 * Parse the attributes of one start tag into lower-cased name => value.
	 *
	 * @return array<string,string>
	 */
	private static function attributes( string $tag ): array {
		$attributes = [];
		if ( preg_match_all(
			'/([A-Za-z_:][A-Za-z0-9:._-]*)\s*=\s*(["\'])(.*?)\2/s',
			$tag,
			$matches,
			PREG_SET_ORDER
		) < 1 ) {
			return $attributes;
		}
		foreach ( $matches as $match ) {
			$attributes[strtolower( $match[1] )] = html_entity_decode(
				$match[3],
				ENT_QUOTES | ENT_XML1,
				'UTF-8'
			);
		}
		return $attributes;
	}
}
