<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Tests\Unit\LlmContext;

use LibreScienceTools\LlmContext\PageExpansion;
use PHPUnit\Framework\TestCase;

/**
 * @covers \LibreScienceTools\LlmContext\PageExpansion
 * @license GPL-2.0-or-later
 */
final class PageExpansionTest extends TestCase {

	public function testRefBodiesArePreprocessedRecursively(): void {
		$warnings = [];
		$out = PageExpansion::complete(
			'Lead <ref name="a">{{cite:Q1}}</ref>.',
			false,
			null,
			static fn ( string $inner ): string => str_replace( '{{cite:Q1}}', 'CITATION', $inner ),
			static function ( string $error ) use ( &$warnings ): void {
				$warnings[] = $error;
			}
		);
		$this->assertSame( 'Lead <ref name="a">CITATION</ref>.', $out );
		$this->assertSame( [], $warnings );
	}

	public function testFailedRefExpansionKeepsTheOriginalBodyAndWarns(): void {
		$warnings = [];
		$out = PageExpansion::complete(
			'<ref>{{boom}}</ref>',
			false,
			null,
			static function (): string {
				throw new \RuntimeException( 'parser blew up' );
			},
			static function ( string $error ) use ( &$warnings ): void {
				$warnings[] = $error;
			}
		);
		$this->assertSame( '<ref>{{boom}}</ref>', $out );
		$this->assertSame( [ 'parser blew up' ], $warnings );
	}

	public function testSourceCitationIsPrependedOnlyForSourcePages(): void {
		$noRefs = static fn ( string $inner ): string => $inner;
		$noWarn = static function (): void {
		};
		$source = PageExpansion::complete( 'Body', true, 'Author (2020).', $noRefs, $noWarn );
		$this->assertSame( "Author (2020).\n\nBody", $source );
		$plain = PageExpansion::complete( 'Body', false, 'Author (2020).', $noRefs, $noWarn );
		$this->assertSame( 'Body', $plain );
	}
}
