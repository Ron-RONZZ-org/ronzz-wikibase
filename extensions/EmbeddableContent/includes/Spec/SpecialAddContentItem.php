<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Spec;

use DataValues\StringValue;
use DataValues\TimeValue;
use EmbeddableContent\Content\FragmentSanitizer;
use EmbeddableContent\Content\MathRenderer;
use EmbeddableContent\Content\PayloadCodec;
use EmbeddableContent\EmbeddableContentConfig;
use EmbeddableContent\Fields\EntityCombobox;
use EmbeddableContent\Media\FileEntity;
use EmbeddableContent\Spec\ItemIdList;
use MediaWiki\HTMLForm\HTMLForm;
use MediaWiki\SpecialPage\SpecialPage;
use Wikibase\DataModel\Entity\EntityIdValue;
use Wikibase\DataModel\Entity\Item;
use Wikibase\DataModel\Entity\ItemId;
use Wikibase\DataModel\Services\Statement\GuidGenerator;
use Wikibase\DataModel\Snak\PropertyValueSnak;
use DataValues\MonolingualTextValue;
use Wikibase\Repo\WikibaseRepo;

/**
 * Base class for the three content-creation pages. Holds ~80% of the logic
 * (issue #6 §4.1): label, payload, uniform provenance block; the kind is
 * implied by the page, there is no selector. Authors/sources must exist
 * beforehand — saving creates one item with zero nested entity writes.
 *
 * @license GPL-2.0-or-later
 */
abstract class SpecialAddContentItem extends SpecialPage {

	/** @var EmbeddableContentConfig */
	protected $config;

	public function __construct( string $pageName ) {
		parent::__construct( $pageName );
		$this->config = new EmbeddableContentConfig(
			$this->getConfig()->get( 'EmbeddableContentConfig' )
		);
	}

	/** Kind key: quotation | code | math */
	abstract protected function getKind(): string;

	public function execute( $subPage ) {
		// Standard special-page header plumbing (title from getDescription(),
		// noindex + article-related=false); required or the page renders an
		// empty <h1>/<title>.
		$this->setHeaders();
		$this->getOutput()->addModuleStyles( 'ext.embeddableContent.embed' );
		$this->getOutput()->addModules( 'ext.embeddableContent.entitysuggest' );
		if ( $this->getKind() === 'quotation' ) {
			// X + confirmation dialog on the translation rows' delete control.
			$this->getOutput()->addModules( 'ext.embeddableContent.translations' );
		}
		$form = HTMLForm::factory( 'ooui', $this->buildFields(), $this->getContext() );
		$form->setTitle( $this->getPageTitle() )
			->setSubmitTextMsg( 'embeddablecontent-add-submit' )
			->setSubmitCallback( [ $this, 'onSubmit' ] )
			->setSubmitID( 'wb-embed-add-form' );
		$form->show();
		$this->addContentPreviewBox();
		$this->maybeWireAddMorePopup();
	}

	/**
	 * On the "Add more" return trip (?addmore=1&created=<Qid>) the previous
	 * submit carries the created item id — render a success popup with the
	 * just-added item's preview and the entity actions (Edit content /
	 * Copy Embed code / Copy citation), so the contributor sees what landed
	 * while the form is ready for the next item.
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
		}
		$this->getOutput()->addModules( 'ext.embeddableContent.addmore' );
	}

	/** The Update* page that edits this kind, or null when it has none. */
	protected function updatePageName(): ?string {
		return [
			'quotation' => 'UpdateQuotation',
			'math' => 'UpdateMath',
			'code' => 'UpdateCodeSnippet',
		][$this->getKind()] ?? null;
	}

	/**
	 * The Add* page that owns this kind's creation form. Resolved by name
	 * (not `getPageTitle()`) because the Update* subclasses inherit this
	 * method and must return the Add page, not their own title.
	 */
	protected function addPageName(): ?string {
		return [
			'quotation' => 'AddQuotation',
			'math' => 'AddMath',
			'code' => 'AddCodeSnippet',
		][$this->getKind()] ?? null;
	}

	/**
	 * The Update* page URL for the just-added item (the "Add more" popup's
	 * primary button), or null when the kind has no Update page. The
	 * fromaddmore marker makes the Update form return here on submit (the
	 * popup reopens with the just-edited item) and on cancel — the AddSource
	 * law-flow contract.
	 */
	protected function addMoreEditUrl( string $itemId ): ?string {
		$updatePage = $this->updatePageName();
		if ( $updatePage === null ) {
			return null;
		}
		// Carry the addmore state (the just-added item id + the shared
		// provenance fields) on the Edit URL, so the Update form can return
		// to the SAME reopened state on cancel — not the generic
		// `?addmore=1` page (the reported bug).
		$params = [ 'fromaddmore' => '1' ] + $this->addMoreCarry( $itemId );
		return SpecialPage::getTitleFor( $updatePage, $itemId )->getFullURL( $params );
	}

	/**
	 * The addmore return-state carry: the just-added item id (`created`) and
	 * the shared provenance values. Read from the query string (the popup
	 * page) or the wp-prefixed POST fields (an Update form re-render after a
	 * validation error).
	 *
	 * @return array<string,string>
	 */
	protected function addMoreCarry( string $itemId ): array {
		$request = $this->getRequest();
		$carry = [ 'created' => $itemId ];
		foreach ( self::CARRY_OVER_FIELDS as $name ) {
			$value = trim( (string)$request->getVal(
				$name,
				(string)$request->getVal( 'wp' . $name, '' )
			) );
			if ( $value !== '' ) {
				$carry[$name] = $value;
			}
		}
		return $carry;
	}

	/**
	 * The URL the Update* form (opened from the "Add more" popup) returns to
	 * on submit/cancel: this Add* page with ?addmore=1, the just-edited
	 * item's id (`created`) so its success popup reopens, and the carried
	 * provenance fields. Null when the kind has no Update page.
	 *
	 * @param array<string,string> $carry created + carried field values
	 */
	protected function updateAddMoreReturnUrl( array $carry = [] ): ?string {
		$addPage = $this->addPageName();
		if ( $addPage === null || $this->updatePageName() === null ) {
			return null;
		}
		$params = [ 'addmore' => '1' ];
		$created = trim( (string)( $carry['created'] ?? '' ) );
		if ( $created !== '' ) {
			$params['created'] = $created;
		}
		foreach ( self::CARRY_OVER_FIELDS as $name ) {
			$value = trim( (string)( $carry[$name] ?? '' ) );
			if ( $value !== '' ) {
				$params[$name] = $value;
			}
		}
		return SpecialPage::getTitleFor( $addPage )->getFullURL( $params );
	}

	/** @var \EmbeddableContent\Flow\SpecialContentFlowService|null lazily built */
	private ?\EmbeddableContent\Flow\SpecialContentFlowService $flow = null;

	/**
	 * The shared entity-mode pipeline (the same service the
	 * action=addspecialcontent API module runs): the item is built and saved
	 * here, so the browser form and the API can never drift.
	 */
	protected function contentFlow(): \EmbeddableContent\Flow\SpecialContentFlowService {
		$this->flow ??= \MediaWiki\MediaWikiServices::getInstance()
			->get( 'EmbeddableContent.SpecialContentFlowService' );
		return $this->flow;
	}

	/**
	 * The shared live-preview box for the three content forms (math,
	 * quotation, code snippet). The module renders the typed content by kind
	 * and appends the item's `attributed to` / `source` labels, so the
	 * contributor sees the same content + provenance the saved item will
	 * render. The math notes keep their ABOVE / BELOW placement; the other
	 * kinds simply have no note fields and the wrappers stay hidden.
	 */
	protected function addContentPreviewBox(): void {
		$this->getOutput()->addModules( 'ext.embeddableContent.contentformpreview' );
		$this->getOutput()->addJsConfigVars( 'wbContentPreviewKind', $this->getKind() );
		// The preview shows the PRE-content Note (above), the rendered Content,
		// then the POST-content Note (below) — mirroring the render order of
		// `{{#content:}}` and the embed surfaces. Each note block stays hidden
		// until a note is present.
		$this->getOutput()->addHTML(
			'<div id="wb-form-preview-box" class="wb-form-preview-box" hidden>'
			. '<div id="wb-form-preview-title" class="wb-form-preview-title">'
			. $this->msg( 'embeddablecontent-add-math-preview-label' )->escaped()
			. '</div>'
			. '<div id="wb-form-preview-prenote-wrap" class="wb-form-preview-note-wrap" hidden>'
			. '<div class="wb-form-preview-note-title">'
			. $this->msg( 'embeddablecontent-add-prenote' )->escaped()
			. '</div><div id="wb-form-preview-prenote" class="wb-form-preview-note"></div>'
			. '</div>'
			. '<div id="wb-form-preview-content" class="wb-form-preview-content"></div>'
			. '<div id="wb-form-preview-note-wrap" class="wb-form-preview-note-wrap" hidden>'
			. '<div class="wb-form-preview-note-title">'
			. $this->msg( 'embeddablecontent-add-note' )->escaped()
			. '</div><div id="wb-form-preview-note" class="wb-form-preview-note"></div>'
			. '</div>'
			. '<div id="wb-form-preview-provenance" class="wb-form-preview-provenance" hidden></div>'
			. '</div>'
		);
	}

	protected function buildFields(): array {
		// Carry-over prefill (the "Add more" return trip): the previous
		// item's provenance fields arrive as query params (?addmore=1&…)
		// and become the defaults of the reopened form — label and payload
		// are deliberately excluded (label resets to the default prefill,
		// payload to empty), so the user only types the new content.
		$carry = $this->carryOverParams();
		$fields = [
			'label' => [
				'type' => 'text',
				'label-message' => 'embeddablecontent-add-label',
				'required' => true,
				'maxlength' => 250,
				// Class-disambiguation prefill, the AddSource convention:
				// "(quotation)" / "(code snippet)" / "(math snippet)" — the
				// user types the content text in front of it. The reset
				// target of the "Add more" flow.
				'default' => $this->msg( $this->labelDefaultMessageKey() )->text(),
			],
		];

		// The math PRE-CONTENT note (rich wikitext: [[File:…]], links,
		// emphasis, $…$). It sits directly ABOVE the Content field, mirroring
		// where it renders; optional.
		if ( $this->getKind() === 'math' && $this->config->preNotePropertyId() !== null ) {
			$fields['preNote'] = [
				'type' => 'textarea',
				'label-message' => 'embeddablecontent-add-prenote',
				'rows' => 5,
				'help-message' => 'embeddablecontent-add-prenote-help',
			];
		}

		$fields['payload'] = [
			'type' => 'textarea',
			'label-message' => $this->getKind() === 'quotation'
				? 'embeddablecontent-add-quotation-payload'
				: 'embeddablecontent-add-payload',
			'required' => true,
			'rows' => 8,
		];

		// The math Content-format toggle sits directly BELOW the Content
		// field: KaTeX (the default) treats the payload as LaTeX; Wikitext
		// parses it as wikitext (formula tables, links, $…$). The submitted
		// VALUES stay `katex` / `wikitext` (see flowRecordFromForm); the
		// stored marker is unchanged. Only rendered when the instance has the
		// marker vocabulary.
		if ( $this->getKind() === 'math' && $this->config->contentIsWikitextPropertyId() !== null ) {
			$fields['contentIsWikitext'] = [
				'type' => 'radio',
				'label-message' => 'embeddablecontent-add-content-format',
				'options-messages' => [
					'embeddablecontent-add-content-format-katex' => 'katex',
					'embeddablecontent-add-content-format-wikitext' => 'wikitext',
				],
				'default' => 'katex',
				'help-message' => 'embeddablecontent-add-content-is-wikitext-help',
				'cssclass' => 'wb-content-format',
			];
		}

		// The math POST-CONTENT note (rich wikitext, same vocabulary as the
		// pre-content note). It sits below the Content field (and below the
		// Content-format toggle when present); optional.
		if ( $this->getKind() === 'math' && $this->config->notePropertyId() !== null ) {
			$fields['note'] = [
				'type' => 'textarea',
				'label-message' => 'embeddablecontent-add-note',
				'rows' => 5,
				'help-message' => 'embeddablecontent-add-note-help',
			];
		}

		if ( $this->getKind() === 'quotation' ) {
			// All Wikibase-supported languages (500+), not just the
			// config fallbacks: combobox = pick from the list or type a code.
			$languageNames = \MediaWiki\MediaWikiServices::getInstance()
				->getLanguageNameUtils()
				->getLanguageNames();
			$fields['language'] = [
				'type' => 'combobox',
				'label-message' => 'embeddablecontent-add-language',
				'options' => array_flip( $languageNames ),
				'default' => $this->getLanguage()->getCode(),
			];
			// "Add translation": the ORIGINAL stays the payload above; each
			// added row is a {language, translated text} pair stored as a
			// monolingual `translation` claim. The cloner primitive gives the
			// add/remove controls + array submission; resources/translations.js
			// turns the delete control into an X with a confirmation dialog.
			if ( $this->config->translationPropertyId() !== null ) {
				$fields['translations'] = \EmbeddableContent\Fields\TranslationCloner::spec(
					array_flip( $languageNames )
				);
			}
		} elseif ( $this->getKind() === 'code' ) {
			// Programming-language picker for code snippets: a combobox like
			// the quotation Language field — type to filter the configured
			// lexers, or pick one from the list. A select widget offered no
			// typing at all and rendered an empty (unusable) dropdown when
			// the instance config carried no lexers.
			$lexers = [];
			foreach ( array_keys( $this->config->lexerItemIds() ) as $lexer ) {
				$lexers[$lexer] = $lexer;
			}
			$fields['lexer'] = [
				'type' => 'combobox',
				'label-message' => 'embeddablecontent-field-programmingLanguage',
				'options' => $lexers,
				'default' => 'text',
			];
		}

		// Uniform provenance block (issue #6 §4.1). Issue #7: the plain
		// item-id fields are class-scoped entity search+autofill comboboxes
		// (the shared Fields\EntityCombobox builder); the submitted value
		// stays an item id (parseOptionalItemId unchanged).
		//
		// `attributedTo` is the author/performer — a person, organization,
		// group or other agent — so its suggestions are scoped to the
		// instance's agent classes. Without the scope, typing a name suggested
		// every item on the instance (e.g. a `document` source item such as
		// Q2413). The `source` field points at a work or the person/agent
		// who said it, so its suggestions are restricted to items whose
		// `wikibase` sitelink is a Source:/Person:/Agent: page (the
		// namespace filter on action=entitysearch); typed Q-ids still work.
		$agentClassIds = array_values( $this->config->agentClasses() );
		$sourceNamespaces = array_values( array_filter( [
			defined( 'NS_SOURCE' ) ? NS_SOURCE : null,
			defined( 'NS_PERSON' ) ? NS_PERSON : null,
			defined( 'NS_AGENT' ) ? NS_AGENT : null,
		], static fn ( $id ): bool => $id !== null ) );
		$entityCombobox = static function (
			string $messageKey,
			bool $required,
			bool $multi = false,
			array $classIds = [],
			array $extra = []
		): array {
			return EntityCombobox::spec( $messageKey, $classIds, $multi, array_merge( [
				'required' => $required,
				'help-message' => $multi
					? 'embeddablecontent-entityid-multiple-hint'
					: 'embeddablecontent-add-entityid-help',
			], $extra ) );
		};
		// Author-name panel ("adopt the AddSource logic"): paste the author
		// names, click Search and confirm every match before saving. The
		// confirmed ids are merged into `attributedTo`; the combobox stays
		// below for direct Q-id entry. The server half is Flow\PersonPanel
		// (shared with AddSource/AddCollective).
		$this->getOutput()->addModules( 'ext.embeddableContent.authorsearch' );
		// The create dialog runs the real AddPerson/AddCollective page in a
		// same-origin iframe; its styles (and the frame's message listener)
		// live in the shared parent-dialog module.
		$this->getOutput()->addModules( 'ext.embeddableContent.parentdialog' );
		$this->getOutput()->addJsConfigVars(
			'wbAuthorCollectiveClasses',
			\EmbeddableContent\Fields\PersonPanelFields::collectiveClasses(
				$this->config,
				fn ( string $key ): string => $this->msg( $key )->text()
			)
		);
		$fields += \EmbeddableContent\Fields\PersonPanelFields::spec(
			'author',
			'author',
			'wpattributedTo',
			[
				'names' => 'embeddablecontent-source-field-authornames',
				'namesHelp' => 'embeddablecontent-source-field-authornames-help',
				'search' => 'embeddablecontent-source-field-authorsearch',
			],
			$this->getContext()
		);
		$fields += [
			'attributedTo' => $entityCombobox(
				'embeddablecontent-add-attributedto',
				false,
				// Several authors per item (one `attributed to` statement
				// each): the author-name panel confirms a list, and a
				// quotation can legitimately have several authors.
				true,
				$agentClassIds
			),
			'sourceUrl' => [
				'type' => 'url',
				'label-message' => 'embeddablecontent-add-sourceurl',
			],
			'source' => $entityCombobox(
				'embeddablecontent-add-source',
				false,
				true,
				[],
				[ 'wbNamespaces' => $sourceNamespaces ]
			),
			'date' => [
				'type' => 'text',
				'label-message' => 'embeddablecontent-add-date',
				'placeholder' => 'YYYY-MM-DD',
				'help-message' => 'embeddablecontent-add-date-help',
			],
		];

		// A quotation needs an author OR a source; when the author is blank
		// and the source has exactly one author, the author is inherited on
		// save (QuotationSourceAuthor). The field is therefore optional — the
		// server enforces the either-or rule with a clear form error.
		if ( $this->getKind() === 'quotation' ) {
			$fields['attributedTo']['help-message'] = 'embeddablecontent-add-attributedto-help';
		}

		// Content-subject entity fields (issue follow-up): math 'describes'
		// (what the expression is about), code 'implementation of' (the
		// algorithm/concept the code implements). Optional, multi-value
		// entity comboboxes — an expression can describe several concepts,
		// code can implement several algorithms.
		if ( $this->getKind() === 'math' && $this->config->describesPropertyId() !== null ) {
			$fields['describes'] = $entityCombobox( 'embeddablecontent-add-describes', false, true );
			// A File: entity is never the concept an expression is about:
			// the suggestions exclude them, and flowRecordFromForm() rejects
			// a typed id (the autocomplete is a convenience, not the gate).
			$fields['describes']['wbExcludeFileItems'] = true;
		} elseif ( $this->getKind() === 'code' && $this->config->implementationOfPropertyId() !== null ) {
			$fields['implementationOf'] = $entityCombobox( 'embeddablecontent-add-implementationof', false, true );
		}

		// Additional semantic statements (the cloner): Add* starts empty,
		// Update* prefills the item's non-managed supported statements. The
		// property combobox options come from the instance's property
		// catalog; the datatype map drives the value combobox switch.
		$catalog = \MediaWiki\MediaWikiServices::getInstance()
			->get( 'EmbeddableContent.PropertyCatalog' )
			->options( $this->getLanguage()->getCode() );
		$this->getOutput()->addJsConfigVars( 'wbAdditionalStatementDatatypes', $catalog['datatypes'] );
		$this->getOutput()->addModules( 'ext.embeddableContent.additionalstatements' );
		$fields += \EmbeddableContent\Fields\AdditionalStatementsCloner::spec( [], $catalog['options'] );

		// Carry-over defaults (Add-more flow): applied AFTER the field
		// builders so the request values win over the builder defaults
		// (e.g. the language/lexer combobox defaults).
		foreach ( $carry as $name => $value ) {
			if ( isset( $fields[$name] ) && $value !== '' ) {
				$fields[$name]['default'] = $value;
			}
		}

		// Second submit button "Add more": creates the item, then reopens
		// this page with every input carried over except label (reset to
		// the default prefill) and payload — rapid entry of several items
		// from the same source/author. Distinguishable from the main
		// "Save item" button by the wpaddmore request value. (HTMLForm's
		// additional-submit type is 'submit' — HTMLSubmitField; the
		// 'buttonlabel' fallback covers a renderer that ignores
		// 'buttonlabel-message'.)
		$fields['addMore'] = [
			'type' => 'submit',
			'buttonlabel-message' => 'embeddablecontent-add-more',
			'buttonlabel' => $this->msg( 'embeddablecontent-add-more' )->text(),
		];
		// URL query-param prefill (deep links): a field named in the query
		// takes that value as its default (the SpecialAddExternalEntity
		// applyRequestPrefill contract — the content forms accept it too).
		return \EmbeddableContent\Spec\RequestPrefill::apply(
			$fields,
			$this->getRequest()->getQueryValues()
		);
	}

	/**
	 * The label default prefill, per kind — the parenthetical class
	 * disambiguation, matching the AddSource " ({Class})" label convention.
	 */
	private function labelDefaultMessageKey(): string {
		return 'embeddablecontent-add-label-default-' . $this->getKind();
	}

	/**
	 * Whether this request is the "Add more" return trip
	 * (?addmore=1 + carried field params) — only then do the request
	 * values prefill the form (a plain page load keeps the builder
	 * defaults).
	 *
	 * @return array<string,string>
	 */
	private function carryOverParams(): array {
		if ( $this->getRequest()->getVal( 'addmore' ) !== '1' ) {
			return [];
		}
		$out = [];
		foreach ( self::CARRY_OVER_FIELDS as $name ) {
			$value = trim( (string)$this->getRequest()->getVal( $name, '' ) );
			if ( $value !== '' ) {
				$out[$name] = $value;
			}
		}
		return $out;
	}

	/**
	 * Field names carried over between "Add more" submissions.
	 *
	 * Provenance (who/where/when) is shared by a batch of items, so it is
	 * carried. The content-subject fields (math `describes`, code
	 * `implementationOf`) are NOT: each new expression/code snippet is about
	 * its own concepts, and keeping the previous item's subject list made a
	 * quick entry run silently attach the wrong describes/implementation-of
	 * statements.
	 */
	protected const CARRY_OVER_FIELDS = [
		'attributedTo', 'source', 'sourceUrl', 'date',
		'language', 'lexer',
	];

	/**
	 * @param array $data
	 * @return bool|string true on success, error string otherwise
	 */
	public function onSubmit( array $data ) {
		// The submit creates items (and the "Add more" path re-submits):
		// login-gated like the other Add* write surfaces (the page LOADS
		// stay open — an anonymous visitor can read the form).
		if ( $this->getUser()->isAnon() ) {
			return $this->msg( 'embeddablecontent-add-error-anon' )->text();
		}
		$label = trim( (string)$data['label'] );
		$payload = trim( (string)$data['payload'] );
		if ( $label === '' || $payload === '' ) {
			return $this->msg( 'embeddablecontent-add-error-required' )->text();
		}
		// The math delimiter stripping and the multi-line backslash-escaping
		// happen in the shared SpecialContentFlowService (the action=addspecialcontent
		// contract) — the payload is passed raw.

		$classId = $this->config->classIds()[$this->getKind()] ?? null;
		$payloadPropertyId = $this->config->payloadPropertyIds()[$this->getKind()] ?? null;
		if ( $classId === null || $payloadPropertyId === null ) {
			return $this->msg( 'embeddablecontent-add-error-config' )->text();
		}

		// Convert the browser form's values into the flow record (the
		// action=addspecialcontent vocabulary). Validation of the
		// browser-only fields — quotation language code, code lexer,
		// entity ids, URL, date — lives in flowRecordFromForm(), shared
		// with the Special:Update* content pages, so the Add and the
		// Update forms can never drift.
		$converted = $this->flowRecordFromForm( $data );
		if ( $converted['error'] !== null ) {
			return $converted['error'];
		}
		$kind = $converted['kind'];
		$flowRecord = $converted['record'];

		$panelError = $this->applyAuthorPanel( $data, $flowRecord );
		if ( $panelError !== null ) {
			return $panelError;
		}

		// A blank quotation author is inherited from the union of every
		// source's authors (see QuotationSourceAuthor).
		if ( $kind === 'quotation' ) {
			QuotationSourceAuthor::inherit(
				$flowRecord,
				WikibaseRepo::getEntityLookup(),
				$this->config->provenancePropertyIds()['attributedTo'] ?? null,
				static function ( string $source, string $error ): void {
					\MediaWiki\Logger\LoggerFactory::getInstance( 'EmbeddableContent' )->warning(
						'QuotationSourceAuthor: could not load source {source}: {error}',
						[ 'source' => $source, 'error' => $error ]
					);
				}
			);
		}

		$error = $this->contentFlow()->prepare( $kind, $flowRecord, true );
		if ( $error !== null ) {
			return $this->msg( 'embeddablecontent-add-error-save' )->text() . ' ' . $error;
		}
		try {
			$item = $this->contentFlow()->buildItem( $kind, $flowRecord );
			$store = WikibaseRepo::getEntityStore();
			$summary = $this->msg( 'embeddablecontent-add-edit-summary', $label )->inContentLanguage()->text();
			$store->saveEntity( $item, $summary, $this->getUser(), EDIT_NEW );
			// The first save assigns the item id; statements must carry
			// GUIDs or the entity page renders them as empty edit-mode rows
			// for logged-in users (the client matches statements to the DOM
			// by GUID).
			\EmbeddableContent\Flow\StatementGuidAssigner::ensureGuids(
				$item,
				new \Wikibase\DataModel\Services\Statement\GuidGenerator()
			);
			$store->saveEntity( $item, $summary, $this->getUser(), EDIT_UPDATE );
		} catch ( \Exception $e ) {
			return $this->msg( 'embeddablecontent-add-error-save' )->text();
		}

		// The Source: / Person: "Quotations" auto-link must refresh when a
		// quotation with a source/author lands (the linked item's own
		// revision did not change, so the parser-cache dependency never
		// fires) — invalidate the linked classic pages, best-effort.
		$invalid = [];
		foreach ( [ 'source', 'attributedTo' ] as $field ) {
			if ( isset( $flowRecord[$field] ) && $flowRecord[$field] !== '' ) {
				$invalid[] = $flowRecord[$field];
			}
		}
		if ( $invalid !== [] ) {
			\EmbeddableContent\Spec\QuotationLookup::invalidateClassicPages( $invalid );
		}

		$this->createdItemId = $item->getId();
		// Modern HTMLForm has no onSuccess step — redirect to the created
		// item here, otherwise the page just renders empty after submit.
		// The "Add more" button instead reopens this page with the
		// provenance inputs carried over (label + payload excluded).
		// HTMLForm keeps the field key's casing in the request name:
		// 'addMore' → 'wpaddMore'.
		if ( $this->getRequest()->getVal( 'wpaddMore' ) !== null ) {
			$this->getOutput()->redirect( $this->addMoreUrl( $data ) );
			return true;
		}
		$this->onSubmitSuccess();
		return true;
	}

	/**
	 * The "Add more" return-trip URL: this page with ?addmore=1 and the
	 * previous submission's provenance fields as query params (the label
	 * resets to the default prefill, the payload to empty).
	 *
	 * @param array<string,mixed> $data
	 */
	private function addMoreUrl( array $data ): string {
		$carry = [];
		// The created item rides the return trip so the reopened form can
		// pop up its preview (maybeWireAddMorePopup).
		if ( $this->createdItemId !== null ) {
			$carry['created'] = $this->createdItemId->getSerialization();
		}
		foreach ( self::CARRY_OVER_FIELDS as $name ) {
			$value = trim( (string)( $data[$name] ?? '' ) );
			if ( $value !== '' ) {
				$carry[$name] = $value;
			}
		}
		return $this->updateAddMoreReturnUrl( $carry )
			?? $this->getPageTitle()->getFullURL( [ 'addmore' => '1' ] );
	}

	public function onSubmitSuccess() {
		$title = WikibaseRepo::getEntityTitleStoreLookup()->getTitleForId( $this->createdItemId );
		$this->getOutput()->redirect( $title ? $title->getFullURL() : $this->getPageTitle()->getFullURL() );
	}

	/**
	 * Apply the author-name panel (the AddSource author panel's logic) to the
	 * content flow record: parse the pasted names, create/reuse the decided
	 * Persons/collectives and merge their ids into `attributedTo`. Every
	 * parsed name must have an explicit decision — the panel blocks submit,
	 * this is the server-side safety net (and the JS-off path).
	 *
	 * Runs on Add AND Update (shared form): a blank panel is a no-op, so an
	 * update keeps the stored authors.
	 *
	 * @param array<string,mixed> $data the submitted form data
	 * @param array<string,mixed> $record the flow record (mutated)
	 */
	protected function applyAuthorPanel( array $data, array &$record ): ?string {
		$result = $this->personPanel()->apply(
			'author',
			$data,
			$this->getUser(),
			$this->msg( 'embeddablecontent-person-create-summary' )->inContentLanguage()->text(),
			[ 'person', 'collective' ],
			true
		);
		if ( $result['error'] !== null ) {
			return $result['error'];
		}
		if ( $result['errorKey'] !== null ) {
			return $this->msg( $result['errorKey'] )->text();
		}
		foreach ( $result['warnings'] as $warning ) {
			\MediaWiki\Logger\LoggerFactory::getInstance( 'EmbeddableContent' )->warning(
				'author-panel: {warning}',
				[ 'warning' => $warning ]
			);
		}
		if ( $result['ids'] === [] ) {
			return null;
		}
		$ids = ItemIdList::split( (string)( $record['attributedTo'] ?? '' ) );
		foreach ( $result['ids'] as $id ) {
			if ( !in_array( $id, $ids, true ) ) {
				$ids[] = $id;
			}
		}
		$record['attributedTo'] = implode( ', ', $ids );
		return null;
	}

	/** @var \EmbeddableContent\Flow\PersonPanel|null */
	private $personPanel = null;

	private function personPanel(): \EmbeddableContent\Flow\PersonPanel {
		if ( $this->personPanel === null ) {
			$this->personPanel = \MediaWiki\MediaWikiServices::getInstance()
				->get( 'EmbeddableContent.PersonPanel' );
		}
		return $this->personPanel;
	}

	/**
	 * Converts the Add\* / Update\* content form's submitted values into a
	 * flow
	 * record — the action=addspecialcontent / SpecialContentFlowService
	 * vocabulary — validating the browser-only fields along the way: the
	 * quotation language code, the code lexer (outside the configured
	 * lexers is a hard error, never a silent drop), entity-id fields, the
	 * http(s) source URL and the YYYY-MM-DD date. The math delimiter
	 * stripping and the multi-line backslash-escaping stay in the flow
	 * service (prepare()), so the payload is passed raw.
	 *
	 * Shared by the create submit (SpecialAddContentItem::onSubmit) and the
	 * update submit (SpecialUpdateContentItem::onUpdateSubmit) — the two
	 * forms can never drift. On UPDATE the label and payload may be blank
	 * (no-clobber: a blank managed field keeps the existing statement), so
	 * only present non-empty values land in the record; the required-on-
	 * create rules stay in the form fields and in the flow service.
	 *
	 * @param array<string,mixed> $data HTMLForm data (field keys: label,
	 *  payload, labelLanguage, language, lexer, attributedTo, sourceUrl,
	 *  source, date, describes, implementationOf)
	 * @return array{record: array<string,mixed>, kind: string, error: ?string}
	 */
	protected function flowRecordFromForm( array $data ): array {
		$kind = $this->getKind() === 'code' ? 'code-snippet' : $this->getKind();
		$record = [
			'label' => trim( (string)( $data['label'] ?? '' ) ),
			'content' => trim( (string)( $data['payload'] ?? '' ) ),
			'labelLanguage' => (string)( $data['labelLanguage'] ?? $this->getLanguage()->getCode() ),
		];
		$record['additionalStatements'] = is_array( $data['additionalStatements'] ?? null )
			? $data['additionalStatements']
			: [];
		// The math accompanying notes (rich wikitext). Passed raw — the flow
		// service escapes them at rest and writes them only for math items.
		// `preNote` renders above the expression; `note` below it.
		foreach ( [ 'note', 'preNote' ] as $noteField ) {
			$note = trim( (string)( $data[$noteField] ?? '' ) );
			if ( $note !== '' ) {
				$record[$noteField] = $note;
			}
		}
		if ( $kind === 'math' ) {
			// Present-empty manages the marker on update: choosing KaTeX
			// clears it. The flow's no-clobber rule keeps an omitted key
			// untouched (an API partial update).
			$format = (string)( $data['contentIsWikitext'] ?? '' );
			$record['contentIsWikitext'] = $format === 'wikitext' ? '1' : '';
		}
		$errors = [];

		// The quotation language combobox accepts any of the 500+ languages;
		// reject garbage codes instead of letting Wikibase fail on save.
		if ( $kind === 'quotation' ) {
			$language = (string)( $data['language'] ?? $this->getLanguage()->getCode() );
			if ( !\MediaWiki\MediaWikiServices::getInstance()->getLanguageNameUtils()->isValidCode( $language ) ) {
				$errors[] = $this->msg( 'embeddablecontent-add-error-badlanguage' )->text();
			} else {
				$record['language'] = $language;
			}
			// The cloner always submits the field (possibly empty): the
			// submitted set is authoritative, so removing every row clears the
			// item's translations. The rows are validated/normalized by the
			// flow service (shared with the API).
			$record['translations'] = is_array( $data['translations'] ?? null )
				? $data['translations']
				: [];
		}

		// The code-snippet lexer combobox accepts free typing (Pygments-style
		// names are lowercase — normalize before comparing). A value outside
		// the configured lexers is a hard error: silently skipping the
		// programming-language statement would drop user input.
		if ( $kind === 'code-snippet' ) {
			$lexer = strtolower( trim( (string)( $data['lexer'] ?? '' ) ) );
			if ( $lexer !== '' ) {
				$languageItemId = $this->config->lexerItemIds()[$lexer] ?? null;
				if ( $languageItemId === null ) {
					$errors[] = $this->msg( 'embeddablecontent-add-error-badlexer', $data['lexer'] )->text();
				} else {
					$record['programmingLanguage'] = $languageItemId;
				}
			}
		}

		// `source` is a LIST (a quotation can cite several works) and
		// `attributedTo` is a LIST — the author panel confirms several names
		// (one `attributed to` statement each).
		$sourceResult = $this->splitItemIds( (string)( $data['source'] ?? '' ), 'source' );
		if ( $sourceResult['error'] !== null ) {
			$errors[] = $sourceResult['error'];
		} elseif ( $sourceResult['ids'] !== [] ) {
			$record['source'] = implode( ', ', array_map(
				static fn ( ItemId $id ): string => $id->getSerialization(),
				$sourceResult['ids']
			) );
		}
		$authorResult = $this->splitItemIds( (string)( $data['attributedTo'] ?? '' ), 'attributed to' );
		if ( $authorResult['error'] !== null ) {
			$errors[] = $authorResult['error'];
		} elseif ( $authorResult['ids'] !== [] ) {
			$record['attributedTo'] = implode( ', ', array_map(
				static fn ( ItemId $id ): string => $id->getSerialization(),
				$authorResult['ids']
			) );
		}

		$sourceUrl = trim( (string)( $data['sourceUrl'] ?? '' ) );
		if ( $sourceUrl !== '' ) {
			$validated = ( new FragmentSanitizer() )->validateUrl( $sourceUrl );
			if ( $validated === null ) {
				$errors[] = $this->msg( 'embeddablecontent-add-error-badurl' )->text();
			} else {
				$record['sourceUrl'] = $validated;
			}
		}

		$date = trim( (string)( $data['date'] ?? '' ) );
		if ( $date !== '' && $this->parseDate( $date ) === null ) {
			$errors[] = $this->msg( 'embeddablecontent-add-error-baditemid', 'date' )->text();
		} elseif ( $date !== '' ) {
			$record['date'] = $date;
		}

		// Content-subject fields: math 'describes', code 'implementation of'.
		foreach ( [
			'math' => [ 'describes', 'describes' ],
			'code-snippet' => [ 'implementationOf', 'implementation of' ],
		] as $subjectKind => [ $field, $label ] ) {
			if ( $kind !== $subjectKind ) {
				continue;
			}
			$propertyGated = $subjectKind === 'math'
				? $this->config->describesPropertyId() !== null
				: $this->config->implementationOfPropertyId() !== null;
			if ( !$propertyGated ) {
				continue;
			}
			$result = $this->splitItemIds( (string)( $data[$field] ?? '' ), $label );
			if ( $result['error'] !== null ) {
				$errors[] = $result['error'];
			} elseif ( $result['ids'] !== [] ) {
				$record[$field] = implode( ', ', array_map(
					static fn ( ItemId $id ): string => $id->getSerialization(),
					$result['ids']
				) );
				if ( $field === 'describes' ) {
					$fileItems = FileEntity::fileItemIds( $record[$field] );
					if ( $fileItems !== [] ) {
						$errors[] = $this->msg(
							'embeddablecontent-add-error-file-describes',
							implode( ', ', $fileItems )
						)->text();
					}
				}
			}
		}

		return [ 'record' => $record, 'kind' => $kind, 'error' => $errors === [] ? null : $errors[0] ];
	}

	protected function parseOptionalItemId( string $input ): ?ItemId {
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
	 * Parses a multi-valued entity-field input (comma/semicolon-separated
	 * item ids). Empty input → no ids; a non-empty input with ANY invalid
	 * element is an error (returned as a user-facing message string), so a
	 * typo in one id never silently drops statements.
	 *
	 * @return array{ids: ItemId[], error: ?string}
	 */
	protected function splitItemIds( string $input, string $fieldLabel ): array {
		$candidates = ItemIdList::split( $input );
		if ( $candidates === [] ) {
			return [ 'ids' => [], 'error' => null ];
		}
		$parsed = [];
		foreach ( $candidates as $candidate ) {
			$id = $this->parseOptionalItemId( $candidate );
			if ( $id === null ) {
				return [ 'ids' => [], 'error' => $this->msg( 'embeddablecontent-add-error-baditemid', $fieldLabel )->text() ];
			}
			$parsed[] = $id;
		}
		return [ 'ids' => $parsed, 'error' => null ];
	}

	protected function parseDate( string $input ): ?TimeValue {
		$input = trim( $input );
		if ( $input === '' ) {
			return null;
		}
		$dt = \DateTime::createFromFormat( '!Y-m-d', $input );
		if ( $dt === false ) {
			return null;
		}
		return new TimeValue(
			'+' . $dt->format( 'Y-m-d' ) . 'T00:00:00Z',
			0, // timezone
			0, // before
			0, // after
			TimeValue::PRECISION_DAY,
			'http://www.wikidata.org/entity/Q1985727'
		);
	}

	/** @var ItemId|null */
	private $createdItemId;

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
