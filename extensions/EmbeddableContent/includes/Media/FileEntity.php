<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Media;

use Wikibase\DataModel\Entity\Item;
use Wikibase\DataModel\Entity\ItemId;
use Wikibase\Repo\WikibaseRepo;

/**
 * "File: entity" detection: an item representing a media file.
 *
 * One-item-per-file identity is the item's `wikibase` sitelink pointing into
 * the File: namespace (the same identity `ItemIdentityPolicy` and
 * `ImageItemCreator` use), so legacy items predating the image class are
 * covered too. Used by:
 *  - `Special:AddMath`'s `describes` combobox (search exclusion), and
 *  - the create/update validation of that field (a File item is never the
 *    concept a mathematical expression is about).
 *
 * `isFileSitelink`/`isFileItem` are pure; `fileItemIds` loads the entities
 * (MediaWiki runtime).
 *
 * @license GPL-2.0-or-later
 */
final class FileEntity {

	/** Sitelink site id of the local wiki. */
	private const SITE_ID = 'wikibase';

	/**
	 * Whether a sitelink page name points into the File: namespace.
	 */
	public static function isFileSitelink( ?string $pageName ): bool {
		return $pageName !== null && preg_match( '/^File:/i', $pageName ) === 1;
	}

	/** The item's `wikibase` sitelink page name, or null. */
	public static function sitelinkPage( Item $item ): ?string {
		$links = $item->getSiteLinkList();
		return $links->hasLinkWithSiteId( self::SITE_ID )
			? $links->getBySiteId( self::SITE_ID )->getPageName()
			: null;
	}

	/** Whether the item represents a File: page. */
	public static function isFileItem( Item $item ): bool {
		return self::isFileSitelink( self::sitelinkPage( $item ) );
	}

	/**
	 * The File-entity item ids in a comma/semicolon-separated id list.
	 *
	 * Best-effort: an unreadable or missing item is ignored (the caller's own
	 * item-id validation runs first). MediaWiki runtime.
	 *
	 * @return string[] the offending ids, in input order, deduplicated
	 */
	public static function fileItemIds( string $list ): array {
		$offending = [];
		foreach ( preg_split( '/[,;]/', $list ) ?: [] as $token ) {
			$id = strtoupper( trim( $token ) );
			if ( preg_match( '/^Q[1-9]\d*$/', $id ) !== 1 ) {
				continue;
			}
			try {
				$entity = WikibaseRepo::getEntityLookup()->getEntity( new ItemId( $id ) );
			} catch ( \Throwable $e ) {
				continue;
			}
			if ( $entity instanceof Item && self::isFileItem( $entity ) ) {
				$offending[] = $id;
			}
		}
		return array_values( array_unique( $offending ) );
	}

}
