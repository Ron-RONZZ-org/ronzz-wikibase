<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Animations\Spec;

use LibreScienceTools\LibreScienceToolsConfig;
use LibreScienceTools\Fields\EntityCombobox;
use LibreScienceTools\Spec\StatementSnapshot;
use MediaWiki\Extension\Animations\Flow\AnimationFlowService;
use MediaWiki\Extension\Animations\Flow\AnimationItemWriter;
use MediaWiki\HTMLForm\HTMLForm;
use MediaWiki\MediaWikiServices;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Title\Title;

/**
 * Special:UpdateAnimationInfo — edit an Animation: page's semantic item
 * (author, source, year, licence, additional licence information, topic).
 *
 * The item is created on the first save when the page has none (the same
 * `createItem` checkbox as Special:UpdateFile). The form is prefilled from
 * the item; on submit, a blank fact field clears its statements (guarded by
 * the page-open StatementSnapshot so a concurrent edit is not clobbered),
 * and only provided values are written — the "diff and apply" contract.
 *
 * @license GPL-2.0-or-later
 */
class SpecialUpdateAnimationInfo extends SpecialPage {

	private LibreScienceToolsConfig $config;

	private AnimationFlowService $flow;

	private AnimationItemWriter $writer;

	public function __construct(
		LibreScienceToolsConfig $config,
		AnimationFlowService $flow,
		AnimationItemWriter $writer
	) {
		parent::__construct( 'UpdateAnimationInfo' );
		$this->config = $config;
		$this->flow = $flow;
		$this->writer = $writer;
	}

	public function execute( $subPage ) {
		$this->setHeaders();
		$this->getOutput()->enableOOUI();
		$this->getOutput()->addModules( 'ext.libreScienceTools.entitysuggest' );

		$title = $this->resolveTitle( $subPage );
		if ( $title === null ) {
			$this->getOutput()->addHTML(
				\MediaWiki\Html\Html::errorBox(
					$this->msg( 'libresciencetools-updateanimationinfo-missing-page' )->escaped()
				)
			);
			return;
		}
		if ( !$this->getAuthority()->probablyCan( 'edit', $title ) ) {
			$this->displayRestrictionError();
			return;
		}

		$itemId = $this->writer->itemIdForTitle( $title );
		$item = $itemId !== null ? $this->writer->loadItem( $itemId ) : null;
		$record = $item !== null ? $this->writer->recordForItem( $item ) : [];

		$this->getOutput()->setPageTitle(
			$this->msg( 'libresciencetools-updateanimationinfo-title' )->text()
		);
		$form = HTMLForm::factory( 'ooui', $this->fields( $record, $item === null, $item ), $this->getContext() );
		$form->setTitle( $this->getPageTitle( $title->getPrefixedText() ) )
			->setSubmitTextMsg( 'libresciencetools-updateanimationinfo-submit' )
			->setSubmitCallback( fn ( array $data ) => $this->onSubmit( $data, $title, $itemId ) )
			->setSubmitID( 'wb-update-animation-info' )
			->setWrapperLegendMsg( 'libresciencetools-updateanimationinfo-legend' );
		$form->show();
	}

	private function resolveTitle( $subPage ): ?Title {
		$raw = is_string( $subPage ) && $subPage !== ''
			? $subPage
			: (string)$this->getRequest()->getVal( 'page', '' );
		$raw = trim( rawurldecode( $raw ) );
		if ( $raw === '' ) {
			return null;
		}
		$namespace = defined( 'NS_ANIMATION' ) ? (int)NS_ANIMATION : 2020;
		$title = Title::newFromText( $raw );
		if ( $title === null || $title->getNamespace() !== $namespace ) {
			$title = Title::newFromText( $raw, $namespace );
		}
		if ( $title === null || $title->getNamespace() !== $namespace || !$title->exists() ) {
			return null;
		}
		return $title;
	}

	/** @return array<string,mixed> */
	private function fields( array $record, bool $creating, $item ): array {
		$agentClasses = array_values( $this->config->agentClasses() );
		$sourceClasses = array_values( $this->config->sourceClasses() );
		$languageNames = MediaWikiServices::getInstance()->getLanguageNameUtils()->getLanguageNames();
		$contentLang = MediaWikiServices::getInstance()->getContentLanguage()->getCode();
		$captions = $item instanceof \Wikibase\DataModel\Entity\Item
			? $this->writer->captionsForItem( $item )
			: [];
		$captionLang = array_key_exists( $contentLang, $captions ) || $captions === []
			? $contentLang
			: (string)array_key_first( $captions );
		$fields = [
			'captionLang' => [
				'type' => 'select',
				'label-message' => 'libresciencetools-updateanimationinfo-captionlang',
				'options' => $languageNames,
				'default' => $captionLang,
			],
			'caption' => [
				'type' => 'textarea',
				'rows' => 3,
				'label-message' => 'libresciencetools-updateanimationinfo-caption',
				'help-message' => 'libresciencetools-updateanimationinfo-caption-help',
				'default' => (string)( $captions[$captionLang] ?? '' ),
			],
			'description' => [
				'type' => 'textarea',
				'rows' => 3,
				'label-message' => 'libresciencetools-updateanimationinfo-description',
				'default' => (string)( $record['description'] ?? '' ),
			],
			'author' => [
				'type' => 'text',
				'label-message' => 'libresciencetools-updateanimationinfo-author',
				'maxlength' => 250,
				'default' => (string)( $record['author'] ?? '' ),
			],
			'authorEntity' => EntityCombobox::spec(
				'libresciencetools-updateanimationinfo-authorentity',
				$agentClasses,
				true,
				[ 'default' => (string)( $record['authorEntity'] ?? '' ) ]
			),
			'source' => EntityCombobox::spec(
				'libresciencetools-updateanimationinfo-source',
				$sourceClasses,
				true,
				[ 'default' => (string)( $record['source'] ?? '' ) ]
			),
			'sourceUrl' => [
				'type' => 'url',
				'label-message' => 'libresciencetools-updateanimationinfo-sourceurl',
				'maxlength' => 500,
				'default' => (string)( $record['sourceUrl'] ?? '' ),
			],
			'year' => [
				'type' => 'text',
				'label-message' => 'libresciencetools-updateanimationinfo-year',
				'placeholder' => 'YYYY',
				'maxlength' => 4,
				'default' => (string)( $record['year'] ?? '' ),
			],
			'license' => EntityCombobox::licenseSpec(
				'libresciencetools-updateanimationinfo-license',
				'libresciencetools-updateanimationinfo-license-help',
				$this->config,
				[ 'default' => (string)( $record['license'] ?? '' ) ]
			),
			'licenseInfo' => [
				'type' => 'text',
				'label-message' => 'libresciencetools-updateanimationinfo-licenseinfo',
				'maxlength' => 250,
				'default' => (string)( $record['licenseInfo'] ?? '' ),
			],
			'topic' => EntityCombobox::spec(
				'libresciencetools-updateanimationinfo-topic',
				[],
				true,
				[
					'default' => (string)( $record['topic'] ?? '' ),
					'wbExcludeFileItems' => true,
				]
			),
		];
		if ( $creating ) {
			$fields = [ 'createItem' => [
				'type' => 'check',
				'label-message' => 'libresciencetools-updateanimationinfo-create-item',
				'default' => true,
			] ] + $fields;
		}
		if ( $item !== null ) {
			$fields[StatementSnapshot::FIELD] = [
				'type' => 'hidden',
				'default' => (string)json_encode(
					StatementSnapshot::rowsFor( $item, $this->fieldProperties() ),
					JSON_UNESCAPED_SLASHES
				),
			];
		}
		return $fields;
	}

	/** form field => managed statement property ids */
	private function fieldProperties(): array {
		$provenance = $this->config->provenancePropertyIds();
		$imageProps = $this->config->imagePropertyIds();
		return array_filter( [
			'author' => $this->config->authorNamePropertyId(),
			'authorEntity' => $provenance['attributedTo'] ?? null,
			'source' => $provenance['source'] ?? null,
			'sourceUrl' => $provenance['sourceUrl'] ?? null,
			'year' => $provenance['date'] ?? null,
			'license' => $imageProps['license'] ?? null,
			'licenseInfo' => $imageProps['imageLicenseInfo'] ?? null,
			'topic' => $this->config->topicPropertyId(),
			'caption' => $imageProps['caption'] ?? $this->config->captionPropertyId(),
		] );
	}

	/**
	 * @param array<string,mixed> $data
	 * @return bool|string
	 */
	public function onSubmit( array $data, Title $title, ?string $itemId ) {
		if ( $this->getUser()->isAnon() ) {
			return $this->msg( 'libresciencetools-updateanimationinfo-anon' )->text();
		}
		$record = [ 'page' => $title->getPrefixedText() ];
		foreach ( [
			'description', 'author', 'source', 'sourceUrl',
			'year', 'license', 'licenseInfo', 'topic',
		] as $field ) {
			$value = trim( (string)( $data[$field] ?? '' ) );
			if ( $value !== '' ) {
				$record[$field] = $value;
			}
		}
		$captionLang = trim( (string)( $data['captionLang'] ?? '' ) );
		if ( preg_match( '/^[a-z][a-z0-9-]{0,15}$/', $captionLang ) !== 1 ) {
			$captionLang = MediaWikiServices::getInstance()->getContentLanguage()->getCode();
		}
		$captionText = (string)( $data['caption'] ?? '' );
		if ( trim( $captionText ) !== '' ) {
			$record['caption'] = $captionText;
			$record['captionLang'] = $captionLang;
		}
		// The FORM field is named authorEntity (the Update* form vocabulary);
		// the flow/API field is attributedTo.
		$authorEntity = trim( (string)( $data['authorEntity'] ?? '' ) );
		if ( $authorEntity !== '' ) {
			$record['attributedTo'] = $authorEntity;
		}

		$clearFields = [];
		if ( $itemId !== null ) {
			$item = $this->writer->loadItem( $itemId );
			if ( $item === null ) {
				return $this->msg( 'libresciencetools-updateanimationinfo-notfound' )->text();
			}
			$snapshot = StatementSnapshot::decode(
				(string)( $data[StatementSnapshot::FIELD] ?? '' )
			);
			$clearFields = StatementSnapshot::clearProperties(
				$item,
				$snapshot,
				static fn ( string $field ): bool => $field !== 'caption'
					&& array_key_exists( $field, $data )
					&& trim( (string)$data[$field] ) === ''
			);
			if ( trim( $captionText ) === '' ) {
				$captions = $this->writer->captionsForItem( $item );
				if ( array_key_exists( $captionLang, $captions ) ) {
					$clearFields[] = 'caption:' . $captionLang;
				}
			}
			$clearFields = array_map(
				static fn ( string $field ): string => $field === 'authorEntity' ? 'attributedTo' : $field,
				$clearFields
			);
		}

		// The page already exists (this special page resolves it); only the
		// item may be missing, so the create rule is not the API's page +
		// content rule.
		$error = $this->flow->validate( $record, false, $clearFields );
		if ( $error !== null ) {
			return $this->msg( 'libresciencetools-updateanimationinfo-error' )->text() . ' ' . $error;
		}

		$summary = $this->msg( 'libresciencetools-updateanimationinfo-summary' )
			->inContentLanguage()->text();
		try {
			if ( $itemId !== null ) {
				$this->writer->updateFacts( $itemId, $record, $summary, $this->getUser(), $clearFields );
			} elseif ( !empty( $data['createItem'] ) ) {
				$this->writer->createOrReuse( $title, $record, $summary, $this->getUser() );
			}
		} catch ( \Throwable $e ) {
			return $this->msg( 'libresciencetools-updateanimationinfo-error' )->text()
				. ' ' . $e->getMessage();
		}

		$this->getOutput()->redirect( $title->getFullURL() );
		return true;
	}

}
