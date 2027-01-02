<?php

declare( strict_types = 1 );

namespace LibreScienceTools;

use LibreScienceTools\ParserFunctions\ChildItemsOf;
use LibreScienceTools\ParserFunctions\ContentPayload;
use LibreScienceTools\ParserFunctions\ItemImage;
use LibreScienceTools\ParserFunctions\QuotationsOf;
use LibreScienceTools\ParserFunctions\SourceAccess;
use LibreScienceTools\Media\MediaUrl;
use LibreScienceTools\Pdf\PageDelimitedMarkdown;
use LibreScienceTools\Pdf\PdfTextExtractor;
use LibreScienceTools\Lint\ContentLintService;
use LibreScienceTools\Lint\LintRepair;
use LibreScienceTools\Spec\AccessEntries;
use LibreScienceTools\Spec\LLMContextHeader;
use LibreScienceTools\Spec\LLMContextToken;
use LibreScienceTools\Spec\SourceSectionMarkers;
use LibreScienceTools\Search\EntityTermSearch;
use LibreScienceTools\SourceText\SourceTextResolver;
use LibreScienceTools\Spec\ContentLint;
use LibreScienceTools\Spec\InternalFile;
use LibreScienceTools\Spec\InternalMention;
use LibreScienceTools\Spec\MathRendererPreference;
use MediaWiki\Html\Html;
use MediaWiki\JobQueue\JobSpecification;
use MediaWiki\MediaWikiServices;
use MediaWiki\Logging\ManualLogEntry;
use MediaWiki\Output\OutputPage;
use MediaWiki\Page\ProperPageIdentity;
use MediaWiki\Parser\Parser;
use MediaWiki\Permissions\Authority;
use MediaWiki\ResourceLoader\Context;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Skin\SkinTemplate;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Specials\SpecialSearch;
use MediaWiki\Title\Title;
use Wikimedia\HtmlArmor\HtmlArmor;
use Wikibase\DataModel\Entity\Item;
use Wikibase\DataModel\Entity\ItemId;
use Wikibase\DataModel\Entity\Property;
use Wikibase\Repo\WikibaseRepo;

/**
 * Entry-point hooks: entity-page gadget (copy embed / copy citation), the
 * Source: classic-page "Copy internal citation" button (sourcecite), the
 * oEmbed discovery <link> on item pages (issue #6 §4.3, §4.4), and the
 * page↔item Sitelink tab (issue #7 follow-up: red = not linked → popup to
 * link by label search or Q-id; blue = linked → the Item page).
 *
 * @license GPL-2.0-or-later
 */
class Hooks {

	/** @var array<string,bool> request-local Category:Proper name resolution cache */
	private static array $properNameCache = [];

	/**
	 * Make Wikibase's term-fallback chains include the instance's configured
	 * `fallbackLanguages` (`['fr','en','eo']`), so an item labelled only in a
	 * non-reader language still renders its label/description in the SEARCH
	 * RESULTS (`ShowSearchHitHandler` + `HtmlPageLinkRendererEndHookHandler`)
	 * and on its `Item:` page (`EntityTermsViewFactory` →
	 * `LanguageFallbackLabelDescriptionLookup`).
	 *
	 * Wikibase builds every chain from the reader language with
	 * `LanguageFallbackChainFactory` (whose chain for `en` is `[en, mul]`) and
	 * exposes no config for extra languages; the documented
	 * `addServiceManipulator()` extension point lets us rebuild the factory
	 * with a `LanguageFallback` that appends the instance languages — the
	 * same order `action=entitysearch` already uses. The GLOBAL
	 * `LanguageFallback` service is left untouched, so MediaWiki MESSAGE
	 * fallback is unaffected (the subclass only decorates the factory).
	 *
	 * @param MediaWikiServices $services
	 */
	public static function onMediaWikiServices( MediaWikiServices $services ): void {
		$config = $services->getMainConfig()->get( 'LibreScienceToolsConfig' );
		$extra = is_array( $config ) && is_array( $config['fallbackLanguages'] ?? null )
			? array_values( array_map( 'strval', $config['fallbackLanguages'] ) )
			: [];
		if ( $extra === [] ) {
			return;
		}

		$manipulator = static function ( $current, MediaWikiServices $container ) use ( $extra ) {
			$fallback = new \LibreScienceTools\Spec\InstanceLanguageFallback(
				$container->getContentLanguage()->getCode(),
				$container->getLocalisationCache(),
				$container->getLanguageNameUtils(),
				$extra
			);
			// null terms-languages keeps the factory's own default (the same
			// CONTEXT_TERM set Wikibase itself passes).
			return new \Wikibase\Lib\LanguageFallbackChainFactory(
				null,
				$container->getLanguageFactory(),
				$container->getLanguageConverterFactory(),
				$fallback
			);
		};

		// The repo factory backs the Item: page + the search results; the
		// client factory backs the sitelinked content pages (same-wiki
		// install). Each is decorated only when present.
		foreach ( [ 'WikibaseRepo.LanguageFallbackChainFactory', 'WikibaseClient.LanguageFallbackChainFactory' ] as $name ) {
			if ( $services->hasService( $name ) ) {
				$services->addServiceManipulator( $name, $manipulator );
			}
		}
	}

	/**
	 * Sitelink tab next to Page/Discussion on every content page: blue when
	 * the page is sitelinked to an item (href → Item page), red when not
	 * (href → Special:NewItem prefilled as a no-JS fallback; the JS module
	 * intercepts the click and opens the link popup instead).
	 *
	 * Hook handler name: MediaWiki maps the hook name SkinTemplateNavigation::
	 * Universal to the handler method onSkinTemplateNavigation__Universal
	 * (:: → __).
	 */
	public static function onSkinTemplateNavigation__Universal( SkinTemplate $skin, array &$links ): void {
		$title = $skin->getTitle();
		if ( $title === null || !$title->exists() ) {
			return;
		}

		// "Copy URL" immediately to the left of "View history" on every page
		// whose default Views toolbar carries a history action.
		self::addCopyUrlAction( $skin, $title, $links );

		// "Edit metadata" next to Edit on every page with a metadata target
		// (media namespaces, File: pages, and every content page sitelinked
		// to an entity — the class's Special:Update* page, or the Item page
		// when the class has none).
		self::addEditMetadataAction( $skin, $title, $links );

		// The "Add section" page action on every classic article page.
		if ( self::isClassicArticleTitle( $title ) ) {
			self::addSectionAction( $skin, $title, $links );
		}

		// Sitelink tab: content pages except the entity namespaces (Item:/
		// Property:) — the semantic entities themselves; the tab makes no
		// sense there.
		if ( !$title->isContentPage() ) {
			return;
		}
		$namespaceLookup = WikibaseRepo::getEntityNamespaceLookup();
		foreach ( [ Item::ENTITY_TYPE, Property::ENTITY_TYPE ] as $entityType ) {
			$namespace = $namespaceLookup->getEntityNamespace( $entityType );
			if ( $namespace !== false && $title->getNamespace() === $namespace ) {
				return;
			}
		}

		$itemId = WikibaseRepo::getStore()->newSiteLinkStore()
			->getItemIdForLink( 'wikibase', $title->getPrefixedText() );

		if ( $itemId !== null ) {
			$tab = [
				'text' => $skin->msg( 'libresciencetools-sitelink-tab' )->text(),
				'class' => 'ca-sitelink is-set',
				'href' => SpecialPage::getTitleFor( 'EntityPage', $itemId->getSerialization() )->getFullURL(),
				'title' => $skin->msg( 'libresciencetools-sitelink-tab-set', $itemId->getSerialization() )->text(),
			];
		} else {
			$tab = [
				'text' => $skin->msg( 'libresciencetools-sitelink-tab' )->text(),
				'class' => 'ca-sitelink needs-set',
				'href' => SpecialPage::getTitleFor( 'NewItem' )->getFullURL( [
					'site' => 'wikibase',
					'page' => $title->getPrefixedText(),
				] ),
				'title' => $skin->msg( 'libresciencetools-sitelink-tab-unset' )->text(),
			];
		}

		// MW 1.46 renamed the namespace tab menu to `associated-pages` and
		// deprecates `namespaces`; the fallback copies namespaces → 
		// associated-pages only when both have equal counts (adding to one
		// key breaks the fallback). Set BOTH so every skin sees the tab.
		$links['namespaces']['sitelink'] = $tab;
		$links['associated-pages']['sitelink'] = $tab;

		$skin->getOutput()->addModules( 'ext.libreScienceTools.sitelinktab' );
	}

	/**
	 * The "Copy URL" page view action: inserted immediately to the LEFT of
	 * "View history" on every page whose default Views toolbar has a history
	 * action. The link points at the page's canonical URL
	 * (`Title::getFullURL()`, no query string); resources/copyurl.js
	 * intercepts a normal click and copies that URL (modified/middle clicks
	 * keep the browser's default open behaviour).
	 *
	 * @param array<string,array<string,mixed>> &$links
	 */
	private static function addCopyUrlAction(
		SkinTemplate $skin,
		Title $title,
		array &$links
	): void {
		if ( !isset( $links['views']['history'] )
			|| isset( $links['views']['copyurl'] )
		) {
			return;
		}
		$action = [
			'class' => 'ca-wb-copyurl',
			'text' => $skin->msg( 'libresciencetools-copyurl' )->text(),
			'title' => $skin->msg( 'libresciencetools-copyurl-hint' )->text(),
			'href' => $title->getFullURL(),
		];
		$views = [];
		foreach ( $links['views'] as $key => $value ) {
			if ( $key === 'history' ) {
				$views['copyurl'] = $action;
			}
			$views[$key] = $value;
		}
		$links['views'] = $views;
		$skin->getOutput()->addModules( 'ext.libreScienceTools.copyurl' );
	}

	/**
	 * The "Add section" page action on every classic article page. MediaWiki
	 * core only renders it for talk pages / pages carrying
	 * `__NEWSECTIONLINK__`, so an ordinary article has no way to add to the
	 * page from the page actions. Insert the action between "Edit" (or "View
	 * source") and "View history", reusing the skin's action-link styling. The
	 * target is the extension's `action=appendsection` flow
	 * (AppendSectionAction) — core's own edit surface (toolbar, Preview, Show
	 * changes, Summary, Watch; no "minor edit" checkbox) whose save APPENDS
	 * the submitted wikitext to the end of the page (no new heading).
	 * Skipped when the page already carries the core action, when the user
	 * cannot edit, or when there is no edit action to anchor to.
	 *
	 * The view key/class must NOT be `addsection`/`ca-addsection`: Vector 2022's
	 * `SkinVector22::removeAddTopicButton()` strips that item from the Views
	 * menu and replaces it with its own title-bar button pointing at core
	 * `action=edit&section=new`. A distinct `appendsection` key keeps this
	 * append action in the visible Views row (and lets the skin clone it into
	 * the low-resolution More menu).
	 *
	 * @param array<string,array<string,mixed>> &$links
	 */
	private static function addSectionAction(
		SkinTemplate $skin,
		\MediaWiki\Title\Title $title,
		array &$links
	): void {
		if ( !isset( $links['views'] ) || isset( $links['views']['addsection'] ) ) {
			return;
		}
		// MW 1.46 removed Title::quickUserCan(); the skin's Authority is the
		// current idiom (Skin extends ContextSource).
		if ( !$skin->getAuthority()->probablyCan( 'edit', $title ) ) {
			return;
		}
		$action = [
			'class' => 'ca-appendsection',
			'text' => $skin->msg( 'libresciencetools-addsection' )->text(),
			'icon' => 'speechBubbleAdd',
			'href' => $title->getLocalURL( 'action=appendsection' ),
		];
		// Anchor on `edit` (the visible Edit action) so the new action sits
		// BETWEEN Edit and View history; fall back to `ve-edit` (VisualEditor)
		// or `viewsource` (no edit permission) when `edit` is absent.
		$anchor = isset( $links['views']['edit'] ) ? 'edit'
			: ( isset( $links['views']['ve-edit'] ) ? 've-edit'
				: ( isset( $links['views']['viewsource'] ) ? 'viewsource' : null ) );
		if ( $anchor === null ) {
			return;
		}
		$views = [];
		foreach ( $links['views'] as $key => $value ) {
			$views[$key] = $value;
			if ( $key === $anchor ) {
				$views['appendsection'] = $action;
			}
		}
		$links['views'] = $views;
	}

	/**
	 * The item↔page auto-link pair plus the label→title sync:
	 *  - Special:NewItem auto-creates a Main-namespace sitelinked classic page
	 *    for the item it just created (Flow/NewItemPageCreator) — gated to the
	 *    Special:NewItem request, so the Add* flows (which create their own
	 *    per-kind pages) and API/script item creation are untouched;
	 *  - a NEW Main-namespace classic page auto-creates (or reuses) its
	 *    sitelinked item (Flow/PageItemCreator) — the reverse direction, and
	 *    the backfill for pages that predate the item;
	 *  - a DIRECT label edit on the Item: page (or via the API/MCP) renames the
	 *    sitelinked classic page to the new label's title, leaving a redirect
	 *    (Flow/ClassicPageLabelSync) — the Update* forms already rename and
	 *    suppress this handler.
	 */
	public static function onPageSaveComplete(
		$wikiPage,
		$user,
		$summary,
		$flags,
		$revisionRecord,
		$editResult
	): void {
		// The params are deliberately UNTYPED: MW 1.46's PageSaveCompleteHook
		// interface declares them untyped, and entity saves call the hook with
		// null for $summary/$revisionRecord/$editResult (only $wikiPage, $user
		// and $flags are populated) — typed hints throw a TypeError and the
		// handler never runs.
		//
		// The easy-sitelinking redirect directives (#ITEMREDIRECT /
		// #ALIASREDIRECT) run FIRST: a handled page is normalized to a real
		// #REDIRECT, and the ordinary new-page item hook must be skipped (it
		// would create a second item for an #ALIASREDIRECT page).
		if ( \LibreScienceTools\Flow\RedirectDirectiveHandler::handle(
			$wikiPage,
			$user,
			$revisionRecord
		) ) {
			return;
		}
		// A NEW plain #REDIRECT page: send the post-save navigation straight
		// to the target (one hop) instead of landing on the redirect page.
		\LibreScienceTools\Flow\RedirectNavigation::remember( $wikiPage, $flags, $revisionRecord );
		\LibreScienceTools\Flow\NewItemPageCreator::handle(
			$wikiPage,
			$user,
			$flags,
			\MediaWiki\Context\RequestContext::getMain()->getTitle()
		);
		\LibreScienceTools\Flow\PageItemCreator::handle(
			$wikiPage,
			$user,
			$flags
		);
		// A new media-namespace page (Animation:, GeoGebra:, …) gets its
		// semantic item automatically; the facts are filled from the page
		// banner / Special:UpdateMediaInfo.
		\LibreScienceTools\PageEntity\PageEntityLifecycle::onPageSaveComplete( $wikiPage, $user, $flags );
		// Keep the classic page title in sync with a DIRECT label edit on the
		// Item: page / via the API (the Update* forms rename themselves and
		// suppress this handler).
		\LibreScienceTools\Flow\ClassicPageLabelSync::handle(
			$wikiPage,
			$user,
			$flags
		);
		// A Source:<label>/archivedText save invalidates the parent Source:
		// page (its {{#source-archive:}} row depends on the subpage's
		// existence, which is not a template dependency).
		\LibreScienceTools\SourceArchive\SourceArchive::onPageSaved( $wikiPage );
		// An Item: save changes the data behind {{#statement-row:}}; purge the
		// classic page immediately instead of waiting for a job-queue
		// RefreshLinks pass.
		self::purgeStatementRowDependents( $wikiPage );
	}

	/**
	 * Invalidate the pages whose {{#statement-row:}} output depends on a
	 * just-saved item: the sitelinked classic page (the primary consumer) and
	 * the Item:Q title itself (StatementRow registers it as a template
	 * dependency, so invalidating it refreshes every other embedder).
	 *
	 * Runs from PageSaveComplete (the UI save path) AND from
	 * WikibaseChangeNotification (the canonical hook for every entity save,
	 * including the `wbcreateclaim` API). No-op for other pages.
	 */
	private static function purgeStatementRowDependents( $wikiPage ): void {
		if ( !$wikiPage instanceof \MediaWiki\Page\WikiPage ) {
			return;
		}
		$title = $wikiPage->getTitle();
		if ( $title === null ) {
			return;
		}
		try {
			$namespaceLookup = WikibaseRepo::getEntityNamespaceLookup();
			$itemNamespace = $namespaceLookup->getEntityNamespace( Item::ENTITY_TYPE );
			if ( $itemNamespace === false || $title->getNamespace() !== $itemNamespace ) {
				return;
			}
			$itemId = self::parseItemId( $title->getText() );
			if ( $itemId === null ) {
				return;
			}
			self::purgeStatementRowForItemId( $itemId );
		} catch ( \Throwable $e ) {
			wfLogWarning( 'LibreScienceTools: statement-row cache purge failed for '
				. $title->getPrefixedText() . ': ' . $e->getMessage() );
		}
	}

	/**
	 * WikibaseChangeNotification: the repo-side hook fired on every entity
	 * save (a direct Item: edit, the Wikibase API, a form). Purges the
	 * `{{#statement-row:}}` consumers of the changed item.
	 *
	 * @param mixed $change the Wikibase Change object
	 */
	public static function onWikibaseChangeNotification( $change ): void {
		if ( !$change instanceof \Wikibase\Lib\Changes\EntityChange ) {
			return;
		}
		$entityId = $change->getEntityId();
		if ( !$entityId instanceof ItemId ) {
			return;
		}
		self::purgeStatementRowForItemId( $entityId );
	}

	/**
	 * Purge the classic pages that embed the item's statements: the
	 * `wikibase`-sitelinked classic page (doPurge + explicit parser-cache
	 * delete) and the Item:Q title (StatementRow registers it as a template
	 * dependency).
	 */
	private static function purgeStatementRowForItemId( ItemId $itemId ): void {
		// WikibaseChangeNotification fires BEFORE the entity save is
		// committed. A synchronous doPurge() here expires the page, then a
		// parse inside the same request can re-cache the OLD row (observed on
		// a claim REMOVAL). Defer to the end of the request, after the
		// commit, so the first post-request view sees the new state.
		\MediaWiki\Deferred\DeferredUpdates::addCallableUpdate(
			static function () use ( $itemId ): void {
				self::doPurgeStatementRowForItemId( $itemId );
			},
			\MediaWiki\Deferred\DeferredUpdates::PRESEND
		);
	}

	private static function doPurgeStatementRowForItemId( ItemId $itemId ): void {
		try {
			$services = MediaWikiServices::getInstance();
			$classic = \LibreScienceTools\Spec\ItemPageTitle::forItem(
				$itemId->getSerialization()
			);
			if ( $classic !== null && $classic->getArticleID() > 0 ) {
				$page = $services->getWikiPageFactory()->newFromTitle( $classic );
				// doPurge() is the explicit page purge (page_touched +
				// HTML/CDN cache), not just a page_touched bump: the classic
				// infobox must show the new statement on the very next request.
				$page->doPurge();
				// Title::invalidateCache() only bumps page_touched, which has
				// 1-second granularity: a parser-cache entry rendered in the
				// same second as the touch has cache_time == touched, and
				// CacheTime::expired() (cache_time < touched) keeps it fresh
				// indefinitely. Delete the parser-cache entry explicitly too
				// (the UpdateExternalEntityFlow / ApiImageFacts pattern).
				$services->getParserCache()->deleteOptionsKey( $page );
			}
			$entityTitle = WikibaseRepo::getEntityTitleStoreLookup( $services )
				->getTitleForId( $itemId );
			if ( $entityTitle !== null && $entityTitle->getArticleID() > 0 ) {
				$entityTitle->invalidateCache();
				$entityPage = $services->getWikiPageFactory()->newFromTitle( $entityTitle );
				$services->getParserCache()->deleteOptionsKey( $entityPage );
			}
		} catch ( \Throwable $e ) {
			wfLogWarning( 'LibreScienceTools: statement-row purge failed for '
				. $itemId->getSerialization() . ': ' . $e->getMessage() );
		}
	}

	/**
	 * Queue one extractPdfText job for a PDF File title.
	 *
	 * Called from the UploadComplete handler for every PDF upload path
	 * (Special:Upload, action=upload, action=accessupload, and the
	 * AddSource/UpdateSource access-file form POST) and from the Source
	 * save reconciliation (which adds `source` => the Source item id so the
	 * worker links the extraction deterministically).
	 *
	 * The type is excluded from the default queue ($wgJobTypesExcludedFrom
	 * DefaultQueue): OCR can take minutes, so a dedicated worker drains it
	 * (`runJobs.php --type=extractPdfText --maxjobs=1 --maxtime=...`).
	 *
	 * @param array<string,mixed> $params extra job params (e.g. `source`)
	 * @internal Public for the UploadHooks handler and the source flow.
	 */
	public static function enqueuePdfExtractionForTitle( Title $title, array $params = [] ): void {
		if ( $title->getNamespace() !== NS_FILE ) {
			return;
		}
		// Title::getExtension() does not exist in MW 1.46; derive it from the text.
		if ( strtolower( (string)pathinfo( $title->getText(), PATHINFO_EXTENSION ) ) !== 'pdf' ) {
			return;
		}
		// lazyPush: the producer can run inside an upload request, so the insert
		// is deferred to the post-send phase (a synchronous write there can
		// abort the upload's transaction).
		MediaWikiServices::getInstance()
			->getJobQueueGroupFactory()
			->makeJobQueueGroup()
			->lazyPush( new JobSpecification(
				'extractPdfText',
				$params,
				[ 'removeDuplicates' => true ],
				$title
			) );
	}

	/**
	 * An Animation: page renamed WITHIN its namespace: keep the sitelinked
	 * item on the page (Flow/AnimationPageMover). The sitelink is the
	 * identity — the item is found by the OLD title's sitelink, never by a
	 * title/label match — and a page that had no item gets one created, as a
	 * new animation would. Cross-namespace moves are blocked by the
	 * Animations extension's MovePageIsValidMove guard.
	 *
	 * Best-effort: the page move must succeed even when the item cannot be
	 * updated (the mover logs a warning).
	 *
	 * @param mixed $old old LinkTarget
	 * @param mixed $new new LinkTarget
	 * @param mixed $user UserIdentity who moved the page
	 * @param mixed $pageid page id
	 * @param mixed $redirid redirect page id
	 * @param mixed $reason move reason
	 * @param mixed $revision RevisionRecord created by the move
	 */
	public static function onPageMoveComplete(
		$old,
		$new,
		$user,
		$pageid,
		$redirid,
		$reason,
		$revision
	): void {
		if ( !$old instanceof \MediaWiki\Linker\LinkTarget
			|| !$new instanceof \MediaWiki\Linker\LinkTarget
			|| !$user instanceof \MediaWiki\User\UserIdentity
		) {
			return;
		}
		$oldTitle = \MediaWiki\Title\Title::newFromText( $old->getPrefixedText() );
		$newTitle = \MediaWiki\Title\Title::newFromText( $new->getPrefixedText() );
		if ( $oldTitle === null || $newTitle === null ) {
			return;
		}
		\LibreScienceTools\PageEntity\PageEntityLifecycle::onPageMoveComplete(
			$oldTitle,
			$newTitle,
			$user,
			$revision instanceof \MediaWiki\Revision\RevisionRecord ? $revision : null
		);
		// Main-namespace classic pages: keep the page↔item link across moves
		// and merge the source item into the target item when a move replaces
		// an existing page (the destination item wins).
		if ( $oldTitle->getNamespace() === NS_MAIN && $newTitle->getNamespace() === NS_MAIN ) {
			\LibreScienceTools\Flow\ClassicPageMoveSync::onPageMoveComplete(
				$oldTitle,
				$newTitle,
				$user
			);
		}
	}

	/**
	 * Main-namespace page deletion: remove the auto-created item when the
	 * page was its only content (no statements/descriptions/aliases, and the
	 * deleted page is its only sitelink). The item created by PageItemCreator
	 * is exactly that shell; an item with authored data is left alone.
	 *
	 * @param ProperPageIdentity $page
	 * @param Authority $deleter
	 * @param string $reason
	 * @param int $pageID
	 * @param RevisionRecord $deletedRev
	 * @param ManualLogEntry $logEntry
	 * @param int $archivedRevisionCount
	 */
	public static function onPageDeleteComplete(
		ProperPageIdentity $page,
		Authority $deleter,
		string $reason,
		int $pageID,
		RevisionRecord $deletedRev,
		ManualLogEntry $logEntry,
		int $archivedRevisionCount
	): void {
		// A target page deleted to make way for a move keeps its item (the
		// move lands on that title); only an ordinary deletion orphans the
		// page's bare item.
		$moveOver = \LibreScienceTools\Flow\ClassicPageMoveSync::recordTargetDeletion(
			$page,
			$reason,
			$logEntry
		);
		if ( !$moveOver ) {
			\LibreScienceTools\Flow\OrphanItemDeleter::handle( $page, $deleter, $reason );
		}
		\LibreScienceTools\SourceArchive\SourceArchive::onPageDeleted( $page );
	}

	/**
	 * Smart internal mention: an UNPIPED link to a classic per-kind page
	 * renders the bare entity name — `[[Person:Edwin Hubble]]` shows
	 * "Edwin Hubble", not "Person:Edwin Hubble" — and a Source: link is
	 * additionally italicised. Piped links keep the author's explicit
	 * caption; comment-rendered links (edit summaries) are untouched.
	 *
	 * @param \MediaWiki\Linker\LinkRenderer $linkRenderer
	 * @param \MediaWiki\Linker\LinkTarget $target
	 * @param string|HtmlArmor|null &$text
	 * @param array &$customAttribs
	 * @param array &$query
	 * @param string &$ret
	 * @return bool|void
	 */
	public static function onHtmlPageLinkRendererBegin(
		$linkRenderer,
		$target,
		&$text,
		&$customAttribs,
		&$query,
		&$ret
	) {
		if ( !$target instanceof \MediaWiki\Linker\LinkTarget ) {
			return;
		}
		if ( $linkRenderer instanceof \MediaWiki\Linker\LinkRenderer
			&& $linkRenderer->isForComment()
		) {
			return;
		}
		// The parser PRE-FILLS the default caption as the link text for an
		// unpiped link ("[[Person:Edwin Hubble]]" arrives as the plain string
		// "Person:Edwin Hubble", not null); other LinkRenderer callers pass
		// null. Treat either as "no explicit caption" — a pipe has chosen a
		// different caption and must be left alone. The fragment is part of
		// the parser's default text.
		$defaultCaption = $target->getPrefixedText();
		if ( $target->hasFragment() ) {
			$defaultCaption .= '#' . $target->getFragment();
		}
		$caption = $text;
		if ( $caption instanceof HtmlArmor ) {
			$caption = HtmlArmor::getHtml( $caption );
		}
		if ( $caption !== null && $caption !== $defaultCaption ) {
			// Author-year mention: the stable marker `[[Source:X|name-author]]`
			// is rendered as the CURRENT italic author-year at parse time, so a
			// later author/year correction never leaves a stale caption.
			if ( InternalMention::isSourceNamespace( $target->getNamespace() )
				&& strcasecmp( trim( (string)$caption ), 'name-author' ) === 0
			) {
				$itemId = self::sourceItemIdForTitle( $target );
				$config = MediaWikiServices::getInstance()->get( 'LibreScienceTools.Config' );
				$authorYear = $itemId !== null && $config instanceof \LibreScienceTools\LibreScienceToolsConfig
					? \LibreScienceTools\Spec\AuthorYearMention::caption( $config, $itemId )
					: null;
				if ( $authorYear !== null ) {
					$text = new HtmlArmor(
						'<i>' . htmlspecialchars( $authorYear, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ) . '</i>'
					);
					$customAttribs['class'] = trim(
						( $customAttribs['class'] ?? '' ) . ' wb-author-year-mention'
					);
					$customAttribs['data-wb-source-item'] = $itemId;
					return;
				}
				// No resolvable author/year: fall back to the italic title
				// mention rather than showing the raw marker.
				$text = new HtmlArmor(
					'<i>' . htmlspecialchars( $target->getText(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ) . '</i>'
				);
				return;
			}
			return;
		}
		$namespace = $target->getNamespace();
		if ( !InternalMention::isClassicNamespace( $namespace ) ) {
			return;
		}
		$caption = $target->getText();
		if ( $caption === '' ) {
			return;
		}
		if ( InternalMention::isSourceNamespace( $namespace ) ) {
			$text = new HtmlArmor(
				'<i>' . htmlspecialchars( $caption, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ) . '</i>'
			);
			return;
		}
		$text = $caption;
	}

	/**
	 * Special:Upload success hand-off (2026-09 UX batch). The form's two
	 * extra controls ride the File: page redirect as one-shot query params,
	 * because the destination File: page is where the FINAL file name is
	 * known:
	 *  - the "Copy internal embed code" checkbox → ?wbuploadcopy=1 (the
	 *    File page copies [[File:xxx]]);
	 *  - the "Submit and upload another image from same author" button
	 *    (wpUpload=another) → ?wbanother=1 + the license/author/license-info
	 *    values, so the File page (opened in a destination tab by
	 *    uploadform.js; the POST itself runs in the original tab's hidden
	 *    fetch) sends the opener back to a fresh, prefilled upload form.
	 *
	 * Fires for every redirect; acts only on a Special:Upload form submission
	 * (identified by the wpUpload marker, present only on that form — the
	 * context title is not guaranteed during output()).
	 *
	 * @param OutputPage $out
	 * @param string &$redirect
	 * @param string &$code
	 */
	public static function onBeforePageRedirect( $out, &$redirect, &$code ): void {
		if ( !$out instanceof OutputPage ) {
			return;
		}
		if ( \LibreScienceTools\Flow\RedirectNavigation::apply( $redirect ) ) {
			return;
		}
		$request = \MediaWiki\Context\RequestContext::getMain()->getRequest();
		if ( !$request->getCheck( 'wpUpload' ) ) {
			return;
		}
		$params = [];
		if ( $request->getCheck( 'wpUploadCopyEmbed' ) ) {
			$params['wbuploadcopy'] = '1';
		}
		if ( $request->getVal( 'wpUpload' ) === 'another' ) {
			$params['wbanother'] = '1';
			$params['wblicense'] = (string)$request->getVal( 'wpLicense', '' );
			$params['wbauthor'] = (string)$request->getVal( 'wpUploadAuthor', '' );
			// Author/source mode selection + the entity variants (the same
			// checkbox-decides rule the form and the server use). Empty
			// values are dropped by the File-page hand-off.
			if ( $request->getCheck( 'wpUploadAuthorIsEntity' ) ) {
				$params['wbauthorisentity'] = '1';
			}
			$authorEntity = trim( (string)$request->getVal( 'wpUploadAuthorEntity', '' ) );
			if ( $authorEntity !== '' ) {
				$params['wbauthorentity'] = $authorEntity;
			}
			if ( $request->getCheck( 'wpUploadSourceIsText' ) ) {
				$params['wbsourceistext'] = '1';
			}
			$sourceEntity = trim( (string)$request->getVal( 'wpUploadSource', '' ) );
			if ( $sourceEntity !== '' ) {
				$params['wbsource'] = $sourceEntity;
			}
			$sourceText = trim( (string)$request->getVal( 'wpUploadSourceText', '' ) );
			if ( $sourceText !== '' ) {
				$params['wbsourcetext'] = $sourceText;
			}
			$params['wblicenseinfo'] = (string)$request->getVal( 'wpUploadLicenseInfo', '' );
			// The source radio (File | Url): preserved so "upload another
			// image from same author" remembers the user's choice (a URL
			// uploader pastes another URL instead of re-picking a file). The
			// browser blob fallback's ORIGINAL selection wins over the
			// converted-internal wpSourceType (wbUploadmetaSourceType, the
			// same precedence onUploadFormSourceDescriptors uses).
			$sourceType = trim( (string)$request->getVal( 'wbUploadmetaSourceType', '' ) );
			if ( $sourceType === '' ) {
				$sourceType = trim( (string)$request->getVal( 'wpSourceType', '' ) );
			}
			if ( $sourceType !== '' ) {
				$params['wbsourcetype'] = strtolower( $sourceType );
			}
		}
		if ( $params === [] ) {
			return;
		}
		$redirect = wfAppendQuery( $redirect, $params );
	}

	/**
	 * Point the Vector 2022 / Minerva typeahead at the classic-page client.
	 *
	 * Two problems made the dropdown useless on this instance: the skin's
	 * default client calls the REST search route (/rest.php/v1/search/title),
	 * which is not routed here (it 404s as a normal page), and Wikibase's
	 * `enableEntitySearchUI` (now disabled) replaced it with an entity-only
	 * client. `ext.libreScienceTools.searchclient` implements the same client
	 * interface over `action=opensearch` (page titles); entity labels stay in
	 * the Special:Search "Items" section.
	 *
	 * Wikibase's own SkinPageReadyConfig hook returns early when
	 * enableEntitySearchUI is false, so this assignment always runs.
	 */
	public static function onSkinPageReadyConfig( Context $context, array &$config ): bool {
		if ( in_array( $context->getSkin(), [ 'vector-2022', 'minerva' ], true ) ) {
			$config['searchModule'] = 'ext.libreScienceTools.searchclient';
		}
		return true;
	}

	/**
	 * File: edit pages — warn that license/author/source facts live on the
	 * semantic image item, with a direct "Update basic information" link and
	 * a client-side Dismiss. The banner never blocks the wikitext edit.
	 *
	 * Hook name: EditPage::showEditForm:initial (the handler suffix is
	 * onEditPage__showEditForm_initial).
	 */
	public static function onEditPage__showEditForm_initial( $editor, $out ): void {
		if ( !$editor instanceof \MediaWiki\EditPage\EditPage
			|| !$out instanceof \MediaWiki\Output\OutputPage
		) {
			return;
		}
		// Section edits return to the section they edited when the user
		// CANCELS (the save path is core's own sectionanchor redirect).
		self::wireSectionReturnAnchor( $editor, $out );
		$title = $editor->getTitle();
		if ( $title !== null ) {
			// Content lint of the textbox buffer (also after Preview): a
			// warning box, never a save block.
			self::wireEditFormContentLint( $editor, $out, $title );
		}
		if ( $title === null || $title->getNamespace() !== NS_FILE ) {
			return;
		}
		$updateUrl = \MediaWiki\SpecialPage\SpecialPage::getTitleFor(
			'UpdateFile',
			$title->getPrefixedText()
		)->getFullURL();
		$html = '<div id="wb-file-edit-banner" class="wb-file-edit-banner">'
			. \MediaWiki\Html\Html::warningBox(
				'<p>' . wfMessage( 'libresciencetools-file-edit-banner' )->parse() . '</p>'
				. '<p><a class="mw-ui-button mw-ui-progressive" href="'
				. htmlspecialchars( $updateUrl ) . '">'
				. wfMessage( 'libresciencetools-file-edit-banner-update' )->escaped() . '</a> '
				. '<button type="button" class="mw-ui-button wb-file-edit-banner-dismiss">'
				. wfMessage( 'libresciencetools-file-edit-banner-dismiss' )->escaped() . '</button></p>'
			)
			. '</div>';
		$out->addHTML( $html );
		$out->addModules( 'ext.libreScienceTools.fileeditbanner' );
	}

	/**
	 * Resolve the section a pending edit belongs to and expose its anchor so
	 * resources/sectionreturn.js can point the Cancel link (and the Read tab)
	 * back at that section. Covers:
	 *  - a core section edit (`action=edit&section=N`),
	 *  - "Add section below" / "Add section above" (`action=appendsection&
	 *    wbsection=N` — the target section, where the new block is being
	 *    inserted at its end or start),
	 *  - the page-level "Add section" (`action=appendsection`, no wbsection —
	 *    the page end, approximated by the last existing heading).
	 *
	 * The save side already scrolls (core's sectionanchor for a section edit;
	 * AppendSectionEditPage::addedSectionAnchor for the append flows); only the
	 * Cancel path needed the fragment.
	 */
	private static function wireSectionReturnAnchor(
		\MediaWiki\EditPage\EditPage $editor,
		OutputPage $out
	): void {
		$request = $editor->getContext()->getRequest();
		$action = (string)$request->getVal( 'action', '' );
		$section = 0;
		$pageEnd = false;
		if ( $action === 'appendsection' ) {
			$section = max( 0, $request->getInt( 'wbsection', 0 ) );
			$pageEnd = $section === 0;
		} elseif ( is_string( $editor->section )
			&& $editor->section !== '' && $editor->section !== 'new'
		) {
			$section = (int)$editor->section;
		}

		$heading = null;
		if ( $pageEnd ) {
			$content = $editor->getArticle()->getPage()->getContent();
			if ( $content instanceof \MediaWiki\Content\TextContent ) {
				$heading = \LibreScienceTools\Spec\SectionSummary::lastHeading( $content->getText() );
			}
		} elseif ( $section > 0 ) {
			$content = $editor->getArticle()->getPage()->getContent();
			if ( $content instanceof \MediaWiki\Content\TextContent ) {
				$sectionContent = $content->getSection( $section );
				if ( $sectionContent instanceof \MediaWiki\Content\TextContent ) {
					$heading = \LibreScienceTools\Spec\SectionSummary::topmostHeading(
						$sectionContent->getText()
					);
				}
			}
		}
		if ( $heading === null || $heading === '' ) {
			return;
		}
		$name = MediaWikiServices::getInstance()
			->getParserFactory()
			->getMainInstance()
			->guessSectionNameFromWikiText( $heading );
		if ( $name === '' ) {
			return;
		}
		// Match core's post-edit redirect encoding (Chrome double-escapes an
		// unencoded fragment).
		$out->addJsConfigVars(
			'wbSectionReturnAnchor',
			'#' . urlencode( mb_substr( $name, 1 ) )
		);
		$out->addModules( 'ext.libreScienceTools.sectionreturn' );
	}

	/**
	 * BeforeInitialize: delegate a token-authenticated LLM-context raw fetch
	 * to the token owner (see LLMContextGate). Runs before the core read
	 * check in ActionEntryPoint::performRequest(), so Lockdown-gated raw
	 * URLs work for a valid token.
	 */
	public static function onBeforeInitialize( $title, $unused, $output, $user, $request, $wiki ): void {
		LLMContextGate::onBeforeInitialize( $title, $unused, $output, $user, $request, $wiki );
	}

	public static function onBeforePageDisplay( OutputPage $out, $skin ): void {
		$title = $out->getTitle();
		if ( $title === null ) {
			return;
		}

		// Content lint (editors only): a collapsible warning banner above the
		// content plus the toolbar badge when the page has problems. The
		// rules are the shared Spec\ContentLint engine (see Special:ContentLint
		// and action=wbcontentlint).
		self::wireContentLint( $out, $title );

		// "Copy LLM context" joins the page toolbar on every existing
		// non-Special page (content pages, File:, media namespaces,
		// category/template pages and entity pages).
		self::wireLLMContext( $out, $title );

		if ( $out->isArticle() && self::mediaNamespaceFor( $title ) !== null ) {
			self::wireMediaFacts( $out, $title );
			self::wireMentionToolbar( $out, $title );
		}

		// Category: pages get the same "Copy internal mention" button as the
		// content pages (a leading colon keeps the link from categorising).
		if ( $out->isArticle() && $title->getNamespace() === NS_CATEGORY ) {
			self::wireMentionToolbar( $out, $title );
			return;
		}

		// Template: pages — the inline title toolbar's "Copy embed code"
		// copies the transclusion snippet `{{Template name}}` (the same
		// title-row primitive the content pages use). The printable-version
		// Download button joins the same row (see wirePrintModule).
		if ( $out->isArticle() && $title->getNamespace() === NS_TEMPLATE && $title->exists() ) {
			$out->addJsConfigVars( 'wbTemplateSnippet', '{{' . $title->getText() . '}}' );
			$out->addModules( 'ext.libreScienceTools.contentpagetoolbar' );
		}

		// Source:<label>/archivedText: the automatic-archive disclaimer
		// banner. OutputPage-level (not parser output) so it is not cached
		// and can be dismissed for the current view only — a refresh brings
		// it back. It prints with the page (browser Save-as-PDF / Ctrl-P).
		if ( $out->isArticle()
			&& \LibreScienceTools\SourceArchive\SourceArchiveBanner::isArchivePage( $title )
		) {
			$out->prependHTML(
				\LibreScienceTools\SourceArchive\SourceArchiveBanner::html(
					$title,
					$out,
					MediaWikiServices::getInstance()->get( 'LibreScienceTools.Config' )
				)
			);
			$out->addModules( 'ext.libreScienceTools.sourcearchive' );
		}

		// Internal-use media: logged-in readers carry a short-lived signed
		// cookie that nginx verifies for /images/ requests (secure_link),
		// so the media gate costs no PHP request. Anonymous users get no
		// cookie; the File: page and Special:SourceFile show a login prompt.
		InternalFile::setMediaCookie( $out->getRequest()->response(), $out->getUser() );

		// Core edit page: a stale CSRF edit token forces a PREVIEW
		// (session_fail_preview) instead of saving. When the POST is
		// same-origin, mark the response so resources/editsessionretry.js can
		// resubmit it ONCE with the fresh token the re-rendered form carries.
		// A cross-site POST (or a missing Origin/Referer) keeps core's safe
		// preview; wbTokenRetry stops a retry loop.
		self::wireEditSessionRetry( $out );

		// Display titles: `User:Rongzhou/Pretty good Linux` renders as
		// "Pretty good Linux by @Rongzhou" (the author link is added by
		// resources/userpagetitle.js; the server text is the no-JS fallback
		// and the correct <title>), and a content page in a non-main
		// namespace (`Source:Beloved`) renders as "Beloved in Source".
		// Both rules share one article-view guard + one setPageTitle path.
		self::applyDisplayTitle( $out, $title );

		// Printable-version enhancements on every existing article page
		// (namespace/subpage-stripped title + centered authors + the
		// cover-page popup); Special:, Item:/Property: and File: pages are
		// excluded (File: has its own copy toolbar).
		self::wirePrintModule( $out, $title );

		// Dual-track math renderer: expose the resolved renderer preference
		// and the Appearance-panel toggle module on the Vector skins.
		self::wireMathRenderer( $out, $skin );

		// Core page-action / tools links as icon-only Codex-mask controls on
		// Vector 2022 (Edit, View history, Move, Delete, Protect, What links
		// here, Related changes, Printable version, Page information, Cite
		// this page; the core Watch star stays untouched).
		self::wireCoreActionIcons( $out, $skin );

		// Content-page layout: wikitable horizontal scrolling, float clearing
		// (a tall image must not overlap the next section), the figure width
		// constraint (a long caption/credit line must not widen a 250 px
		// video into a 542 px box) and the click-to-fullscreen viewer.
		self::wireContentLayout( $out, $title );

		// Special:Upload — the semantic license combobox needs the entity
		// autocomplete (native formatting, same as the Add* pages) and the
		// URL validate button + 429 blob fallback. The wiring span is
		// rendered by UploadHooks::onUploadFormSourceDescriptors; these
		// modules make it functional. Without them the combobox is a plain
		// OOUI widget and the validate button never renders.
		if ( $title->isSpecial( 'Upload' ) ) {
			// The fetch submission (resources/uploadform.js) reads
			// this marker from the response document: a stale CSRF token is
			// refreshed and the form + selected file are kept, instead of
			// leaving the user on a "loss of session data" page.
			$request = \MediaWiki\Context\RequestContext::getMain()->getRequest();
			$user = \MediaWiki\Context\RequestContext::getMain()->getUser();
			if ( $request->wasPosted() && $request->getCheck( 'wpUpload' )
				&& !$user->matchEditToken( $request->getVal( 'wpEditToken' ) )
			) {
				$out->addBodyClasses( 'wb-upload-token-failed' );
			}
			$out->addModules( 'ext.libreScienceTools.entitysuggest' );
			$out->addModules( 'ext.libreScienceTools.uploadmeta' );
			$out->addModules( 'ext.libreScienceTools.entityconfirm' );
			// The semantic-entity author NAME panel (paste names → Search →
			// confirm each match; the ids land in the entity field). The
			// collective class list feeds the quick-create dialog.
			$out->addModules( 'ext.libreScienceTools.authorsearch' );
			// The create dialog's same-origin iframe styling (shared with the
			// parent-creation dialog).
			$out->addModules( 'ext.libreScienceTools.parentdialog' );
			$out->addJsConfigVars(
				'wbAuthorCollectiveClasses',
				\LibreScienceTools\Fields\PersonPanelFields::collectiveClasses(
					MediaWikiServices::getInstance()->get( 'LibreScienceTools.Config' ),
					static fn ( string $key ): string => wfMessage( $key )->text()
				)
			);
			// Clipboard/drag intake. Dependency-free, so it binds before the
			// heavier modules above finish loading — a paste in that window
			// (cold ResourceLoader cache) would otherwise be silently lost.
			$out->addModules( 'ext.libreScienceTools.uploadpaste' );
			// Source-field gating, the empty author/license warning and the
			// same-origin fetch upload submission (2026-10 batch).
			$out->addModules( 'ext.libreScienceTools.uploadform' );
			// Local-file preview + client-side resize + extension
			// auto-correction (the same module the Add* portrait/logo
			// sections load).
			$out->addModules( 'ext.libreScienceTools.uploadimage' );
			return;
		}

		// Every Special:Update* page (content items, semantic entities,
		// UpdateFile) gets the per-field clear/undo control. The Update form
		// is prefilled, so clearing a field is the explicit removal gesture;
		// Spec\StatementSnapshot decides server-side whether the blank may
		// remove the statement.
		if ( $title->isSpecialPage() && str_starts_with( $title->getText(), 'Update' ) ) {
			$out->addModules( 'ext.libreScienceTools.clearfields' );
		}

		// AddPerson/UpdatePerson — the place-of-birth/death fields are OSM
		// AddPerson/UpdatePerson — the place-of-birth/death fields are OSM
		// search comboboxes (osm-places): osmsuggest.js wires them to
		// Nominatim (browser-first). The AddSource/UpdateSource legal classes
		// reuse the same combobox for the territorial-jurisdiction field.
		// isSpecial() covers the class-scoped subpages too
		// (Special:AddSource/legalCase/manual).
		if ( $title->isSpecial( 'AddPerson' ) || $title->isSpecial( 'UpdatePerson' )
			|| $title->isSpecial( 'AddSource' ) || $title->isSpecial( 'UpdateSource' )
		) {
			$out->addModules( 'ext.libreScienceTools.osmsuggest' );
		}

		// File: pages — the "Copy internal embed code" / "Copy direct link"
		// buttons rendered inline to the right of the file-name title, plus
		// the upload hand-off (a File: page that is a Special:Upload
		// destination carries ?wbuploadcopy=1 / ?wbanother=1). The media URL
		// and the page name ride JS config vars, so the module needs no API
		// roundtrip. Non-files (redlinks) render nothing.
		if ( $title->getNamespace() === NS_FILE ) {
			// Internal-use file: anonymous readers keep the description and
			// metadata ("file info") but not the media controls — the core
			// file block is hidden by the style module, and the notice is
			// added by onImageOpenShowImageInlineBefore. Logged-in readers
			// get the normal page (the media cookie set above passes the
			// nginx gate).
			if ( InternalFile::isInternal( $title ) ) {
				$out->addBodyClasses( 'wb-internal-file' );
				if ( $out->getUser()->isAnon() ) {
					$out->addBodyClasses( 'wb-internal-file-anon' );
					$out->addModuleStyles( [
						'mediawiki.codex.messagebox.styles',
						'ext.libreScienceTools.internalfile',
					] );
					return;
				}
			}
			$file = MediaWikiServices::getInstance()->getRepoGroup()->findFile( $title );
			if ( $file !== false ) {
				$out->addJsConfigVars( 'wbFileName', $title->getText() );
				$out->addJsConfigVars( 'wbFileUrl', MediaUrl::version( $file, $file->getFullUrl() ) );
				$out->addJsConfigVars( 'wbFileMime', (string)$file->getMimeType() );
				// Interactive SVGs (inkscape:label="hotspot-…" markers) must
				// be embedded via {{#interactive-svg:…}}, not [[File:…]].
				$out->addJsConfigVars(
					'wbFileIsInteractiveSvg',
					class_exists( \MediaWiki\Extension\InteractiveSvg\InteractiveSvgDetector::class )
						&& \MediaWiki\Extension\InteractiveSvg\InteractiveSvgDetector::isInteractiveFile( $file )
				);
				// Bulk-delete of every older revision (resources/filepage.js).
				// The API enforces the same right; the flag only decides
				// whether the button is rendered.
				$out->addJsConfigVars(
					'wbFileCanDeleteVersions',
					$out->getUser()->isAllowed( 'delete' )
				);
				// PDF with a current Markdown extraction: the toolbar's
				// "Read extracted text" link.
				if ( \LibreScienceTools\Pdf\PdfTextExtractor::isPdf( $title )
					&& !\LibreScienceTools\Pdf\PdfTextExtractor::needsExtraction( $title )
				) {
					$out->addJsConfigVars(
						'wbExtractedTextUrl',
						\MediaWiki\SpecialPage\SpecialPage::getTitleFor( 'SourceText' )->getFullURL( [
							'file' => $title->getPrefixedText(),
						] )
					);
				}
				$out->addModules( 'ext.libreScienceTools.filepage' );
				// Video/audio File: pages carry the TimedMediaHandler player:
				// videoshare hides its end card and adds the control-bar
				// share button (?embedplayer=true pages are File: pages too).
				$out->addModules( 'ext.libreScienceTools.videoshare' );
				// Semantic facts + new-version upload live at
				// Special:UpdateFile — reached from the "Edit metadata" view
				// action next to Edit (Hooks::addEditMetadataAction).
			}
			return;
		}

		// Classic per-kind pages (Source: / FOSS: / Person: / Collective: /
		// Software:) carry the SAME action toolbar as their item's Item:
		// page — the "Update basic information" / "Edit content" button,
		// the "Copy internal citation" button (source classes) and the
		// embed/citation gadget. The page → item id comes from the
		// site-link store (the same resolution the parser functions and the
		// Sitelink tab use) — no client API roundtrip. A page without a
		// sitelink (a /fr translation subpage) renders no toolbar.
		if ( $title->exists() && self::isClassicEntityNamespace( $title->getNamespace() ) ) {
			$itemId = WikibaseRepo::getStore()->newSiteLinkStore()
				->getItemIdForLink( 'wikibase', $title->getPrefixedText() );
			if ( $itemId !== null ) {
				// On a classic page the "Update basic information" flow must
				// return the user HERE (the classic page), not to Item: —
				// the frompage marker rides the Update form.
				self::wireItemToolbar( $out, $itemId->getSerialization(), true );
				self::wireMentionButton( $out, $title, $itemId->getSerialization() );
			}
			self::wireSectionControls( $out, $title );
			return;
		}

		// Every other classic article page (Main, Help, User, Cheatsheet,
		// HowItWorks, Forum, RonzzIT, …) — the per-section controls, plus the
		// page-level "Copy internal mention"/"Copy citation" toolbar. Entity
		// pages (Item:/Property:), Special pages, File: pages, the technical
		// namespaces and talk pages are excluded; the per-kind classic
		// namespaces are handled above.
		if ( self::isClassicArticleTitle( $title ) ) {
			self::wireSectionControls( $out, $title );
			// The "Copy citation" action cites the PAGE itself (title +
			// canonical URL + last-revision date) — NOT a sitelinked item.
			$out->addJsConfigVars( 'wbCitePage', $title->getPrefixedText() );
			$out->addModules( 'ext.libreScienceTools.contentpagetoolbar' );
			return;
		}

		$namespaceLookup = WikibaseRepo::getEntityNamespaceLookup();
		$itemNamespace = $namespaceLookup->getEntityNamespace( Item::ENTITY_TYPE );
		if ( $itemNamespace === false || $title->getNamespace() !== $itemNamespace ) {
			return;
		}

		$entityId = self::parseItemId( $title->getText() );
		if ( $entityId === null ) {
			return;
		}

		self::wireItemToolbar( $out, $entityId->getSerialization() );

		// Entity-page toolbar parity with the classic per-kind pages: an item
		// whose `wikibase` sitelink points at a classic per-kind page
		// (Source:/Person:/Collective:/FOSS:/Software:) renders the SAME
		// "Copy internal mention" button. The copied link TARGETS that
		// classic page (the reader-facing page), never Item:Q… — which is
		// why the item→page lookup lives here instead of reusing wgTitle.
		// An item with no classic page (a quotation, an API-created item)
		// renders nothing: there is no page to mention.
		$classicTitle = self::classicPageTitleForItem( $entityId->getSerialization() );
		if ( $classicTitle !== null ) {
			self::wireMentionButton( $out, $classicTitle, $entityId->getSerialization() );
		}

		// Content items (quotation / math / code-snippet) carry NO classic
		// page — render their embed fragment directly below the toolbar, so
		// the Item page shows the actual content next to its statements.
		if ( self::contentKindForItem( $entityId->getSerialization() ) !== null ) {
			$out->addJsConfigVars( 'wbContentPreviewItem', $entityId->getSerialization() );
			$out->addModules( 'ext.libreScienceTools.contentpreview' );
		}

		$oembedUrl = SpecialPage::getTitleFor( 'Embed', 'oembed' )
			->getFullURL( [ 'url' => $title->getFullURL() ] );
		$out->addLink( [
			'rel' => 'alternate',
			'type' => 'application/json+oembed',
			'href' => $oembedUrl,
		] );
	}

	/**
	 * Surface Wikibase items in Special:Search.
	 *
	 * Core SearchMySQL indexes page TEXT: Item: pages carry no page text, so
	 * an item label can never appear in the normal results — searching
	 * "Ring" misses "2.2: Rings" even though the item's label contains it.
	 * The term store has the labels, but wbsearchentities is prefix-only and
	 * is only used by the combobox API. This hook appends a compact "Items"
	 * section backed by the same CONTAINS search (Search\EntityTermSearch)
	 * the comboboxes use.
	 *
	 * Scope: the default/all profiles, the normal `advanced` landing profile
	 * (whose namespace set includes Item on this instance), and an explicit
	 * Item: namespace selection. A search restricted to another namespace
	 * keeps core's results only.
	 */
	public static function onSpecialSearchResultsAppend(
		SpecialSearch $specialSearch,
		OutputPage $output,
		string $term
	): void {
		$term = trim( $term );
		if ( $term === '' || $specialSearch->getPrefix() !== '' ) {
			return;
		}
		$namespace = WikibaseRepo::getEntityNamespaceLookup()
			->getEntityNamespace( Item::ENTITY_TYPE );
		if ( $namespace === false ) {
			return;
		}
		// The normal site search lands on `profile=advanced` (the request
		// carries `fulltext=1` and no explicit profile), whose resolved
		// namespace set includes Item: on this instance. `default`/`all`
		// always include it; an explicit namespace selection includes it
		// only when the user kept the Item checkbox.
		$profile = (string)$specialSearch->getProfile();
		$namespaces = $specialSearch->getNamespaces();
		$explicitNamespace = false;
		foreach ( $specialSearch->getRequest()->getValueNames() as $name ) {
			if ( preg_match( '/^ns\d+$/', $name ) === 1 ) {
				$explicitNamespace = true;
				break;
			}
		}
		if ( !in_array( $namespace, $namespaces, true )
			&& $profile !== 'default' && $profile !== 'all' && $profile !== ''
			&& !( $profile === 'advanced' && !$explicitNamespace )
		) {
			return;
		}

		$search = MediaWikiServices::getInstance()
			->getService( 'LibreScienceTools.EntityTermSearch' );
		$entries = $search->search(
			$term,
			$output->getLanguage()->getCode(),
			10,
			[],
			false,
			[],
			// Global search also matches descriptions and tolerates typos;
			// the comboboxes keep labels + aliases only (ApiEntitySearch).
			true,
			true
		);
		if ( $entries === [] ) {
			return;
		}

		$linkRenderer = $specialSearch->getLinkRenderer();
		$items = '';
		foreach ( $entries as $entry ) {
			$id = (string)( $entry['id'] ?? '' );
			if ( $id === '' ) {
				continue;
			}
			$label = (string)( $entry['label'] ?? $id );
			$link = $linkRenderer->makeKnownLink(
				SpecialPage::getTitleFor( 'EntityPage', $id ),
				$label
			);
			$description = (string)( $entry['description'] ?? '' );
			$items .= Html::rawElement(
				'li',
				[],
				Html::rawElement( 'div', [ 'class' => 'mw-search-result-heading' ], $link )
				. ( $description !== ''
					? Html::element( 'div', [ 'class' => 'searchresult' ], $description )
					: '' )
			);
		}
		if ( $items === '' ) {
			return;
		}

		$output->addModuleStyles( 'ext.libreScienceTools.search' );
		$output->addHTML(
			Html::rawElement(
				'div',
				[ 'class' => 'wb-search-items' ],
				Html::element(
					'h2',
					[ 'class' => 'wb-search-items-heading' ],
					$specialSearch->msg( 'libresciencetools-search-items' )->text()
				)
				. Html::rawElement( 'ul', [], $items )
			)
		);
	}

	/**
	 * Render the article H1 with the house display-title rules:
	 *
	 *  - `User:Rongzhou/Pretty good Linux` → "Pretty good Linux by
	 *    @Rongzhou": the root segment is the author (the username), the rest
	 *    is the page title. The author is a real link (added client-side —
	 *    OutputPage's page-title sanitizer allows only formatting tags, not
	 *    <a>); the server-side setPageTitle() gives no-JS readers the same
	 *    text and fixes the browser <title>.
	 *  - a content page in any other non-main namespace (`Source:Beloved`)
	 *    → "Beloved in Source" (Spec\NamespacePageTitle).
	 *
	 * Root user pages, Main-namespace pages and non-view requests
	 * (edit/history/raw) keep the real page title. The single isArticle()
	 * guard here is the shared gate for both rules.
	 */
	private static function applyDisplayTitle(
		OutputPage $out,
		\MediaWiki\Title\Title $title
	): void {
		// The H1 is only the article view; edit/history/diff must keep the
		// real page title.
		if ( !$out->isArticle() ) {
			return;
		}
		$namespace = $title->getNamespace();
		if ( $namespace === NS_USER && $title->isSubpage() ) {
			self::applyUserPageTitle( $out, $title );
			return;
		}
		if ( $namespace === NS_MAIN || $namespace === NS_USER || !$title->isContentPage() ) {
			return;
		}
		$in = wfMessage( 'libresciencetools-namespacepagetitle-in' )
			->inLanguage( $title->getPageLanguage() )
			->text();
		$display = \LibreScienceTools\Spec\NamespacePageTitle::html(
			$title->getText(),
			(string)$title->getNsText(),
			$in
		);
		if ( $display !== null ) {
			$out->setPageTitle( $display );
			// Progressive enhancement: the page-title sanitizer keeps the
			// <span>s but strips <a>, so the namespace name becomes an
			// index link client-side (the userpagetitle.js pattern). The
			// numeric namespace id keeps the URL stable across localizations.
			$out->addJsConfigVars( 'wbNamespacePageTitle', [
				'url' => SpecialPage::getTitleFor(
					'EntityIndex',
					(string)$namespace
				)->getLocalURL(),
			] );
			$out->addModules( 'ext.libreScienceTools.namespacepagetitle' );
		}
	}

	/**
	 * Userspace subpage branch of applyDisplayTitle(): "<subpage> by @<user>"
	 * plus the client-side author link wiring.
	 */
	private static function applyUserPageTitle(
		OutputPage $out,
		\MediaWiki\Title\Title $title
	): void {
		$parts = \LibreScienceTools\Spec\UserPageTitle::split( $title->getText() );
		if ( $parts === null ) {
			return;
		}
		$userTitle = \MediaWiki\Title\Title::newFromText( 'User:' . $parts['user'] );
		if ( $userTitle === null ) {
			return;
		}
		$by = wfMessage( 'libresciencetools-userpagetitle-by' )
			->inLanguage( $title->getPageLanguage() )
			->text();
		$out->setPageTitle( $parts['title'] . ' ' . $by . ' @' . $parts['user'] );
		$out->addJsConfigVars( 'wbUserPageTitle', [
			'title' => $parts['title'],
			'by' => $by,
			'user' => $parts['user'],
			'url' => $userTitle->getLocalURL(),
			'exists' => $userTitle->isKnown(),
		] );
		$out->addModules( 'ext.libreScienceTools.userpagetitle' );
	}

	/**
	 * Load the content-page layout modules on classic article pages: table
	 * scroll wrappers, float clearing, the figure width constraint, the
	 * tall-figure centred row, the native fullscreen image viewer and the
	 * selected-text interlinking toolbar/highlighter. The credits module
	 * depends on contentlayout (it moves a wikitable's credits into one
	 * paragraph below the wrapped table). videoshare replaces the
	 * TimedMediaHandler end card on any media player on the page.
	 */
	private static function wireContentLayout( OutputPage $out, \MediaWiki\Title\Title $title ): void {
		if ( !self::isClassicArticleTitle( $title ) ) {
			return;
		}
		$out->addModules( 'ext.libreScienceTools.contentlayout' );
		$out->addModules( 'ext.libreScienceTools.mediaviewer' );
		$out->addModules( 'ext.libreScienceTools.selectionlinks' );
		$out->addModules( 'ext.libreScienceTools.videoshare' );
	}

	/**
	 * Wire the printable-version module on an existing article page: the
	 * namespace- and subpage-stripped title (`Title::getSubpageText()`, the
	 * `wbPrintTitle` JS config) plus the "Download" toolbar menu and the
	 * core sidebar "Printable version" link interception. Special pages,
	 * Wikibase entity pages and File: pages are skipped (the File: page
	 * already has its own copy toolbar).
	 *
	 * `wbPrintToolbar` tells the button which page-toolbar surface to join:
	 * the classic per-kind pages carry the shared `.wb-embed-toolbar` row
	 * (block, below the title), ordinary content pages the inline
	 * `.wb-content-page-toolbar`; every other article page gets the block row.
	 */
	private static function wirePrintModule( OutputPage $out, \MediaWiki\Title\Title $title ): void {
		if ( !$title->exists() || $title->isSpecialPage()
			|| $title->getNamespace() === NS_FILE
			|| self::mediaNamespaceFor( $title ) !== null
			|| self::isEntityNamespace( $title->getNamespace() )
		) {
			return;
		}
		// An archive page has no contributors of its own to credit and no
		// meaningful subpage title ("archivedText"): its print cover names the
		// SOURCE work and its archive provenance instead (print.js).
		$printTitle = $title->getSubpageText();
		$archive = null;
		if ( \LibreScienceTools\SourceArchive\SourceArchiveBanner::isArchivePage( $title ) ) {
			$archive = \LibreScienceTools\SourceArchive\SourceArchiveBanner::coverData(
				$title,
				$out,
				MediaWikiServices::getInstance()->get( 'LibreScienceTools.Config' )
			);
		}
		if ( $archive !== null ) {
			$printTitle = $archive['filename'];
			$out->addJsConfigVars( 'wbPrintArchive', $archive );
		}
		$out->addJsConfigVars( 'wbPrintTitle', $printTitle );
		// Every classic article page (Main, Help, User, Cheatsheet, …) carries
		// the inline `.wb-content-page-toolbar` row, so Download joins it
		// there. The classic per-kind namespaces (Source:/Person:/…) are the
		// exception: they carry the block `.wb-embed-toolbar` row. Template:
		// pages share the inline row too (the "Copy embed code" button).
		$contentPage = ( self::isClassicArticleTitle( $title )
			&& !self::isClassicEntityNamespace( $title->getNamespace() ) )
			|| $title->getNamespace() === NS_TEMPLATE;
		$out->addJsConfigVars( 'wbPrintToolbar', $contentPage ? 'content' : 'embed' );
		$out->addModules( 'ext.libreScienceTools.print' );
	}

	/**
	 * Wire the "Copy LLM context" dropdown into the page toolbar.
	 *
	 * The LLM-friendly URL is the page's `?action=raw&templates=expand`
	 * endpoint (templates, embedded content and `<ref>` citations recursively
	 * expanded — see onRawPageViewBeforeOutput and Spec\NestedRefExpansion).
	 * Entity pages (Item:/Property:) reject action=raw for their content
	 * model (HTTP 415), so they point at Special:EntityData/<id>.json.
	 *
	 * The button renders on every existing non-Special page.
	 * `wbLLMContextToolbar` picks the toolbar surface in
	 * resources/llmcontext.js: `file` → the File: title toolbar, `embed` →
	 * the shared block `.wb-embed-toolbar` row (classic per-kind and entity
	 * pages), `content` → the inline title row.
	 */
	private static function wireLLMContext( OutputPage $out, Title $title ): void {
		if ( !$title->exists() || $title->isSpecialPage() ) {
			return;
		}
		$service = MediaWikiServices::getInstance()->get( 'LibreScienceTools.LlmContextService' );
		$meta = $service->describeTitle( $title, $out->getUser(), $out->getLanguage() );
		if ( $meta === null ) {
			return;
		}
		// Access-gated LLM context: mint a short-lived, resource-scoped token
		// when the viewer is a registered user with access (Lockdown-gated
		// page, internal-use File: page, or a Source raw target whose
		// companion/access file is internal-use).
		if ( $meta['needsToken'] && $meta['resource'] !== null ) {
			$token = LLMContextGate::mint( $meta['resource'], $out->getUser() );
			if ( $token !== null ) {
				$out->addJsConfigVars( 'wbLLMContextToken', $token );
				$out->addJsConfigVars(
					'wbLLMContextTokenValidity',
					LLMContextGate::validityLabel( $out->getLanguage() )
				);
			}
		}
		$out->addJsConfigVars( 'wbLLMContextUrl', $meta['url'] );
		$out->addJsConfigVars( 'wbLLMContextToolbar', $meta['surface'] );
		if ( $meta['sourceRaw'] ) {
			$out->addJsConfigVars( 'wbLLMContextPageRange', true );
			$out->addJsConfigVars( 'wbLLMContextPageRangeMax', (int)$meta['pageMax'] );
			if ( (int)$meta['sectionMax'] > 0 ) {
				$out->addJsConfigVars( 'wbLLMContextSectionRange', true );
				$out->addJsConfigVars( 'wbLLMContextSectionRangeMax', (int)$meta['sectionMax'] );
			}
		}
		if ( $title->getNamespace() === NS_SOURCE && $meta['citation'] !== null ) {
			$out->addJsConfigVars( 'wbLLMContextCitation', $meta['citation'] );
		}
		$out->addModules( 'ext.libreScienceTools.llmcontext' );
	}

	/**
	 * The HTML-comment header prepended to an `action=raw&templates=expand`
	 * LLM context response: the token + usage instructions when the request
	 * is token-authenticated, and the raw media link on File: pages.
	 */
	private static function llmContextRawHeader( Title $title ): string {
		$auth = LLMContextGate::authorized();
		$isFile = $title->getNamespace() === NS_FILE;
		if ( $auth === null && !$isFile ) {
			return '';
		}
		$language = \MediaWiki\Context\RequestContext::getMain()->getLanguage();
		$token = $auth['token'] ?? '';
		$context = [
			'title' => $title->getPrefixedText(),
			'resourceUrl' => $title->getFullURL(),
			'token' => $token,
			'expires' => $auth !== null ? gmdate( 'Y-m-d H:i', $auth['expiry'] ) : '',
			'validity' => $auth !== null ? LLMContextGate::validityLabel( $language ) : '',
			'mediaUrl' => '',
			'examples' => [],
		];
		if ( $isFile ) {
			$locator = MediaWikiServices::getInstance()->get( 'LibreScienceTools.LlmContextLocator' );
			$context['mediaUrl'] = $locator->fileMedia( $title, $token !== '' ? $token : null )['url'];
		}
		if ( $auth !== null ) {
			$rawUrl = $title->getFullURL( [ 'action' => 'raw', 'templates' => 'expand' ] );
			$examples = [];
			if ( $isFile && $context['mediaUrl'] !== '' ) {
				$examples[] = $context['mediaUrl'];
			}
			$examples[] = LLMContextToken::appendToUrl( $rawUrl, $token );
			$examples[] = LLMContextToken::appendToUrl( $rawUrl . '&section=1', $token );
			$context['examples'] = $examples;
		}
		return LLMContextHeader::rawComment(
			$context,
			static function ( string $key, ...$args ): string {
				return wfMessage( $key, ...array_map( 'strval', $args ) )
					->inContentLanguage()->text();
			}
		);
	}

	/**
	 * Expose the resolved math renderer preference to the client and load the
	 * Appearance-panel toggle on the Vector skins.
	 */
	private static function wireMathRenderer(
		OutputPage $out,
		$skin
	): void {
		$skinName = is_object( $skin ) && method_exists( $skin, 'getSkinName' )
			? $skin->getSkinName()
			: '';
		if ( !in_array( $skinName, [ 'vector-2022', 'vector' ], true ) ) {
			return;
		}
		$out->addJsConfigVars( 'wbMathRenderer', self::resolveMathRendererPreference() );
		$out->addModules( 'ext.libreScienceTools.mathrenderer' );
	}

	/**
	 * Core page-action / tools links as icon-only Codex-mask controls on
	 * Vector 2022 (see resources/pageactions.css). The stylesheet targets the
	 * stable core link ids (Edit / View source, View history, Move, Delete,
	 * Protect / Unprotect, What links here, Related changes, Printable
	 * version, Page information, Cite this page — the last is a dormant
	 * selector because CiteThisPage is not enabled; the house "Copy citation"
	 * title-toolbar button already covers citation copying). The small
	 * pageactions.js promotes the label text into the hover `title` where
	 * core has none (the More-menu mirrors) and adds the root scoping class,
	 * so a JS failure keeps the plain text labels. The core Watch star is
	 * left untouched (Vector already renders it as an icon).
	 */
	private static function wireCoreActionIcons(
		OutputPage $out,
		$skin
	): void {
		$skinName = is_object( $skin ) && method_exists( $skin, 'getSkinName' )
			? $skin->getSkinName()
			: '';
		if ( $skinName !== 'vector-2022' ) {
			return;
		}
		$out->addModules( 'ext.libreScienceTools.pageactions' );
	}

	/**
	 * Resolve the dual-track math renderer preference for the given user /
	 * request (defaults to the main request context).
	 */
	private static function resolveMathRendererPreference( $user = null, $request = null ): string {
		$context = \MediaWiki\Context\RequestContext::getMain();
		$user = $user ?? $context->getUser();
		$request = $request ?? $context->getRequest();
		$isNamed = $user->isRegistered();
		$option = $isNamed
			? (string)MediaWikiServices::getInstance()->getUserOptionsLookup()
				->getOption( $user, MathRendererPreference::USER_OPTION, '' )
			: '';
		$cookie = $request->getCookie( MathRendererPreference::COOKIE_NAME );
		$query = $isNamed ? null : (string)$request->getVal( MathRendererPreference::QUERY_PARAM, '' );
		return MathRendererPreference::resolve(
			$option,
			is_string( $cookie ) ? $cookie : null,
			$query,
			$isNamed
		);
	}

	/**
	 * Register the hidden `wb-math-renderer` user preference so action=options
	 * can save it (the Appearance toggle is the UI).
	 */
	public static function onGetPreferences( $user, &$prefs ): void {
		$prefs[ MathRendererPreference::USER_OPTION ] = [ 'type' => 'api' ];
	}

	/**
	 * SimpleMathJaxResourceModules hook: choose the per-request math renderer
	 * module for a page that contains math. On classic article pages, the
	 * reader's preference selects KaTeX (default) or MathJax; pages using
	 * KaTeX-incompatible TeX automatically fall back to MathJax.
	 */
	public static function onSimpleMathJaxResourceModules(
		$title,
		$user,
		$parserOutput,
		array &$modules
	): void {
		if ( !$title instanceof \MediaWiki\Title\Title || !self::isClassicArticleTitle( $title ) ) {
			return;
		}
		$preference = self::resolveMathRendererPreference( $user );
		if ( $preference !== MathRendererPreference::KATEX ) {
			return;
		}
		if ( $parserOutput->getExtensionData( 'smj-katex-incompatible' ) ) {
			return;
		}
		$modules = [ 'ext.libreScienceTools.contentmath' ];
	}

	/**
	 * The auto-appended `== Subpages ==` section on a classic article page.
	 *
	 * OutputPageBeforeHTML (not ParserAfterTidy) because the list depends on
	 * OTHER pages: a parser-cache entry would go stale the moment a subpage
	 * is created or deleted, while this pass runs per view on the cached
	 * article HTML. The section is inserted immediately before the page's
	 * References heading (or appended when it has none).
	 *
	 * The translation copies (`/fr`, `/eo`, …) and the Source access
	 * archive (`/archivedText`) are not content children and are skipped.
	 */
	public static function onOutputPageBeforeHTML( OutputPage $out, string &$text ): void {
		if ( !$out->isArticle() || $out->getRequest()->getInt( 'diff' ) !== 0 ) {
			return;
		}
		$title = $out->getTitle();
		if ( $title === null || !self::isClassicArticleTitle( $title ) ) {
			return;
		}
		$subpages = [];
		foreach ( $title->getSubpages() ?? [] as $subpage ) {
			if ( $subpage instanceof \MediaWiki\Title\Title ) {
				$subpages[] = $subpage->getPrefixedText();
			}
		}
		if ( $subpages === [] ) {
			return;
		}
		$config = MediaWikiServices::getInstance()->get( 'LibreScienceTools.Config' );
		$excluded = $config instanceof \LibreScienceTools\LibreScienceToolsConfig
			? $config->fallbackLanguages()
			: [ 'en', 'fr', 'eo' ];
		$excluded[] = 'archivedText';
		$language = $out->getLanguage();
		$subpagesLabel = wfMessage( 'libresciencetools-subpages' )
			->inLanguage( $language )->text();
		// The page HEADING is written in the content language (the article
		// text), not the reader's UI language — match the content-language
		// label so a French reader of an English page still finds == References ==.
		$references = wfMessage( 'references' )->inContentLanguage();
		$referencesLabel = $references->exists() ? $references->text() : 'References';
		$text = \LibreScienceTools\Spec\SubpagesSection::inject(
			$text,
			$title->getPrefixedText(),
			$subpages,
			$subpagesLabel,
			$referencesLabel,
			$excluded,
			static fn ( string $prefixed ): string => Title::newFromText( $prefixed )?->getLocalURL() ?? ''
		);
	}

	/**
	 * Adds the automatic section anchors to the parsed HTML: a heading whose
	 * generated id contains math or an illegal fragment character gets an
	 * empty `<span id="…">` derived by Spec\SectionAnchor, so the per-section
	 * "Copy internal mention" / "Copy URL" controls can link to it without a
	 * hand-written `{{anchor}}` (an explicit anchor still wins).
	 *
	 * `ParserAfterTidy` is the same point CodeBlockSpaces uses: the heading
	 * markup and MediaWiki's legacy escaped span already exist, and the parser
	 * cache stores the transformed HTML. Changing this pass requires a parser
	 * cache purge on deploy.
	 */
	public static function onParserAfterTidy( Parser $parser, string &$text ): void {
		$text = \LibreScienceTools\Spec\HeadingAnchors::inject( $text );
		self::wireEmbeddedMediaOpenLinks( $parser );
		self::wireContentLintCategory( $parser );
		// Author-year mentions carry the source item id on the rendered link;
		// register each as a parser-cache dependency so a later author/year
		// correction re-renders every page that mentions the source.
		if ( preg_match_all( '/data-wb-source-item="(Q[1-9]\d*)"/', $text, $matches ) > 0 ) {
			$services = MediaWikiServices::getInstance();
			foreach ( array_unique( $matches[1] ) as $qid ) {
				try {
					$id = new \Wikibase\DataModel\Entity\ItemId( $qid );
					$title = WikibaseRepo::getEntityTitleStoreLookup( $services )->getTitleForId( $id );
					$revId = \LibreScienceTools\Spec\LatestRevision::id(
						WikibaseRepo::getEntityRevisionLookup( $services ),
						$id
					);
				} catch ( \Throwable $e ) {
					continue;
				}
				if ( $title !== null && $title->exists() ) {
					$parser->getOutput()->addTemplate( $title, $title->getArticleID(), $revId );
				}
			}
		}
	}

	/**
	 * Hand the page's embedded files to resources/mediaopen.js: the module
	 * adds the small noprint "Open in a new tab" link to every image / audio /
	 * video / PDF embed on a content page. The link target is the RAW media
	 * URL (not the File: page), so the reader can reach the viewer directly.
	 *
	 * The map rides ParserOutput's JS config vars, so the module needs no API
	 * roundtrip and the parser cache stays valid (a file URL change is a file
	 * page edit, which already invalidates the page).
	 */
	private static function wireEmbeddedMediaOpenLinks( Parser $parser ): void {
		$pageTitle = $parser->getTitle();
		if ( $pageTitle === null || !$pageTitle->isContentPage() ) {
			return;
		}
		$media = $parser->getOutput()->getLinkList(
			\MediaWiki\Parser\ParserOutputLinkTypes::MEDIA
		);
		if ( $media === [] ) {
			return;
		}
		$repoGroup = MediaWikiServices::getInstance()->getRepoGroup();
		$files = [];
		$seen = [];
		foreach ( $media as $row ) {
			$link = $row['link'] ?? null;
			if ( !$link instanceof \MediaWiki\Linker\LinkTarget ) {
				continue;
			}
			$fileTitle = \MediaWiki\Title\Title::newFromLinkTarget( $link );
			if ( $fileTitle->getNamespace() !== NS_FILE ) {
				continue;
			}
			$key = $fileTitle->getDBkey();
			if ( isset( $seen[$key] ) ) {
				continue;
			}
			$file = $repoGroup->findFile( $fileTitle );
			if ( $file === false ) {
				continue;
			}
			$seen[$key] = true;
			$credits = \LibreScienceTools\Media\ImageCredit::creditLinesFor( $fileTitle, $parser );
			$files[] = [
				'name' => $key,
				'url' => MediaUrl::version( $file, $file->getFullUrl() ),
				'page' => $fileTitle->getPrefixedText(),
				// The same credit line the server appends to figure
				// captions; captionless embeds get it client-side.
				'credit' => $credits['credit'],
				// The wikitable variant (file · author · source · licence),
				// placed in ONE paragraph below the table by mediaopen.js
				// instead of inside each cell.
				'tableCredit' => $credits['table'],
				// Attribution statement of the fullscreen viewer's card:
				// `required` / `optional` (Spec\AttributionRequirement).
				'attribution' => $credits['attribution'],
				// Red warning banner: no licence recorded, or none of the
				// recorded licences is an open licence.
				'licenseWarning' => $credits['licenseWarning'] ? '1' : '',
				// An internal-use file's media is login-gated; the module
				// skips its open link for anonymous readers.
				'internal' => \LibreScienceTools\Spec\InternalFile::isInternal( $fileTitle ) ? '1' : '',
			];
		}
		if ( $files === [] ) {
			return;
		}
		$parser->getOutput()->setJsConfigVar( 'wbEmbeddedFiles', $files );
		$parser->getOutput()->addModules( [ 'ext.libreScienceTools.mediaopen' ] );
	}

	/**
	 * Version every thumbnail's media URL with the file's timestamp.
	 *
	 * Core versions only File-description-page thumbnails
	 * (`File::modifyClientThumbUrl` with `isFilePageThumb`). Content pages,
	 * galleries, infoboxes and the `file-link` wrapper need the same
	 * treatment because `/images/` is served `public, immutable` — a
	 * re-upload otherwise leaves the old bytes at the stable URL for the
	 * whole two-week TTL (see MediaUrl).
	 *
	 * @param \MediaWiki\Media\MediaTransformOutput $thumbnail
	 * @param array<string,mixed> &$attribs
	 * @param array<string,mixed>|false &$linkAttribs
	 */
	public static function onThumbnailBeforeProduceHTML(
		$thumbnail,
		array &$attribs,
		&$linkAttribs
	): void {
		$file = $thumbnail->getFile();
		if ( !$file instanceof \MediaWiki\FileRepo\File\File || !$file->getRepo()->isLocal() ) {
			return;
		}

		if ( isset( $attribs['src'] ) && is_string( $attribs['src'] ) ) {
			$attribs['src'] = MediaUrl::version( $file, $attribs['src'] );
		}
		if ( isset( $attribs['srcset'] ) && is_string( $attribs['srcset'] ) ) {
			$attribs['srcset'] = MediaUrl::versionSrcSet( $file, $attribs['srcset'] );
		}

		// Only the `file-link` option points at the media itself; a
		// description/title link points at a wiki page and must be left
		// untouched.
		if ( is_array( $linkAttribs ) && isset( $linkAttribs['href'] )
			&& is_string( $linkAttribs['href'] )
		) {
			// `file-link` hrefs are exactly File::getUrl(); compare
			// scheme-insensitively so a protocol-relative or absolute
			// upload path both match.
			$normalise = static function ( string $url ): string {
				return (string)preg_replace( '#^https?://#', '//', $url );
			};
			if ( $normalise( $linkAttribs['href'] ) === $normalise( $file->getUrl() ) ) {
				$linkAttribs['href'] = MediaUrl::version( $file, $linkAttribs['href'] );
			}
		}
	}

	/**
	 * Mark a same-origin edit POST whose CSRF token was stale, and load the
	 * module that resubmits it once with the (already refreshed) token.
	 *
	 * Core's EditPage forces a preview on a token mismatch — the deliberate
	 * defense against off-site form posts. We only bypass that one extra step
	 * when the original POST came from this wiki (Origin/Referer host), the
	 * user is still logged in, and this is not the automatic retry itself.
	 * Every other case keeps the preview and the user's edit text.
	 */
	private static function wireEditSessionRetry( OutputPage $out ): void {
		$request = \MediaWiki\Context\RequestContext::getMain()->getRequest();
		if ( !$request->wasPosted() || !$request->getCheck( 'wpTextbox1' ) ) {
			return;
		}
		// Preview / diff are explicit requests, not a failed save.
		if ( $request->getCheck( 'wpPreview' ) || $request->getCheck( 'wpDiff' ) ) {
			return;
		}
		// The one automatic retry already happened: never loop.
		if ( $request->getCheck( 'wbTokenRetry' ) ) {
			return;
		}
		$user = \MediaWiki\Context\RequestContext::getMain()->getUser();
		if ( $user->isAnon() ) {
			return;
		}
		if ( $user->matchEditToken( $request->getVal( 'wpEditToken' ) ) ) {
			return;
		}
		$origin = $request->getHeader( 'Origin' );
		if ( $origin === null || $origin === '' ) {
			$origin = $request->getHeader( 'Referer' );
		}
		if ( $origin === null || $origin === ''
			|| !\LibreScienceTools\Spec\SameOrigin::matches( $origin, $request->getFullRequestURL() )
		) {
			return;
		}
		$out->addBodyClasses( 'wb-edit-token-refreshed' );
		$out->addModules( 'ext.libreScienceTools.editsessionretry' );
	}

	/**
	 * The per-section controls (Copy internal mention / Copy URL / Add section
	 * below / Delete section), loaded next to each heading's `[edit]` link on
	 * every classic article page. `wbReferenceSnippet` is the server-resolved
	 * `[[Page name]]` the section "Copy internal mention" control reuses
	 * (Spec\MentionSnippet, the same snippet the page-level button copies).
	 * A Main-namespace page in Category:Proper name keeps its capital initial
	 * (the category is the explicit opt-out; every other Main title is
	 * sentence-cased and resolves identically). Subpages INHERIT the category
	 * from any ancestor title (`Riemann integral/Practice/…` stays capitalised
	 * when the parent is a proper name) — the flag is resolved at read time,
	 * so adding the category to the parent applies to the whole tree.
	 */
	private static function wireSectionControls(
		OutputPage $out,
		\MediaWiki\Title\Title $title
	): void {
		$prefixed = $title->getPrefixedText();
		$isMain = $title->getNamespace() === NS_MAIN;
		$out->addJsConfigVars(
			'wbReferenceSnippet',
			\LibreScienceTools\Spec\MentionSnippet::fromPrefixedTitle(
				$prefixed,
				$isMain,
				$isMain && self::isProperNameTitle( $title )
			)
		);
		// The right-click "Capitalise first letter" variant of the same link.
		$out->addJsConfigVars(
			'wbReferenceSnippetCapitalized',
			\LibreScienceTools\Spec\MentionSnippet::capitalizedFromPrefixedTitle( $prefixed, $isMain )
		);
		// Per-section "Copy LLM context": the page's expanded-wikitext URL;
		// sectionactions.js appends `&section=<n>` so the copied context is
		// that section's content (also on Source: pages, whose page-level
		// LLM context points at the raw source file instead).
		$out->addJsConfigVars(
			'wbSectionLLMContextUrl',
			$title->getFullURL( [ 'action' => 'raw', 'templates' => 'expand' ] )
		);
		$out->addModules( 'ext.libreScienceTools.sectionactions' );
	}

	/**
	 * The page-level "Copy internal mention" action, without the per-section
	 * controls: used on Category: pages and on the media namespaces
	 * (Animation:, GeoGebra:) whose extension owns the rest of the view.
	 * A Category: title is linked with a leading colon (`[[:Category:Foo]]`)
	 * so the mention links to the category instead of adding the page to it.
	 * Category: pages additionally get `wbCategoryTag` (`[[Category:Foo]]`,
	 * no leading colon) for the "Copy category tag" button that adds a page
	 * to the category.
	 */
	private static function wireMentionToolbar(
		OutputPage $out,
		\MediaWiki\Title\Title $title
	): void {
		$prefixed = $title->getPrefixedText();
		if ( $title->getNamespace() === NS_CATEGORY ) {
			$snippet = '[[:' . $prefixed . ']]';
			$capitalized = $snippet;
			$out->addJsConfigVars( 'wbCategoryTag', '[[' . $prefixed . ']]' );
		} else {
			$snippet = \LibreScienceTools\Spec\MentionSnippet::fromPrefixedTitle(
				$prefixed,
				false,
				false
			);
			$capitalized = \LibreScienceTools\Spec\MentionSnippet::capitalizedFromPrefixedTitle(
				$prefixed,
				false
			);
		}
		$out->addJsConfigVars( 'wbReferenceSnippet', $snippet );
		$out->addJsConfigVars( 'wbReferenceSnippetCapitalized', $capitalized );
		$out->addModules( 'ext.libreScienceTools.contentpagetoolbar' );
	}

	/**
	 * Whether a Main-namespace title is a proper name: it is in
	 * Category:Proper name itself, or any of its `/`-ancestors is. The
	 * category is read from the page's category links (hidden categories
	 * included), so the parent page is the single place to declare the whole
	 * tree. Request-local cache: one page view resolves a title once.
	 */
	private static function isProperNameTitle( \MediaWiki\Title\Title $title ): bool {
		if ( $title->getNamespace() !== NS_MAIN ) {
			return false;
		}
		$key = $title->getPrefixedText();
		if ( array_key_exists( $key, self::$properNameCache ) ) {
			return self::$properNameCache[$key];
		}
		// Guard against re-entrancy before the queries run.
		self::$properNameCache[$key] = false;

		$candidates = [ $key ];
		foreach ( \LibreScienceTools\Spec\MentionSnippet::ancestorPrefixedTitles( $key ) as $ancestorText ) {
			$candidates[] = $ancestorText;
		}
		$wikiPageFactory = MediaWikiServices::getInstance()->getWikiPageFactory();
		foreach ( $candidates as $prefixedText ) {
			$candidate = Title::newFromText( $prefixedText );
			if ( $candidate === null || $candidate->getNamespace() !== NS_MAIN ) {
				continue;
			}
			$wikiPage = $wikiPageFactory->newFromTitle( $candidate );
			foreach ( $wikiPage->getCategories() as $category ) {
				if ( $category->getText() === \LibreScienceTools\Spec\MentionSnippet::PROPER_NAME_CATEGORY ) {
					self::$properNameCache[$key] = true;
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * The classic-page namespaces that carry an item's action toolbar —
	 * the Add* flows' per-kind pages: FOSS / Person / Source / Collective /
	 * Software. The constants are defined by the instance LocalSettings
	 * (dev config + production); the defined() guards keep the hook safe on
	 * a wiki that loads the extension without them.
	 */
	private static function isClassicEntityNamespace( int $namespace ): bool {
		foreach ( [ 'NS_FOSS', 'NS_PERSON', 'NS_SOURCE', 'NS_COLLECTIVE', 'NS_SOFTWARE' ] as $constant ) {
			if ( defined( $constant ) && $namespace === constant( $constant ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The classic per-kind page sitelinked to an item, or null when the item
	 * has no `wikibase` sitelink, the sitelink points outside the classic
	 * per-kind namespaces (a Main-namespace page, …), or the page does not
	 * exist.
	 *
	 * Used by the Item: page's "Copy internal mention" button: the mention
	 * must copy a link to the human-readable classic page
	 * (`[[Person:Carl David Anderson|Carl David Anderson]]`), never to the
	 * data page (`[[Item:Q2512]]`).
	 */
	private static function classicPageTitleForItem( string $itemId ): ?\MediaWiki\Title\Title {
		$title = \LibreScienceTools\Spec\ItemPageTitle::forItem( $itemId );
		if ( $title === null || !self::isClassicEntityNamespace( $title->getNamespace() ) ) {
			return null;
		}
		return $title->exists() ? $title : null;
	}

	/**
	 * Whether the namespace is a Wikibase entity namespace (Item:/Property:).
	 * Entity pages have their own toolbar wiring (or none); they must not get
	 * the classic content-page toolbar.
	 */
	private static function isEntityNamespace( int $namespace ): bool {
		$lookup = WikibaseRepo::getEntityNamespaceLookup();
		foreach ( [ Item::ENTITY_TYPE, Property::ENTITY_TYPE ] as $entityType ) {
			$entityNamespace = $lookup->getEntityNamespace( $entityType );
			if ( $entityNamespace !== false && $namespace === $entityNamespace ) {
				return true;
			}
		}
		return false;
	}

	/** The media descriptor for a title, or null for a non-media page. */
	private static function mediaNamespaceFor( Title $title ): ?\LibreScienceTools\Media\MediaNamespace {
		try {
			$services = MediaWikiServices::getInstance();
			if ( !$services->hasService( 'LibreScienceTools.MediaNamespaceRegistry' ) ) {
				return null;
			}
			$registry = $services->get( 'LibreScienceTools.MediaNamespaceRegistry' );
		} catch ( \Throwable $e ) {
			return null;
		}
		return $registry instanceof \LibreScienceTools\Media\MediaNamespaceRegistry
			? $registry->forTitle( $title )
			: null;
	}

	/**
	 * Content lint on the read view: editors (users who may edit the page)
	 * see a collapsible warning box listing the page's lint problems and a
	 * toolbar badge ("Lint (N)") opening the same list. Readers and
	 * anonymous users see nothing; an [[Category:noLint]] page is suppressed
	 * entirely. A single "Repair" button opens the core section edit holding
	 * the offending lines (full-page edit when they span several sections)
	 * with the contiguous offending line span selected.
	 */
	private static function wireContentLint( OutputPage $out, Title $title ): void {
		if ( !$out->isArticle() || $out->getRequest()->getInt( 'diff' ) !== 0 ) {
			return;
		}
		if ( !$title->isKnown() || !ContentLintService::isEligibleTitle( $title ) ) {
			return;
		}
		$permissionManager = MediaWikiServices::getInstance()->getPermissionManager();
		if ( !$permissionManager->userCan( 'edit', $out->getUser(), $title ) ) {
			return;
		}
		$text = ContentLintService::pageWikitext( $title );
		if ( $text === null ) {
			return;
		}
		$report = ContentLintService::lintText( $text );
		if ( $report['optedOut'] || $report['problems'] === [] ) {
			return;
		}
		$language = $out->getLanguage();
		$specialUrl = SpecialPage::getTitleFor( 'ContentLint', $title->getPrefixedText() )
			->getLocalURL();
		$repair = LintRepair::build( $title, $text, $report );
		$repairUrl = $repair['url'] ?? '';
		$out->prependHTML(
			ContentLintService::bannerHtml( $report, $language, $specialUrl, false, $repairUrl )
		);
		$out->addJsConfigVars( 'wbContentLint', [
			'count' => count( $report['problems'] ),
			'problems' => ContentLintService::publicProblems( $report, $language ),
			'specialPage' => $specialUrl,
			'repairUrl' => $repairUrl,
		] );
		$out->addModuleStyles( [ 'mediawiki.codex.messagebox.styles' ] );
		$out->addModules( 'ext.libreScienceTools.contentlint' );
	}

	/**
	 * Content lint on the edit form: a warning box above the form, linted on
	 * the FULL page text — for a section edit the edited buffer is spliced into
	 * the base revision before linting (core Parser::replaceSection), so the
	 * report's problems, line numbers and marked columns match the read-view
	 * report (also after Preview). Warning only — saving is never blocked.
	 *
	 * Opened via "Repair" (`wblint=1` + `wblintline`/`wblintend`), the
	 * `wbContentLintEdit` config tells `contentlintedit.js` which textbox
	 * lines to select.
	 */
	private static function wireEditFormContentLint(
		\MediaWiki\EditPage\EditPage $editor,
		OutputPage $out,
		Title $title
	): void {
		if ( !ContentLintService::isEligibleTitle( $title ) ) {
			return;
		}
		$text = (string)$editor->textbox1;
		if ( trim( $text ) === '' ) {
			return;
		}
		$section = is_string( $editor->section ) ? $editor->section : '';
		$baseText = null;
		$content = $editor->getArticle()->getPage()->getContent();
		if ( $content instanceof \MediaWiki\Content\TextContent ) {
			$baseText = $content->getText();
		}
		$fullText = self::fullPageTextForLint( $baseText, $section, $text );
		$report = ContentLintService::lintText( $fullText );
		if ( $report['optedOut'] || $report['problems'] === [] ) {
			return;
		}
		$out->addModuleStyles( [ 'mediawiki.codex.messagebox.styles' ] );
		$out->addHTML( ContentLintService::bannerHtml( $report, $out->getLanguage(), '', true ) );

		$request = $editor->getContext()->getRequest();
		if ( !$request->getBool( 'wblint' ) ) {
			return;
		}
		$firstLine = $request->getInt( 'wblintline', 0 );
		if ( $firstLine < 1 ) {
			return;
		}
		$lastLine = max( $firstLine, $request->getInt( 'wblintend', $firstLine ) );
		$sectionStartLine = ( $section !== '' && $section !== 'new' && $baseText !== null )
			? LintRepair::sectionStartLine( $baseText, $section )
			: 1;
		$textboxLines = substr_count( $text, "\n" ) + 1;
		$firstTextboxLine = max( 1, $firstLine - $sectionStartLine + 1 );
		$lastTextboxLine = min(
			$textboxLines,
			max( $firstTextboxLine, $lastLine - $sectionStartLine + 1 )
		);
		$rules = array_values( array_filter( array_map(
			'trim',
			explode( ',', $request->getText( 'wblintrules', '' ) )
		) ) );
		$out->addJsConfigVars( 'wbContentLintEdit', [
			'firstLine' => $firstTextboxLine,
			'lastLine' => $lastTextboxLine,
			'rules' => $rules,
		] );
		$out->addModules( 'ext.libreScienceTools.contentlintedit' );
	}

	/**
	 * The wikitext to lint for an edit form: the full page text with the
	 * edited section replaced by the textbox buffer. Falls back to the raw
	 * buffer when the section cannot be resolved.
	 */
	private static function fullPageTextForLint(
		?string $baseText,
		string $section,
		string $textbox
	): string {
		if ( $baseText === null || $section === '' || $section === 'new' ) {
			return $textbox;
		}
		$exists = false;
		foreach ( LintRepair::sections( $baseText ) as $info ) {
			if ( (string)$info['index'] === $section ) {
				$exists = true;
				break;
			}
		}
		if ( !$exists ) {
			return $textbox;
		}
		try {
			$replaced = MediaWikiServices::getInstance()->getParserFactory()->getInstance()
				->replaceSection( $baseText, $section, $textbox );
		} catch ( \Throwable $e ) {
			return $textbox;
		}
		return is_string( $replaced ) && $replaced !== '' ? $replaced : $textbox;
	}

	/**
	 * Hidden tracking category on pages with lint problems (maintained by
	 * the parser so it rides the parser cache; skipped in preview and for
	 * parses that are not of a saved revision). The category page carries
	 * __HIDDENCAT__ and lists the worklist.
	 */
	private static function wireContentLintCategory( Parser $parser ): void {
		$options = $parser->getOptions();
		if ( $options->getIsPreview() || $options->getIsSectionPreview() || $options->isMessage() ) {
			return;
		}
		$title = $parser->getTitle();
		if ( $title === null || !ContentLintService::isEligibleTitle( $title ) ) {
			return;
		}
		$revision = $parser->getRevisionRecordObject();
		if ( $revision === null ) {
			return;
		}
		// RevisionRecord::getContent() takes the SLOT ROLE first (SlotRecord::MAIN),
		// then the audience — passing FOR_PUBLIC as the role throws "No such slot: 1".
		$content = $revision->getContent( \MediaWiki\Revision\SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC );
		if ( !$content instanceof \MediaWiki\Content\TextContent ) {
			return;
		}
		$report = ContentLintService::lintText( $content->getText() );
		if ( $report['optedOut'] || $report['problems'] === [] ) {
			return;
		}
		$parser->getOutput()->addCategory( ContentLint::TRACKING_CATEGORY );
	}

	/**
	 * The missing-authorship banner on a media page: no item, or an item
	 * without an author or a licence. The Fix button opens
	 * Special:UpdateMediaInfo for the page.
	 */
	private static function wireMediaFacts( OutputPage $out, Title $title ): void {
		$namespace = self::mediaNamespaceFor( $title );
		if ( $namespace === null ) {
			return;
		}
		// Animation keeps its historical selectors/links; the generic names
		// are the defaults for every new media namespace.
		$isAnimation = $namespace->type() === 'animation';
		$fixUrl = SpecialPage::getTitleFor(
			$isAnimation ? 'UpdateAnimationInfo' : 'UpdateMediaInfo',
			$title->getPrefixedText()
		)->getFullURL();
		$item = \LibreScienceTools\Media\MediaCredit::itemForTitle( $title );
		if ( $item === null ) {
			$message = wfMessage(
				$isAnimation ? 'libresciencetools-animation-no-item' : 'libresciencetools-media-no-item'
			);
		} elseif ( \LibreScienceTools\Media\MediaCredit::missingAuthorship( $title ) ) {
			$message = wfMessage(
				$isAnimation ? 'libresciencetools-animation-banner' : 'libresciencetools-media-banner'
			);
		} else {
			return;
		}
		$bannerClass = $isAnimation ? 'wb-animation-facts-banner' : 'wb-media-facts-banner';
		$html = '<div id="' . $bannerClass . '" class="' . $bannerClass . '">'
			. Html::warningBox(
				'<p>' . $message->escaped() . '</p>'
				. '<p><a class="mw-ui-button mw-ui-progressive" href="'
				. htmlspecialchars( $fixUrl, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) . '">'
				. wfMessage(
					$isAnimation ? 'libresciencetools-animation-banner-fix' : 'libresciencetools-media-banner-fix'
				)->escaped()
				. '</a></p>'
			)
			. '</div>';
		$out->prependHTML( $html );
	}

	/**
	 * The "Edit metadata" view action next to Edit on every page carrying
	 * metadata:
	 *  - media-namespace pages (Animation:/GeoGebra:) → Special:UpdateMediaInfo
	 *    / Special:UpdateAnimationInfo;
	 *  - File: pages → Special:UpdateFile (always, even for a legacy file
	 *    with no sitelinked item — the form can create the item);
	 *  - any other existing non-talk, non-entity page sitelinked to an item
	 *    → the item class's Special:Update* page (`updateTargetForItem`,
	 *    with the frompage marker so the update returns here), or the
	 *    Item:Q… entity page when the class has no Special:Update*
	 *    mechanism.
	 * Excluded: the Wikibase entity namespaces (Item:/Property: — the page IS
	 * the entity).
	 *
	 * @param array<string,array<string,mixed>> &$links
	 */
	private static function addEditMetadataAction(
		SkinTemplate $skin,
		Title $title,
		array &$links
	): void {
		if ( !isset( $links['views'] ) || $title->isSpecialPage()
			|| $title->isTalkPage() || self::isEntityNamespace( $title->getNamespace() )
		) {
			return;
		}
		$target = self::editMetadataTarget( $title );
		if ( $target === null ) {
			return;
		}
		$action = [
			'class' => 'ca-wb-editmetadata',
			'text' => $skin->msg( 'libresciencetools-editmetadata' )->text(),
			'href' => $target,
		];
		// Anchor next to Edit (fall back to VisualEditor / view-source when
		// the user cannot edit, e.g. protected media pages), else append.
		$anchor = isset( $links['views']['edit'] ) ? 'edit'
			: ( isset( $links['views']['ve-edit'] ) ? 've-edit'
				: ( isset( $links['views']['viewsource'] ) ? 'viewsource' : null ) );
		$views = [];
		$placed = false;
		foreach ( $links['views'] as $existingKey => $value ) {
			$views[$existingKey] = $value;
			if ( $anchor !== null && $existingKey === $anchor ) {
				$views['editmetadata'] = $action;
				$placed = true;
			}
		}
		if ( !$placed ) {
			$views['editmetadata'] = $action;
		}
		$links['views'] = $views;
	}

	/**
	 * The "Edit metadata" target URL for a title, or null when the page has
	 * no sitelinked entity (and is not a media/File page).
	 */
	private static function editMetadataTarget( Title $title ): ?string {
		$media = self::mediaNamespaceFor( $title );
		if ( $media !== null ) {
			$isAnimation = $media->type() === 'animation';
			return SpecialPage::getTitleFor(
				$isAnimation ? 'UpdateAnimationInfo' : 'UpdateMediaInfo',
				$title->getPrefixedText()
			)->getFullURL();
		}
		if ( $title->getNamespace() === NS_FILE ) {
			return SpecialPage::getTitleFor(
				'UpdateFile',
				$title->getPrefixedText()
			)->getFullURL();
		}
		$itemId = self::sitelinkedItemIdForTitle( $title );
		if ( $itemId === null ) {
			return null;
		}
		// A content page's Edit metadata returns to the page after saving.
		$update = self::updateTargetForItem( $itemId, true );
		if ( $update !== null ) {
			return $update['url'];
		}
		return self::itemPageUrl( $itemId );
	}

	/** The Item:Q… page URL for an item (the unmanaged entity fallback). */
	private static function itemPageUrl( string $itemId ): string {
		$itemNamespace = WikibaseRepo::getEntityNamespaceLookup()
			->getEntityNamespace( Item::ENTITY_TYPE );
		if ( $itemNamespace !== false ) {
			$title = Title::makeTitle( $itemNamespace, $itemId );
			if ( $title !== null ) {
				return $title->getFullURL();
			}
		}
		return SpecialPage::getTitleFor( 'EntityPage', $itemId )->getFullURL();
	}

	/** The item id sitelinked to a page (`wikibase` sitelink), or null. */
	private static function sitelinkedItemIdForTitle( Title $title ): ?string {
		try {
			$itemId = WikibaseRepo::getStore()->newSiteLinkStore()
				->getItemIdForLink( 'wikibase', $title->getPrefixedText() );
		} catch ( \Throwable $e ) {
			return null;
		}
		return $itemId?->getSerialization();
	}

	/**
	 * `action=raw` on an Animation: page carries the generated provenance
	 * comment at the top (after the doctype — a comment BEFORE the doctype
	 * triggers quirks mode). This is the "Download source" content; the
	 * Edit form reads the database text and never sees the comment.
	 */
	public static function onRawPageViewBeforeOutput( $rawPage, string &$text ): void {
		if ( !is_object( $rawPage ) || !method_exists( $rawPage, 'getTitle' ) ) {
			return;
		}
		$title = $rawPage->getTitle();
		$request = \MediaWiki\Context\RequestContext::getMain()->getRequest();
		// LLM context URL: action=raw&templates=expand already runs
		// Parser::preprocess() for templates/parser functions, but leaves
		// extension-tag bodies raw. Recursively preprocess <ref> bodies so
		// citations ({{#cite:Q…}}) inside references expand too.
		if ( $title !== null && $request->getRawVal( 'templates' ) === 'expand' ) {
			// Nested <ref> expansion and the Source citation prefix live in
			// the LlmContext module, shared with action=llmcontext.
			$service = MediaWikiServices::getInstance()->get( 'LibreScienceTools.LlmContextService' );
			$options = \MediaWiki\Parser\ParserOptions::newFromContext(
				\MediaWiki\Context\RequestContext::getMain()
			);
			$text = $service->completeRawPage( $text, $title, $options );
			// LLM context header: the token + usage instructions on a
			// token-authenticated request, and the raw media link on File:
			// pages (access-gated for internal-use files).
			$header = self::llmContextRawHeader( $title );
			if ( $header !== '' ) {
				$text = $header . $text;
			}
		}
		$namespace = $title !== null ? self::mediaNamespaceFor( $title ) : null;
		if ( $namespace === null || !$namespace->prependsRawComment() ) {
			return;
		}
		if ( !stripos( substr( $text, 0, 16384 ), '<html' ) !== false ) {
			return;
		}
		$text = \LibreScienceTools\Media\MediaCredit::prependComment(
			$text,
			\LibreScienceTools\Media\MediaCredit::commentForTitle( $title, $namespace )
		);
		// "Download source" (download=1) centres the document on screen; the
		// plain action=raw source (agents, diffs) stays uncentred.
		if ( $request->getBool( 'download' )
			&& class_exists( \MediaWiki\Extension\RawHtmlSandboxRenderer\DocumentMetadata::class )
		) {
			$text = \MediaWiki\Extension\RawHtmlSandboxRenderer\DocumentMetadata::withCenteringStyle( $text );
		}
	}

	/**
	 * Whether the title is a "classic wiki page" — the scope of the per-section
	 * controls and the "Add section" action: any existing article page, EXCEPT
	 * the Special: namespace, the Wikibase entity namespaces (Item:/Property:),
	 * File: pages (they carry their own copy toolbar), the technical namespaces
	 * (Category:/Template:/MediaWiki:/Module:) and every talk page.
	 */
	private static function isClassicArticleTitle( \MediaWiki\Title\Title $title ): bool {
		if ( !$title->exists() || $title->isSpecialPage() || $title->isTalkPage() ) {
			return false;
		}
		$namespace = $title->getNamespace();
		// A media namespace (Animation:, GeoGebra:, …) is a code namespace
		// (content model `text`), not a classic article: its extension owns
		// the page view and toolbar. Do not add "Add section", section
		// controls or the generic article layout there.
		if ( self::mediaNamespaceFor( $title ) !== null ) {
			return false;
		}
		if ( $namespace === NS_FILE || $namespace === NS_CATEGORY
			|| $namespace === NS_TEMPLATE || $namespace === NS_MEDIAWIKI
			|| ( defined( 'NS_MODULE' ) && $namespace === NS_MODULE )
		) {
			return false;
		}
		return !self::isEntityNamespace( $namespace );
	}

	/**
	 * The item action toolbar shared by the Item: pages and the classic
	 * per-kind pages (feature parity):
	 *  - the embed/citation gadget (the item id rides wbEmbedItem, because
	 *    on a classic page wgTitle is the page title, not the Q-id);
	 *  - the "Update basic information" / "Edit content" button when the
	 *    item's class has a Special:Update* counterpart (server-side class
	 *    detection, no client API roundtrip);
	 *  - the "Copy internal citation" button for source-class items.
	 */
	private static function wireItemToolbar( OutputPage $out, string $itemId, bool $fromClassicPage = false ): void {
		$out->addJsConfigVars( 'wbEmbedItem', $itemId );
		$out->addModules( 'ext.libreScienceTools.gadget' );

		$updateTarget = self::updateTargetForItem( $itemId, $fromClassicPage );
		if ( $updateTarget !== null ) {
			$out->addJsConfigVars( 'wbUpdateBasicInfoUrl', $updateTarget['url'] );
			$out->addJsConfigVars( 'wbUpdateBasicInfoLabel', $updateTarget['messageKey'] );
			$out->addModules( 'ext.libreScienceTools.updatebutton' );
		}

		if ( self::isSourceClassItem( $itemId ) ) {
			$out->addJsConfigVars( 'wbInternalCiteItem', $itemId );
			$out->addModules( 'ext.libreScienceTools.sourcecite' );
		}
	}

	/**
	 * The "Copy internal mention" button on the classic per-kind pages AND
	 * on the Item: page of an item sitelinked to one (toolbar parity — the
	 * Item page passes the CLASSIC title, so the mention links to the
	 * readable page, not to Item:Q…). It copies a plain internal link,
	 * `[[<page>]]`; the rendered caption is the smart mention (namespace
	 * stripped, Source italicised) via onHtmlPageLinkRendererBegin.
	 * Rendered in the shared toolbar; resources/mention.js places it to the
	 * right of the "Copy internal citation" button on source pages.
	 */
	private static function wireMentionButton(
		OutputPage $out,
		\MediaWiki\Title\Title $title,
		string $itemId
	): void {
		$prefixed = $title->getPrefixedText();
		$out->addJsConfigVars( 'wbMentionLink', $prefixed );
		// The right-click "Capitalise first letter" variant (page name after
		// the namespace prefix, never the prefix itself).
		$out->addJsConfigVars(
			'wbMentionLinkCapitalized',
			\LibreScienceTools\Spec\MentionSnippet::capitalizePrefixedTitle(
				$prefixed,
				$title->getNamespace() === NS_MAIN
			)
		);
		// Author-year variant: `[[Source:X|name-author]]` renders the CURRENT
		// authors + year at parse time. Only offer it when the item actually
		// has both.
		$config = MediaWikiServices::getInstance()->get( 'LibreScienceTools.Config' );
		$out->addJsConfigVars(
			'wbMentionAuthorYearAvailable',
			$config instanceof \LibreScienceTools\LibreScienceToolsConfig
				&& \LibreScienceTools\Spec\AuthorYearMention::caption( $config, $itemId ) !== null
		);
		$out->addModules( 'ext.libreScienceTools.mention' );
	}

	/** The item id sitelinked to a Source: page, or null. */
	private static function sourceItemIdForTitle( $target ): ?string {
		try {
			$id = WikibaseRepo::getStore()->newSiteLinkStore()
				->getItemIdForLink( 'wikibase', $target->getPrefixedText() );
		} catch ( \Throwable $e ) {
			return null;
		}
		return $id?->getSerialization();
	}

	/**
	 * Whether the item is classified under one of the configured source
	 * classes (book, scholarly article, website, …). Server-side class
	 * detection over the instance-of statements — the same scan
	 * updateTargetForItem performs, extracted so the sourcecite wiring can
	 * reuse it on Item pages.
	 */
	private static function isSourceClassItem( string $itemId ): bool {
		try {
			$config = MediaWikiServices::getInstance()->get( 'LibreScienceTools.Config' );
			$item = WikibaseRepo::getEntityLookup()->getEntity( new ItemId( $itemId ) );
		} catch ( \Throwable $e ) {
			return false;
		}
		if ( !$item instanceof Item ) {
			return false;
		}
		$classIds = [];
		$propertyId = new \Wikibase\DataModel\Entity\NumericPropertyId( $config->instanceOfPropertyId() );
		foreach ( $item->getStatements()->getByPropertyId( $propertyId ) as $statement ) {
			$value = $statement->getMainSnak()->getDataValue();
			if ( $value instanceof \Wikibase\DataModel\Entity\EntityIdValue ) {
				$classIds[] = $value->getEntityId()->getSerialization();
			}
		}
		if ( $classIds === [] ) {
			return false;
		}
		foreach ( $config->sourceClasses() as $id ) {
			if ( in_array( $id, $classIds, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The Special:Update* target for an item, or null when the item's class
	 * has no Update page (not part of the Add* vocabulary). Class → Update
	 * page mapping (all config-derived, instance-agnostic):
	 *  - any source class      → Special:UpdateSource (per-class detection)
	 *  - the person class      → Special:UpdatePerson
	 *  - the other agent classes → Special:UpdateCollective
	 *  - the FOSS class        → Special:UpdateSoftware
	 *  - the fictional class   → Special:UpdateFictionalCharacter
	 *  - the content classes (quotation/math/code-snippet) → the
	 *    Special:UpdateQuotation/Math/CodeSnippet pages ("Edit content").
	 *
	 * @return array{url:string,messageKey:string}|null
	 */
	private static function updateTargetForItem( string $itemId, bool $fromClassicPage = false ): ?array {
		try {
			$config = MediaWikiServices::getInstance()->get( 'LibreScienceTools.Config' );
			$item = WikibaseRepo::getEntityLookup()->getEntity( new ItemId( $itemId ) );
		} catch ( \Throwable $e ) {
			return null;
		}
		if ( !$item instanceof Item ) {
			return null;
		}
		$classIds = [];
		$propertyId = new \Wikibase\DataModel\Entity\NumericPropertyId( $config->instanceOfPropertyId() );
		foreach ( $item->getStatements()->getByPropertyId( $propertyId ) as $statement ) {
			$value = $statement->getMainSnak()->getDataValue();
			if ( $value instanceof \Wikibase\DataModel\Entity\EntityIdValue ) {
				$classIds[] = $value->getEntityId()->getSerialization();
			}
		}
		if ( $classIds === [] ) {
			return null;
		}

		// When the button was clicked on a classic page (Person:/Source:/…)
		// the Update flow returns the user to that page: the frompage marker
		// rides the Update URL and the form.
		$query = $fromClassicPage ? [ 'frompage' => '1' ] : [];

		// Content classes (quotation / math / code-snippet) — "Edit
		// content" pages (issue #80). A config without the content
		// vocabulary ('classes' map) degrades to no content button — it
		// must never break the semantic-entity mappings below.
		$contentTarget = self::contentUpdateTarget( $itemId, $config, $classIds, $query );
		if ( $contentTarget !== null ) {
			return $contentTarget;
		}

		foreach ( $config->sourceClasses() as $id ) {
			if ( in_array( $id, $classIds, true ) ) {
				return [
					'url' => SpecialPage::getTitleFor( 'UpdateSource', $itemId )->getFullURL( $query ),
					'messageKey' => 'libresciencetools-update-button',
				];
			}
		}
		$agentClasses = $config->agentClasses();
		if ( isset( $agentClasses['person'] ) && in_array( $agentClasses['person'], $classIds, true ) ) {
			return [
				'url' => SpecialPage::getTitleFor( 'UpdatePerson', $itemId )->getFullURL( $query ),
				'messageKey' => 'libresciencetools-update-button',
			];
		}
		if ( isset( $agentClasses['agent'] ) && in_array( $agentClasses['agent'], $classIds, true ) ) {
			return [
				'url' => SpecialPage::getTitleFor( 'UpdateAgent', $itemId )->getFullURL( $query ),
				'messageKey' => 'libresciencetools-update-button',
			];
		}
		foreach ( $agentClasses as $key => $id ) {
			if ( !in_array( $key, [ 'person', 'agent' ], true ) && in_array( $id, $classIds, true ) ) {
				return [
					'url' => SpecialPage::getTitleFor( 'UpdateCollective', $itemId )->getFullURL( $query ),
					'messageKey' => 'libresciencetools-update-button',
				];
			}
		}
		foreach ( $config->fossClasses() as $id ) {
			if ( in_array( $id, $classIds, true ) ) {
				return [
					'url' => SpecialPage::getTitleFor( 'UpdateSoftware', $itemId )->getFullURL( $query ),
					'messageKey' => 'libresciencetools-update-button',
				];
			}
		}
		foreach ( $config->fictionalCharacterClasses() as $id ) {
			if ( in_array( $id, $classIds, true ) ) {
				return [
					'url' => SpecialPage::getTitleFor( 'UpdateFictionalCharacter', $itemId )->getFullURL( $query ),
					'messageKey' => 'libresciencetools-update-button',
				];
			}
		}
		return null;
	}

	/**
	 * The "Edit content" update target for an item whose instance-of
	 * classes include a content class (quotation / math / code-snippet).
	 *
	 * @return array{url:string,messageKey:string}|null
	 */
	/**
	 * The content kind (quotation | math | code | law) an item is
	 * classified under, or null when it is not an embeddable content item.
	 * Used to decide whether the Item page renders the preview.
	 */
	private static function contentKindForItem( string $itemId ): ?string {
		try {
			$config = MediaWikiServices::getInstance()->get( 'LibreScienceTools.Config' );
			$item = WikibaseRepo::getEntityLookup()->getEntity( new ItemId( $itemId ) );
		} catch ( \Throwable $e ) {
			return null;
		}
		if ( !$item instanceof Item ) {
			return null;
		}
		$classIds = [];
		$propertyId = new \Wikibase\DataModel\Entity\NumericPropertyId( $config->instanceOfPropertyId() );
		foreach ( $item->getStatements()->getByPropertyId( $propertyId ) as $statement ) {
			$value = $statement->getMainSnak()->getDataValue();
			if ( $value instanceof \Wikibase\DataModel\Entity\EntityIdValue ) {
				$classIds[] = $value->getEntityId()->getSerialization();
			}
		}
		$lawClass = $config->lawClass();
		if ( $lawClass !== null && in_array( $lawClass, $classIds, true ) ) {
			return 'law';
		}
		foreach ( $config->classIds() as $kind => $classId ) {
			if ( in_array( $classId, $classIds, true ) ) {
				return $kind;
			}
		}
		return null;
	}

	/**
	 * The "Edit content" update target for an item whose instance-of
	 * classes include a content class (quotation / math / code-snippet).
	 *
	 * @return array{url:string,messageKey:string}|null
	 */
	private static function contentUpdateTarget( string $itemId, $config, array $classIds, array $query = [] ): ?array {
		try {
			$updatePages = [
				'quotation' => 'UpdateQuotation',
				'math' => 'UpdateMath',
				'code' => 'UpdateCodeSnippet',
			];
			foreach ( $config->classIds() as $kind => $classId ) {
				if ( in_array( $classId, $classIds, true ) && isset( $updatePages[$kind] ) ) {
					return [
						'url' => SpecialPage::getTitleFor( $updatePages[$kind], $itemId )->getFullURL( $query ),
						'messageKey' => 'libresciencetools-update-content-button',
					];
				}
			}
		} catch ( \Throwable $e ) {
			// A malformed/absent content vocabulary never breaks the
			// semantic-entity update buttons.
			return null;
		}
		return null;
	}

	private static function parseItemId( string $text ): ?\Wikibase\DataModel\Entity\ItemId {
		try {
			$id = WikibaseRepo::getEntityIdParser()->parse( $text );
			return $id instanceof \Wikibase\DataModel\Entity\ItemId ? $id : null;
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * Register the `{{#source-access:}}` parser function (the Source: page
	 * "Access" infobox cell, ADR docs/decisions/source-access-rendering.md)
	 * and `{{#item-image:}}` (the classic-page image/logo/portrait infobox
	 * cell, ADR docs/decisions/infobox-image-from-statement.md). The config
	 * service is fetched LAZILY inside the closures — constructing it at
	 * hook time would throw on every parse before the seed has emitted the
	 * config map (LibreScienceToolsConfig::assertShape requires
	 * `instanceOf`), breaking the WBS bootstrap's main-page insert.
	 */
	public static function onParserFirstCallInit( Parser $parser ): void {
		$services = MediaWikiServices::getInstance();
		$parser->setFunctionHook( 'sourceaccess', static function ( Parser $parser, ...$args ) use ( $services ): array {
			return SourceAccess::onSourceAccess(
				$services->get( 'LibreScienceTools.Config' ),
				$parser,
				$args
			);
		} );
		// The "Archived text" row on a Source: page: emitted only when the
		// Source:<label>/archivedText subpage exists.
		$parser->setFunctionHook( 'sourcearchive', static function ( Parser $parser ): array {
			return \LibreScienceTools\ParserFunctions\SourceArchiveRow::onSourceArchive( $parser );
		} );
		// The collapsible "Table of contents" section on a Source: page.
		$parser->setFunctionHook( 'sourcetoc', static function ( Parser $parser ) use ( $services ): array {
			return \LibreScienceTools\ParserFunctions\SourceTableOfContents::onSourceTableOfContents(
				$services->get( 'LibreScienceTools.Config' ),
				$parser
			);
		} );
		// The "Abstract" section on a Source: page, rendered from the item's
		// monolingual-text abstract statements.
		$parser->setFunctionHook( 'sourceabstract', static function ( Parser $parser, ...$args ) use ( $services ): array {
			return \LibreScienceTools\ParserFunctions\SourceAbstract::onSourceAbstract(
				$services->get( 'LibreScienceTools.Config' ),
				$parser,
				$args
			);
		} );
		$parser->setFunctionHook( 'itemimage', static function ( Parser $parser, ...$args ) use ( $services ): array {
			return ItemImage::onItemImage(
				$services->get( 'LibreScienceTools.Config' ),
				$parser,
				$args
			);
		} );
		$parser->setFunctionHook( 'imagefacts', static function ( Parser $parser, ...$args ) use ( $services ): array {
			return \LibreScienceTools\ParserFunctions\ImageFacts::onImageFacts(
				$services->get( 'LibreScienceTools.Config' ),
				$parser,
				$args
			);
		} );
		$parser->setFunctionHook( 'content', static function ( Parser $parser, ...$args ) use ( $services ): array {
			return ContentPayload::onContent(
				$services->get( 'LibreScienceTools.Config' ),
				$parser,
				$args
			);
		} );
		$parser->setFunctionHook( 'quotationsof', static function ( Parser $parser, ...$args ) use ( $services ): array {
			return QuotationsOf::onQuotationsOf(
				$services->get( 'LibreScienceTools.Config' ),
				$parser,
				$args
			);
		} );
		$parser->setFunctionHook( 'childitemsof', static function ( Parser $parser, ...$args ) use ( $services ): array {
			return \LibreScienceTools\ParserFunctions\ChildItemsOf::onChildItemsOf(
				$services->get( 'LibreScienceTools.Config' ),
				$parser,
				$args
			);
		} );
		$parser->setFunctionHook( 'osmplace', static function ( Parser $parser, ...$args ) use ( $services ): array {
			return \LibreScienceTools\ParserFunctions\OsmPlaceRow::onOsmPlaceRow(
				$services->get( 'LibreScienceTools.Config' ),
				$parser,
				$args
			);
		} );
		$parser->setFunctionHook( 'statementrow', static function ( Parser $parser, ...$args ) use ( $services ): array {
			return \LibreScienceTools\ParserFunctions\StatementRow::onStatementRow(
				$services->get( 'LibreScienceTools.Config' ),
				$parser,
				$args
			);
		} );
		$parser->setFunctionHook( 'quotationsby', static function ( Parser $parser, ...$args ) use ( $services ): array {
			return \LibreScienceTools\ParserFunctions\QuotationsBy::onQuotationsBy(
				$services->get( 'LibreScienceTools.Config' ),
				$parser,
				$args
			);
		} );
		$parser->setFunctionHook( 'datasettable', static function ( Parser $parser, ...$args ) use ( $services ): array {
			return \LibreScienceTools\ParserFunctions\DatasetTable::onDatasetTable(
				$services->get( 'LibreScienceTools.DatasetStore' ),
				$parser,
				$args
			);
		} );
		$parser->setFunctionHook( 'datasetfootnotes', static function ( Parser $parser, ...$args ) use ( $services ): array {
			return \LibreScienceTools\ParserFunctions\DatasetFootnotes::onDatasetFootnotes(
				$services->get( 'LibreScienceTools.DatasetStore' ),
				$parser,
				$args
			);
		} );
		$parser->setFunctionHook( 'datasetprovenance', static function ( Parser $parser, ...$args ) use ( $services ): array {
			return \LibreScienceTools\ParserFunctions\DatasetProvenance::onDatasetProvenance(
				$services->get( 'LibreScienceTools.DatasetStore' ),
				$parser,
				$args
			);
		} );
		$parser->setFunctionHook( 'datasetcite', static function ( Parser $parser, ...$args ) use ( $services ): array {
			return \LibreScienceTools\ParserFunctions\DatasetCite::onDatasetCite(
				$services->get( 'LibreScienceTools.DatasetStore' ),
				$parser,
				$args
			);
		} );
	}

	/** RawHtmlSandboxRendererDocumentInfo hook: generic credit/metadata from the entity descriptor. */
	public static function onRawHtmlSandboxRendererDocumentInfo( $documentTitle, $infoTitle, &$result ): void {
		if ( $documentTitle instanceof \MediaWiki\Title\Title
			&& $infoTitle instanceof \MediaWiki\Title\Title
			&& is_array( $result )
		) {
			\LibreScienceTools\PageEntity\EntityCredit::fillDocumentInfo( $documentTitle, $infoTitle, $result );
		}
	}

	/**
	 * File: page notice for an internal-use file viewed anonymously. The
	 * core file block itself is hidden by the internalfile style module; this
	 * notice states why and offers the login link. Logged-in readers need no
	 * notice — the page renders normally.
	 *
	 * @param \MediaWiki\Page\ImagePage $imagePage
	 * @param OutputPage $out
	 */
	public static function onImageOpenShowImageInlineBefore( $imagePage, OutputPage $out ): void {
		$title = $imagePage->getTitle();
		if ( $title === null || !InternalFile::isInternal( $title ) || !$out->getUser()->isAnon() ) {
			return;
		}
		$out->addModuleStyles( [
			'mediawiki.codex.messagebox.styles',
			'ext.libreScienceTools.internalfile',
		] );
		$message = $out->msg( 'libresciencetools-internal-file-loginrequired' )->text();
		$login = Html::element(
			'a',
			[ 'href' => InternalFile::loginUrl( $title ) ],
			$out->msg( 'login' )->text()
		);
		$out->addHTML( Html::warningBox( htmlspecialchars( $message ) . ' ' . $login ) );
	}

	/**
	 * UserLogoutComplete: drop the signed media cookie. Without this a stale
	 * cookie would keep granting internal-media access after logout until
	 * its one-hour expiry.
	 *
	 * @param \MediaWiki\User\User $user
	 * @param string &$injectHtml
	 * @param string $oldName
	 */
	public static function onUserLogoutComplete( $user, &$injectHtml, $oldName ): void {
		InternalFile::clearMediaCookie( \MediaWiki\Context\RequestContext::getMain()->getRequest()->response() );
	}

	/**
	 * FileDeleteComplete: drop the media marker with the file (the File:
	 * page and its category are gone). Old-version deletions keep it.
	 *
	 * @param mixed $file
	 * @param mixed $oldimage
	 * @param mixed $article
	 * @param mixed $user
	 * @param string $reason
	 */
	public static function onFileDeleteComplete( $file, $oldimage, $article, $user, $reason ): void {
		if ( $oldimage !== null ) {
			return;
		}
		try {
			InternalFile::removeMarkerForFile( $file );
		} catch ( \Throwable $e ) {
			wfLogWarning( 'LibreScienceTools: could not remove the internal-file marker: ' . $e->getMessage() );
		}
	}

	/**
	 * FileUndeleteComplete: restore the media marker from the restored
	 * File: page's category.
	 *
	 * @param \MediaWiki\Title\Title $title
	 * @param array $fileVersions
	 * @param mixed $user
	 * @param string $reason
	 */
	public static function onFileUndeleteComplete( $title, $fileVersions, $user, $reason ): void {
		try {
			InternalFile::syncOne( $title );
		} catch ( \Throwable $e ) {
			wfLogWarning( 'LibreScienceTools: could not restore the internal-file marker: ' . $e->getMessage() );
		}
	}
}
