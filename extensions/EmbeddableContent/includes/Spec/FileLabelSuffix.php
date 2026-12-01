<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Spec;

/**
 * The " (File)" disambiguation suffix of a File: page's item label.
 *
 * The image item for `File:Logic.png` is labelled "Logic" — the same label a
 * Main-namespace article item can carry, which makes the AddMath `describes`
 * combobox suggest an image item for a mathematical concept and makes the
 * item lists ambiguous. The suffix keeps file items recognisable ("Logic
 * (File)") without changing the file's own page title.
 *
 * Idempotent: a label already ending with the suffix (case-insensitively) is
 * returned unchanged, so a re-run of the backfill cannot nest it.
 *
 * Pure, unit-tested.
 *
 * @license GPL-2.0-or-later
 */
final class FileLabelSuffix {

	/** The suffix, including its leading space. */
	public const SUFFIX = ' (File)';

	/**
	 * @param string $label the base label (the file name without extension,
	 *  or an already-suffixed label)
	 * @return string the label with the suffix; '' for an empty input
	 */
	public static function apply( string $label ): string {
		$label = trim( $label );
		if ( $label === '' ) {
			return '';
		}
		if ( str_ends_with( strtolower( $label ), strtolower( self::SUFFIX ) ) ) {
			return $label;
		}
		return rtrim( $label ) . self::SUFFIX;
	}

}
