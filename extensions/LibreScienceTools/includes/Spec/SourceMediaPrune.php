<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Spec;

/**
 * Pure selection rules for pruning a Source's LLM-context media companions
 * against the media tokens referenced by its current companion text.
 *
 * A companion references its media with the canonical Markdown image token
 * `![<alt>](media/<id>)` (`Spec\SourcePageMedia::imageToken`). Every media
 * companion of a Source is `File:<Source en label> media <id>.<ext>`
 * (`Spec\SourceMedia::titleFor`), and one id may exist under several
 * extensions when the companion was rebuilt from a different source tier
 * (a PDF-tier `.png` and a converted-tier `.jpeg` sharing `fig-1-1`).
 *
 * `select()` keeps exactly one File per referenced id — the newest upload,
 * with a deterministic tie-break by extension then File title — and marks
 * every unreferenced companion stale.
 *
 * Pure PHP (no MediaWiki runtime) — unit-tested by
 * tests/Unit/Spec/SourceMediaPruneTest.php.
 *
 * @license GPL-2.0-or-later
 */
final class SourceMediaPrune {

	/**
	 * A canonical media token `![<alt>](media/<id>)`; the captured id is
	 * validated with `SourceMedia::isValidId()`.
	 */
	private const TOKEN_REGEX = '/!\[[^\]]*\]\(media\/([^)\s]+)\)/';

	/**
	 * The media ids referenced by a companion text.
	 *
	 * @return array<string,true> media id => true
	 */
	public static function referencedIds( string $text ): array {
		$ids = [];
		if ( preg_match_all( self::TOKEN_REGEX, $text, $matches ) < 1 ) {
			return $ids;
		}
		foreach ( $matches[1] as $candidate ) {
			$candidate = trim( (string)$candidate );
			if ( SourceMedia::isValidId( $candidate ) ) {
				$ids[$candidate] = true;
			}
		}
		return $ids;
	}

	/**
	 * Split media entries into the ones to keep and the stale ones to delete.
	 *
	 * An entry is an array carrying at least `id`, `extension`, `timestamp`
	 * (upload time, sortable) and `titleText` (`File:…`); missing numeric
	 * fields count as 0. Entries of an unreferenced id are all stale; a
	 * referenced id keeps its newest entry and drops the rest.
	 *
	 * @param list<array<string,mixed>> $entries
	 * @param array<string,true> $referencedIds
	 * @return array{keep:list<array<string,mixed>>,delete:list<array<string,mixed>>}
	 */
	public static function select( array $entries, array $referencedIds ): array {
		$byId = [];
		foreach ( $entries as $entry ) {
			$id = (string)( $entry['id'] ?? '' );
			if ( $id === '' ) {
				continue;
			}
			$byId[$id][] = $entry;
		}
		$keep = [];
		$delete = [];
		foreach ( $byId as $id => $group ) {
			if ( !isset( $referencedIds[$id] ) ) {
				foreach ( $group as $entry ) {
					$delete[] = $entry;
				}
				continue;
			}
			usort( $group, [ self::class, 'compareForKeep' ] );
			$keep[] = array_shift( $group );
			foreach ( $group as $entry ) {
				$delete[] = $entry;
			}
		}
		$byTitle = static fn ( array $a, array $b ): int =>
			strcmp( (string)( $a['titleText'] ?? '' ), (string)( $b['titleText'] ?? '' ) );
		usort( $keep, $byTitle );
		usort( $delete, $byTitle );
		return [ 'keep' => $keep, 'delete' => $delete ];
	}

	/** Newest upload first; tie-break by extension, then File title. */
	private static function compareForKeep( array $a, array $b ): int {
		$byTime = (int)( $b['timestamp'] ?? 0 ) <=> (int)( $a['timestamp'] ?? 0 );
		if ( $byTime !== 0 ) {
			return $byTime;
		}
		$byExtension = strcmp(
			strtolower( (string)( $a['extension'] ?? '' ) ),
			strtolower( (string)( $b['extension'] ?? '' ) )
		);
		if ( $byExtension !== 0 ) {
			return $byExtension;
		}
		return strcmp( (string)( $a['titleText'] ?? '' ), (string)( $b['titleText'] ?? '' ) );
	}
}
