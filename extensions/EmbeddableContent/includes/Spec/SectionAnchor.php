<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Spec;

/**
 * Derives the automatic link anchor of a heading from the id MediaWiki
 * generates for it.
 *
 * A heading that mixes text and inline math is still a sentence a reader can
 * name: `=== Symmetric groups $\mathcal{S}_{n}$ ===` should be linkable as
 * `#Symmetric_groups`. The generated id keeps the math
 * (`Symmetric_groups_$\mathcal{S}_{n}$`), and `{`/`}` make it unusable in a
 * wikitext fragment, so contributors had to add `{{anchor|…}}` by hand.
 *
 * The contract (pure PHP, unit-tested):
 *  - remove rendered footnote markers (`[1]`, `[2][3]`, `[nb 1]`, …) — a
 *    heading that cites a source (`=== History<ref>…</ref> ===`) otherwise
 *    gets `History[1]` as its id, and the brackets are illegal in a fragment;
 *  - remove every balanced `$…$` inline-math segment;
 *  - if nothing but separators remains — the heading is math ONLY — keep the
 *    math, because stripping it would leave no anchor at all;
 *  - replace the characters that cannot appear in a wikitext fragment
 *    (`# < > [ ] | { }`) with `_`, collapse runs of `_`, and trim `_` from
 *    the ends.
 *
 * A heading that needs no normalisation returns its own id; callers skip the
 * injection then. An explicit `{{anchor|…}}` always wins over this value.
 *
 * @license GPL-2.0-or-later
 */
final class SectionAnchor {

	/** The characters that cannot appear in a wikitext link fragment. */
	private const ILLEGAL_CHARS = [ '#', '<', '>', '[', ']', '|', '{', '}' ];

	/**
	 * A rendered footnote marker: `[1]`, `[1][2]`, `[nb 1]` / `[nb_1]` (a
	 * named ref group), and the optional group prefix MediaWiki puts before
	 * the number. The brackets of a marker are illegal in a fragment, so a
	 * cited heading would otherwise be linked as `History_1`, never
	 * `History`.
	 */
	private const FOOTNOTE_MARKER_PATTERN = '/\[\s*(?:[^\[\]\d]+[\s_]+)?\d+\s*\]/u';

	/**
	 * @param string $headingId the heading id as rendered (HTML entities
	 *  already decoded)
	 * @return string the automatic anchor, or '' for an empty id
	 */
	public static function fromHeadingId( string $headingId ): string {
		$text = trim( $headingId );
		if ( $text === '' ) {
			return '';
		}
		$text = self::stripFootnoteMarkers( $text );
		$anchor = self::normalize( self::stripMath( $text ) );
		if ( $anchor === '' ) {
			// The heading is math only — stripping it would leave nothing.
			$anchor = self::normalize( $text );
		}
		return $anchor;
	}

	/**
	 * Removes the rendered `[n]` citation markers from a heading id.
	 *
	 * A heading whose text carries a `<ref>` gets the marker in its generated
	 * id (`History[1]`), because the id is derived from the rendered text.
	 * The marker is not part of the heading a reader would name, so it is
	 * dropped before the fragment rules run. A literal `[1]` in a heading is
	 * indistinguishable at this layer; add `{{anchor|…}}` when the brackets
	 * are meant to stay.
	 */
	private static function stripFootnoteMarkers( string $text ): string {
		return preg_replace( self::FOOTNOTE_MARKER_PATTERN, '', $text ) ?? $text;
	}

	/**
	 * Removes balanced `$…$` segments. An escaped `\$` is a literal dollar
	 * (the math help page's price convention) and never opens a segment.
	 */
	private static function stripMath( string $text ): string {
		$stripped = preg_replace( '/(?<!\\\\)\$[^$]*\$/', '', $text );
		return $stripped ?? $text;
	}

	/** Replaces illegal characters, collapses `_` runs and trims them. */
	private static function normalize( string $text ): string {
		$text = str_replace( self::ILLEGAL_CHARS, '_', $text );
		$text = preg_replace( '/\s+/u', '_', $text ) ?? $text;
		$text = preg_replace( '/_+/u', '_', $text ) ?? $text;
		return trim( $text, '_' );
	}

}
