<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Spec;

/**
 * Is a licence item an OPEN licence?
 *
 * The instance's `open licence` class classifies every licence that grants
 * the right to reuse, modify and redistribute the work (`classes.csv` row
 * `open licence` / `licence ouverte` / `malferma permesilo`; the seed
 * preseed `open` flag writes `instance of` → that class, idempotently, see
 * `docs/decisions/open-licence-vocabulary.md`). The pure rule reads the
 * licence item's `instance of` targets and answers "yes" when ONE target's
 * English label is `open licence`.
 *
 * The resolved class item (`Q5265` on librescience.org, overridable via the
 * config key `openLicenceClass`) is honoured directly so the lookup is a
 * single statement read and costs no target-item load — a cheaper path that
 * never weakens the label check: any other target whose English label is
 * `open licence` matches too.
 *
 * `companionInternal()` is the LLM-context companion's gate: internal iff
 * the derivation access entry is NOT public AND neither the work's own
 * licence nor the access-file item's licence is an open licence.
 *
 * Pure PHP (no MediaWiki runtime) — unit-tested by
 * tests/Unit/Spec/OpenLicenceTest.php.
 *
 * @license GPL-2.0-or-later
 */
final class OpenLicence {

	/** The English label of the open-licence class item. */
	public const OPEN_LABEL = 'open licence';

	/** The resolved class item id on librescience.org (config fallback). */
	public const RESOLVED_CLASS_ID = 'Q5265';

	/** Whether a label is the open-licence class label (case-insensitive). */
	public static function isOpenLabel( string $label ): bool {
		return strtolower( trim( $label ) ) === self::OPEN_LABEL;
	}

	/**
	 * Whether a licence item is an open licence.
	 *
	 * @param string[] $instanceOfQids the licence item's `instance of` targets
	 * @param array<string,string> $labelByQid English label per target qid
	 *   (a target without a resolved label is simply unmatched)
	 * @param string $resolvedClassId the config-resolved open-licence class
	 *   item id (empty disables the id shortcut)
	 */
	public static function isOpenLicenceStatement(
		array $instanceOfQids,
		array $labelByQid,
		string $resolvedClassId = self::RESOLVED_CLASS_ID
	): bool {
		$resolved = strtoupper( trim( $resolvedClassId ) );
		$labels = [];
		foreach ( $labelByQid as $qid => $label ) {
			$labels[strtoupper( trim( (string)$qid ) )] = (string)$label;
		}
		foreach ( $instanceOfQids as $qid ) {
			$normalized = strtoupper( trim( (string)$qid ) );
			if ( $normalized === '' ) {
				continue;
			}
			if ( $resolved !== '' && $normalized === $resolved ) {
				return true;
			}
			if ( isset( $labels[$normalized] ) && self::isOpenLabel( $labels[$normalized] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The companion gate: a companion is internal iff the derivation access
	 * entry is NOT public AND neither the work's licence nor the access-file
	 * entry's licence is an open licence.
	 */
	public static function companionInternal(
		bool $entryPublic,
		bool $sourceLicenceOpen,
		bool $entryLicenceOpen
	): bool {
		return !$entryPublic && !$sourceLicenceOpen && !$entryLicenceOpen;
	}
}
