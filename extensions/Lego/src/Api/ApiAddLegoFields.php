<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Lego\Api;

use EmbeddableContent\EmbeddableContentConfig;
use MediaWiki\Api\ApiBase;
use MediaWiki\Extension\Lego\LegoFieldMap;

/** api.php?action=addlego-fields — discovery counterpart of action=addlego. */
class ApiAddLegoFields extends ApiBase {

	public function __construct(
		$mainModule,
		string $moduleName,
		private readonly EmbeddableContentConfig $config
	) {
		parent::__construct( $mainModule, $moduleName );
	}

	public function execute() {
		$this->getResult()->addValue( null, 'fields', LegoFieldMap::ALL_FIELDS );
		$this->getResult()->addValue( null, 'requiredOnCreate', LegoFieldMap::requiredOnCreate() );
		$this->getResult()->addValue( null, 'clearableFields', LegoFieldMap::CLEARABLE_FIELDS );
		$props = $this->config->legoPropertyIds();
		$props['legoClass'] = $this->config->legoClasses()['legoSet'] ?? null;
		$this->getResult()->addValue( null, 'properties', $props );
	}

	public function getAllowedParams() { return []; }
	public function isWriteMode() { return false; }
	public function mustBePosted() { return false; }
}
