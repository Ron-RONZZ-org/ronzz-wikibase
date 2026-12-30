<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Fetch;

use InvalidArgumentException;

/**
 * Record/replay HttpClientInterface for the external-authority fetch layer.
 *
 * The dev/CI stack replays recorded provider responses from
 * `<directory>/fetch-fixtures.json` so the page-flow E2E does not depend on
 * live authority latency/flakiness (the provider parsing itself is covered
 * by the mocked unit tests, and live smoke by tools/fetch-smoke.php).
 * Production leaves the fixture directory empty and uses the live client.
 *
 * Modes:
 *  - replay (default): serve the stored JSON array for the canonical request
 *    key; a missing fixture is a loud ProviderException (never a silent live
 *    call). Stored HTTP-status errors (404/410 "not found", 429, ...) are
 *    replayed as the same ProviderException.
 *  - record: delegate to the live client, store each successful response
 *    (and status-bearing ProviderException) under the request key, and
 *    return/throw as the live call did. One JSON file, written under an
 *    exclusive lock.
 *
 * Request key: `<METHOD> <url>?<canonical-encoded params>` with parameter
 * keys sorted recursively so query/form ordering does not split a fixture,
 * and 10-digit unix timestamps normalized to `<timestamp>` (the page-flow
 * E2E embeds `int(time.time())` in some search titles; the provider lookup
 * itself is title-independent for those manual-fallback flows).
 *
 * @license GPL-2.0-or-later
 */
final class FixtureHttpClient implements HttpClientInterface {

	public const MODE_REPLAY = 'replay';
	public const MODE_RECORD = 'record';

	private const FIXTURE_FILE = 'fetch-fixtures.json';

	private string $fixtureFile;
	private string $mode;
	private ?HttpClientInterface $live;

	/** @var array<string,array<string,mixed>>|null */
	private ?array $fixtures = null;

	/**
	 * @param string $directory directory holding fetch-fixtures.json
	 * @param string $mode replay|record
	 * @param HttpClientInterface|null $live required in record mode
	 */
	public function __construct(
		string $directory,
		string $mode = self::MODE_REPLAY,
		?HttpClientInterface $live = null
	) {
		if ( $mode !== self::MODE_REPLAY && $mode !== self::MODE_RECORD ) {
			throw new InvalidArgumentException(
				"Unknown fetch fixture mode: {$mode} (expected replay or record)"
			);
		}
		if ( $directory === '' ) {
			throw new InvalidArgumentException( 'Fetch fixture directory must not be empty' );
		}
		if ( $mode === self::MODE_RECORD && $live === null ) {
			throw new InvalidArgumentException( 'Fetch fixture record mode requires a live client' );
		}
		$this->fixtureFile = rtrim( $directory, '/\\' ) . '/' . self::FIXTURE_FILE;
		$this->mode = $mode;
		$this->live = $live;
	}

	public function getJson( string $url, array $query = [], float $timeout = 10.0, int $maxBytes = 1048576, array $headers = [] ): array {
		return $this->handle(
			self::requestKey( 'GET', $url, $query ),
			fn (): array => $this->liveClient()->getJson( $url, $query, $timeout, $maxBytes, $headers )
		);
	}

	public function postForm( string $url, array $form = [], array $headers = [], float $timeout = 10.0, int $maxBytes = 1048576 ): array {
		return $this->handle(
			self::requestKey( 'POST', $url, $form ),
			fn (): array => $this->liveClient()->postForm( $url, $form, $headers, $timeout, $maxBytes )
		);
	}

	/**
	 * Canonical fixture key for a request.
	 *
	 * @param array<string,mixed> $params query or form parameters
	 */
	public static function requestKey( string $method, string $url, array $params = [] ): string {
		$encoded = http_build_query( self::normalizeParams( $params ) );
		$key = $encoded === '' ? "{$method} {$url}" : "{$method} {$url}?{$encoded}";
		return (string)preg_replace( '/\b\d{10}\b/', '<timestamp>', $key );
	}

	/**
	 * @param array<string,mixed> $value
	 * @return array<string,mixed>
	 */
	private static function normalizeParams( array $value ): array {
		$isList = array_is_list( $value );
		foreach ( $value as $key => $item ) {
			if ( is_array( $item ) ) {
				$value[$key] = self::normalizeParams( $item );
			}
		}
		if ( !$isList ) {
			ksort( $value );
		}
		return $value;
	}

	/**
	 * @param callable():array $liveCall
	 * @return array<string,mixed>
	 */
	private function handle( string $key, callable $liveCall ): array {
		if ( $this->mode === self::MODE_RECORD ) {
			try {
				$response = $liveCall();
			} catch ( ProviderException $e ) {
				if ( $e->getStatusCode() !== null ) {
					$this->store( $key, [ 'error' => [
						'message' => $e->getMessage(),
						'status' => $e->getStatusCode(),
						'retryAfter' => $e->getRetryAfter(),
					] ] );
				}
				throw $e;
			}
			$this->store( $key, [ 'response' => $response ] );
			return $response;
		}

		$fixtures = $this->loadFixtures();
		if ( !array_key_exists( $key, $fixtures ) ) {
			throw new ProviderException(
				"No fetch fixture for {$key} in {$this->fixtureFile}; "
				. 're-record with LibreScienceToolsFetchFixtureMode=record'
			);
		}
		$entry = $fixtures[$key];
		if ( isset( $entry['error'] ) && is_array( $entry['error'] ) ) {
			$error = $entry['error'];
			throw new ProviderException(
				(string)( $error['message'] ?? 'recorded provider error' ),
				isset( $error['status'] ) ? (int)$error['status'] : null,
				isset( $error['retryAfter'] ) ? (int)$error['retryAfter'] : null
			);
		}
		if ( !isset( $entry['response'] ) || !is_array( $entry['response'] ) ) {
			throw new ProviderException( "Malformed fetch fixture for {$key} in {$this->fixtureFile}" );
		}
		return $entry['response'];
	}

	private function liveClient(): HttpClientInterface {
		if ( $this->live === null ) {
			throw new ProviderException( 'Fetch fixture live client is not configured' );
		}
		return $this->live;
	}

	/**
	 * @return array<string,array<string,mixed>>
	 */
	private function loadFixtures(): array {
		if ( $this->fixtures !== null ) {
			return $this->fixtures;
		}
		if ( !is_file( $this->fixtureFile ) ) {
			$this->fixtures = [];
			return $this->fixtures;
		}
		$raw = file_get_contents( $this->fixtureFile );
		if ( $raw === false ) {
			throw new ProviderException( "Could not read fetch fixture file {$this->fixtureFile}" );
		}
		if ( trim( $raw ) === '' ) {
			$this->fixtures = [];
			return $this->fixtures;
		}
		$decoded = json_decode( $raw, true );
		if ( !is_array( $decoded ) ) {
			throw new ProviderException( "Malformed fetch fixture file {$this->fixtureFile}" );
		}
		$this->fixtures = $decoded;
		return $this->fixtures;
	}

	/**
	 * @param array<string,mixed> $entry
	 */
	private function store( string $key, array $entry ): void {
		$directory = dirname( $this->fixtureFile );
		if ( !is_dir( $directory ) && !mkdir( $directory, 0775, true ) && !is_dir( $directory ) ) {
			throw new ProviderException( "Could not create fetch fixture directory {$directory}" );
		}
		$handle = fopen( $this->fixtureFile, 'c+' );
		if ( $handle === false ) {
			throw new ProviderException( "Could not open fetch fixture file {$this->fixtureFile}" );
		}
		try {
			if ( !flock( $handle, LOCK_EX ) ) {
				throw new ProviderException( "Could not lock fetch fixture file {$this->fixtureFile}" );
			}
			$raw = stream_get_contents( $handle );
			$fixtures = [];
			if ( $raw !== false && trim( $raw ) !== '' ) {
				$decoded = json_decode( $raw, true );
				if ( !is_array( $decoded ) ) {
					throw new ProviderException( "Malformed fetch fixture file {$this->fixtureFile}" );
				}
				$fixtures = $decoded;
			}
			$fixtures[$key] = $entry;
			ksort( $fixtures );
			$json = json_encode(
				$fixtures,
				JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
			);
			if ( $json === false ) {
				throw new ProviderException( 'Could not encode fetch fixtures' );
			}
			rewind( $handle );
			ftruncate( $handle, 0 );
			fwrite( $handle, $json . "\n" );
			fflush( $handle );
			flock( $handle, LOCK_UN );
		} finally {
			fclose( $handle );
		}
	}
}
