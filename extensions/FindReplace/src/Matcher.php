<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\FindReplace;

/**
 * Occurrence matching and case-aware replacement — the pure engine behind
 * Special:FindReplace. No MediaWiki runtime so it is unit-testable.
 *
 * A match is `[start, length, matched, score, variant]`; `variant` is the
 * case shape of the matched text relative to the search term
 * (lower/capitalized/upper/unknown). Replacement uses that shape when
 * "Auto capitalisation" is on: "number sequence" → "scalar sequence",
 * "Number sequence" → "Scalar sequence", "NUMBER SEQUENCE" → "SCALAR SEQUENCE".
 * A partial case ("Number Sequence") returns null from replacementFor, so the
 * caller surfaces it for manual resolution instead of guessing.
 *
 * @license GPL-2.0-or-later
 */
final class Matcher {

	public const VARIANT_LOWER = 'lower';
	public const VARIANT_CAPITALIZED = 'capitalized';
	public const VARIANT_UPPER = 'upper';
	public const VARIANT_UNKNOWN = 'unknown';

	/** Upper bound on the text a fuzzy scan will walk (bytes). */
	public const FUZZY_TEXT_LIMIT = 200_000;

	/**
	 * @param string $text
	 * @param string $term
	 * @param bool $regex
	 * @param bool $ignoreCase
	 * @param int $fuzzy 0 = exact; 1..100 = minimum similar_text score
	 * @return list<array{start:int,length:int,matched:string,score:int,variant:string}>
	 */
	public static function find(
		string $text,
		string $term,
		bool $regex,
		bool $ignoreCase,
		int $fuzzy = 0
	): array {
		if ( $term === '' ) {
			return [];
		}
		$matches = $regex
			? self::regexMatches( $text, $term, $ignoreCase )
			: self::literalMatches( $text, $term, $ignoreCase );
		if ( $fuzzy > 0 && strlen( $text ) <= self::FUZZY_TEXT_LIMIT ) {
			$matches = self::mergeFuzzy( $matches, $text, $term, $fuzzy );
		}
		$result = [];
		foreach ( $matches as $m ) {
			$m['variant'] = self::caseVariant( $m['matched'], $term );
			$result[] = $m;
		}
		usort( $result, static fn ( array $a, array $b ): int => $a['start'] <=> $b['start'] );
		return $result;
	}

	/** @return list<array{start:int,length:int,matched:string,score:int}> */
	private static function literalMatches( string $text, string $term, bool $ignoreCase ): array {
		$out = [];
		$needle = $term;
		$haystack = $text;
		$len = strlen( $needle );
		$offset = 0;
		while ( $offset <= strlen( $haystack ) ) {
			$pos = $ignoreCase
				? stripos( $haystack, $needle, $offset )
				: strpos( $haystack, $needle, $offset );
			if ( $pos === false ) {
				break;
			}
			$out[] = [
				'start' => $pos,
				'length' => $len,
				'matched' => substr( $haystack, $pos, $len ),
				'score' => 100,
			];
			$offset = $pos + max( 1, $len );
		}
		return $out;
	}

	/** @return list<array{start:int,length:int,matched:string,score:int}> */
	private static function regexMatches( string $text, string $pattern, bool $ignoreCase ): array {
		$regex = '/' . $pattern . '/' . ( $ignoreCase ? 'iu' : 'u' );
		$result = @preg_match_all( $regex, $text, $all, PREG_OFFSET_CAPTURE );
		if ( $result === false || $result === 0 ) {
			return [];
		}
		$out = [];
		foreach ( $all[0] as [ $matched, $offset ] ) {
			if ( $matched === '' ) {
				continue;
			}
			$out[] = [
				'start' => $offset,
				'length' => strlen( $matched ),
				'matched' => $matched,
				'score' => 100,
			];
		}
		return $out;
	}

	/**
	 * Add approximate (similar_text) windows that score at least $threshold,
	 * skipping windows that overlap an existing exact match.
	 *
	 * @param list<array{start:int,length:int,matched:string,score:int}> $matches
	 * @return list<array{start:int,length:int,matched:string,score:int}>
	 */
	private static function mergeFuzzy( array $matches, string $text, string $term, int $threshold ): array {
		$len = strlen( $term );
		if ( $len === 0 ) {
			return $matches;
		}
		$covered = [];
		foreach ( $matches as $m ) {
			$covered[] = [ $m['start'], $m['start'] + $m['length'] ];
		}
		$textLen = strlen( $text );
		for ( $i = 0; $i + $len <= $textLen; $i++ ) {
			$window = substr( $text, $i, $len );
			$pct = 0.0;
			similar_text( $window, $term, $pct );
			if ( $pct < $threshold ) {
				continue;
			}
			$overlaps = false;
			foreach ( $covered as [ $start, $end ] ) {
				if ( $i < $end && $i + $len > $start ) {
					$overlaps = true;
					break;
				}
			}
			if ( $overlaps ) {
				continue;
			}
			$matches[] = [
				'start' => $i,
				'length' => $len,
				'matched' => $window,
				'score' => (int)round( $pct ),
			];
			$covered[] = [ $i, $i + $len ];
		}
		return $matches;
	}

	public static function caseVariant( string $matched, string $term ): string {
		if ( $matched === mb_strtolower( $term ) ) {
			return self::VARIANT_LOWER;
		}
		if ( $matched === self::capitalize( $term ) ) {
			return self::VARIANT_CAPITALIZED;
		}
		if ( $matched === mb_strtoupper( $term ) ) {
			return self::VARIANT_UPPER;
		}
		return self::VARIANT_UNKNOWN;
	}

	/**
	 * The replacement for one match under the auto-capitalisation rule.
	 * Returns null when the match's case cannot be derived automatically.
	 */
	public static function replacementFor(
		string $matched,
		string $term,
		string $new,
		bool $autoCase
	): ?string {
		if ( !$autoCase ) {
			return $new;
		}
		return match ( self::caseVariant( $matched, $term ) ) {
			self::VARIANT_LOWER => mb_strtolower( $new ),
			self::VARIANT_CAPITALIZED => self::capitalize( $new ),
			self::VARIANT_UPPER => mb_strtoupper( $new ),
			default => null,
		};
	}

	public static function capitalize( string $text ): string {
		if ( $text === '' ) {
			return $text;
		}
		$first = mb_substr( $text, 0, 1 );
		return mb_strtoupper( $first ) . mb_substr( $text, 1 );
	}
}
