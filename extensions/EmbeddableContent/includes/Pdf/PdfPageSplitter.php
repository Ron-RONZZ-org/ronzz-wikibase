<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Pdf;

/**
 * Ghostscript-backed PDF page counting and range splitting for chunked
 * extraction. No MediaWiki dependency; the process runner is injectable so
 * the argument construction and page-count parsing are unit-testable.
 *
 * Large scanned PDFs exceed Tika's 5-minute per-request parse cap (HTTP
 * 422). Splitting a big PDF into page batches lets each batch complete well
 * inside the cap (and lets a failed batch be split further into halves).
 *
 * The optional `qpdf` backend (`pdfSplitTool = 'qpdf'`) copies the requested
 * page objects without a Ghostscript re-encode (`qpdf --empty --pages
 * <input> <from>-<to> -- <output>`), which is much faster on a large scan.
 * Ghostscript stays the default and the fallback: page counting always uses
 * Ghostscript, and a failed qpdf split retries with Ghostscript.
 *
 * @license GPL-2.0-or-later
 */
final class PdfPageSplitter {

	public const DEFAULT_BINARY = 'gs';
	public const DEFAULT_QPDF_BINARY = 'qpdf';

	/** Split via Ghostscript `-sDEVICE=pdfwrite` (default and fallback). */
	public const TOOL_GS = 'gs';

	/** Split via `qpdf` object copy (no re-encode; optional fast path). */
	public const TOOL_QPDF = 'qpdf';

	public const TOOLS = [ self::TOOL_GS, self::TOOL_QPDF ];

	/**
	 * @var callable(array<int,string>):array{code:int,stdout:string,stderr:string}
	 */
	private $runner;

	private string $binary;

	private string $tool;

	private string $qpdfBinary;

	public function __construct(
		string $binary = self::DEFAULT_BINARY,
		?callable $runner = null,
		string $tool = self::TOOL_GS,
		string $qpdfBinary = self::DEFAULT_QPDF_BINARY
	) {
		$this->binary = $binary !== '' ? $binary : self::DEFAULT_BINARY;
		$this->runner = $runner ?? [ self::class, 'runProcess' ];
		$this->tool = self::normalizeTool( $tool );
		$this->qpdfBinary = $qpdfBinary !== '' ? $qpdfBinary : self::DEFAULT_QPDF_BINARY;
	}

	/** The configured split tool; an unknown value falls back to Ghostscript. */
	public static function normalizeTool( string $tool ): string {
		$normalized = strtolower( trim( $tool ) );
		return in_array( $normalized, self::TOOLS, true ) ? $normalized : self::TOOL_GS;
	}

	/** The active split tool (`gs` or `qpdf`). */
	public function tool(): string {
		return $this->tool;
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
	 * `$outputPath`. True on success. A failed qpdf split retries with
	 * Ghostscript.
	 */
	public function split( string $pdfPath, int $from, int $to, string $outputPath ): bool {
		if ( $from < 1 || $to < $from || $outputPath === '' ) {
			return false;
		}
		if ( is_file( $outputPath ) ) {
			@unlink( $outputPath );
		}
		if ( $this->tool === self::TOOL_QPDF ) {
			$result = ( $this->runner )(
				self::qpdfSplitArgs( $this->qpdfBinary, $pdfPath, $from, $to, $outputPath )
			);
			if ( self::splitSucceeded( $result, $outputPath ) ) {
				return true;
			}
			if ( is_file( $outputPath ) ) {
				@unlink( $outputPath );
			}
		}
		$result = ( $this->runner )(
			self::gsSplitArgs( $this->binary, $pdfPath, $from, $to, $outputPath )
		);
		return self::splitSucceeded( $result, $outputPath );
	}

	/**
	 * Ghostscript `pdfwrite` page-range argv.
	 *
	 * @return array<int,string>
	 */
	public static function gsSplitArgs(
		string $binary,
		string $pdfPath,
		int $from,
		int $to,
		string $outputPath
	): array {
		return [
			$binary,
			'-q', '-dNOPAUSE', '-dBATCH',
			'-sDEVICE=pdfwrite',
			'-dFirstPage=' . $from,
			'-dLastPage=' . $to,
			'-sOutputFile=' . $outputPath,
			$pdfPath,
		];
	}

	/**
	 * qpdf object-copy page-range argv:
	 * `qpdf --empty --pages <input> <from>-<to> -- <output>`.
	 *
	 * @return array<int,string>
	 */
	public static function qpdfSplitArgs(
		string $binary,
		string $pdfPath,
		int $from,
		int $to,
		string $outputPath
	): array {
		return [
			$binary,
			'--empty',
			'--pages',
			$pdfPath,
			$from . '-' . $to,
			'--',
			$outputPath,
		];
	}

	/**
	 * @param array{code:int,stdout:string,stderr:string} $result
	 */
	private static function splitSucceeded( array $result, string $outputPath ): bool {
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
