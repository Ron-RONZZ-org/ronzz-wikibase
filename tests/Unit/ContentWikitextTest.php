<?php

declare( strict_types = 1 );

namespace Tests\Unit;

use EmbeddableContent\Content\ContentWikitext;
use PHPUnit\Framework\TestCase;

/**
 * Pure tests for the `{{#content:}}` wikitext assembly: the function expands
 * a content item into REGULAR WIKITEXT (no `.wb-embed` chrome) — math as a
 * display `$$…$$` span, code as a stock SyntaxHighlight tag, quotations as
 * their own wikitext.
 *
 * @covers \EmbeddableContent\Content\ContentWikitext
 * @license GPL-2.0-or-later
 */
final class ContentWikitextTest extends TestCase {

	public function testMathWrapsInDisplayDelimiters(): void {
		$this->assertSame( '$$E = mc^2$$', ContentWikitext::math( 'E = mc^2' ) );
	}

	public function testMathAppendsNoteAsOwnParagraph(): void {
		$this->assertSame(
			'$$x^2$$' . "\n\n" . 'where $x$ is a real number',
			ContentWikitext::math( 'x^2', '', 'where $x$ is a real number' )
		);
	}

	public function testMathPrependsPreContentNoteAsOwnParagraph(): void {
		$this->assertSame(
			'where $x$ is a real number' . "\n\n" . '$$x^2$$',
			ContentWikitext::math( 'x^2', 'where $x$ is a real number' )
		);
	}

	public function testMathRendersBothNotesAroundTheExpression(): void {
		$this->assertSame(
			'lead' . "\n\n" . '$$x^2$$' . "\n\n" . 'trail',
			ContentWikitext::math( 'x^2', 'lead', 'trail' )
		);
	}

	public function testMathIgnoresBlankNotes(): void {
		$this->assertSame( '$$x^2$$', ContentWikitext::math( 'x^2', "  \n  ", "  \n  " ) );
	}

	public function testMathFreeWikitextReturnsPayloadVerbatim(): void {
		$table = "{| class=\"wikitable\"\n|-\n! x !! y\n|-\n| 1 || 2\n|}";
		$this->assertSame( $table, ContentWikitext::math( $table, '', '', true ) );
	}

	public function testMathFreeWikitextKeepsAdjacentNotes(): void {
		$this->assertSame(
			'lead' . "\n\n" . 'a [[link]]' . "\n\n" . 'trail',
			ContentWikitext::math( 'a [[link]]', 'lead', 'trail', true )
		);
	}

	public function testQuotationReturnsWikitextUnchanged(): void {
		$this->assertSame(
			"''italic'' [[Main Page]]",
			ContentWikitext::quotation( "''italic'' [[Main Page]]" )
		);
	}

	public function testQuotationAppendsAttributionAsOwnParagraph(): void {
		$this->assertSame(
			"''Beloved''" . "\n\n" . "-Toni Morrison, ''[[Source:Beloved (Book)|Beloved]]''",
			ContentWikitext::quotation(
				"''Beloved''",
				"-Toni Morrison, ''[[Source:Beloved (Book)|Beloved]]''"
			)
		);
	}

	public function testQuotationIgnoresBlankAttribution(): void {
		$this->assertSame( 'plain', ContentWikitext::quotation( 'plain', "  \n " ) );
	}

	public function testQuotationAttributionJoinsAuthorsAndSources(): void {
		$this->assertSame(
			"-Toni Morrison, ''[[Source:Beloved (Book)|Beloved]]''",
			ContentWikitext::quotationAttribution(
				[ 'Toni Morrison' ],
				[ "''[[Source:Beloved (Book)|Beloved]]''" ]
			)
		);
	}

	public function testQuotationAttributionOmitsMissingParts(): void {
		$this->assertSame( "-''Beloved''", ContentWikitext::quotationAttribution( [], [ "''Beloved''" ] ) );
		$this->assertSame( '-Toni Morrison', ContentWikitext::quotationAttribution( [ 'Toni Morrison' ], [] ) );
	}

	public function testQuotationAttributionEmptyWhenBothEmpty(): void {
		$this->assertSame( '', ContentWikitext::quotationAttribution( [], [] ) );
		$this->assertSame( '', ContentWikitext::quotationAttribution( [ '' ], [ ' ' ] ) );
	}

	public function testQuotationTranslationsRendersOneBlockPerLanguage(): void {
		$out = ContentWikitext::quotationTranslations( [
			[ 'header' => 'fr translation:', 'text' => 'Le texte', 'notFound' => 'fr translation not found' ],
			[ 'header' => 'en translation:', 'text' => 'The text', 'notFound' => 'en translation not found' ],
		] );
		$this->assertSame(
			"'''fr translation:'''\n\nLe texte\n\n'''en translation:'''\n\nThe text",
			$out
		);
	}

	public function testQuotationTranslationsRendersNotFoundWhenTextIsNull(): void {
		$out = ContentWikitext::quotationTranslations( [
			[ 'header' => 'eo translation:', 'text' => null, 'notFound' => 'eo translation not found' ],
		] );
		$this->assertSame( "'''eo translation:'''\n\neo translation not found", $out );
	}

	public function testQuotationTranslationsEmptyInputIsEmpty(): void {
		$this->assertSame( '', ContentWikitext::quotationTranslations( [] ) );
	}

	public function testCodeUsesSyntaxHighlightTag(): void {
		$this->assertSame(
			'<syntaxhighlight lang="python">print(1)</syntaxhighlight>',
			ContentWikitext::code( 'print(1)', 'python' )
		);
	}

	public function testCodeEscapesTheLexerAttribute(): void {
		$out = ContentWikitext::code( 'x', '"><script>alert(1)</script>' );
		$this->assertStringNotContainsString( '<script>', $out );
	}

	public function testCodeFallsBackToPreWhenTheCodeCarriesAClosingTag(): void {
		// A literal `</syntaxhighlight>` in the body would truncate the tag;
		// the escaped <pre> keeps the content intact instead.
		$out = ContentWikitext::code( 'a</syntaxhighlight>b', 'text' );
		$this->assertStringStartsWith( '<pre>', $out );
		$this->assertStringContainsString( 'a&lt;/syntaxhighlight&gt;b', $out );
		$this->assertStringNotContainsString( '<syntaxhighlight', $out );
	}

	public function testCodeDefaultsEmptyLexerToText(): void {
		$this->assertStringContainsString( 'lang="text"', ContentWikitext::code( 'x', '   ' ) );
	}
}
