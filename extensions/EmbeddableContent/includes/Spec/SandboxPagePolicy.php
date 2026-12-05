<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Spec;

use Wikibase\DataModel\Entity\Item;

/**
 * The rules of the sandbox housekeeping job: which pages are scratch, when
 * they are stale enough to purge, and whether a sitelinked item belongs to the
 * page being purged.
 *
 * Pure (no MediaWiki runtime), unit-tested.
 *
 * @license GPL-2.0-or-later
 */
final class SandboxPagePolicy {

	/** The local sitelink site id (the same value OrphanItemDeleter uses). */
	private const SITE_ID = 'wikibase';

	/**
	 * Whether a page (namespace + title without prefix) sits under one of the
	 * sandbox prefixes. The prefix itself and every subpage (`prefix/…`) match;
	 * a title that merely starts with the same characters (`prefixFoo`) does not.
	 *
	 * @param array<int,string> $prefixes namespace id => title prefix
	 */
	public static function inSandbox( int $namespace, string $title, array $prefixes ): bool {
		$prefix = $prefixes[$namespace] ?? null;
		if ( $prefix === null ) {
			return false;
		}
		$title = self::normalize( $title );
		$prefix = self::normalize( $prefix );
		return $title === $prefix || str_starts_with( $title, $prefix . '/' );
	}

	/** Whether the last write is at or before `now - age`. */
	public static function isExpired( int $lastWriteEpoch, int $nowEpoch, int $ageSeconds ): bool {
		return $lastWriteEpoch <= $nowEpoch - $ageSeconds;
	}

	/**
	 * Whether the item belongs to the page: it must have exactly one sitelink,
	 * the local one, and that sitelink must be this page. A page's own item is
	 * otherwise a real deliverable, and is never touched.
	 */
	public static function itemBelongsToPage( Item $item, string $pageName ): bool {
		$links = $item->getSiteLinkList();
		if ( count( $links ) !== 1 || !$links->hasLinkWithSiteId( self::SITE_ID ) ) {
			return false;
		}
		return self::normalize( $links->getBySiteId( self::SITE_ID )->getPageName() )
			=== self::normalize( $pageName );
	}

	/** Page names are stored with spaces; underscore variants are equivalent. */
	private static function normalize( string $pageName ): string {
		return trim( str_replace( '_', ' ', $pageName ) );
	}

}
