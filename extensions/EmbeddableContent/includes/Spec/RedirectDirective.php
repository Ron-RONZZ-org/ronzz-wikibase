<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Spec;

/**
 * Parser for the easy-sitelinking redirect directives:
 *
 *   #ITEMREDIRECT [[Target]]   — the redirect page gets its own item (label =
 *                                the page title), then redirects.
 *   #ALIASREDIRECT [[Target]]  — the page title is added as an alias of the
 *                                target page's item, then the page redirects.
 *
 * Pure (no MediaWiki runtime) so the grammar is unit-testable. The directive
 * must open the text (leading spaces/tabs allowed); the rest of the page is
 * preserved when the handler rewrites the directive to #REDIRECT.
 *
 * @license GPL-2.0-or-later
 */
final class RedirectDirective {

	public const ITEM = 'item';
	public const ALIAS = 'alias';

	/**
	 * @return array{kind:string,target:string}|null null when the text does
	 *  not open with a directive or the target is empty
	 */
	public static function parse( string $text ): ?array {
		// The target stops at the first `|` (a piped caption is ignored, as
		// core redirects do not carry one) and at `]`.
		$matched = preg_match(
			'/^[ \t]*#(ITEM|ALIAS)REDIRECT[ \t]*:?[ \t]*\[\[([^\]|]+)(?:\|[^\]]*)?\]\]/i',
			$text,
			$m
		);
		if ( $matched !== 1 ) {
			return null;
		}
		$target = trim( str_replace( '_', ' ', $m[2] ) );
		if ( $target === '' ) {
			return null;
		}
		return [
			'kind' => strtolower( $m[1] ) === 'item' ? self::ITEM : self::ALIAS,
			'target' => $target,
		];
	}

	/**
	 * The page text with the directive line replaced by a standard
	 * `#REDIRECT [[Target]]`; the rest of the page is kept. Returns null when
	 * the directive cannot be located (the caller logs and leaves the page).
	 */
	public static function toRedirect( string $text, string $target ): ?string {
		$rewritten = preg_replace(
			'/^[ \t]*#(ITEM|ALIAS)REDIRECT[ \t]*:?[ \t]*\[\[([^\]|]+)(?:\|[^\]]*)?\]\][^\n]*/i',
			'#REDIRECT [[' . $target . ']]',
			$text,
			1
		);
		// preg_replace returns the INPUT unchanged when nothing matched.
		return is_string( $rewritten ) && $rewritten !== $text ? $rewritten : null;
	}
}
