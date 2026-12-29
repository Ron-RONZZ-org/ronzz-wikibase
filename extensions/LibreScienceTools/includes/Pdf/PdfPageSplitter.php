<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Pdf;

/**
 * Ghostscript-backed PDF page counting and range splitting for chunked
 * extraction. No MediaWiki dependency; the process runner is injectable so
 * the argument construction and page-count parsing are unit-testable.
 *
 * Large scanned PDFs exceed Tika's 5-minute per-request parse cap (HTTP
 * 422). Splitting a big PDF into page batches lets each batch complete well
 * inside the cap (and lets a failed batch be split further into halves).
 *
 * @license GPL-2.0-or-later
 */
final class PdfPageSplitter {

	public const DEFAULT_BINARY = 'gs';

	/**
	 * @var callable(array<int,string>):array{code:int,stdout:string,stderr:string}
	 */
	private $runner;

	private string $binary;

	public function __construct(
		string $binary = self::DEFAULT_BINARY,
		?callable $runner = null
	) {
		$this->binary = $binary !== '' ? $binary : self::DEFAULT_BINARY;
		$this->runner = $runner ?? [ self::class, 'runProcess' ];
	}

	/**
	 * The PDF's physical page count, or null when Ghostscript is unavailable
	 * or cannot read the PDF.
	 */
	public function pageCount( string $pdfPath ): ?int {
		if ( !is_file( $pdfPath ) || !is_readable( $pdfPath ) ) {
			return null;
		}
		$ps = '(' . self::escapePostScriptString( $pdfPath ) . ') (r) file runpdfbegin pdfpagecount = quit';
		$result = ( $this->runner )( [
			$this->binary, '-q', '-dNODISPLAY', '-dNOSAFER', '-c', $ps,
		] );
		if ( $result['code'] !== 0 ) {
			return null;
		}
		if ( preg_match( '/(\d+)\s*$/', trim( $result['stdout'] ), $m ) !== 1 ) {
			return null;
		}
		$count = (int)$m[1];
		return $count > 0 ? $count : null;
	}

	/**
	 * Split `$from`–`$to` (1-based, inclusive) of `$pdfPath` into
	 * `$outputPath`. True on success.
	 */
	public function split( string $pdfPath, int $from, int $to, string $outputPath ): bool {
		if ( $from < 1 || $to < $from || $outputPath === '' ) {
			return false;
		}
		if ( is_file( $outputPath ) ) {
			@unlink( $outputPath );
		}
		$result = ( $this->runner )( [
			$this->binary,
			'-q', '-dNOPAUSE', '-dBATCH',
			'-sDEVICE=pdfwrite',
			'-dFirstPage=' . $from,
			'-dLastPage=' . $to,
			'-sOutputFile=' . $outputPath,
			$pdfPath,
		] );
		return $result['code'] === 0
			&& is_file( $outputPath )
			&& filesize( $outputPath ) > 0;
	}

	/** Escape a path for a PostScript `(string)` literal. */
	public static function escapePostScriptString( string $value ): string {
		return strtr( $value, [ '\\' => '\\\\', '(' => '\\(', ')' => '\\)' ] );
	}

	/**
	 * Default process runner: proc_open with an argument array (no shell
	 * interpolation).
	 *
	 * @param array<int,string> $command
	 * @return array{code:int,stdout:string,stderr:string}
	 */
	public static function runProcess( array $command ): array {
		$descriptors = [
			0 => [ 'pipe', 'r' ],
			1 => [ 'pipe', 'w' ],
			2 => [ 'pipe', 'w' ],
		];
		$proc = @proc_open( $command, $descriptors, $pipes );
		if ( !is_resource( $proc ) ) {
			return [ 'code' => 127, 'stdout' => '', 'stderr' => 'process could not start' ];
		}
		fclose( $pipes[0] );
		$stdout = stream_get_contents( $pipes[1] );
		$stderr = stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$code = proc_close( $proc );
		return [
			'code' => $code,
			'stdout' => is_string( $stdout ) ? $stdout : '',
			'stderr' => is_string( $stderr ) ? $stderr : '',
		];
	}
}
