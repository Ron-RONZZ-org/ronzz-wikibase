<?php

declare( strict_types = 1 );

namespace Tests\Unit\Spec;

use LibreScienceTools\Spec\AbstractSection;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the `== Abstract ==` wikitext section helpers used by the
 * abstract backfill script.
 *
 * @covers \LibreScienceTools\Spec\AbstractSection
 * @license GPL-2.0-or-later
 */
final class AbstractSectionTest extends TestCase {

	private const PAGE = "{{ScholarlyArticle}}\n\n== Abstract ==\n\nThe abstract text.\n\n== Key words ==\n\nalpha, beta\n";

	public function testExtractsTheAbstractProse(): void {
		$this->assertSame( 'The abstract text.', AbstractSection::extract( self::PAGE ) );
	}

	public function testNoSectionAndEmptySectionReturnNull(): void {
		$this->assertNull( AbstractSection::extract( "{{Book}}\n\n== Summary ==\n\nText.\n" ) );
		$this->assertNull( AbstractSection::extract( "{{ScholarlyArticle}}\n\n== Abstract ==\n\n== Key words ==\n" ) );
	}

	public function testParserCallIsRecognised(): void {
		$page = "{{ScholarlyArticle}}\n\n== Abstract ==\n\n{{#source-abstract:}}\n";
		$this->assertSame( '{{#source-abstract:}}', AbstractSection::extract( $page ) );
		$this->assertTrue( AbstractSection::isParserCall( AbstractSection::extract( $page ) ) );
		$this->assertFalse( AbstractSection::isParserCall( 'The abstract text.' ) );
	}

	public function testReplaceBodyKeepsTheHeadingAndTheRestOfThePage(): void {
		$rewritten = AbstractSection::replaceBody( self::PAGE );
		$this->assertStringContainsString( "== Abstract ==\n\n{{#source-abstract:}}\n", $rewritten );
		$this->assertStringContainsString( "== Key words ==\n\nalpha, beta", $rewritten );
		$this->assertStringNotContainsString( 'The abstract text.', $rewritten );
		$this->assertNull( AbstractSection::replaceBody( "{{Book}}\n\n== Summary ==\n" ) );
	}

	public function testCaseInsensitiveHeading(): void {
		$page = "{{ScholarlyArticle}}\n\n== ABSTRACT ==\n\nProse.\n";
		$this->assertSame( 'Prose.', AbstractSection::extract( $page ) );
	}
}
