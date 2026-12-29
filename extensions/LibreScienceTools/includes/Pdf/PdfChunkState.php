<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Pdf;

/**
 * Pure state transitions for chunked PDF extraction (no MediaWiki runtime).
 *
 * A large PDF is extracted one page batch per call; the state records the
 * total physical pages, the first page of the next batch, the batch size and
 * whether any batch reported a partial Tika extraction. The accumulated
 * Markdown lives in a sibling file (see PdfTextExtractor).
 *
 * @license GPL-2.0-or-later
 */
final class PdfChunkState {

	public const VERSION = 1;
	public const DEFAULT_CHUNK_PAGES = 25;
	public const DEFAULT_CHUNK_TIMEOUT = 180.0;
	public const DEFAULT_WORKER_BUDGET = 240.0;

	/**
	 * @return array{version:int,totalPages:int,nextPage:int,chunkPages:int,partial:bool,started:int}
	 */
	public static function initial( int $totalPages, int $chunkPages ): array {
		return [
			'version' => self::VERSION,
			'totalPages' => max( 1, $totalPages ),
			'nextPage' => 1,
			'chunkPages' => max( 1, $chunkPages ),
			'partial' => false,
			'started' => time(),
		];
	}

	/**
	 * The next inclusive page range to extract, or null when complete.
	 *
	 * @return array{from:int,to:int}|null
	 */
	public static function nextRange( array $state ): ?array {
		$next = (int)( $state['nextPage'] ?? 1 );
		$total = (int)( $state['totalPages'] ?? 0 );
		$size = max( 1, (int)( $state['chunkPages'] ?? self::DEFAULT_CHUNK_PAGES ) );
		if ( $next < 1 || $next > $total ) {
			return null;
		}
		return [
			'from' => $next,
			'to' => min( $next + $size - 1, $total ),
		];
	}

	/** Advance past `$throughPage` and fold in the batch's partial flag. */
	public static function advance( array $state, int $throughPage, bool $partial ): array {
		$state['nextPage'] = max( (int)( $state['nextPage'] ?? 1 ), $throughPage + 1 );
		$state['partial'] = (bool)( $state['partial'] ?? false ) || $partial;
		return $state;
	}

	public static function isComplete( array $state ): bool {
		return (int)( $state['nextPage'] ?? 1 ) > (int)( $state['totalPages'] ?? 0 );
	}

	/** Whether a loaded state is compatible with this PDF document. */
	public static function isValid( $state, int $totalPages ): bool {
		return is_array( $state )
			&& (int)( $state['version'] ?? 0 ) === self::VERSION
			&& (int)( $state['totalPages'] ?? 0 ) === $totalPages
			&& (int)( $state['nextPage'] ?? 0 ) >= 1;
	}

	/**
	 * The cached split-file name for a page range next to the state files:
	 * `<key>.pages-<from>-<to>.pdf`. `$key` is the per-PDF state key (a sha1
	 * of title|timestamp|size), so a replaced PDF never reuses a stale chunk.
	 */
	public static function chunkCacheName( string $key, int $from, int $to ): string {
		return $key . '.pages-' . $from . '-' . $to . '.pdf';
	}

	/**
	 * The glob matching every cached split file (and a leftover partial
	 * `.tmp.<pid>` write) of one PDF state key.
	 */
	public static function chunkCacheGlob( string $key ): string {
		return $key . '.pages-*';
	}
}
