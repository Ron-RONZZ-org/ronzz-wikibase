<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Api;

use LibreScienceTools\Fetch\ProviderClient;
use MediaWiki\Api\ApiBase;
use MediaWiki\Language\RawMessage;

/**
 * api.php?action=sourceabstract&doi=… | openalexId=… — best-effort abstract
 * + keywords lookup for the AddSource "Fetch abstract" button (a DOI or
 * OpenAlex id typed for the first time on the review/manual form).
 *
 * Read-only, login-gated (the external-fetch abuse surface, same rule as
 * action=uploadmeta and the Add* search/manual submit handlers). The
 * provider layer stays behind ProviderClient, so the fetch fixtures /
 * rate limiting apply identically to the harvest path.
 *
 * @license GPL-2.0-or-later
 */
class ApiSourceAbstract extends ApiBase {

	private ProviderClient $client;

	public function __construct( $mainModule, $moduleName, ProviderClient $client ) {
		parent::__construct( $mainModule, $moduleName );
		$this->client = $client;
	}

	public function execute() {
		$this->checkLoginStatus();
		$params = $this->extractRequestParams();
		$doi = trim( (string)$params['doi'] );
		$openalexId = trim( (string)$params['openalexId'] );
		if ( $doi === '' && $openalexId === '' ) {
			$this->dieWithError(
				new RawMessage( 'Pass doi or openalexId.' ),
				'invalid_input'
			);
		}
		try {
			$data = $doi !== ''
				? $this->client->workAbstractByDoi( $doi )
				: $this->client->workAbstractByOpenAlexId( $openalexId );
		} catch ( \Throwable $e ) {
			// Best-effort contract: the button reports "nothing found" and the
			// contributor can still type the abstract by hand.
			wfLogWarning( 'sourceabstract fetch failed: ' . $e->getMessage() );
			$data = [ 'abstract' => null, 'keywords' => null, 'source' => null ];
		}
		$this->getResult()->addValue( null, 'sourceabstract', [
			'abstract' => (string)( $data['abstract'] ?? '' ),
			'keywords' => (string)( $data['keywords'] ?? '' ),
			'source' => (string)( $data['source'] ?? '' ),
		] );
	}

	/** The external-fetch surface: an anonymous caller must not drive fetches. */
	private function checkLoginStatus(): void {
		if ( $this->getUser()->isRegistered() ) {
			return;
		}
		$this->dieWithError( [ 'libresciencetools-sourceabstract-login-required' ], 'loginrequired' );
	}

	public function getAllowedParams() {
		return [
			'doi' => [
				self::PARAM_TYPE => 'string',
				self::PARAM_MAX_BYTES => 250,
			],
			'openalexId' => [
				self::PARAM_TYPE => 'string',
				self::PARAM_MAX_BYTES => 50,
			],
		];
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

	public function getModuleDescription() {
		return 'Return best-effort abstract + keywords + provider for a DOI or OpenAlex work id, for the AddSource fetch-abstract button.';
	}
}
