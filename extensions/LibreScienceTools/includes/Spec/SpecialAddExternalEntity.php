<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Spec;

use DataValues\StringValue;
use DataValues\TimeValue;
use LibreScienceTools\Content\FragmentSanitizer;
use LibreScienceTools\LibreScienceToolsConfig;
use LibreScienceTools\EntityLabelMatcher;
use LibreScienceTools\Fetch\ProviderClient;
use LibreScienceTools\Fetch\ProviderResult;
use LibreScienceTools\Fields\EntityCombobox;
use MediaWiki\HTMLForm\HTMLForm;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Status\Status;
use MediaWiki\Title\Title;
use Wikibase\DataModel\Entity\EntityIdValue;
use Wikibase\DataModel\Entity\Item;
use Wikibase\DataModel\Entity\ItemId;
use Wikibase\DataModel\Services\Statement\GuidGenerator;
use Wikibase\DataModel\Snak\PropertyValueSnak;
use Wikibase\DataModel\Snak\SnakList;
use Wikibase\DataModel\Statement\Statement;
use Wikibase\Repo\WikibaseRepo;

/**
 * Base class for the issue-#7 entity-creation pages: fetch from external
 * authorities (import-on-reference), review/correct, create-or-skip the local
 * stub item.
 *
 * Flow (token in the session AND the main object stash, subpage carries the
 * token; issues #12 and the Add*-expiry report):
 *   1. search  — kind-specific inputs → ProviderClient → candidates stored
 *                under the token → redirect to /<token>
 *   2. select  — detailed candidate table + radio + class picker → the picked
 *                record is enriched (harvest-on-pick) → redirect to
 *                /<token>/review/<index>
 *   3. review  — editable, pre-filled form with the harvested record; the
 *                user can correct errors in the external data by hand →
 *                create-or-skip → redirect to the created (or existing) item
 *   manual    — /manual: create from blank by hand when the search has no
 *                good result (no external record, no import reference)
 *
 * The token-bound data lives in BOTH the session and the main object stash
 * (a 7-day TTL, keyed by the unguessable token) — see TOKEN_TTL — so a long
 * review/manual edit no longer loses the harvested record to the session
 * expiry ("The search results have expired.").
 *
 * Imported statements carry authority IDs (externalIds), citation metadata
 * (citationMetadata) and an import-provenance reference (source URL + date),
 * all written at normal rank; the item is created with the English label
 * (fr/eo are editor additions).
 *
 * @license GPL-2.0-or-later
 */
abstract class SpecialAddExternalEntity extends SpecialPage {

	protected const SESSION_PREFIX = 'extadd:';

	/** @var LibreScienceToolsConfig */
	protected $config;

	/** @var ProviderClient */
	protected $client;

	/**
	 * Set by afterCreate() when the kind declares a classic page but the
	 * label is unusable as a page title; createItemAndRedirect renders it
	 * (with a link to the created item) instead of a silent redirect.
	 *
	 * @var string|null rendered warning HTML, or null
	 */
	private ?string $pageTitleWarning = null;

	/**
	 * The token of the last provider search run in this request (set by
	 * onSearchSubmit). The auto-search path uses it to render a
	 * token-prefilled "create the item manually instead" link on zero hits,
	 * so the manual form still autofills from the searched name.
	 */
	private ?string $lastSearchToken = null;

	public function __construct(
		string $pageName,
		LibreScienceToolsConfig $config,
		ProviderClient $client
	) {
		parent::__construct( $pageName );
		$this->config = $config;
		$this->client = $client;
	}

	/** Canonical kind: person | source | collective */
	abstract protected function kindKey(): string;

	/** @return array<string,mixed> HTMLForm field descriptors for the search step */
	abstract protected function buildSearchFields(): array;

	/** Runs the provider cascade for the search-step inputs. */
	abstract protected function search( array $data ): ProviderResult;

	/** @return array<string,string> candidate option label (radio) => record index */
	abstract protected function candidateOptions( array $records ): array;

	/**
	 * Class options for the selection step: label => item id.
	 *
	 * @return array<string,string>
	 */
	abstract protected function classOptions(): array;

	/** Default class item id for the selection step (harvest inference). */
	abstract protected function defaultClassItemId( array $record ): ?string;

	/** Primary display label of a record (label vs title). */
	abstract protected function primaryLabel( array $record ): string;

	/**
	 * Editable HTMLForm field specs for the review step, pre-filled from the
	 * record (issue #12). Field names double as record keys.
	 *
	 * @return array<string,mixed>
	 */
	abstract protected function reviewFieldSpecs( array $record ): array;

	/**
	 * Full authority record for a Wikidata id (harvest-on-pick, issue #7).
	 * Kind-specific: each subclass delegates to its provider
	 * (harvestSoftware / harvestPerson / harvestWork / harvestEntity).
	 */
	abstract protected function harvest( string $qid ): ProviderResult;

	/**
	 * The OOUI boot + the modules every Add/Update form may need. Shared by
	 * this class's execute() and the subclasses that override execute() with
	 * their own routing (SpecialAddSource): skipping it left the server-
	 * rendered autofill-confirm banners without entityconfirm.js (dead
	 * [Yes, that's right] / [No, let me correct] buttons on AddSource), and
	 * the URL validate / multi-language / image-preview controls unwired.
	 *
	 * Every module is a no-op on a page without its widget.
	 */
	protected function registerCommonModules(): void {
		$this->getOutput()->enableOOUI();
		// Entity comboboxes in the review/manual steps need the autofill
		// module (AddSoftware entity facts, AddSource authors/parent,
		// AddPerson place fields); loading it is a no-op without comboboxes.
		$this->getOutput()->addModules( 'ext.libreScienceTools.entitysuggest' );
		// The portrait/logo URL validate button + 429 blob fallback; a
		// no-op on pages without the wb-uploadmeta wiring span.
		$this->getOutput()->addModules( 'ext.libreScienceTools.uploadmeta' );
		// The entity-field autofill confirmation banners (publisher/journal/
		// authors/licenses auto-filled from fetched source data) — a no-op
		// when the rendered form carries no .wb-entity-confirm block.
		$this->getOutput()->addModules( 'ext.libreScienceTools.entityconfirm' );
		// The "reuse an existing file" File: search combobox (portrait/logo
		// mode=existing) — a no-op on pages without the wb-file-combobox.
		$this->getOutput()->addModules( 'ext.libreScienceTools.fileselect' );
		// The AddSource/UpdateSource additionalLanguages multi-combobox — a
		// no-op on pages without the wb-language-combobox-multi widget.
		$this->getOutput()->addModules( 'ext.libreScienceTools.languagemulti' );
		// Local-file preview + client-side resize + extension auto-correction
		// for the portrait/logo file inputs (the shared Special:Upload
		// module; a no-op on pages without the wb-image-preview field).
		$this->getOutput()->addModules( 'ext.libreScienceTools.uploadimage' );
		// The AddSource author-name panel ("Search for authors" + the
		// per-name confirmation popup) — a no-op on pages without the
		// #wb-author-search button.
		$this->getOutput()->addModules( 'ext.libreScienceTools.authorsearch' );
		// The parent-field "Create it now" dialog (an iframe running the
		// real AddSource/AddCollective flow); a no-op without the link.
		$this->getOutput()->addModules( 'ext.libreScienceTools.parentdialog' );
	}

	public function execute( $subPage ) {
		// Standard special-page header plumbing (title from getDescription(),
		// noindex + article-related=false); the step handlers may then
		// override the title for their specific screen.
		$this->setHeaders();
		// No requireLogin() here: the page LOAD performs no external fetches,
		// and gating it excluded bot-password sessions — MediaWiki bot
		// passwords are API-only by design (BotPasswordSessionProvider serves
		// no non-API request), so an MCP/automation session could never view
		// the forms. The abuse surface is the SEARCH SUBMIT (server-side
		// external fetches) and the manual/review CREATION — those handlers
		// enforce login (onSearchSubmit/onManualSubmit).
		$this->registerCommonModules();
		$this->handleParentDialogRequest();
		$parts = explode( '/', trim( (string)$subPage ) );
		if ( preg_match( '#^parentdone/(Q[1-9]\d*)$#', trim( (string)$subPage ), $match ) === 1 ) {
			$this->executeParentDone( $match[1] );
			return;
		}
		$first = $parts[0] ?? '';
		if ( $first === '' ) {
			$this->executeSearch();
			return;
		}
		if ( $first === 'manual' ) {
			if ( ( $parts[1] ?? '' ) === 'content' ) {
				$this->executeManualContent();
				return;
			}
			$this->executeManual();
			return;
		}
		if ( ( $parts[1] ?? '' ) === 'review' && ( $parts[2] ?? '' ) !== '' ) {
			if ( ( $parts[3] ?? '' ) === 'content' ) {
				// Fetched-content review step: /<token>/review/<i>/content.
				$this->executeContent( $first, (int)$parts[2] );
				return;
			}
			$this->executeReview( $first, (int)$parts[2] );
			return;
		}
		// Duplication-guard confirms (tokens are 16-hex (MWCryptRand::generateHex(16)), so `duplicate` can
		// never collide with a token): /<token>/duplicate/<index>/<Qid> is
		// the search-pick early warning; /<token>/duplicate/<Qid> is the
		// create-gate confirm whose [No, create it anyway] POSTs back here.
		// /<token>/collision is the exact-label collision warning (the
		// class-filtered duplicate guard cannot see an unclassified item).
		if ( ( $parts[1] ?? '' ) === 'collision' ) {
			if ( $this->getRequest()->wasPosted() ) {
				$result = $this->onCollisionSubmit( $first );
				if ( is_string( $result ) && $result !== '' ) {
					$this->getOutput()->addHTML(
						\MediaWiki\Html\Html::errorBox( htmlspecialchars( $result ) )
					);
				}
				return;
			}
			$this->executeCollision( $first );
			return;
		}
		if ( ( $parts[1] ?? '' ) === 'duplicate' ) {
			if ( ( $parts[3] ?? '' ) !== '' && preg_match( '/^Q[1-9]\d*$/i', (string)$parts[3] ) === 1 ) {
				$this->executeDuplicatePick( $first, (int)$parts[2], strtoupper( (string)$parts[3] ) );
				return;
			}
			if ( ( $parts[2] ?? '' ) !== '' && preg_match( '/^Q[1-9]\d*$/i', (string)$parts[2] ) === 1 ) {
				if ( $this->getRequest()->wasPosted() ) {
					$this->onDuplicateCreateSubmit( $first, strtoupper( (string)$parts[2] ) );
					return;
				}
				$this->executeDuplicateCreate( $first, strtoupper( (string)$parts[2] ) );
				return;
			}
		}
		// Finalize a just-created classic page in a FRESH request (the page
		// is written by afterCreate; this step strips the pending marker —
		// tokens are 16-hex (MWCryptRand::generateHex(16)) so `complete` can never collide with them).
		if ( $first === 'complete' && ( $parts[1] ?? '' ) !== '' ) {
			$this->executeComplete( $parts[1] );
			return;
		}
		$this->executeSelection( $first );
	}

	/**
	 * Subclass URL prefix for step subpages (e.g. a class key in
	 * Special:AddSource's class-first flow); '' for the plain page. All
	 * step URLs go through stepTitle() so the prefix stays consistent.
	 */
	protected function classUrlPrefix(): string {
		return '';
	}

	/**
	 * Title of a step subpage, honoring the subclass URL prefix.
	 */
	protected function stepTitle( string $sub = '' ): Title {
		$prefix = $this->classUrlPrefix();
		if ( $prefix === '' ) {
			return $sub === '' ? $this->getPageTitle() : $this->getPageTitle( $sub );
		}
		return $sub === '' ? $this->getPageTitle( $prefix ) : $this->getPageTitle( $prefix . '/' . $sub );
	}

	/**
	 * Render an Add* form, restoring the user's original upload source
	 * selection after an error re-render.
	 *
	 * The shared uploadmeta.js blob fallback converts a Wikimedia URL upload
	 * into a browser file upload and sets the mode radio to "file" for the
	 * internal resubmit (the server must see a file upload), recording the
	 * user's ORIGINAL mode in wbUploadmetaSourceType. HTMLForm reloads the
	 * submitted "file" on the error re-render, so without this correction the
	 * form would silently switch the user to the file source. This is
	 * HTMLForm::show() plus that one field-data correction.
	 *
	 * @param HTMLForm $form
	 */
	/**
	 * The parent-creation dialog runs this Add* page inside a same-origin
	 * iframe. `wbparentdialog=1` marks the flow; the final create redirects
	 * to the `parentdone/<Qid>` step instead of the classic page, and that
	 * step posts the Q-id back to the opener. `wbparentdialog=close` is the
	 * opener's close-beacon (clears the flag).
	 */
	protected function handleParentDialogRequest(): void {
		$value = (string)$this->getRequest()->getVal( 'wbparentdialog', '' );
		if ( $value === 'close' ) {
			$this->getRequest()->getSession()->remove( 'extadd:parentdialog' );
			$this->getRequest()->getSession()->remove( 'extadd:parentdialogkind' );
			return;
		}
		if ( $value === '1' ) {
			$this->getRequest()->getSession()->set( 'extadd:parentdialog', time() );
			// parent | author — the author panel reuses the same frame flow
			// (the real AddPerson/AddCollective pages) but reports back into
			// the author row instead of a parent entity field.
			$kind = (string)$this->getRequest()->getVal( 'wbdialogkind', 'parent' );
			$this->getRequest()->getSession()->set(
				'extadd:parentdialogkind',
				$kind === 'author' ? 'author' : 'parent'
			);
		}
		if ( $this->isParentDialog() ) {
			$this->getOutput()->addBodyClasses( 'wb-parentdialog-frame' );
			$this->getOutput()->addJsConfigVars( 'wbParentDialogFrame', true );
		}
	}

	protected function isParentDialog(): bool {
		$timestamp = $this->getRequest()->getSession()->get( 'extadd:parentdialog' );
		return is_int( $timestamp ) && ( time() - $timestamp ) < 7200;
	}

	protected function executeParentDone( string $itemId ): void {
		$this->setHeaders();
		$dialogKind = (string)$this->getRequest()->getSession()->get( 'extadd:parentdialogkind', 'parent' );
		$this->getRequest()->getSession()->remove( 'extadd:parentdialog' );
		$this->getRequest()->getSession()->remove( 'extadd:parentdialogkind' );
		$item = null;
		try {
			$item = WikibaseRepo::getEntityLookup()->getEntity( new ItemId( $itemId ) );
		} catch ( \Throwable $e ) {
			$item = null;
		}
		$label = $item instanceof Item ? ( EntityLabelText::of( $item ) ?? $itemId ) : $itemId;
		$this->getOutput()->setPageTitle( $this->msg( 'libresciencetools-parentdone-title' )->text() );
		$this->getOutput()->addModules( 'ext.libreScienceTools.parentdialog' );
		$this->getOutput()->addBodyClasses( 'wb-parentdialog-frame' );
		$this->getOutput()->addJsConfigVars( 'wbParentDialogFrame', true );
		$this->getOutput()->addJsConfigVars( 'wbParentDialogCreatedQid', $itemId );
		$this->getOutput()->addJsConfigVars( 'wbParentDialogKind', $dialogKind );
		$itemUrl = WikibaseRepo::getEntityTitleStoreLookup()
			->getTitleForId( new ItemId( $itemId ) )->getFullURL();
		$message = $dialogKind === 'author'
			? $this->msg( 'libresciencetools-createdialog-message', $label, $itemId )
			: $this->msg( 'libresciencetools-parentdone-message', $label, $itemId );
		$this->getOutput()->addHTML(
			'<div class="wb-parentdone">'
			. '<p>' . $message->escaped() . '</p>'
			. '<p><a href="' . htmlspecialchars( $itemUrl ) . '">'
			. $this->msg( 'libresciencetools-parentdone-link' )->escaped()
			. '</a></p>'
			. '</div>'
		);
	}

	protected function showForm( HTMLForm $form ): void {
		$form->prepareForm();
		$result = $form->tryAuthorizedSubmit();
		if ( $result === true || ( $result instanceof Status && $result->isGood() ) ) {
			return;
		}
		$original = trim( (string)$this->getRequest()->getVal( 'wbUploadmetaSourceType', '' ) );
		if ( $original !== '' ) {
			foreach ( $form->mFieldData as $name => $value ) {
				if ( str_ends_with( (string)$name, 'Mode' ) && strtolower( (string)$value ) === 'file' ) {
					$form->mFieldData[$name] = $original;
				}
			}
		}
		$form->displayForm( $result );
	}

	/**
	 * Apply URL query-param prefill to a field set (Spec\RequestPrefill): a
	 * field whose NAME appears in the query string takes that value as its
	 * default — a deep link such as
	 * Special:AddSource/law/manual?parent=Q2048 fills the form. POST is
	 * unaffected (the action URL carries no query on POST).
	 *
	 * @param array<string,mixed> $fields HTMLForm field specs
	 * @return array<string,mixed>
	 */
	protected function applyRequestPrefill( array $fields ): array {
		return \LibreScienceTools\Spec\RequestPrefill::apply(
			$fields,
			$this->getRequest()->getQueryValues()
		);
	}

	// ------------------------------------------------------------- step 1

	protected function executeSearch(): void {
		$this->getOutput()->setPageTitle( $this->searchStepTitleMessage()->text() );
		$fields = $this->applyRequestPrefill( $this->buildSearchFields() );
		// SEARCH-FIRST (the author/parent create dialogs): a prefilled name
		// on a dialog-marked page runs the provider search immediately, so
		// the external-authority results are the first thing the contributor
		// sees. Zero hits / provider errors fall through to the normal form
		// below, which always carries the "Create the item manually instead"
		// link (the link and the zero-hit page also carry the search token,
		// so the manual form stays prefilled).
		if ( $this->shouldAutoSearch() ) {
			$data = [];
			foreach ( $fields as $name => $spec ) {
				$value = trim( (string)$this->getRequest()->getVal( $name, '' ) );
				if ( $value !== '' ) {
					$data[$name] = $value;
				}
			}
			if ( $data !== [] ) {
				$result = $this->runSearch( $data, false );
				if ( $result === true ) {
					return;
				}
				if ( is_string( $result ) && $result !== '' ) {
					$this->getOutput()->addHTML(
						\MediaWiki\Html\Html::noticeBox(
							htmlspecialchars( $result ),
							'libresciencetools-warning'
						)
					);
				}
			}
		}
		$form = HTMLForm::factory( 'ooui', $fields, $this->getContext() );
		$form->setTitle( $this->stepTitle() )
			->setSubmitTextMsg( 'libresciencetools-extsearch-submit' )
			->setSubmitCallback( [ $this, 'onSearchSubmit' ] )
			->setSubmitID( 'wb-ext-add-search' )
			->setWrapperLegendMsg( $this->searchStepLegendMessage() );
		$this->showForm( $form );
		// Manual fallback (issue #12): always offered, also shown on zero
		// hits. The auto-search path carries the token so the manual form
		// stays prefilled from the searched name.
		$this->getOutput()->addHTML( $this->manualFallbackHtml(
			$this->lastSearchToken !== null ? [ 'token' => $this->lastSearchToken ] : []
		) );
	}

	/**
	 * Whether the search step should run its provider search on page load.
	 * The create dialogs pass `?autofetch=1` (and set the short-lived
	 * parent-dialog marker), exactly like the website URL-entry autofetch.
	 * A plain deep link with `?name=…` only PREFILLS the form — it never
	 * triggers an external fetch.
	 */
	protected function shouldAutoSearch(): bool {
		return $this->getRequest()->getVal( 'autofetch' ) === '1'
			&& $this->isParentDialog();
	}

	/**
	 * Page title of the search step. The default is the kind's root title
	 * (e.g. "Special:AddPerson"); Special:AddSource overrides it with the
	 * class-scoped "Search for {class} … from an external authority".
	 */
	protected function searchStepTitleMessage(): \Message {
		return $this->msg( 'libresciencetools-' . $this->kindKey() . '-title' );
	}

	/** Form-legend message of the search step (kind-scoped). */
	protected function searchStepLegendMessage(): string {
		return 'libresciencetools-' . $this->kindKey() . '-extsearch-legend';
	}

	/**
	 * "Create the item manually instead" link to the manual step. $query
	 * extra URL parameters (e.g. the session token for search-autofill,
	 * issue #35). The old "No matching record?" preface is gone — the user
	 * cannot know whether a record matches until they search.
	 *
	 * @param array<string,string> $query
	 */
	protected function manualFallbackHtml( array $query = [] ): string {
		return \MediaWiki\Html\Html::rawElement(
			'p',
			[ 'class' => 'wb-ext-manual' ],
			'<a href="' . htmlspecialchars( $this->stepTitle( 'manual' )->getFullURL( $query ) ) . '">'
			. $this->msg( 'libresciencetools-manual-link' )->escaped() . '</a>'
		);
	}

	/**
	 * @param array<string,mixed> $data
	 * @return bool
	 */
	public function onSearchSubmit( array $data ) {
		// HTMLForm invokes a submit callback as ( $data, $form ); keep this
		// wrapper single-argument and run the shared body below (the
		// auto-search path calls runSearch() directly).
		return $this->runSearch( $data, true );
	}

	/**
	 * The search-submit body. `$addManualFallback = false` is the
	 * auto-search path (executeSearch renders the form + the token-prefilled
	 * manual link itself).
	 *
	 * @param array<string,mixed> $data
	 * @return bool|string
	 */
	protected function runSearch( array $data, bool $addManualFallback ) {
		$loginError = $this->loginRequiredError();
		if ( $loginError !== null ) {
			return $loginError;
		}
		try {
			$result = $this->search( $data );
		} catch ( \Throwable $e ) {
			return $this->msg( 'libresciencetools-extsearch-error', get_class( $e ) )->text();
		}

		foreach ( $result->warnings as $warning ) {
			$this->getOutput()->addHTML(
				\MediaWiki\Html\Html::warningBox( htmlspecialchars( $warning ), 'libresciencetools-warning' )
			);
		}

		// The token is generated even on zero hits: the search inputs are
		// stored under it so the manual form can autofill what the user
		// typed (issue #35) — the zero-hit page renders a manual link with
		// the token, the selection page's link carries it too.
		$token = \MWCryptRand::generateHex( 16 );
		$this->lastSearchToken = $token;
		// Store plain arrays (records are value objects; the session must be
		// serializable and the selection step must not depend on classes).
		$records = array_map(
			static fn ( $record ): array => json_decode( json_encode( $record ), true ),
			$result->records
		);
		$this->setTokenValue( $token, '', $records );
		$this->setTokenValue( $token, ':search', $data );

		if ( $result->records === [] ) {
			if ( $addManualFallback ) {
				$this->getOutput()->addHTML( $this->manualFallbackHtml( [ 'token' => $token ] ) );
			}
			return $this->msg( 'libresciencetools-extsearch-nohits' )->text();
		}

		$this->getOutput()->redirect( $this->stepTitle( $token )->getFullURL() );
		return true;
	}

	// ------------------------------------------------------------- step 2

	protected function executeSelection( string $token ): void {
		$records = $this->loadTokenRecords( $token );
		if ( $records === null ) {
			$this->showExpired();
			return;
		}

		$this->getOutput()->setPageTitle( $this->msg( 'libresciencetools-' . $this->kindKey() . '-select-title' )->text() );

		// Detailed candidate display (issue #12): provider, description,
		// year and the full identifier set — plain radio labels are not
		// enough for same-name disambiguation.
		$this->getOutput()->addHTML( $this->candidateDetailsHtml( $records ) );

		// NO class field here (issue follow-up): the selection step is about
		// the RECORD, the class is about how to classify it — that choice
		// belongs on the review step, where the harvested record's class
		// inference (defaultClassItemId) pre-selects a sensible default.
		$form = HTMLForm::factory( 'ooui', [
			'candidates' => [
				'type' => 'radio',
				'label-message' => 'libresciencetools-extselect-candidates',
				'options' => $this->candidateOptions( $records ),
				'default' => '0',
				'required' => true,
			],
		], $this->getContext() );

		$form->setTitle( $this->stepTitle( $token ) )
			->setSubmitTextMsg( 'libresciencetools-extselect-continue' )
			->setSubmitCallback( fn ( array $data ) => $this->onSelectSubmit( $data, $token, $records ) )
			->setSubmitID( 'wb-ext-add-create' )
			->setWrapperLegendMsg( 'libresciencetools-extselect-legend' );
		$this->showForm( $form );
		// Manual fallback on the SELECTION step too (issue #35): none of the
		// candidates is a good match — the link carries the token so the
		// manual form is prefilled with the search inputs.
		$this->getOutput()->addHTML( $this->manualFallbackHtml( [ 'token' => $token ] ) );
	}

	/**
	 * @param array<string,mixed> $data
	 * @param array<int,array<string,mixed>> $records
	 * @return bool|string
	 */
	public function onSelectSubmit( array $data, string $token, array $records ) {
		$index = (int)( $data['candidates'] ?? -1 );
		$record = $records[$index] ?? null;
		if ( $record === null || !is_array( $record ) ) {
			return $this->msg( 'libresciencetools-extselect-invalid' )->text();
		}

		// No class here (issue follow-up): the class is chosen on the REVIEW
		// step, where the harvested record pre-selects the inferred class —
		// the selection step only decides WHICH record to import.

		// Enrich now (harvest-on-pick) so the review step shows the full
		// record; the user can correct errors before anything is created.
		$records[$index] = $this->enrichRecord( $record );
		$this->setTokenValue( $token, '', $records );

		// Duplication guard (early warning — the user just picked a record
		// whose authority id / URL already exists locally). [Yes, that's
		// right] → the existing item; [No] → the review step continues.
		$duplicate = $this->findDuplicate( $records[$index] );
		if ( $duplicate !== null ) {
			$this->getOutput()->redirect(
				$this->stepTitle( $token . '/duplicate/' . $index . '/' . $duplicate['itemId'] )->getFullURL()
			);
			return true;
		}

		$this->getOutput()->redirect( $this->stepTitle( $token . '/review/' . $index )->getFullURL() );
		return true;
	}

	// ----------------------------------------------------- duplication guard

	/**
	 * Existing item the record would duplicate, or null (best-effort: a
	 * WDQS or term-store failure yields no duplicate — the guard never
	 * blocks creation). Signals: identical external ids / URLs first, then
	 * the fuzzy label within the flow's own class set.
	 *
	 * @param array<string,mixed> $record
	 * @return array{itemId:string,label:string,match:string}|null
	 */
	protected function findDuplicate( array $record ): ?array {
		try {
			return \LibreScienceTools\Spec\DuplicateChecker::find(
				$this->config,
				$record,
				trim( $this->primaryLabel( $record ) ),
				array_values( $this->classOptions() ),
				trim( (string)( $record['language'] ?? '' ) ) !== '' ? (string)$record['language'] : 'en'
			);
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * The shared duplicate-confirm page: "We think this item may be a
	 * duplicate of [[Item:Qxxx|label]]" + [Yes, that's right] (→ the
	 * existing item) + a No action. $yesTarget is the existing item URL;
	 * $noTarget is the continuation URL ([No] on the search-pick = the
	 * review step, a link; on the create gate = the create-anyway submit,
	 * a POST carrying the CSRF token).
	 */
	protected function executeDuplicateConfirm( string $itemId, string $label, string $match, string $noTarget, string $noMessage, bool $isPost ): void {
		$this->setHeaders();
		$this->getOutput()->setPageTitle( $this->msg( 'libresciencetools-duplicate-title' )->text() );
		$itemUrl = WikibaseRepo::getEntityTitleStoreLookup()->getTitleForId( new ItemId( $itemId ) )->getFullURL();
		// The label rides the parsed warning message as wikilink display
		// text — sanitize it like a page title (stripMarkup, the page-title
		// contract) so markup cannot leak through the [[Item:Q#|label]] link.
		$safeLabel = \LibreScienceTools\Spec\LabelSanitizer::stripMarkup( $label );
		$detail = $match === 'id'
			? $this->msg( 'libresciencetools-duplicate-match-id' )->text()
			: $this->msg( 'libresciencetools-duplicate-match-label' )->text();
		$noAction = $isPost
			? '<form method="post" action="' . htmlspecialchars( $noTarget ) . '">'
				. '<input type="hidden" name="wpEditToken" value="'
				. htmlspecialchars( $this->getContext()->getCsrfTokenSet()->getToken()->toString() ) . '">'
				. '<button type="submit" class="wb-duplicate-guard-no mw-ui-button">'
				. htmlspecialchars( $noMessage ) . '</button></form>'
			: '<a class="wb-duplicate-guard-no mw-ui-button" href="'
				. htmlspecialchars( $noTarget ) . '">'
				. htmlspecialchars( $noMessage ) . '</a>';
		$html = '<div class="wb-duplicate-guard">'
			. \MediaWiki\Html\Html::warningBox(
				'<p>' . $this->msg( 'libresciencetools-duplicate-warning', $safeLabel, $itemId )->parse() . '</p>'
				. '<p class="wb-duplicate-guard-detail">' . htmlspecialchars( $detail ) . '</p>'
				. '<p><a class="wb-duplicate-guard-yes mw-ui-button mw-ui-progressive" href="'
				. htmlspecialchars( $itemUrl ) . '">'
				. $this->msg( 'libresciencetools-duplicate-yes' )->escaped() . '</a></p>'
			)
			. $noAction
			. '</div>';
		$this->getOutput()->addHTML( $html );
	}

	/** /<token>/duplicate/<index>/<Qid> — search-pick early warning. */
	protected function executeDuplicatePick( string $token, int $index, string $qid ): void {
		$records = $this->loadTokenRecords( $token );
		$record = $records[$index] ?? null;
		if ( $record === null || !is_array( $record ) ) {
			$this->showExpired();
			return;
		}
		$label = (string)( $record['label'] ?? $this->primaryLabel( $record ) );
		$this->executeDuplicateConfirm(
			$qid,
			$label !== '' ? $label : $qid,
			'id',
			$this->stepTitle( $token . '/review/' . $index )->getFullURL(),
			$this->msg( 'libresciencetools-duplicate-no-continue' )->text(),
			false
		);
	}

	/** /<token>/duplicate/<Qid> — create-gate confirm; [No] creates anyway. */
	protected function executeDuplicateCreate( string $dupToken, string $qid ): void {
		$pending = $this->getTokenValue( $dupToken, ':pending' );
		if ( !is_array( $pending ) ) {
			$this->showExpired();
			return;
		}
		$dup = $pending['duplicate'] ?? null;
		if ( !is_array( $dup ) ) {
			$this->showExpired();
			return;
		}
		$this->executeDuplicateConfirm(
			$qid,
			(string)( $dup['label'] ?? $qid ),
			(string)( $dup['match'] ?? 'id' ),
			$this->stepTitle( $dupToken . '/duplicate/' . $qid )->getFullURL(),
			$this->msg( 'libresciencetools-duplicate-no-create' )->text(),
			true
		);
	}

	/**
	 * The create-gate "No, create it anyway" submit: re-runs the pending
	 * creation with forceCreate (skips the gate AND the silent label reuse).
	 *
	 * @return bool|string
	 */
	protected function onDuplicateCreateSubmit( string $dupToken, string $qid ): bool|string {
		// Write action — CSRF-gated like every other step of the flow.
		if ( !$this->getContext()->getCsrfTokenSet()
			->matchToken( (string)$this->getRequest()->getVal( 'wpEditToken' ) )
		) {
			$this->showExpired();
			return true;
		}
		$pending = $this->getTokenValue( $dupToken, ':pending' );
		if ( !is_array( $pending ) || !isset( $pending['record'], $pending['classItemId'] ) ) {
			$this->showExpired();
			return true;
		}
		$this->removeTokenValue( $dupToken, ':pending' );
		return $this->createItemAndRedirect(
			$pending['record'],
			(string)$pending['classItemId'],
			$dupToken,
			true
		);
	}

	// ------------------------------------------------------------- step 3

	protected function executeReview( string $token, int $index ): void {
		$records = $this->loadTokenRecords( $token );
		$record = $records[$index] ?? null;
		if ( $record === null ) {
			$this->showExpired();
			return;
		}

		$this->getOutput()->setPageTitle( $this->msg( 'libresciencetools-' . $this->kindKey() . '-review-title' )->text() );
		$fields = $this->applyRequestPrefill( $this->reviewFieldSpecs( $record ) + $this->classFieldSpec( $record ) + $this->additionalStatementsFieldSpec() );

		$form = HTMLForm::factory( 'ooui', $fields, $this->getContext() );
		$form->setTitle( $this->stepTitle( $token . '/review/' . $index ) )
			->setSubmitTextMsg( 'libresciencetools-extselect-create' )
			->setSubmitCallback( fn ( array $data ) => $this->onReviewSubmit( $data, $token, $index, $records ) )
			->setSubmitID( 'wb-ext-add-create' )
			->setWrapperLegendMsg( 'libresciencetools-review-legend' );
		$this->showForm( $form );
	}

	/**
	 * Applies the user's hand-edits to the harvested record, validates it,
	 * then either routes to the fetched-content review step (when the record
	 * carries page content — abstract/keywords/intro/plot/lyrics/…) or
	 * creates the item directly (issue #12 + follow-up).
	 *
	 * @param array<string,mixed> $data
	 * @param array<int,array<string,mixed>> $records
	 * @return bool|string
	 */
	public function onReviewSubmit( array $data, string $token, int $index, array $records ) {
		$record = $records[$index] ?? null;
		if ( $record === null || !is_array( $record ) ) {
			return $this->msg( 'libresciencetools-extselect-expired' )->text();
		}
		$classItemId = (string)( $data['class'] ?? ( $this->defaultClassItemId( $record ) ?? '' ) );
		if ( $classItemId === '' ) {
			return $this->msg( 'libresciencetools-extselect-classrequired' )->text();
		}

		// Fields present in the POST overwrite the record; absent fields keep
		// the harvested value.
		foreach ( $this->reviewFieldSpecs( $record ) as $name => $_ ) {
			if ( !array_key_exists( $name, $data ) ) {
				continue;
			}
			// Cloner fields (the law translations) submit an ARRAY; keep it
			// as-is (the "present-empty clears" contract needs the key).
			if ( is_array( $data[$name] ) ) {
				$record[$name] = $data[$name];
				continue;
			}
			$value = (string)$data[$name];
			$record[$name] = ( $name === 'issuedYear' && $value !== '' ) ? (int)$value : $value;
		}
		$record['additionalStatements'] = is_array( $data['additionalStatements'] ?? null )
			? $data['additionalStatements']
			: [];
		// Validate now so errors surface on the RECORD form, not on the
		// content step. Side effects (file uploads) are idempotent — the
		// final creation re-runs beforeCreate without duplicating them.
		$beforeError = $this->beforeCreate( $record );
		if ( $beforeError !== null ) {
			return $beforeError;
		}

		$records[$index] = $record;
		$this->setTokenValue( $token, '', $records );

		if ( $this->recordHasContent( $record ) ) {
			$this->getOutput()->redirect(
				$this->stepTitle( $token . '/review/' . $index . '/content' )->getFullURL()
			);
			return true;
		}
		return $this->createItemAndRedirect( $record, $classItemId, $token );
	}

	// ------------------------------------------------------------- content step
	// Fetched page content (abstract/keywords/intro/plot/lyrics/…) is
	// reviewed on its OWN step after the record review — the record form
	// stays about facts, the content form about prose. The step is skipped
	// entirely when nothing was fetched (no blank forms, no clutter).

	/**
	 * Editable content-field specs for the content review step: one
	 * MULTI-LINE textarea per fetched content key. The default has no
	 * content fields; subclasses declare their page-content keys (e.g.
	 * Special:AddSource per source class, Special:AddPerson biography).
	 *
	 * @param array<string,mixed> $record
	 * @return array<string,mixed> fieldname => descriptor
	 */
	protected function contentFieldSpecs( array $record ): array {
		return [];
	}

	/** @return string[] content field names (record keys) */
	protected function contentKeys(): array {
		return array_keys( $this->contentFieldSpecs( [] ) );
	}

	/** Whether the record carries any page content for the content step. */
	protected function recordHasContent( array $record ): bool {
		foreach ( $this->contentKeys() as $key ) {
			if ( !empty( $record[$key] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Overwrites the record's content fields from the content-step POST.
	 * Cleared fields become '' → the page section is omitted.
	 *
	 * @param array<string,mixed> $record
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>
	 */
	protected function applyContentFields( array $record, array $data ): array {
		foreach ( $this->contentFieldSpecs( $record ) as $name => $_ ) {
			if ( !array_key_exists( $name, $data ) ) {
				continue;
			}
			$value = is_array( $data[$name] ) ? '' : trim( (string)$data[$name] );
			$record[$name] = $value;
		}
		return $record;
	}

	/** The content-step page title (AddSource overrides it per class). */
	protected function contentStepTitle(): \Message {
		return $this->msg( 'libresciencetools-content-review-title' );
	}

	/** The content-step legend (AddSource overrides it per class). */
	protected function contentStepLegend(): \Message {
		return $this->msg( 'libresciencetools-content-review-legend' );
	}

	protected function executeContent( string $token, int $index ): void {
		$records = $this->loadTokenRecords( $token );
		$record = $records[$index] ?? null;
		if ( $record === null || !is_array( $record ) ) {
			$this->showExpired();
			return;
		}
		$this->getOutput()->setPageTitle( $this->contentStepTitle()->text() );
		$fields = $this->applyRequestPrefill( $this->contentFieldSpecs( $record ) + $this->classFieldSpec( $record ) );

		$form = HTMLForm::factory( 'ooui', $fields, $this->getContext() );
		$form->setTitle( $this->stepTitle( $token . '/review/' . $index . '/content' ) )
			->setSubmitTextMsg( 'libresciencetools-extselect-create' )
			->setSubmitCallback( fn ( array $data ) => $this->onContentSubmit( $data, $token, $index, $records ) )
			->setSubmitID( 'wb-ext-add-content' )
			->setWrapperLegendMsg( $this->contentStepLegend() );
		$this->showForm( $form );
	}

	/**
	 * @param array<string,mixed> $data
	 * @param array<int,array<string,mixed>> $records
	 * @return bool|string
	 */
	public function onContentSubmit( array $data, string $token, int $index, array $records ) {
		$record = $records[$index] ?? null;
		if ( $record === null || !is_array( $record ) ) {
			return $this->msg( 'libresciencetools-extselect-expired' )->text();
		}
		$record = $this->applyContentFields( $record, $data );
		$classItemId = (string)( $data['class'] ?? ( $this->defaultClassItemId( $record ) ?? '' ) );
		if ( $classItemId === '' ) {
			return $this->msg( 'libresciencetools-extselect-classrequired' )->text();
		}
		$beforeError = $this->beforeCreate( $record );
		if ( $beforeError !== null ) {
			return $beforeError;
		}
		return $this->createItemAndRedirect( $record, $classItemId, $token );
	}

	/**
	 * Shared creation tail: beforeCreate must already have run (each caller
	 * runs it exactly once), then the item is created and the user is
	 * redirected (classic page via afterCreate, or the item).
	 *
	 * @param array<string,mixed> $record
	 * @param bool $forceCreate true after the user explicitly confirmed a
	 *        duplicate warning ("No, create it anyway") — skips the
	 *        duplicate gate AND the silent exact-label reuse
	 * @return bool|string
	 */
	private function createItemAndRedirect( array $record, string $classItemId, string $token, bool $forceCreate = false ): bool|string {
		if ( trim( $this->primaryLabelWithSuffix( $record ) ) === '' ) {
			return $this->msg( 'libresciencetools-add-error-required' )->text();
		}
		// Duplication guard (final gate): an identical external id / URL or
		// a highly similar label routes to a confirm step — [Yes, that's
		// right] redirects to the existing item, [No, create it anyway]
		// re-enters here with $forceCreate. WDQS/term-store failures yield
		// no duplicate (the guard never blocks creation).
		if ( !$forceCreate ) {
			$duplicate = $this->findDuplicate( $record );
			if ( $duplicate !== null ) {
				$dupToken = \MWCryptRand::generateHex( 16 );
				$this->setTokenValue( $dupToken, ':pending', [
					'record' => $record,
					'classItemId' => $classItemId,
					'token' => $token,
					'duplicate' => $duplicate,
				] );
				$this->getOutput()->redirect(
					$this->stepTitle( $dupToken . '/duplicate/' . $duplicate['itemId'] )->getFullURL()
				);
				return true;
			}

			// Exact-label collision (the class-filtered duplicate guard
			// cannot see an unclassified item): warn with the three recovery
			// options instead of silently reusing the item and failing to
			// move its sitelink. A target page already owned by another item
			// stays with the existing duplicate/link-confirm flow.
			$collision = $this->findCollision( $record );
			if ( $collision !== null ) {
				$collisionToken = \MWCryptRand::generateHex( 16 );
				$this->setTokenValue( $collisionToken, ':pending', [
					'record' => $record,
					'classItemId' => $classItemId,
					'token' => $token,
					'collision' => $collision,
				] );
				$this->getOutput()->redirect(
					$this->stepTitle( $collisionToken . '/collision' )->getFullURL()
				);
				return true;
			}
		}
		try {
			$itemId = $this->createFromRecord( $record, $classItemId, $forceCreate );
		} catch ( \Throwable $e ) {
			return $this->msg( 'libresciencetools-extcreate-error', get_class( $e ), $e->getMessage() )->text();
		}

		$this->removeTokenValue( $token );
		$this->removeTokenValue( $token, ':class' );
		$target = $this->afterCreate( $itemId, $record );
		// "Add more": land on the reopened form (with the success popup)
		// instead of the classic page — but never hide the unusable-page-title
		// warning (the item exists and the user must see it).
		if ( $this->consumeAddMoreRequest() && $this->pageTitleWarning === null ) {
			$addMoreTarget = $this->addMoreTarget( $itemId, $record, $target );
			if ( $addMoreTarget !== null ) {
				$this->getOutput()->redirect( $addMoreTarget );
				return true;
			}
		}
		if ( $target !== null ) {
			$this->getOutput()->redirect( $target );
			return true;
		}
		if ( $this->pageTitleWarning !== null ) {
			// The class declares a classic page but it could not be created
			// (unusable page title). The item EXISTS — never lose it behind
			// a silent redirect: show the notice + a link to the item.
			$this->getOutput()->addHTML(
				\MediaWiki\Html\Html::warningBox( $this->pageTitleWarning )
				. '<p><a class="mw-embeddable-content-item-link" href="'
				. htmlspecialchars(
					WikibaseRepo::getEntityTitleStoreLookup()->getTitleForId( new ItemId( $itemId ) )->getFullURL()
				)
				. '">' . $this->msg( 'libresciencetools-page-title-warning-goto' )->escaped() . '</a></p>'
			);
			return true;
		}
		$this->redirectToItem( $itemId );
		return true;
	}

	// ------------------------------------------------------------- collision
	// The exact-label collision the class-filtered duplicate guard cannot
	// see (an UNCLASSIFIED item — the AddCollective Q2655 report): the item
	// exists, so create-or-skip would reuse it silently, but its existing
	// sitelink points at another page and the new classic page would be left
	// unlinked. The warning offers three explicit recoveries instead.

	/**
	 * The record's primary label plus the duplicate suffix (when set).
	 *
	 * @param array<string,mixed> $record
	 */
	protected function primaryLabelWithSuffix( array $record ): string {
		return $this->labelWithDuplicateSuffix(
			$record,
			(string)( $record['labelSuffix'] ?? '' )
		);
	}

	/**
	 * The label with a given duplicate suffix. The default appends it; the
	 * AddSource override inserts it before the " (Book)" class suffix.
	 *
	 * @param array<string,mixed> $record
	 */
	protected function labelWithDuplicateSuffix( array $record, string $suffix ): string {
		$label = $this->primaryLabel( $record );
		return $suffix !== '' ? $label . $suffix : $label;
	}

	/** The term language the create-or-skip lookup uses. */
	protected function collisionLabelLanguage( array $record ): string {
		return 'en';
	}

	/** The term language the reused item's label is written under. */
	protected function reuseLabelLanguage( array $record ): string {
		return (string)( $record['labelLanguage'] ?? 'en' );
	}

	/**
	 * The exact-label collision for this record, or null.
	 *
	 * @param array<string,mixed> $record
	 * @return array<string,mixed>|null
	 */
	protected function findCollision( array $record ): ?array {
		return CollisionFinder::find(
			$this->primaryLabelWithSuffix( $record ),
			$this->collisionLabelLanguage( $record ),
			$this->pageTitleForRecord( $record )
		);
	}

	/**
	 * The next free duplicate suffix (` (2)`, ` (3)`, …) for this record.
	 * The default appends it to the primary label; AddSource inserts it
	 * before its class-disambiguation suffix.
	 *
	 * @param array<string,mixed> $record
	 */
	protected function nextDuplicateSuffix( array $record ): string {
		$base = $this->primaryLabel( $record );
		$language = $this->reuseLabelLanguage( $record );
		$namespace = $this->pageNamespaceForRecord( $record );
		return LabelSuffix::nextSuffix(
			$base,
			function ( string $suffix ) use ( $base, $language, $namespace ): bool {
				$label = $base . $suffix;
				if ( ItemLabelLookup::findIdByLabel( $label, $language ) !== null ) {
					return true;
				}
				$title = $namespace !== null ? PageTitle::fromLabel( $label, $namespace ) : null;
				return $title !== null && $title->exists();
			}
		);
	}

	/**
	 * Applies the new record to an existing item through the same flow the
	 * create path uses. Default: the semantic-entity flow; AddSource
	 * overrides with its own service.
	 *
	 * @param array<string,mixed> $record
	 */
	protected function applyFlowUpdate( Item $item, array $record, string $classItemId ): void {
		$flowKind = $this->semanticFlowKindKey();
		if ( $flowKind === null ) {
			return;
		}
		$flowRecord = $this->semanticFlowRecord(
			$flowKind,
			$this->withChosenClass( $record, $classItemId )
		);
		$error = $this->semanticFlow()->prepare( $flowKind, $flowRecord, false );
		if ( $error !== null ) {
			throw new \RuntimeException( $error );
		}
		$this->semanticFlow()->applyUpdate( $flowKind, $item, $flowRecord );
	}

	/**
	 * Reuses the existing item: applies the record, moves its `wikibase`
	 * sitelink to the new page, and saves. The old page keeps existing but
	 * becomes unlinked.
	 *
	 * @param array<string,mixed> $record
	 */
	protected function reuseExistingItem( string $itemId, array $record, string $classItemId ): void {
		$item = WikibaseRepo::getEntityLookup()->getEntity( new ItemId( $itemId ) );
		if ( !$item instanceof Item ) {
			throw new \RuntimeException( "The existing item {$itemId} could not be loaded." );
		}
		$this->applyFlowUpdate( $item, $record, $classItemId );
		// The Add* label conventions (generated name, class suffix) live on
		// the form; set the label explicitly after the flow update.
		$label = $this->primaryLabelWithSuffix( $record );
		if ( $label !== '' ) {
			$item->setLabel( $this->reuseLabelLanguage( $record ), $label );
		}
		$title = $this->pageTitleForRecord( $record );
		if ( $title !== null ) {
			$item->getSiteLinkList()->setNewSiteLink( 'wikibase', $title->getPrefixedText() );
		}
		WikibaseRepo::getEntityStore()->saveEntity(
			$item,
			$this->msg( 'libresciencetools-collision-reuse-summary', $label )->inContentLanguage()->text(),
			$this->getUser(),
			EDIT_UPDATE
		);
		if ( $title !== null ) {
			WikibaseRepo::getStore()->newSiteLinkStore()->saveLinksOfItem( $item );
		}
	}

	/** The shared collision warning + three recovery forms. */
	protected function executeCollision( string $token ): void {
		$pending = $this->getTokenValue( $token, ':pending' );
		if ( !is_array( $pending ) || !isset( $pending['record'], $pending['collision'] ) ) {
			$this->showExpired();
			return;
		}
		$record = $pending['record'];
		$collision = $pending['collision'];
		if ( !is_array( $record ) || !is_array( $collision ) ) {
			$this->showExpired();
			return;
		}
		$this->setHeaders();
		$this->getOutput()->setPageTitle( $this->msg( 'libresciencetools-collision-title' )->text() );
		$itemId = (string)( $collision['itemId'] ?? '' );
		$label = (string)( $collision['label'] ?? $itemId );
		$currentSitelink = isset( $collision['currentSitelink'] ) && $collision['currentSitelink'] !== null
			? (string)$collision['currentSitelink']
			: null;
		$targetTitle = isset( $collision['targetTitle'] ) && $collision['targetTitle'] !== null
			? (string)$collision['targetTitle']
			: null;
		$suffix = $this->nextDuplicateSuffix( $record );
		$duplicateLabel = $this->labelWithDuplicateSuffix( $record, $suffix );
		$csrf = $this->getContext()->getCsrfTokenSet()->getToken()->toString();
		$actionUrl = $this->stepTitle( $token . '/collision' )->getFullURL();

		$body = '<p>' . $this->msg(
			'libresciencetools-collision-body',
			LabelSanitizer::stripMarkup( $label ),
			$itemId
		)->parse() . '</p>';
		$body .= $currentSitelink !== null
			? '<p>' . $this->msg( 'libresciencetools-collision-current', $currentSitelink )->parse() . '</p>'
			: '<p>' . $this->msg( 'libresciencetools-collision-no-sitelink' )->parse() . '</p>';
		if ( $targetTitle !== null ) {
			$body .= '<p>' . $this->msg( 'libresciencetools-collision-target', $targetTitle )->parse() . '</p>';
		}

		$form = function ( string $action, string $messageKey, string $class, array $params = [] ) use ( $actionUrl, $csrf ): string {
			return '<form method="post" action="' . htmlspecialchars( $actionUrl ) . '">'
				. '<input type="hidden" name="wpEditToken" value="' . htmlspecialchars( $csrf ) . '">'
				. '<input type="hidden" name="collisionAction" value="' . htmlspecialchars( $action ) . '">'
				. '<button type="submit" class="mw-ui-button ' . $class . '">'
				. $this->msg( $messageKey, ...$params )->escaped() . '</button></form>';
		};
		$forms = '<div class="wb-collision-actions">'
			. $form(
				'reuse',
				$targetTitle === null
					? 'libresciencetools-collision-reuse-nopage'
					: 'libresciencetools-collision-reuse',
				'mw-ui-progressive'
			)
			. $form(
				'delete',
				'libresciencetools-collision-delete',
				'wb-collision-delete',
				[ $itemId ]
			)
			. $form(
				'duplicate',
				'libresciencetools-collision-duplicate',
				'',
				[ $duplicateLabel ]
			)
			. '</div>';
		$this->getOutput()->addHTML(
			\MediaWiki\Html\Html::warningBox( $body ) . $forms
		);
	}

	/** POST handler for the three collision actions (CSRF-gated). */
	protected function onCollisionSubmit( string $token ): bool|string {
		if ( !$this->getContext()->getCsrfTokenSet()
			->matchToken( (string)$this->getRequest()->getVal( 'wpEditToken' ) )
		) {
			$this->showExpired();
			return true;
		}
		$pending = $this->getTokenValue( $token, ':pending' );
		if ( !is_array( $pending ) || !isset( $pending['record'], $pending['classItemId'], $pending['collision'] ) ) {
			$this->showExpired();
			return true;
		}
		$record = $pending['record'];
		$classItemId = (string)$pending['classItemId'];
		$collision = $pending['collision'];
		$sourceToken = (string)( $pending['token'] ?? '' );
		if ( !is_array( $record ) || !is_array( $collision ) ) {
			$this->showExpired();
			return true;
		}
		$action = (string)$this->getRequest()->getVal( 'collisionAction', '' );
		$itemId = (string)( $collision['itemId'] ?? '' );

		if ( $action === 'reuse' ) {
			try {
				$this->reuseExistingItem( $itemId, $record, $classItemId );
			} catch ( \Throwable $e ) {
				return $this->collisionError( $e->getMessage() );
			}
			$this->removeTokenValue( $token, ':pending' );
			$this->removeTokenValue( $sourceToken );
			$title = $this->pageTitleForRecord( $record );
			if ( $title === null ) {
				$this->redirectToItem( $itemId );
				return true;
			}
			if ( !$title->exists() ) {
				$label = $this->primaryLabelWithSuffix( $record );
				if ( !$this->createClassicPage( $title, $record, $label ) ) {
					return $this->collisionError( $this->msg( 'libresciencetools-collision-page-failed' )->text() );
				}
			} else {
				$this->purgeTitle( $title );
			}
			$this->getOutput()->redirect( $this->stepTitle( 'complete/' . $itemId )->getFullURL() );
			return true;
		}

		if ( $action === 'delete' ) {
			if ( !$this->getUser()->isAllowed( 'delete' ) ) {
				return $this->collisionError( $this->msg( 'libresciencetools-collision-delete-forbidden' )->text() );
			}
			try {
				WikibaseRepo::getEntityStore()->deleteEntity(
					new ItemId( $itemId ),
					$this->msg( 'libresciencetools-collision-delete-reason', $itemId )->inContentLanguage()->text(),
					$this->getUser()
				);
			} catch ( \Throwable $e ) {
				return $this->collisionError( $e->getMessage() );
			}
			$this->removeTokenValue( $token, ':pending' );
			$this->removeTokenValue( $sourceToken );
			return $this->createItemAndRedirect( $record, $classItemId, $sourceToken, true );
		}

		if ( $action === 'duplicate' ) {
			$record['labelSuffix'] = $this->nextDuplicateSuffix( $record );
			$this->removeTokenValue( $token, ':pending' );
			$this->removeTokenValue( $sourceToken );
			return $this->createItemAndRedirect( $record, $classItemId, $sourceToken, true );
		}

		$this->showExpired();
		return true;
	}

	/** Render a collision-step error and stop (never redirect silently). */
	private function collisionError( string $message ): bool {
		$this->getOutput()->addHTML(
			\MediaWiki\Html\Html::errorBox( htmlspecialchars( $message ) )
		);
		return true;
	}

	/** Purge a page after its sitelink changed (page_props re-parse). */
	private function purgeTitle( Title $title ): void {
		try {
			\MediaWiki\MediaWikiServices::getInstance()
				->getWikiPageFactory()->newFromTitle( $title )->doPurge();
		} catch ( \Throwable $e ) {
			// Best-effort: the next edit/view re-parses anyway.
		}
	}

	// ------------------------------------------------------------- "Add more"

	/**
	 * Extra submit buttons for the manual form. Default none; a class that
	 * supports "Add more" (the AddSource `law` class) returns a second
	 * `submit` field. The button submits the same form; onManualSubmit
	 * detects the `wpaddMore` request value.
	 *
	 * @return array<string,mixed> fieldname => descriptor
	 */
	protected function manualExtraSubmits(): array {
		return [];
	}

	/**
	 * The step (subpage) the "Add more" return trip reopens, or null when the
	 * class does not support it. The AddSource `law` class returns 'manual'.
	 */
	protected function addMoreReturnStep(): ?string {
		return null;
	}

	/**
	 * Record fields carried over between "Add more" submissions (e.g. the
	 * law's parent legislation). The label/payload reset.
	 *
	 * @return string[]
	 */
	protected function addMoreCarryFields(): array {
		return [];
	}

	/** Records the "Add more" intent for this creation (session flag). */
	private function noteAddMoreRequest(): void {
		if ( $this->addMoreReturnStep() !== null
			&& $this->getRequest()->getVal( 'wpaddMore' ) !== null
		) {
			$this->getRequest()->getSession()->set( self::SESSION_PREFIX . 'addmore', '1' );
		}
	}

	/**
	 * Whether an "Add more" creation is pending, clearing the flag (consumed
	 * once per creation, so a later ordinary submission is unaffected). The
	 * session flag survives the duplication-guard confirm round-trip.
	 */
	private function consumeAddMoreRequest(): bool {
		$session = $this->getRequest()->getSession();
		if ( $session->get( self::SESSION_PREFIX . 'addmore' ) !== '1' ) {
			return false;
		}
		$session->remove( self::SESSION_PREFIX . 'addmore' );
		return true;
	}

	/**
	 * The redirect target for an "Add more" creation: the reopened form with
	 * ?addmore=1&created=<Qid> + the carried fields. When the classic page was
	 * created this request, $completeTarget is the complete/<id> finalize URL
	 * — the addmore params ride it and executeComplete() lands on the form
	 * (the page's wikibase_item property must still be finalized).
	 *
	 * @param array<string,mixed> $record
	 */
	private function addMoreTarget( string $itemId, array $record, ?string $completeTarget ): ?string {
		$step = $this->addMoreReturnStep();
		if ( $step === null ) {
			return null;
		}
		$params = [ 'addmore' => '1', 'created' => $itemId ] + $this->addMoreCarryParams( $record );
		if ( $completeTarget !== null ) {
			return wfAppendQuery( $completeTarget, $params );
		}
		return $this->stepTitle( $step )->getFullURL( $params );
	}

	/**
	 * The reopened form URL from the current request's carried params (the
	 * executeComplete landing).
	 */
	private function addMoreFormUrl( string $itemId ): string {
		$params = [ 'addmore' => '1', 'created' => $itemId ];
		foreach ( $this->addMoreCarryFields() as $name ) {
			$value = trim( (string)$this->getRequest()->getVal( $name, '' ) );
			if ( $value !== '' ) {
				$params[$name] = $value;
			}
		}
		return $this->stepTitle( $this->addMoreReturnStep() ?? '' )->getFullURL( $params );
	}

	/** @param array<string,mixed> $record @return array<string,string> */
	private function addMoreCarryParams( array $record ): array {
		$params = [];
		foreach ( $this->addMoreCarryFields() as $name ) {
			$value = trim( (string)( $record[$name] ?? '' ) );
			if ( $value !== '' ) {
				$params[$name] = $value;
			}
		}
		return $params;
	}

	/**
	 * The success popup on the "Add more" return trip (?created=<Qid>): wires
	 * wbJustAddedItem + the item's Update URL and loads resources/addmore.js
	 * (the just-added item's preview + the entity actions), matching the
	 * content pages' "Add more".
	 */
	private function maybeWireAddMorePopup(): void {
		$created = trim( (string)$this->getRequest()->getVal( 'created', '' ) );
		if ( $created === '' ) {
			return;
		}
		try {
			$id = WikibaseRepo::getEntityIdParser()->parse( $created );
		} catch ( \Throwable $e ) {
			return;
		}
		if ( !$id instanceof ItemId ) {
			return;
		}
		$this->getOutput()->addJsConfigVars( 'wbJustAddedItem', $id->getSerialization() );
		$editUrl = $this->addMoreEditUrl( $id->getSerialization() );
		if ( $editUrl !== null ) {
			$this->getOutput()->addJsConfigVars( 'wbJustAddedEditUrl', $editUrl );
			$this->getOutput()->addJsConfigVars( 'wbJustAddedEditLabel', $this->addMoreEditLabelKey() );
		}
		if ( $this->addMoreInternalCitation( $id->getSerialization() ) ) {
			// A source-class item also offers "Copy internal citation"
			// (the Source: page action) in the popup.
			$this->getOutput()->addJsConfigVars( 'wbJustAddedInternalCitation', true );
		}
		$this->getOutput()->addModules( 'ext.libreScienceTools.addmore' );
	}

	/**
	 * The Update* page URL for the just-added item (the popup's primary
	 * button), or null when the class has no Update page. The AddSource law
	 * class returns Special:UpdateSource/<Qid>.
	 */
	protected function addMoreEditUrl( string $itemId ): ?string {
		return null;
	}

	/** i18n key of the popup's primary-button label. */
	protected function addMoreEditLabelKey(): string {
		return 'libresciencetools-update-content-button';
	}

	/**
	 * Whether the popup should offer "Copy internal citation" for the
	 * just-added item (a source-class action). Default no; the AddSource
	 * override returns true for its source classes.
	 */
	protected function addMoreInternalCitation( string $itemId ): bool {
		return false;
	}

	/**
	 * The URL the Update* form (opened from the "Add more" popup) returns to
	 * on submit/cancel: the reopened Add* form with the parent carried, so
	 * the contributor can keep adding after correcting. Null when the item's
	 * class does not support "Add more" (the default; SpecialAddSource
	 * overrides it for `law`).
	 *
	 * @param array<string,string> $carry parent/field values for the URL
	 */
	protected function updateAddMoreReturnUrl( array $carry = [] ): ?string {
		return null;
	}

	// ------------------------------------------------------------- manual

	protected function executeManual(): void {
		$this->getOutput()->setPageTitle( $this->msg( 'libresciencetools-' . $this->kindKey() . '-manual-title' )->text() );
		// Search autofill (issue #35): when the manual step is reached from a
		// search (selection page / zero-hit link carries ?token=), the search
		// inputs prefill the manual fields — the user corrects instead of
		// retyping.
		$record = $this->manualAutofillRecord();
		// "Add more" return trip: the carried fields (?parent=…) prefill the
		// reopened form for the next item (the label/payload reset).
		if ( $this->getRequest()->getVal( 'addmore' ) === '1' ) {
			foreach ( $this->addMoreCarryFields() as $name ) {
				$value = trim( (string)$this->getRequest()->getVal( $name, '' ) );
				if ( $value !== '' ) {
					$record[$name] = $value;
				}
			}
		}
		$fields = $this->applyRequestPrefill(
			$this->reviewFieldSpecs( $record )
			+ $this->classFieldSpec( $record )
			+ $this->manualExtraSubmits()
			+ $this->additionalStatementsFieldSpec()
		);

		$form = HTMLForm::factory( 'ooui', $fields, $this->getContext() );
		$form->setTitle( $this->stepTitle( 'manual' ) )
			->setSubmitTextMsg( 'libresciencetools-extselect-create' )
			->setSubmitCallback( [ $this, 'onManualSubmit' ] )
			->setSubmitID( 'wb-ext-add-manual' )
			->setWrapperLegendMsg( $this->manualLegendMessage() );
		$this->showForm( $form );
		$this->maybeWireAddMorePopup();
	}

	/**
	 * Manual-form legend. The default is "Create the item manually"; when
	 * the form is prefilled from FETCHED source data (the website/webpage
	 * URL-first flow — the session carries :urlmeta), the action is
	 * VERIFYING fetched content, not entering an item from blank, so the
	 * idempotent "Item details" is shown instead.
	 */
	protected function manualLegendMessage(): string {
		return $this->manualUrlMeta() !== []
			? 'libresciencetools-manual-legend-fetched'
			: 'libresciencetools-manual-legend';
	}

	/**
	 * Autofill record for the manual form: the search inputs stored under
	 * the token (see onSearchSubmit) mapped onto the manual fields, or — for
	 * the website/webpage URL-first flow — the metadata fetched from the
	 * entered URL (see SpecialAddSource::onUrlEntrySubmit). Empty when the
	 * manual step was reached directly (no token).
	 *
	 * @return array<string,mixed>
	 */
	protected function manualAutofillRecord(): array {
		$token = $this->getRequest()->getVal( 'token' );
		if ( $token === null || $token === '' ) {
			return [];
		}
		$search = $this->getTokenValue( $token, ':search' );
		if ( is_array( $search ) ) {
			return $this->autofillRecord( $search );
		}
		$urlMeta = $this->getTokenValue( $token, ':urlmeta' );
		return is_array( $urlMeta ) ? $this->autofillRecord( $urlMeta ) : [];
	}

	/**
	 * URL-fetched metadata stored under the session token (the
	 * website/webpage URL-first flow), or [] when absent.
	 *
	 * @return array<string,mixed>
	 */
	protected function manualUrlMeta(): array {
		$token = $this->getRequest()->getVal( 'token' );
		if ( $token === null || $token === '' ) {
			return [];
		}
		$urlMeta = $this->getTokenValue( $token, ':urlmeta' );
		return is_array( $urlMeta ) ? $urlMeta : [];
	}

	/**
	 * Maps the search-step inputs onto the manual review fields. The default
	 * passes through keys shared by both (same field name); subclasses map
	 * differently-named fields (AddSource author→authors, AddPerson
	 * name→given/family via NameSplitter, AddSoftware/AddCollective
	 * name→label).
	 *
	 * @param array<string,mixed> $search
	 * @return array<string,mixed>
	 */
	protected function autofillRecord( array $search ): array {
		$out = [];
		$manualFields = array_keys( $this->reviewFieldSpecs( [] ) );
		foreach ( $search as $key => $value ) {
			if ( is_string( $value ) && in_array( $key, $manualFields, true ) ) {
				$out[$key] = $value;
			}
		}
		return $out;
	}

	/**
	 * Creates the item from blank (no external record): no import reference.
	 * When the record carries page content (e.g. the website/webpage
	 * URL-first flow's fetched intro/keywords), routes through the content
	 * review step first.
	 *
	 * @param array<string,mixed> $data
	 * @return bool|string
	 */
	public function onManualSubmit( array $data ) {
		$loginError = $this->loginRequiredError();
		if ( $loginError !== null ) {
			return $loginError;
		}
		// "Add more": remember the intent for this creation (a session flag, so
		// it survives the duplication-guard confirm round-trip too). Consumed
		// by createItemAndRedirect once the item is created.
		$this->noteAddMoreRequest();
		$classItemId = (string)( $data['class'] ?? '' );
		if ( $classItemId === '' ) {
			return $this->msg( 'libresciencetools-extselect-classrequired' )->text();
		}
		$record = [];
		foreach ( $this->manualFieldSpecs() as $name => $_ ) {
			if ( !array_key_exists( $name, $data ) ) {
				continue;
			}
			// Cloner fields (the law translations) submit an ARRAY; keep it
			// as-is (an empty list is meaningful: "no translations").
			if ( is_array( $data[$name] ) ) {
				$record[$name] = $data[$name];
				continue;
			}
			$value = trim( (string)$data[$name] );
			if ( $value === '' ) {
				continue;
			}
			$record[$name] = ( $name === 'issuedYear' ) ? (int)$value : $value;
		}
		$record['additionalStatements'] = is_array( $data['additionalStatements'] ?? null )
			? $data['additionalStatements']
			: [];
		// URL-first flow content (website/webpage): the fetched intro and
		// keywords ride along for the content review step.
		$urlMeta = $this->manualUrlMeta();
		foreach ( $this->contentKeys() as $key ) {
			if ( empty( $record[$key] ) && !empty( $urlMeta[$key] ) ) {
				$record[$key] = (string)$urlMeta[$key];
				$record['contentSources'][$key] = 'site';
			}
		}
		$beforeError = $this->beforeCreate( $record );
		if ( $beforeError !== null ) {
			return $beforeError;
		}
		if ( $this->recordHasContent( $record ) ) {
			$token = \MWCryptRand::generateHex( 16 );
			$this->setTokenValue( $token, '', [ $record ] );
			$this->setTokenValue( $token, ':class', $classItemId );
			$this->getOutput()->redirect(
				$this->stepTitle( 'manual/content' )->getFullURL( [ 'token' => $token ] )
			);
			return true;
		}
		return $this->createItemAndRedirect( $record, $classItemId, '' );
	}

	/**
	 * Content review step for the manual path (/manual/content?token=): the
	 * record assembled by onManualSubmit (stored under the token) is edited
	 * field by field before creation.
	 */
	protected function executeManualContent(): void {
		$token = $this->getRequest()->getVal( 'token' );
		$records = $this->loadTokenRecords( $token );
		$record = $records[0] ?? null;
		if ( $record === null || !is_array( $record ) ) {
			$this->showExpired();
			return;
		}
		$this->getOutput()->setPageTitle( $this->contentStepTitle()->text() );
		$fields = $this->applyRequestPrefill( $this->contentFieldSpecs( $record ) + $this->classFieldSpec( $record ) );

		$form = HTMLForm::factory( 'ooui', $fields, $this->getContext() );
		// The token lives in the QUERY (the manual path is /manual/content,
		// unlike the review path where it is in the subpage) — set the form
		// action so the POST keeps it.
		$form->setAction( $this->stepTitle( 'manual/content' )->getFullURL( [ 'token' => $token ] ) )
			->setSubmitTextMsg( 'libresciencetools-extselect-create' )
			->setSubmitCallback( [ $this, 'onManualContentSubmit' ] )
			->setSubmitID( 'wb-ext-add-content' )
			->setWrapperLegendMsg( $this->contentStepLegend() );
		$this->showForm( $form );
	}

	/**
	 * @param array<string,mixed> $data
	 * @return bool|string
	 */
	public function onManualContentSubmit( array $data ) {
		$token = $this->getRequest()->getVal( 'token' );
		$records = $this->loadTokenRecords( $token );
		$record = $records[0] ?? null;
		if ( $record === null || !is_array( $record ) ) {
			return $this->msg( 'libresciencetools-extselect-expired' )->text();
		}
		$record = $this->applyContentFields( $record, $data );
		$classItemId = (string)( $data['class'] ?? '' );
		if ( $classItemId === '' ) {
			$classItemId = (string)$this->getTokenValue( $token, ':class' );
		}
		if ( $classItemId === '' ) {
			return $this->msg( 'libresciencetools-extselect-classrequired' )->text();
		}
		$beforeError = $this->beforeCreate( $record );
		if ( $beforeError !== null ) {
			return $beforeError;
		}
		return $this->createItemAndRedirect( $record, $classItemId, $token );
	}

	/**
	 * Runs after the record is assembled from the form, before the item is
	 * created (review AND manual paths). Subclasses may upload files or
	 * validate cross-field constraints by mutating $record (e.g.
	 * Special:AddSoftware's logo upload writes $record['logoFileTitle']).
	 * Returning a non-null string ABORTS the creation and shows it as a
	 * form error — a failure to honour a field the user filled in must never
	 * be silently swallowed.
	 *
	 * @param array<string,mixed> $record
	 * @return string|null error message, or null to proceed
	 */
	protected function beforeCreate( array &$record ): ?string {
		return null;
	}

	/**
	 * Statement specs for the created item, built from the (harvested or
	 * hand-edited) record. The default writes the authority external ids +
	 * the citation-metadata facts; subclasses with kind-specific statements
	 * (AddSoftware's URL/entity facts, AddSource's duration/authors/part-of)
	 * override and extend.
	 *
	 * A spec value is normally a single DataValue (one statement); a value
	 * given as an ARRAY of DataValue writes one statement per element.
	 *
	 * @param array<string,mixed> $record
	 * @return array<string,\Wikibase\DataModel\DataValue|\Wikibase\DataModel\DataValue[]>
	 */
	protected function statementSpecs( array $record ): array {
		return $this->externalIdStatements( $record ) + $this->citationMetadataStatements( $record );
	}

	/**
	 * Creates (or reuses) the local item for the selected record.
	 * Returns the item id.
	 *
	 * @param bool $forceCreate skip the silent exact-label reuse (the user
	 *        confirmed a duplicate warning and wants a second item)
	 */
	protected function createFromRecord( array $record, string $classItemId, bool $forceCreate = false ): string {
		$record = $this->enrichRecord( $record );
		$commitError = $this->commitRecord( $record, $classItemId );
		if ( $commitError !== null ) {
			throw new \RuntimeException( $commitError );
		}
		$flowKind = $this->semanticFlowKindKey();
		if ( $flowKind !== null ) {
			return $this->createViaSemanticFlow(
				$flowKind,
				$this->withChosenClass( $record, $classItemId ),
				$forceCreate
			);
		}
		return $this->createOrSkipItem(
			$this->primaryLabel( $record ),
			$classItemId,
			$this->statementSpecs( $record ),
			$record,
			$forceCreate
		);
	}

	/**
	 * Injects the class chosen on the review/manual form into a record
	 * heading for the shared semantic flow. The legacy createOrSkipItem path
	 * receives $classItemId separately; the semantic-flow path takes the
	 * class as a record field (kind-specific), so kinds whose class is
	 * user-selectable (collective) override this. Must preserve $record when
	 * there is nothing to inject.
	 *
	 * @param array<string,mixed> $record
	 * @return array<string,mixed>
	 */
	protected function withChosenClass( array $record, string $classItemId ): array {
		return $record;
	}

	/**
	 * Post-validation, pre-create commit hook: subclasses may create the
	 * Person items decided by a person-name panel (the group-of-humans
	 * members) now that the duplicate guard has passed. Returns an error
	 * string to abort, or null.
	 *
	 * @param array<string,mixed> $record
	 */
	protected function commitRecord( array &$record, string $classItemId = '' ): ?string {
		return null;
	}

	/**
	 * The kind key of the shared SemanticEntityFlowService when this form
	 * delegates its creation there (person/software/collective/
	 * fictional-character), or null for the legacy path. The delegation
	 * keeps statement building, label derivation and the item save in one
	 * place — the action=addsemanticentity contract.
	 */
	protected function semanticFlowKindKey(): ?string {
		return null;
	}

	/**
	 * Delegates creation to the shared SemanticEntityFlowService: the record
	 * is adapted (semanticFlowRecord), validated (the form's own validation
	 * already ran — this is the safety net), deduplicated by label, built
	 * with the service, and saved once with the import reference attached to
	 * every statement but the instance-of one.
	 *
	 * @param array<string,mixed> $record
	 * @param bool $forceCreate skip the silent exact-label reuse (the user
	 *        confirmed a duplicate warning and wants a second item)
	 */
	private function createViaSemanticFlow( string $kind, array $record, bool $forceCreate = false ): string {
		$flowRecord = $this->semanticFlowRecord( $kind, $record );
		$error = $this->semanticFlow()->prepare( $kind, $flowRecord, true );
		if ( $error !== null ) {
			// The form's own validation should have caught this; surface it
			// as a form error via createItemAndRedirect's catch.
			throw new \RuntimeException( $error );
		}
		$label = $this->semanticFlow()->labelFor( $kind, $flowRecord );
		$labelSuffix = (string)( $record['labelSuffix'] ?? '' );
		$labelWithSuffix = $labelSuffix !== '' ? $label . $labelSuffix : $label;

		if ( !$forceCreate ) {
			$existing = $this->findItemIdByLabel( $labelWithSuffix );
			if ( $existing !== null ) {
				return $existing;
			}
		}

		$item = $this->semanticFlow()->buildItem( $kind, $flowRecord );
		if ( $labelSuffix !== '' ) {
			$item->setLabel(
				\LibreScienceTools\Flow\SemanticEntityFlowService::termLanguage( $flowRecord ),
				$labelWithSuffix
			);
		}
		$referenceSnaks = $this->importReferenceSnaks( $record );
		if ( $referenceSnaks !== null ) {
			foreach ( $item->getStatements() as $statement ) {
				if ( $statement->getPropertyId()->getSerialization() !== $this->config->instanceOfPropertyId() ) {
					$statement->addNewReference( ...$referenceSnaks );
				}
			}
		}

		$store = WikibaseRepo::getEntityStore();
		$store->saveEntity(
			$item,
			$this->msg( 'libresciencetools-extcreate-edit-summary', $labelWithSuffix )->inContentLanguage()->text(),
			$this->getUser(),
			EDIT_NEW
		);
		// The first save assigns the item id; statements must carry GUIDs or
		// the entity page renders them as empty edit-mode rows for logged-in
		// users (the client matches statements to the DOM by GUID).
		\LibreScienceTools\Flow\StatementGuidAssigner::ensureGuids( $item, new GuidGenerator() );
		$store->saveEntity(
			$item,
			$this->msg( 'libresciencetools-extcreate-edit-summary', $labelWithSuffix )->inContentLanguage()->text(),
			$this->getUser(),
			EDIT_UPDATE
		);
		return $item->getId()->getSerialization();
	}

	/**
	 * The form record → the shared service vocabulary, kind by kind.
	 * Subclasses map their browser field names onto the API contract
	 * (sourceRepository → sourceCodeRepository, appearsIn → presentInWork,
	 * …) and resolve browser-only values (the portrait/logo file title →
	 * its URL).
	 *
	 * @param array<string,mixed> $record
	 * @return array<string,mixed>
	 */
	protected function semanticFlowRecord( string $kind, array $record ): array {
		$out = $this->pickServiceFields( $record, \LibreScienceTools\Flow\SemanticEntityFieldMap::ALL_FIELDS );
		if ( isset( $record['additionalStatements'] ) && is_array( $record['additionalStatements'] ) ) {
			$out['additionalStatements'] = $record['additionalStatements'];
		}
		return $out;
	}

	/**
	 * @param array<string,mixed> $record
	 * @param string[] $fields
	 * @return array<string,mixed>
	 */
	protected function pickServiceFields( array $record, array $fields ): array {
		$out = [];
		foreach ( $fields as $field ) {
			$value = $record[$field] ?? null;
			if ( $value !== null && $value !== '' ) {
				$out[$field] = (string)$value;
			}
		}
		return $out;
	}

	/** @var \LibreScienceTools\Flow\SemanticEntityFlowService|null lazily built */
	private ?\LibreScienceTools\Flow\SemanticEntityFlowService $semanticFlow = null;

	protected function semanticFlow(): \LibreScienceTools\Flow\SemanticEntityFlowService {
		$this->semanticFlow ??= \MediaWiki\MediaWikiServices::getInstance()
			->get( 'LibreScienceTools.SemanticEntityFlowService' );
		return $this->semanticFlow;
	}

	/**
	 * Creates the item from the manual-form record (no external record, no
	 * import reference). Same statement specs as the review path.
	 *
	 * @param array<string,mixed> $record
	 */
	protected function manualCreate( string $label, string $classItemId, array $record ): string {
		$commitError = $this->commitRecord( $record, $classItemId );
		if ( $commitError !== null ) {
			throw new \RuntimeException( $commitError );
		}
		$flowKind = $this->semanticFlowKindKey();
		if ( $flowKind !== null ) {
			return $this->createViaSemanticFlow( $flowKind, $record );
		}
		return $this->createOrSkipItem( $label, $classItemId, $this->statementSpecs( $record ), $record );
	}

	/**
	 * Enriches a light search record with the full authority record
	 * (harvest-on-pick, issue #7). Idempotent: returns the record unchanged
	 * once marked as harvested. Only harvestable records are enriched
	 * (canHarvest()); the harvest itself is kind-specific (harvest()). After
	 * the authority harvest, the subclass content hook (harvestContent)
	 * fetches page content (abstract/keywords/intro/plot/lyrics/…) —
	 * best-effort, never fatal.
	 *
	 * @param array<string,mixed> $record
	 */
	protected function enrichRecord( array $record ): array {
		if ( !empty( $record['harvested'] ) ) {
			return $record;
		}
		$qid = (string)( $record['wikidataId'] ?? '' );
		if ( $qid !== '' && $this->canHarvest( $record ) ) {
			$result = $this->harvest( $qid );
			if ( $result->records !== [] ) {
				$record = array_merge( $record, (array)$result->records[0] );
			}
		}
		$record = $this->harvestContent( $record );
		$record['harvested'] = true;
		return $record;
	}

	/**
	 * Page-content auto-fetch hook (abstract/keywords/intro/plot/lyrics/…),
	 * called at harvest-on-pick. Subclasses that build classic pages fill
	 * the record's content keys + record['contentSources'][key]. Best-effort
	 * contract: never throws, missing content simply omits the page section.
	 *
	 * @param array<string,mixed> $record
	 * @return array<string,mixed>
	 */
	protected function harvestContent( array $record ): array {
		return $record;
	}

	/**
	 * Attribution line for fetched page content, e.g.:
	 *   ''from Wikipedia (CC BY-SA 4.0):''
	 * followed by the content. No line when the content has no recorded
	 * source (hand-written).
	 *
	 * @param array<string,mixed> $record
	 */
	protected function attributed( array $record, string $key, string $content ): string {
		$source = $record['contentSources'][$key] ?? null;
		if ( $source === null ) {
			return $content;
		}
		return "''" . $this->msg( 'libresciencetools-content-from-' . $source )->text() . "''\n\n" . $content;
	}

	/**
	 * Whether a candidate record is eligible for the Wikidata-hub harvest.
	 * Default: only records the hub itself returned; Special:AddPerson
	 * overrides to true (its dblp/OpenAlex candidates carry hub-derived
	 * wikidata ids and are enriched from Wikidata).
	 *
	 * @param array<string,mixed> $record
	 */
	protected function canHarvest( array $record ): bool {
		return ( $record['provider'] ?? '' ) === 'wikidata';
	}

	// ------------------------------------------------------------- classic pages

	/**
	 * Namespace of the classic wiki page auto-created for a new item, or
	 * null for item-only flows (the default). Subclasses that create pages
	 * also override pageTemplate() and may override pageSkeleton()/
	 * pageEditSummary()/pageSitelinkSummary().
	 */
	protected function pageNamespace(): ?int {
		return null;
	}

	/**
	 * Namespace of the classic page for a SPECIFIC record, or null for
	 * item-only flows. Defaults to pageNamespace() — subclasses whose page
	 * kind depends on the record (Special:AddSoftware's FOSS: vs Software:
	 * split) override. All page creation reads this, so a per-record
	 * override takes effect on create AND update (heal/rename) alike.
	 *
	 * @param array<string,mixed> $record
	 */
	protected function pageNamespaceForRecord( array $record ): ?int {
		return $this->pageNamespace();
	}

	/** Marker left in the first page revision, removed by the finalize step. */
	protected function pagePendingMarker(): string {
		return '__EXTERNAL_LINK_PENDING__';
	}

	/** Template name transcluded by the default page skeleton (no prefix). */
	protected function pageTemplate(): string {
		return '';
	}

	/**
	 * Template name for a SPECIFIC record (see pageNamespaceForRecord).
	 *
	 * @param array<string,mixed> $record
	 */
	protected function pageTemplateForRecord( array $record ): string {
		return $this->pageTemplate();
	}

	/**
	 * Classic page title for a created item, or null when the kind creates
	 * no page (pageNamespace() null) or the label is unusable as a title.
	 * The shared Spec/PageTitle contract: markup and title-forbidden
	 * characters (# < > [ ] { } |) are removed / replaced so a "C#" or "A|B"
	 * label still yields a page, and the first letter is capitalized per
	 * namespace (a lowercase-initial label is otherwise rejected by
	 * Title::isValid() — the Q1862 bug). Only a label that normalizes to
	 * empty (or an unconstructable title) returns null.
	 *
	 * @param array<string,mixed> $record
	 */
	protected function pageTitleForRecord( array $record ): ?Title {
		$ns = $this->pageNamespaceForRecord( $record );
		if ( $ns === null ) {
			return null;
		}
		return PageTitle::fromLabel( $this->primaryLabelWithSuffix( $record ), $ns );
	}

	/**
	 * Default page skeleton: the kind's template + the item description as an
	 * == Overview == placeholder when one is available. Only sections with
	 * content are rendered — no blank scaffolds, no See also (the page-flow
	 * convention). Subclasses with richer defaults (AddSoftware's FOSS
	 * infobox + logo parameter, the content-driven Source/Person skeletons)
	 * override.
	 *
	 * @param array<string,mixed> $record
	 */
	protected function pageSkeleton( array $record, bool $withMarker = false ): string {
		$marker = $withMarker ? "\n<!-- " . $this->pagePendingMarker() . " -->\n" : "";
		$template = $this->pageTemplateForRecord( $record );
		$body = $template !== '' ? "{{" . $template . "}}\n\n" : '';
		$overview = trim( (string)( $record['description'] ?? '' ) );
		if ( $overview !== '' ) {
			$body .= "== Overview ==\n\n{$overview}\n\n";
		}
		return $body . $marker;
	}

	/** Edit-summary message for the page creation. */
	protected function pageEditSummary( string $label ): string {
		return $this->msg( 'libresciencetools-page-edit-summary', $label )->inContentLanguage()->text();
	}

	/** Edit-summary message for the page↔item sitelink assertion. */
	protected function pageSitelinkSummary( string $label ): string {
		return $this->msg( 'libresciencetools-page-sitelink-edit-summary', $label )->inContentLanguage()->text();
	}

	/**
	 * Post-create hook: runs after the item is created (review and manual
	 * paths), before the redirect. Default: when the subclass declares a
	 * pageNamespace, creates the classic wiki page and sitelinks it to the
	 * item, so the page renders the item's statements at view time
	 * (AddSoftware issue #26 pattern); returns the page URL, or the
	 * finalize-step round-trip for a freshly created page. Item-only kinds
	 * keep the item redirect (null).
	 *
	 * @param array<string,mixed> $record
	 * @return string|null redirect target URL, or null for the item redirect
	 */
	protected function afterCreate( string $itemId, array $record ): ?string {
		// Parent-creation dialog: hand the new item id back to the opener
		// instead of redirecting to the classic page.
		if ( $this->isParentDialog() ) {
			return $this->stepTitle( 'parentdone/' . $itemId )->getFullURL();
		}
		$title = $this->pageTitleForRecord( $record );
		if ( $title === null ) {
			// The kind creates a classic page (pageNamespace() + a non-empty
			// pageTemplate() — the no-page kinds like bookExcerpt leave the
			// template empty) but the label is unusable as a page title
			// (empty, or containing title-forbidden characters after
			// LabelSanitizer stripping). NEVER skip silently:
			// createItemAndRedirect renders the warning + a link to the
			// created item instead of redirecting.
			if ( $this->pageNamespaceForRecord( $record ) !== null && $this->pageTemplateForRecord( $record ) !== '' ) {
				$this->pageTitleWarning = $this->msg( 'libresciencetools-page-title-warning' )->parse();
			}
			return null;
		}
		$label = $this->primaryLabelWithSuffix( $record );

		// Sitelink the page ↔ item FIRST: the page's save-time parse must
		// find the link or its wikibase_item page property stays stale
		// ("unexpectedUnconnectedPage") and the infobox renders empty.
		// Page names are stored WITH SPACES (getItemIdForLink normalizes
		// underscores away) — getPrefixedDBkey() would be a silent mismatch.
		// The sitelink must live in the ENTITY REVISION too (wbgetentities
		// reads sitelinks from the revision, not the table) — saving the
		// item writes both: the revision and, via ItemHandler's secondary
		// data update, the sitelink table.
		// Guard: on create-or-skip reuse the item may already carry the link
		// — never rewrite existing sitelink state.
		// The classic-page sitelink is UNIQUE per page: on the
		// duplication-guard force-create ("create it anyway" with the same
		// label) the title's sitelink already belongs to the EXISTING item —
		// never steal it (WikiPageEntityStore throws StorageException).
		// Create the new item page-less (the item redirect) — the classic
		// page keeps rendering the original item.
		$linkOwner = WikibaseRepo::getStore()->newSiteLinkStore()
			->getItemIdForLink( 'wikibase', $title->getPrefixedText() );
		if ( $linkOwner !== null && $linkOwner->getSerialization() !== $itemId ) {
			return null;
		}

		if ( $title->exists() ) {
			if ( $linkOwner !== null ) {
				// Already sitelinked to THIS item (idempotent create-or-skip
				// reuse) — nothing to confirm.
				return $title->getFullURL();
			}
			// The page exists but is not sitelinked: never link silently —
			// ask the user to confirm it is the same thing. The confirmation
			// is rendered/handled by executeComplete() (the routable
			// complete/<id> step, shared by every kind).
			$this->getRequest()->getSession()->set(
				self::SESSION_PREFIX . $itemId . ':link',
				[ 'title' => $title->getPrefixedText(), 'label' => $label ]
			);
			return $this->stepTitle( 'complete/' . $itemId )->getFullURL();
		}

		$item = WikibaseRepo::getEntityLookup()->getEntity( new ItemId( $itemId ) );
		if ( $item instanceof Item ) {
			$this->linkPageToItem( $item, $title, $label );
		}
		if ( !$this->createClassicPage( $title, $record, $label ) ) {
			// Page creation failed (e.g. protected namespace): the item
			// still exists — surface the item instead of erroring.
			return null;
		}
		return $this->stepTitle( 'complete/' . $itemId )->getFullURL();
	}

	/**
	 * Sitelinks an item to its classic page (entity revision + the sitelink
	 * table), unless the item already carries a wikibase site link (never
	 * rewrite existing sitelink state — create-or-skip reuse path).
	 */
	protected function linkPageToItem( Item $item, Title $title, string $label ): void {
		if ( $item->getSiteLinkList()->hasLinkWithSiteId( 'wikibase' ) ) {
			return;
		}
		$item->getSiteLinkList()->setNewSiteLink( 'wikibase', $title->getPrefixedText() );
		WikibaseRepo::getEntityStore()->saveEntity(
			$item,
			$this->pageSitelinkSummary( $label ),
			$this->getUser(),
			EDIT_UPDATE
		);
		// ALSO write the sitelink table synchronously: the entity save's
		// secondary data update (ItemHandler::saveLinksOfItem) may run
		// deferred, and the finalize step's parse — which happens in the
		// immediately-following request — reads the TABLE. Diff-based, so
		// re-running it here is a harmless no-op when it already landed.
		WikibaseRepo::getStore()->newSiteLinkStore()->saveLinksOfItem( $item );
	}

	/**
	 * Creates the classic page for a created/updated item. Revision 1
	 * carries the pending marker: this request's parse runs before the
	 * sitelink is durably visible AND the client's in-process sitelink
	 * cache would return the cached negative for it — so it cannot set the
	 * wikibase_item property. The caller routes through the complete/<id>
	 * step, which re-saves the page in a FRESH request (committed sitelink,
	 * empty cache) and removes the marker.
	 *
	 * @param array<string,mixed> $record
	 */
	protected function createClassicPage( Title $title, array $record, string $label ): bool {
		$page = \MediaWiki\MediaWikiServices::getInstance()
			->getWikiPageFactory()->newFromTitle( $title );
		$content = new \MediaWiki\Content\WikitextContent(
			$this->pageSkeleton( $record, true )
		);
		$status = $page->doUserEditContent(
			$content,
			$this->getUser(),
			$this->pageEditSummary( $label ),
			EDIT_NEW
		);
		return $status->isOK();
	}

	/**
	 * Finalizes a just-created classic page in a FRESH request: the first
	 * request's parse ran before the sitelink was committed AND the client's
	 * in-process sitelink cache had already cached the negative lookup, so
	 * its wikibase_item page property was left unset. Re-saving the page
	 * here — new process, committed sitelink, empty lookup cache — makes the
	 * re-parse deterministically map the page to the item.
	 *
	 * Idempotent and safe: only touches pages that carry the pending marker
	 * AND whose item is sitelinked to them (both set by the legitimate flow).
	 */
	protected function executeComplete( string $itemId ): void {
		$this->setHeaders();
		// The step performs an edit (finalize the page): login-gated like
		// every other step of the flow (the legitimate flow redirects here
		// from the review/manual submit, so the user is already logged in).
		$this->requireLogin();
		// The page already existed at the target title: afterCreate stored a
		// pending link and routed here — confirm before sitelinking (never
		// link silently), then finish. Returns true when it handled the step.
		if ( $this->handlePendingLinkConfirm( $itemId ) ) {
			return;
		}
		try {
			$item = WikibaseRepo::getEntityLookup()->getEntity( new ItemId( $itemId ) );
		} catch ( \Throwable $e ) {
			$item = null;
		}
		$target = null;
		if ( $item instanceof Item && $item->getSiteLinkList()->hasLinkWithSiteId( 'wikibase' ) ) {
			$pageName = $item->getSiteLinkList()->getBySiteId( 'wikibase' )->getPageName();
			$title = Title::newFromText( $pageName );
			if ( $title !== null && $title->exists() ) {
				$page = \MediaWiki\MediaWikiServices::getInstance()
					->getWikiPageFactory()->newFromTitle( $title );
				$current = $page->getContent() !== null ? $page->getContent()->getWikitextForTransclusion() : '';
				if ( strpos( $current, $this->pagePendingMarker() ) !== false ) {
					// Strip ONLY the pending marker — the rest of the skeleton
					// (incl. subclass params from afterCreate) stays intact.
					$final = new \MediaWiki\Content\WikitextContent(
						str_replace( "\n<!-- " . $this->pagePendingMarker() . " -->", '', $current )
					);
					$status = $page->doUserEditContent(
						$final,
						$this->getUser(),
						'Completing the page–item link',
						EDIT_UPDATE | EDIT_MINOR
					);
					if ( !$status->isOK() ) {
						// Best-effort: the page still exists with the marker;
						// the contributor can finish the edit by hand.
						$this->getOutput()->redirect( $title->getFullURL() );
						return;
					}
				}
				$target = $title->getFullURL();
			}
		}
		// "Add more": the finalize step lands on the reopened form (the
		// success popup) instead of the classic page. The carried fields ride
		// the complete/<id> URL (createItemAndRedirect::addMoreTarget).
		if ( $this->getRequest()->getVal( 'addmore' ) === '1' && $this->addMoreReturnStep() !== null ) {
			$this->getOutput()->redirect( $this->addMoreFormUrl( $itemId ) );
			return;
		}
		$this->getOutput()->redirect( $target ?? $this->stepTitle()->getFullURL() );
	}

	/**
	 * The "the classic page already exists — is this the same thing?"
	 * confirmation, stored by afterCreate() and handled here (the routable
	 * complete/<id> step). A GET renders the panel; the POST (CSRF-gated)
	 * either sitelinks the item to the existing page ([Yes]) or leaves it
	 * unlinked ([No]). Returns true when a pending link was handled.
	 *
	 * Never overwrites a page sitelinked to ANOTHER item — afterCreate
	 * already bailed out in that case.
	 */
	private function handlePendingLinkConfirm( string $itemId ): bool {
		$session = $this->getRequest()->getSession();
		$key = self::SESSION_PREFIX . $itemId . ':link';
		$pending = $session->get( $key );
		if ( !is_array( $pending ) || !isset( $pending['title'] ) ) {
			return false;
		}
		$title = Title::newFromText( (string)$pending['title'] );
		if ( $title === null ) {
			$session->remove( $key );
			return false;
		}
		$confirmUrl = $this->stepTitle( 'complete/' . $itemId )->getFullURL();

		if ( $this->getRequest()->wasPosted() ) {
			if ( !$this->getContext()->getCsrfTokenSet()
				->matchToken( (string)$this->getRequest()->getVal( 'wpEditToken' ) )
			) {
				$this->showExpired();
				return true;
			}
			$session->remove( $key );
			if ( $this->getRequest()->getCheck( 'yes' ) ) {
				try {
					$item = WikibaseRepo::getEntityLookup()->getEntity( new ItemId( $itemId ) );
				} catch ( \Throwable $e ) {
					$item = null;
				}
				if ( $item instanceof Item ) {
					$this->linkPageToItem( $item, $title, (string)( $pending['label'] ?? '' ) );
				}
				$this->getOutput()->redirect( $title->getFullURL() );
				return true;
			}
			$this->redirectToItem( $itemId );
			return true;
		}

		$this->getOutput()->setPageTitle( $this->msg( 'libresciencetools-link-confirm-title' )->text() );
		$csrf = $this->getContext()->getCsrfTokenSet()->getToken()->toString();
		$this->getOutput()->addHTML(
			\MediaWiki\Html\Html::warningBox(
				'<p>' . $this->msg( 'libresciencetools-link-confirm-body', $title->getPrefixedText() )->parse() . '</p>'
				. '<form method="post" action="' . htmlspecialchars( $confirmUrl ) . '">'
				. '<input type="hidden" name="wpEditToken" value="' . htmlspecialchars( $csrf ) . '">'
				. '<button type="submit" name="yes" value="1" class="mw-ui-button mw-ui-progressive">'
				. $this->msg( 'libresciencetools-link-confirm-yes' )->escaped() . '</button> '
				. '<button type="submit" class="mw-ui-button">'
				. $this->msg( 'libresciencetools-link-confirm-no' )->escaped() . '</button>'
				. '</form>'
			)
		);
		return true;
	}

	// ------------------------------------------------------------- shared

	/**
	 * Login gate for the write/abuse surfaces (search submit performs
	 * server-side external fetches, manual submit creates items, the URL
	 * fetch is a server-side external fetch too). Returns an error message
	 * for anonymous/bot sessions, null when logged in. The page LOADS are
	 * deliberately NOT gated (see execute()).
	 */
	protected function loginRequiredError(): ?string {
		return $this->getUser()->isAnon()
			? $this->msg( 'libresciencetools-extsearch-loginrequired' )->text()
			: null;
	}

	/** @return array<int,array<string,mixed>>|null */
	private function loadTokenRecords( string $token ): ?array {
		$records = $this->getTokenValue( $token );
		return is_array( $records ) && $records !== [] ? $records : null;
	}

	/**
	 * TTL of the token-bound Add* data (search candidates, the URL-fetched
	 * metadata, the pending duplicate payload). The MediaWiki session drops
	 * its server-side entry after ~1h of inactivity, which surfaced as
	 * "The search results have expired." on the review/manual step (a
	 * contributor editing a harvested record longer than the session TTL).
	 * The data is therefore ALSO stored in the main object stash for a week,
	 * keyed by the unguessable 16-hex token, so reaching the
	 * manual/verification step survives the session expiry.
	 */
	private const TOKEN_TTL = 604800; // 7 days

	/**
	 * The long-lived, token-keyed data store. The MediaWiki session is kept
	 * as a same-day fallback (and for instances whose MainStash is
	 * CACHE_NONE, where the stash silently no-ops and the session is the only
	 * store — the historical behaviour).
	 */
	private function tokenStore(): \Wikimedia\ObjectCache\BagOStuff {
		return \MediaWiki\MediaWikiServices::getInstance()->getMainObjectStash();
	}

	/** @return mixed the stored value, or null when absent */
	protected function getTokenValue( string $token, string $suffix = '' ) {
		$value = $this->tokenStore()->get( $this->tokenKey( $token, $suffix ) );
		if ( $value !== false ) {
			return $value;
		}
		$session = $this->getRequest()->getSession()->get( self::SESSION_PREFIX . $token . $suffix );
		return $session !== null ? $session : null;
	}

	/** @param mixed $value */
	protected function setTokenValue( string $token, string $suffix, $value ): void {
		$this->tokenStore()->set(
			$this->tokenKey( $token, $suffix ),
			$value,
			self::TOKEN_TTL
		);
		$this->getRequest()->getSession()->set( self::SESSION_PREFIX . $token . $suffix, $value );
	}

	protected function removeTokenValue( string $token, string $suffix = '' ): void {
		$this->tokenStore()->delete( $this->tokenKey( $token, $suffix ) );
		$this->getRequest()->getSession()->remove( self::SESSION_PREFIX . $token . $suffix );
	}

	/**
	 * Stash key for a token (+ optional ':suffix'). The token is a 16-hex
	 * unguessable nonce; scoping by the token alone (not the user id) is what
	 * lets the data survive a session expiry — after which the request is
	 * anonymous and the user id would no longer match the writing user.
	 */
	private function tokenKey( string $token, string $suffix = '' ): string {
		return $this->tokenStore()->makeKey(
			'LibreScienceTools',
			'add-token',
			$token . $suffix
		);
	}

	private function showExpired(): void {
		$this->getOutput()->addHTML(
			\MediaWiki\Html\Html::errorBox(
				$this->msg( 'libresciencetools-extselect-expired' )->escaped()
				. ' <a href="' . htmlspecialchars( $this->getPageTitle()->getFullURL() ) . '">'
				. $this->msg( 'libresciencetools-extselect-retry' )->escaped() . '</a>'
			)
		);
	}

	private function redirectToItem( string $itemId ): void {
		$this->getOutput()->redirect(
			WikibaseRepo::getEntityTitleStoreLookup()->getTitleForId( new ItemId( $itemId ) )->getFullURL()
		);
	}

	/**
	 * Manual-entry form specs: the same editable fields as the review step,
	 * empty (issue #12).
	 *
	 * @return array<string,mixed>
	 */
	protected function manualFieldSpecs(): array {
		return $this->reviewFieldSpecs( [] );
	}

	/**
	 * Applies a person-name panel (author or member): parses the pasted
	 * names, validates/creates the decided Person items, and merges the
	 * resulting ids into the target record field (`authors` for prefix
	 * "author", `members` for prefix "member"). `$commit = false` is the
	 * review-step pre-flight (no Person writes); `true` is the actual create
	 * (called after the duplicate guard).
	 *
	 * The parse/validate/create logic lives in Flow\PersonPanel (shared with
	 * the content Add* author panel); this method owns the AddSource/
	 * AddCollective record shape and the `collectiveAuthorIds` side effect.
	 *
	 * @param array<string,mixed> $record
	 */
	protected function applyPersonPanel( string $prefix, array &$record, bool $commit = false ): ?string {
		$result = $this->personPanel()->apply(
			$prefix,
			$record,
			$this->getUser(),
			$this->msg( 'libresciencetools-person-create-summary' )->inContentLanguage()->text(),
			$prefix === 'member' ? [ 'person' ] : [ 'person', 'collective' ],
			$commit
		);
		if ( $result['error'] !== null ) {
			return $result['error'];
		}
		if ( $result['errorKey'] !== null ) {
			return $this->msg( $result['errorKey'] )->text();
		}
		foreach ( $result['warnings'] as $warning ) {
			wfDebugLog( 'LibreScienceTools', $prefix . '-panel: ' . $warning );
		}
		if ( $result['harvested'] ) {
			$record[$prefix . 'Names'] = '';
			return null;
		}
		if ( $prefix === 'author' && $result['collectiveIds'] !== [] ) {
			$record['collectiveAuthorIds'] = implode(
				', ',
				array_unique( $result['collectiveIds'] )
			);
		}
		$target = \LibreScienceTools\Flow\PersonPanel::targetField( $prefix );
		if ( $target === null ) {
			return $this->msg( 'libresciencetools-personpanel-error-names-missing' )->text();
		}
		$ids = ItemIdList::split( (string)( $record[$target] ?? '' ) );
		foreach ( $result['ids'] as $id ) {
			if ( !in_array( $id, $ids, true ) ) {
				$ids[] = $id;
			}
		}
		$record[$target] = implode( ', ', $ids );
		return null;
	}

	/** @var \LibreScienceTools\Flow\PersonPanel|null */
	private $personPanel = null;

	private function personPanel(): \LibreScienceTools\Flow\PersonPanel {
		if ( $this->personPanel === null ) {
			$this->personPanel = \MediaWiki\MediaWikiServices::getInstance()
				->get( 'LibreScienceTools.PersonPanel' );
		}
		return $this->personPanel;
	}

	/**
	 * The "Additional semantic statements" cloner. On Update* it is
	 * prefilled with the item's non-managed supported statements; on Add*
	 * it starts empty. The server validates the property datatype/value in
	 * Spec\AdditionalStatements and applies the submit as a diff.
	 *
	 * @param Item|null $item the existing item (Update*)
	 * @param string[] $managedPropertyIds properties the form owns
	 * @return array<string,mixed>
	 */
	protected function additionalStatementsFieldSpec( ?Item $item = null, array $managedPropertyIds = [] ): array {
		$rows = $item instanceof Item
			? AdditionalStatements::rowsForItem( $item, $managedPropertyIds )
			: [];
		$catalog = \MediaWiki\MediaWikiServices::getInstance()
			->get( 'LibreScienceTools.PropertyCatalog' )
			->options( $this->getLanguage()->getCode() );
		$this->getOutput()->addJsConfigVars( 'wbAdditionalStatementDatatypes', $catalog['datatypes'] );
		$this->getOutput()->addModules( 'ext.libreScienceTools.additionalstatements' );
		return \LibreScienceTools\Fields\AdditionalStatementsCloner::spec(
			$rows,
			$catalog['options'],
			$item instanceof Item
				? 'libresciencetools-additional-statements-help-update'
				: 'libresciencetools-additional-statements-help'
		);
	}

	/**
	 * The multi-image editor (portrait / logo / images). The hidden
	 * `imageEntries` field carries a JSON list of File: titles; uploads run
	 * through action=imageupload before the form is submitted, so the form
	 * itself only writes one image statement per entry.
	 *
	 * @param array<string,mixed> $record
	 * @return array<string,mixed>
	 */
	protected function imageEntriesFieldSpec( array $record ): array {
		$entries = \LibreScienceTools\Spec\MediaEntries::normalize( $record['imageEntries'] ?? [] );
		$json = (string)json_encode( $entries, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		$this->getOutput()->addModules( 'ext.libreScienceTools.mediaeditor' );
		$this->getOutput()->addJsConfigVars( 'wbAccessLicenseOptions', $this->config->licenseItems() );
		$this->getOutput()->addJsConfigVars( 'wbAccessLicenseClass', $this->config->softwareLicenseClass() ?? '' );
		$this->getOutput()->addJsConfigVars(
			'wbAgentClasses',
			array_values( $this->config->agentClasses() )
		);
		$html = '<div class="wb-media-editor">'
			. '<div class="wb-access-list"></div>'
			// The editor JS mounts an OOUI ButtonWidget here (the form's own
			// button primitive; a raw <button> did not match the form).
			. '<span class="wb-access-add-mount"></span>'
			. '</div>';
		return [
			'imageEntries' => [
				'type' => 'hidden',
				'id' => 'wpimageEntries',
				'default' => $json,
			],
			'imageEditor' => [
				'type' => 'info',
				'raw' => true,
				'default' => $html,
			],
		];
	}

	/**
	 * Hidden pre-multi-image fields (compatibility for older clients/E2E).
	 * The file itself is read from the request by ImageUploadHelper; only
	 * the scalar controls need to stay in the form's field list.
	 *
	 * @return array<string,mixed>
	 */
	protected function legacyImageFields( string $prefix ): array {
		$fields = [];
		foreach ( [ 'Include', 'Mode', 'Url', 'Existing', 'License', 'Author',
			'AuthorIsEntity', 'AuthorEntity', 'LicenseInfo' ] as $suffix ) {
			$fields[$prefix . $suffix] = [ 'type' => 'hidden', 'default' => '' ];
		}
		$fields[$prefix . 'Resize'] = [ 'type' => 'hidden', 'default' => '1' ];
		$fields[$prefix . 'AutoExt'] = [ 'type' => 'hidden', 'default' => '1' ];
		return $fields;
	}

	/**
	 * Whether an older form submitted the legacy single-image fields.
	 *
	 * @param array<string,mixed> $record
	 */
	protected function hasLegacyImageFields( array $record, string $prefix ): bool {
		foreach ( [ 'Include', 'Mode', 'Url', 'Existing', 'License', 'Author',
			'AuthorIsEntity', 'AuthorEntity', 'LicenseInfo', 'FileTitle' ] as $suffix ) {
			if ( !empty( $record[$prefix . $suffix] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Shared field builders for the review/manual forms.
	 * The label/description builders return a full `fieldname => descriptor`
	 * entry (array union `+` requires distinct top-level keys).
	 *
	 * @return array<string,mixed>
	 */
	protected function labelFieldSpec( string $fieldName, string $messageKey, string $default ): array {
		return [ $fieldName => [
			'type' => 'text',
			'label-message' => $messageKey,
			'default' => $default,
			'maxlength' => 250,
			'required' => true,
		] ];
	}

	/** @return array<string,mixed> */
	protected function descriptionFieldSpec( string $default ): array {
		return [ 'description' => [
			'type' => 'text',
			'label-message' => 'libresciencetools-field-description',
			'default' => $default,
			// Wikibase's term-description limit was raised to 2000 chars on
			// this instance ($wgWBRepoSettings['string-limits']['multilang']
			// ['length'], with the wbt_text.wbx_text column widened to
			// VARBINARY(2000)) — the value is persisted as the item's en
			// term (createOrSkipItem), so the field matches the storage.
			'maxlength' => 2000,
		] ];
	}

	/**
	 * Shared class-scoped entity combobox (single or multi-value) — the one
	 * builder every Add* entity field goes through (Fields\EntityCombobox).
	 * The search is restricted to items `instance of` one of $classIds;
	 * [] = all items.
	 *
	 * @param string[] $classIds
	 * @param array<string,mixed> $extra merged over the defaults (default, help,
	 *  hide-if, required, …)
	 * @return array<string,mixed> fieldname => descriptor
	 */
	protected function entityComboboxField( string $fieldName, string $messageKey, array $classIds = [], bool $multi = false, array $extra = [] ): array {
		return EntityCombobox::field( $fieldName, $messageKey, $classIds, $multi, $extra );
	}

	/**
	 * @return string[] item ids of the agent classes — the scope of the
	 *  author/developer/parent-organization comboboxes.
	 */
	protected function agentClassIds(): array {
		return array_values( $this->config->agentClasses() );
	}

	/** @return string[] a single-class scope, or [] when the class is unset */
	protected function classScope( ?string $classId ): array {
		return $classId === null || $classId === '' ? [] : [ $classId ];
	}

	/**
	 * Class field for the review/manual steps: a select when there is more
	 * than one class option, otherwise a hidden field (a single-option
	 * dropdown is noise — e.g. AddPerson is always a person).
	 *
	 * @return array<string,mixed> fieldname => descriptor
	 */
	protected function classFieldSpec( ?array $record = null ): array {		$options = $this->classOptions();
		if ( count( $options ) === 1 ) {
			return [ 'class' => [ 'type' => 'hidden', 'default' => (string)reset( $options ) ] ];
		}
		return [ 'class' => [
			'type' => 'select',
			'label-message' => 'libresciencetools-extselect-class',
			'options' => $options,
			'default' => $record !== null ? ( $this->defaultClassItemId( $record ) ?? '' ) : '',
			'required' => true,
		] ];
	}

	/** @return array<string,mixed> */
	protected function plainTextField( string $messageKey, string $default, int $maxlength = 250 ): array {
		return [
			'type' => 'text',
			'label-message' => $messageKey,
			'default' => $default,
			'maxlength' => $maxlength,
		];
	}

	/**
	 * The `labelLanguage` field (shared by every semantic-entity kind): the
	 * SEPARATE term language the item's label/description are stored under,
	 * default `en`. A collective/person whose name has no English form keeps
	 * its native-language label instead of an English transliteration.
	 *
	 * The options are MediaWiki's own language set (valid TERM languages,
	 * English names) — the same list the AddSource `labelLanguage` field
	 * offers; the field is code-labelled `"{code} — {name}"` so it
	 * partial-matches the code AND the English name.
	 *
	 * @param array<string,mixed> $record
	 * @return array<string,mixed> fieldname => descriptor
	 */
	protected function labelLanguageFieldSpec( array $record ): array {
		$options = [];
		foreach ( \MediaWiki\MediaWikiServices::getInstance()
			->getLanguageNameUtils()->getLanguageNames( 'en' ) as $code => $name ) {
			$options[ $code . LanguageCatalog::LABEL_SEPARATOR . $name ] = $code;
		}
		return [ 'labelLanguage' => [
			'type' => 'combobox',
			'label-message' => 'libresciencetools-field-labellanguage',
			'help-message' => 'libresciencetools-field-labellanguage-help',
			'options' => $options,
			'default' => (string)( $record['labelLanguage'] ?? 'en' ),
		] ];
	}

	/**
	 * The `labelLanguage` a record should prefill on the review/manual form:
	 * an explicit record value, else the language the item's label is
	 * currently stored under (the Update* flows pass it from recordFromItem),
	 * else `en`.
	 *
	 * @param array<string,mixed> $record
	 */
	protected function labelLanguageValue( array $record ): string {
		$value = trim( (string)( $record['labelLanguage'] ?? '' ) );
		return $value !== '' ? $value : 'en';
	}

	/**
	 * Official-website URL field (shared by AddSoftware / AddPerson /
	 * AddCollective): a plain URL input writing the shared P856-aligned
	 * property as a string (url-datatype) statement.
	 *
	 * @param array<string,mixed> $record
	 * @return array<string,mixed> fieldname => descriptor
	 */
	protected function websiteFieldSpec( array $record ): array {
		return [ 'website' => [
			'type' => 'url',
			'label-message' => 'libresciencetools-field-officialwebsite',
			'default' => (string)( $record['website'] ?? '' ),
			'maxlength' => 250,
		] ];
	}

	/**
	 * Validated StringValue for the official-website statement, or null when
	 * the record's website field is empty or not a valid URL (the author saw
	 * the value on the review form — an invalid harvested URL is dropped
	 * rather than blocking creation, same contract as AddSoftware's URL
	 * facts).
	 *
	 * @param array<string,mixed> $record
	 */
	protected function websiteStatementValue( array $record ): ?StringValue {
		$url = ( new FragmentSanitizer() )->validateUrl( (string)( $record['website'] ?? '' ) );
		return $url !== null ? new StringValue( $url ) : null;
	}

	/**
	 * Parses a single item id string ("Q42") into an ItemId, or null when
	 * invalid. Lenient contract shared by the entity-combobox fields
	 * (AddSoftware facts, AddSource authors/parent, AddPerson places).
	 */
	protected function parseItemId( string $input ): ?ItemId {
		$input = trim( $input );
		if ( $input === '' ) {
			return null;
		}
		try {
			$id = WikibaseRepo::getEntityIdParser()->parse( $input );
			return $id instanceof ItemId ? $id : null;
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * "YYYY-MM-DD" (HTMLForm date field) -> day-precision TimeValue, or null
	 * when the value is malformed (the date widget validates the shape, so
	 * null only happens for values that bypassed it).
	 */
	protected function dateToTimeValue( string $date ): ?TimeValue {
		$date = trim( $date );
		if ( preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m ) !== 1 ) {
			return null;
		}
		return new TimeValue(
			sprintf( '+%s-%s-%sT00:00:00Z', $m[1], $m[2], $m[3] ),
			0, 0, 0,
			TimeValue::PRECISION_DAY,
			'http://www.wikidata.org/entity/Q1985727'
		);
	}

	/**
	 * Text fields for the config's external-id properties, pre-filled from
	 * the record; the field name doubles as the record key.
	 *
	 * @return array<string,mixed>
	 */
	protected function externalIdFieldSpecs( array $record ): array {
		$fields = [];
		foreach ( $this->externalIdRecordMap() as $key => $field ) {
			if ( $this->config->externalIdPropertyIds()[$key] === null ) {
				continue;
			}
			$fields[$field] = $this->plainTextField(
				'libresciencetools-field-' . $key,
				(string)( $record[$field] ?? '' ),
				$key === 'isbn' ? 17 : 250
			);
		}
		return $fields;
	}

	/**
	 * Detailed candidate table for the selection step (issue #12): provider
	 * badge, label, description/container, year and the full identifier set.
	 *
	 * @param array<int,array<string,mixed>> $records
	 */
	protected function candidateDetailsHtml( array $records ): string {
		$rows = '';
		foreach ( $records as $index => $record ) {
			$provider = (string)( $record['provider'] ?? '' );
			$badge = $provider !== ''
				? '<span class="wb-ext-provider">[' . htmlspecialchars( ucfirst( $provider ) ) . ']</span> '
				: '';
			$label = htmlspecialchars( $this->primaryLabel( $record ) );
			$bits = [];
			// Description plus (for works) the container/publisher — showing
			// all three keeps the journal visible alongside the description.
			foreach ( [ 'description', 'containerTitle', 'publisher' ] as $key ) {
				if ( !empty( $record[$key] ) ) {
					$bits[] = htmlspecialchars( (string)$record[$key] );
				}
			}
			if ( !empty( $record['issuedYear'] ) ) {
				$bits[] = htmlspecialchars( (string)$record['issuedYear'] );
			}
			$ids = array_map( 'htmlspecialchars', $this->recordSummary( $record ) );
			$details = implode( ' · ', $bits );
			$rows .= '<tr><td class="wb-ext-num">' . ( $index + 1 ) . '</td><td>' . $badge
				. '<strong>' . $label . '</strong>'
				. ( $details !== '' ? '<br>' . $details : '' )
				. ( $ids !== [] ? ' <span class="wb-ext-ids">(' . implode( ', ', $ids ) . ')</span>' : '' );
			// Link to the record's canonical authority page, opening in a
			// NEW TAB (target=_blank; rel=noopener noreferrer against
			// reverse tabnabbing) so the candidate stays comparable.
			$recordUrl = $this->authorityUrl( $record );
			if ( $recordUrl !== null ) {
				$rows .= ' <a class="wb-ext-record-link" href="' . htmlspecialchars( $recordUrl )
					. '" target="_blank" rel="noopener noreferrer">'
					. $this->msg( 'libresciencetools-extselect-seerecord' )->escaped() . '</a>';
			}
			$rows .= '</td></tr>';
		}
		return '<table class="wikitable wb-ext-candidates"><tbody>' . $rows . '</tbody></table>';
	}

	/** Compact radio label for a candidate (details live in the table). */
	protected function candidateOptionLabel( array $record ): string {
		$label = $this->primaryLabel( $record );
		if ( !empty( $record['description'] ) ) {
			$description = (string)$record['description'];
			if ( mb_strlen( $description ) > 80 ) {
				$description = mb_substr( $description, 0, 77 ) . '…';
			}
			$label .= ' — ' . $description;
		}
		if ( !empty( $record['issuedYear'] ) ) {
			$label .= ' (' . $record['issuedYear'] . ')';
		}
		$provider = (string)( $record['provider'] ?? '' );
		if ( $provider !== '' ) {
			$label = '[' . $provider . '] ' . $label;
		}
		return $label;
	}

	/**
	 * Radio options numbered to match the candidate detail table
	 * (issue #12): option label => record index.
	 *
	 * @param array<int,array<string,mixed>> $records
	 * @return array<string,string>
	 */
	protected function candidateOptionLabels( array $records ): array {
		$options = [];
		foreach ( $records as $index => $record ) {
			$options[ ( $index + 1 ) . '. ' . $this->candidateOptionLabel( $record ) ] = (string)$index;
		}
		return $options;
	}

	/**
	 * Create-or-skip: reuses an existing local item with the same primary
	 * label (seed semantics), otherwise creates it with the given statements.
	 *
	 * A spec value is normally a single DataValue (one statement); a value
	 * given as an ARRAY of DataValue writes one statement per element —
	 * this is how multi-valued facts (several developers, operating systems,
	 * licenses, …) land on the item.
	 *
	 * @param array<string,mixed> $statementSpecs property id => DataValue | DataValue[]
	 * @param bool $forceCreate skip the silent exact-label reuse (the user
	 *        confirmed a duplicate warning and wants a second item)
	 */
	protected function createOrSkipItem( string $label, string $classItemId, array $statementSpecs, array $record, bool $forceCreate = false ): string {
		$labelWithSuffix = $this->labelWithDuplicateSuffix(
			$record,
			(string)( $record['labelSuffix'] ?? '' )
		);
		if ( !$forceCreate ) {
			$existing = $this->findItemIdByLabel( $labelWithSuffix );
			if ( $existing !== null ) {
				return $existing;
			}
		}

		$item = new Item();
		$item->setLabel( 'en', $labelWithSuffix );
		// Persist the (harvested or hand-edited) description as the English
		// term — previously it was silently discarded. New-item path only:
		// the create-or-skip reuse above returns early, so an existing item's
		// term is never clobbered. The term limit (2000 on this instance,
		// raised from Wikibase's default 250) matches the form's
		// descriptionFieldSpec maxlength.
		$description = trim( (string)( $record['description'] ?? '' ) );
		if ( $description !== '' ) {
			$item->setDescription( 'en', $description );
		}

		WikibaseRepo::getEntityStore()->saveEntity(
			$item,
			$this->msg( 'libresciencetools-extcreate-edit-summary', $labelWithSuffix )->inContentLanguage()->text(),
			$this->getUser(),
			EDIT_NEW
		);

		$guidGenerator = new GuidGenerator();
		$add = function ( $propertyId, $value, $reference = true ) use ( $item, $guidGenerator, $record ): void {
			// NOTE: Statement::__construct is (mainSnak, qualifiers, references, guid).
			$statement = new Statement(
				new PropertyValueSnak( new \Wikibase\DataModel\Entity\NumericPropertyId( $propertyId ), $value ),
				null,
				null,
				$guidGenerator->newGuid( $item->getId() )
			);
			if ( $reference ) {
				$referenceSnaks = $this->importReferenceSnaks( $record );
				if ( $referenceSnaks !== null ) {
					// addNewReference() is variadic over Snak — spread the list.
					$statement->addNewReference( ...$referenceSnaks );
				}
			}
			$item->getStatements()->addStatement( $statement );
		};

		$add( $this->config->instanceOfPropertyId(), new EntityIdValue( new ItemId( $classItemId ) ), false );
		foreach ( $statementSpecs as $propertyId => $value ) {
			$values = is_array( $value ) ? $value : [ $value ];
			foreach ( $values as $v ) {
				$add( $propertyId, $v );
			}
		}

		WikibaseRepo::getEntityStore()->saveEntity(
			$item,
			$this->msg( 'libresciencetools-extcreate-edit-summary', $labelWithSuffix )->inContentLanguage()->text(),
			$this->getUser(),
			EDIT_UPDATE
		);
		return $item->getId()->getSerialization();
	}

	/**
	 * Import-provenance reference: source URL → authority URL, date → today.
	 */
	protected function importReferenceSnaks( array $record ): ?SnakList {
		$provenance = $this->config->provenancePropertyIds();
		$url = $this->authorityUrl( $record );
		if ( $url === null || !isset( $provenance['sourceUrl'], $provenance['date'] ) ) {
			return null;
		}
		$now = new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
		return new SnakList( [
			new PropertyValueSnak(
				new \Wikibase\DataModel\Entity\NumericPropertyId( $provenance['sourceUrl'] ),
				new StringValue( $url )
			),
			new PropertyValueSnak(
				new \Wikibase\DataModel\Entity\NumericPropertyId( $provenance['date'] ),
				new TimeValue(
					'+' . $now->format( 'Y-m-d' ) . 'T00:00:00Z',
					0, 0, 0,
					TimeValue::PRECISION_DAY,
					'http://www.wikidata.org/entity/Q1985727'
				)
			),
		] );
	}

	/**
	 * Authority URL for the import-provenance reference AND the candidate
	 * "see record details" link, derived from the record's provider +
	 * identifiers. Returns null when no canonical URL is derivable.
	 */
	protected function authorityUrl( array $record ): ?string {
		switch ( $record['provider'] ?? '' ) {
			case 'wikidata':
				return isset( $record['wikidataId'] ) ? 'https://www.wikidata.org/wiki/' . $record['wikidataId'] : null;
			case 'orcid':
				return isset( $record['orcid'] ) ? 'https://orcid.org/' . $record['orcid'] : null;
			case 'openalex':
				return isset( $record['providerId'] ) ? $record['providerId'] : null;
			case 'crossref':
				return isset( $record['doi'] ) ? 'https://doi.org/' . $record['doi'] : null;
			case 'openlibrary':
				return isset( $record['providerId'] ) ? 'https://openlibrary.org' . $record['providerId'] : null;
			case 'dblp':
				return isset( $record['providerId'] ) ? $record['providerId'] : null;
			default:
				return null;
		}
	}

	/**
	 * ExternalId statements for the record: canonical key => record field.
	 * Kind-specific: each subclass declares only the identifiers relevant to
	 * its entity type (a person has no DOI/ISBN, a work has no ORCID/VIAF).
	 *
	 * @return array<string,string> externalIds key => record field name
	 */
	abstract protected function externalIdRecordMap(): array;

	/**
	 * Builds the authority-ID statement specs present in the config map.
	 *
	 * @return array<string,\Wikibase\DataModel\DataValue> property id => DataValue
	 */
	protected function externalIdStatements( array $record ): array {
		$specs = [];
		foreach ( $this->externalIdRecordMap() as $key => $field ) {
			$propertyId = $this->config->externalIdPropertyIds()[$key] ?? null;
			if ( $propertyId === null || empty( $record[$field] ) ) {
				continue;
			}
			$specs[$propertyId] = new StringValue( (string)$record[$field] );
		}
		return $specs;
	}

	/**
	 * Canonical keys excluded from the base citation-metadata statements.
	 * Subclasses that write a field themselves (e.g. Special:AddSource
	 * writes the publisher as an ENTITY value, not the base string) return
	 * the key here so the base never emits the string statement.
	 *
	 * @return string[]
	 */
	protected function citationMetadataFieldExclusions(): array {
		return [];
	}

	/**
	 * Builds the citation-metadata statement specs present in the config map.
	 *
	 * @return array<string,\Wikibase\DataModel\DataValue>
	 */
	protected function citationMetadataStatements( array $record ): array {
		$specs = [];
		$map = [
			'givenName' => 'givenName',
			'familyName' => 'familyName',
			'publishedIn' => 'containerTitle',
			'publisher' => 'publisher',
			'pages' => 'pages',
			'volume' => 'volume',
			'issue' => 'issue',
		];
		foreach ( $map as $key => $field ) {
			if ( in_array( $key, $this->citationMetadataFieldExclusions(), true ) ) {
				continue;
			}
			$propertyId = $this->config->citationMetadataPropertyIds()[$key] ?? null;
			if ( $propertyId === null || empty( $record[$field] ) ) {
				continue;
			}
			$specs[$propertyId] = new StringValue( (string)$record[$field] );
		}
		return $specs;
	}

	/**
	 * Local item id whose label in $language matches exactly
	 * (case-insensitive), or null. Used by create-or-skip and by
	 * Special:AddSource's publisher-field resolution (harvested publisher
	 * string → existing publisher item). $language defaults to `en`; the
	 * AddSource flow passes the record's own language so a source labelled
	 * only in another language is still reused (chosen-language-only
	 * labels).
	 */
	protected function findItemIdByLabel( string $label, string $language = 'en' ): ?string {
		return ItemLabelLookup::findIdByLabel( $label, $language );
	}

	// ------------------------------------------------------------- entity autofill
	// The autofill-confirm flow: a fetched STRING for an entity-typed field
	// (publisher, journal, license, author, …) is matched against the
	// instance's items — exact label first, then fuzzy (EntityLabelMatcher).
	// A match PRE-FILLS the field and renders a confirmation banner
	// (entityconfirm.js: "we think this corresponds to {label} (Q#)" with
	// Yes / No, let me correct). No good match → the field stays empty and
	// the caller falls back to its plain hint flow.

	/**
	 * Resolves a fetched string to an existing item, or null when there is
	 * no good match (the caller keeps its current flow).
	 *
	 * @param string[] $classItemIds optional instance-of filter
	 * @return array{id:string,label:string,exact:bool}|null
	 */
	protected function resolveEntityField( string $fetched, array $classItemIds = [] ): ?array {
		$fetched = trim( $fetched );
		if ( $fetched === '' || preg_match( '/^Q[1-9]\d*$/i', $fetched ) === 1 ) {
			// Empty, or already an item id — nothing to resolve.
			return null;
		}
		$exact = $this->findItemIdByLabel( $fetched );
		if ( $exact !== null ) {
			return [
				'id' => $exact,
				'label' => $this->entityLabel( $exact ),
				'exact' => true,
			];
		}
		$match = ( new EntityLabelMatcher( null, $this->config->instanceOfPropertyId() ) )
			->findBestMatch( $fetched, $classItemIds );
		if ( $match !== null ) {
			return [
				'id' => $match['itemId'],
				'label' => $match['label'],
				'exact' => false,
			];
		}
		return null;
	}

	/**
	 * Confirmation banner for an entity field auto-filled from fetched
	 * source data: "{field} fetched from source: {value}, we think this
	 * corresponds to {label} ({id})." + [Yes, that's right] / [No, let me
	 * correct]. The field's input name goes in data-field (the rendered
	 * HTMLForm names are "wp" + field key); resources/entityconfirm.js wires
	 * the buttons — "No" clears the field and focuses the combobox.
	 */
	protected function entityConfirmHtml( string $inputName, string $fieldLabel, string $fetched, string $matchedLabel, string $matchedId ): string {
		$line = $this->msg( 'libresciencetools-entityconfirm-line' )
			->params( $fieldLabel, $fetched, $matchedLabel, $matchedId )
			->escaped();
		$yes = $this->msg( 'libresciencetools-entityconfirm-yes' )->escaped();
		$no = $this->msg( 'libresciencetools-entityconfirm-no' )->escaped();
		return '<div class="wb-entity-confirm" data-field="'
			. htmlspecialchars( $inputName, ENT_QUOTES, 'UTF-8' ) . '">'
			. '<span class="wb-entity-confirm-line">' . $line . '</span>'
			. '<span class="wb-entity-confirm-actions">'
			. '<button type="button" class="wb-entity-confirm-yes">' . $yes . '</button>'
			. '<button type="button" class="wb-entity-confirm-no">' . $no . '</button>'
			. '</span></div>';
	}

	/**
	 * English label of an item (best-effort; the id itself when missing) —
	 * for the confirmation banner copy.
	 */
	protected function entityLabel( string $itemId ): string {
		try {
			$item = WikibaseRepo::getEntityLookup()->getEntity( new ItemId( $itemId ) );
			if ( $item instanceof Item && $item->getLabels()->hasTermForLanguage( 'en' ) ) {
				return $item->getLabels()->getByLanguage( 'en' )->getText();
			}
		} catch ( \Throwable $e ) {
			// fall through
		}
		return $itemId;
	}

	/**
	 * The "Create it now" link for a parent field. The JS
	 * (ext.libreScienceTools.parentdialog) intercepts it and opens the real
	 * AddSource/AddCollective flow in a dialog; the href is the JS-off
	 * fallback.
	 */
	protected function parentCreateLink( string $field, string $parentKey, string $parentLabel, string $root = '' ): string {
		// Always the ADD page, never the current Update* page: the dialog
		// creates a new parent, and UpdateSource's subpage is a Q-id.
		$fallback = $parentKey === 'collective'
			? \SpecialPage::getTitleFor( 'AddCollective' )->getFullURL()
			: \SpecialPage::getTitleFor( 'AddSource', $parentKey )->getFullURL();
		return $this->msg( 'libresciencetools-source-parent-create', $parentLabel )->parse()
			. ' <a href="' . htmlspecialchars( $fallback ) . '"'
			. ' class="wb-parent-create"'
			. ' data-parent-class="' . htmlspecialchars( $parentKey ) . '"'
			. ' data-parent-label="' . htmlspecialchars( $parentLabel ) . '"'
			. ' data-parent-url="' . htmlspecialchars( $root ) . '"'
			. ' data-field="' . htmlspecialchars( $field ) . '">'
			. $this->msg( 'libresciencetools-source-parent-create-link' )->escaped()
			. '</a>';
	}

	/** @return string[] */
	protected function recordSummary( array $record ): array {
		$bits = [];
		// Only the kind-relevant identifiers (per-subclass externalIdRecordMap).
		foreach ( $this->externalIdRecordMap() as $field ) {
			if ( !empty( $record[$field] ) ) {
				$bits[] = (string)$record[$field];
			}
		}
		return $bits;
	}

	/**
	 * MW 1.43+ resolves the special-page description from the bare lowercase
	 * page name (strtolower( $this->mName )); our i18n uses the legacy
	 * `special-<name>` keys. Override to keep the pages listed on
	 * Special:SpecialPages (T360723 skips pages whose description message
	 * is disabled) and to render a proper page title — same pattern as
	 * Wikibase's SpecialWikibasePage.
	 */
	public function getDescription() {
		return $this->msg( 'special-' . strtolower( $this->getName() ) );
	}

	protected function getGroupName(): string {
		return 'wikibase';
	}
}
