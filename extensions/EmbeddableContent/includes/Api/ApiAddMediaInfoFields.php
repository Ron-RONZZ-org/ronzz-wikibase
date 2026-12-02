<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Api;

use EmbeddableContent\EmbeddableContentConfig;
use EmbeddableContent\Flow\MediaFieldMap;
use EmbeddableContent\Media\MediaNamespaceRegistry;
use MediaWiki\Api\ApiBase;
use MediaWiki\Language\RawMessage;

/**
 * api.php?action=addmediainfo-fields — read-only discovery counterpart of
 * action=addmediainfo: the accepted fields, the required-on-create rule and
 * the resolved property ids for the requested media type.
 *
 * @license GPL-2.0-or-later
 */
class ApiAddMediaInfoFields extends ApiBase {

	private EmbeddableContentConfig $config;

	private MediaNamespaceRegistry $registry;

	public function __construct(
		$mainModule,
		string $moduleName,
		EmbeddableContentConfig $config,
		MediaNamespaceRegistry $registry
	) {
		parent::__construct( $mainModule, $moduleName );
		$this->config = $config;
		$this->registry = $registry;
	}

	public function execute() {
		$type = trim( (string)$this->getRequest()->getVal( 'type', 'animation' ) );
		$namespace = $this->registry->forType( $type );
		if ( $namespace === null ) {
			$this->dieWithError(
				new RawMessage( "type must be one of: {$this->registry->types()}." ),
				'invalid_type'
			);
		}
		$provenance = $this->config->provenancePropertyIds();
		$imageProps = $this->config->imagePropertyIds();
		$this->getResult()->addValue( null, 'type', $namespace->type() );
		$this->getResult()->addValue( null, 'namespace', $namespace->namespaceName() );
		$this->getResult()->addValue( null, 'fields', MediaFieldMap::ALL_FIELDS );
		$this->getResult()->addValue( null, 'requiredOnCreate', MediaFieldMap::requiredOnCreate() );
		$this->getResult()->addValue( null, 'clearableFields', MediaFieldMap::CLEARABLE_FIELDS );
		$this->getResult()->addValue( null, 'properties', [
			'topic' => $this->config->topicPropertyId(),
			'license' => $imageProps['license'] ?? null,
			'authorName' => $this->config->authorNamePropertyId(),
			'attributedTo' => $provenance['attributedTo'] ?? null,
			'source' => $provenance['source'] ?? null,
			'sourceUrl' => $provenance['sourceUrl'] ?? null,
			'date' => $provenance['date'] ?? null,
			'class' => $namespace->classId(),
		] );
	}

	public function getAllowedParams() {
		return [
			'type' => [
				self::PARAM_TYPE => 'string',
				self::PARAM_REQUIRED => false,
				self::PARAM_DFLT => 'animation',
			],
		];
	}

	public function isWriteMode() {
		return false;
	}

	public function mustBePosted() {
		return false;
	}

}
