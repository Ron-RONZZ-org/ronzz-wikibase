<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Api;

use LibreScienceTools\Spec\DatasetSchema;
use MediaWiki\Api\ApiBase;

/**
 * api.php?action=libresciencetools-dataset-contract — read-only publication of
 * the canonical curated-dataset contract (version, sha256 hash, manifest /
 * envelope / validation-report schemas and store fields).
 *
 * Machine clients (the MediaWiki MCP server, pdf-figures-mcp snapshots) read
 * this document instead of relying on hand-copied files, so a contract change
 * emitted from DatasetSchema reaches clients without a copy step. The emitter
 * maintenance/emitDatasetContract.php writes the same document to contract/.
 *
 * @license GPL-2.0-or-later
 */
class ApiDatasetContract extends ApiBase {

	/** The result key this module publishes the contract under. */
	protected function resultKey(): string {
		return 'libresciencetoolsdatasetcontract';
	}

	public function execute() {
		$contract = DatasetSchema::contractDocument();
		$json = DatasetSchema::json( $contract );
		$this->getResult()->addValue( null, $this->resultKey(), [
			'version' => DatasetSchema::VERSION,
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
