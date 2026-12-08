<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Spec;

use DataValues\MonolingualTextValue;
use DataValues\StringValue;
use DataValues\TimeValue;
use EmbeddableContent\Content\PayloadCodec;
use MediaWiki\Html\Html;
use MediaWiki\HTMLForm\HTMLForm;
use Wikibase\DataModel\Entity\EntityIdValue;
use Wikibase\DataModel\Entity\Item;
use Wikibase\DataModel\Entity\ItemId;
use Wikibase\Repo\WikibaseRepo;

/**
 * Base class for the three content-item update pages (quotation / math /
 * code-snippet) — Special:UpdateQuotation/Q42 and siblings: the "Edit
 * content" surface for an EXISTING content item.
 *
 * It extends SpecialAddContentItem so the edit form is the exact same form
 * as the Add* page (buildFields), prefilled from the item's statements
 * (recordFromItem — the reverse of SpecialContentFlowService::statementSpecs):
 * the payload is DECODED with PayloadCodec, so multi-line content appears
 * exactly as it was entered in Add (real newlines in the textarea, not the
 * escaped-at-rest form), the quotation language and the code lexer are
 * pre-selected, and the subject lists/provenance fields carry their ids.
 *
 * The submit follows the Special:Update* no-clobber contract through the
 * shared SpecialContentFlowService (the same pipeline the
 * action=addspecialcontent qid update runs): only the managed statements
 * for which the form provides a NEW non-empty value are replaced — a blank
 * field keeps the existing statement (removal is an explicit item-page
 * edit); the label is written back in the term language it was prefilled
 * from; the class never changes. The kind is implied by the page; the URL
 * carries the item id (Special:UpdateQuotation/Q42).
 *
 * @license GPL-2.0-or-later
 */
abstract class SpecialUpdateContentItem extends SpecialAddContentItem {

	/** @var Item|null the item being edited (set by execute) */
	protected ?Item $updateItem = null;

	/** @var string|null the language of the prefilled label term */
	protected ?string $updateLabelLanguage = null;

	/**
	 * Whether the update was launched from the Add* "Add more" success popup
	 * (the fromaddmore marker on its "Edit content" button) — the submit then
	 * reopens the Add* page with the popup showing the just-edited item.
	 */
	protected bool $updateReturnToAddMore = false;

	public function execute( $subPage ) {
		$this->setHeaders();
		$this->getOutput()->addModuleStyles( 'ext.embeddableContent.embed' );
		$this->getOutput()->addModules( 'ext.embeddableContent.entitysuggest' );
		if ( $this->getKind() === 'quotation' ) {
			// X + confirmation dialog on the translation rows' delete control.
			$this->getOutput()->addModules( 'ext.embeddableContent.translations' );
		}

		$itemId = $this->itemIdFromSubPage( $subPage );
		if ( $itemId === null ) {
			$this->getOutput()->addHTML(
				Html::errorBox( $this->msg( 'embeddablecontent-update-badid' )->escaped() )
			);
			return;
		}
		$item = $this->loadContentItem( $itemId );
		if ( !$item instanceof Item ) {
			$this->getOutput()->addHTML(
				Html::errorBox( $this->msg( 'embeddablecontent-update-notfound', $itemId )->escaped() )
			);
			return;
		}
		$classId = $this->config->classIds()[$this->getKind()] ?? null;
		if ( $classId === null || !$this->itemCarriesClass( $item, $classId ) ) {
			// The item is not (anymore) of the class this Update page manages.
			$this->getOutput()->addHTML(
				Html::errorBox( $this->msg( 'embeddablecontent-update-noclass', $itemId )->escaped() )
			);
			return;
		}
		$this->updateItem = $item;
		// The "Add more" popup's "Edit content" button marks its URL
		// fromaddmore=1: the submit reopens the Add* page with the success
		// popup showing the just-edited item (the AddSource law-flow shape).
		// The wp-prefixed value keeps the marker across a validation-error
		// re-render (the POST loses the query string but carries the hidden
		// field's value).
		$request = $this->getRequest();
		$this->updateReturnToAddMore = $request->getVal( 'fromaddmore' ) === '1'
			|| (string)$request->getVal( 'wpfromaddmore' ) === '1';

		// Prefill the shared Add* form from the item's statements, then
		// drop the create-only "Add more" button.
		$record = $this->recordFromItem( $item );
		$fields = $this->prefilledFields( $record );
		// The page-open statement snapshot: a blank field may remove its
		// statement ONLY when the item's statements are still the ones the
		// form was prefilled from (the concurrent-edit guard).
		$snapshot = StatementSnapshot::rowsFor( $item, $this->updateFieldProperties() );
		if ( $snapshot !== [] ) {
			$fields[StatementSnapshot::FIELD] = [
				'type' => 'hidden',
				'default' => (string)json_encode( $snapshot ),
			];
		}
		if ( $this->updateReturnToAddMore ) {
			// The query string is lost on POST; carry the marker across.
			$fields['fromaddmore'] = [ 'type' => 'hidden', 'default' => '1' ];
		}
		$itemUrl = WikibaseRepo::getEntityTitleStoreLookup()
			->getTitleForId( new ItemId( $itemId ) )->getFullURL();
		$cancelTarget = $this->updateReturnToAddMore
			? ( $this->updateAddMoreReturnUrl( $this->addMoreCarry( $itemId ) ) ?? $itemUrl )
			: $itemUrl;
		$form = HTMLForm::factory( 'ooui', $fields, $this->getContext() );
		$form->setTitle( $this->getPageTitle( $itemId ) )
			->setSubmitTextMsg( 'embeddablecontent-update-submit' )
			->setSubmitCallback( [ $this, 'onUpdateSubmit' ] )
			->setSubmitID( 'wb-ext-update-content' )
			->setWrapperLegendMsg( 'embeddablecontent-update-content-legend' )
			// Content items carry no classic page: Cancel returns to the
			// item page, or to the reopened Add* form when the edit was
			// launched from the "Add more" popup (fromaddmore).
			->showCancel( true )
			->setCancelTarget( $cancelTarget );
		$form->show();
		$this->addContentPreviewBox();
	}

	/**
	 * The Add* form fields with the item's current values as defaults. The
	 * record keys map 1:1 onto the form fields (label → label,
	 * content → payload, language/lexer/attributedTo/sourceUrl/source/date
	 * and the subject lists keep their names); empty record values are NOT
	 * set, so the Add* builder defaults (e.g. the language combobox = the
	 * UI language, the lexer = "text") show for fields the item lacks.
	 *
	 * @param array<string,mixed> $record
	 */
	protected function prefilledFields( array $record ): array {
		$fields = $this->buildFields();
		// The "Add more" quick-entry button makes no sense on an edit form.
		unset( $fields['addMore'] );
		$defaults = [ 'label' => $record['label'] ?? '', 'payload' => $record['content'] ?? '' ];
		foreach ( [
			'language', 'lexer', 'attributedTo', 'sourceUrl', 'source',
			'date', 'describes', 'implementationOf', 'note', 'preNote',
		] as $name ) {
			if ( !empty( $record[$name] ) ) {
				$defaults[$name] = $record[$name];
			}
		}
		// The Content-format radio submits `katex` / `wikitext`; the item's
		// marker is `1` (wikitext) or absent (KaTeX).
		if ( isset( $fields['contentIsWikitext'] ) ) {
			$defaults['contentIsWikitext'] = !empty( $record['contentIsWikitext'] )
				? 'wikitext'
				: 'katex';
		}
		foreach ( $defaults as $name => $value ) {
			if ( isset( $fields[$name] ) ) {
				$fields[$name]['default'] = $value;
			}
		}
		// The translation cloner rows (a list, not a scalar) — set directly so
		// the edit form carries the item's translations.
		if ( array_key_exists( 'translations', $record ) && isset( $fields['translations'] ) ) {
			$fields['translations']['default'] = $record['translations'];
		}
		if ( isset( $fields['additionalStatements'] ) && $this->updateItem instanceof Item ) {
			$fields['additionalStatements']['help-message'] = 'embeddablecontent-additional-statements-help-update';
			$kind = $this->getKind() === 'code' ? 'code-snippet' : $this->getKind();
			$managed = array_keys( $this->contentFlow()->statementSpecs( $kind, $record ) );
			$managed[] = $this->config->instanceOfPropertyId();
			$fields['additionalStatements']['default'] = \EmbeddableContent\Spec\AdditionalStatements::rowsForItem(
				$this->updateItem,
				array_values( array_unique( $managed ) )
			);
		}
		return $fields;
	}

	/**
	 * Form field name => managed statement property for this kind. The
	 * snapshot uses these to know which property a blank field owns.
	 *
	 * `translations` is deliberately absent: the cloner's present-empty list
	 * already clears the translation property (no blank-field semantics).
	 *
	 * @return array<string,string>
	 */
	protected function updateFieldProperties(): array {
		$kind = $this->getKind();
		$map = [];
		$payload = $this->config->payloadPropertyIds()[$kind] ?? null;
		if ( $payload !== null ) {
			$map['payload'] = $payload;
		}
		if ( $kind === 'math' ) {
			foreach ( [
				'note' => $this->config->notePropertyId(),
				'preNote' => $this->config->preNotePropertyId(),
				'describes' => $this->config->describesPropertyId(),
				'contentIsWikitext' => $this->config->contentIsWikitextPropertyId(),
			] as $field => $propertyId ) {
				if ( $propertyId !== null ) {
					$map[$field] = $propertyId;
				}
			}
		}
		if ( $kind === 'code' ) {
			foreach ( [
				'lexer' => $this->config->programmingLanguagePropertyId(),
				'implementationOf' => $this->config->implementationOfPropertyId(),
			] as $field => $propertyId ) {
				if ( $propertyId !== null ) {
					$map[$field] = $propertyId;
				}
			}
		}
		$provenance = $this->config->provenancePropertyIds();
		foreach ( [ 'attributedTo', 'source', 'sourceUrl', 'date' ] as $field ) {
			if ( isset( $provenance[$field] ) ) {
				$map[$field] = $provenance[$field];
			}
		}
		return $map;
	}

	/**
	 * Reverse-maps the item's statements onto the Add* record shape (the
	 * reverse of SpecialContentFlowService::statementSpecs): label (in a
	 * config fallback language when possible), DECODED payload, quotation
	 * language, code lexer, provenance and subject lists.
	 *
	 * @return array<string,mixed>
	 */
	protected function recordFromItem( Item $item ): array {
		$record = [];
		$labelLanguage = $this->pickLabelLanguage( $item );
		$this->updateLabelLanguage = $labelLanguage;
		$labels = $item->getLabels()->toTextArray();
		$record['label'] = $labels[$labelLanguage] ?? '';
		$record['labelLanguage'] = $labelLanguage;

		$kind = $this->getKind();
		$payloadPropertyId = $this->config->payloadPropertyIds()[$kind] ?? null;
		if ( $payloadPropertyId !== null ) {
			foreach ( $this->statementValues( $item, $payloadPropertyId ) as $value ) {
				if ( !isset( $value['text'] ) ) {
					continue;
				}
				$record['content'] = PayloadCodec::decode( $value['text'] );
				if ( isset( $value['language'] ) ) {
					// The quotation payload is a MonolingualTextValue — the
					// language combobox follows the stored term.
					$record['language'] = $value['language'];
				}
				break;
			}
		}

		// Quotation translations (the `translation` property), decoded and
		// ready for the "Add translation" cloner rows.
		if ( $kind === 'quotation' ) {
			$translationPropertyId = $this->config->translationPropertyId();
			if ( $translationPropertyId !== null ) {
				$translations = [];
				foreach ( $this->statementValues( $item, $translationPropertyId ) as $value ) {
					if ( isset( $value['text'], $value['language'] ) ) {
						$translations[] = [
							'language' => $value['language'],
							'content' => PayloadCodec::decode( $value['text'] ),
						];
					}
				}
				$record['translations'] = $translations;
			}
		}

		if ( $kind === 'code' ) {
			foreach ( $this->statementValues( $item, $this->config->programmingLanguagePropertyId() ) as $value ) {
				if ( !isset( $value['entity'] ) ) {
					continue;
				}
				$lexer = $this->config->lexerForItemId( $value['entity'] );
				if ( $lexer !== null ) {
					$record['lexer'] = $lexer;
				}
				break;
			}
		}

		// The math accompanying notes (rich wikitext, decoded): `preNote`
		// renders above the expression, `note` below it.
		if ( $kind === 'math' ) {
			foreach ( [ 'note', 'preNote' ] as $noteField ) {
				$notePropertyId = $noteField === 'note'
					? $this->config->notePropertyId()
					: $this->config->preNotePropertyId();
				if ( $notePropertyId === null ) {
					continue;
				}
				foreach ( $this->statementValues( $item, $notePropertyId ) as $value ) {
					if ( isset( $value['text'] ) ) {
						$record[$noteField] = PayloadCodec::decode( $value['text'] );
						break;
					}
				}
			}
			// The free-wikitext marker: prefill the checkbox when the item
			// carries it (an unchecked box clears it on submit through the
			// snapshot).
			$record['contentIsWikitext'] = $this->hasWikitextMarker( $item ) ? '1' : '';
		}

		$provenance = $this->config->provenancePropertyIds();
		// `attributedTo` is multi-value (the author panel confirms a list):
		// prefill EVERY stored author so an update carries them all.
		$authorPropertyId = $provenance['attributedTo'] ?? null;
		if ( $authorPropertyId !== null ) {
			$ids = [];
			foreach ( $this->statementValues( $item, $authorPropertyId ) as $value ) {
				if ( isset( $value['entity'] ) && !in_array( $value['entity'], $ids, true ) ) {
					$ids[] = $value['entity'];
				}
			}
			if ( $ids !== [] ) {
				$record['attributedTo'] = implode( ', ', $ids );
			}
		}
		$sourcePropertyId = $provenance['source'] ?? null;
		if ( $sourcePropertyId !== null ) {
			foreach ( $this->statementValues( $item, $sourcePropertyId ) as $value ) {
				if ( isset( $value['entity'] ) ) {
					$record['source'] = $value['entity'];
					break;
				}
			}
		}
		if ( isset( $provenance['sourceUrl'] ) ) {
			foreach ( $this->statementValues( $item, $provenance['sourceUrl'] ) as $value ) {
				if ( isset( $value['text'] ) ) {
					$record['sourceUrl'] = $value['text'];
					break;
				}
			}
		}
		if ( isset( $provenance['date'] ) ) {
			foreach ( $this->statementValues( $item, $provenance['date'] ) as $value ) {
				if ( isset( $value['time'] ) && preg_match( '/^[+-](\d{4}-\d{2}-\d{2})T/', $value['time'], $m ) === 1 ) {
					$record['date'] = $m[1];
					break;
				}
			}
		}

		// Content-subject lists (math describes / code implementation of).
		foreach ( [
			'math' => [ 'describes', $this->config->describesPropertyId() ],
			'code' => [ 'implementationOf', $this->config->implementationOfPropertyId() ],
		] as $subjectKind => [ $field, $propertyId ] ) {
			if ( $kind !== $subjectKind || $propertyId === null ) {
				continue;
			}
			$ids = [];
			foreach ( $this->statementValues( $item, $propertyId ) as $value ) {
				if ( isset( $value['entity'] ) ) {
					$ids[] = $value['entity'];
				}
			}
			if ( $ids !== [] ) {
				$record[$field] = implode( ', ', $ids );
			}
		}

		return $record;
	}

	/**
	 * @param array<string,mixed> $data
	 * @return bool|string true on success, error string otherwise
	 */
	public function onUpdateSubmit( array $data ) {
		// The submit writes the item: login-gated like the other write
		// surfaces (the page LOADS stay open — an anonymous visitor can
		// read the prefilled form).
		if ( $this->getUser()->isAnon() ) {
			return $this->msg( 'embeddablecontent-add-error-anon' )->text();
		}
		$item = $this->updateItem;
		if ( !$item instanceof Item || $item->getId() === null ) {
			return $this->msg( 'embeddablecontent-update-notfound', '' )->text();
		}
		$itemId = $item->getId()->getSerialization();
		// The addmore-return marker rides the hidden field (the query string
		// is lost on POST).
		$this->updateReturnToAddMore = (string)( $data['fromaddmore'] ?? '' ) === '1';

		// A content item must keep a label and a payload; a quotation must
		// keep an author or a source (the create invariants). Clearing the
		// payload would leave an item no renderer can display.
		if ( trim( (string)( $data['label'] ?? '' ) ) === ''
			|| trim( (string)( $data['payload'] ?? '' ) ) === ''
		) {
			return $this->msg( 'embeddablecontent-add-error-required' )->text();
		}
		if ( $this->getKind() === 'quotation'
			&& trim( (string)( $data['attributedTo'] ?? '' ) ) === ''
			&& trim( (string)( $data['source'] ?? '' ) ) === ''
		) {
			return $this->msg( 'embeddablecontent-add-error-attribution' )->text();
		}
		$converted = $this->flowRecordFromForm( $data );
		if ( $converted['error'] !== null ) {
			return $converted['error'];
		}
		$record = $converted['record'];
		$panelError = $this->applyAuthorPanel( $data, $record );
		if ( $panelError !== null ) {
			return $panelError;
		}
		// No label-language field renders on the form — flowRecordFromForm
		// would default to the UI language and write a second-language
		// term. The label is prefilled from one term language; write it
		// back there (blank label keeps the existing term either way).
		if ( $this->updateLabelLanguage !== null ) {
			$record['labelLanguage'] = $this->updateLabelLanguage;
		}

		$error = $this->contentFlow()->prepare( $converted['kind'], $record, false );
		if ( $error !== null ) {
			return $this->msg( 'embeddablecontent-add-error-save' )->text() . ' ' . $error;
		}
		if ( $converted['kind'] === 'math' && isset( $record['describes'] ) ) {
			$fileItems = \EmbeddableContent\Media\FileEntity::fileItemIds( (string)$record['describes'] );
			if ( $fileItems !== [] ) {
				return $this->msg(
					'embeddablecontent-add-error-file-describes',
					implode( ', ', $fileItems )
				)->text();
			}
		}
		try {
			// A fresh read of the item (the update must not clobber edits
			// made between the page load and the submit).
			$fresh = WikibaseRepo::getEntityLookup()->getEntity( $item->getId() );
			if ( !$fresh instanceof Item ) {
				return $this->msg( 'embeddablecontent-update-notfound', $itemId )->text();
			}
			// The source(s)/author(s) BEFORE the update — a re-sourced or
			// re-attributed quotation must refresh the OLD linked page's
			// auto-link too.
			$previousSources = $this->provenanceIdsOf( $fresh, 'source' );
			$previousAuthors = $this->provenanceIdsOf( $fresh, 'attributedTo' );
			$snapshot = StatementSnapshot::decode(
				(string)( $data[StatementSnapshot::FIELD] ?? '' )
			);
			$clearProperties = StatementSnapshot::clearProperties(
				$fresh,
				$snapshot,
				static fn ( string $field ): bool => array_key_exists( $field, $data )
					&& trim( (string)$data[$field] ) === ''
			);
			$this->contentFlow()->applyUpdate( $converted['kind'], $fresh, $record, $clearProperties );
			$label = trim( (string)( $record['label'] ?? '' ) );
			if ( $label === '' ) {
				$label = $this->updateItemLabel( $fresh );
			}
			WikibaseRepo::getEntityStore()->saveEntity(
				$fresh,
				$this->msg( 'embeddablecontent-update-edit-summary', $label )->inContentLanguage()->text(),
				$this->getUser(),
				EDIT_UPDATE
			);
			$invalid = array_merge( $previousSources, $previousAuthors );
			foreach ( [ 'source', 'attributedTo' ] as $field ) {
				if ( !empty( $record[$field] ) ) {
					$invalid[] = $record[$field];
				}
			}
			\EmbeddableContent\Spec\QuotationLookup::invalidateClassicPages( $invalid );
		} catch ( \Throwable $e ) {
			return $this->msg( 'embeddablecontent-update-error', get_class( $e ), $e->getMessage() )->text();
		}
		// The "Add more" return wins: back to the reopened Add* page with
		// ?created=<Qid>, so its success popup shows the just-edited item
		// (the AddSource law-flow contract).
		if ( $this->updateReturnToAddMore ) {
			$carry = [ 'created' => $itemId ];
			foreach ( self::CARRY_OVER_FIELDS as $name ) {
				if ( isset( $data[$name] ) ) {
					$carry[$name] = (string)$data[$name];
				}
			}
			$returnUrl = $this->updateAddMoreReturnUrl( $carry );
			if ( $returnUrl !== null ) {
				$this->getOutput()->redirect( $returnUrl );
				return true;
			}
		}
		$this->getOutput()->redirect(
			WikibaseRepo::getEntityTitleStoreLookup()->getTitleForId( $item->getId() )->getFullURL()
		);
		return true;
	}

	/**
	 * The item-id values of one provenance property (source / attributed to)
	 * currently on the item, for invalidating the old linked page on
	 * re-source / re-attribution.
	 *
	 * @return string[]
	 */
	private function provenanceIdsOf( Item $item, string $key ): array {
		$propertyId = $this->config->provenancePropertyIds()[$key] ?? null;
		if ( $propertyId === null ) {
			return [];
		}
		$ids = [];
		foreach ( $this->statementValues( $item, $propertyId ) as $value ) {
			if ( isset( $value['entity'] ) ) {
				$ids[] = $value['entity'];
			}
		}
		return $ids;
	}

	/** The label term shown in the edit summary when the form label is blank. */
	private function updateItemLabel( Item $item ): string {
		if ( $this->updateLabelLanguage !== null ) {
			$labels = $item->getLabels()->toTextArray();
			if ( isset( $labels[$this->updateLabelLanguage] ) ) {
				return $labels[$this->updateLabelLanguage];
			}
		}
		return $item->getId() ? $item->getId()->getSerialization() : '';
	}

	/**
	 * The language the label is shown + written in: the first config
	 * fallback language the item has a term for; otherwise the item's
	 * first available label language; 'en' when the item has no label.
	 */
	private function pickLabelLanguage( Item $item ): string {
		$labels = $item->getLabels()->toTextArray();
		if ( $labels === [] ) {
			return 'en';
		}
		foreach ( $this->config->fallbackLanguages() as $language ) {
			if ( isset( $labels[$language] ) ) {
				return $language;
			}
		}
		return (string)array_key_first( $labels );
	}

	private function itemIdFromSubPage( $subPage ): ?string {
		if ( !is_string( $subPage ) || trim( $subPage ) === '' ) {
			return null;
		}
		try {
			$id = WikibaseRepo::getEntityIdParser()->parse( trim( $subPage ) );
			return $id instanceof ItemId ? $id->getSerialization() : null;
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	private function loadContentItem( string $itemId ): ?Item {
		try {
			$entity = WikibaseRepo::getEntityLookup()->getEntity( new ItemId( $itemId ) );
			return $entity instanceof Item ? $entity : null;
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * Whether the item carries the given class among its instance-of
	 * statements (the class is fixed on update).
	 */
	private function itemCarriesClass( Item $item, string $classId ): bool {
		foreach ( $this->statementValues( $item, $this->config->instanceOfPropertyId() ) as $value ) {
			if ( ( $value['entity'] ?? null ) === $classId ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the item carries the free-wikitext content marker (value
	 * "yes"). False when the instance has no marker vocabulary.
	 */
	private function hasWikitextMarker( Item $item ): bool {
		$propertyId = $this->config->contentIsWikitextPropertyId();
		if ( $propertyId === null ) {
			return false;
		}
		foreach ( $this->statementValues( $item, $propertyId ) as $value ) {
			if ( isset( $value['text'] )
				&& in_array(
					strtolower( trim( $value['text'] ) ),
					[ 'yes', '1', 'true' ],
					true
				)
			) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Reads the statement values of one property: monolingual text (the
	 * quotation payload — language + escaped text), plain string, entity
	 * id and time values.
	 *
	 * @return array<int,array{language?:string,text?:string,entity?:string,time?:string}>
	 */
	private function statementValues( Item $item, string $propertyId ): array {
		$out = [];
		foreach ( $item->getStatements() as $statement ) {
			if ( $statement->getPropertyId()->getSerialization() !== $propertyId ) {
				continue;
			}
			$value = $statement->getMainSnak()->getDataValue();
			if ( $value instanceof MonolingualTextValue ) {
				$out[] = [ 'language' => $value->getLanguageCode(), 'text' => $value->getText() ];
			} elseif ( $value instanceof StringValue ) {
				$out[] = [ 'text' => $value->getValue() ];
			} elseif ( $value instanceof EntityIdValue ) {
				$out[] = [ 'entity' => $value->getEntityId()->getSerialization() ];
			} elseif ( $value instanceof TimeValue ) {
				$out[] = [ 'time' => $value->getTime() ];
			}
		}
		return $out;
	}
}
