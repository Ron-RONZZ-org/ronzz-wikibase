<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Flow;

use EmbeddableContent\Spec\RedirectTarget;
use MediaWiki\Content\TextContent;
use MediaWiki\Page\WikiPage;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;

/**
 * Sends the post-save navigation for a NEW plain `#REDIRECT [[Target]]` page
 * straight to the target (one hop), instead of first landing on the redirect
 * page.
 *
 * `PageSaveComplete` remembers the target; `BeforePageRedirect` rewrites the
 * editor's post-save redirect. The marker is request-local, so it only ever
 * changes the redirect produced by the save that set it.
 *
 * @license GPL-2.0-or-later
 */
final class RedirectNavigation {

	private static ?string $targetUrl = null;

	/**
	 * @param mixed $wikiPage
	 * @param mixed $flags
	 * @param mixed $revisionRecord
	 */
	public static function remember( $wikiPage, $flags, $revisionRecord ): void {
		self::$targetUrl = null;
		if ( !$wikiPage instanceof WikiPage
			|| !$revisionRecord instanceof RevisionRecord
			|| ( (int)$flags & EDIT_NEW ) === 0
		) {
			return;
		}
		$title = $wikiPage->getTitle();
		if ( $title === null ) {
			return;
		}
		try {
			$content = $revisionRecord->getContent( SlotRecord::MAIN );
		} catch ( \Throwable $e ) {
			return;
		}
		if ( !$content instanceof TextContent ) {
			return;
		}
		$target = RedirectTarget::parse( $content->getText() );
		if ( $target === null ) {
			return;
		}
		[ $pageText, $fragment ] = RedirectTarget::split( $target );
		$targetTitle = Title::newFromText( $pageText );
		if ( $targetTitle === null || $targetTitle->getPrefixedText() === $title->getPrefixedText() ) {
			return;
		}
		$url = $targetTitle->getFullURL();
		if ( $fragment !== null && $fragment !== '' ) {
			$url .= '#' . $fragment;
		}
		self::$targetUrl = $url;
	}

	/**
	 * Rewrite the post-save redirect when a new plain redirect page set one.
	 *
	 * @param string &$redirect
	 * @return bool true when the redirect was rewritten
	 */
	public static function apply( string &$redirect ): bool {
		if ( self::$targetUrl === null ) {
			return false;
		}
		$redirect = self::$targetUrl;
		self::$targetUrl = null;
		return true;
	}
}
