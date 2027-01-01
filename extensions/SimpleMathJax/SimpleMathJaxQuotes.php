<?php

/**
 * Protects apostrophe runs inside TeX math from MediaWiki's wikitext
 * emphasis parsing.
 *
 * MediaWiki turns '' and ''' in wikitext into italics/bold markup. Inside
 * MathJax-delimited math, however, '' and ''' are TeX primes (y'', f'''(x))
 * — the parser inserted <i>/<b> tags split the delimited text, so MathJax
 * can no longer find the closing delimiter and the math silently breaks
 * (dangling $ then swallows the surrounding prose as math).
 *
 * This scanner locates the SAME math spans MathJax will typeset (mirroring
 * MathJax v3's FindTeX: longest-first start delimiters, closing delimiter
 * search that skips braced groups and control sequences, the
 * processEscapes \\ and \$ skip, and a stop at paragraph breaks — MathJax
 * scans each DOM text node independently, so a delimiter can never pair
 * across a blank line) and hands every run of 2+ apostrophes inside them to
 * a caller-supplied protector — in MediaWiki, a strip marker via
 * Parser::insertStripItem(), so the emphasis pass skips the quotes and the
 * literal '' is re-inserted into the final HTML for MathJax to parse as
 * primes.
 *
 * Pure PHP — no MediaWiki dependency; unit-testable standalone. The
 * delimiter scan itself lives in the neutral MathDelimiterScan class
 * (shared with the multiline pass and the content lint).
 *
 * @license GPL-2.0-or-later
 */
class SimpleMathJaxQuotes {

	/**
	 * Scan $text for math delimited by the given pairs and protect
	 * apostrophe runs inside each span.
	 *
	 * @param string $text wikitext/parser text to scan
	 * @param callable $protect callback(string $run): string — turns a run
	 *   of 2+ apostrophes into a place-holder that survives quote parsing
	 * @param array[] $inlineDelims list of [open, close] inline pairs
	 * @param array[] $displayDelims list of [open, close] display pairs
	 * @param bool $processEscapes honour \$ and \\ (MathJax processEscapes)
	 * @param bool $protectEnvironments also protect \begin{env}…\end{env}
	 * @return string text with protected spans replaced
	 */
	public static function protectQuotesInMath(
		string $text,
		callable $protect,
		array $inlineDelims,
		array $displayDelims,
		bool $processEscapes = true,
		bool $protectEnvironments = true
	): string {
		return MathDelimiterScan::mapSpans(
			$text,
			static function ( string $span ) use ( $protect ): string {
				return self::protectSpan( $span, $protect );
			},
			$inlineDelims,
			$displayDelims,
			$processEscapes,
			$protectEnvironments
		);
	}

	/**
	 * Protect every `|` inside a math span with a place-holder.
	 *
	 * MediaWiki's table parser (`Parser::handleTables()`) treats a raw `|` on
	 * a table cell line as the attribute/content separator, so a formula such
	 * as `$|\theta|$` in a cell is split at the first pipe and the math
	 * breaks; `\|` is no help because wikitext does not honour the
	 * backslash. This pass runs in `InternalParseBeforeLinks` — core calls it
	 * BEFORE `handleTables` — and hides each pipe behind a strip marker, so
	 * the table parser never sees it; the marker is restored to `|` in the
	 * final HTML before MathJax reads the text node.
	 *
	 * @param string $text wikitext/parser text to scan
	 * @param callable $protect callback(string $pipe): string — turns a `|`
	 *   into a place-holder that survives table parsing
	 * @param array[] $inlineDelims list of [open, close] inline pairs
	 * @param array[] $displayDelims list of [open, close] display pairs
	 * @param bool $processEscapes honour \$ and \\ (MathJax processEscapes)
	 * @param bool $protectEnvironments also protect \begin{env}…\end{env}
	 * @return string text with pipes inside math protected
	 */
	public static function protectPipesInMath(
		string $text,
		callable $protect,
		array $inlineDelims,
		array $displayDelims,
		bool $processEscapes = true,
		bool $protectEnvironments = true
	): string {
		return MathDelimiterScan::mapSpans(
			$text,
			static function ( string $span ) use ( $protect ): string {
				return self::protectPipes( $span, $protect );
			},
			$inlineDelims,
			$displayDelims,
			$processEscapes,
			$protectEnvironments
		);
	}

	/**
	 * Find the closing delimiter starting at $from, skipping braced groups
	 * ({…}) and control sequences (backslash + one char) — the MathJax
	 * FindTeX::findEnd behaviour — and stopping at a paragraph break (a
	 * blank line), because MathJax scans each DOM text node independently
	 * and can never pair delimiters across one.
	 *
	 * Kept as a delegating adapter for callers that used the pre-scanner
	 * API; the search lives in MathDelimiterScan::findClose (the ONE
	 * implementation of the MathJax FindTeX closing-delimiter semantics).
	 *
	 * @param string $text
	 * @param int $from
	 * @param string $close
	 * @return int index just past the closing delimiter, or -1
	 */
	public static function findClose( string $text, int $from, string $close ): int {
		return MathDelimiterScan::findClose( $text, $from, $close );
	}

	/**
	 * Replace every `|` in $span via $protect. The pipe is protected even
	 * when it follows a backslash (`\|`): only the pipe character is hidden,
	 * the backslash stays, so MathJax still sees `\|` after the marker is
	 * restored.
	 *
	 * @param string $span
	 * @param callable $protect
	 * @return string
	 */
	private static function protectPipes( string $span, callable $protect ): string {
		if ( $span === '' || strpos( $span, '|' ) === false ) {
			return $span;
		}
		return preg_replace_callback(
			'/\|/',
			static function ( array $m ) use ( $protect ) {
				return $protect( $m[0] );
			},
			$span
		) ?? $span;
	}

	/**
	 * Replace every run of 2+ apostrophes in $span via $protect. Single
	 * apostrophes are not wikitext emphasis and pass through untouched.
	 *
	 * @param string $span
	 * @param callable $protect
	 * @return string
	 */
	private static function protectSpan( string $span, callable $protect ): string {
		if ( $span === '' || strpos( $span, "''" ) === false ) {
			return $span;
		}
		return preg_replace_callback(
			"/'{2,}/",
			static function ( array $m ) use ( $protect ) {
				return $protect( $m[0] );
			},
			$span
		) ?? $span;
	}
}
