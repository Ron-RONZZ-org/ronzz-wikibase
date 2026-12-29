<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Api;

/**
 * Deprecated alias of ApiLibreScienceToolsContract: the pre-rename
 * `action=embeddable-contract` module, kept for one release so a client pinned
 * to the old action name keeps working while it upgrades. Publishes the same
 * payload under the old `embeddablecontract` result key.
 *
 * @license GPL-2.0-or-later
 */
class ApiLegacyEmbeddableContract extends ApiLibreScienceToolsContract {

	protected function resultKey(): string {
		return 'embeddablecontract';
	}

	public function getModuleDescription() {
		return 'Deprecated alias of action=libresciencetools-contract (same field contract, old result key).';
	}
}
