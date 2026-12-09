<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Spec;

/**
 * Extracts the source items cited by `<ref>{{#cite:Q…}}</ref>` in a content
 * payload or its accompanying notes.
 *
 * A math expression or quotation that cites a work in its own text already
 * names the source; the AddMath/AddQuotation forms and the API then add those
 * items to the `source` provenance statements automatically, so the facts do
 * not have to be entered twice.
 *
 * Pure PHP, no MediaWiki runtime — unit-tested.
 *
 * @license GPL-2.0-or-later
 */
final class ContentSourceRefs {

	/** A `<ref>` element with its body (`name=`/`group=` tolerated). */
	private const REF_PATTERN = '~<ref\b[^>]*>(.*?)</ref>~is';

	/** A `{{#cite:Q…}}` call inside a ref body (pipe arguments tolerated). */
	private const CITE_PATTERN = '~\{\{#cite\s*:\s*(Q[1-9]\d*)~i';

	/**
	 * @param string ...$texts raw payload, post/pre notes, translation texts
	 * @return string[] distinct item ids in first-seen order
	 */
	public static function extract( string ...$texts ): array {
		$ids = [];
		foreach ( $texts as $text ) {
			if ( $text === '' || stripos( $text, '<ref' ) === false ) {
				continue;
			}
			if ( preg_match_all( self::REF_PATTERN, $text, $refs ) === false ) {
				continue;
			}
			foreach ( $refs[1] as $body ) {
				if ( preg_match_all( self::CITE_PATTERN, $body, $cites ) === false ) {
					continue;
				}
				foreach ( $cites[1] as $id ) {
					$id = strtoupper( $id );
					if ( !in_array( $id, $ids, true ) ) {
						$ids[] = $id;
					}
				}
			}
		}
		return $ids;
	}

}
