<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Spec;

use DataValues\MonolingualTextValue;
use LibreScienceTools\Content\PayloadCodec;
use LibreScienceTools\Flow\SemanticEntityFlowService;
use MediaWiki\Html\Html;
use MediaWiki\HTMLForm\HTMLForm;
use MediaWiki\Title\Title;
use Wikibase\DataModel\Entity\EntityIdValue;
use Wikibase\DataModel\Entity\Item;
use Wikibase\DataModel\Entity\ItemId;
use Wikibase\DataModel\Entity\NumericPropertyId;
use Wikibase\DataModel\Services\Statement\GuidGenerator;
use Wikibase\DataModel\Snak\PropertyValueSnak;
use Wikibase\DataModel\Snak\SnakList;
use Wikibase\DataModel\Statement\Statement;
use Wikibase\Repo\WikibaseRepo;

/**
 * The Special:Update* flow — re-edit an EXISTING item with the exact same
 * form fields as its Special:Add* counterpart, prefilled from the item's
 * current statements, UPDATE (not create) on submit.
 *
 * Each Update* page extends its Add* page (inheriting reviewFieldSpecs,
 * statementSpecs, beforeCreate, classOptions, …) and mixes in this trait,
 * which owns:
 *  - the item-id subpage parsing (Special:UpdatePerson/Q42) + the
 *    prefilled review form rendering;
 *  - the submit: re-runs the Add* validation (beforeCreate) then replaces
 *    the managed statements for which the form provides a NEW non-empty
 *    value (a blank managed field keeps the existing statement — no
 *    clobbering; removal is an explicit item-page edit) and updates the en
 *    label/description — everything else (sitelinks, non-managed
 *    statements) is untouched;
 *  - the classic-page rename when the label changed (best-effort move +
 *    sitelink update — a failure keeps the old page; the item is updated
 *    regardless).
 *
 * The reverse mapping (item statements → Add* record shape) is
 * recordFromItem(), implemented per kind; the statement-reader helpers
 * below are shared.
 *
 * @license GPL-2.0-or-later
 */
trait UpdateExternalEntityFlow {

	/** @var string|null the item id being edited (set by execute) */
	protected ?string $updateItemId = null;

	/** @var Item|null the item being edited (set by execute) */
	protected ?Item $updateItem = null;

	/**
	 * The page-open statement snapshot (Spec\StatementSnapshot rows) from
	 * the hidden form field. A blank field removes its statement only when
	 * the item's current statements still match this snapshot.
	 *
	 * @var list<array<string,mixed>>
	 */
	protected array $updateSnapshot = [];

	/**
	 * Whether the update was launched from the item's classic page (the
	 * frompage marker on the "Update basic information" button there) — the
	 * submit then returns to that page instead of Item:. Resolved from the
	 * CURRENT sitelink after the update, so a label-driven rename still
	 * lands on the right page.
	 */
	protected bool $updateReturnToClassic = false;

	/**
	 * Whether the update was launched from the Add* "Add more" success popup
	 * (the fromaddmore marker on the popup's Update button) — the submit and
	 * the cancel then return to the reopened Add* form (the parent carried)
	 * so the contributor keeps adding after correcting.
	 */
	protected bool $updateReturnToAddMore = false;

	/** Kind key for the update-page i18n titles (e.g. 'person'). */
	abstract protected function updateKindKey(): string;

	/** Every Update* page is the update flow (blank no-clobber semantics). */
	protected function isUpdateFlow(): bool {
		return true;
	}

	/**
	 * Reverse-maps an item's statements onto the Add* review-record shape
	 * (the record keys the reviewFieldSpecs/statementSpecs expect).
	 */
	abstract protected function recordFromItem( Item $item ): array;

	/**
	 * The item's class among the Add* vocabulary (the hidden class field
	 * value on update — re-classification is out of scope).
	 */
	abstract protected function updateClassItemId( Item $item ): ?string;

	/**
	 * The class field on the Update form. Default: a hidden field (the class
	 * is fixed). Special:UpdateCollective overrides this with an editable
	 * select so a collective can be reclassified.
	 *
	 * @return array<string,mixed> fieldname => descriptor
	 */
	protected function updateClassFieldSpec( string $classItemId ): array {
		return [ 'class' => [ 'type' => 'hidden', 'default' => $classItemId ] ];
	}

	// ------------------------------------------------------------- page flow

	public function execute( $subPage ) {
		$this->setHeaders();
		$this->getOutput()->enableOOUI();
		// Same modules as the Add* review/manual forms: entity combobox
		// autocomplete, the portrait/logo validate button, and the
		// entity-field confirmation banners.
		$this->getOutput()->addModules( 'ext.libreScienceTools.entitysuggest' );
		$this->getOutput()->addModules( 'ext.libreScienceTools.uploadmeta' );
		$this->getOutput()->addModules( 'ext.libreScienceTools.entityconfirm' );
		$this->getOutput()->addModules( 'ext.libreScienceTools.fileselect' );
		$this->getOutput()->addModules( 'ext.libreScienceTools.provenance' );

		// The missing-page heal (applyUpdate → healClassicPage) redirects
		// here to finalize the just-created page in a fresh request — the
		// Add* afterCreate pattern (see executeComplete).
		if ( is_string( $subPage ) && str_starts_with( $subPage, 'complete/' ) ) {
			$this->executeComplete( substr( $subPage, strlen( 'complete/' ) ) );
			return;
		}

		$itemId = $this->itemIdFromSubPage( $subPage );
		if ( $itemId === null ) {
			$this->getOutput()->addHTML(
				Html::errorBox( $this->msg( 'libresciencetools-update-badid' )->escaped() )
			);
			return;
		}
		$item = $this->loadItem( $itemId );
		if ( !$item instanceof Item ) {
			$this->getOutput()->addHTML(
				Html::errorBox( $this->msg( 'libresciencetools-update-notfound', $itemId )->escaped() )
			);
			return;
		}
		$this->updateItemId = $itemId;
		$this->updateItem = $item;
		// The marker arrives on the URL for the first GET, and as the hidden
		// wpfrompage field when a failed submit re-renders the form (the POST
		// URL carries no query string). Without the POST half the re-rendered
		// form drops the marker and the next successful submit redirects to
		// Item: instead of the classic page.
		$request = $this->getRequest();
		$this->updateReturnToClassic = $request->getVal( 'frompage' ) === '1'
			|| (string)$request->getVal( 'wpfrompage' ) === '1';

		$classItemId = $this->updateClassItemId( $item );
		if ( $classItemId === null ) {
			// The item is not (anymore) of a class this Update page manages.
			$this->getOutput()->addHTML(
				Html::errorBox( $this->msg( 'libresciencetools-update-noclass', $itemId )->escaped() )
			);
			return;
		}
		// The "Add more" return (the popup's Update button marks its URL
		// fromaddmore=1): only honoured when the class supports it (the
		// updateAddMoreReturnUrl hook), so a stray marker on another class
		// degrades to the normal return. The wpfromaddmore half keeps the
		// marker across a validation-error re-render (see frompage above).
		$this->updateReturnToAddMore = (
			$request->getVal( 'fromaddmore' ) === '1'
			|| (string)$request->getVal( 'wpfromaddmore' ) === '1'
		) && $this->updateAddMoreReturnUrl() !== null;

		$this->getOutput()->setPageTitle(
			$this->msg( 'libresciencetools-update-' . $this->updateKindKey() . '-title' )->text()
		);

		$record = $this->recordFromItem( $item );
		$this->updateSnapshot = StatementSnapshot::rowsFor(
			$item,
			$this->updateFieldPropertyMap( $item, $record )
		);
		// The class field is hidden by default (a class change is a
		// different edit for most kinds); Special:UpdateCollective
		// overrides updateClassFieldSpec() with an editable select.
		$managed = array_keys( $this->updateStatementSpecs( $record ) );
		// `instance of` is the form's CLASS field, never an additional
		// statement. Source statementSpecs omit it (buildItem adds it
		// separately), which used to leak an "instance of" cloner row and
		// made applyDiff() inspect P1 (the getDataTypeId-on-array fatal).
		$managed[] = $this->config->instanceOfPropertyId();
		$managed = array_values( array_unique( $managed ) );
		$fields = $this->reviewFieldSpecs( $record )
			+ $this->updateClassFieldSpec( $classItemId )
			+ $this->additionalStatementsFieldSpec( $item, $managed );
		if ( $this->updateReturnToClassic ) {
			// Carries the classic-page return marker across the POST (the
			// query string is lost by HTMLForm::setTitle's action URL).
			$fields['frompage'] = [ 'type' => 'hidden', 'default' => '1' ];
		}
		if ( $this->updateReturnToAddMore ) {
			$fields['fromaddmore'] = [ 'type' => 'hidden', 'default' => '1' ];
		}
		if ( $this->updateSnapshot !== [] ) {
			$fields[StatementSnapshot::FIELD] = [
				'type' => 'hidden',
				'default' => (string)json_encode( $this->updateSnapshot ),
			];
		}
		// URL query-param prefill (deep links): a field named in the query
		// takes that value as its default.
		$fields = $this->applyRequestPrefill( $fields );

		$itemUrl = WikibaseRepo::getEntityTitleStoreLookup()
			->getTitleForId( new ItemId( $itemId ) )->getFullURL();
		$cancelTarget = $itemUrl;
		if ( $this->updateReturnToClassic ) {
			$cancelTarget = $this->classicPageUrl( $item ) ?? $itemUrl;
		} elseif ( $this->updateReturnToAddMore ) {
			$cancelTarget = $this->updateAddMoreReturnUrl( [
				'parent' => (string)( $record['parent'] ?? '' ),
			] ) ?? $itemUrl;
		}
		$form = HTMLForm::factory( 'ooui', $fields, $this->getContext() );
		$form->setTitle( $this->getPageTitle( $itemId ) )
			->setSubmitTextMsg( 'libresciencetools-update-submit' )
			->setSubmitCallback( fn ( array $data ) => $this->onUpdateSubmit( $data, $itemId ) )
			->setSubmitID( 'wb-ext-update' )
			->setWrapperLegendMsg( 'libresciencetools-update-legend' )
			// Cancel returns to where the user came from: the reopened Add*
			// form when the update was launched from the "Add more" popup
			// (fromaddmore), the item's classic page when opened from there
			// (frompage), the item page otherwise.
			->showCancel( true )
			->setCancelTarget( $cancelTarget );
		$this->showForm( $form );
	}

	/**
	 * @param array<string,mixed> $data
	 * @return bool|string
	 */
	public function onUpdateSubmit( array $data, string $itemId ) {
		$loginError = $this->loginRequiredError();
		if ( $loginError !== null ) {
			return $loginError;
		}
		// The classic-page return marker rides the hidden field (the query
		// string is lost on POST).
		$this->updateReturnToClassic = ( (string)( $data['frompage'] ?? '' ) === '1' );
		$this->updateReturnToAddMore = ( (string)( $data['fromaddmore'] ?? '' ) === '1'
			&& $this->updateAddMoreReturnUrl() !== null );
		$classItemId = (string)( $data['class'] ?? '' );
		if ( $classItemId === '' ) {
			return $this->msg( 'libresciencetools-extselect-classrequired' )->text();
		}

		// The full form round-trips: every managed field is present in the
		// POST, INCLUDING cleared ones (a cleared field removes its
		// statement). File-upload fields arrive via multipart (record keys
		// are set by beforeCreate).
		$record = [];
		foreach ( $this->manualFieldSpecs() as $name => $_ ) {
			if ( !array_key_exists( $name, $data ) ) {
				continue;
			}
			// Cloner fields (the law translations) submit an ARRAY; keep it
			// as-is (the "present-empty clears" update contract).
			if ( is_array( $data[$name] ) ) {
				$record[$name] = $data[$name];
				continue;
			}
			$value = trim( (string)$data[$name] );
			$record[$name] = ( $name === 'issuedYear' && $value !== '' ) ? (int)$value : $value;
		}
		$record['additionalStatements'] = is_array( $data['additionalStatements'] ?? null )
			? $data['additionalStatements']
			: [];
		// The page-open snapshot (NOT a re-read of the current item: a
		// concurrent edit must keep its newer value).
		$this->updateSnapshot = StatementSnapshot::decode(
			(string)( $data[StatementSnapshot::FIELD] ?? '' )
		);

		// Inject the chosen class into the record so the flow service's
		// statement builder writes the new `instance of` value (the
		// collective reclassification; identity for the other kinds).
		$record = $this->withChosenClass( $record, $classItemId );
		$beforeError = $this->beforeCreate( $record );
		if ( $beforeError !== null ) {
			return $beforeError;
		}
		$commitError = $this->commitRecord( $record, $classItemId );
		if ( $commitError !== null ) {
			return $commitError;
		}
		return $this->updateItemAndRedirect( $itemId, $record, $classItemId );
	}

	// ------------------------------------------------------------- persistence

	/**
	 * @param array<string,mixed> $record
	 * @return bool|string
	 */
	private function updateItemAndRedirect( string $itemId, array $record, string $classItemId ) {
		$label = trim( $this->primaryLabel( $record ) );
		if ( $label === '' ) {
			return $this->msg( 'libresciencetools-add-error-required' )->text();
		}
		try {
			$redirect = $this->applyUpdate( $itemId, $record, $classItemId, $label );
		} catch ( \Throwable $e ) {
			return $this->msg( 'libresciencetools-update-error', get_class( $e ), $e->getMessage() )->text();
		}
		// The "Add more" return wins over the classic-page/item target: back
		// to the reopened Add* form with the parent carried, so the user keeps
		// adding after correcting.
		if ( $this->updateReturnToAddMore ) {
			$redirect = $this->updateAddMoreReturnUrl( [
				'parent' => (string)( $record['parent'] ?? '' ),
			] ) ?? $redirect;
		}
		$this->getOutput()->redirect(
			$redirect ?? WikibaseRepo::getEntityTitleStoreLookup()->getTitleForId( new ItemId( $itemId ) )->getFullURL()
		);
		return true;
	}

	/**
	 * Applies the update: en label/description terms, then the managed
	 * statement replacement (only properties with a NEW non-empty spec —
	 * see applyUpdate), then the classic-page rename on a label change and
	 * the missing-page heal. Returns an explicit redirect target (the
	 * complete/<id> finalize step when a classic page was just created), or
	 * null for the default item redirect.
	 *
	 * @param array<string,mixed> $record
	 */
	private function applyUpdate( string $itemId, array $record, string $classItemId, string $newLabel ): ?string {
		$item = $this->loadItem( $itemId );
		if ( !$item instanceof Item ) {
			throw new \RuntimeException( 'item not found at update time' );
		}
		$oldLabel = $this->itemLabel( $item );
		// The pre-update part-of parents (the child-items listing relation)
		// — captured before the statement replacement below, so an update
		// that RE-PARENTS a child can refresh BOTH the old and new parent's
		// child-items rows. Harmless for kinds without the property.
		$oldParents = $this->partOfParentIds( $item );
		// The pre-update OSM place ids (person place-label hygiene: a label
		// must never survive a changed/cleared place id). Harmless for kinds
		// without the person vocabulary.
		$oldOsmPlaces = $this->osmPlaceIds( $item );

		// Terms: the label + description, written in the record's term
		// language (the AddSource `language` field; `en` for every other
		// kind). No-clobber: a BLANK description keeps the existing one (only
		// a new valid value replaces it). A language change MOVES the managed
		// term — the old-language label/description is removed so the item is
		// labelled only in the selected language (the AddSource contract).
		$oldLanguage = $this->itemTermLanguage( $item );
		$newLanguage = $this->updateTermLanguage( $record, $item );
		$item->setLabel( $newLanguage, $newLabel );
		if ( $newLanguage !== $oldLanguage && $item->getLabels()->hasTermForLanguage( $oldLanguage ) ) {
			$item->getLabels()->removeByLanguage( $oldLanguage );
		}
		$description = trim( (string)( $record['description'] ?? '' ) );
		if ( $description !== '' ) {
			$item->setDescription( $newLanguage, $description );
			if ( $newLanguage !== $oldLanguage && $item->getDescriptions()->hasTermForLanguage( $oldLanguage ) ) {
				$item->getDescriptions()->removeByLanguage( $oldLanguage );
			}
		}
		// Aliases (fictional characters): no-clobber — only a NON-empty
		// field replaces the stored set. Stored under the chosen term
		// language; a language change drops the previous language's group.
		$aliases = SemanticEntityFlowService::splitAliases( (string)( $record['alias'] ?? '' ) );
		if ( $aliases !== [] ) {
			$item->setAliases( $newLanguage, $aliases );
			if ( $newLanguage !== $oldLanguage && $item->getAliasGroups()->hasGroupForLanguage( $oldLanguage ) ) {
				$item->getAliasGroups()->removeByLanguage( $oldLanguage );
			}
		}

		// Statement replacement — NO-CLOBBER contract: only properties with
		// a NEW non-empty spec (from statementSpecs) are replaced, plus the
		// explicit clears the page-open snapshot approved. A managed field
		// the user left blank removes its statement only when the item is
		// unchanged since the form opened (StatementSnapshot::clearProperties
		// drops a concurrently edited value); a blank field with no snapshot
		// keeps the existing statement. The specs keys also cover
		// newly-uploaded image facts (portrait/logo), so an untouched
		// existing image survives.
		$specs = $this->updateStatementSpecs( $record );
		$clear = StatementSnapshot::clearProperties(
			$item,
			$this->updateSnapshot,
			function ( string $field ) use ( $record ): bool {
				if ( !array_key_exists( $field, $record ) ) {
					return false;
				}
				// A cloner field submits an array: an empty list is a clear.
				if ( is_array( $record[$field] ) ) {
					return $record[$field] === [];
				}
				return trim( (string)$record[$field] ) === '';
			}
		);
		$propertiesToRemove = array_values( array_unique(
			array_merge( array_keys( $specs ), $clear )
		) );
		// Keep the removed statement objects: the multi-access editor
		// reconciles against them so unchanged entries (and server-managed
		// qualifiers such as `extracted text`) survive the update.
		$removedStatements = [];
		foreach ( $propertiesToRemove as $propertyId ) {
			// StatementList has no removeStatement() — remove by guid.
			foreach ( $item->getStatements()->getByPropertyId( new NumericPropertyId( $propertyId ) ) as $statement ) {
				$removedStatements[] = $statement;
				$guid = $statement->getGuid();
				if ( $guid !== null ) {
					$item->getStatements()->removeStatementsWithGuid( $guid );
				}
			}
		}

		$guidGenerator = new GuidGenerator();
		$add = function ( $propertyId, $value ) use ( $item, $guidGenerator, $record ): void {
			$statement = new Statement(
				new PropertyValueSnak( new NumericPropertyId( $propertyId ), $value ),
				null,
				null,
				$guidGenerator->newGuid( $item->getId() )
			);
			$referenceSnaks = $this->importReferenceSnaksForUpdate( $record );
			if ( $referenceSnaks !== null ) {
				$statement->addNewReference( ...$referenceSnaks );
			}
			$item->getStatements()->addStatement( $statement );
		};
		foreach ( $specs as $propertyId => $value ) {
			$values = is_array( $value ) ? $value : [ $value ];
			foreach ( $values as $v ) {
				$add( $propertyId, $v );
			}
		}

		// Extra statements owned by a kind-specific editor (the multi-access
		// entries on UpdateSource). Runs after the managed-property
		// replacement so the new statements are not removed again.
		$this->addExtraUpdateStatements( $item, $record, $removedStatements );

		// Additional statements: diff the cloner against the item's
		// non-managed supported statements (unchanged rows keep their
		// GUID/qualifiers/references; removed rows are deleted; new rows are
		// added).
		$additional = $record['additionalStatements'] ?? [];
		if ( is_array( $additional ) && $additional !== [] ) {
			$managed = array_keys( $specs );
			// The class statement is form-owned: never diff it as an extra.
			$managed[] = $this->config->instanceOfPropertyId();
			$error = \LibreScienceTools\Spec\AdditionalStatements::applyDiff(
				$item,
				$additional,
				array_values( array_unique( $managed ) )
			);
			if ( $error !== null ) {
				throw new \RuntimeException( $error );
			}
		}

		// The label changes in this save; the classic-page rename is owned by
		// renameClassicPage() below, so mute the direct-label-edit label-sync
		// handler for the duration (it would otherwise move the page first and
		// make the rename a no-op — harmless, but a double sitelink save).
		\LibreScienceTools\Flow\ClassicPageRenamer::suppress( true );
		try {
			WikibaseRepo::getEntityStore()->saveEntity(
				$item,
				$this->msg( 'libresciencetools-update-edit-summary', $newLabel )->inContentLanguage()->text(),
				$this->getUser(),
				EDIT_UPDATE
			);
		} finally {
			\LibreScienceTools\Flow\ClassicPageRenamer::suppress( false );
		}

		// Post-update hook: the default no-ops; Special:UpdateSource
		// overrides it to invalidate the parent pages whose child-items
		// listing changed (a new/changed parent on a child item);
		// Special:UpdatePerson drops place labels that lost their OSM id.
		$this->afterUpdate( $item, $record, $oldParents, $oldOsmPlaces );

		// Rename the classic page on a label change OR a page-kind flip
		// (FOSS: ↔ Software: when the license changed). renameClassicPage
		// no-ops when the old sitelink page and the new title coincide.
		if ( $oldLabel !== '' ) {
			$this->renameClassicPage( $item, $oldLabel, $newLabel, $record );
		}
		// Heal a missing classic page: the class declares a page namespace
		// but the item has no sitelink/page (created before the page
		// machinery, or with a then-invalid label — the Q1232 case). The
		// update is the natural repair surface; creating the page here sends
		// the user through the complete/<id> finalize round-trip.
		$heal = $this->healClassicPage( $item, $record, $newLabel );
		if ( $heal !== null ) {
			return $heal;
		}
		// The classic page was parsed from the OLD item revision. Purge it
		// synchronously so the post-save redirect renders the new statements;
		// the parser-cache template dependency would otherwise invalidate it
		// only through the asynchronous refreshLinks job (up to the 5-minute
		// job-queue interval — the "access NA" report after an UpdateSource
		// save).
		$this->purgeClassicPage( $item );
		// Final hook: everything above (statement replacement, entity save,
		// classic-page rename/heal/purge) has finished, so an override can
		// safely reconcile derived state (e.g. the PDF extraction qualifier)
		// without an intervening stale-object save overwriting it.
		$this->afterUpdateComplete( $item, $record );
		// The update was launched from the item's classic page: return
		// there. The page may have been RENAMED above, so read the CURRENT
		// sitelink (never a user-supplied title — no open-redirect surface).
		if ( $this->updateReturnToClassic ) {
			return $this->classicPageUrl( $item );
		}
		return null;
	}

	/**
	 * Purge the item's sitelinked classic page (its `wikibase` sitelink) so
	 * the update's redirect shows the new item data. Best-effort: on failure
	 * the async refreshLinks job still refreshes the page within ~5 minutes.
	 */
	private function purgeClassicPage( Item $item ): void {
		$sitelinks = $item->getSiteLinkList();
		if ( !$sitelinks->hasLinkWithSiteId( 'wikibase' ) ) {
			return;
		}
		$title = Title::newFromText( $sitelinks->getBySiteId( 'wikibase' )->getPageName() );
		if ( $title === null ) {
			return;
		}
		// Resolve the article id BEFORE doPurge(): Title::invalidateCache()
		// returns early while mArticleID is still 0, and a freshly built
		// Title has not loaded it. This made the purge a silent no-op on the
		// CI stack (the page kept the cached N/A access row).
		if ( $title->getArticleID() <= 0 ) {
			return;
		}
		try {
			$services = \MediaWiki\MediaWikiServices::getInstance();
			$page = $services->getWikiPageFactory()->newFromTitle( $title );
			$page->doPurge();
			// The page_touched check alone is not enough on every cache
			// backend; delete the parser entry explicitly as well.
			$services->getParserCache()->deleteOptionsKey( $page );
		} catch ( \Throwable $e ) {
			\MediaWiki\Logger\LoggerFactory::getInstance( 'LibreScienceTools' )->warning(
				'Classic-page purge failed for {title}: {error}',
				[ 'title' => $title->getPrefixedText(), 'error' => $e->getMessage() ]
			);
		}
	}

	/**
	 * The item's classic-page URL (its `wikibase` sitelink), or null when
	 * the item has no sitelink. Read AFTER the update/rename, so it reflects
	 * the page's current title.
	 */
	private function classicPageUrl( Item $item ): ?string {
		$sitelinks = $item->getSiteLinkList();
		if ( !$sitelinks->hasLinkWithSiteId( 'wikibase' ) ) {
			return null;
		}
		$title = Title::newFromText( $sitelinks->getBySiteId( 'wikibase' )->getPageName() );
		return $title !== null ? $title->getFullURL() : null;
	}

	/**
	 * Add kind-specific statements after the generic managed-property
	 * replacement. The default is a no-op; Special:UpdateSource adds the
	 * multi-access statements here.
	 *
	 * @param array<string,mixed> $record
	 * @param Statement[] $removedStatements statements removed by the
	 *   managed-property replacement above (so the kind editor can keep or
	 *   carry over server-managed qualifiers)
	 */
	protected function addExtraUpdateStatements( Item $item, array $record, array $removedStatements = [] ): void {
	}

	/**
	 * Post-update hook (after the entity save, before the classic-page
	 * rename/heal). The default no-ops; update kinds whose item participates
	 * in derived listings override it (Special:UpdateSource invalidates the
	 * affected parent pages' child-items rows; Special:UpdatePerson drops a
	 * place label that no longer matches its OSM id).
	 *
	 * @param array<string,mixed> $record
	 * @param string[] $oldParents the item's part-of parents BEFORE the update
	 * @param array<string,string> $oldOsmPlaces the item's OSM place ids
	 *   (birth/death) BEFORE the update
	 */
	protected function afterUpdate( Item $item, array $record, array $oldParents, array $oldOsmPlaces ): void {
	}

	/**
	 * Final post-update hook, run after the entity save AND the classic-page
	 * rename/heal/purge. The default no-ops; Special:UpdateSource reconciles
	 * the PDF extraction qualifiers here.
	 *
	 * @param array<string,mixed> $record
	 */
	protected function afterUpdateComplete( Item $item, array $record ): void {
	}

	/**
	 * The item's OSM place ids (person vocabulary: placeOfBirthOsm /
	 * placeOfDeathOsm), or [] when the kind/config lacks them. Read BEFORE
	 * an update mutates the item, so label hygiene can tell a changed id
	 * from an untouched one.
	 *
	 * @return array<string,string> [placeOfBirthOsm|placeOfDeathOsm => id]
	 */
	private function osmPlaceIds( Item $item ): array {
		try {
			$props = $this->config->personPropertyIds();
		} catch ( \Throwable $e ) {
			return [];
		}
		$ids = [];
		foreach ( [ 'placeOfBirthOsm', 'placeOfDeathOsm' ] as $key ) {
			if ( isset( $props[$key] ) ) {
				$ids[$key] = $this->firstStringForProperty( $item, $props[$key] );
			}
		}
		return $ids;
	}

	/**
	 * The item's `part of` parent item ids (the child→parent source
	 * relation the child-items listing reads). Reads the config's partOf
	 * property; kinds without it (persons, software, …) return [].
	 *
	 * @return string[]
	 */
	private function partOfParentIds( Item $item ): array {
		try {
			$propertyId = $this->config->sourcePropertyIds()['partOf'] ?? null;
		} catch ( \Throwable $e ) {
			return [];
		}
		if ( $propertyId === null ) {
			return [];
		}
		$ids = [];
		foreach ( $item->getStatements()->getByPropertyId( new NumericPropertyId( $propertyId ) ) as $statement ) {
			$snak = $statement->getMainSnak();
			if ( !$snak instanceof PropertyValueSnak ) {
				continue;
			}
			$value = $snak->getDataValue();
			if ( $value instanceof \Wikibase\DataModel\Entity\EntityIdValue ) {
				$id = $value->getEntityId()->getSerialization();
				if ( preg_match( '/^Q[1-9]\d*$/i', $id ) === 1 ) {
					$ids[] = $id;
				}
			}
		}
		return $ids;
	}

	/**
	 * The managed statement properties a form field owns, discovered by
	 * probing statementSpecs with that one field blanked. Shared by every
	 * Update* kind (the Add* statementSpecs is the single authoring source),
	 * so a new field cannot silently lose its clear semantics.
	 *
	 * `instance of` and the image facts are deliberately excluded: the class
	 * is form-owned but never cleared, and the portrait/logo hidden list is
	 * not a blank-means-clear field.
	 *
	 * @param array<string,mixed> $record
	 * @return array<string,string[]>
	 */
	protected function updateFieldPropertyMap( Item $item, array $record ): array {
		try {
			$base = $this->updateStatementSpecs( $record );
		} catch ( \Throwable $e ) {
			\MediaWiki\Logger\LoggerFactory::getInstance( 'LibreScienceTools' )->warning(
				'Update snapshot: base statementSpecs failed: {error}',
				[ 'error' => $e->getMessage() ]
			);
			return [];
		}
		$baseProperties = array_keys( $base );
		if ( $baseProperties === [] ) {
			return [];
		}
		$map = [];
		foreach ( array_keys( $this->manualFieldSpecs() ) as $field ) {
			$probe = $record;
			$probe[$field] = '';
			try {
				$probeProperties = array_keys( $this->updateStatementSpecs( $probe ) );
			} catch ( \Throwable $e ) {
				// A field whose blank form is not a valid partial record is
				// simply not clear-able (never break the page render).
				continue;
			}
			$owned = array_values( array_diff( $baseProperties, $probeProperties ) );
			if ( $owned !== [] ) {
				$map[$field] = $owned;
			}
		}
		$exclude = [ $this->config->instanceOfPropertyId() ];
		foreach ( [
			$this->config->personPropertyIds()['image'] ?? null,
			$this->config->collectivePropertyIds()['image'] ?? null,
			$this->config->fossPropertyIds()['image'] ?? null,
		] as $imageProperty ) {
			if ( $imageProperty !== null && $imageProperty !== '' ) {
				$exclude[] = $imageProperty;
			}
		}
		foreach ( $map as $field => $properties ) {
			$map[$field] = array_values( array_diff( $properties, $exclude ) );
			if ( $map[$field] === [] ) {
				unset( $map[$field] );
			}
		}
		return $map;
	}

	/**
	 * The statement specs for an update — the no-clobber contract's managed
	 * set. Default: the legacy per-form statementSpecs; the Update* classes
	 * delegate to their flow service (updateStatementSpecs overrides) so the
	 * statement building lives in one place with the create path.
	 *
	 * @param array<string,mixed> $record
	 * @return array<string,\Wikibase\DataModel\DataValue|\Wikibase\DataModel\DataValue[]>
	 */
	protected function updateStatementSpecs( array $record ): array {
		return $this->statementSpecs( $record );
	}

	/**
	 * Creates the missing classic page for an updated item: the kind
	 * declares a page namespace (pageNamespace()), the item has no wikibase
	 * sitelink yet, and the (updated) label is usable as a page title.
	 * Mirrors afterCreate: sitelink first, then the marked page + the
	 * complete/<id> redirect target (null = no heal happened — the default
	 * item redirect stands).
	 *
	 * @param array<string,mixed> $record
	 * @return string|null redirect target, or null
	 */
	private function healClassicPage( Item $item, array $record, string $label ): ?string {
		if ( $this->pageNamespaceForRecord( $record ) === null
			|| $item->getSiteLinkList()->hasLinkWithSiteId( 'wikibase' )
		) {
			return null;
		}
		$title = $this->pageTitleForRecord( $record );
		if ( $title === null ) {
			return null;
		}
		$this->linkPageToItem( $item, $title, $label );
		if ( $title->exists() ) {
			// The page already existed (e.g. created by hand) — only the
			// sitelink was missing; nothing to finalize.
			return null;
		}
		if ( !$this->createClassicPage( $title, $record, $label ) ) {
			return null;
		}
		return $this->stepTitle( 'complete/' . $item->getId()->getSerialization() )->getFullURL();
	}

	/**
	 * Import-provenance reference for an updated statement (source URL →
	 * authority URL, date → today) — the Add* creation-time reference,
	 * re-derived from the (possibly edited) record.
	 */
	private function importReferenceSnaksForUpdate( array $record ): ?SnakList {
		$provenance = $this->config->provenancePropertyIds();
		$url = $this->authorityUrl( $record );
		if ( $url === null || !isset( $provenance['sourceUrl'], $provenance['date'] ) ) {
			return null;
		}
		$now = new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
		return new SnakList( [
			new PropertyValueSnak(
				new NumericPropertyId( $provenance['sourceUrl'] ),
				new \DataValues\StringValue( $url )
			),
			new PropertyValueSnak(
				new NumericPropertyId( $provenance['date'] ),
				new \DataValues\TimeValue(
					'+' . $now->format( 'Y-m-d' ) . 'T00:00:00Z',
					0, 0, 0,
					\DataValues\TimeValue::PRECISION_DAY,
					'http://www.wikidata.org/entity/Q1985727'
				)
			),
		] );
	}

	/**
	 * Best-effort classic-page rename on a label or page-kind change: move
	 * the sitelinked page to the new title (a label change within the same
	 * namespace, OR a license flip moving it between the FOSS: and
	 * Software: namespaces), then update the sitelink to the new page name.
	 * Delegates to the shared `Flow/ClassicPageRenamer` (the same primitive
	 * the direct-label-edit `PageSaveComplete` handler uses). The OLD page
	 * name comes from the item's sitelink (ground truth); the NEW title from
	 * the record's namespace + label. A failure leaves the old page in place
	 * — the item update itself is never rolled back.
	 */
	private function renameClassicPage( Item $item, string $oldLabel, string $newLabel, array $record ): void {
		$newNs = $this->pageNamespaceForRecord( $record );
		if ( $newNs === null ) {
			return;
		}
		\LibreScienceTools\Flow\ClassicPageRenamer::renameForLabel(
			$item,
			$newLabel,
			$newNs,
			$this->getUser(),
			$this->msg( 'libresciencetools-update-move-summary', $newLabel )->inContentLanguage()->text(),
			$this->msg( 'libresciencetools-update-sitelink-summary', $newLabel )->inContentLanguage()->text(),
			[ 'movetalk', 'movesubpages' ]
		);
	}

	// ------------------------------------------------------------- record from item

	/**
	 * The term language a record's label/description are written under on
	 * update: a non-empty submitted `labelLanguage` wins; a blank one keeps
	 * the item's current label language (no-clobber). Every semantic-entity
	 * kind (and AddSource) exposes the field, so the one contract lives here.
	 *
	 * @param array<string,mixed> $record
	 */
	protected function updateTermLanguage( array $record, Item $item ): string {
		$language = trim( (string)( $record['labelLanguage'] ?? '' ) );
		return $language !== '' ? $language : $this->itemTermLanguage( $item );
	}

	/** The language of an item's (first) label, or `en` when it has none. */
	protected function itemTermLanguage( Item $item ): string {
		$language = array_key_first( $item->getLabels()->toTextArray() );
		return is_string( $language ) ? $language : 'en';
	}

	/** The item's label in its own term language ('' when none). */
	protected function itemLabel( Item $item ): string {
		// TermList::getByLanguage THROWS OutOfBoundsException when the term
		// is missing — check first.
		$language = $this->itemTermLanguage( $item );
		if ( !$item->getLabels()->hasTermForLanguage( $language ) ) {
			return '';
		}
		return $item->getLabels()->getByLanguage( $language )->getText();
	}

	/** The item's description in its own term language ('' when none). */
	protected function itemDescription( Item $item ): string {
		$language = $this->itemTermLanguage( $item );
		if ( !$item->getDescriptions()->hasTermForLanguage( $language ) ) {
			return '';
		}
		return $item->getDescriptions()->getByLanguage( $language )->getText();
	}

	/**
	 * Instance-of class ids of an item.
	 *
	 * @return string[]
	 */
	protected function itemClassIds( Item $item ): array {
		$propertyId = new NumericPropertyId( $this->config->instanceOfPropertyId() );
		$out = [];
		foreach ( $item->getStatements()->getByPropertyId( $propertyId ) as $statement ) {
			$value = $statement->getMainSnak()->getDataValue();
			if ( $value instanceof EntityIdValue ) {
				$out[] = $value->getEntityId()->getSerialization();
			}
		}
		return $out;
	}

	/**
	 * Entity-typed statement values of a property (serialized ids).
	 *
	 * @return string[]
	 */
	protected function entityIdsForProperty( Item $item, ?string $propertyId ): array {
		if ( $propertyId === null ) {
			return [];
		}
		$out = [];
		foreach ( $item->getStatements()->getByPropertyId( new NumericPropertyId( $propertyId ) ) as $statement ) {
			$value = $statement->getMainSnak()->getDataValue();
			if ( $value instanceof EntityIdValue ) {
				$out[] = $value->getEntityId()->getSerialization();
			}
		}
		return $out;
	}

	/** First entity-typed statement value ('' when none). */
	protected function firstEntityForProperty( Item $item, ?string $propertyId ): string {
		$ids = $this->entityIdsForProperty( $item, $propertyId );
		return $ids[0] ?? '';
	}

	/**
	 * String-typed statement values of a property.
	 *
	 * @return string[]
	 */
	protected function stringValuesForProperty( Item $item, ?string $propertyId ): array {
		if ( $propertyId === null ) {
			return [];
		}
		$out = [];
		foreach ( $item->getStatements()->getByPropertyId( new NumericPropertyId( $propertyId ) ) as $statement ) {
			$value = $statement->getMainSnak()->getDataValue();
			if ( $value instanceof \DataValues\StringValue ) {
				$out[] = $value->getValue();
			}
		}
		return $out;
	}

	/** First string-typed statement value ('' when none). */
	protected function firstStringForProperty( Item $item, ?string $propertyId ): string {
		$values = $this->stringValuesForProperty( $item, $propertyId );
		return $values[0] ?? '';
	}

	/**
	 * Monolingual statements of a property as language => decoded text (the
	 * law clause payload / its translations), in statement order.
	 *
	 * @return array<string,string>
	 */
	protected function monolingualValuesForProperty( Item $item, ?string $propertyId ): array {
		if ( $propertyId === null ) {
			return [];
		}
		$out = [];
		foreach ( $item->getStatements()->getByPropertyId( new NumericPropertyId( $propertyId ) ) as $statement ) {
			$value = $statement->getMainSnak()->getDataValue();
			if ( $value instanceof MonolingualTextValue ) {
				$out[$value->getLanguageCode()] = PayloadCodec::decode( $value->getText() );
			}
		}
		return $out;
	}

	/**
	 * The first monolingual statement's decoded text ('' when none) — the
	 * law clause's original text.
	 */
	protected function firstMonolingualForProperty( Item $item, ?string $propertyId ): string {
		$values = $this->monolingualValuesForProperty( $item, $propertyId );
		return $values === [] ? '' : (string)reset( $values );
	}

	/**
	 * The added-translation rows (the cloner shape) of a monolingual
	 * property: [{ language, content }], content decoded for the form.
	 *
	 * @return array<int,array{language:string,content:string}>
	 */
	protected function translationRowsFor( Item $item, ?string $propertyId ): array {
		$rows = [];
		foreach ( $this->monolingualValuesForProperty( $item, $propertyId ) as $language => $content ) {
			$rows[] = [ 'language' => (string)$language, 'content' => $content ];
		}
		return $rows;
	}

	/**
	 * Day-precision time statement as a signed "YYYY-MM-DD" ('' when
	 * none/other). A BCE date keeps its leading minus (`-0384-01-01`), the
	 * form value the AddPerson/UpdatePerson text fields now use.
	 */
	protected function timeValueForProperty( Item $item, ?string $propertyId ): string {
		if ( $propertyId === null ) {
			return '';
		}
		foreach ( $item->getStatements()->getByPropertyId( new NumericPropertyId( $propertyId ) ) as $statement ) {
			$value = $statement->getMainSnak()->getDataValue();
			if ( $value instanceof \DataValues\TimeValue ) {
				// Normalize year/month `00` placeholders to `01` (the Add*
				// harvest's own normalization) so the date widget prefills a
				// real YYYY-MM-DD, not the unwidget-parseable YYYY-00-00.
				$iso = \LibreScienceTools\Spec\WikibaseTime::isoDay( $value->getTime() );
				if ( $iso !== null ) {
					return $iso;
				}
			}
		}
		return '';
	}

	/** Year-precision time statement as an int (null when none/other). */
	protected function yearForProperty( Item $item, ?string $propertyId ): ?int {
		if ( $propertyId === null ) {
			return null;
		}
		foreach ( $item->getStatements()->getByPropertyId( new NumericPropertyId( $propertyId ) ) as $statement ) {
			$value = $statement->getMainSnak()->getDataValue();
			if ( $value instanceof \DataValues\TimeValue
				&& preg_match( '/^\+(\d{4})-00-00T/', $value->getTime(), $m ) === 1
			) {
				return (int)$m[1];
			}
		}
		return null;
	}

	/** Quantity statement as an int (null when none). */
	protected function quantityForProperty( Item $item, ?string $propertyId ): ?int {
		if ( $propertyId === null ) {
			return null;
		}
		foreach ( $item->getStatements()->getByPropertyId( new NumericPropertyId( $propertyId ) ) as $statement ) {
			$value = $statement->getMainSnak()->getDataValue();
			if ( $value instanceof \DataValues\QuantityValue ) {
				return (int)$value->getAmount()->getValue();
			}
		}
		return null;
	}

	// ------------------------------------------------------------- shared plumbing

	/** Item id from the subpage (Special:UpdatePerson/Q42) or ?item=Q42. */
	private function itemIdFromSubPage( $subPage ): ?string {
		$candidate = trim( (string)$subPage );
		if ( $candidate === '' ) {
			$candidate = trim( (string)$this->getRequest()->getVal( 'item', '' ) );
		}
		return preg_match( '/^Q[1-9]\d*$/i', $candidate ) === 1
			? strtoupper( $candidate )
			: null;
	}

	private function loadItem( string $itemId ): ?Item {
		try {
			$entity = WikibaseRepo::getEntityLookup()->getEntity( new ItemId( $itemId ) );
		} catch ( \Throwable $e ) {
			return null;
		}
		return $entity instanceof Item ? $entity : null;
	}
}
