<?php

declare( strict_types = 1 );

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../extensions/SimpleMathJax/SimpleMathJaxFeatures.php';

/**
 * @covers \SimpleMathJaxFeatures
 * @license GPL-2.0-or-later
 */
final class SimpleMathJaxFeaturesTest extends TestCase {

	public function testHasMath(): void {
		$this->assertTrue( \SimpleMathJaxFeatures::hasMath( 'Inline $x$' ) );
		$this->assertTrue( \SimpleMathJaxFeatures::hasMath( 'Display $$x$$' ) );
		$this->assertTrue( \SimpleMathJaxFeatures::hasMath( '\\begin{align}x\\end{align}' ) );
		$this->assertTrue( \SimpleMathJaxFeatures::hasMath( 'literal [math]x[/math]' ) );
		$this->assertTrue( \SimpleMathJaxFeatures::hasMath( '<span class="smj-container">x</span>' ) );
		$this->assertFalse( \SimpleMathJaxFeatures::hasMath( 'plain prose' ) );
		$this->assertFalse( \SimpleMathJaxFeatures::hasMath( '' ) );
	}

	public function testKatexIncompatibility(): void {
		$this->assertTrue( \SimpleMathJaxFeatures::isKatexIncompatible( '$$x \\label{eq:a}$$' ) );
		$this->assertTrue( \SimpleMathJaxFeatures::isKatexIncompatible( '$\\eqref{eq:a}$' ) );
		$this->assertTrue( \SimpleMathJaxFeatures::isKatexIncompatible( '$\\ref{eq:a}$' ) );
		$this->assertTrue( \SimpleMathJaxFeatures::isKatexIncompatible( '$\\unicode{x222F}$' ) );
		$this->assertFalse( \SimpleMathJaxFeatures::isKatexIncompatible( '$$x \\tag{1}$$' ) );
		$this->assertFalse( \SimpleMathJaxFeatures::isKatexIncompatible( 'plain prose' ) );
		$this->assertFalse( \SimpleMathJaxFeatures::isKatexIncompatible( '' ) );
	}
}
