<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Animations\Api;

use EmbeddableContent\EmbeddableContentConfig;
use MediaWiki\Extension\Animations\Flow\AnimationFieldMap;
use MediaWiki\Api\ApiBase;

/**
 * api.php?action=addanimation-fields — read-only discovery counterpart of
 * action=addanimation: the accepted fields, the required-on-create rule and
 * the resolved property ids (the MCP animation tools and
 * embeddable-describe-entity-type read it).
 *
 * @license GPL-2.0-or-later
 */
class ApiAddAnimationFields extends ApiBase {

	private EmbeddableContentConfig $config;

	public function __construct( $mainModule, string $moduleName, EmbeddableContentConfig $config ) {
		parent::__construct( $mainModule, $moduleName );
		$this->config = $config;
	}

	public function execute() {
		$provenance = $this->config->provenancePropertyIds();
		$imageProps = $this->config->imagePropertyIds();
		$this->getResult()->addValue( null, 'fields', AnimationFieldMap::ALL_FIELDS );
		$this->getResult()->addValue( null, 'requiredOnCreate', AnimationFieldMap::requiredOnCreate() );
		$this->getResult()->addValue( null, 'clearableFields', AnimationFieldMap::CLEARABLE_FIELDS );
		$this->getResult()->addValue( null, 'properties', [
			'topic' => $this->config->topicPropertyId(),
			'license' => $imageProps['license'] ?? null,
			'authorName' => $this->config->authorNamePropertyId(),
			'attributedTo' => $provenance['attributedTo'] ?? null,
			'source' => $provenance['source'] ?? null,
			'sourceUrl' => $provenance['sourceUrl'] ?? null,
			'date' => $provenance['date'] ?? null,
			'animationClass' => $this->config->animationClasses()['animation'] ?? null,
		] );
	}

	public function getAllowedParams() {
		return [];
	}

	public function isWriteMode() {
		return false;
	}

	public function mustBePosted() {
		return false;
	}

}
