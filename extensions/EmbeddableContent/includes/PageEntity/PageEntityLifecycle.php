<?php

declare( strict_types = 1 );

namespace EmbeddableContent\PageEntity;

use MediaWiki\Content\TextContent;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MediaWikiServices;
use MediaWiki\Page\WikiPage;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use MediaWiki\User\UserIdentity;
use Wikibase\DataModel\Entity\Item;
use Wikibase\Repo\WikibaseRepo;

/**
 * Generic page ↔ item lifecycle for registered PageEntityKind kinds:
 * auto-create the sitelinked item on a new page save, and keep the item on
 * the page across in-namespace renames. Never fatal to the page save/edit.
 *
 * @license GPL-2.0-or-later
 */
final class PageEntityLifecycle {

	private static bool $inProgress = false;

	public static function onPageSaveComplete( WikiPage $wikiPage, UserIdentity $user, int $flags ): void {
		if ( ( $flags & EDIT_NEW ) === 0 || self::$inProgress ) {
			return;
		}
		$title = $wikiPage->getTitle();
		if ( $title === null || $title->isRedirect() ) {
			return;
		}
		$services = MediaWikiServices::getInstance();
		if ( !$services->hasService( 'EmbeddableContent.PageEntityRegistry' ) ) {
			return;
		}
		$registry = $services->get( 'EmbeddableContent.PageEntityRegistry' );
		if ( !$registry instanceof PageEntityRegistry ) {
			return;
		}
		$kind = $registry->forTitle( $title );
		if ( $kind === null || !$kind->autoCreateOnSave() ) {
			return;
		}
		$content = $wikiPage->getContent();
		if ( !$content instanceof TextContent ) {
			return;
		}
		$text = $content->getText();
		if ( !$kind->itemizesContent( $text ) ) {
			return;
		}
		self::$inProgress = true;
		try {
			$writer = $services->get( 'EmbeddableContent.EntityItemWriter' );
			if ( !$writer instanceof EntityItemWriter || $writer->itemIdForTitle( $title ) !== null ) {
				return;
			}
			$description = $kind->descriptionFromContent( $text );
			$record = $description !== null ? [ 'description' => $description ] : [];
			$writer->createOrReuse( $kind, $title, $record, 'Create the semantic item', self::userFor( $user, $services ) );
		} catch ( \Throwable $e ) {
			LoggerFactory::getInstance( 'EmbeddableContent' )->warning(
				'PageEntityLifecycle: could not create the item for {page}: {error}',
				[ 'page' => $title->getPrefixedText(), 'error' => $e->getMessage() ]
			);
		} finally {
			self::$inProgress = false;
		}
	}

	public static function onPageMoveComplete(
		Title $oldTitle,
		Title $newTitle,
		UserIdentity $user,
		?RevisionRecord $revision = null
	): void {
		$services = MediaWikiServices::getInstance();
		if ( !$services->hasService( 'EmbeddableContent.PageEntityRegistry' ) ) {
			return;
		}
		$registry = $services->get( 'EmbeddableContent.PageEntityRegistry' );
		if ( !$registry instanceof PageEntityRegistry ) {
			return;
		}
		$kind = $registry->forTitle( $newTitle );
		if ( $kind === null || !$kind->syncSitelinkOnMove() ) {
			return;
		}
		try {
			$writer = $services->get( 'EmbeddableContent.EntityItemWriter' );
			if ( !$writer instanceof EntityItemWriter ) {
				return;
			}
			$actor = self::userFor( $user, $services );
			$itemId = $writer->itemIdForTitle( $oldTitle );
			if ( $itemId !== null ) {
				$item = $writer->loadItem( $itemId );
				if ( !$item instanceof Item ) {
					return;
				}
				$item->getSiteLinkList()->setNewSiteLink( 'wikibase', $newTitle->getPrefixedText() );
				$oldDefault = $kind->labelFor( $oldTitle );
				$newDefault = $kind->labelFor( $newTitle );
				if ( $item->getLabels()->hasTermForLanguage( 'en' )
					&& $item->getLabels()->getByLanguage( 'en' )->getText() === $oldDefault
					&& $newDefault !== ''
				) {
					$item->setLabel( 'en', mb_substr( $newDefault, 0, 250 ) );
				}
				WikibaseRepo::getEntityStore()->saveEntity(
					$item,
					'Keep the semantic item in sync with the page move',
					$actor,
					EDIT_UPDATE
				);
				WikibaseRepo::getStore()->newSiteLinkStore()->saveLinksOfItem( $item );
				return;
			}
			$text = self::pageText( $newTitle, $revision );
			if ( $text === null || !$kind->itemizesContent( $text ) ) {
				return;
			}
			$description = $kind->descriptionFromContent( $text );
			$record = $description !== null ? [ 'description' => $description ] : [];
			$writer->createOrReuse( $kind, $newTitle, $record, 'Create the semantic item for the moved page', $actor );
		} catch ( \Throwable $e ) {
			LoggerFactory::getInstance( 'EmbeddableContent' )->warning(
				'PageEntityLifecycle: move sync failed for {old} -> {new}: {error}',
				[
					'old' => $oldTitle->getPrefixedText(),
					'new' => $newTitle->getPrefixedText(),
					'error' => $e->getMessage(),
				]
			);
		}
	}

	private static function pageText( Title $title, ?RevisionRecord $revision ): ?string {
		$content = $revision?->getContent( SlotRecord::MAIN );
		if ( !$content instanceof TextContent ) {
			$content = MediaWikiServices::getInstance()->getWikiPageFactory()->newFromTitle( $title )->getContent();
		}
		return $content instanceof TextContent ? $content->getText() : null;
	}

	private static function userFor( UserIdentity $user, MediaWikiServices $services ): User {
		if ( $user instanceof User ) {
			return $user;
		}
		$loaded = $services->getUserFactory()->newFromUserIdentity( $user );
		return $loaded ?? User::newSystemUser( 'Maintenance script', [ 'steal' ] );
	}

}
