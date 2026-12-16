<?php

declare( strict_types = 1 );

namespace Tests\Unit\Spec;

use EmbeddableContent\Spec\NestedRefExpansion;
use PHPUnit\Framework\TestCase;

/**
 * @covers \EmbeddableContent\Spec\NestedRefExpansion
 * @license GPL-2.0-or-later
 */
final class NestedRefExpansionTest extends TestCase {

	private static function expander( string $from, string $to ): callable {
		return static fn ( string $inner ): string => str_replace( $from, $to, $inner );
	}

	public function testExpandsSimpleRefBodyAndPreservesTag(): void {
		$out = NestedRefExpansion::expand(
			'Text<ref>{{#cite:Q1}}</ref> and <ref name="a">{{#cite:Q2}}</ref>',
			self::expander( '{{#cite:', 'CITE(' )
		);
		$this->assertStringContainsString( '<ref>CITE(Q1}}</ref>', $out );
		$this->assertStringContainsString( '<ref name="a">CITE(Q2}}</ref>', $out );
	}

	public function testSelfClosingRefUntouched(): void {
		$input = 'A<ref name="x" />B';
		$this->assertSame( $input, NestedRefExpansion::expand( $input, self::expander( 'A', 'Z' ) ) );
	}

	public function testProtectedTagsAndCommentsUntouched(): void {
		$input = 'x<nowiki><ref>{{a}}</ref></nowiki>'
			. '<pre><ref>{{a}}</ref></pre>'
			. '<code><ref>{{a}}</ref></code>'
			. '<syntaxhighlight lang="text"><ref>{{a}}</ref></syntaxhighlight>'
			. '<math><ref>{{a}}</ref></math>'
			. '<!-- <ref>{{a}}</ref> -->'
			. '<ref>{{a}}</ref>';
		$out = NestedRefExpansion::expand( $input, self::expander( '{{a}}', 'A' ) );
		$this->assertStringContainsString( '<nowiki><ref>{{a}}</ref></nowiki>', $out );
		$this->assertStringContainsString( '<pre><ref>{{a}}</ref></pre>', $out );
		$this->assertStringContainsString( '<code><ref>{{a}}</ref></code>', $out );
		$this->assertStringContainsString( '<syntaxhighlight lang="text"><ref>{{a}}</ref></syntaxhighlight>', $out );
		$this->assertStringContainsString( '<math><ref>{{a}}</ref></math>', $out );
		$this->assertStringContainsString( '<!-- <ref>{{a}}</ref> -->', $out );
		$this->assertStringEndsWith( '<ref>A</ref>', $out );
	}

	public function testRecursiveExpansionOfProducedRefs(): void {
		$calls = 0;
		$out = NestedRefExpansion::expand(
			'<ref>{{outer}}</ref>',
			static function ( string $inner ) use ( &$calls ): string {
				$calls++;
				return $inner === '{{outer}}' ? '<ref>{{inner}}</ref>' : str_replace( '{{inner}}', 'DONE', $inner );
			}
		);
		$this->assertSame( '<ref><ref>DONE</ref></ref>', $out );
		$this->assertSame( 2, $calls );
	}

	public function testUnclosedRefAndPlainTextUntouched(): void {
		$this->assertSame( 'no refs here', NestedRefExpansion::expand( 'no refs here', self::expander( 'a', 'b' ) ) );
		$this->assertSame( '<ref>plain', NestedRefExpansion::expand( '<ref>plain', self::expander( 'plain', 'x' ) ) );
	}

	public function testMaxDepthStopsRunawayExpansion(): void {
		$out = NestedRefExpansion::expand(
			'<ref>{{x}}</ref>',
			static fn ( string $inner ): string => '<ref>' . $inner . '</ref>',
			2
		);
		$this->assertSame( '<ref><ref><ref>{{x}}</ref></ref></ref>', $out );
	}
}
