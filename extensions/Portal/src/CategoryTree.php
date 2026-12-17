<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Portal;

/**
 * Pure category-graph helpers for Special:Browse.
 *
 * The browse root is defined by the issue text: categories that do not belong
 * to any other category. Hidden categories (maintenance buckets, tracking
 * categories) are never offered as roots.
 *
 * @license GPL-2.0-or-later
 */
final class CategoryTree {

	/**
	 * @param string[] $categoryNames every category present in the category table
	 * @param array<string,string[]> $parentsByChild child dbkey => parent dbkeys
	 * @param string[] $hiddenNames hidden category dbkeys
	 * @return string[] root dbkeys, case-insensitively sorted
	 */
	public static function roots(
		array $categoryNames,
		array $parentsByChild,
		array $hiddenNames
	): array {
		$hidden = array_fill_keys( $hiddenNames, true );
		$roots = [];
		foreach ( $categoryNames as $name ) {
			if ( isset( $hidden[$name] ) ) {
				continue;
			}
			$parents = array_filter(
				$parentsByChild[$name] ?? [],
				static fn ( string $parent ): bool => $parent !== $name
			);
			if ( $parents === [] ) {
				$roots[] = $name;
			}
		}
		usort( $roots, static fn ( string $a, string $b ): int => strcasecmp( $a, $b ) );
		return array_values( array_unique( $roots ) );
	}
}
