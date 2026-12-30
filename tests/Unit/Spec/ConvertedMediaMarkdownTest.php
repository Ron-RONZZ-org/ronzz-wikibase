<?php

declare( strict_types = 1 );

namespace Tests\Unit\Spec;

use LibreScienceTools\Spec\ConvertedMediaMarkdown;
use PHPUnit\Framework\TestCase;

/**
 * @covers \LibreScienceTools\Spec\ConvertedMediaMarkdown
 * @license GPL-2.0-or-later
 */
final class ConvertedMediaMarkdownTest extends TestCase {

	public function testScanReadsARawHtmlFigureBlockAsOneMatch(): void {
		$markdown = "# Chapter\n\nIntro.\n\n"
			. "<figure>\n<img src=\"/tmp/media/images/fig1.png\" alt=\"a red square\" />\n"
			. "<figcaption>Figure 1.1: A red square</figcaption>\n</figure>\n\nAfter.\n";
		$matches = ConvertedMediaMarkdown::scan( $markdown );
		$this->assertCount( 1, $matches );
		$this->assertTrue( $matches[0]['wholeBlock'] );
		$this->assertSame( '/tmp/media/images/fig1.png', $matches[0]['src'] );
		$this->assertSame( 'Figure 1.1: A red square', $matches[0]['caption'] );
		$this->assertSame( 'a red square', $matches[0]['alt'] );
		$this->assertSame( 'figure', $matches[0]['kind'] );
	}

	public function testScanReadsATableCaptionAsTable(): void {
		$markdown = '<figure><img src="t.png" alt=""/><figcaption>Table 2.1: Results</figcaption></figure>';
		$matches = ConvertedMediaMarkdown::scan( $markdown );
		$this->assertCount( 1, $matches );
		$this->assertSame( 'table', $matches[0]['kind'] );
		$this->assertSame( 'Table 2.1: Results', $matches[0]['caption'] );
	}

	public function testScanReadsMarkdownAndStandaloneImages(): void {
		$markdown = "Text\n\n![Figure 3: A plot](images/plot.png)\n\n"
			. '<p><img src="images/photo.jpg" alt="A photo"/></p>' . "\n";
		$matches = ConvertedMediaMarkdown::scan( $markdown );
		$this->assertCount( 2, $matches );
		$this->assertSame( 'images/plot.png', $matches[0]['src'] );
		$this->assertSame( 'Figure 3: A plot', $matches[0]['caption'] );
		$this->assertFalse( $matches[0]['wholeBlock'] );
		$this->assertSame( 'images/photo.jpg', $matches[1]['src'] );
		$this->assertSame( 'A photo', $matches[1]['alt'] );
	}

	public function testScanSkipsImagesWithoutASource(): void {
		$this->assertSame( [], ConvertedMediaMarkdown::scan( '<figure><figcaption>No image</figcaption></figure>' ) );
		$this->assertSame( [], ConvertedMediaMarkdown::scan( "No media here.\n" ) );
	}

	public function testRewriteReplacesSelectedSpansAndKeepsTheRest(): void {
		$markdown = "Before\n\n<figure>\n<img src=\"a.png\" alt=\"cap\" />\n"
			. "<figcaption>Figure 1: Cap</figcaption>\n</figure>\n\nAfter\n";
		$matches = ConvertedMediaMarkdown::scan( $markdown );
		$result = ConvertedMediaMarkdown::rewrite(
			$markdown,
			$matches,
			[ 0 => '![Figure 1: Cap](media/fig-1)' ]
		);
		$this->assertStringContainsString( "Before\n\n![Figure 1: Cap](media/fig-1)\n\nAfter\n", $result );
		$this->assertStringNotContainsString( '<figure>', $result );
	}

	public function testRewriteKeepsAPositionWithoutAToken(): void {
		$markdown = "![Figure 1](a.png)\n";
		$matches = ConvertedMediaMarkdown::scan( $markdown );
		$result = ConvertedMediaMarkdown::rewrite( $markdown, $matches, [ 0 => null ] );
		$this->assertSame( $markdown, $result );
	}

	public function testPlainTextStripsTagsAndEntities(): void {
		$this->assertSame(
			'Figure 1.1: A & B',
			ConvertedMediaMarkdown::plainText( "  <em>Figure</em> 1.1:\n A &amp; B " )
		);
	}

	public function testKindForTable(): void {
		$this->assertSame( 'table', ConvertedMediaMarkdown::kindFor( 'TABLE 1: Values' ) );
		$this->assertSame( 'figure', ConvertedMediaMarkdown::kindFor( 'Figure 1: Values' ) );
		$this->assertSame( 'table', ConvertedMediaMarkdown::kindFor( '', 'Table 2' ) );
	}
}
