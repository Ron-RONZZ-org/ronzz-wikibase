<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Spec;

/**
 * Pure helpers behind the content lint's "Repair" target: the edit scope
 * (section or full page), the contiguous line span to select and the rules
 * that name the repair in the edit summary.
 *
 * The MediaWiki-bound half (resolving the core section list and building the
 * edit URL) is `Lint\LintRepair`; this class holds the decisions so they can
 * be unit-tested without a MediaWiki runtime.
 *
 * @license GPL-2.0-or-later
 */
final class ContentLintRepair {

	/**
	 * Distinct problem rules in report order (used in the edit summary).
	 *
	 * @param array<int,array<string,mixed>> $problems
	 * @return string[]
	 */
	public static function rules( array $problems ): array {
		$rules = [];
		foreach ( $problems as $problem ) {
			$rule = (string)$problem['rule'];
			if ( !in_array( $rule, $rules, true ) ) {
				$rules[] = $rule;
			}
		}
		return $rules;
	}

	/**
	 * The contiguous line span to select: the first and the last offending
	 * line. Null when there are no problems.
	 *
	 * @param array<int,array<string,mixed>> $problems
	 * @return array{0:int,1:int}|null
	 */
	public static function lines( array $problems ): ?array {
		if ( $problems === [] ) {
			return null;
		}
		$lines = array_map(
			static fn ( array $problem ): int => (int)$problem['line'],
			$problems
		);
		return [ min( $lines ), max( $lines ) ];
	}

	/**
	 * The section a byte offset belongs to: the last section (core's
	 * `Parser::getFlatSectionInfo()` shape: `index`, `offset`, …) that starts
	 * at or before $offset. Null when $sections is empty.
	 *
	 * @param array<int,array<string,mixed>> $sections
	 * @return array<string,mixed>|null
	 */
	public static function sectionForOffset( array $sections, int $offset ): ?array {
		$best = null;
		foreach ( $sections as $section ) {
			if ( (int)( $section['offset'] ?? 0 ) <= $offset ) {
				$best = $section;
			}
		}
		return $best;
	}

	/**
	 * The ONE section holding every problem, or null when the problems span
	 * more than one section (the repair then falls back to the full page).
	 *
	 * @param array<int,array<string,mixed>> $sections
	 * @param array<int,array<string,mixed>> $problems
	 * @return array<string,mixed>|null
	 */
	public static function singleSection( array $sections, array $problems ): ?array {
		if ( $problems === [] || $sections === [] ) {
			return null;
		}
		$found = null;
		foreach ( $problems as $problem ) {
			$section = self::sectionForOffset( $sections, (int)$problem['offset'] );
			if ( $section === null ) {
				return null;
			}
			if ( $found === null ) {
				$found = $section;
				continue;
			}
			if ( (string)$found['index'] !== (string)$section['index'] ) {
				return null;
			}
		}
		return $found;
	}

	/**
	 * 1-based page line number at a byte offset (1 for offset 0).
	 */
	public static function lineAtOffset( string $text, int $offset ): int {
		$offset = max( 0, min( $offset, strlen( $text ) ) );
		return substr_count( substr( $text, 0, $offset ), "\n" ) + 1;
	}
}
