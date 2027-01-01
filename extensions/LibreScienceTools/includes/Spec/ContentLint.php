<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Spec;

/**
 * Pure wikitext content lint (no MediaWiki dependency).
 *
 * One rule engine shared by every surface:
 *  - the repo guard test (wiki_pages/ templates and pages),
 *  - action=wbcontentlint and Special:ContentLint,
 *  - the edit-form banner and the read-view banner/toolbar badge,
 *  - maintenance/lintContent.php.
 *
 * Rules (all warnings, never blocking):
 *  - `math-unbalanced`: an unclosed MathJax delimiter ($…$, $$…$$, <math>
 *    environments \begin{env}…\end{env}). The delimiter semantics come from
 *    the neutral MathDelimiterScan scanner (SimpleMathJax), so a span is
 *    exactly what the renderer sees. When the scanner class is absent the
 *    rule is skipped and reported in `rulesSkipped`.
 *  - `theme-literal`: a colour literal (#hex, rgb()/hsl(), named colour) in
 *    an inline style attribute (or bgcolor) that is not wrapped in var(…) —
 *    it does not follow the Vector 2022 night theme.
 *  - `style-important`: `!important` in an inline style, which overrides the
 *    theme's Codex tokens.
 *
 * Per-page opt-out: `[[Category:noLint]]` in the page's own source (also
 * `[[Category:noLint|sortkey]]`; the category name is matched
 * case-insensitively, a leading colon `:Category:noLint` is NOT an opt-out).
 *
 * Every problem carries its byte offset and token length (`offset`, `length`)
 * plus the offending token's byte span inside the excerpt
 * (`highlightStart`, `highlightLength`) so reports can mark the exact
 * position; `column` is a 1-based character column (UTF-8 aware).
 *
 * @license GPL-2.0-or-later
 */
final class ContentLint {

	public const RULE_MATH_UNBALANCED = 'math-unbalanced';
	public const RULE_THEME_LITERAL = 'theme-literal';
	public const RULE_STYLE_IMPORTANT = 'style-important';

	/** The per-page opt-out category name ([[Category:noLint]]). */
	public const OPT_OUT_CATEGORY = 'noLint';

	/** The hidden tracking category that lists pages with lint problems. */
	public const TRACKING_CATEGORY = 'Pages with lint problems';

	/** Style properties whose value can carry a colour. */
	private const COLOUR_PROPERTIES = [
		'color', 'background', 'background-color',
		'border', 'border-color', 'border-top', 'border-right', 'border-bottom', 'border-left',
		'border-top-color', 'border-right-color', 'border-bottom-color', 'border-left-color',
		'border-block', 'border-block-start', 'border-block-end',
		'border-inline', 'border-inline-start', 'border-inline-end',
		'outline', 'outline-color', 'box-shadow', 'text-shadow', 'fill', 'stroke',
		'column-rule', 'column-rule-color', 'caret-color', 'text-decoration-color',
	];

	/** Hex, functional and named colour literals. */
	private const COLOUR_LITERAL = '/#[0-9a-fA-F]{3,8}\b|\brgba?\s*\(|\bhsla?\s*\(|\b(?:white|black|gray|grey|silver|maroon|red|purple|fuchsia|green|lime|olive|yellow|navy|blue|teal|aqua|orange|pink|brown)\b/i';

	/** Regions whose text is literal (code/pre/nowiki/comments). */
	private const MASKED_BLOCKS = [
		'/<nowiki\b[^>]*>.*?<\/nowiki>/is',
		'/<pre\b[^>]*>.*?<\/pre>/is',
		'/<code\b[^>]*>.*?<\/code>/is',
		'/<syntaxhighlight\b[^>]*>.*?<\/syntaxhighlight>/is',
		'/<source\b[^>]*>.*?<\/source>/is',
		'/<!--.*?-->/s',
	];

	/**
	 * Whether the wikitext opts this page out of the lint.
	 */
	public static function isOptedOut( string $wikitext ): bool {
		return preg_match(
			'/\[\[\s*category\s*:\s*noLint\s*(?:\|[^\]]*)?\]\]/i',
			$wikitext
		) === 1;
	}

	/**
	 * Lint $wikitext.
	 *
	 * Options:
	 *  - inlineDelims: array[] of [open, close] inline pairs (default $…$)
	 *  - displayDelims: array[] of [open, close] display pairs (default $$…$$)
	 *  - processEscapes: bool (default true)
	 *  - environments: bool (default true)
	 *
	 * @param string $wikitext
	 * @param array<string,mixed> $options
	 * @return array{
	 *   clean: bool, optedOut: bool, rulesSkipped: string[],
	 *   problems: array<int,array<string,mixed>>
	 * }
	 */
	public static function lint( string $wikitext, array $options = [] ): array {
		$inlineDelims = $options['inlineDelims'] ?? [ [ '$', '$' ] ];
		$displayDelims = $options['displayDelims'] ?? [ [ '$$', '$$' ] ];
		$processEscapes = (bool)( $options['processEscapes'] ?? true );
		$environments = (bool)( $options['environments'] ?? true );

		$problems = [];
		$rulesSkipped = [];

		if ( class_exists( '\MathDelimiterScan' ) ) {
			$scan = \MathDelimiterScan::scan(
				$wikitext, $inlineDelims, $displayDelims, $processEscapes, $environments
			);
			foreach ( $scan['unbalanced'] as $unbalanced ) {
				$offset = (int)$unbalanced['offset'];
				$line = self::lineOf( $wikitext, $offset );
				$isEnv = $unbalanced['kind'] === 'environment';
				$problems[] = self::problem(
					self::RULE_MATH_UNBALANCED,
					$wikitext,
					$offset,
					strlen( (string)$unbalanced['delimiter'] ),
					$isEnv ? 'contentlint-math-env-unclosed' : 'contentlint-math-unclosed',
					$isEnv
						? [ (string)$unbalanced['delimiter'] ]
						: [ (string)$unbalanced['delimiter'], (string)$line ]
				);
			}
		} else {
			$rulesSkipped[] = self::RULE_MATH_UNBALANCED;
		}

		foreach ( self::scanStyleAttributes( $wikitext ) as $attribute ) {
			if ( $attribute['name'] === 'bgcolor' ) {
				$literal = self::firstColourLiteral( $attribute['value'] );
				if ( $literal !== null ) {
					$problems[] = self::problem(
						self::RULE_THEME_LITERAL,
						$wikitext,
						$attribute['valueOffset'] + $literal['offset'],
						strlen( $literal['text'] ),
						'contentlint-theme-literal',
						[ $literal['text'], 'bgcolor' ]
					);
				}
				continue;
			}
			foreach ( self::styleDeclarations( $attribute['value'] ) as $declaration ) {
				$value = $declaration['value'];
				$important = preg_match( '/!\s*important/i', $value, $m, PREG_OFFSET_CAPTURE );
				if ( $important === 1 ) {
					$problems[] = self::problem(
						self::RULE_STYLE_IMPORTANT,
						$wikitext,
						$attribute['valueOffset'] + $declaration['valueOffset'] + $m[0][1],
						strlen( $m[0][0] ),
						'contentlint-style-important',
						[ $declaration['property'] ]
					);
				}
				if ( stripos( $value, 'var(' ) !== false ) {
					continue;
				}
				if ( !in_array( $declaration['property'], self::COLOUR_PROPERTIES, true ) ) {
					continue;
				}
				$literal = self::firstColourLiteral( $value );
				if ( $literal !== null ) {
					$problems[] = self::problem(
						self::RULE_THEME_LITERAL,
						$wikitext,
						$attribute['valueOffset'] + $declaration['valueOffset'] + $literal['offset'],
						strlen( $literal['text'] ),
						'contentlint-theme-literal',
						[ $literal['text'], $declaration['property'] ]
					);
				}
			}
		}

		usort( $problems, static function ( $a, $b ) {
			return [ $a['line'], $a['column'] ] <=> [ $b['line'], $b['column'] ];
		} );

		return [
			'clean' => $problems === [],
			'optedOut' => self::isOptedOut( $wikitext ),
			'rulesSkipped' => $rulesSkipped,
			'problems' => $problems,
		];
	}

	/**
	 * Build one problem record anchored at $offset.
	 *
	 * $length is the byte length of the offending token (the delimiter, the
	 * colour literal, the !important match); it is reported as `length` and
	 * located inside the excerpt as `highlightStart`/`highlightLength` so the
	 * report can mark the exact position.
	 *
	 * @param string $rule
	 * @param string $wikitext
	 * @param int $offset
	 * @param int $length
	 * @param string $messageKey
	 * @param string[] $messageParams
	 * @return array<string,mixed>
	 */
	private static function problem(
		string $rule,
		string $wikitext,
		int $offset,
		int $length,
		string $messageKey,
		array $messageParams
	): array {
		[ $line, $column, $excerpt, $highlightStart, $highlightLength ] =
			self::locate( $wikitext, $offset, $length );
		$hintKey = null;
		if ( $rule === self::RULE_THEME_LITERAL ) {
			$hintKey = 'contentlint-theme-literal-hint';
		} elseif ( $rule === self::RULE_STYLE_IMPORTANT ) {
			$hintKey = 'contentlint-style-important-hint';
		} elseif ( $rule === self::RULE_MATH_UNBALANCED ) {
			$hintKey = 'contentlint-math-unclosed-hint';
		}
		return [
			'rule' => $rule,
			'severity' => 'warning',
			'line' => $line,
			'column' => $column,
			'offset' => $offset,
			'length' => $length,
			'excerpt' => $excerpt,
			'highlightStart' => $highlightStart,
			'highlightLength' => $highlightLength,
			'messageKey' => $messageKey,
			'messageParams' => $messageParams,
			'hintKey' => $hintKey,
			'hintParams' => $hintKey === 'contentlint-theme-literal-hint'
				? [ $messageParams[0] ]
				: [],
		];
	}

	/**
	 * 1-based line, 1-based CHARACTER column (UTF-8 aware), a trimmed
	 * ≤160-character excerpt of the line around $offset and the offending
	 * token's byte span inside that excerpt.
	 *
	 * @return array{0:int,1:int,2:string,3:int,4:int}
	 */
	private static function locate( string $wikitext, int $offset, int $length = 0 ): array {
		$offset = max( 0, min( $offset, strlen( $wikitext ) ) );
		$line = substr_count( substr( $wikitext, 0, $offset ), "\n" ) + 1;
		$nl = strrpos( substr( $wikitext, 0, $offset ), "\n" );
		$lineStart = $nl === false ? 0 : $nl + 1;
		$lineEnd = strpos( $wikitext, "\n", $offset );
		$lineText = $lineEnd === false
			? substr( $wikitext, $lineStart )
			: substr( $wikitext, $lineStart, $lineEnd - $lineStart );
		$column = mb_strlen( substr( $wikitext, $lineStart, $offset - $lineStart ), 'UTF-8' ) + 1;

		$trimmedStart = strlen( $lineText ) - strlen( ltrim( $lineText ) );
		$trimmed = trim( $lineText );
		$relative = max( 0, min( $offset - $lineStart - $trimmedStart, strlen( $trimmed ) ) );
		$tokenLength = max( 0, min( $length, strlen( $trimmed ) - $relative ) );
		[ $excerpt, $highlightStart, $highlightLength ] =
			self::excerptWindow( $trimmed, $relative, $tokenLength );
		return [ $line, $column, $excerpt, $highlightStart, $highlightLength ];
	}

	/**
	 * A ≤160-character window of $line centred on the offending token
	 * ($relative, $tokenLength in byte offsets), with an ellipsis where the
	 * line was cut. Returns the excerpt and the token's byte span inside it
	 * (clipped to the window; the window widens when the token itself is
	 * longer than the default width). Window edges never split a UTF-8
	 * character.
	 *
	 * @return array{0:string,1:int,2:int}
	 */
	private static function excerptWindow(
		string $line,
		int $relative,
		int $tokenLength = 0,
		int $width = 160
	): array {
		$len = strlen( $line );
		if ( $len <= $width ) {
			return [ $line, $relative, $tokenLength ];
		}
		$needed = max( $width, $tokenLength + 2 );
		$start = max( 0, $relative - intdiv( max( 0, $needed - $tokenLength ), 2 ) );
		$end = min( $len, $start + $needed );
		$start = max( 0, $end - $needed );
		// Do not cut a multibyte character at either window edge.
		while ( $start > 0 && $start < $len && ( ord( $line[$start] ) & 0xC0 ) === 0x80 ) {
			$start++;
		}
		while ( $end < $len && $end > $start && ( ord( $line[$end] ) & 0xC0 ) === 0x80 ) {
			$end--;
		}
		$prefix = $start > 0 ? '…' : '';
		$suffix = $end < $len ? '…' : '';
		$window = substr( $line, $start, $end - $start );
		$highlightStart = strlen( $prefix ) + max( 0, $relative - $start );
		$highlightLength = max( 0, min( $tokenLength, $end - $relative ) );
		return [ $prefix . $window . $suffix, $highlightStart, $highlightLength ];
	}

	private static function lineOf( string $wikitext, int $offset ): int {
		return substr_count( substr( $wikitext, 0, max( 0, $offset ) ), "\n" ) + 1;
	}

	/**
	 * Find every style= / bgcolor= attribute outside literal blocks.
	 *
	 * @return array<int,array{name:string,value:string,valueOffset:int}>
	 */
	private static function scanStyleAttributes( string $wikitext ): array {
		$masked = self::maskedRanges( $wikitext );
		$found = [];
		if ( preg_match_all(
			'/\b(style|bgcolor)\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i',
			$wikitext,
			$matches,
			PREG_OFFSET_CAPTURE
		) === false || $matches[0] === []
		) {
			return $found;
		}
		foreach ( $matches[0] as $i => $whole ) {
			$start = $whole[1];
			if ( self::inRanges( $masked, $start ) ) {
				continue;
			}
			if ( ( $matches[2][$i][1] ?? -1 ) >= 0 ) {
				$value = $matches[2][$i][0];
				$valueOffset = $matches[2][$i][1];
			} else {
				$value = $matches[3][$i][0];
				$valueOffset = $matches[3][$i][1];
			}
			$found[] = [
				'name' => strtolower( $matches[1][$i][0] ),
				'value' => $value,
				'valueOffset' => (int)$valueOffset,
			];
		}
		return $found;
	}

	/**
	 * Split a CSS declaration list into property/value pairs with the value's
	 * offset within the attribute value.
	 *
	 * @return array<int,array{property:string,value:string,valueOffset:int}>
	 */
	private static function styleDeclarations( string $style ): array {
		$declarations = [];
		$parts = preg_split( '/;/', $style, -1, PREG_SPLIT_OFFSET_CAPTURE );
		if ( $parts === false ) {
			return $declarations;
		}
		foreach ( $parts as [ $part, $partOffset ] ) {
			$colon = strpos( $part, ':' );
			if ( $colon === false ) {
				continue;
			}
			$property = strtolower( trim( substr( $part, 0, $colon ) ) );
			if ( $property === '' ) {
				continue;
			}
			$rawValue = substr( $part, $colon + 1 );
			$leading = strlen( $rawValue ) - strlen( ltrim( $rawValue ) );
			$declarations[] = [
				'property' => $property,
				'value' => trim( $rawValue ),
				'valueOffset' => $partOffset + $colon + 1 + $leading,
			];
		}
		return $declarations;
	}

	/**
	 * @return array{text:string,offset:int}|null
	 */
	private static function firstColourLiteral( string $value ): ?array {
		if ( preg_match( self::COLOUR_LITERAL, $value, $m, PREG_OFFSET_CAPTURE ) !== 1 ) {
			return null;
		}
		return [ 'text' => $m[0][0], 'offset' => (int)$m[0][1] ];
	}

	/**
	 * Byte ranges [start, end) covered by literal blocks (nowiki, pre, code,
	 * syntaxhighlight, source, HTML comments).
	 *
	 * @return array<int,array{0:int,1:int}>
	 */
	private static function maskedRanges( string $wikitext ): array {
		$ranges = [];
		foreach ( self::MASKED_BLOCKS as $pattern ) {
			if ( preg_match_all( $pattern, $wikitext, $m, PREG_OFFSET_CAPTURE ) > 0 ) {
				foreach ( $m[0] as [ $text, $offset ] ) {
					$ranges[] = [ (int)$offset, (int)$offset + strlen( $text ) ];
				}
			}
		}
		return $ranges;
	}

	/**
	 * @param array<int,array{0:int,1:int}> $ranges
	 */
	private static function inRanges( array $ranges, int $offset ): bool {
		foreach ( $ranges as [ $start, $end ] ) {
			if ( $offset >= $start && $offset < $end ) {
				return true;
			}
		}
		return false;
	}
}
