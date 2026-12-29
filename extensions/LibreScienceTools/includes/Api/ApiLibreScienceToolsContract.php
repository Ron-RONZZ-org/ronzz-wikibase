<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Api;

use LibreScienceTools\Flow\FieldContract;
use MediaWiki\Api\ApiBase;

/**
 * api.php?action=libresciencetools-contract — read-only publication of the
 * canonical field contract (version, sha256 hash, JSON Schema document).
 * Machine clients (the MediaWiki MCP server) fetch it live and compile their
 * tool input schemas from it, so a field added to a map on the wiki needs no
 * client release.
 *
 * The deprecated `embeddable-contract` action (ApiLegacyEmbeddableContract)
 * serves the same payload under the old result key for one release.
 *
 * @license GPL-2.0-or-later
 */
class ApiLibreScienceToolsContract extends ApiBase {

	/** The result key this module publishes the contract under. */
	protected function resultKey(): string {
		return 'libresciencetoolscontract';
	}

	public function execute() {
		$json = FieldContract::toJson();
		$contract = json_decode( $json, true );
		$this->getResult()->addValue( null, $this->resultKey(), [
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
