<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Fetch;

use CookieJar;
use MediaWiki\Http\MWHttpRequest;
use MediaWiki\Status\Status;
use Psr\Log\LoggerInterface;

/**
 * Record-mode wrapper around a live MWHttpRequest: delegates the request to
 * the real network, then stores the response (status, headers, body — or the
 * transport error) in the fixture store under the request key.
 *
 * UploadFromUrl streams the body through a setCallback() callback instead of
 * buffering it in getContent(), so the wrapper intercepts setCallback() and
 * captures the chunks it forwards to the caller's callback.
 *
 * @license GPL-2.0-or-later
 */
final class RecordingHttpRequest extends MWHttpRequest {

	private MWHttpRequest $inner;
	private FixtureHttpStore $store;
	private string $key;
	private string $capturedBody = '';
	private bool $customCallback = false;

	public function __construct( MWHttpRequest $inner, FixtureHttpStore $store, string $key ) {
		$this->inner = $inner;
		$this->store = $store;
		$this->key = $key;
	}

	/**
	 * @return \MediaWiki\Status\StatusValue
	 */
	public function execute() {
		$status = $this->inner->execute();
		$httpCode = (int)$this->inner->getStatus();
		if ( !$status->isOK() && $httpCode === 0 ) {
			// No HTTP response at all: a transport failure (DNS, refused,
			// timeout). Recorded so the replay reproduces "the fetch fails"
			// without touching the network.
			$this->store->store( $this->key, [
				'error' => Status::wrap( $status )->getWikiText( false, false, 'en' ),
			] );
			return $status;
		}
		$body = $this->customCallback
			? $this->capturedBody
			: (string)$this->inner->getContent();
		$entry = [
			'status' => $httpCode,
			'headers' => $this->inner->getResponseHeaders(),
		] + FixtureHttpStore::encodeBody( $body );
		$this->store->store( $this->key, $entry );
		return $status;
	}

	public function setCallback( $callback ) {
		$this->customCallback = true;
		$this->inner->setCallback( function ( $fh, $buffer ) use ( $callback ) {
			$this->capturedBody .= $buffer;
			return $callback( $fh, $buffer );
		} );
	}

	public function getContent() {
		return $this->inner->getContent();
	}

	public function getStatus() {
		return $this->inner->getStatus();
	}

	public function isRedirect() {
		return $this->inner->isRedirect();
	}

	public function getResponseHeaders() {
		return $this->inner->getResponseHeaders();
	}

	public function getResponseHeader( $header ) {
		return $this->inner->getResponseHeader( $header );
	}

	public function getFinalUrl() {
		return $this->inner->getFinalUrl();
	}

	public function setHeader( $name, $value ) {
		$this->inner->setHeader( $name, $value );
	}

	public function setUserAgent( $UA ) {
		$this->inner->setUserAgent( $UA );
	}

	public function setData( array $args ) {
		$this->inner->setData( $args );
	}

	public function setCookieJar( CookieJar $jar ) {
		$this->inner->setCookieJar( $jar );
	}

	public function getCookieJar() {
		return $this->inner->getCookieJar();
	}

	public function setLogger( LoggerInterface $logger ): void {
		$this->inner->setLogger( $logger );
	}
}
