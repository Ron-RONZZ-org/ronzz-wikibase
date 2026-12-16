<?php

declare( strict_types = 1 );

namespace Tests\Unit\Spec;

use EmbeddableContent\Spec\MathRendererPreference;
use PHPUnit\Framework\TestCase;

/**
 * @covers \EmbeddableContent\Spec\MathRendererPreference
 * @license GPL-2.0-or-later
 */
final class MathRendererPreferenceTest extends TestCase {

	public function testDefaultIsKatex(): void {
		$this->assertSame( 'katex', MathRendererPreference::DEFAULT_RENDERER );
		$this->assertSame( 'katex', MathRendererPreference::resolve( '', null, null, false ) );
		$this->assertSame( 'katex', MathRendererPreference::resolve( '', null, null, true ) );
	}

	public function testNamedUserUsesOptionAndIgnoresCookieAndQuery(): void {
		$this->assertSame( 'mathjax', MathRendererPreference::resolve( 'mathjax', 'katex', 'katex', true ) );
		$this->assertSame( 'katex', MathRendererPreference::resolve( 'katex', 'mathjax', 'mathjax', true ) );
		$this->assertSame( 'katex', MathRendererPreference::resolve( 'garbage', 'mathjax', 'mathjax', true ) );
	}

	public function testAnonymousUsesCookieAndQueryOverrides(): void {
		$this->assertSame( 'mathjax', MathRendererPreference::resolve( 'katex', 'mathjax', null, false ) );
		$this->assertSame( 'mathjax', MathRendererPreference::resolve( 'katex', 'mathjax', 'mathjax', false ) );
		$this->assertSame( 'katex', MathRendererPreference::resolve( 'katex', 'mathjax', 'katex', false ) );
		$this->assertSame( 'katex', MathRendererPreference::resolve( 'mathjax', 'nonsense', null, false ) );
	}

	public function testValidationAndCookieTtl(): void {
		$this->assertTrue( MathRendererPreference::isValid( 'katex' ) );
		$this->assertTrue( MathRendererPreference::isValid( 'mathjax' ) );
		$this->assertFalse( MathRendererPreference::isValid( 'KaTeX' ) );
		$this->assertFalse( MathRendererPreference::isValid( '' ) );
		$this->assertSame( 60 * 60 * 24 * 180, MathRendererPreference::COOKIE_TTL );
	}
}
