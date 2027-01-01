<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Fetch;

use MediaWiki\Http\MWHttpRequest;
use StatusValue;

/**
 * An MWHttpRequest that replays a recorded response from the dev/CI HTTP
 * fixture store instead of touching the network (no DNS, no TCP, no TLS).
 *
 * The URL is still validated by the callers' own SSRF guards before the
 * request is created (SsrfGuard in PageMetadataFetcher, UploadFromUrl's
 * canFetchFileFromUrl), so the URL-handling/validation code paths stay
 * covered — only the transport is replayed.
 *
 * A request with no recorded entry throws FixtureMissingException (loud,
 * never a silent live fallback). A recorded transport failure replays as a
 * fatal Status, exactly as the live request reported it.
 *
 * @license GPL-2.0-or-later
 */
final class FixtureHttpRequest extends MWHttpRequest {

	private FixtureHttpStore $store;

	/**
	 * @param array<string,mixed> $options HttpRequestFactory::create() options
	 */
	public function __construct( string $url, array $options, string $caller, FixtureHttpStore $store ) {
		$options += [ 'timeout' => 30, 'connectTimeout' => 10 ];
		parent::__construct( $url, $options, $caller );
		$this->store = $store;
	}

	/**
	 * @return StatusValue
	 */
	public function execute() {
		$method = strtoupper( (string)$this->method );
		$postData = is_array( $this->postData ) ? $this->postData : [];
		$key = FixtureHttpStore::requestKey( $method, (string)$this->url, $postData );
		$entry = $this->store->find( $key );
		if ( $entry === null ) {
			throw new FixtureMissingException(
				"No HTTP fixture for {$key} in {$this->store->fixtureFile()}; "
				. 'record it with the CI record_http_fixtures workflow_dispatch input '
				. '(or record mode) and commit the fixture — do NOT rerun the job'
			);
		}
		if ( isset( $entry['error'] ) ) {
			$this->status = StatusValue::newFatal( 'http-request-failed', (string)$entry['error'] );
			return $this->status;
		}

		$status = (int)( $entry['status'] ?? 200 );
		$headers = isset( $entry['headers'] ) && is_array( $entry['headers'] ) ? $entry['headers'] : [];
		$this->headerList = [ "HTTP/1.1 {$status} OK" ];
		foreach ( $headers as $name => $values ) {
			foreach ( (array)$values as $value ) {
				$this->headerList[] = $name . ': ' . $value;
			}
		}
		$this->parseHeader();
		$this->setStatus();

		if ( $this->callback === null ) {
			$this->doSetCallback( null );
		}
		$this->content = '';
		// The callback receives ($resource, $content); replay has no
		// resource, and the stock/streaming callbacks ignore it.
		( $this->callback )( null, FixtureHttpStore::decodeBody( $entry ) );
		return $this->status;
	}
}
