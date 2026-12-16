<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Spec;

/**
 * Recursive wikitext expansion inside `<ref>` tags for the LLM context URL.
 *
 * MediaWiki's `action=raw&templates=expand` runs `Parser::preprocess()` in
 * OT_PREPROCESS mode, which expands templates and parser functions but NOT
 * the contents of extension tags — so `<ref>{{#cite:Q…}}</ref>` stays raw.
 * This pure scanner rewrites the contents of `<ref>…</ref>` through a
 * caller-supplied expander, recursively, while leaving protected regions
 * (`<nowiki>`, `<pre>`, `<code>`, `<syntaxhighlight>`, `<math>`, `<chem>`,
 * `<script>`, `<style>`, `<textarea>`, HTML comments) byte-identical.
 *
 * Pure PHP — no MediaWiki dependency; unit-testable standalone.
 *
 * @license GPL-2.0-or-later
 */
final class NestedRefExpansion {

	/** Tags whose contents must never be expanded. */
	private const PROTECTED_TAGS = [
		'nowiki', 'pre', 'code', 'syntaxhighlight', 'math', 'chem',
		'script', 'style', 'textarea',
	];

	/**
	 * Walk $text and replace every `<ref>…</ref>` body with $expandRef(body).
	 * Nested `<ref>` tags produced by the expansion are processed up to
	 * $maxDepth.
	 *
	 * @param string $text
	 * @param callable(string):string $expandRef
	 * @param int $maxDepth
	 * @return string
	 */
	public static function expand( string $text, callable $expandRef, int $maxDepth = 8 ): string {
		if ( $text === '' || $maxDepth <= 0 ) {
			return $text;
		}

		$out = '';
		$len = strlen( $text );
		$i = 0;

		while ( $i < $len ) {
			$lt = strpos( $text, '<', $i );
			if ( $lt === false ) {
				$out .= substr( $text, $i );
				break;
			}
			if ( $lt > $i ) {
				$out .= substr( $text, $i, $lt - $i );
				$i = $lt;
			}

			// HTML comment: copy verbatim.
			if ( substr( $text, $i, 4 ) === '<!--' ) {
				$end = strpos( $text, '-->', $i + 4 );
				if ( $end === false ) {
					$out .= substr( $text, $i );
					break;
				}
				$out .= substr( $text, $i, $end + 3 - $i );
				$i = $end + 3;
				continue;
			}

			$tag = self::openingTagAt( $text, $i );
			if ( $tag === null ) {
				$out .= '<';
				$i++;
				continue;
			}

			[ $name, $tagEnd, $selfClosing ] = $tag;
			$lower = strtolower( $name );

			if ( in_array( $lower, self::PROTECTED_TAGS, true ) ) {
				$open = substr( $text, $i, $tagEnd - $i );
				if ( $selfClosing ) {
					$out .= $open;
					$i = $tagEnd;
					continue;
				}
				$close = self::closingTagAt( $text, $tagEnd, $lower );
				if ( $close === null ) {
					$out .= substr( $text, $i );
					break;
				}
				[ $closeStart, $closeEnd ] = $close;
				$out .= substr( $text, $i, $closeEnd - $i );
				$i = $closeEnd;
				continue;
			}

			if ( $lower === 'ref' ) {
				if ( $selfClosing ) {
					$out .= substr( $text, $i, $tagEnd - $i );
					$i = $tagEnd;
					continue;
				}
				$close = self::closingTagAt( $text, $tagEnd, 'ref' );
				if ( $close === null ) {
					// Unclosed <ref>: leave the opening tag and continue.
					$out .= substr( $text, $i, $tagEnd - $i );
					$i = $tagEnd;
					continue;
				}
				[ $closeStart, $closeEnd ] = $close;
				$openTag = substr( $text, $i, $tagEnd - $i );
				$inner = substr( $text, $tagEnd, $closeStart - $tagEnd );
				$closeTag = substr( $text, $closeStart, $closeEnd - $closeStart );
				$expanded = (string)$expandRef( $inner );
				if ( $maxDepth > 1 && stripos( $expanded, '<ref' ) !== false ) {
					$expanded = self::expand( $expanded, $expandRef, $maxDepth - 1 );
				}
				$out .= $openTag . $expanded . $closeTag;
				$i = $closeEnd;
				continue;
			}

			// Not a tag we handle: keep '<' and continue scanning so known
			// tags nested inside it are still found.
			$out .= '<';
			$i++;
		}

		return $out;
	}

	/**
	 * Parse an opening tag at $pos. Returns [name, end-after-'>', selfClosing]
	 * or null when $pos is not a valid opening tag.
	 *
	 * @return array{string,int,bool}|null
	 */
	private static function openingTagAt( string $text, int $pos ): ?array {
		if ( ( $text[$pos] ?? '' ) !== '<' ) {
			return null;
		}
		$len = strlen( $text );
		$j = $pos + 1;
		if ( $j >= $len || !ctype_alpha( $text[$j] ) ) {
			return null;
		}
		$nameStart = $j;
		while ( $j < $len && ( ctype_alnum( $text[$j] ) || $text[$j] === '-' ) ) {
			$j++;
		}
		$name = substr( $text, $nameStart, $j - $nameStart );
		if ( $j < $len && !ctype_space( $text[$j] ) && $text[$j] !== '>' && $text[$j] !== '/' ) {
			return null;
		}
		$quote = '';
		while ( $j < $len ) {
			$ch = $text[$j];
			if ( $quote !== '' ) {
				if ( $ch === $quote ) {
					$quote = '';
				}
				$j++;
				continue;
			}
			if ( $ch === '"' || $ch === "'" ) {
				$quote = $ch;
				$j++;
				continue;
			}
			if ( $ch === '>' ) {
				$before = substr( $text, $nameStart, $j - $nameStart );
				$selfClosing = (bool)preg_match( '/\/\s*$/', $before );
				return [ $name, $j + 1, $selfClosing ];
			}
			$j++;
		}
		return null;
	}

	/**
	 * Find the closing tag for a tag name at/after $from. Returns
	 * [start-index, end-index-after-'>'] or null.
	 *
	 * @return array{int,int}|null
	 */
	private static function closingTagAt( string $text, int $from, string $name ): ?array {
		$needle = '</' . $name;
		$needleLen = strlen( $needle );
		$len = strlen( $text );
		$search = $from;
		while ( $search < $len ) {
			$pos = stripos( $text, $needle, $search );
			if ( $pos === false ) {
				return null;
			}
			$after = $pos + $needleLen;
			if ( $after >= $len ) {
				return null;
			}
			$next = $text[$after];
			if ( !ctype_space( $next ) && $next !== '>' ) {
				$search = $pos + 1;
				continue;
			}
			$gt = strpos( $text, '>', $after );
			if ( $gt === false ) {
				return null;
			}
			return [ $pos, $gt + 1 ];
		}
		return null;
	}
}
