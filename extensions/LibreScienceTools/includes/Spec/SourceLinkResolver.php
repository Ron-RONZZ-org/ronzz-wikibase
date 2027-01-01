<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Spec;

use LibreScienceTools\LibreScienceToolsConfig;
use MediaWiki\Title\Title;

/**
 * MediaWiki-bound resolver for SourceLinkSnippets: reads the item's sitelink
 * (the Source: page title + its canonical URL), the author-year caption and
 * the Item: page URL, then delegates the shape to the pure builder.
 *
 * Best-effort contract: a missing sitelink, an unresolvable caption or a
 * failing lookup yields a partial result (cite + qid, no mention keys) —
 * never an error, so a create/update result is never lost over a link.
 *
 * @license GPL-2.0-or-later
 */
final class SourceLinkResolver {

	/**
	 * @return array<string,string> the SourceLinkSnippets links block
	 */
	public static function forItem( string $qid, LibreScienceToolsConfig $config ): array {
		$sourcePageTitle = null;
		$pageUrl = null;
		$page = null;
		try {
			$page = ItemPageTitle::forItem( $qid );
		} catch ( \Throwable $e ) {
			$page = null;
		}
		if ( $page instanceof Title ) {
			$sourcePageTitle = $page->getPrefixedText();
			$pageUrl = $page->getCanonicalURL();
		}

		$authorYear = null;
		try {
			$authorYear = AuthorYearMention::caption( $config, $qid );
		} catch ( \Throwable $e ) {
			$authorYear = null;
		}

		$itemUrl = null;
		try {
			$itemTitle = Title::newFromText( 'Item:' . $qid );
			if ( $itemTitle instanceof Title ) {
				$itemUrl = $itemTitle->getCanonicalURL();
			}
		} catch ( \Throwable $e ) {
			$itemUrl = null;
		}

		return SourceLinkSnippets::build( $qid, $sourcePageTitle, $authorYear, $pageUrl, $itemUrl );
	}
}
