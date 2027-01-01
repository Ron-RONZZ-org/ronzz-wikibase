<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Fetch;

/**
 * The shape of a person's name as the authority search sees it: which tokens
 * are the given names and which is the family name, whether the spelling
 * uses bare initials ("R.C. Atkinson"), and whether a candidate label is
 * compatible with those initials.
 *
 * The search providers index initials spellings differently: OpenAlex
 * answers "R.C. Atkinson" and "R. C. Atkinson" with different author lists,
 * and Wikidata's entity search finds no item for either while finding
 * "Richard C. Atkinson" at once. These helpers let the cascade recognise an
 * initials query and ask again in the full-name spelling — with the
 * candidate still left for the caller to pick (an initial is ambiguous:
 * "R.C." is both Richard C. and Robert C.).
 *
 * @license GPL-2.0-or-later
 */
final class PersonNameShape {

	/**
	 * @return array{given:string[],family:string}
	 */
	public static function split( string $label ): array {
		$normalized = RecordRanker::normalize( $label );
		$tokens = array_values( array_filter(
			explode( ' ', $normalized ),
			static fn ( string $t ): bool => $t !== ''
		) );
		if ( $tokens === [] ) {
			return [ 'given' => [], 'family' => '' ];
		}
		$family = (string)array_pop( $tokens );
		return [ 'given' => $tokens, 'family' => $family ];
	}

	/**
	 * True when the spelling uses initials for every given name: "R.C.
	 * Atkinson", "J. Smith". A full name that happens to carry a middle
	 * initial ("Richard C. Atkinson") is NOT an initials query — the
	 * providers answer it directly.
	 */
	public static function isInitialsQuery( string $name ): bool {
		$given = self::split( $name )['given'];
		if ( $given === [] ) {
			return false;
		}
		foreach ( $given as $token ) {
			if ( mb_strlen( $token ) > 1 ) {
				return false;
			}
		}
		return true;
	}

	/** True when at least one given name is spelled out (not an initials stub). */
	public static function isFullName( string $label ): bool {
		foreach ( self::split( $label )['given'] as $token ) {
			if ( mb_strlen( $token ) > 1 ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a candidate label fits an initials query: same family name,
	 * same number of given tokens, and every given token is equal to or
	 * opens the same letter as the query's token.
	 */
	public static function matchesInitials( string $candidateLabel, string $queryName ): bool {
		$candidate = self::split( $candidateLabel );
		$query = self::split( $queryName );
		if ( $candidate['family'] === '' || $candidate['family'] !== $query['family'] ) {
			return false;
		}
		if ( $candidate['given'] === [] || count( $candidate['given'] ) !== count( $query['given'] ) ) {
			return false;
		}
		foreach ( $candidate['given'] as $index => $token ) {
			$queryToken = $query['given'][$index];
			if ( $token === $queryToken ) {
				continue;
			}
			if ( mb_strlen( $queryToken ) === 1
				&& mb_substr( $token, 0, 1 ) === $queryToken
				&& mb_strlen( $token ) > 1
			) {
				continue;
			}
			return false;
		}
		return true;
	}
}
