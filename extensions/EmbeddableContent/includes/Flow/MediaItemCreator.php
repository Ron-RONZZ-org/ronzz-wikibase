<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Flow;

use MediaWiki\Content\TextContent;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MediaWikiServices;
use MediaWiki\Page\WikiPage;
use MediaWiki\User\UserIdentity;

/**
 * Auto-creates the sitelinked item for a NEW Animation: page (the reverse
 * direction: the page exists, its semantic item does not).
 *
 * Only a complete HTML document is itemized (a `.js` library or a docs page
 * keeps no item). The item is created by AnimationItemWriter with the page's
 * leaf title + " (Animation)" as its label, the `<meta name="description">`
 * as its description, `instance of animation`, and the sitelink — the facts
 * are filled later through Special:UpdateAnimationInfo (the page shows the
 * missing-authorship banner until then).
 *
 * Never fatal: the page save must succeed even when the item cannot be
 * created, so failures are logged at WARNING.
 *
 * @license GPL-2.0-or-later
 */
final class MediaItemCreator {

	/** Re-entrancy guard: creating the item saves an Item: page (same hook). */
	private static bool $inProgress = false;

	public static function handle( WikiPage $wikiPage, UserIdentity $user, int $flags ): void {
		if ( ( $flags & EDIT_NEW ) === 0 ) {
			return;
		}
		$title = $wikiPage->getTitle();
		if ( $title === null || str_ends_with( strtolower( $title->getText() ), '.js' ) || $title->isRedirect() ) {
			return;
		}
		$content = $wikiPage->getContent();
		if ( !$content instanceof TextContent ) {
			return;
		}
		$text = $content->getText();
		$services = MediaWikiServices::getInstance();
		$registry = $services->get( 'EmbeddableContent.MediaNamespaceRegistry' );
		if ( !$registry instanceof \EmbeddableContent\Media\MediaNamespaceRegistry ) {
			return;
		}
		$namespace = $registry->forTitle( $title );
		if ( $namespace === null || !$namespace->itemizes( $text ) ) {
			return;
		}
		if ( self::$inProgress ) {
			return;
		}
		self::$inProgress = true;
		try {
			$writer = $services->get( 'EmbeddableContent.MediaItemWriter' );
			if ( !$writer instanceof MediaItemWriter ) {
				return;
			}
			if ( $writer->itemIdForTitle( $title ) !== null ) {
				return;
			}
			$writer->createOrReuse(
				$title,
				[ 'content' => $text ],
				'Create the media metadata item',
				self::userIdentity( $user, $services )
			);
		} catch ( \Throwable $e ) {
			LoggerFactory::getInstance( 'EmbeddableContent' )->warning(
				'MediaItemCreator: could not create the item for {page}: {error}',
				[ 'page' => $title->getPrefixedText(), 'error' => $e->getMessage() ]
			);
		} finally {
			self::$inProgress = false;
		}
	}

	private static function userIdentity( UserIdentity $user, MediaWikiServices $services ): \MediaWiki\User\User {
		if ( $user instanceof \MediaWiki\User\User ) {
			return $user;
		}
		$loaded = $services->getUserFactory()->newFromUserIdentity( $user );
		return $loaded ?? \MediaWiki\User\User::newSystemUser( 'Maintenance script', [ 'steal' ] );
	}

}
