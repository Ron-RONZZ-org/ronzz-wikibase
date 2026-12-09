<?php

declare( strict_types = 1 );

namespace Tests\Unit\Spec;

use EmbeddableContent\Spec\RedirectTarget;
use PHPUnit\Framework\TestCase;

/**
 * The plain `#REDIRECT [[Target]]` grammar used to send a new redirect page's
 * post-save navigation straight to the target.
 *
 * @license GPL-2.0-or-later
 */
final class RedirectTargetTest extends TestCase {

	public function testParsesAPlainRedirect(): void {
		$this->assertSame( 'Scalar sequence', RedirectTarget::parse( '#REDIRECT [[Scalar sequence]]' ) );
	}

	public function testIsCaseInsensitiveAndToleratesLeadingWhitespaceAndAColon(): void {
		$this->assertSame( 'Foo', RedirectTarget::parse( "  \t#redirect: [[Foo]]" ) );
	}

	public function testNormalizesUnderscoresAndKeepsASection(): void {
		$this->assertSame(
			'scalar_sequence#Definition',
			RedirectTarget::parse( '#REDIRECT [[scalar_sequence#Definition]]' )
		);
	}

	public function testIgnoresAPipedCaption(): void {
		$this->assertSame( 'ANN', RedirectTarget::parse( '#REDIRECT [[ANN|artificial neural network]]' ) );
	}

	public function testReturnsNullForTheEasySitelinkingDirectives(): void {
		$this->assertNull( RedirectTarget::parse( '#ITEMREDIRECT [[Foo]]' ) );
		$this->assertNull( RedirectTarget::parse( '#ALIASREDIRECT [[Foo]]' ) );
	}

	public function testReturnsNullForANonRedirect(): void {
		$this->assertNull( RedirectTarget::parse( 'A page mentioning #REDIRECT [[Foo]]' ) );
		$this->assertNull( RedirectTarget::parse( '' ) );
	}

	public function testSplitsPageAndFragment(): void {
		$this->assertSame( [ 'Foo', null ], RedirectTarget::split( 'Foo' ) );
		$this->assertSame( [ 'Foo', 'Bar' ], RedirectTarget::split( 'Foo#Bar' ) );
	}
}
