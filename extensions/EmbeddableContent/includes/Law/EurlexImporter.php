<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Law;

use EmbeddableContent\Store\LawStore;
use ZipArchive;

/**
 * Imports an EUR-Lex Formex dump zip into `wb_law_*`.
 *
 * The dump is read in place: one work (one ACT + its ANNEX files) at a time,
 * never extracted. Works are matched to their CELEX/ELI/in-force metadata by
 * the Cellar work UUID that names their directory.
 *
 * @license GPL-2.0-or-later
 */
final class EurlexImporter {

	private LawStore $store;

	private EurlexParser $parser;

	public function __construct( LawStore $store, ?EurlexParser $parser = null ) {
		$this->store = $store;
		$this->parser = $parser ?? new EurlexParser();
	}

	/**
	 * @param array{limit?:int,dry_run?:bool} $options
	 * @return array<string,int>
	 * @throws LawImportException
	 */
	public function run( string $zipPath, string $metadataPath, string $mode, array $options, callable $log ): array {
		if ( !is_file( $zipPath ) ) {
			throw new LawImportException( "not a file: $zipPath" );
		}
		if ( !is_file( $metadataPath ) ) {
			throw new LawImportException( "metadata file not found: $metadataPath" );
		}
		try {
			$metadata = json_decode( (string)file_get_contents( $metadataPath ), true, 512, JSON_THROW_ON_ERROR );
		} catch ( \JsonException $e ) {
			throw new LawImportException( 'invalid metadata JSON: ' . $e->getMessage() );
		}
		if ( !is_array( $metadata ) ) {
			throw new LawImportException( 'metadata JSON is not an object' );
		}
		$works = is_array( $metadata['works'] ?? null ) ? $metadata['works'] : $metadata;
		if ( !is_array( $works ) ) {
			throw new LawImportException( 'metadata JSON has no works map' );
		}
		$zip = new ZipArchive();
		if ( $zip->open( $zipPath ) !== true ) {
			throw new LawImportException( "cannot open zip: $zipPath" );
		}
		$byWork = $this->groupEntries( $zip );
		$log( 'eurlex import: ' . count( $byWork ) . ' works in the dump, ' . count( $works ) . ' metadata rows' );

		$dryRun = (bool)( $options['dry_run'] ?? false );
		$limit = (int)( $options['limit'] ?? 0 );
		$runId = 'eurlex-' . $mode . '-' . gmdate( 'YmdHis' ) . '-' . substr( sha1( $zipPath . $metadataPath ), 0, 8 );
		if ( !$dryRun ) {
			$this->store->createRun( $runId, 'eurlex', $mode );
		}
		$stats = [
			'works' => 0, 'laws' => 0, 'articles' => 0,
			'skipped_no_metadata' => 0, 'skipped_celex' => 0,
			'skipped_no_act' => 0, 'errors' => 0,
		];
		$now = wfTimestamp( TS_MW );
		$laws = [];
		$articles = [];
		$flush = function () use ( &$laws, &$articles, $dryRun ): void {
			if ( $dryRun ) {
				$laws = [];
				$articles = [];
				return;
			}
			$this->store->upsertLaws( array_values( $laws ) );
			$this->store->upsertArticles( array_values( $articles ) );
			$laws = [];
			$articles = [];
		};
		try {
			foreach ( $byWork as $uuid => $files ) {
				if ( $limit > 0 && $stats['works'] >= $limit ) {
					break;
				}
				$meta = $works[$uuid] ?? null;
				if ( !is_array( $meta ) || trim( (string)( $meta['celex'] ?? '' ) ) === '' ) {
					$stats['skipped_no_metadata']++;
					continue;
				}
				$celex = trim( (string)$meta['celex'] );
				if ( !str_starts_with( $celex, '3' ) ) {
					// Only the in-force sector-3 acts; never a consolidated 0… row.
					$stats['skipped_celex']++;
					continue;
				}
				$documents = [];
				foreach ( $files as $name ) {
					$xml = $zip->getFromName( $name );
					if ( $xml === false ) {
						$stats['errors']++;
						$log( 'unreadable zip entry: ' . $name );
						continue;
					}
					$documents[] = [ 'path' => $name, 'xml' => $xml ];
				}
				if ( $documents === [] ) {
					$stats['errors']++;
					continue;
				}
				try {
					$parsed = $this->parser->parseWork( $documents, $meta );
				} catch ( \Throwable $e ) {
					$stats['errors']++;
					$log( 'parse error: ' . $uuid . ': ' . $e->getMessage() );
					continue;
				}
				unset( $documents );
				if ( $parsed === null ) {
					$stats['skipped_no_act']++;
					continue;
				}
				$stats['works']++;
				$law = $parsed['law'];
				$law['retrieved_at'] = $now;
				$law['search_text'] = LawStore::buildLawSearchText( $law );
				$laws[$celex] = $law;
				$stats['laws']++;
				foreach ( $parsed['articles'] as $article ) {
					$article['retrieved_at'] = $now;
					$article['content_hash'] = hash( 'sha256', (string)$article['text'] );
					$article['created_at'] = $now;
					$article['updated_at'] = $now;
					$key = $article['law_key'] . "\0" . $article['reference_code'] . "\0" . $article['language'];
					$articles[$key] = $article;
					$stats['articles']++;
				}
				if ( count( $articles ) >= 200 ) {
					$flush();
				}
				unset( $parsed, $law );
			}
			$flush();
			$zip->close();
			if ( !$dryRun ) {
				$this->store->finishRun( $runId, 'complete', $stats );
			}
		} catch ( \Throwable $e ) {
			$zip->close();
			if ( !$dryRun ) {
				try {
					$this->store->finishRun( $runId, 'failed', $stats, $e->getMessage() );
				} catch ( \Throwable $recordError ) {
					$log( 'failed to record the import run: ' . $recordError->getMessage() );
				}
			}
			throw $e;
		}
		$log( 'eurlex import complete: ' . json_encode( $stats ) );
		return $stats;
	}

	/**
	 * @return array<string,string[]> work UUID => ordered XML entry names
	 */
	private function groupEntries( ZipArchive $zip ): array {
		$byWork = [];
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$name = $zip->getNameIndex( $i );
			if ( !is_string( $name ) ) {
				continue;
			}
			if ( preg_match( '#^([0-9a-f-]{36})/fmx4/([^/]+\.xml)$#', $name, $matches ) !== 1 ) {
				continue;
			}
			$file = $matches[2];
			if ( str_contains( $file, '.doc.' ) || str_contains( $file, '.toc.' ) ) {
				continue;
			}
			$byWork[$matches[1]][] = $name;
		}
		ksort( $byWork );
		foreach ( $byWork as &$files ) {
			sort( $files, SORT_STRING );
		}
		unset( $files );
		return $byWork;
	}
}
