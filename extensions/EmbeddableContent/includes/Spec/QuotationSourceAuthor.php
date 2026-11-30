<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Spec;

use EmbeddableContent\Content\ProvenanceWikitext;
use Wikibase\DataModel\Entity\Item;
use Wikibase\DataModel\Entity\ItemId;
use Wikibase\DataModel\Services\Lookup\EntityLookup;

/**
 * AddQuotation author inheritance: when `attributedTo` is blank and one or
 * more `source` items are given, copy the union of their `attributed to` (P6)
 * values.
 *
 * Sources are a comma/semicolon-separated list. Every source is loaded; its
 * authors are unioned (deduplicated, order-preserving) so a quotation citing
 * two works by the same author (plus a third author) is attributed to all of
 * them. A source with no author contributes nothing; a lookup failure is
 * logged and never fatal. No author is ever guessed: the union is the stored
 * data, not a choice.
 *
 * @license GPL-2.0-or-later
 */
final class QuotationSourceAuthor {

	/**
	 * @param array<string,mixed> $record the flow record (mutated in place)
	 * @param EntityLookup $lookup the local entity lookup
	 * @param string|null $authorPropertyId the `attributed to` property id
	 * @param callable(string,string):void|null $logWarning receives
	 *        (sourceId, errorMessage) on a lookup failure
	 * @return null always (kept for call-site compatibility)
	 */
	public static function inherit(
		array &$record,
		EntityLookup $lookup,
		?string $authorPropertyId,
		?callable $logWarning = null
	): ?string {
		if ( trim( (string)( $record['attributedTo'] ?? '' ) ) !== '' ) {
			return null;
		}
		$sources = ItemIdList::split( (string)( $record['source'] ?? '' ) );
		if ( $sources === [] || $authorPropertyId === null || $authorPropertyId === '' ) {
			return null;
		}

		$authors = [];
		foreach ( $sources as $source ) {
			if ( preg_match( '/^Q[1-9]\d*$/', $source ) !== 1 ) {
				continue;
			}
			try {
				$item = $lookup->getEntity( new ItemId( $source ) );
			} catch ( \Throwable $e ) {
				if ( $logWarning !== null ) {
					$logWarning( $source, $e->getMessage() );
				}
				continue;
			}
			if ( !$item instanceof Item ) {
				continue;
			}
			foreach ( ProvenanceWikitext::entityIds( $item, $authorPropertyId ) as $author ) {
				if ( preg_match( '/^Q[1-9]\d*$/i', $author ) === 1 ) {
					$authors[strtoupper( $author )] = strtoupper( $author );
				}
			}
		}

		if ( $authors !== [] ) {
			$record['attributedTo'] = implode( ', ', array_values( $authors ) );
		}
		return null;
	}
}
