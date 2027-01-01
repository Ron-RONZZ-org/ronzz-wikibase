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
	 * @param string $rule
	 * @param string $wikitext
	 * @param int $offset
	 * @param string $messageKey
	 * @param string[] $messageParams
	 * @return array<string,mixed>
	 */
	private static function problem(
		string $rule,
		string $wikitext,
		int $offset,
		string $messageKey,
		array $messageParams
	): array {
		[ $line, $column, $excerpt ] = self::locate( $wikitext, $offset );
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
			'excerpt' => $excerpt,
			'messageKey' => $messageKey,
			'messageParams' => $messageParams,
			'hintKey' => $hintKey,
			'hintParams' => $hintKey === 'contentlint-theme-literal-hint'
				? [ $messageParams[0] ]
				: [],
		];
	}

	/**
	 * 1-based line, 1-based column and a trimmed ≤160-char excerpt of the
	 * line around $offset.
	 *
	 * @return array{0:int,1:int,2:string}
	 */
	private static function locate( string $wikitext, int $offset ): array {
		$offset = max( 0, min( $offset, strlen( $wikitext ) ) );
		$line = substr_count( substr( $wikitext, 0, $offset ), "\n" ) + 1;
		$nl = strrpos( substr( $wikitext, 0, $offset ), "\n" );
		$lineStart = $nl === false ? 0 : $nl + 1;
		$lineEnd = strpos( $wikitext, "\n", $offset );
		$lineText = $lineEnd === false
			? substr( $wikitext, $lineStart )
			: substr( $wikitext, $lineStart, $lineEnd - $lineStart );
		$column = $offset - $lineStart + 1;

		$trimmedStart = strlen( $lineText ) - strlen( ltrim( $lineText ) );
		$trimmed = trim( $lineText );
		$relative = max( 0, $offset - $lineStart - $trimmedStart );
		$excerpt = self::excerptWindow( $trimmed, $relative );
		return [ $line, $column, $excerpt ];
	}

	/**
	 * A ≤160-character window of $line centred on $relative, with an ellipsis
	 * where the line was cut.
	 */
	private static function excerptWindow( string $line, int $relative, int $width = 160 ): string {
		if ( strlen( $line ) <= $width ) {
			return $line;
		}
		$half = intdiv( $width, 2 );
		$start = max( 0, $relative - $half );
		$end = min( strlen( $line ), $start + $width );
		$start = max( 0, $end - $width );
		$window = substr( $line, $start, $end - $start );
		return ( $start > 0 ? '…' : '' ) . $window . ( $end < strlen( $line ) ? '…' : '' );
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
