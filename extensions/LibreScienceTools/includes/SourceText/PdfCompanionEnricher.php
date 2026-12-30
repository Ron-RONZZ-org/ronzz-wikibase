<?php

declare( strict_types = 1 );

namespace LibreScienceTools\SourceText;

use LibreScienceTools\LibreScienceToolsConfig;
use LibreScienceTools\Spec\SourceMedia;
use LibreScienceTools\Spec\SourcePageMedia;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use Wikibase\DataModel\Entity\Item;

/**
 * Enriches a PDF-tier companion (the Tika page-delimited Markdown) with the
 * pdf-media service's outline and rendered figures/tables:
 *
 *   a. **Outline → section markers**: `POST /v1/outline`; every entry with a
 *      page gets `<!-- wb-section:<slug> (<n>) <title> -->` at the start of
 *      its page block (the canonical marker form, so `/section/N[-M]` and
 *      the toolbar range maxima work afterwards).
 *   b. **Figures/tables → tokens + media Files**: `POST /v1/extract` in
 *      bounded page windows (`pdfMediaPageWindow`, default 20 pages:
 *      `pages=<start>-<min(start + window - 1, totalPages)>`) with a
 *      per-request timeout of `min(remaining budget, pdfMediaRequestTimeout
 *      (default 120 s))`, looping on the service's `next_page`, saving each
 *      rendered PNG as a media companion File (`MediaStore`) and inserting
 *      `![<caption or "Figure on p. N">](media/<id>)` in the owning page
 *      block (at the caption when found there, else at the top of the
 *      block).
 *
 * The budget is `pdfMediaMaxSeconds` (wall clock) and `pdfMediaMaxFigures`
 * (count); when either is exceeded the run stops and reports `truncated`,
 * and the next run continues from page 1 (already-present tokens are a
 * no-op, media Files are overwritten) — no resume state is persisted.
 *
 * An unreachable service (or a failed/timed-out window: the service OCRs
 * whole scanned pages) logs a WARNING and stops, keeping the partial
 * tokens/media written so far; the builder falls back to (or keeps) the
 * text-only companion.
 *
 * MediaWiki-bound (FileRepo / Title / config / HTTP).
 *
 * @license GPL-2.0-or-later
 */
final class PdfCompanionEnricher {

	/** The provenance sentence written on every extracted media File page. */
	public const PROVENANCE = 'Rendered from the attached PDF by the pdf-media service';

	/** The service's default /v1/extract max_items (it clamps above its ceiling). */
	private const BATCH_MAX_ITEMS = 50;

	/** Hard ceiling on /v1/extract calls per run (stops a stuck next_page). */
	private const MAX_BATCHES = 200;

	/**
	 * `complete` is true only when the media pass ran to completion: the
	 * service was configured and reachable and the batch loop ended normally
	 * (no failed call, budget exhaustion, figure cap or batching guard). The
	 * caller uses it to decide whether the companion's media token set is the
	 * complete reference set before pruning stale media companions.
	 *
	 * @param array{noMedia?:bool,noOutline?:bool,dryRun?:bool,user?:User} $options
	 * @return array{text:string,media:int,outline:int,truncated:bool,mediaComplete:bool,mediaEntries:list<array<string,mixed>>}
	 */
	public static function enrich(
		Item $source,
		Title $pdfTitle,
		string $text,
		bool $internal,
		LibreScienceToolsConfig $config,
		array $options = []
	): array {
		$result = [
			'text' => $text,
			'media' => 0,
			'outline' => 0,
			'truncated' => false,
			'mediaComplete' => false,
			'mediaEntries' => [],
		];
		$baseUrl = trim( $config->pdfMediaUrl() );
		if ( $baseUrl === '' ) {
			return $result;
		}
		$pdfBytes = self::pdfBytes( $pdfTitle );
		if ( $pdfBytes === null ) {
			return $result;
		}
		$client = new PdfMediaClient( $baseUrl, $config->pdfMediaToken() );
		$deadline = microtime( true ) + max( 1.0, $config->pdfMediaMaxSeconds() );
		$current = $text;

		if ( empty( $options['noOutline'] ) ) {
			$outline = $client->outline( $pdfBytes, self::remainingSeconds( $deadline ) );
			if ( $outline !== null && $outline !== [] ) {
				$annotated = SourcePageMedia::insertOutlineMarkers( $current, $outline );
				if ( $annotated !== $current ) {
					$result['outline'] = count( array_filter(
						$outline,
						static fn ( array $entry ): bool => isset( $entry['page'] ) && $entry['page'] >= 1
					) );
					$current = $annotated;
				}
			}
		}

		if ( empty( $options['noMedia'] ) ) {
			$media = self::extractMedia(
				$client,
				$pdfTitle,
				$pdfBytes,
				$source,
				$current,
				$internal,
				$config,
				$options,
				$deadline
			);
			$current = $media['text'];
			$result['media'] = $media['written'];
			$result['truncated'] = $media['truncated'];
			$result['mediaComplete'] = $media['complete'];
			$result['mediaEntries'] = $media['entries'];
		}

		$result['text'] = $current;
		return $result;
	}

	/**
	 * @param array<string,mixed> $options
	 * @return array{text:string,written:int,truncated:bool,complete:bool,entries:list<array<string,mixed>>}
	 */
	private static function extractMedia(
		PdfMediaClient $client,
		Title $pdfTitle,
		string $pdfBytes,
		Item $source,
		string $text,
		bool $internal,
		LibreScienceToolsConfig $config,
		array $options,
		float $deadline
	): array {
		$dryRun = !empty( $options['dryRun'] );
		$maxFigures = max( 1, $config->pdfMediaMaxFigures() );
		$user = $options['user'] ?? null;
		if ( !$user instanceof User ) {
			$user = User::newSystemUser( User::MAINTENANCE_SCRIPT_USER, [ 'steal' => true ] );
		}
		if ( !$user instanceof User ) {
			wfLogWarning( 'PdfCompanionEnricher: no usable upload user; media extraction skipped' );
			return [
				'text' => $text,
				'written' => 0,
				'truncated' => false,
				'complete' => false,
				'entries' => [],
			];
		}
		$current = $text;
		$complete = true;
		$written = 0;
		$seenIds = [];
		$ordinals = [];
		$entries = [];
		$window = max( 1, $config->pdfMediaPageWindow() );
		$requestTimeoutCap = max( 1.0, $config->pdfMediaRequestTimeout() );
		$windowStart = 1;
		$totalPages = 0;
		$truncated = false;
		$guard = 0;
		while ( true ) {
			$guard++;
			if ( $guard > self::MAX_BATCHES ) {
				wfLogWarning( 'PdfCompanionEnricher: batching did not terminate; stopping' );
				$truncated = true;
				$complete = false;
				break;
			}
			$remaining = $maxFigures - $written;
			if ( $remaining <= 0 ) {
				$truncated = true;
				$complete = false;
				break;
			}
			$remainingSeconds = self::remainingSeconds( $deadline );
			if ( $remainingSeconds <= 1.0 ) {
				wfLogWarning( 'PdfCompanionEnricher: media time budget exhausted; stopping' );
				$truncated = true;
				$complete = false;
				break;
			}
			if ( $totalPages > 0 && $windowStart > $totalPages ) {
				break;
			}
			// A bounded page window per request: the service OCRs whole
			// scanned pages, so an unbounded `<next>-<totalPages>` range
			// times out on a large book.
			$pagesParam = PdfMediaClient::pageRange( $windowStart, $window, $totalPages );
			$requestTimeout = min( $remainingSeconds, $requestTimeoutCap );
			$batch = $client->extract(
				$pdfBytes,
				$pagesParam,
				min( self::BATCH_MAX_ITEMS, $remaining ),
				$requestTimeout
			);
			if ( $batch === null ) {
				// Failed or timed-out call: keep the partial tokens/media
				// written so far and stop (the text-only companion stands).
				wfLogWarning( sprintf(
					'PdfCompanionEnricher: media extraction for pages %s failed;'
					. ' keeping %d media written so far',
					$pagesParam,
					$written
				) );
				$truncated = $truncated || $written > 0;
				$complete = false;
				break;
			}
			if ( $totalPages === 0 && $batch['pages'] > 0 ) {
				$totalPages = $batch['pages'];
			}
			foreach ( $batch['items'] as $item ) {
				$page = max( 1, (int)( $item['page'] ?? 0 ) );
				$kind = trim( (string)( $item['kind'] ?? SourceMedia::KIND_FIGURE ) );
				$caption = trim( (string)( $item['caption'] ?? '' ) );
				$ordinals[$page] = ( $ordinals[$page] ?? 0 ) + 1;
				$id = self::itemId( $item, $kind, $page, $ordinals[$page] );
				$id = SourceMedia::uniqueId( $id, $seenIds );
				$png = base64_decode( (string)( $item['png'] ?? '' ), true );
				if ( $png === false || $png === '' ) {
					wfLogWarning( sprintf(
						'PdfCompanionEnricher: %s page %d carries no PNG; skipped',
						$pdfTitle->getPrefixedText(),
						$page
					) );
					continue;
				}
				if ( $dryRun ) {
					$written++;
					$entries[] = [
						'id' => $id,
						'kind' => $kind,
						'caption' => $caption,
						'page' => $page,
						'contentType' => 'image/png',
					];
					continue;
				}
				try {
					$writtenTitle = MediaStore::write(
						$source,
						$id,
						SourceMedia::DEFAULT_IMAGE_EXTENSION,
						$png,
						$internal,
						$user,
						self::PROVENANCE,
						[
							'kind' => $kind,
							'caption' => $caption,
							'page' => $page,
							'contentType' => 'image/png',
						]
					);
				} catch ( \Throwable $e ) {
					wfLogWarning( sprintf(
						'PdfCompanionEnricher: could not write media %s of %s: %s',
						$id,
						$pdfTitle->getPrefixedText(),
						$e->getMessage()
					) );
					continue;
				}
				if ( $writtenTitle === null ) {
					wfLogWarning( sprintf(
						'PdfCompanionEnricher: %s has no usable English label; media %s skipped',
						$pdfTitle->getPrefixedText(),
						$id
					) );
					continue;
				}
				$token = SourcePageMedia::imageToken(
					$id,
					SourcePageMedia::altText( $caption, $kind, $page )
				);
				$captionFound = !empty( $item['caption_found'] ) && $caption !== '';
				$current = SourcePageMedia::insertMediaToken(
					$current,
					$page,
					$token,
					$captionFound ? $caption : null
				);
				$written++;
				$entries[] = [
					'id' => $id,
					'kind' => $kind,
					'caption' => $caption,
					'page' => $page,
					'contentType' => 'image/png',
					'title' => $writtenTitle,
				];
			}
			// The service's next_page is null once the requested window is
			// fully scanned; nextWindowStart advances by one window in that
			// case and returns null only when the document is finished.
			$nextStart = PdfMediaClient::nextWindowStart(
				$windowStart,
				$window,
				$batch['next_page'],
				$totalPages
			);
			if ( $nextStart === null ) {
				break;
			}
			$windowStart = $nextStart;
		}
		return [
			'text' => $current,
			'written' => $written,
			'truncated' => $truncated,
			'complete' => $complete,
			'entries' => $entries,
		];
	}

	/**
	 * The media id of one service item: its caption-derived id when valid,
	 * else own caption rule, else the `fig-p<page>-<ordinal>` auto id.
	 *
	 * @param array<string,mixed> $item
	 */
	private static function itemId( array $item, string $kind, int $page, int $ordinal ): string {
		$id = trim( (string)( $item['id'] ?? '' ) );
		if ( SourceMedia::isValidId( $id ) ) {
			return $id;
		}
		$fromCaption = SourceMedia::idFromCaption( trim( (string)( $item['caption'] ?? '' ) ), $kind );
		if ( $fromCaption !== null ) {
			return $fromCaption;
		}
		return SourceMedia::autoId( $kind, $page, $ordinal );
	}

	/** The remaining seconds until the wall-clock deadline (at least 1). */
	private static function remainingSeconds( float $deadline ): float {
		return max( 1.0, $deadline - microtime( true ) );
	}

	/** The local bytes of the PDF File page, or null when unreadable. */
	private static function pdfBytes( Title $title ): ?string {
		try {
			if ( $title->getNamespace() !== NS_FILE ) {
				return null;
			}
			$file = MediaWikiServices::getInstance()->getRepoGroup()->findFile( $title );
		} catch ( \Throwable $e ) {
			wfLogWarning( 'PdfCompanionEnricher: file lookup failed: ' . $e->getMessage() );
			return null;
		}
		if ( $file === false || !$file->exists() ) {
			return null;
		}
		$path = $file->getLocalRefPath();
		if ( $path === false || !is_file( $path ) || !is_readable( $path ) ) {
			wfLogWarning(
				'PdfCompanionEnricher: the bytes of ' . $title->getPrefixedText() . ' are unreadable'
			);
			return null;
		}
		$bytes = file_get_contents( $path );
		return $bytes === false || $bytes === '' ? null : $bytes;
	}
}
