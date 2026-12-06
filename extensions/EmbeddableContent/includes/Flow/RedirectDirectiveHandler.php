<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Flow;

use EmbeddableContent\Spec\RedirectDirective;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MediaWikiServices;
use MediaWiki\Page\WikiPage;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\User\UserIdentity;
use Wikibase\DataModel\Entity\Item;
use Wikibase\DataModel\Entity\ItemId;
use Wikibase\Repo\WikibaseRepo;

/**
 * Handles the easy-sitelinking redirect directives on page save:
 *
 *   #ITEMREDIRECT [[Target]]   — ensure the redirect page has its own item
 *                                (label = the page title), then normalize the
 *                                page to a real #REDIRECT.
 *   #ALIASREDIRECT [[Target]]  — add the page title as an alias of the target
 *                                page's item, then normalize.
 *
 * Hooked from Hooks::onPageSaveComplete BEFORE PageItemCreator; a handled
 * directive returns true so the ordinary new-page item hook is skipped (the
 * page will be a redirect). The side effect is idempotent; the page rewrite
 * is queued as a PRESEND deferred update so the nested save never runs inside
 * the current atomic section.
 *
 * @license GPL-2.0-or-later
 */
final class RedirectDirectiveHandler {

	/** Sitelink site id of the local wiki. */
	private const SITE_ID = 'wikibase';

	/**
	 * @param WikiPage $wikiPage
	 * @param UserIdentity $user
	 * @param RevisionRecord|null $revisionRecord the saved revision (null on entity saves)
	 * @return bool true when the saved text carried a directive (the caller
	 *  must skip the ordinary new-page item hook)
	 */
	public static function handle( $wikiPage, $user, $revisionRecord ): bool {
		if ( !$wikiPage instanceof WikiPage
			|| !$user instanceof UserIdentity
			|| !$revisionRecord instanceof RevisionRecord
		) {
			return false;
		}
		try {
			$content = $revisionRecord->getContent( SlotRecord::MAIN );
		} catch ( \Throwable $e ) {
			return false;
		}
		if ( !$content instanceof \MediaWiki\Content\TextContent ) {
			return false;
		}
		$text = $content->getText();
		$directive = RedirectDirective::parse( $text );
		if ( $directive === null ) {
			return false;
		}
		$title = $wikiPage->getTitle();
		if ( $title === null ) {
			return false;
		}
		$target = $directive['target'];
		$targetTitle = Title::newFromText( $target );
		if ( $targetTitle === null ) {
			self::logWarning( 'invalid redirect target', $title, $target );
			return true;
		}

		if ( $title->getNamespace() === NS_MAIN ) {
			if ( $directive['kind'] === RedirectDirective::ITEM ) {
				PageItemCreator::ensureItemForTitle( $title, $user );
			} else {
				self::addAlias( $title, $targetTitle, $user );
			}
		} else {
			// The syntax still redirects outside the main namespace, but the
			// item/alias side effect is main-namespace only (a Person:/Agent:
			// page must not create a second item with the same label).
			self::logWarning( 'directive outside the main namespace (no item/alias)', $title, $target );
		}

		self::normalize( $wikiPage, $user, $title, $text, $target );
		return true;
	}

	/**
	 * Adds the redirect page's title as an alias of the target page's item;
	 * creates the target's item first when it has none.
	 */
	private static function addAlias( Title $title, Title $targetTitle, UserIdentity $user ): void {
		$itemId = self::linkedItemId( $targetTitle )
			?? PageItemCreator::ensureItemForTitle( $targetTitle, $user );
		if ( $itemId === null ) {
			self::logWarning( 'could not resolve the target item', $title, $targetTitle->getPrefixedText() );
			return;
		}
		try {
			$item = WikibaseRepo::getEntityLookup()->getEntity( new ItemId( $itemId ) );
		} catch ( \Throwable $e ) {
			self::logWarning( "could not load item $itemId", $title, $e->getMessage() );
			return;
		}
		if ( !$item instanceof Item ) {
			self::logWarning( "entity $itemId is not an item", $title, $itemId );
			return;
		}
		$alias = trim( $title->getText() );
		if ( $alias === '' ) {
			return;
		}
		$language = MediaWikiServices::getInstance()->getContentLanguage()->getCode();
		$groups = $item->getAliasGroups();
		$existing = $groups->hasGroupForLanguage( $language )
			? $groups->getByLanguage( $language )->getAliases()
			: [];
		if ( in_array( $alias, $existing, true ) ) {
			return;
		}
		$groups->setAliasesForLanguage( $language, array_merge( $existing, [ $alias ] ) );
		try {
			WikibaseRepo::getEntityStore()->saveEntity(
				$item,
				self::msg( 'embeddablecontent-redirect-alias-summary', $alias, $targetTitle->getPrefixedText() ),
				$user,
				EDIT_UPDATE
			);
		} catch ( \Throwable $e ) {
			self::logWarning( 'could not save the alias', $title, $e->getMessage() );
		}
	}

	/** The item id sitelinked to the page, or null. */
	private static function linkedItemId( Title $title ): ?string {
		try {
			$id = WikibaseRepo::getStore()->newSiteLinkStore()
				->getItemIdForLink( self::SITE_ID, $title->getPrefixedText() );
		} catch ( \Throwable $e ) {
			return null;
		}
		return $id?->getSerialization();
	}

	/**
	 * Replaces the directive line with a standard `#REDIRECT [[Target]]` in a
	 * PRESEND deferred save (never a nested save in the current atomic
	 * section). The rest of the page is preserved.
	 */
	private static function normalize(
		WikiPage $wikiPage,
		UserIdentity $user,
		Title $title,
		string $text,
		string $target
	): void {
		$newText = RedirectDirective::toRedirect( $text, $target );
		if ( $newText === null ) {
			self::logWarning( 'could not rewrite the directive', $title, $target );
			return;
		}
		$summary = self::msg( 'embeddablecontent-redirect-normalize-summary', $title->getPrefixedText() );
		DeferredUpdates::addCallableUpdate(
			static function () use ( $wikiPage, $user, $newText, $summary, $title ): void {
				$status = $wikiPage->doUserEditContent(
					new WikitextContent( $newText ),
					$user,
					$summary,
					EDIT_UPDATE
				);
				if ( !$status->isGood() ) {
					self::logWarning(
						'normalization save failed',
						$title,
						$status->getMessage()->inContentLanguage()->text()
					);
				}
			},
			DeferredUpdates::PRESEND
		);
	}

	private static function msg( string $key, string ...$params ): string {
		return wfMessage( $key, ...$params )->inContentLanguage()->text();
	}

	private static function logWarning( string $what, Title $title, string $detail ): void {
		LoggerFactory::getInstance( 'EmbeddableContent' )->warning(
			'RedirectDirectiveHandler: {what} for {page}: {detail}',
			[ 'what' => $what, 'page' => $title->getPrefixedText(), 'detail' => $detail ]
		);
	}
}
