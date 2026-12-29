<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Spec;

/**
 * Section comments for a native LaTeX source: a `%` comment line before
 * every sectioning command, so an LLM reading the TeX source sees the same
 * numbered outline it sees in a converted Markdown companion:
 *
 *   % wb-section:<anchor> (<n>) <title>
 *   \section{The determinant}
 *
 * - `<n>`: sequential 1-based section number in document order;
 * - `<anchor>`: the `\label{…}` of the section when there is one (the label
 *   sits on the same line or on the following non-empty line), else the
 *   heading slug (`SourceSectionMarkers::slug`);
 * - `<title>`: the braced argument with simple TeX markup stripped — control
 *   sequences and grouping braces dropped, `$…$` math kept verbatim, then
 *   sanitised through `SourceSectionMarkers::sanitizeTitle`.
 *
 * The marker is a TeX comment (`%`), not an HTML comment, so the `.tex`
 * companion stays compilable. Everything else in the source is untouched —
 * only the comment lines are added. A source that already carries a
 * `% wb-section:` line is returned unchanged (idempotent).
 *
 * Pure PHP (no MediaWiki runtime) — unit-tested by
 * tests/Unit/Spec/TexSectionMarkersTest.php.
 *
 * @license GPL-2.0-or-later
 */
final class TexSectionMarkers {

	/** The TeX comment prefix of a section marker line. */
	public const COMMENT_PREFIX = '% wb-section:';

	/**
	 * A sectioning command at the start of a line, with its optional star and
	 * optional `[short title]` first argument, up to the opening brace of the
	 * title argument.
	 */
	private const HEADING_REGEX = '/^[ \t]*\\\\(part|chapter|subsubsection|subsection|section)(\*?)\s*(?:\[[^\]]*\]\s*)?\{/m';

	/** A `\label{…}` taking the rest of its line. */
	private const LABEL_REGEX = '/^\\\\label\s*\{([^{}]*)\}/';

	/**
	 * Insert the marker comment before every `\part`/`\chapter`/`\section`/
	 * `\subsection`/`\subsubsection` command (starred forms included).
	 */
	public static function injectComments( string $tex ): string {
		if ( str_contains( $tex, self::COMMENT_PREFIX ) ) {
			return $tex;
		}
		$matched = preg_match_all( self::HEADING_REGEX, $tex, $matches, PREG_OFFSET_CAPTURE );
		if ( !is_int( $matched ) || $matched === 0 ) {
			return $tex;
		}
		$number = 0;
		$insertions = [];
		foreach ( $matches[0] as $index => $match ) {
			$argumentStart = (int)$match[1] + strlen( (string)$match[0] );
			$argument = self::readBracedArgument( $tex, $argumentStart );
			if ( $argument === null ) {
				continue;
			}
			$number++;
			$title = self::plainTitle( $argument['text'] );
			$anchor = self::labelAnchor( $tex, $argument['end'] );
			if ( $anchor === null || $anchor === '' ) {
				$anchor = SourceSectionMarkers::slug( $title, $number );
			}
			$marker = self::COMMENT_PREFIX
				. SourceSectionMarkers::sanitizeAnchor( $anchor )
				. ' (' . $number . ') '
				. SourceSectionMarkers::sanitizeTitle( $title );
			$insertions[] = [ 'offset' => (int)$match[1], 'text' => $marker . "\n" ];
		}
		// Apply from the end so earlier offsets stay valid.
		for ( $i = count( $insertions ) - 1; $i >= 0; $i-- ) {
			$insertion = $insertions[$i];
			$tex = substr_replace( $tex, $insertion['text'], $insertion['offset'], 0 );
		}
		return $tex;
	}

	/**
	 * The `\label{…}` written for the section whose title argument ends at
	 * $afterClosingBrace, or null when the section has no label.
	 *
	 * The label is looked for on the rest of the same line (before any TeX
	 * comment) and, failing that, on the first non-empty line below.
	 */
	private static function labelAnchor( string $tex, int $afterClosingBrace ): ?string {
		$lineEnd = strpos( $tex, "\n", $afterClosingBrace );
		$restOfLine = $lineEnd === false
			? substr( $tex, $afterClosingBrace )
			: substr( $tex, $afterClosingBrace, $lineEnd - $afterClosingBrace );
		$label = self::labelFromLine( self::beforeComment( $restOfLine ) );
		if ( $label !== null ) {
			return $label;
		}
		if ( $lineEnd === false ) {
			return null;
		}
		$rest = substr( $tex, $lineEnd + 1 );
		foreach ( explode( "\n", $rest ) as $line ) {
			$trimmed = trim( $line );
			if ( $trimmed === '' ) {
				continue;
			}
			return self::labelFromLine( $trimmed );
		}
		return null;
	}

	/** The label of a line that starts with `\label{…}`, or null. */
	private static function labelFromLine( string $line ): ?string {
		$line = trim( $line );
		if ( preg_match( self::LABEL_REGEX, $line, $m ) !== 1 ) {
			return null;
		}
		$label = trim( (string)$m[1] );
		return $label !== '' ? $label : null;
	}

	/** The part of a TeX line before its comment (`%`, unless escaped). */
	private static function beforeComment( string $line ): string {
		$length = strlen( $line );
		for ( $i = 0; $i < $length; $i++ ) {
			if ( $line[$i] !== '%' ) {
				continue;
			}
			if ( $i > 0 && $line[$i - 1] === '\\' ) {
				continue;
			}
			return substr( $line, 0, $i );
		}
		return $line;
	}

	/**
	 * The braced argument starting right after its opening brace, handling
	 * nested braces and escaped braces. Null when the brace is unbalanced.
	 *
	 * @return array{text:string,end:int}|null `end` is the index just past
	 *   the closing brace
	 */
	private static function readBracedArgument( string $tex, int $start ): ?array {
		$depth = 1;
		$length = strlen( $tex );
		for ( $i = $start; $i < $length; $i++ ) {
			$char = $tex[$i];
			if ( $char === '\\' ) {
				$i++;
				continue;
			}
			if ( $char === '{' ) {
				$depth++;
				continue;
			}
			if ( $char === '}' ) {
				$depth--;
				if ( $depth === 0 ) {
					return [ 'text' => substr( $tex, $start, $i - $start ), 'end' => $i + 1 ];
				}
			}
		}
		return null;
	}

	/**
	 * The heading text of a TeX title argument with simple markup stripped:
	 * control sequences and grouping braces dropped, escaped characters
	 * unescaped, `~` read as a space, and every `$…$` math segment kept
	 * verbatim (its own control sequences are part of the maths). Whitespace
	 * collapsed and `--` sanitised by `SourceSectionMarkers::sanitizeTitle`.
	 */
	public static function plainTitle( string $raw ): string {
		$out = '';
		$inMath = false;
		$length = strlen( $raw );
		for ( $i = 0; $i < $length; $i++ ) {
			$char = $raw[$i];
			if ( $char === '\\' && $i + 1 < $length ) {
				$next = $raw[$i + 1];
				if ( $inMath ) {
					$out .= $char . $next;
					$i++;
					continue;
				}
				if ( ( $next === '$' || $next === '%' || $next === '&' || $next === '_' )
					|| ( $next === '#' || $next === '{' || $next === '}' )
				) {
					$out .= $next;
					$i++;
					continue;
				}
				if ( ctype_alpha( $next ) ) {
					$j = $i + 1;
					while ( $j < $length && ctype_alpha( $raw[$j] ) ) {
						$j++;
					}
					if ( $j < $length && $raw[$j] === '*' ) {
						$j++;
					}
					$i = $j - 1;
					continue;
				}
				// A control symbol (`\,`, `\;`, `\\`, `\ `): dropped.
				$i++;
				continue;
			}
			if ( $char === '$' ) {
				$inMath = !$inMath;
				$out .= $char;
				continue;
			}
			if ( $inMath ) {
				$out .= $char;
				continue;
			}
			if ( $char === '{' || $char === '}' ) {
				continue;
			}
			if ( $char === '~' ) {
				$out .= ' ';
				continue;
			}
			$out .= $char;
		}
		return SourceSectionMarkers::sanitizeTitle( $out );
	}
}
