<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Spec;

/**
 * Parses a plain `#REDIRECT [[Target]]` page to its target.
 *
 * The easy-sitelinking directives are handled by RedirectDirective; this is
 * the ordinary redirect a new page may carry. Used only to send a new page's
 * post-save navigation straight to the target (one hop), not to inspect
 * redirects in general.
 *
 * Pure (no MediaWiki runtime) so the grammar is unit-testable.
 *
 * @license GPL-2.0-or-later
 */
final class RedirectTarget {

	/**
	 * @param string $text the saved page text
	 * @return string|null the target title (a `#section` fragment is kept), or
	 *  null when the text does not open with a plain #REDIRECT
	 */
	public static function parse( string $text ): ?string {
		$matched = preg_match(
			'/^[ \t]*#REDIRECT[ \t]*:?[ \t]*\[\[([^\]|]+)(?:\|[^\]]*)?\]\]/i',
			$text,
			$m
		);
		if ( $matched !== 1 ) {
			return null;
		}
		$target = trim( str_replace( '_', ' ', $m[1] ) );
		return $target === '' ? null : $target;
	}

	/**
	 * Split a target into its page title and `#fragment`, if any.
	 *
	 * @return array{0:string,1:?string} [page title, fragment or null]
	 */
	public static function split( string $target ): array {
		$parts = explode( '#', $target, 2 );
		return [ $parts[0], $parts[1] ?? null ];
	}
}
