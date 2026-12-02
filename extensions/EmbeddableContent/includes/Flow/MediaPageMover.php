<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Flow;

use MediaWiki\Content\TextContent;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use MediaWiki\User\UserIdentity;
use Wikibase\DataModel\Entity\Item;
use Wikibase\Repo\WikibaseRepo;

/**
 * Keeps an Animation: page's sitelinked item attached to the page when the
 * page is renamed WITHIN the Animation: namespace (cross-namespace moves are
 * blocked by the Animations extension's MovePageIsValidMove guard).
 *
 * The sitelink is the identity, exactly as for the Main-namespace pages: the
 * item is found by the OLD title's sitelink (`SiteLinkStore`), never by a
 * title/label match. Two cases:
 *
 *  - an item is sitelinked to the old title: re-point its `wikibase` sitelink
 *    at the new title, and refresh the English label to the new default
 *    (`<new leaf> (Animation)`) ONLY while the label is still the default
 *    derived from the old title; a custom label is conserved;
 *  - no item is sitelinked to the old title: create one for the moved page
 *    as a new animation would get one (label, `<meta name="description">`,
 *    `instance of animation`, sitelink), so the identity is never lost.
 *
 * Best-effort: the page move itself must succeed even when the item cannot
 * be updated, so failures are logged at WARNING.
 *
 * @license GPL-2.0-or-later
 */
final class MediaPageMover {

	/** Sitelink site id of the local wiki. */
	private const SITE_ID = 'wikibase';

	/**
	 * @param Title $oldTitle the page's title before the move
	 * @param Title $newTitle the page's title after the move
	 * @param UserIdentity $user the user who moved the page
	 * @param RevisionRecord|null $revision the revision created by the move
	 */
	public static function handle(
		Title $oldTitle,
		Title $newTitle,
		UserIdentity $user,
		?RevisionRecord $revision
	): void {
		$services = MediaWikiServices::getInstance();
		$registry = $services->get( 'EmbeddableContent.MediaNamespaceRegistry' );
		if ( !$registry instanceof \EmbeddableContent\Media\MediaNamespaceRegistry ) {
			return;
		}
		$namespace = $registry->forTitle( $newTitle );
		if ( $namespace === null ) {
			// Moving out of a media namespace is blocked upstream; never touch the item.
			return;
		}
		$writer = $services->get( 'EmbeddableContent.MediaItemWriter' );
		if ( !$writer instanceof MediaItemWriter ) {
			return;
		}
		try {
			$itemId = $writer->itemIdForTitle( $oldTitle );
			if ( $itemId !== null ) {
				self::moveExistingItem( $writer, $namespace, $itemId, $oldTitle, $newTitle, $user );
				return;
			}
			self::createForMovedPage( $writer, $namespace, $newTitle, $user, $revision );
		} catch ( \Throwable $e ) {
			LoggerFactory::getInstance( 'EmbeddableContent' )->warning(
				'MediaPageMover: could not sync the item after {old} -> {new}: {error}',
				[
					'old' => $oldTitle->getPrefixedText(),
					'new' => $newTitle->getPrefixedText(),
					'error' => $e->getMessage(),
				]
			);
		}
	}

	/**
	 * Re-point the sitelink and conditionally refresh the label.
	 */
	private static function moveExistingItem(
		MediaItemWriter $writer,
		\EmbeddableContent\Media\MediaNamespace $namespace,
		string $itemId,
		Title $oldTitle,
		Title $newTitle,
		UserIdentity $user
	): void {
		$item = $writer->loadItem( $itemId );
		if ( !$item instanceof Item ) {
			return;
		}

		$item->getSiteLinkList()->setNewSiteLink( self::SITE_ID, $newTitle->getPrefixedText() );

		$defaultOld = $namespace->labelFor( $oldTitle->getSubpageText() );
		$defaultNew = $namespace->labelFor( $newTitle->getSubpageText() );
		if ( $item->getLabels()->hasTermForLanguage( 'en' )
			&& $item->getLabels()->getByLanguage( 'en' )->getText() === $defaultOld
		) {
			$item->setLabel( 'en', $defaultNew );
		}

		WikibaseRepo::getEntityStore()->saveEntity(
			$item,
			self::summary( $newTitle ),
			$user,
			EDIT_UPDATE
		);
		WikibaseRepo::getStore()->newSiteLinkStore()->saveLinksOfItem( $item );
	}

	/**
	 * No item is sitelinked to the old title: create one for the moved page,
	 * exactly as AnimationItemCreator does for a new Animation: page.
	 */
	private static function createForMovedPage(
		MediaItemWriter $writer,
		\EmbeddableContent\Media\MediaNamespace $namespace,
		Title $newTitle,
		UserIdentity $user,
		?RevisionRecord $revision
	): void {
		$text = self::pageText( $newTitle, $revision );
		if ( $text === null || !$namespace->itemizes( $text ) ) {
			// A .js library or a docs page has no item.
			return;
		}
		$writer->createOrReuse(
			$newTitle,
			[ 'content' => $text ],
			self::summary( $newTitle ),
			self::userFor( $user )
		);
	}

	/**
	 * The moved page's source: the revision created by the move (a null
	 * revision carries the same content), else the page's current content.
	 */
	private static function pageText( Title $title, ?RevisionRecord $revision ): ?string {
		$content = $revision?->getContent( SlotRecord::MAIN );
		if ( !$content instanceof TextContent ) {
			$content = MediaWikiServices::getInstance()
				->getWikiPageFactory()
				->newFromTitle( $title )
				->getContent();
		}
		return $content instanceof TextContent ? $content->getText() : null;
	}

	private static function summary( Title $newTitle ): string {
		return wfMessage(
			'embeddablecontent-animation-move-summary',
			$newTitle->getPrefixedText()
		)->inContentLanguage()->text();
	}

	/**
	 * The entity store needs a User; the hook supplies a UserIdentity.
	 */
	private static function userFor( UserIdentity $user ): User {
		if ( $user instanceof User ) {
			return $user;
		}
		$loaded = MediaWikiServices::getInstance()->getUserFactory()->newFromUserIdentity( $user );
		return $loaded ?? User::newSystemUser( 'Maintenance script', [ 'steal' ] );
	}

}
