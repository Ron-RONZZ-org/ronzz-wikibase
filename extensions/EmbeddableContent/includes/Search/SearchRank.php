<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Search;

/**
 * Pure relevance scoring for the entity term search — no MediaWiki runtime,
 * so the ranking can be unit-tested without a database.
 *
 * Score tiers (higher = better):
 *   exact label (100) > label prefix (80) > label CONTAINS (60) >
 *   alias exact (50) > alias prefix (40) > alias CONTAINS (30) >
 *   description CONTAINS (10).
 *
 * The term-store candidate fetch orders label/alias rows before description
 * rows; this class ranks the survivors and prefers shorter labels on a tie.
 *
 * @license GPL-2.0-or-later
 */
final class SearchRank {

	/** Wikibase TermTypeIds. */
	public const TYPE_LABEL = 1;
	public const TYPE_DESCRIPTION = 2;
	public const TYPE_ALIAS = 3;

	/**
	 * The best relevance score across one item's matched term rows.
	 *
	 * @param string $term the typed term
	 * @param string $label the item's resolved display label
	 * @param array<int,array{text:string,typeId:int}> $rows matched terms
	 */
	public static function score( string $term, string $label, array $rows ): int {
		$needle = mb_strtolower( trim( $term ) );
		$best = 0;
		foreach ( $rows as $row ) {
			$text = mb_strtolower( $row['text'] );
			$isLabel = $row['typeId'] === self::TYPE_LABEL;
			$isAlias = $row['typeId'] === self::TYPE_ALIAS;
			if ( $isLabel || $isAlias ) {
				if ( $text === $needle ) {
					$score = $isLabel ? 100 : 50;
				} elseif ( str_starts_with( $text, $needle ) ) {
					$score = $isLabel ? 80 : 40;
				} else {
					$score = $isLabel ? 60 : 30;
				}
			} else {
				$score = 10;
			}
			$best = max( $best, $score );
		}
		// A label equal to the term is the strongest possible signal even
		// when the match arrived through an alias row.
		if ( mb_strtolower( $label ) === $needle ) {
			$best = max( $best, 100 );
		}
		return $best;
	}

	/**
	 * The smallest fuzzy edit distance among an item's matched rows (0 for a
	 * direct CONTAINS match, which carries no distance).
	 *
	 * @param array<int,array{distance?:int}> $rows
	 */
	public static function distance( array $rows ): int {
		$best = 0;
		foreach ( $rows as $row ) {
			if ( isset( $row['distance'] ) ) {
				$best = $best === 0 ? (int)$row['distance'] : min( $best, (int)$row['distance'] );
			}
		}
		return $best;
	}

}
