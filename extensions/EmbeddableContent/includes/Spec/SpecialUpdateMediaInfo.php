<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Spec;

use EmbeddableContent\EmbeddableContentConfig;
use EmbeddableContent\Fields\EntityCombobox;
use EmbeddableContent\Flow\MediaFlowService;
use EmbeddableContent\Flow\MediaItemWriter;
use EmbeddableContent\Media\MediaNamespaceRegistry;
use MediaWiki\HTMLForm\HTMLForm;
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
class SpecialUpdateMediaInfo extends SpecialPage {

	private EmbeddableContentConfig $config;

	private MediaFlowService $flow;

	private MediaItemWriter $writer;

	private MediaNamespaceRegistry $registry;

	public function __construct(
		EmbeddableContentConfig $config,
		MediaFlowService $flow,
		MediaItemWriter $writer,
		MediaNamespaceRegistry $registry
	) {
		parent::__construct( 'UpdateMediaInfo' );
		$this->config = $config;
		$this->flow = $flow;
		$this->writer = $writer;
		$this->registry = $registry;
	}

	public function execute( $subPage ) {
		$this->setHeaders();
		$this->getOutput()->enableOOUI();
		$this->getOutput()->addModules( 'ext.embeddableContent.entitysuggest' );

		$title = $this->resolveTitle( $subPage );
		if ( $title === null ) {
			$this->getOutput()->addHTML(
				\MediaWiki\Html\Html::errorBox(
					$this->msg( 'embeddablecontent-updatemediainfo-missing-page' )->escaped()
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
			$this->msg( 'embeddablecontent-updatemediainfo-title' )->text()
		);
		$form = HTMLForm::factory( 'ooui', $this->fields( $record, $item === null, $item ), $this->getContext() );
		$form->setTitle( $this->getPageTitle( $title->getPrefixedText() ) )
			->setSubmitTextMsg( 'embeddablecontent-updatemediainfo-submit' )
			->setSubmitCallback( fn ( array $data ) => $this->onSubmit( $data, $title, $itemId ) )
			->setSubmitID( 'wb-update-media-info' )
			->setWrapperLegendMsg( 'embeddablecontent-updatemediainfo-legend' );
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
		$title = Title::newFromText( $raw );
		if ( $title !== null && $this->registry->forNamespace( $title->getNamespace() ) !== null && $title->exists() ) {
			return $title;
		}
		foreach ( $this->registry->all() as $namespace ) {
			$candidate = Title::newFromText( $raw, $namespace->namespaceId() );
			if ( $candidate !== null && $candidate->getNamespace() === $namespace->namespaceId() && $candidate->exists() ) {
				return $candidate;
			}
		}
		return null;
	}

	/** @return array<string,mixed> */
	private function fields( array $record, bool $creating, $item ): array {
		$agentClasses = array_values( $this->config->agentClasses() );
		$sourceClasses = array_values( $this->config->sourceClasses() );
		$fields = [
			'description' => [
				'type' => 'textarea',
				'rows' => 3,
				'label-message' => 'embeddablecontent-updateanimationinfo-description',
				'default' => (string)( $record['description'] ?? '' ),
			],
			'author' => [
				'type' => 'text',
				'label-message' => 'embeddablecontent-updateanimationinfo-author',
				'maxlength' => 250,
				'default' => (string)( $record['author'] ?? '' ),
			],
			'authorEntity' => EntityCombobox::spec(
				'embeddablecontent-updateanimationinfo-authorentity',
				$agentClasses,
				true,
				[ 'default' => (string)( $record['authorEntity'] ?? '' ) ]
			),
			'source' => EntityCombobox::spec(
				'embeddablecontent-updateanimationinfo-source',
				$sourceClasses,
				true,
				[ 'default' => (string)( $record['source'] ?? '' ) ]
			),
			'sourceUrl' => [
				'type' => 'url',
				'label-message' => 'embeddablecontent-updateanimationinfo-sourceurl',
				'maxlength' => 500,
				'default' => (string)( $record['sourceUrl'] ?? '' ),
			],
			'year' => [
				'type' => 'text',
				'label-message' => 'embeddablecontent-updateanimationinfo-year',
				'placeholder' => 'YYYY',
				'maxlength' => 4,
				'default' => (string)( $record['year'] ?? '' ),
			],
			'license' => EntityCombobox::licenseSpec(
				'embeddablecontent-updateanimationinfo-license',
				'embeddablecontent-updateanimationinfo-license-help',
				$this->config,
				[ 'default' => (string)( $record['license'] ?? '' ) ]
			),
			'licenseInfo' => [
				'type' => 'text',
				'label-message' => 'embeddablecontent-updateanimationinfo-licenseinfo',
				'maxlength' => 250,
				'default' => (string)( $record['licenseInfo'] ?? '' ),
			],
			'topic' => EntityCombobox::spec(
				'embeddablecontent-updateanimationinfo-topic',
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
				'label-message' => 'embeddablecontent-updateanimationinfo-create-item',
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
		] );
	}

	/**
	 * @param array<string,mixed> $data
	 * @return bool|string
	 */
	public function onSubmit( array $data, Title $title, ?string $itemId ) {
		if ( $this->getUser()->isAnon() ) {
			return $this->msg( 'embeddablecontent-updatemediainfo-anon' )->text();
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
				return $this->msg( 'embeddablecontent-updatemediainfo-notfound' )->text();
			}
			$snapshot = StatementSnapshot::decode(
				(string)( $data[StatementSnapshot::FIELD] ?? '' )
			);
			$clearFields = StatementSnapshot::clearProperties(
				$item,
				$snapshot,
				static fn ( string $field ): bool => array_key_exists( $field, $data )
					&& trim( (string)$data[$field] ) === ''
			);
			$clearFields = array_map(
				static fn ( string $field ): string => $field === 'authorEntity' ? 'attributedTo' : $field,
				$clearFields
			);
		}

		// The page already exists (this special page resolves it); only the
		// item may be missing, so the create rule is not the API's page +
		// content rule.
		$namespace = $this->registry->forTitle( $title );
		$error = $this->flow->validate( $record, false, $clearFields, $namespace );
		if ( $error !== null ) {
			return $this->msg( 'embeddablecontent-updatemediainfo-error' )->text() . ' ' . $error;
		}

		$summary = $this->msg( 'embeddablecontent-updatemediainfo-summary' )
			->inContentLanguage()->text();
		try {
			if ( $itemId !== null ) {
				$this->writer->updateFacts( $itemId, $record, $summary, $this->getUser(), $clearFields );
			} elseif ( !empty( $data['createItem'] ) ) {
				$this->writer->createOrReuse( $title, $record, $summary, $this->getUser() );
			}
		} catch ( \Throwable $e ) {
			return $this->msg( 'embeddablecontent-updatemediainfo-error' )->text()
				. ' ' . $e->getMessage();
		}

		$this->getOutput()->redirect( $title->getFullURL() );
		return true;
	}

}
