<?php

declare( strict_types = 1 );

namespace Tests\Unit;

use LibreScienceTools\Spec\ContentLint;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../extensions/SimpleMathJax/MathDelimiterScan.php';
require_once __DIR__ . '/../../extensions/LibreScienceTools/includes/Spec/ContentLint.php';

/**
 * Pure-PHP tests for the wikitext content lint: theme-fragile styling
 * (colour literals in inline styles, !important), unbalanced math delimiters
 * and the [[Category:noLint]] opt-out.
 *
 * @covers \LibreScienceTools\Spec\ContentLint
 * @license GPL-2.0-or-later
 */
final class ContentLintTest extends TestCase {

	/** @return array<int,array<string,mixed>> */
	private static function rules( array $report, string $rule ): array {
		return array_values( array_filter(
			$report['problems'],
			static fn ( array $p ): bool => $p['rule'] === $rule
		) );
	}

	public function testStyleLayerBannerColourLiterals(): void {
		$text = '<div style="border-left:4px solid #36c;background:#eaf3ff;padding:0.4em 0.8em;">';
		$report = ContentLint::lint( $text );
		$this->assertFalse( $report['clean'] );
		$problems = self::rules( $report, ContentLint::RULE_THEME_LITERAL );
		$this->assertCount( 2, $problems );
		$this->assertSame( [ '#36c', 'border-left' ], $problems[0]['messageParams'] );
		$this->assertSame( 1, $problems[0]['line'] );
		$this->assertSame( 'contentlint-theme-literal', $problems[0]['messageKey'] );
		$this->assertSame( 'warning', $problems[0]['severity'] );
		$this->assertSame( [ '#eaf3ff', 'background' ], $problems[1]['messageParams'] );
		$this->assertStringContainsString( 'background:#eaf3ff', $problems[1]['excerpt'] );
		$this->assertGreaterThan( $problems[0]['column'], $problems[1]['column'] );
	}

	public function testVarTokensWithFallbacksAreAllowed(): void {
		$text = '<div style="background:var(--background-color-neutral-subtle,#f8f9fa);'
			. 'color:var(--color-base,#202122);border:1px solid var(--border-color-base,#a2a9b1);">';
		$report = ContentLint::lint( $text );
		$this->assertSame( [], $report['problems'] );
		$this->assertTrue( $report['clean'] );
	}

	public function testStyleImportantIsFlagged(): void {
		$text = '<div style="color:var(--color-base,#202122) !important;">x</div>';
		$report = ContentLint::lint( $text );
		$problems = self::rules( $report, ContentLint::RULE_STYLE_IMPORTANT );
		$this->assertCount( 1, $problems );
		$this->assertSame( [ 'color' ], $problems[0]['messageParams'] );
		$this->assertSame( 'contentlint-style-important', $problems[0]['messageKey'] );
		$this->assertSame( [], self::rules( $report, ContentLint::RULE_THEME_LITERAL ) );
	}

	public function testTableMarkupAttributesAreScanned(): void {
		$text = "{| style=\"background:#f8f9fa\"\n"
			. "! colspan=2 style=\"background:#f8f9fa;text-align:center;\" | Title\n"
			. "|}";
		$report = ContentLint::lint( $text );
		$problems = self::rules( $report, ContentLint::RULE_THEME_LITERAL );
		$this->assertCount( 2, $problems );
		$this->assertSame( [ 1, 2 ], array_column( $problems, 'line' ) );
	}

	public function testBgcolorAttributeIsFlagged(): void {
		$report = ContentLint::lint( '<table bgcolor="white">' );
		$problems = self::rules( $report, ContentLint::RULE_THEME_LITERAL );
		$this->assertCount( 1, $problems );
		$this->assertSame( [ 'white', 'bgcolor' ], $problems[0]['messageParams'] );
	}

	public function testNamedColoursAndRGBAreFlagged(): void {
		$report = ContentLint::lint( '<span style="color:red;background:rgba(0,0,0,0.5)">x</span>' );
		$problems = self::rules( $report, ContentLint::RULE_THEME_LITERAL );
		$this->assertCount( 2, $problems );
		$this->assertSame( 'red', $problems[0]['messageParams'][0] );
		$this->assertStringStartsWith( 'rgba(', $problems[1]['messageParams'][0] );
	}

	public function testNonColourStylePropertiesAreNotFlagged(): void {
		$report = ContentLint::lint( '<div style="font-family: Arial; text-align: center; float: right;">x</div>' );
		$this->assertSame( [], $report['problems'] );
	}

	public function testLiteralBlocksAreMasked(): void {
		$text = '<code>style="color:#000"</code> <nowiki>style="background:#f8f9fa"</nowiki>'
			. "\n<!-- style=\"color:#123456\" -->\n"
			. "<syntaxhighlight lang=\"css\">background:#eaf3ff;</syntaxhighlight>";
		$report = ContentLint::lint( $text );
		$this->assertSame( [], $report['problems'] );
	}

	public function testUnclosedDisplayMathIsReportedWithLine(): void {
		$text = "Line one\n\n" . 'Here: $$a = b' . "\n\nMore prose";
		$report = ContentLint::lint( $text );
		$problems = self::rules( $report, ContentLint::RULE_MATH_UNBALANCED );
		$this->assertCount( 1, $problems );
		$this->assertSame( 3, $problems[0]['line'] );
		$this->assertSame( 'contentlint-math-unclosed', $problems[0]['messageKey'] );
		$this->assertSame( [ '$$', '3' ], $problems[0]['messageParams'] );
		$this->assertStringContainsString( 'Here: $$a = b', $problems[0]['excerpt'] );
	}

	public function testUnclosedInlineMathIsReported(): void {
		$report = ContentLint::lint( "Cost is $5 and counting" );
		$problems = self::rules( $report, ContentLint::RULE_MATH_UNBALANCED );
		$this->assertCount( 1, $problems );
		$this->assertSame( [ '$', '1' ], $problems[0]['messageParams'] );
	}

	public function testBalancedMathAndEscapedDollarAreClean(): void {
		$text = 'Price \\$5, then \\(x^2\\) and $$y = 1$$' . "\n\n" . '\\begin{align}a&=b\\end{align}';
		$report = ContentLint::lint( $text );
		$this->assertSame( [], self::rules( $report, ContentLint::RULE_MATH_UNBALANCED ) );
	}

	public function testUnclosedEnvironmentIsReported(): void {
		$report = ContentLint::lint( "\\begin{align}a=b" );
		$problems = self::rules( $report, ContentLint::RULE_MATH_UNBALANCED );
		$this->assertCount( 1, $problems );
		$this->assertSame( 'contentlint-math-env-unclosed', $problems[0]['messageKey'] );
		$this->assertSame( [ '\\begin{align}' ], $problems[0]['messageParams'] );
	}

	public function testOptOutCategory(): void {
		$this->assertTrue( ContentLint::isOptedOut( 'text [[Category:noLint]]' ) );
		$this->assertTrue( ContentLint::isOptedOut( 'text [[category:nolint|sort]]' ) );
		$this->assertTrue( ContentLint::isOptedOut( '[[ Category:NoLint ]]' ) );
		$this->assertFalse( ContentLint::isOptedOut( 'text [[:Category:noLint]]' ) );
		$this->assertFalse( ContentLint::isOptedOut( '[[Category:noLinter]]' ) );
	}

	public function testOptOutIsReportedNotHidden(): void {
		$report = ContentLint::lint( '<div style="background:#f8f9fa">x</div> [[Category:noLint]]' );
		$this->assertTrue( $report['optedOut'] );
		$this->assertCount( 1, $report['problems'] );
	}

	public function testProblemsSortByLineAndColumn(): void {
		$text = "<div style=\"background:#f8f9fa\">x</div>\n"
			. "<span style=\"color:red\">y</span>\n"
			. '$$unclosed';
		$report = ContentLint::lint( $text );
		$this->assertSame(
			[ [ 1, ContentLint::RULE_THEME_LITERAL ], [ 2, ContentLint::RULE_THEME_LITERAL ], [ 3, ContentLint::RULE_MATH_UNBALANCED ] ],
			array_map( static fn ( array $p ): array => [ $p['line'], $p['rule'] ], $report['problems'] )
		);
	}

	public function testProblemCarriesOffsetLengthAndHighlightSpan(): void {
		$text = '<div style="color:red">x</div>';
		$problem = ContentLint::lint( $text )['problems'][0];
		$this->assertSame( 'red', substr(
			$problem['excerpt'],
			$problem['highlightStart'],
			$problem['highlightLength']
		) );
		$this->assertSame( 3, $problem['length'] );
		$this->assertSame( strpos( $text, 'red' ), $problem['offset'] );
		$this->assertSame( 'red', substr( $text, $problem['offset'], $problem['length'] ) );
	}

	public function testHighlightTokenPerRule(): void {
		$math = ContentLint::lint( "new paragraph\n\nHere: \$\$a = b\n\nmore" )['problems'][0];
		$this->assertSame( '$$', substr(
			$math['excerpt'], $math['highlightStart'], $math['highlightLength']
		) );
		$important = ContentLint::lint( '<div style="color:var(--color-base) !important;">x</div>' )['problems'][0];
		$this->assertSame( '!important', substr(
			$important['excerpt'], $important['highlightStart'], $important['highlightLength']
		) );
		$bgcolor = ContentLint::lint( '<table bgcolor="white">' )['problems'][0];
		$this->assertSame( 'white', substr(
			$bgcolor['excerpt'], $bgcolor['highlightStart'], $bgcolor['highlightLength']
		) );
	}

	public function testColumnCountsCharactersNotBytes(): void {
		$text = 'ééé ' . '<div style="background:#f8f9fa">x</div>';
		$problem = ContentLint::lint( $text )['problems'][0];
		$expected = mb_strlen( substr( $text, 0, (int)strpos( $text, '#' ) ), 'UTF-8' ) + 1;
		$this->assertSame( $expected, $problem['column'] );
		$this->assertSame( strpos( $text, '#' ), $problem['offset'] );
	}

	public function testLongLineExcerptKeepsTokenWholeAndCentred(): void {
		$text = str_repeat( 'é', 120 )
			. ' <span style="background:#f8f9fa">x</span> '
			. str_repeat( 'b', 120 );
		$problem = ContentLint::lint( $text )['problems'][0];
		$this->assertStringStartsWith( '…', $problem['excerpt'] );
		$this->assertStringEndsWith( '…', $problem['excerpt'] );
		$this->assertSame( '#f8f9fa', substr(
			$problem['excerpt'],
			$problem['highlightStart'],
			$problem['highlightLength']
		) );
		$this->assertTrue( mb_check_encoding( $problem['excerpt'], 'UTF-8' ) );
	}
}
