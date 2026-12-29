<?php

declare( strict_types = 1 );

namespace Tests\Unit\Spec;

use EmbeddableContent\Spec\SourceTextFormat;
use PHPUnit\Framework\TestCase;

/**
 * @covers \EmbeddableContent\Spec\SourceTextFormat
 * @license GPL-2.0-or-later
 */
final class SourceTextFormatTest extends TestCase {

	public function testTierOfEveryExtension(): void {
		$this->assertSame( 1, SourceTextFormat::tier( 'File:Notes.md' ) );
		$this->assertSame( 1, SourceTextFormat::tier( 'File:Notes.markdown' ) );
		$this->assertSame( 1, SourceTextFormat::tier( 'File:Notes.txt' ) );
		$this->assertSame( 1, SourceTextFormat::tier( 'File:Notes.tex' ) );
		$this->assertSame( 2, SourceTextFormat::tier( 'File:page.html' ) );
		$this->assertSame( 2, SourceTextFormat::tier( 'File:page.htm' ) );
		$this->assertSame( 2, SourceTextFormat::tier( 'File:page.xhtml' ) );
		$this->assertSame( 2, SourceTextFormat::tier( 'File:article.xml' ) );
		$this->assertSame( 2, SourceTextFormat::tier( 'File:book.epub' ) );
		$this->assertSame( 3, SourceTextFormat::tier( 'File:book.pdf' ) );
	}

	public function testTierIsCaseInsensitiveAndIgnoresTheNamespace(): void {
		$this->assertSame( 1, SourceTextFormat::tier( 'File:Notes.MD' ) );
		$this->assertSame( 2, SourceTextFormat::tier( 'File:Page.HTML' ) );
		$this->assertSame( 3, SourceTextFormat::tier( 'File:Book.PDF' ) );
		$this->assertSame( 'md', SourceTextFormat::extension( 'File:Notes.MD' ) );
	}

	public function testUnknownOrExtensionlessFilesHaveNoTier(): void {
		$this->assertNull( SourceTextFormat::tier( 'File:photo.jpg' ) );
		$this->assertNull( SourceTextFormat::tier( 'File:archive.tar.gz' ) );
		$this->assertNull( SourceTextFormat::tier( 'File:README' ) );
		$this->assertNull( SourceTextFormat::tier( '' ) );
		$this->assertNull( SourceTextFormat::tier( 'File:trailingdot.' ) );
		$this->assertSame( '', SourceTextFormat::extension( 'File:README' ) );
	}

	public function testMultiDotNameTakesTheLastExtension(): void {
		$this->assertSame( 'md', SourceTextFormat::extension( 'File:Chapter 1.v2.md' ) );
		$this->assertSame( 1, SourceTextFormat::tier( 'File:Chapter 1.v2.md' ) );
	}

	public function testChoosePrefersTheBestTierThenDocumentOrder(): void {
		$names = [ 'File:book.pdf', 'File:page.html', 'File:notes.md', 'File:other.txt' ];
		$this->assertSame( 2, SourceTextFormat::choose( $names ) );
		// A second native file is never chosen over the first.
		$this->assertSame( 0, SourceTextFormat::choose( [ 'File:a.md', 'File:b.txt' ] ) );
		// No native text: the convertible file wins over the PDF.
		$this->assertSame( 1, SourceTextFormat::choose( [ 'File:a.pdf', 'File:b.epub' ] ) );
		// A lone PDF is still a candidate (tier 3).
		$this->assertSame( 1, SourceTextFormat::choose( [ 'File:a.jpg', 'File:b.pdf' ] ) );
		// No text-bearing file at all.
		$this->assertNull( SourceTextFormat::choose( [ 'File:a.jpg', 'File:b.mp3' ] ) );
		$this->assertNull( SourceTextFormat::choose( [] ) );
	}

	public function testChooseSkipsUnrelatedFiles(): void {
		$this->assertSame(
			2,
			SourceTextFormat::choose( [ 'File:photo.jpg', 'File:sound.mp3', 'File:article.xml' ] )
		);
	}
}
