<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\CloudflarePurge;

use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MediaWikiServices;

/**
 * Purge Cloudflare's cached copies of a file's public URLs.
 *
 * MediaWiki serves uploaded files with `Cache-Control: public, max-age=1209600,
 * immutable`, and wikibase.ronzz.org runs behind Cloudflare, so the bare
 * `/images/...` URL can keep returning a previous revision for up to 14 days
 * after a re-upload. The wiki's own media URLs are versioned with
 * `?_=<file timestamp>` (safe by construction); this class covers the
 * unversioned URL used by hand-typed links and API clients.
 *
 * A purge failure must never fail an upload, so nothing here throws.
 */
final class Purger {

	private const API_URL = 'https://api.cloudflare.com/client/v4/zones/%s/purge_cache';

	/** Cloudflare accepts at most 30 URLs per purge request. */
	private const MAX_URLS_PER_REQUEST = 30;

	/**
	 * Purge the given absolute file URLs.
	 *
	 * @param string[] $urls Absolute URLs (the original file and/or its thumbnails).
	 * @return array{requested: int, ok: int, failed: int, errors: string[]} What happened
	 */
	public static function purge( array $urls ): array {
		$result = [ 'requested' => 0, 'ok' => 0, 'failed' => 0, 'errors' => [] ];
		$config = MediaWikiServices::getInstance()->getMainConfig();
		if ( !$config->get( 'RonzzCloudflarePurgeEnabled' ) ) {
			return $result;
		}

		$server = (string)$config->get( 'Server' );
		$clean = [];
		foreach ( $urls as $url ) {
			if ( !is_string( $url ) || $url === '' ) {
				continue;
			}
			// MediaWiki may append request provenance (`?format=original`); the cached
			// object is the query-less URL, so purge that.
			$cut = strcspn( $url, '?#' );
			if ( $cut < strlen( $url ) ) {
				$url = substr( $url, 0, $cut );
			}
			$clean[] = self::absolute( $url, $server );
		}
		$clean = array_values( array_unique( $clean ) );
		if ( $clean === [] ) {
			return $result;
		}

		$zoneId = trim( (string)$config->get( 'RonzzCloudflarePurgeZoneId' ) );
		$token = self::readToken( (string)$config->get( 'RonzzCloudflarePurgeTokenFile' ) );
		if ( $zoneId === '' || $token === null ) {
			// Not configured yet (or deliberately disabled): stay quiet on uploads.
			LoggerFactory::getInstance( 'CloudflarePurge' )->debug(
				'Zone id or purge token file not configured; {count} URL(s) not purged',
				[ 'count' => count( $clean ), 'tokenFile' => $config->get( 'RonzzCloudflarePurgeTokenFile' ) ]
			);
			$result['requested'] = count( $clean );
			$result['failed'] = count( $clean );
			$result['errors'][] = 'zone id or purge token file is not configured';
			return $result;
		}

		$result['requested'] = count( $clean );
		$timeout = max( 1, (int)$config->get( 'RonzzCloudflarePurgeTimeout' ) );
		foreach ( array_chunk( $clean, self::MAX_URLS_PER_REQUEST ) as $chunk ) {
			[ $ok, $error ] = self::post( $zoneId, $token, $chunk, $timeout );
			if ( $ok ) {
				$result['ok'] += count( $chunk );
			} else {
				$result['failed'] += count( $chunk );
				$result['errors'][] = $error;
			}
		}
		return $result;
	}

	/**
	 * Read a single-line token file. Returns null when it is absent, unreadable or empty.
	 */
	private static function readToken( string $path ): ?string {
		if ( $path === '' || !is_file( $path ) || !is_readable( $path ) ) {
			return null;
		}
		$contents = file_get_contents( $path );
		if ( $contents === false ) {
			return null;
		}
		$token = trim( $contents );
		return $token === '' ? null : $token;
	}

	/**
	 * Expand a protocol-relative or root-relative URL against the wiki's server.
	 */
	private static function absolute( string $url, string $server ): string {
		if ( str_starts_with( $url, '//' ) ) {
			return 'https:' . $url;
		}
		if ( str_starts_with( $url, '/' ) ) {
			return rtrim( $server, '/' ) . $url;
		}
		return $url;
	}

	/**
	 * Send one purge request. Logs (never throws) on a non-200 response.
	 *
	 * @param string[] $urls
	 * @return array{0: bool, 1: string} [ok, error message]
	 */
	private static function post( string $zoneId, string $token, array $urls, int $timeout ): array {
		$logger = LoggerFactory::getInstance( 'CloudflarePurge' );
		$factory = MediaWikiServices::getInstance()->getHttpRequestFactory();
		$endpoint = sprintf( self::API_URL, rawurlencode( $zoneId ) );
		$request = $factory->create(
			$endpoint,
			[
				'method' => 'POST',
				'postData' => json_encode( [ 'files' => array_values( $urls ) ], JSON_UNESCAPED_SLASHES ),
				'timeout' => $timeout,
			],
			__METHOD__
		);
		$request->setHeader( 'Authorization', 'Bearer ' . $token );
		$request->setHeader( 'Content-Type', 'application/json' );

		$status = $request->execute();
		// execute() returns the HTTP code as an int, or a Status (whose `value` is the code)
		// when the request itself failed (connection error, non-2xx handled by the client).
		$code = is_object( $status ) && method_exists( $status, 'getValue' )
			? (int)$status->getValue()
			: (int)$status;
		if ( $code !== 200 ) {
			$body = trim( (string)$request->getContent() );
			$logger->warning(
				'Purge of {count} URL(s) failed with HTTP {status}: {body}',
				[ 'count' => count( $urls ), 'status' => (string)$code, 'body' => $body ]
			);
			return [ false, sprintf( 'HTTP %d: %s', $code, $body ) ];
		}
		$logger->info( 'Purged {count} URL(s) from Cloudflare', [ 'count' => count( $urls ) ] );
		return [ true, '' ];
	}
}
