<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Flow;

use LibreScienceTools\Spec\ItemMerger;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MediaWikiServices;
use MediaWiki\Page\ProperPageIdentity;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use MediaWiki\User\UserIdentity;
use Wikibase\DataModel\Entity\Item;
use Wikibase\DataModel\Entity\ItemId;
use Wikibase\DataModel\Services\Statement\GuidGenerator;
use Wikibase\Repo\WikibaseRepo;

/**
 * Keeps Main-namespace classic pages and their Wikibase items in sync across
 * page moves, including destructive moves OVER an existing page.
 *
 * A move over an existing target deletes the target first (Special:MovePage
 * "delete and move" calls vacateTitle; MovePage::moveToInternal deletes a
 * single-revision redirect), firing PageDeleteComplete before the move
 * completes. Without the move-over guard, OrphanItemDeleter would delete the
 * target page's item shell, and the source item would be left behind while
 * the destination title lost its item (the "Fluid mechanics" → "Fluid" bug,
 * 2026-12-29).
 *
 * Rules, on a move from Old to New (both NS_MAIN):
 *  - move-over deletion seen and BOTH old and new titles have items: keep the
 *    target item linked to the new page, merge the source item into it
 *    (ItemMerger), then delete the source item;
 *  - only the target item exists: leave it (the page stays linked to it);
 *  - only the source item exists: re-point its `wikibase` sitelink old→new
 *    (also covers ordinary moves — synchronously, so a late Wikibase client
 *    UpdateRepoOnMove job sees nothing left to do);
 *  - neither exists: no-op.
 *
 * Never fatal: the page move has already succeeded; every failure is logged
 * at WARNING (LibreScienceTools channel). The source item is only deleted
 * after the merged target item was saved successfully.
 *
 * @license GPL-2.0-or-later
 */
final class ClassicPageMoveSync {

	/** Sitelink site id of the local wiki. */
	private const SITE_ID = 'wikibase';

	/** Placeholder used to derive the localised delete_and_move_reason shape. */
	public const SOURCE_SENTINEL = '__WB_MOVE_SOURCE__';

	/**
	 * Target titles vacated for a move in this request (set in
	 * PageDeleteComplete, consumed by PageMoveComplete).
	 *
	 * @var array<string,bool>
	 */
	private static array $vacatedTargets = [];

	/**
	 * PageDeleteComplete entry point. Records a target title deleted to make
	 * way for a move and returns true when the deletion is such a move-over
	 * deletion (the caller must then skip OrphanItemDeleter).
	 *
	 * @param ProperPageIdentity $page the deleted page
	 * @param string $reason the deletion reason
	 * @param \MediaWiki\Logging\ManualLogEntry $logEntry the deletion log entry
	 */
	public static function recordTargetDeletion(
		ProperPageIdentity $page,
		string $reason,
		$logEntry
	): bool {
		if ( $page->getNamespace() !== NS_MAIN ) {
			return false;
		}
		$subtype = is_object( $logEntry ) && method_exists( $logEntry, 'getSubtype' )
			? (string)$logEntry->getSubtype()
			: '';
		if ( !self::isMoveOverDeletion( $subtype, $reason ) ) {
			return false;
		}
		try {
			$title = Title::newFromPageIdentity( $page );
		} catch ( \Throwable $e ) {
			return true;
		}
		if ( $title !== null ) {
			self::$vacatedTargets[ $title->getPrefixedText() ] = true;
		}
		return true;
	}

	/**
	 * Whether a deletion (subtype + reason) was made to vacate a title for a
	 * move. The delete_redir subtypes are only produced by the move paths;
	 * the "delete and move" path for a non-redirect target logs a plain
	 * 'delete' with the localised delete_and_move_reason text.
	 *
	 * Pure part of the predicate: $reasonTemplate is the delete_and_move_reason
	 * message rendered with SOURCE_SENTINEL as its source-title parameter.
	 */
	public static function matchesMoveOverDeletion(
		string $subtype,
		string $reason,
		string $reasonTemplate
	): bool {
		if ( $subtype === 'delete_redir' || $subtype === 'delete_redir2' ) {
			return true;
		}
		$template = trim( $reasonTemplate );
		$pos = strpos( $template, self::SOURCE_SENTINEL );
		if ( $pos === false ) {
			return false;
		}
		$prefix = substr( $template, 0, $pos );
		$suffix = substr( $template, $pos + strlen( self::SOURCE_SENTINEL ) );
		return strlen( $reason ) > strlen( $prefix ) + strlen( $suffix )
			&& str_starts_with( $reason, $prefix )
			&& str_ends_with( $reason, $suffix );
	}

	private static function isMoveOverDeletion( string $subtype, string $reason ): bool {
		try {
			$template = wfMessage( 'delete_and_move_reason', self::SOURCE_SENTINEL )
				->inContentLanguage()->text();
		} catch ( \Throwable $e ) {
			$template = '';
		}
		return self::matchesMoveOverDeletion( $subtype, $reason, $template );
	}

	/**
	 * PageMoveComplete entry point for a Main-namespace move.
	 */
	public static function onPageMoveComplete(
		Title $oldTitle,
		Title $newTitle,
		UserIdentity $user
	): void {
		try {
			$vacated = self::consumeVacated( $newTitle );
			$sourceId = self::sitelinkedItemId( $oldTitle );
			$targetId = self::sitelinkedItemId( $newTitle );

			if ( $vacated && $targetId !== null && $sourceId !== null
				&& $targetId !== $sourceId
			) {
				self::mergeItems( $oldTitle, $newTitle, $sourceId, $targetId, $user );
				return;
			}
			if ( $sourceId === null || $sourceId === $targetId ) {
				return;
			}
			if ( $targetId !== null ) {
				// The destination title is owned by another item (a stale
				// sitelink without a move-over deletion): never steal it.
				self::logWarning(
					'move target title already sitelinked to another item',
					$oldTitle,
					$newTitle,
					"source=$sourceId target=$targetId"
				);
				return;
			}
			self::repointSitelink( $oldTitle, $newTitle, $sourceId, $user );
		} catch ( \Throwable $e ) {
			LoggerFactory::getInstance( 'LibreScienceTools' )->warning(
				'ClassicPageMoveSync: move sync failed for {old} -> {new}: {error}',
				[
					'old' => $oldTitle->getPrefixedText(),
					'new' => $newTitle->getPrefixedText(),
					'error' => $e->getMessage(),
				]
			);
		}
	}

	private static function consumeVacated( Title $title ): bool {
		$key = $title->getPrefixedText();
		if ( empty( self::$vacatedTargets[ $key ] ) ) {
			return false;
		}
		unset( self::$vacatedTargets[ $key ] );
		return true;
	}

	private static function mergeItems(
		Title $oldTitle,
		Title $newTitle,
		string $sourceId,
		string $targetId,
		UserIdentity $user
	): void {
		$target = self::loadItem( $targetId );
		$source = self::loadItem( $sourceId );
		if ( !$target instanceof Item || !$source instanceof Item ) {
			self::logWarning(
				'could not load the items to merge',
				$oldTitle,
				$newTitle,
				"source=$sourceId target=$targetId"
			);
			return;
		}

		$generator = new GuidGenerator();
		try {
			$counts = ItemMerger::merge( $target, $source, $generator );
			$target->getSiteLinkList()->setNewSiteLink(
				self::SITE_ID,
				$newTitle->getPrefixedText()
			);
			StatementGuidAssigner::ensureGuids( $target, $generator );
		} catch ( \Throwable $e ) {
			LoggerFactory::getInstance( 'LibreScienceTools' )->warning(
				'ClassicPageMoveSync: could not merge {source} into {target}: {error}',
				[
					'source' => $sourceId,
					'target' => $targetId,
					'error' => $e->getMessage(),
				]
			);
			return;
		}

		$actor = self::userFor( $user );
		try {
			WikibaseRepo::getEntityStore()->saveEntity(
				$target,
				wfMessage(
					'libresciencetools-page-move-merge-summary',
					$newTitle->getPrefixedText(),
					$sourceId
				)->inContentLanguage()->text(),
				$actor,
				EDIT_UPDATE
			);
			WikibaseRepo::getStore()->newSiteLinkStore()->saveLinksOfItem( $target );
		} catch ( \Throwable $e ) {
			// Keep the source item when the merged target could not be saved.
			LoggerFactory::getInstance( 'LibreScienceTools' )->warning(
				'ClassicPageMoveSync: could not save the merged item {target}: {error}',
				[
					'source' => $sourceId,
					'target' => $targetId,
					'error' => $e->getMessage(),
				]
			);
			return;
		}

		try {
			WikibaseRepo::getEntityStore()->deleteEntity(
				new ItemId( $sourceId ),
				wfMessage(
					'libresciencetools-page-move-merge-delete-reason',
					$targetId,
					$oldTitle->getPrefixedText(),
					$newTitle->getPrefixedText()
				)->inContentLanguage()->text(),
				$actor
			);
		} catch ( \Throwable $e ) {
			LoggerFactory::getInstance( 'LibreScienceTools' )->warning(
				'ClassicPageMoveSync: merged {source} into {target} but could not delete the source item: {error}',
				[
					'source' => $sourceId,
					'target' => $targetId,
					'error' => $e->getMessage(),
				]
			);
		}

		$newTitle->invalidateCache();
		LoggerFactory::getInstance( 'LibreScienceTools' )->info(
			'ClassicPageMoveSync: merged {source} into {target} after {old} -> {new} ({counts})',
			[
				'source' => $sourceId,
				'target' => $targetId,
				'old' => $oldTitle->getPrefixedText(),
				'new' => $newTitle->getPrefixedText(),
				'counts' => json_encode( $counts ),
			]
		);
	}

	private static function repointSitelink(
		Title $oldTitle,
		Title $newTitle,
		string $sourceId,
		UserIdentity $user
	): void {
		$item = self::loadItem( $sourceId );
		if ( !$item instanceof Item ) {
			self::logWarning( 'could not load the source item', $oldTitle, $newTitle, "source=$sourceId" );
			return;
		}
		$item->getSiteLinkList()->setNewSiteLink( self::SITE_ID, $newTitle->getPrefixedText() );
		try {
			WikibaseRepo::getEntityStore()->saveEntity(
				$item,
				wfMessage(
					'libresciencetools-page-move-sitelink-summary',
					$oldTitle->getPrefixedText(),
					$newTitle->getPrefixedText()
				)->inContentLanguage()->text(),
				self::userFor( $user ),
				EDIT_UPDATE
			);
			WikibaseRepo::getStore()->newSiteLinkStore()->saveLinksOfItem( $item );
		} catch ( \Throwable $e ) {
			self::logWarning( 'could not re-point the sitelink', $oldTitle, $newTitle, $e->getMessage() );
			return;
		}
		$newTitle->invalidateCache();
	}

	private static function sitelinkedItemId( Title $title ): ?string {
		try {
			$id = WikibaseRepo::getStore()->newSiteLinkStore()
				->getItemIdForLink( self::SITE_ID, $title->getPrefixedText() );
		} catch ( \Throwable $e ) {
			return null;
		}
		return $id?->getSerialization();
	}

	private static function loadItem( string $itemId ): ?Item {
		if ( preg_match( '/^Q[1-9]\d*$/', $itemId ) !== 1 ) {
			return null;
		}
		try {
			$entity = WikibaseRepo::getEntityLookup()->getEntity( new ItemId( $itemId ) );
		} catch ( \Throwable $e ) {
			return null;
		}
		return $entity instanceof Item ? $entity : null;
	}

	private static function userFor( UserIdentity $user ): User {
		if ( $user instanceof User ) {
			return $user;
		}
		$loaded = MediaWikiServices::getInstance()->getUserFactory()->newFromUserIdentity( $user );
		return $loaded ?? User::newSystemUser( 'Maintenance script', [ 'steal' ] );
	}

	private static function logWarning(
		string $what,
		Title $oldTitle,
		Title $newTitle,
		string $detail
	): void {
		LoggerFactory::getInstance( 'LibreScienceTools' )->warning(
			'ClassicPageMoveSync: {what} for {old} -> {new}: {detail}',
			[
				'what' => $what,
				'old' => $oldTitle->getPrefixedText(),
				'new' => $newTitle->getPrefixedText(),
				'detail' => $detail,
			]
		);
	}

}
