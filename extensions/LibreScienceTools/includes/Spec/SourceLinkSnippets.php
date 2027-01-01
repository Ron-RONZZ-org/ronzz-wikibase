<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Spec;

/**
 * Ready-to-use wikitext snippets for one source item.
 *
 * The ONE builder of the `links` block action=addsource returns (create,
 * update, duplicate and collision outcomes), so a machine client that has
 * just created or updated a source gets exactly what it needs to mention or
 * cite it:
 *
 *   - `mention`       [[Source:<page title>|name-author]] — the LW8
 *                     author-year mention (renders the current italic
 *                     author-year at parse time)
 *   - `mentionPlain`  [[Source:<page title>]]
 *   - `authorYear`    the caption the mention renders today (omitted when
 *                     the item has no resolvable author/year; the mention
 *                     then falls back to the italic page title)
 *   - `cite`          <ref>{{#cite:Q…}}</ref>
 *   - `pageUrl`       canonical URL of the Source: page
 *   - `itemUrl`       canonical URL of the Item: page
 *
 * Pure: the caller supplies the already-resolved page title, canonical URLs
 * and the author-year caption, so the shape is unit-testable without
 * MediaWiki. The mention keys are omitted when the item has no Source:
 * page (an item created outside the AddSource flows).
 *
 * @license GPL-2.0-or-later
 */
final class SourceLinkSnippets {

	/**
	 * @param string $qid the item ID (Q…)
	 * @param string|null $sourcePageTitle prefixed title of the sitelinked
	 *   Source: page (`Source:<label>`), or null when the item has none
	 * @param string|null $authorYear the caption AuthorYearMention::caption()
	 *   derives (`Family (Year)`), or null when it cannot be derived
	 * @param string|null $pageUrl canonical URL of the Source: page
	 * @param string|null $itemUrl canonical URL of the item page
	 * @return array<string,string>
	 */
	public static function build(
		string $qid,
		?string $sourcePageTitle,
		?string $authorYear,
		?string $pageUrl,
		?string $itemUrl
	): array {
		$links = [ 'qid' => $qid ];

		$title = $sourcePageTitle !== null ? trim( $sourcePageTitle ) : '';
		if ( $title !== '' ) {
			$links['sourcePage'] = $title;
			$links['mention'] = '[[' . $title . '|name-author]]';
			$links['mentionPlain'] = '[[' . $title . ']]';
			if ( $authorYear !== null && $authorYear !== '' ) {
				$links['authorYear'] = $authorYear;
			}
			if ( $pageUrl !== null && $pageUrl !== '' ) {
				$links['pageUrl'] = $pageUrl;
			}
		}

		$links['cite'] = '<ref>{{#cite:' . $qid . '}}</ref>';
		if ( $itemUrl !== null && $itemUrl !== '' ) {
			$links['itemUrl'] = $itemUrl;
		}
		return $links;
	}
}
