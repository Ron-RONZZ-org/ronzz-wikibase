<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Fetch;

use GuzzleHttp\Client;
use MediaWiki\Http\HttpRequestFactory;

/**
 * The dev/CI HTTP replay seam: a MediaWiki HttpRequestFactory that replays
 * recorded responses from FixtureHttpStore (replay mode) or wraps the live
 * factory and records every response (record mode).
 *
 * Wired only by the dev/CI config (dev/config/Extensions.php, via the
 * MediaWikiServices hook's addServiceManipulator) when
 * $wgLibreScienceToolsHttpFixtureDirectory is set. Production leaves that
 * config empty, so its live HttpRequestFactory is untouched.
 *
 * This one seam covers every PHP outbound request that goes through core's
 * HttpRequestFactory — the extension's PageMetadataFetcher (Special:AddSource
 * website/webpage URL fetch) and Wikimedia's UploadFromUrl (the AddSource
 * download-mode access upload) included — so the page-flow E2E no longer
 * depends on live internet endpoints (w3.org, example.org).
 *
 * The convenience methods (get/post/request) of the parent call $this->create(),
 * so overriding create() covers them too; the remaining ones delegate.
 *
 * @license GPL-2.0-or-later
 */
final class FixtureHttpRequestFactory extends HttpRequestFactory {

	private HttpRequestFactory $live;
	private FixtureHttpStore $store;

	public static function wrap( HttpRequestFactory $live, string $directory, string $mode ): self {
		return new self( $live, new FixtureHttpStore( $directory, $mode ) );
	}

	private function __construct( HttpRequestFactory $live, FixtureHttpStore $store ) {
		$this->live = $live;
		$this->store = $store;
	}

	/**
	 * @param string $url
	 * @param array<string,mixed> $options see HttpRequestFactory::create
	 * @param string $caller
	 * @return \MediaWiki\Http\MWHttpRequest
	 */
	public function create( $url, array $options = [], $caller = __METHOD__ ) {
		if ( FixtureHttpStore::isLocalUrl( (string)$url ) ) {
			// The stack itself (wikibase/wdqs/ggb/…) is the target under
			// test — pass through to the live factory, never record/replay.
			return $this->live->create( $url, $options, $caller );
		}
		if ( $this->store->isRecord() ) {
			$method = strtoupper( (string)( $options['method'] ?? 'GET' ) );
			$postData = isset( $options['postData'] ) && is_array( $options['postData'] )
				? $options['postData']
				: [];
			$key = FixtureHttpStore::requestKey( $method, (string)$url, $postData );
			return new RecordingHttpRequest(
				$this->live->create( $url, $options, $caller ),
				$this->store,
				$key
			);
		}
		return new FixtureHttpRequest( (string)$url, $options, $caller, $this->store );
	}

	public function getUserAgent() {
		return $this->live->getUserAgent();
	}

	public function createMultiClient( $options = [] ) {
		return $this->live->createMultiClient( $options );
	}

	public function createGuzzleClient( array $config = [] ): Client {
		return $this->live->createGuzzleClient( $config );
	}
}
