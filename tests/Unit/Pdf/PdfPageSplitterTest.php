<?php

declare( strict_types = 1 );

namespace Tests\Unit\Pdf;

use LibreScienceTools\Pdf\PdfPageSplitter;
use PHPUnit\Framework\TestCase;

/**
 * @covers \LibreScienceTools\Pdf\PdfPageSplitter
 * @license GPL-2.0-or-later
 */
final class PdfPageSplitterTest extends TestCase {

	public function testPageCountParsesGhostscriptOutputAndEscapesPath(): void {
		$seen = [];
		$splitter = new PdfPageSplitter( 'gs', static function ( array $args ) use ( &$seen ): array {
			$seen[] = $args;
			return [ 'code' => 0, 'stdout' => "536\n", 'stderr' => '' ];
		} );
		$pdf = self::makeFile();
		try {
			$this->assertSame( 536, $splitter->pageCount( $pdf ) );
			$this->assertSame( 'gs', $seen[0][0] );
			$this->assertContains( '-dNODISPLAY', $seen[0] );
			$postscript = $seen[0][5];
			$this->assertStringStartsWith( '(', $postscript );
			$this->assertStringEndsWith( ') (r) file runpdfbegin pdfpagecount = quit', $postscript );
		} finally {
			@unlink( $pdf );
		}
	}

	public function testPageCountReturnsNullWhenGhostscriptUnavailable(): void {
		$splitter = new PdfPageSplitter( 'gs', static function (): array {
			return [ 'code' => 127, 'stdout' => '', 'stderr' => 'not found' ];
		} );
		$pdf = self::makeFile();
		try {
			$this->assertNull( $splitter->pageCount( $pdf ) );
		} finally {
			@unlink( $pdf );
		}
	}

	public function testSplitBuildsPageRangeArgumentsAndChecksOutput(): void {
		$args = null;
		$out = tempnam( sys_get_temp_dir(), 'wbsplit' );
		$splitter = new PdfPageSplitter( 'gs', static function ( array $a ) use ( &$args, $out ): array {
			$args = $a;
			// The real ghostscript writes the output file; emulate it.
			file_put_contents( $out, '%PDF-chunk' );
			return [ 'code' => 0, 'stdout' => '', 'stderr' => '' ];
		} );
		$pdf = self::makeFile();
		try {
			$this->assertTrue( $splitter->split( $pdf, 26, 50, $out ) );
			$this->assertContains( '-dFirstPage=26', $args );
			$this->assertContains( '-dLastPage=50', $args );
			$this->assertContains( '-sOutputFile=' . $out, $args );
			$this->assertSame( $pdf, $args[ count( $args ) - 1 ] );
		} finally {
			@unlink( $pdf );
			@unlink( $out );
		}
	}

	public function testEscapePostScriptString(): void {
		$this->assertSame(
			'/a/\\(Book\\)\\\\x.pdf',
			PdfPageSplitter::escapePostScriptString( '/a/(Book)\\x.pdf' )
		);
	}

	private static function makeFile(): string {
		$pdf = tempnam( sys_get_temp_dir(), 'wbpdftest' );
		file_put_contents( $pdf, '%PDF-1.4' );
		return $pdf;
	}
}
