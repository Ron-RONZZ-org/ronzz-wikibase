<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Search;

/**
 * Pure relevance ranking for classic-page title suggestions — no MediaWiki
 * runtime, so the ranking is unit-testable without a database.
 *
 * Score tiers: exact title > title prefix > title CONTAINS; on a tie the
 * earlier match position wins, then the shorter title, then alphabetical.
 *
 * @license GPL-2.0-or-later
 */
final class TitleSuggestionRanker {

	/**
	 * @param array<int,array{title:string,namespace?:int,url?:string}> $rows
	 * @param string $term the typed search term
	 * @param int $limit maximum results
	 * @return array<int,array{title:string,namespace?:int,url?:string}>
	 */
	public static function rank( array $rows, string $term, int $limit = 10 ): array {
		$needle = mb_strtolower( trim( $term ) );
		if ( $needle === '' || $limit <= 0 ) {
			return [];
		}
		$scored = [];
		foreach ( $rows as $row ) {
			$title = (string)( $row['title'] ?? '' );
			if ( $title === '' ) {
				continue;
			}
			$haystack = mb_strtolower( $title );
			$position = mb_strpos( $haystack, $needle );
			if ( $position === false ) {
				continue;
			}
			$prefix = str_starts_with( $haystack, $needle );
			$exact = $haystack === $needle;
			$scored[] = [
				'row' => $row,
				'score' => $exact ? 300 : ( $prefix ? 200 : 100 ),
				'position' => $position,
				'length' => mb_strlen( $title ),
			];
		}
		usort( $scored, static function ( array $a, array $b ): int {
			if ( $a['score'] !== $b['score'] ) {
				return $b['score'] <=> $a['score'];
			}
			if ( $a['position'] !== $b['position'] ) {
				return $a['position'] <=> $b['position'];
			}
			if ( $a['length'] !== $b['length'] ) {
				return $a['length'] <=> $b['length'];
			}
			return strcasecmp( (string)$a['row']['title'], (string)$b['row']['title'] );
		} );
		$result = [];
		foreach ( array_slice( $scored, 0, $limit ) as $entry ) {
			$result[] = $entry['row'];
		}
		return $result;
	}
}
