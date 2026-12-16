<?php

/**
 * Pure helpers for the SimpleMathJax / dual-renderer integration.
 *
 * The dual-track math renderer (EmbeddableContent) needs two page-level flags
 * computed from the parsed wikitext:
 *  - whether the page actually contains math (so a renderer module is loaded
 *    only on pages that need one — no more page-wide MathJax on every page);
 *  - whether the page uses constructs KaTeX cannot render (`\label`,
 *    `\eqref`, `\ref`, `\unicode`), so the page can fall back to MathJax even
 *    when the reader's preference is KaTeX.
 *
 * Pure PHP — no MediaWiki dependency; unit-testable standalone.
 *
 * @license GPL-2.0-or-later
 */
class SimpleMathJaxFeatures {

	/**
	 * Whether the wikitext/parser text contains math that a client renderer
	 * must typeset. This is intentionally conservative: a stray `$` in prose
	 * merely loads the renderer on a page with no formulas (harmless), while
	 * a missing flag would leave real math unrendered. At
	 * InternalParseBeforeLinks time `<math>`/`<chem>` tags may already be
	 * strip markers, so the tag hooks also mark the flag on ParserOutput.
	 *
	 * @param string $text
	 * @return bool
	 */
	public static function hasMath( string $text ): bool {
		if ( $text === '' ) {
			return false;
		}
		if ( strpos( $text, '$' ) !== false ) {
			return true;
		}
		if ( strpos( $text, '\\begin{' ) !== false ) {
			return true;
		}
		if ( stripos( $text, '[math]' ) !== false
			|| stripos( $text, '<math' ) !== false
			|| stripos( $text, '<chem' ) !== false
			|| strpos( $text, 'smj-container' ) !== false
		) {
			return true;
		}
		return false;
	}

	/**
	 * Whether the text carries a TeX construct the KaTeX renderer cannot
	 * handle (AMS equation numbering / references / MathJax's \unicode).
	 * Affected pages use MathJax even when the reader's preference is KaTeX.
	 *
	 * @param string $text
	 * @return bool
	 */
	public static function isKatexIncompatible( string $text ): bool {
		if ( $text === '' ) {
			return false;
		}
		return preg_match( '/\\\\(?:label|eqref|ref|unicode)\s*\{/', $text ) === 1;
	}
}
