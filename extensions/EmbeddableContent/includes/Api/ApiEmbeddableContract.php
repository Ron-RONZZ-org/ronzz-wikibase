<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Api;

use EmbeddableContent\Flow\FieldContract;
use MediaWiki\Api\ApiBase;

/**
 * api.php?action=embeddable-contract — read-only publication of the canonical
 * field contract (version, sha256 hash, JSON Schema document). Machine clients
 * (the MediaWiki MCP server) fetch it live and compile their tool input
 * schemas from it, so a field added to a map on the wiki needs no client
 * release.
 *
 * @license GPL-2.0-or-later
 */
class ApiEmbeddableContract extends ApiBase {

	public function execute() {
		$json = FieldContract::toJson();
		$contract = json_decode( $json, true );
		$this->getResult()->addValue( null, 'embeddablecontract', [
			'version' => FieldContract::VERSION,
			'hash' => hash( 'sha256', $json ),
			'contract' => $contract,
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

	public function needsToken() {
		return false;
	}
}
