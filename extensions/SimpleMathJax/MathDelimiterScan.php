<?php

/**
 * Neutral scanner for MathJax-delimited math in wikitext.
 *
 * Owns the ONE implementation of the MathJax v3 FindTeX delimiter semantics
 * this instance relies on: longest-first start delimiters, closing-delimiter
 * search that skips braced groups and control sequences, the processEscapes
 * `\\` / `\$` skip, `\begin{env}…\end{env}` environments, and the stop at a
 * paragraph break (MathJax scans each DOM text node independently, so a
 * delimiter can never pair across a blank line). It both locates spans and
 * reports unmatched delimiters.
 *
 * Consumers are thin adapters with no scanning logic of their own:
 *  - SimpleMathJaxQuotes (protect `''`/`'''` and `|` inside math),
 *  - SimpleMathJaxMultiline (wrap multiline display spans),
 *  - LibreScienceTools\Spec\ContentLint (unbalanced-delimiter diagnostics).
 *
 * Pure PHP — no MediaWiki dependency; unit-testable standalone.
 *
 * @license GPL-2.0-or-later
 */
class MathDelimiterScan {

	/**
	 * Scan $text and return every math span plus every unmatched delimiter.
	 *
	 * `spans` are non-overlapping, in text order:
	 *  - kind: 'inline' | 'display' | 'environment'
	 *  - open / close: the delimiter strings
	 *  - openOffset: byte offset of the opener
	 *  - contentStart / contentEnd: byte range of the content between them
	 *  - closeOffset: byte offset of the closer
	 * An environment span's opener is the whole `\begin{env}` and its closer
	 * the whole `\end{env}`.
	 *
	 * `unbalanced` lists delimiters MathJax will ignore:
	 *  - kind: 'open' (an opener with no closer) | 'environment' (an unclosed
	 *    `\begin{env}`)
	 *  - delimiter: the opener string
	 *  - offset: byte offset of the opener
	 *
	 * An unmatched opener is recorded and the scan steps past it (MathJax
	 * ignores a dangling delimiter), then continues looking for later spans.
	 *
	 * @param string $text wikitext/parser text to scan
	 * @param array[] $inlineDelims list of [open, close] inline pairs
	 * @param array[] $displayDelims list of [open, close] display pairs
	 * @param bool $processEscapes honour \$ and \\ (MathJax processEscapes)
	 * @param bool $protectEnvironments also scan \begin{env}…\end{env}
	 * @return array{spans: array<int,array<string,mixed>>, unbalanced: array<int,array<string,mixed>>}
	 */
	public static function scan(
		string $text,
		array $inlineDelims,
		array $displayDelims,
		bool $processEscapes = true,
		bool $protectEnvironments = true
	): array {
		$spans = [];
		$unbalanced = [];
		if ( $text === ''
			|| ( $inlineDelims === [] && $displayDelims === [] && !$protectEnvironments )
		) {
			return [ 'spans' => $spans, 'unbalanced' => $unbalanced ];
		}

		// Longest start delimiters first ($$ before $, \[ before \( — the
		// MathJax sortLength ordering). The inline list is applied last, so an
		// inline pair redefining the same opener wins (the historical order).
		$starts = [];
		$kinds = [];
		foreach ( $displayDelims as [ $open, $close ] ) {
			$starts[$open] = $close;
			$kinds[$open] = 'display';
		}
		foreach ( $inlineDelims as [ $open, $close ] ) {
			$starts[$open] = $close;
			$kinds[$open] = 'inline';
		}
		uksort( $starts, static function ( $a, $b ) {
			return strlen( $b ) <=> strlen( $a );
		} );
		$openLengths = [];
		foreach ( array_keys( $starts ) as $open ) {
			$openLengths[$open] = strlen( $open );
		}

		$len = strlen( $text );
		$i = 0;
		while ( $i < $len ) {
			$ch = $text[$i];

			// Escaped characters (processEscapes): \\ and \$ are consumed by
			// MathJax as literal text and never open or close math.
			if ( $processEscapes && $ch === '\\' && $i + 1 < $len
				&& ( $text[$i + 1] === '\\' || $text[$i + 1] === '$' )
			) {
				$i += 2;
				continue;
			}

			// \begin{env}…\end{env} counts as math when processEnvironments
			// is on (MathJax typesets it without any $ delimiter).
			if ( $protectEnvironments && $ch === '\\' && substr( $text, $i, 7 ) === '\begin{' ) {
				$envEnd = strpos( $text, '}', $i + 7 );
				if ( $envEnd !== false ) {
					$env = substr( $text, $i + 7, $envEnd - $i - 7 );
					$close = '\\end{' . $env . '}';
					$end = self::findClose( $text, $envEnd + 1, $close );
					if ( $end !== -1 ) {
						$spans[] = [
							'kind' => 'environment',
							'open' => '\begin{' . $env . '}',
							'close' => $close,
							'openOffset' => $i,
							'contentStart' => $envEnd + 1,
							'contentEnd' => $end - strlen( $close ),
							'closeOffset' => $end - strlen( $close ),
						];
						$i = $end;
						continue;
					}
					$unbalanced[] = [
						'kind' => 'environment',
						'delimiter' => '\begin{' . $env . '}',
						'offset' => $i,
					];
					// Fall through: the opener is not consumed as math.
				}
			}

			// Try every configured start delimiter at this position.
			$matched = false;
			foreach ( $starts as $open => $close ) {
				$oL = $openLengths[$open];
				if ( substr( $text, $i, $oL ) === $open ) {
					$end = self::findClose( $text, $i + $oL, $close );
					if ( $end !== -1 ) {
						$spans[] = [
							'kind' => $kinds[$open],
							'open' => $open,
							'close' => $close,
							'openOffset' => $i,
							'contentStart' => $i + $oL,
							'contentEnd' => $end - strlen( $close ),
							'closeOffset' => $end - strlen( $close ),
						];
						$i = $end;
					} else {
						// Unbalanced opener: MathJax ignores it; move past the
						// opener so we do not loop on it.
						$unbalanced[] = [
							'kind' => 'open',
							'delimiter' => $open,
							'offset' => $i,
						];
						$i += $oL;
					}
					$matched = true;
					break;
				}
			}
			if ( $matched ) {
				continue;
			}

			$i++;
		}

		return [ 'spans' => $spans, 'unbalanced' => $unbalanced ];
	}

	/**
	 * Walk $text and hand each math span's CONTENT to $transform, copying
	 * delimiters and non-math text unchanged.
	 *
	 * Unmatched openers and everything outside spans are copied verbatim.
	 *
	 * @param string $text
	 * @param callable $transform callback(string $content): string
	 * @param array[] $inlineDelims
	 * @param array[] $displayDelims
	 * @param bool $processEscapes
	 * @param bool $protectEnvironments
	 * @return string
	 */
	public static function mapSpans(
		string $text,
		callable $transform,
		array $inlineDelims,
		array $displayDelims,
		bool $processEscapes = true,
		bool $protectEnvironments = true
	): string {
		$scan = self::scan( $text, $inlineDelims, $displayDelims, $processEscapes, $protectEnvironments );
		if ( $scan['spans'] === [] ) {
			return $text;
		}
		$out = '';
		$pos = 0;
		foreach ( $scan['spans'] as $span ) {
			$out .= substr( $text, $pos, $span['contentStart'] - $pos );
			$out .= $transform(
				substr( $text, $span['contentStart'], $span['contentEnd'] - $span['contentStart'] )
			);
			$pos = $span['contentEnd'];
		}
		$out .= substr( $text, $pos );
		return $out;
	}

	/**
	 * Find the closing delimiter starting at $from, skipping braced groups
	 * ({…}) and control sequences (backslash + one char) — the MathJax
	 * FindTeX::findEnd behaviour — and stopping at a paragraph break (a
	 * blank line), because MathJax scans each DOM text node independently
	 * and can never pair delimiters across one.
	 *
	 * @param string $text
	 * @param int $from
	 * @param string $close
	 * @return int index just past the closing delimiter, or -1
	 */
	public static function findClose( string $text, int $from, string $close ): int {
		$len = strlen( $text );
		$cL = strlen( $close );
		$braces = 0;
		$i = $from;
		while ( $i + $cL <= $len ) {
			if ( substr( $text, $i, $cL ) === $close ) {
				if ( $braces === 0 ) {
					return $i + $cL;
				}
				// Close delimiter inside a braced group is math content
				// (MathJax skips it and keeps scanning).
				$i += $cL;
				continue;
			}
			// A blank line is a paragraph break. MathJax scans each rendered
			// DOM text node independently, so it can never pair delimiters
			// across one — neither may this scanner. Without the stop, an
			// UNBALANCED delimiter (`$$a=b$`, the Atom#Elements page) pairs
			// with a later delimiter and the "span" swallows whole
			// paragraphs, protecting their prose apostrophes and breaking
			// `'''bold'''` (2026-09-27 regression).
			if ( $text[$i] === "\n" && self::isParagraphBreak( $text, $i ) ) {
				return -1;
			}
			$ch = $text[$i];
			if ( $ch === '\\' ) {
				$i += 2; // control sequence or escape: backslash + one char
			} elseif ( $ch === '{' ) {
				$braces++;
				$i++;
			} elseif ( $ch === '}' ) {
				if ( $braces > 0 ) {
					$braces--;
				}
				$i++;
			} else {
				$i++;
			}
		}
		return -1;
	}

	/**
	 * Whether the newline at $i starts a blank line (only spaces/tabs/CR
	 * between it and the next newline) — i.e. a wikitext paragraph break.
	 */
	private static function isParagraphBreak( string $text, int $i ): bool {
		$len = strlen( $text );
		$j = $i + 1;
		while ( $j < $len && ( $text[$j] === ' ' || $text[$j] === "\t" || $text[$j] === "\r" ) ) {
			$j++;
		}
		return $j < $len && $text[$j] === "\n";
	}
}
