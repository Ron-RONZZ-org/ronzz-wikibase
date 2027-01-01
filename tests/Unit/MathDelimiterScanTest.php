<?php

declare( strict_types = 1 );

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../extensions/SimpleMathJax/MathDelimiterScan.php';

/**
 * Pure-PHP tests for the neutral MathJax delimiter scanner shared by the
 * quote guard, the multiline pass and the content lint.
 *
 * @covers \MathDelimiterScan
 * @license GPL-2.0-or-later
 */
final class MathDelimiterScanTest extends TestCase {

	private const INLINE = [ [ '$', '$' ] ];
	private const DISPLAY = [ [ '$$', '$$' ] ];

	public function testInlineSpanOffsets(): void {
		$scan = \MathDelimiterScan::scan( 'a $x$ b', self::INLINE, self::DISPLAY );
		$this->assertSame( [], $scan['unbalanced'] );
		$this->assertCount( 1, $scan['spans'] );
		$span = $scan['spans'][0];
		$this->assertSame( 'inline', $span['kind'] );
		$this->assertSame( '$', $span['open'] );
		$this->assertSame( '$', $span['close'] );
		$this->assertSame( 2, $span['openOffset'] );
		$this->assertSame( 3, $span['contentStart'] );
		$this->assertSame( 4, $span['contentEnd'] );
		$this->assertSame( 4, $span['closeOffset'] );
	}

	public function testDisplaySpanIsPreferredOverInline(): void {
		$scan = \MathDelimiterScan::scan( '$$x$$', self::INLINE, self::DISPLAY );
		$this->assertCount( 1, $scan['spans'] );
		$this->assertSame( 'display', $scan['spans'][0]['kind'] );
		$this->assertSame( '$$', $scan['spans'][0]['open'] );
	}

	public function testEnvironmentSpan(): void {
		$text = 'pre \begin{align}a=b\end{align} post';
		$scan = \MathDelimiterScan::scan( $text, self::INLINE, self::DISPLAY );
		$this->assertSame( [], $scan['unbalanced'] );
		$this->assertCount( 1, $scan['spans'] );
		$span = $scan['spans'][0];
		$this->assertSame( 'environment', $span['kind'] );
		$this->assertSame( '\begin{align}', $span['open'] );
		$this->assertSame( '\end{align}', $span['close'] );
		$this->assertSame( 'a=b', substr( $text, $span['contentStart'], $span['contentEnd'] - $span['contentStart'] ) );
	}

	public function testUnclosedInlineDelimiterIsReported(): void {
		$scan = \MathDelimiterScan::scan( 'cost is $5', self::INLINE, self::DISPLAY );
		$this->assertSame( [], $scan['spans'] );
		$this->assertSame(
			[ [ 'kind' => 'open', 'delimiter' => '$', 'offset' => 8 ] ],
			$scan['unbalanced']
		);
	}

	public function testUnbalancedDisplayDelimiterStopsAtParagraphBreak(): void {
		$text = "$$\na\n\nb";
		$scan = \MathDelimiterScan::scan( $text, self::INLINE, self::DISPLAY );
		$this->assertSame( [], $scan['spans'] );
		$this->assertSame( [ [ 'kind' => 'open', 'delimiter' => '$$', 'offset' => 0 ] ], $scan['unbalanced'] );
	}

	public function testUnbalancedOpenerThenLaterValidSpan(): void {
		$scan = \MathDelimiterScan::scan( '$$a $b$', self::INLINE, self::DISPLAY );
		$this->assertSame( [ [ 'kind' => 'open', 'delimiter' => '$$', 'offset' => 0 ] ], $scan['unbalanced'] );
		$this->assertCount( 1, $scan['spans'] );
		$this->assertSame( 'inline', $scan['spans'][0]['kind'] );
		$this->assertSame( 4, $scan['spans'][0]['openOffset'] );
	}

	public function testUnclosedEnvironmentIsReported(): void {
		$scan = \MathDelimiterScan::scan( '\begin{align}x', self::INLINE, self::DISPLAY );
		$this->assertSame( [], $scan['spans'] );
		$this->assertSame(
			[ [ 'kind' => 'environment', 'delimiter' => '\begin{align}', 'offset' => 0 ] ],
			$scan['unbalanced']
		);
	}

	public function testEscapedDollarDoesNotOpenMath(): void {
		$scan = \MathDelimiterScan::scan( '\$5 and $x$', self::INLINE, self::DISPLAY );
		$this->assertSame( [], $scan['unbalanced'] );
		$this->assertCount( 1, $scan['spans'] );
		$this->assertSame( 8, $scan['spans'][0]['openOffset'] );
	}

	public function testEscapesAreIgnoredWhenDisabled(): void {
		// With processEscapes off, the \$ opens a span that pairs with the
		// next $ — mirroring the raw delimiter scan (multiline pass).
		$scan = \MathDelimiterScan::scan( '\$5 and $x$', self::INLINE, self::DISPLAY, false );
		$this->assertCount( 1, $scan['spans'] );
		$this->assertSame( 1, $scan['spans'][0]['openOffset'] );
		$this->assertSame(
			[ [ 'kind' => 'open', 'delimiter' => '$', 'offset' => 10 ] ],
			$scan['unbalanced']
		);
	}

	public function testClosingDelimiterInsideBracesIsContent(): void {
		$text = '$a{b$c}$';
		$scan = \MathDelimiterScan::scan( $text, self::INLINE, self::DISPLAY );
		$this->assertCount( 1, $scan['spans'] );
		$span = $scan['spans'][0];
		$this->assertSame( 'a{b$c}', substr( $text, $span['contentStart'], $span['contentEnd'] - $span['contentStart'] ) );
	}

	public function testMapSpansTransformsOnlySpanContent(): void {
		$out = \MathDelimiterScan::mapSpans(
			'pre $x$ post $$y$$ $unclosed',
			static function ( string $content ): string {
				return '«' . $content . '»';
			},
			self::INLINE,
			self::DISPLAY
		);
		$this->assertSame( 'pre $«x»$ post $$«y»$$ $unclosed', $out );
	}

	public function testFindCloseHonoursParagraphBreak(): void {
		$this->assertSame( -1, \MathDelimiterScan::findClose( "a\n\nb", 0, '$$' ) );
		$this->assertSame( 6, \MathDelimiterScan::findClose( 'a$$b$$', 3, '$$' ) );
	}
}
