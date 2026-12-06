<?php

declare( strict_types = 1 );

namespace Tests\Unit\Spec;

use EmbeddableContent\Spec\RedirectDirective;
use PHPUnit\Framework\TestCase;

/**
 * The #ITEMREDIRECT / #ALIASREDIRECT grammar and the #REDIRECT rewrite.
 *
 * @license GPL-2.0-or-later
 */
final class RedirectDirectiveTest extends TestCase {

	public function testParsesAnItemDirective(): void {
		$this->assertSame(
			[ 'kind' => RedirectDirective::ITEM, 'target' => 'stiffness' ],
			RedirectDirective::parse( '#ITEMREDIRECT [[stiffness]]' )
		);
	}

	public function testParsesAnAliasDirective(): void {
		$this->assertSame(
			[ 'kind' => RedirectDirective::ALIAS, 'target' => 'Artificial neural network' ],
			RedirectDirective::parse( '#ALIASREDIRECT [[Artificial neural network]]' )
		);
	}

	public function testIsCaseInsensitiveAndToleratesLeadingWhitespaceAndAColon(): void {
		$this->assertSame(
			[ 'kind' => RedirectDirective::ITEM, 'target' => 'Foo' ],
			RedirectDirective::parse( "  \t#itemredirect: [[Foo]]" )
		);
	}

	public function testKeepsASectionInTheTargetButNormalizesUnderscores(): void {
		$this->assertSame(
			[ 'kind' => RedirectDirective::ITEM, 'target' => 'stiffness#Compliance' ],
			RedirectDirective::parse( '#ITEMREDIRECT [[stiffness#Compliance]]' )
		);
	}

	public function testIgnoresAPipedCaption(): void {
		$this->assertSame(
			[ 'kind' => RedirectDirective::ALIAS, 'target' => 'ANN' ],
			RedirectDirective::parse( '#ALIASREDIRECT [[ANN|artificial neural network]]' )
		);
	}

	public function testReturnsNullForANonDirective(): void {
		$this->assertNull( RedirectDirective::parse( '#REDIRECT [[Foo]]' ) );
		$this->assertNull( RedirectDirective::parse( 'A page mentioning #ITEMREDIRECT [[Foo]]' ) );
	}

	public function testReturnsNullForAnEmptyTarget(): void {
		$this->assertNull( RedirectDirective::parse( '#ITEMREDIRECT [[ ]]' ) );
	}

	public function testToRedirectReplacesOnlyTheDirectiveAndKeepsTheRest(): void {
		$text = "#ITEMREDIRECT [[Target]]\n\nSome trailing note.\n";
		$this->assertSame(
			"#REDIRECT [[Target]]\n\nSome trailing note.\n",
			RedirectDirective::toRedirect( $text, 'Target' )
		);
	}

	public function testToRedirectReturnsNullWhenTheDirectiveIsGone(): void {
		$this->assertNull( RedirectDirective::toRedirect( '#REDIRECT [[Target]]', 'Target' ) );
	}
}
