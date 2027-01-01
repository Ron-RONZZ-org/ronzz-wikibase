<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Fetch;

use InvalidArgumentException;
use RuntimeException;

/**
 * JSON store of recorded outbound HTTP responses for the dev/CI
 * HttpRequestFactory replay seam (FixtureHttpRequestFactory).
 *
 * The mediawiki-mcp fetch-fixture client (FixtureHttpClient) covers the
 * extension's own HTTP client interface; this store covers mediawiki core's
 * HttpRequestFactory instead — the page the extension's PageMetadataFetcher
 * and MediaWiki's UploadFromUrl both fetch through. Same directory as the
 * fetch fixtures (`<fixtures>/fetch/`), its own file (`http-fixtures.json`).
 *
 * Entry shape (keyed by `METHOD <url>` — 10-digit unix timestamps
 * normalized to `<timestamp>`, so run-unique test hosts match across runs):
 *   - success: { "status": 200, "headers": {"name": ["value"]}, "body": "…" }
 *     or { "status": 404, …, "body_base64": "…" } for binary bodies;
 *   - recorded transport failure (DNS/refused/timeout): { "error": "…" }.
 *
 * Missing entries are a loud FixtureMissingException at replay time.
 *
 * @license GPL-2.0-or-later
 */
final class FixtureHttpStore {

	public const MODE_REPLAY = 'replay';
	public const MODE_RECORD = 'record';

	private const FIXTURE_FILE = 'http-fixtures.json';

	private string $fixtureFile;
	private string $mode;

	/** @var array<string,array<string,mixed>>|null */
	private ?array $fixtures = null;

	/**
	 * @param string $directory directory holding http-fixtures.json
	 * @param string $mode replay|record
	 */
	public function __construct( string $directory, string $mode = self::MODE_REPLAY ) {
		if ( $mode !== self::MODE_REPLAY && $mode !== self::MODE_RECORD ) {
			throw new InvalidArgumentException(
				"Unknown HTTP fixture mode: {$mode} (expected replay or record)"
			);
		}
		if ( trim( $directory ) === '' ) {
			throw new InvalidArgumentException( 'HTTP fixture directory must not be empty' );
		}
		$this->fixtureFile = rtrim( $directory, '/\\' ) . '/' . self::FIXTURE_FILE;
		$this->mode = $mode;
	}

	public function mode(): string {
		return $this->mode;
	}

	public function isRecord(): bool {
		return $this->mode === self::MODE_RECORD;
	}

	public function fixtureFile(): string {
		return $this->fixtureFile;
	}

	/**
	 * Canonical fixture key for a request: `<METHOD> <url>` plus the
	 * canonical-encoded POST body when present (parameter order cannot split
	 * a fixture), with 10-digit unix timestamps normalized to `<timestamp>`
	 * (the page-flow E2E embeds `int(time.time())` in some test hosts).
	 *
	 * @param array<string,mixed> $postData
	 */
	public static function requestKey( string $method, string $url, array $postData = [] ): string {
		$encoded = http_build_query( self::normalizeParams( $postData ) );
		$key = strtoupper( $method ) . ' ' . $url
			. ( $encoded === '' ? '' : '?' . $encoded );
		// Digit-bounded (not \b): the page-flow E2E embeds the timestamp in
		// a host LABEL too (https://scifa<ts>.example.org/...), where \b
		// would not match between a letter and a digit.
		return (string)preg_replace( '/(?<!\d)\d{10}(?!\d)/', '<timestamp>', $key );
	}

	/**
	 * Whether a URL points at the dev/CI stack itself (a single-label Docker
	 * service name such as wikibase/wdqs/ggb/mysql, or a loopback address).
	 * Those requests are NOT replayed: the stack under test IS their target
	 * and they are deterministic by construction; only external hosts are
	 * served from fixtures.
	 */
	public static function isLocalUrl( string $url ): bool {
		$host = parse_url( $url, PHP_URL_HOST );
		if ( !is_string( $host ) ) {
			return false;
		}
		$host = strtolower( trim( $host, '[]' ) );
		if ( $host === '' || $host === 'localhost' || str_ends_with( $host, '.localhost' ) ) {
			return true;
		}
		if ( !str_contains( $host, '.' ) ) {
			return true; // single-label Docker/service hostname (wikibase, wdqs, …)
		}
		if ( filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			return str_starts_with( $host, '127.' );
		}
		return $host === '::1';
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
	 * @return array<string,mixed>|null null when no fixture is recorded
	 */
	public function find( string $key ): ?array {
		$fixtures = $this->loadFixtures();
		if ( !array_key_exists( $key, $fixtures ) ) {
			return null;
		}
		if ( !is_array( $fixtures[$key] ) ) {
			throw new RuntimeException(
				"Malformed HTTP fixture for {$key} in {$this->fixtureFile}"
			);
		}
		return $fixtures[$key];
	}

	/**
	 * @param array<string,mixed> $entry
	 */
	public function store( string $key, array $entry ): void {
		$directory = dirname( $this->fixtureFile );
		if ( !is_dir( $directory ) && !mkdir( $directory, 0775, true ) && !is_dir( $directory ) ) {
			throw new RuntimeException( "Could not create HTTP fixture directory {$directory}" );
		}
		$handle = fopen( $this->fixtureFile, 'c+' );
		if ( $handle === false ) {
			throw new RuntimeException( "Could not open HTTP fixture file {$this->fixtureFile}" );
		}
		try {
			if ( !flock( $handle, LOCK_EX ) ) {
				throw new RuntimeException( "Could not lock HTTP fixture file {$this->fixtureFile}" );
			}
			$raw = stream_get_contents( $handle );
			$fixtures = [];
			if ( $raw !== false && trim( $raw ) !== '' ) {
				$decoded = json_decode( $raw, true );
				if ( !is_array( $decoded ) ) {
					throw new RuntimeException( "Malformed HTTP fixture file {$this->fixtureFile}" );
				}
				$fixtures = $decoded;
			}
			$fixtures[$key] = $entry;
			ksort( $fixtures );
			$json = json_encode( $fixtures, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
			if ( $json === false ) {
				throw new RuntimeException( 'Could not encode HTTP fixtures' );
			}
			rewind( $handle );
			ftruncate( $handle, 0 );
			fwrite( $handle, $json . "\n" );
			fflush( $handle );
			flock( $handle, LOCK_UN );
		} finally {
			fclose( $handle );
		}
		// Keep the in-memory copy coherent for the rest of the request.
		$this->fixtures = $fixtures;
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
			throw new RuntimeException( "Could not read HTTP fixture file {$this->fixtureFile}" );
		}
		if ( trim( $raw ) === '' ) {
			$this->fixtures = [];
			return $this->fixtures;
		}
		$decoded = json_decode( $raw, true );
		if ( !is_array( $decoded ) ) {
			throw new RuntimeException( "Malformed HTTP fixture file {$this->fixtureFile}" );
		}
		$this->fixtures = $decoded;
		return $this->fixtures;
	}

	/**
	 * Body encoding: readable `body` for UTF-8 text (HTML pages stay
	 * reviewable in the fixture diff), `body_base64` for binary bytes.
	 *
	 * @return array{body:string}|array{body_base64:string}
	 */
	public static function encodeBody( string $body ): array {
		if ( mb_check_encoding( $body, 'UTF-8' ) && !str_contains( $body, "\0" ) ) {
			return [ 'body' => $body ];
		}
		return [ 'body_base64' => base64_encode( $body ) ];
	}

	/**
	 * @param array<string,mixed> $entry
	 */
	public static function decodeBody( array $entry ): string {
		if ( isset( $entry['body_base64'] ) && is_string( $entry['body_base64'] ) ) {
			$decoded = base64_decode( $entry['body_base64'], true );
			if ( $decoded === false ) {
				throw new RuntimeException( 'Malformed HTTP fixture body_base64' );
			}
			return $decoded;
		}
		return isset( $entry['body'] ) && is_string( $entry['body'] ) ? $entry['body'] : '';
	}
}
