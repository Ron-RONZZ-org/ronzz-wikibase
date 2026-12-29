<?php

declare( strict_types = 1 );

namespace Tests\Unit\Pdf;

use EmbeddableContent\Pdf\PdfPageSplitter;
use PHPUnit\Framework\TestCase;

/**
 * @covers \EmbeddableContent\Pdf\PdfPageSplitter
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

	public function testQpdfSplitBuildsObjectCopyArguments(): void {
		$this->assertSame(
			[ 'qpdf', '--empty', '--pages', '/in/Book.pdf', '26-50', '--', '/out/chunk.pdf' ],
			PdfPageSplitter::qpdfSplitArgs( 'qpdf', '/in/Book.pdf', 26, 50, '/out/chunk.pdf' )
		);
		$this->assertSame(
			[
				'gs',
				'-q', '-dNOPAUSE', '-dBATCH',
				'-sDEVICE=pdfwrite',
				'-dFirstPage=1',
				'-dLastPage=25',
				'-sOutputFile=/out/chunk.pdf',
				'/in/Book.pdf',
			],
			PdfPageSplitter::gsSplitArgs( 'gs', '/in/Book.pdf', 1, 25, '/out/chunk.pdf' )
		);
	}

	public function testQpdfSplitRunsQpdfAndFallsBackToGhostscript(): void {
		$calls = [];
		$out = tempnam( sys_get_temp_dir(), 'wbsplit' );
		$splitter = new PdfPageSplitter(
			'gs',
			static function ( array $a ) use ( &$calls, $out ): array {
				$calls[] = $a;
				if ( $a[0] === 'qpdf' ) {
					return [ 'code' => 2, 'stdout' => '', 'stderr' => 'qpdf failed' ];
				}
				file_put_contents( $out, '%PDF-chunk' );
				return [ 'code' => 0, 'stdout' => '', 'stderr' => '' ];
			},
			PdfPageSplitter::TOOL_QPDF
		);
		$pdf = self::makeFile();
		try {
			$this->assertSame( PdfPageSplitter::TOOL_QPDF, $splitter->tool() );
			$this->assertTrue( $splitter->split( $pdf, 26, 50, $out ) );
			$this->assertCount( 2, $calls );
			$this->assertSame(
				[ 'qpdf', '--empty', '--pages', $pdf, '26-50', '--', $out ],
				$calls[0]
			);
			$this->assertSame( 'gs', $calls[1][0] );
			$this->assertContains( '-dFirstPage=26', $calls[1] );
		} finally {
			@unlink( $pdf );
			@unlink( $out );
		}
	}

	public function testQpdfSplitSuccessDoesNotInvokeGhostscript(): void {
		$calls = [];
		$out = tempnam( sys_get_temp_dir(), 'wbsplit' );
		$splitter = new PdfPageSplitter(
			'gs',
			static function ( array $a ) use ( &$calls, $out ): array {
				$calls[] = $a;
				file_put_contents( $out, '%PDF-chunk' );
				return [ 'code' => 0, 'stdout' => '', 'stderr' => '' ];
			},
			PdfPageSplitter::TOOL_QPDF
		);
		$pdf = self::makeFile();
		try {
			$this->assertTrue( $splitter->split( $pdf, 1, 25, $out ) );
			$this->assertCount( 1, $calls );
			$this->assertSame( 'qpdf', $calls[0][0] );
		} finally {
			@unlink( $pdf );
			@unlink( $out );
		}
	}

	public function testNormalizeToolKeepsOnlyKnownTools(): void {
		$this->assertSame( 'gs', PdfPageSplitter::normalizeTool( 'gs' ) );
		$this->assertSame( 'qpdf', PdfPageSplitter::normalizeTool( ' QPDF ' ) );
		$this->assertSame( 'gs', PdfPageSplitter::normalizeTool( 'mutool' ) );
		$this->assertSame( 'gs', PdfPageSplitter::normalizeTool( '' ) );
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
