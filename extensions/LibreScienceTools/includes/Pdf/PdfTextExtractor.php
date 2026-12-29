<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Pdf;

use DataValues\StringValue;
use LibreScienceTools\Content\PayloadCodec;
use LibreScienceTools\LibreScienceToolsConfig;
use LibreScienceTools\Flow\StatementGuidAssigner;
use LibreScienceTools\PropertyIdFactory;
use LibreScienceTools\Spec\AccessEntries;
use LibreScienceTools\Spec\InternalFile;
use LibreScienceTools\Spec\SparqlRunner;
use MediaWiki\FileRepo\FileRepo;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use Wikibase\DataModel\Entity\EntityIdValue;
use Wikibase\DataModel\Entity\Item;
use Wikibase\DataModel\Entity\ItemId;
use Wikibase\DataModel\Services\Statement\GuidGenerator;
use Wikibase\DataModel\Snak\PropertyValueSnak;
use Wikibase\Repo\WikibaseRepo;

/**
 * PDF → Markdown extraction, storage and Source linking.
 *
 * The extractor:
 *  1. calls Apache Tika (host loopback) for the PDF's Markdown text;
 *  2. uploads/replaces the deterministic companion File
 *     `<name>.extracted.md` with the same internal-use marker as the PDF;
 *  3. creates/reuses the companion File item (instance of access file + file
 *     URL + sitelink);
 *  4. attaches the `extracted text` qualifier to every Source item that links
 *     the PDF's access-file item (explicit `$sourceItemId` or a WDQS reverse
 *     lookup).
 *
 * Best-effort at the Source-link step (WDQS may be stale); the File-level
 * extraction is the durable result and `Special:SourceText`/the API can read
 * it without a Source link.
 *
 * @license GPL-2.0-or-later
 */
final class PdfTextExtractor {

	/** The companion file's suffix. */
	public const SUFFIX = '.extracted.txt';

	/**
	 * The deterministic companion File title for a PDF.
	 */
	public static function extractedTitle( Title $pdfTitle ): ?Title {
		if ( $pdfTitle->getNamespace() !== NS_FILE ) {
			return null;
		}
		$base = (string)preg_replace( '/\.[^.]+$/', '', $pdfTitle->getText() );
		if ( $base === '' ) {
			return null;
		}
		return Title::makeTitleSafe( NS_FILE, $base . self::SUFFIX );
	}

	/**
	 * Whether a File page is a PDF that can be extracted.
	 */
	public static function isPdf( Title $title ): bool {
		if ( $title->getNamespace() !== NS_FILE ) {
			return false;
		}
		$file = MediaWikiServices::getInstance()->getRepoGroup()->findFile( $title );
		if ( $file === false || !$file->exists() ) {
			return false;
		}
		return $file->getMimeType() === 'application/pdf'
			|| strtolower( (string)$file->getExtension() ) === 'pdf';
	}

	/**
	 * Whether a PDF has a companion extraction File page (any format).
	 */
	public static function hasExtraction( Title $pdfTitle ): bool {
		$mdTitle = self::extractedTitle( $pdfTitle );
		return $mdTitle !== null && $mdTitle->exists();
	}

	/**
	 * Whether the companion extraction is missing or older than the PDF.
	 */
	public static function needsExtraction( Title $pdfTitle ): bool {
		$mdTitle = self::extractedTitle( $pdfTitle );
		if ( $mdTitle === null || !$mdTitle->exists() ) {
			return true;
		}
		$pdf = MediaWikiServices::getInstance()->getRepoGroup()->findFile( $pdfTitle );
		$md = MediaWikiServices::getInstance()->getRepoGroup()->findFile( $mdTitle );
		if ( $pdf === false || $md === false ) {
			return true;
		}
		if ( $md->getTimestamp() < $pdf->getTimestamp() ) {
			return true;
		}
		// A companion without page markers is an old-format extraction that
		// cannot serve page ranges: re-extract it.
		$path = $md->getLocalRefPath();
		if ( $path === false || !is_file( $path ) ) {
			return true;
		}
		$text = file_get_contents( $path );
		return $text === false || !PageDelimitedMarkdown::hasPageMarkers( $text );
	}

	/**
	 * Extract one PDF. Returns a result array; never throws for a normal
	 * extraction failure (the caller logs it).
	 *
	 * Small PDFs (or when Ghostscript is unavailable) are extracted in one
	 * Tika request. Large PDFs (> pdfChunkPages physical pages) are extracted
	 * one page batch per call with resumable state in the temp directory: a
	 * call returns `status: progress` until the last batch, then uploads and
	 * links the companion and returns `ok`. The job runner loops batches
	 * within its time budget and enqueues a continuation.
	 *
	 * `$deadline` is an optional wall-clock deadline (`microtime( true )`
	 * based): the chunked path checks it before every split, after every
	 * Tika call and before recursing into halves, clamps each Tika request
	 * to the remaining budget, and on expiry returns `status: progress`
	 * with the state unchanged (never `error`) so the next run resumes.
	 *
	 * A PDF above `pdfExtractMaxPages` (when > 0) is skipped as too large
	 * for automatic extraction; `$force` still attempts it.
	 *
	 * @return array{status:string,message:string,chars:int,partial:bool,page?:int,total?:int}
	 */
	public static function extract(
		Title $pdfTitle,
		User $user,
		?string $sourceItemId = null,
		bool $force = false,
		?float $deadline = null
	): array {
		if ( !self::isPdf( $pdfTitle ) ) {
			return self::result( 'skip', 'not a PDF File page' );
		}
		if ( !$force && !self::needsExtraction( $pdfTitle ) ) {
			return self::result( 'skip', 'extraction is current' );
		}
		$pdfFile = MediaWikiServices::getInstance()->getRepoGroup()->findFile( $pdfTitle );
		if ( $pdfFile === false ) {
			return self::result( 'error', 'PDF file not found' );
		}
		$path = $pdfFile->getLocalRefPath();
		if ( $path === false || !is_file( $path ) ) {
			return self::result( 'error', 'PDF bytes are not locally readable' );
		}
		$config = MediaWikiServices::getInstance()->get( 'LibreScienceTools.Config' );
		if ( !$config instanceof LibreScienceToolsConfig ) {
			return self::result( 'error', 'extension config unavailable' );
		}

		$splitter = new PdfPageSplitter(
			$config->pdfGsBinary(), null, $config->pdfSplitTool()
		);
		$totalPages = $splitter->pageCount( $path );
		if ( $totalPages !== null ) {
			$tooLarge = self::exceedsAutoExtractionLimit(
				$pdfTitle, $pdfFile, $path, $totalPages, $config->pdfExtractMaxPages(), $force
			);
			if ( $tooLarge !== null ) {
				wfLogWarning( 'PdfTextExtractor: ' . $pdfTitle->getPrefixedText() . ': ' . $tooLarge );
				return self::result( 'skip', $tooLarge );
			}
		}
		if ( $totalPages === null || $totalPages <= $config->pdfChunkPages() ) {
			return self::extractOneShot( $pdfTitle, $user, $sourceItemId, $config, $path, $deadline );
		}
		return self::extractChunked(
			$pdfTitle, $user, $sourceItemId, $force, $pdfFile, $path, $config, $splitter, $totalPages,
			$deadline
		);
	}

	/**
	 * The "too large for automatic extraction" message when the PDF exceeds
	 * the `pdfExtractMaxPages` limit, or null when extraction may run. A
	 * forced extraction that already started (chunk state advanced past page
	 * 1) is allowed to finish across job runs.
	 */
	private static function exceedsAutoExtractionLimit(
		Title $pdfTitle,
		\MediaWiki\FileRepo\File\File $pdfFile,
		string $path,
		int $totalPages,
		int $maxPages,
		bool $force
	): ?string {
		if ( $maxPages <= 0 || $totalPages <= $maxPages || $force ) {
			return null;
		}
		if ( self::extractionInProgress( $pdfTitle, $pdfFile, $path, $totalPages ) ) {
			return null;
		}
		return "too large for automatic extraction ({$totalPages} pages > limit)";
	}

	/** The per-PDF chunk state key (identifier, timestamp and size). */
	private static function stateKey(
		Title $pdfTitle,
		\MediaWiki\FileRepo\File\File $pdfFile,
		string $path
	): string {
		return sha1(
			$pdfTitle->getPrefixedText() . '|' . $pdfFile->getTimestamp()
			. '|' . (int)@filesize( $path )
		);
	}

	/** Whether a valid chunk state for this PDF has batches left. */
	private static function extractionInProgress(
		Title $pdfTitle,
		\MediaWiki\FileRepo\File\File $pdfFile,
		string $path,
		int $totalPages
	): bool {
		$jsonPath = self::chunkStateDir() . '/' . self::stateKey( $pdfTitle, $pdfFile, $path ) . '.json';
		if ( !is_file( $jsonPath ) ) {
			return false;
		}
		$raw = file_get_contents( $jsonPath );
		$state = is_string( $raw ) ? json_decode( $raw, true ) : null;
		return PdfChunkState::isValid( $state, $totalPages )
			&& (int)$state['nextPage'] > 1;
	}

	/**
	 * @return array{status:string,message:string,chars:int,partial:bool}
	 */
	private static function extractOneShot(
		Title $pdfTitle,
		User $user,
		?string $sourceItemId,
		LibreScienceToolsConfig $config,
		string $path,
		?float $deadline = null
	): array {
		try {
			$tika = new TikaClient( $config->pdfTikaEndpoint(), $config->pdfTikaTimeout() );
			// The single request may not outlive the remaining worker budget.
			$extracted = $tika->extractPaginatedMarkdown(
				$path,
				TikaClient::OCR_AUTO,
				ExtractionBudget::clampTimeout( $tika->timeout(), $deadline )
			);
		} catch ( TikaException $e ) {
			return self::result( 'error', $e->getMessage() );
		}
		$markdown = trim( $extracted['markdown'] );
		if ( $markdown === '' ) {
			return self::result( 'error', 'Tika returned no text' );
		}
		return self::finishExtraction(
			$pdfTitle, $user, $sourceItemId, $config, $markdown, $extracted['partial']
		);
	}

	/**
	 * @return array{status:string,message:string,chars:int,partial:bool,page?:int,total?:int}
	 */
	private static function finishExtraction(
		Title $pdfTitle,
		User $user,
		?string $sourceItemId,
		LibreScienceToolsConfig $config,
		string $markdown,
		bool $partial
	): array {
		$mdTitle = self::extractedTitle( $pdfTitle );
		if ( $mdTitle === null ) {
			return self::result( 'error', 'could not derive the companion file title' );
		}
		$uploadError = self::uploadMarkdown( $mdTitle, $markdown, $pdfTitle, $partial, $user );
		if ( $uploadError !== null ) {
			return self::result( 'error', $uploadError );
		}
		$extractedItemId = self::ensureFileItem( $config, $mdTitle, $pdfTitle, $user );
		$linkError = $extractedItemId !== null
			? self::linkSources( $config, $pdfTitle, $extractedItemId, $sourceItemId, $user )
			: 'companion File item could not be created';
		return [
			'status' => 'ok',
			'message' => $linkError ?? 'extracted and linked',
			'chars' => mb_strlen( $markdown ),
			'partial' => $partial,
		];
	}

	/**
	 * @return array{status:string,message:string,chars:int,partial:bool,page?:int,total?:int}
	 */
	private static function extractChunked(
		Title $pdfTitle,
		User $user,
		?string $sourceItemId,
		bool $force,
		\MediaWiki\FileRepo\File\File $pdfFile,
		string $path,
		LibreScienceToolsConfig $config,
		PdfPageSplitter $splitter,
		int $totalPages,
		?float $deadline = null
	): array {
		$stateDir = self::chunkStateDir();
		if ( !is_dir( $stateDir ) && !@mkdir( $stateDir, 0700, true ) && !is_dir( $stateDir ) ) {
			return self::result( 'error', 'could not create the extraction state directory' );
		}
		$key = self::stateKey( $pdfTitle, $pdfFile, $path );
		$jsonPath = $stateDir . '/' . $key . '.json';
		$mdPath = $stateDir . '/' . $key . '.md';
		$lockPath = $stateDir . '/' . $key . '.lock';
		$lock = @fopen( $lockPath, 'c' );
		if ( $lock === false ) {
			return self::result( 'error', 'could not open the extraction state lock' );
		}
		if ( !flock( $lock, LOCK_EX | LOCK_NB ) ) {
			fclose( $lock );
			return self::result( 'skip', 'another extraction batch is in progress' );
		}
		try {
			$state = null;
			if ( !$force && is_file( $jsonPath ) ) {
				$raw = file_get_contents( $jsonPath );
				$state = is_string( $raw ) ? json_decode( $raw, true ) : null;
			}
			if ( !PdfChunkState::isValid( $state, $totalPages ) ) {
				$state = PdfChunkState::initial( $totalPages, $config->pdfChunkPages() );
				if ( file_put_contents( $mdPath, '' ) === false ) {
					return self::result( 'error', 'could not initialize the extraction state' );
				}
				// A reset/forced state starts from page 1: drop cached splits.
				self::cleanupSplitCache( $stateDir, $key );
				self::writeChunkState( $jsonPath, $state );
			}
			$range = PdfChunkState::nextRange( $state );
			$batchMessage = '';
			if ( $range !== null ) {
				[ $from, $to ] = [ $range['from'], $range['to'] ];
				$tika = new TikaClient( $config->pdfTikaEndpoint(), $config->pdfChunkTimeout() );
				try {
					$batch = self::extractRange(
						$splitter,
						$tika,
						$path,
						$from,
						$to,
						$stateDir,
						$key,
						$deadline
					);
				} catch ( ExtractionBudgetException $e ) {
					// Out of budget: leave the state untouched so the next
					// run retries this batch. Never an error — the job acks
					// and the continuation (or next cron) resumes.
					return self::progressResult(
						$state, $totalPages, "budget reached: " . $e->getMessage()
					);
				} catch ( \Throwable $e ) {
					return self::result(
						'error',
						"pages {$from}-{$to}: " . $e->getMessage()
					);
				}
				if ( $tika->noOcrFailure() !== null ) {
					wfLogWarning(
						'PdfTextExtractor: no-OCR preset unavailable for '
						. $pdfTitle->getPrefixedText() . ' (' . $tika->noOcrFailure()
						. '); using OCR-auto extraction'
					);
				}
				$chunk = PageDelimitedMarkdown::offsetMarkers(
					trim( (string)$batch['markdown'] ),
					$from - 1
				);
				if ( $chunk !== '' ) {
					$existing = is_file( $mdPath ) ? (string)file_get_contents( $mdPath ) : '';
					$combined = ( $existing === '' ? '' : rtrim( $existing ) . "\n\n" )
						. $chunk . "\n";
					if ( file_put_contents( $mdPath, $combined, LOCK_EX ) === false ) {
						return self::result( 'error', 'could not persist the extracted batch' );
					}
				}
				$state = PdfChunkState::advance( $state, $to, (bool)$batch['partial'] );
				self::writeChunkState( $jsonPath, $state );
				$batchMessage = "pages {$from}-{$to} of {$totalPages}";
			}
			if ( !PdfChunkState::isComplete( $state ) ) {
				return self::progressResult(
					$state,
					$totalPages,
					$batchMessage !== '' ? "extracted {$batchMessage}" : 'extraction in progress'
				);
			}
			$markdown = trim( (string)( is_file( $mdPath ) ? file_get_contents( $mdPath ) : '' ) );
			if ( $markdown === '' ) {
				self::cleanupChunkState( $jsonPath, $mdPath, $lockPath, $key );
				return self::result( 'error', 'Tika returned no text' );
			}
			$result = self::finishExtraction(
				$pdfTitle, $user, $sourceItemId, $config, $markdown, (bool)$state['partial']
			);
			if ( $result['status'] === 'ok' ) {
				self::cleanupChunkState( $jsonPath, $mdPath, $lockPath, $key );
			}
			return $result;
		} finally {
			flock( $lock, LOCK_UN );
			fclose( $lock );
		}
	}

	/**
	 * The `status: progress` result carrying the current chunk state.
	 *
	 * @return array{status:string,message:string,chars:int,partial:bool,page:int,total:int}
	 */
	private static function progressResult( array $state, int $totalPages, string $message ): array {
		return [
			'status' => 'progress',
			'message' => $message,
			'chars' => 0,
			'partial' => (bool)$state['partial'],
			'page' => (int)$state['nextPage'],
			'total' => $totalPages,
		];
	}

	/**
	 * Extract a page range from the PDF, recursively splitting the range in
	 * half when Tika fails (e.g. HTTP 422 parse timeout on a slow batch).
	 * Returns markers relative to the requested range (1..).
	 *
	 * The split chunk file is cached next to the chunk state
	 * (`<key>.pages-<from>-<to>.pdf`) so retries and halving re-splits do not
	 * re-run the whole-PDF splitter. Each chunk is first extracted with OCR
	 * disabled and kept only when it carries a real text layer; otherwise it
	 * is re-extracted with OCR enabled.
	 *
	 * `$deadline` stops the recursion when the budget runs out; the expiry
	 * is signalled with `ExtractionBudgetException` (never a job error).
	 *
	 * @return array{markdown:string,partial:bool}
	 */
	private static function extractRange(
		PdfPageSplitter $splitter,
		TikaClient $tika,
		string $pdfPath,
		int $from,
		int $to,
		string $cacheDir = '',
		string $cacheKey = '',
		?float $deadline = null,
		int $depth = 0
	): array {
		[ $chunkPath, $owned ] = self::prepareChunk(
			$splitter, $pdfPath, $from, $to, $cacheDir, $cacheKey, $deadline
		);
		try {
			return self::extractChunk( $tika, $chunkPath, $from, $to, $deadline );
		} catch ( TikaException $e ) {
			if ( $from >= $to || $depth >= 8 ) {
				throw $e;
			}
			if ( !ExtractionBudget::hasTimeFor( $deadline, ExtractionBudget::MIN_SPLIT_SECONDS ) ) {
				// Too little budget left for another split + call: treat it
				// as budget expiry (progress, state unchanged).
				throw new ExtractionBudgetException(
					"not enough budget to split pages {$from}-{$to} after a Tika failure"
				);
			}
			$mid = intdiv( $from + $to, 2 );
			$left = self::extractRange(
				$splitter, $tika, $pdfPath, $from, $mid, $cacheDir, $cacheKey, $deadline, $depth + 1
			);
			if ( ExtractionBudget::expired( $deadline ) ) {
				throw new ExtractionBudgetException(
					"no budget left before the right half of pages {$from}-{$to}"
				);
			}
			$right = self::extractRange(
				$splitter, $tika, $pdfPath, $mid + 1, $to, $cacheDir, $cacheKey, $deadline, $depth + 1
			);
			$rightOffset = $mid - $from + 1;
			return [
				'markdown' => trim( $left['markdown'] ) . "\n\n"
					. PageDelimitedMarkdown::offsetMarkers( trim( $right['markdown'] ), $rightOffset ),
				'partial' => $left['partial'] || $right['partial'],
			];
		} finally {
			if ( $owned ) {
				@unlink( $chunkPath );
			}
		}
	}

	/**
	 * The local chunk file for a page range: the cached split when present,
	 * else a fresh split (cached in `$cacheDir` when a state key is given).
	 *
	 * @return array{0:string,1:bool} [chunk path, whether the caller owns it]
	 */
	private static function prepareChunk(
		PdfPageSplitter $splitter,
		string $pdfPath,
		int $from,
		int $to,
		string $cacheDir,
		string $cacheKey,
		?float $deadline
	): array {
		$cachePath = $cacheDir !== '' && $cacheKey !== ''
			? $cacheDir . '/' . PdfChunkState::chunkCacheName( $cacheKey, $from, $to )
			: null;
		if ( $cachePath !== null && is_file( $cachePath ) && (int)@filesize( $cachePath ) > 0 ) {
			return [ $cachePath, false ];
		}
		if ( ExtractionBudget::expired( $deadline ) ) {
			throw new ExtractionBudgetException(
				"no budget left before splitting pages {$from}-{$to}"
			);
		}
		if ( $cachePath === null ) {
			$workPath = tempnam( wfTempDir(), 'wbpdfchunk' );
			if ( $workPath === false ) {
				throw new TikaException( 'could not create a temporary chunk file' );
			}
			if ( !$splitter->split( $pdfPath, $from, $to, $workPath ) ) {
				@unlink( $workPath );
				throw new TikaException( "could not split pages {$from}-{$to}" );
			}
			return [ $workPath, true ];
		}
		$workPath = $cachePath . '.tmp.' . getmypid();
		if ( !$splitter->split( $pdfPath, $from, $to, $workPath ) ) {
			@unlink( $workPath );
			throw new TikaException( "could not split pages {$from}-{$to}" );
		}
		if ( !@rename( $workPath, $cachePath ) ) {
			@unlink( $workPath );
			throw new TikaException( "could not cache the split pages {$from}-{$to}" );
		}
		return [ $cachePath, false ];
	}

	/**
	 * Extract one chunk file: try the no-OCR text-layer fast path first,
	 * else Tika's regular OCR-auto extraction.
	 *
	 * @return array{markdown:string,partial:bool}
	 */
	private static function extractChunk(
		TikaClient $tika,
		string $chunkPath,
		int $from,
		int $to,
		?float $deadline
	): array {
		if ( ExtractionBudget::expired( $deadline ) ) {
			throw new ExtractionBudgetException( "no budget left before pages {$from}-{$to}" );
		}
		$textLayer = self::tryTextLayerOnly( $tika, $chunkPath, $deadline );
		if ( $textLayer !== null ) {
			return $textLayer;
		}
		// Check the deadline after the no-OCR Tika call, before the OCR pass.
		if ( ExtractionBudget::expired( $deadline ) ) {
			throw new ExtractionBudgetException(
				"no budget left for the OCR extraction of pages {$from}-{$to}"
			);
		}
		$result = $tika->extractPaginatedMarkdown(
			$chunkPath,
			TikaClient::OCR_AUTO,
			ExtractionBudget::clampTimeout( $tika->timeout(), $deadline )
		);
		return [
			'markdown' => (string)$result['markdown'],
			'partial' => (bool)$result['partial'],
		];
	}

	/**
	 * Extract a chunk with OCR disabled and keep the result only when it
	 * carries a real text layer (a born-digital chunk). Returns null when
	 * the chunk needs the OCR pass: no no-OCR route on this Tika server,
	 * the request failed, or the text is below the threshold.
	 *
	 * @return array{markdown:string,partial:bool}|null
	 */
	private static function tryTextLayerOnly(
		TikaClient $tika,
		string $chunkPath,
		?float $deadline
	): ?array {
		if ( !$tika->supportsNoOcr() ) {
			return null;
		}
		try {
			$result = $tika->extractPaginatedMarkdown(
				$chunkPath,
				TikaClient::OCR_NO,
				ExtractionBudget::clampTimeout( $tika->timeout(), $deadline )
			);
		} catch ( TikaException $e ) {
			// No no-OCR route on this server: the client remembers the
			// failure (logged by the caller) and we fall back to OCR-auto.
			return null;
		}
		if ( !TikaClient::hasTextLayer( (string)$result['markdown'], (int)$result['pageCount'] ) ) {
			return null;
		}
		return [
			'markdown' => (string)$result['markdown'],
			'partial' => (bool)$result['partial'],
		];
	}

	private static function chunkStateDir(): string {
		$euid = function_exists( 'posix_geteuid' ) ? (int)posix_geteuid() : 0;
		return wfTempDir() . '/wikibase-pdftext-state-' . $euid;
	}

	private static function writeChunkState( string $jsonPath, array $state ): void {
		$tmp = $jsonPath . '.tmp.' . getmypid();
		if ( @file_put_contents( $tmp, (string)json_encode( $state ) ) !== false ) {
			@rename( $tmp, $jsonPath );
		} else {
			@unlink( $tmp );
		}
	}

	private static function cleanupChunkState(
		string $jsonPath,
		string $mdPath,
		string $lockPath,
		string $key
	): void {
		@unlink( $jsonPath );
		@unlink( $mdPath );
		@unlink( $lockPath );
		self::cleanupSplitCache( dirname( $jsonPath ), $key );
	}

	/** Delete the cached split chunk files of one PDF state key. */
	private static function cleanupSplitCache( string $stateDir, string $key ): void {
		if ( $key === '' ) {
			return;
		}
		$files = glob( $stateDir . '/' . PdfChunkState::chunkCacheGlob( $key ) );
		if ( !is_array( $files ) ) {
			return;
		}
		foreach ( $files as $file ) {
			@unlink( $file );
		}
	}

	/**
	 * The extracted Markdown and its metadata, or null when there is no
	 * companion file.
	 *
	 * @return array{text:string,updated:string,partial:bool}|null
	 */
	public static function read( Title $pdfTitle ): ?array {
		$mdTitle = self::extractedTitle( $pdfTitle );
		if ( $mdTitle === null || !$mdTitle->exists() ) {
			return null;
		}
		$file = MediaWikiServices::getInstance()->getRepoGroup()->findFile( $mdTitle );
		if ( $file === false || !$file->exists() ) {
			return null;
		}
		$path = $file->getLocalRefPath();
		if ( $path === false || !is_file( $path ) ) {
			return null;
		}
		$text = file_get_contents( $path );
		if ( $text === false ) {
			return null;
		}
		$page = MediaWikiServices::getInstance()->getWikiPageFactory()->newFromTitle( $mdTitle );
		$content = $page->getContent();
		$pageText = $content !== null ? $content->getText() : '';
		return [
			'text' => $text,
			'updated' => (string)$file->getTimestamp(),
			'partial' => str_contains( (string)$pageText, 'partial extraction' ),
		];
	}

	/**
	 * PDF File pages, for the backfill scan.
	 *
	 * @return Title[]
	 */
	public static function pdfTitles( int $limit = 50 ): array {
		$dbr = MediaWikiServices::getInstance()->getDBLoadBalancer()->getConnection( DB_REPLICA );
		$rows = $dbr->select(
			'image',
			[ 'img_name' ],
			[ 'img_major_mime' => 'application', 'img_minor_mime' => 'pdf' ],
			__METHOD__,
			[ 'LIMIT' => max( 1, $limit ), 'ORDER BY' => 'img_timestamp DESC' ]
		);
		$titles = [];
		foreach ( $rows as $row ) {
			$title = Title::makeTitleSafe( NS_FILE, (string)$row->img_name );
			if ( $title !== null ) {
				$titles[] = $title;
			}
		}
		return $titles;
	}

	/**
	 * @return string|null error, or null on success
	 */
	private static function uploadMarkdown(
		Title $mdTitle,
		string $markdown,
		Title $pdfTitle,
		bool $partial,
		User $user
	): ?string {
		$tmp = tempnam( wfTempDir(), 'wbpdftext' );
		if ( $tmp === false ) {
			return 'could not create a temporary file';
		}
		if ( file_put_contents( $tmp, $markdown ) === false ) {
			@unlink( $tmp );
			return 'could not write the temporary extraction file';
		}
		try {
			$repo = MediaWikiServices::getInstance()->getRepoGroup()->getLocalRepo();
			$mdFile = $repo->newFile( $mdTitle );
			if ( $mdFile === null ) {
				return 'could not create the companion File object';
			}
			$pageText = 'Extracted text of [[File:' . $pdfTitle->getText() . ']]'
				. ' (page-delimited Markdown, generated by Apache Tika'
				. ( $partial ? '; partial extraction' : '' ) . ").\n";
			$status = $mdFile->upload(
				$tmp,
				wfMessage( 'libresciencetools-pdftext-upload-summary' )->inContentLanguage()->text(),
				$pageText,
				FileRepo::OVERWRITE,
				false,
				false,
				$user
			);
			if ( !$status->isOK() ) {
				return 'companion upload failed: ' . $status->getMessage()->text();
			}
		} finally {
			@unlink( $tmp );
		}
		// Mirror the source PDF's internal-use marker/category.
		try {
			InternalFile::setInternal( $mdTitle, InternalFile::isInternal( $pdfTitle ), $user );
		} catch ( \Throwable $e ) {
			wfLogWarning( 'PdfTextExtractor: internal marker failed: ' . $e->getMessage() );
		}
		return null;
	}

	/**
	 * Create/reuse the companion File item (sitelinked to the .md page).
	 */
	private static function ensureFileItem(
		LibreScienceToolsConfig $config,
		Title $mdTitle,
		Title $pdfTitle,
		User $user
	): ?string {
		$store = WikibaseRepo::getStore()->newSiteLinkStore();
		$existing = $store->getItemIdForLink( 'wikibase', $mdTitle->getPrefixedText() );
		if ( $existing !== null ) {
			return $existing->getSerialization();
		}
		$item = new Item();
		$label = (string)preg_replace( '/\.[^.]+$/', '', $pdfTitle->getText() ) . ' (extracted text)';
		$item->setLabel( 'en', $label );
		$item->setDescription( 'en', 'Markdown text extracted from ' . $pdfTitle->getPrefixedText() );
		$class = $config->accessFileClasses()['accessFile'] ?? null;
		if ( $class !== null ) {
			$item->getStatements()->addNewStatement( new PropertyValueSnak(
				PropertyIdFactory::create( $config->instanceOfPropertyId() ),
				new EntityIdValue( new ItemId( $class ) )
			) );
		}
		$fileProp = $config->sourcePropertyIds()['file'] ?? null;
		if ( $fileProp !== null ) {
			$item->getStatements()->addNewStatement( new PropertyValueSnak(
				PropertyIdFactory::create( $fileProp ),
				new StringValue( $mdTitle->getFullURL() )
			) );
		}
		$summary = wfMessage( 'libresciencetools-pdftext-item-summary' )->inContentLanguage()->text();
		try {
			$entityStore = WikibaseRepo::getEntityStore();
			$entityStore->saveEntity( $item, $summary, $user, EDIT_NEW );
			StatementGuidAssigner::ensureGuids( $item, new GuidGenerator() );
			$entityStore->saveEntity( $item, $summary, $user, EDIT_UPDATE );
			$item->getSiteLinkList()->setNewSiteLink( 'wikibase', $mdTitle->getPrefixedText() );
			$entityStore->saveEntity( $item, $summary, $user, EDIT_UPDATE );
			$store->saveLinksOfItem( $item );
		} catch ( \Throwable $e ) {
			wfLogWarning( 'PdfTextExtractor: companion item failed: ' . $e->getMessage() );
			return null;
		}
		return $item->getId() !== null ? $item->getId()->getSerialization() : null;
	}

	/**
	 * Attach the qualifier to the Source(s) linking the PDF's access item.
	 *
	 * @return string|null a warning when the link step could not run
	 */
	private static function linkSources(
		LibreScienceToolsConfig $config,
		Title $pdfTitle,
		string $extractedItemId,
		?string $sourceItemId,
		User $user
	): ?string {
		$pdfItemId = WikibaseRepo::getStore()->newSiteLinkStore()
			->getItemIdForLink( 'wikibase', $pdfTitle->getPrefixedText() );
		if ( $pdfItemId === null ) {
			return 'the PDF has no sitelinked access-file item; the extraction is File-only';
		}
		$pdfItem = $pdfItemId->getSerialization();
		$sourceIds = $sourceItemId !== null ? [ strtoupper( trim( $sourceItemId ) ) ] : self::sourceIdsFor( $config, $pdfItem );
		if ( $sourceIds === [] ) {
			return 'no Source links this access file; the extraction is File-only';
		}
		$summary = wfMessage( 'libresciencetools-pdftext-link-summary' )->inContentLanguage()->text();
		$linked = 0;
		foreach ( $sourceIds as $sourceId ) {
			if ( preg_match( '/^Q[1-9]\d*$/', $sourceId ) !== 1 ) {
				continue;
			}
			try {
				$source = WikibaseRepo::getEntityLookup()->getEntity( new ItemId( $sourceId ) );
				if ( !$source instanceof Item ) {
					continue;
				}
				if ( AccessEntries::extractedTextQualifier( $source, $config, $pdfItem ) === $extractedItemId ) {
					$linked++;
					continue;
				}
				if ( !AccessEntries::attachExtractedText( $source, $config, $pdfItem, $extractedItemId ) ) {
					continue;
				}
				WikibaseRepo::getEntityStore()->saveEntity( $source, $summary, $user, EDIT_UPDATE );
				$linked++;
			} catch ( \Throwable $e ) {
				wfLogWarning( 'PdfTextExtractor: source ' . $sourceId . ' link failed: ' . $e->getMessage() );
			}
		}
		return $linked > 0 ? null : 'no Source statement accepted the extracted-text qualifier';
	}

	/**
	 * Link an ALREADY-CURRENT extraction to one Source item without
	 * re-running OCR (the job's link-only branch). Idempotent: a qualifier
	 * already pointing at the companion item is a no-op.
	 *
	 * @return array{status:string,message:string,chars:int,partial:bool}
	 */
	public static function linkCurrentExtraction(
		Title $pdfTitle,
		string $sourceItemId,
		User $user,
		LibreScienceToolsConfig $config
	): array {
		$sourceItemId = strtoupper( trim( $sourceItemId ) );
		if ( preg_match( '/^Q[1-9]\d*$/', $sourceItemId ) !== 1 ) {
			return self::result( 'skip', 'invalid source item id' );
		}
		if ( self::needsExtraction( $pdfTitle ) ) {
			return self::result( 'error', 'the companion extraction is not current' );
		}
		$mdTitle = self::extractedTitle( $pdfTitle );
		if ( $mdTitle === null ) {
			return self::result( 'error', 'could not derive the companion file title' );
		}
		$extractedItemId = self::ensureFileItem( $config, $mdTitle, $pdfTitle, $user );
		if ( $extractedItemId === null ) {
			return self::result( 'error', 'companion File item could not be created' );
		}
		$pdfItemId = WikibaseRepo::getStore()->newSiteLinkStore()
			->getItemIdForLink( 'wikibase', $pdfTitle->getPrefixedText() );
		if ( $pdfItemId === null ) {
			return self::result( 'skip', 'the PDF has no sitelinked access-file item' );
		}
		$pdfItem = $pdfItemId->getSerialization();
		try {
			$source = WikibaseRepo::getEntityLookup()->getEntity( new ItemId( $sourceItemId ) );
		} catch ( \Throwable $e ) {
			return self::result( 'skip', 'the Source item could not be loaded' );
		}
		if ( !$source instanceof Item ) {
			return self::result( 'skip', 'the Source item no longer exists' );
		}
		if ( AccessEntries::extractedTextQualifier( $source, $config, $pdfItem ) === $extractedItemId ) {
			return self::result( 'ok', 'the source already links the extracted text' );
		}
		if ( !AccessEntries::attachExtractedText( $source, $config, $pdfItem, $extractedItemId ) ) {
			return self::result( 'skip', 'the Source no longer links this access file' );
		}
		WikibaseRepo::getEntityStore()->saveEntity(
			$source,
			wfMessage( 'libresciencetools-pdftext-link-summary' )->inContentLanguage()->text(),
			$user,
			EDIT_UPDATE
		);
		return self::result( 'ok', 'linked the extracted text to the source' );
	}

	/**
	 * Reconcile a just-saved Source item's file access entries with the
	 * extraction state (called after Source create/update from the form and
	 * the API). For each PDF entry:
	 *  - extraction missing/stale → enqueue an extractPdfText job carrying
	 *    the explicit `source` item id (deterministic link, no WDQS wait);
	 *  - extraction current but its qualifier missing/mismatched → attach it
	 *    immediately (one entity save, no OCR);
	 *  - already correct → nothing.
	 * Best-effort: a failure is logged and never fails the Source save.
	 */
	public static function reconcileSourceExtractions(
		string $sourceItemId,
		LibreScienceToolsConfig $config,
		User $user
	): void {
		$sourceItemId = strtoupper( trim( $sourceItemId ) );
		if ( preg_match( '/^Q[1-9]\d*$/', $sourceItemId ) !== 1 ) {
			return;
		}
		try {
			$source = WikibaseRepo::getEntityLookup()->getEntity( new ItemId( $sourceItemId ) );
			if ( !$source instanceof Item ) {
				return;
			}
			$changed = false;
			foreach ( AccessEntries::fromItem( $source, $config ) as $entry ) {
				if ( ( $entry['type'] ?? '' ) !== AccessEntries::TYPE_FILE ) {
					continue;
				}
				$title = AccessEntries::fileTitle( (string)( $entry['fileTitle'] ?? '' ) );
				if ( $title === null || !self::isPdf( $title ) ) {
					continue;
				}
				if ( self::needsExtraction( $title ) ) {
					\LibreScienceTools\Hooks::enqueuePdfExtractionForTitle(
						$title,
						[ 'source' => $sourceItemId ]
					);
					continue;
				}
				$fileId = trim( (string)( $entry['fileId'] ?? '' ) );
				if ( preg_match( '/^Q[1-9]\d*$/', $fileId ) !== 1 ) {
					continue;
				}
				$mdTitle = self::extractedTitle( $title );
				if ( $mdTitle === null ) {
					continue;
				}
				$companionId = self::ensureFileItem( $config, $mdTitle, $title, $user );
				if ( $companionId === null ) {
					continue;
				}
				if ( ( $entry['extractedText'] ?? '' ) === $companionId ) {
					continue;
				}
				if ( !AccessEntries::attachExtractedText( $source, $config, $fileId, $companionId ) ) {
					continue;
				}
				$changed = true;
			}
			if ( $changed ) {
				WikibaseRepo::getEntityStore()->saveEntity(
					$source,
					wfMessage( 'libresciencetools-pdftext-link-summary' )->inContentLanguage()->text(),
					$user,
					EDIT_UPDATE
				);
			}
		} catch ( \Throwable $e ) {
			wfLogWarning( 'PdfTextExtractor: source extraction reconciliation failed for '
				. $sourceItemId . ': ' . $e->getMessage() );
		}
	}

	/**
	 * The Source item ids whose `has access file` points at this PDF's
	 * sitelinked access-file item (WDQS reverse lookup).
	 *
	 * @return string[]
	 */
	public static function sourceItemIdsForPdf( Title $pdfTitle ): array {
		$config = MediaWikiServices::getInstance()->get( 'LibreScienceTools.Config' );
		if ( !$config instanceof LibreScienceToolsConfig ) {
			return [];
		}
		$pdfItemId = WikibaseRepo::getStore()->newSiteLinkStore()
			->getItemIdForLink( 'wikibase', $pdfTitle->getPrefixedText() );
		if ( $pdfItemId === null ) {
			return [];
		}
		return self::sourceIdsFor( $config, $pdfItemId->getSerialization() );
	}

	/**
	 * The table of contents recorded on a Source item linking this PDF
	 * (first non-empty `table of contents` statement among the linking
	 * Source items), or null when none links the PDF or none records one.
	 */
	public static function tableOfContentsForPdf( Title $pdfTitle ): ?string {
		$config = MediaWikiServices::getInstance()->get( 'LibreScienceTools.Config' );
		if ( !$config instanceof LibreScienceToolsConfig ) {
			return null;
		}
		foreach ( self::sourceItemIdsForPdf( $pdfTitle ) as $sourceId ) {
			try {
				$source = WikibaseRepo::getEntityLookup()->getEntity( new ItemId( $sourceId ) );
			} catch ( \Throwable $e ) {
				continue;
			}
			if ( !$source instanceof Item ) {
				continue;
			}
			$text = self::tableOfContentsOfItem( $source, $config );
			if ( $text !== null ) {
				return $text;
			}
		}
		return null;
	}

	/**
	 * One Source item's `table of contents` statement (first non-empty,
	 * decoded), or null when it records none. Shared by the PDF-keyed lookup
	 * above and the Source-item raw route (`SourceText\SourceTextResolver`).
	 */
	public static function tableOfContentsOfItem(
		Item $source,
		LibreScienceToolsConfig $config
	): ?string {
		$propertyId = $config->sourcePropertyIds()['tableOfContents'] ?? null;
		if ( $propertyId === null ) {
			return null;
		}
		try {
			$numericPropertyId = PropertyIdFactory::create( $propertyId );
		} catch ( \Throwable $e ) {
			return null;
		}
		foreach ( $source->getStatements()->getByPropertyId( $numericPropertyId ) as $statement ) {
			$snak = $statement->getMainSnak();
			if ( $snak instanceof PropertyValueSnak
				&& $snak->getDataValue() instanceof StringValue
			) {
				$text = trim( PayloadCodec::decode(
					(string)$snak->getDataValue()->getValue()
				) );
				if ( $text !== '' ) {
					return $text;
				}
			}
		}
		return null;
	}

	/**
	 * The Source items whose `has access file` points at the PDF's item.
	 *
	 * @return string[]
	 */
	private static function sourceIdsFor( LibreScienceToolsConfig $config, string $pdfItemId ): array {
		$endpoint = $config->sparqlUrl();
		$hasProp = $config->sourcePropertyIds()['hasAccessFile'] ?? null;
		$server = $GLOBALS['wgServer'] ?? '';
		if ( $endpoint === null || $hasProp === null || !is_string( $server ) || $server === '' ) {
			return [];
		}
		$wd = rtrim( $server, '/' ) . '/entity/';
		$wdt = str_replace( '/entity/', '/prop/direct/', $wd );
		$query = "SELECT ?source WHERE { ?source <{$wdt}{$hasProp}> <{$wd}{$pdfItemId}> . }";
		$rows = SparqlRunner::select( $endpoint, $query );
		if ( $rows === null ) {
			return [];
		}
		$ids = [];
		foreach ( $rows as $row ) {
			$uri = (string)( $row['source']['value'] ?? '' );
			if ( preg_match( '/(Q[1-9]\d*)$/', $uri, $m ) === 1 ) {
				$ids[$m[1]] = $m[1];
			}
		}
		return array_values( $ids );
	}

	/** @return array{status:string,message:string,chars:int,partial:bool} */
	private static function result( string $status, string $message ): array {
		return [ 'status' => $status, 'message' => $message, 'chars' => 0, 'partial' => false ];
	}

}
