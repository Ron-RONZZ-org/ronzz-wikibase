<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Spec;

/**
 * The canonical LLM-context companion of a Source item.
 *
 * A companion is a File page holding the Source's full text (Markdown or
 * plain text), derived from the Source item's English label by ONE
 * deterministic rule — no Wikibase item and no sitelink, so the companion is
 * always found by its name and never drifts out of sync with a statement:
 *
 *   File:<Source item English label> (LLM context).txt
 *
 * `.txt` (not `.md`): `txt` is already an allowed upload extension on every
 * instance and needs no MIME-map change.
 *
 * The title is derived from the label sanitized the same way as any classic
 * page title (`LabelSanitizer::normalizeForTitle`); MediaWiki canonicalizes
 * the first letter when the Title object is built (`Title::newFromText`).
 *
 * Pure PHP (no MediaWiki runtime) — unit-tested by
 * tests/Unit/Spec/SourceCompanionTest.php.
 *
 * @license GPL-2.0-or-later
 */
final class SourceCompanion {

	/** Appended to the Source item's label to form the companion's file name. */
	public const TITLE_SUFFIX = ' (LLM context).txt';

	/** Namespace prefix of a companion File title. */
	public const TITLE_PREFIX = 'File:';

	/** The label marker, as it also appears inside the title suffix. */
	public const LABEL_MARKER = '(LLM context)';

	/**
	 * The canonical companion File title for a Source item label, or '' when
	 * the label cannot be used as a page title (empty after sanitization).
	 */
	public static function titleForLabel( string $label ): string {
		$base = LabelSanitizer::normalizeForTitle( $label );
		// A label that already carries the marker (a companion reused as a
		// Source label) must never grow the suffix twice.
		$base = (string)preg_replace(
			'/\s*' . preg_quote( self::LABEL_MARKER, '/' ) . '$/i',
			'',
			$base
		);
		$base = trim( $base );
		if ( $base === '' ) {
			return '';
		}
		return self::TITLE_PREFIX . $base . self::TITLE_SUFFIX;
	}

	/**
	 * Whether a prefixed page name (`File:…`) is a canonical companion title.
	 */
	public static function isCompanionTitle( string $prefixed ): bool {
		$prefixed = trim( $prefixed );
		if ( stripos( $prefixed, self::TITLE_PREFIX ) !== 0 ) {
			return false;
		}
		$name = substr( $prefixed, strlen( self::TITLE_PREFIX ) );
		$suffixLength = strlen( self::TITLE_SUFFIX );
		if ( strlen( $name ) <= $suffixLength ) {
			return false;
		}
		if ( str_ends_with( strtolower( $name ), strtolower( self::TITLE_SUFFIX ) ) === false ) {
			return false;
		}
		// "File: (LLM context).txt" has no label part and is not a companion.
		return trim( substr( $name, 0, strlen( $name ) - $suffixLength ) ) !== '';
	}

	/**
	 * The File page prose stating where the companion's text comes from. The
	 * caller supplies its own provenance sentence — the text is embedded
	 * verbatim, so the page never claims "OCR" unless the extraction really
	 * was one.
	 *
	 * @param string $itemId the Source item id the companion belongs to
	 * @param string $provenance one sentence naming the derivation origin
	 */
	public static function pageText( string $itemId, string $provenance ): string {
		$itemId = trim( $itemId );
		$provenance = trim( $provenance );
		$lines = [];
		$lines[] = $itemId !== ''
			? 'LLM context text of the source item [[Item:' . $itemId . ']].'
			: 'LLM context text of a source item.';
		if ( $provenance !== '' ) {
			$lines[] = $provenance;
		}
		return implode( "\n", $lines ) . "\n";
	}
}
