<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Flow;

use EmbeddableContent\Spec\AnimationContent;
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
final class AnimationItemCreator {

	/** Re-entrancy guard: creating the item saves an Item: page (same hook). */
	private static bool $inProgress = false;

	public static function handle( WikiPage $wikiPage, UserIdentity $user, int $flags ): void {
		if ( ( $flags & EDIT_NEW ) === 0 ) {
			return;
		}
		$title = $wikiPage->getTitle();
		$namespace = defined( 'NS_ANIMATION' ) ? (int)NS_ANIMATION : 2020;
		if ( $title === null || $title->getNamespace() !== $namespace ) {
			return;
		}
		if ( str_ends_with( strtolower( $title->getText() ), '.js' ) || $title->isRedirect() ) {
			return;
		}
		$content = $wikiPage->getContent();
		if ( !$content instanceof TextContent ) {
			return;
		}
		$text = $content->getText();
		if ( !AnimationContent::looksLikeHtml( $text ) ) {
			return;
		}
		if ( self::$inProgress ) {
			return;
		}
		self::$inProgress = true;
		try {
			$services = MediaWikiServices::getInstance();
			$writer = $services->get( 'EmbeddableContent.AnimationItemWriter' );
			if ( !$writer instanceof AnimationItemWriter ) {
				return;
			}
			if ( $writer->itemIdForTitle( $title ) !== null ) {
				return;
			}
			$writer->createOrReuse(
				$title,
				[ 'content' => $text ],
				'Create the animation metadata item',
				self::userIdentity( $user, $services )
			);
		} catch ( \Throwable $e ) {
			LoggerFactory::getInstance( 'EmbeddableContent' )->warning(
				'AnimationItemCreator: could not create the item for {page}: {error}',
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
