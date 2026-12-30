<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Fetch;

use MediaWiki\MediaWikiServices;

/**
 * Builds an external-fetch HTTP client: the polite rate-limited cURL client
 * by default, or the dev/CI fixture wrapper when
 * $wgLibreScienceToolsFetchFixtureDirectory is set.
 *
 * In replay mode the fixture client serves recorded responses and never
 * touches the network; in record mode it wraps the live rate-limited client
 * and stores each response in `<directory>/fetch-fixtures.json`.
 *
 * @license GPL-2.0-or-later
 */
final class FetchHttpClientFactory {

	/**
	 * @param string[] $allowedHosts SSRF allowlist for the live client
	 * @param float $minInterval per-host throttle interval in seconds
	 */
	public static function create(
		MediaWikiServices $services,
		array $allowedHosts = CurlHttpClient::DEFAULT_ALLOWED_HOSTS,
		float $minInterval = 1.0
	): HttpClientInterface {
		$config = $services->getMainConfig();
		$directory = trim( (string)$config->get( 'LibreScienceToolsFetchFixtureDirectory' ) );
		$mode = (string)$config->get( 'LibreScienceToolsFetchFixtureMode' );
		$live = new RateLimitedHttpClient( new CurlHttpClient( $allowedHosts ), $minInterval );
		if ( $directory === '' ) {
			return $live;
		}
		if ( $mode === FixtureHttpClient::MODE_RECORD ) {
			return new FixtureHttpClient( $directory, FixtureHttpClient::MODE_RECORD, $live );
		}
		return new FixtureHttpClient( $directory, FixtureHttpClient::MODE_REPLAY );
	}
}
