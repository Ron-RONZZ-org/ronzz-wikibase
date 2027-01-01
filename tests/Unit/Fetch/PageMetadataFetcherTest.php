<?php

declare( strict_types = 1 );

namespace Tests\Unit\Fetch;

use LibreScienceTools\Fetch\FixtureMissingException;
use LibreScienceTools\Fetch\PageMetadataFetcher;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @covers \LibreScienceTools\Fetch\PageMetadataFetcher
 * @license GPL-2.0-or-later
 */
final class PageMetadataFetcherTest extends TestCase {

	private const HTML = '<html><head><title>Example Domain</title>'
		. '<meta name="description" content="An example page."></head>'
		. '<body><p>Hello.</p></body></html>';

	public function testFetchExtractsMetadataFromInjectedTransport(): void {
		$fetcher = new PageMetadataFetcher( static fn ( string $url, float $timeout ): string => self::HTML );
		$meta = $fetcher->fetch( 'https://example.org/' );
		$this->assertNotNull( $meta );
		$this->assertSame( 'Example Domain', $meta->title );
	}

	public function testNetworkFailureReturnsNullNotThrow(): void {
		$fetcher = new PageMetadataFetcher( static function ( string $url, float $timeout ): string {
			throw new RuntimeException( 'HTTP http-request-failed' );
		} );
		$this->assertNull( $fetcher->fetch( 'https://example.org/' ) );
		$this->assertNull( $fetcher->fetchHtml( 'https://example.org/' ) );
	}

	public function testFixtureMissIsRethrownLoudly(): void {
		// A dev/CI replay miss is a fixture gap (a test bug), never a
		// silent "no metadata" — PageMetadataFetcher must not swallow it.
		$store = static function ( string $url, float $timeout ): string {
			throw new FixtureMissingException( 'No HTTP fixture for GET https://example.org/' );
		};
		$fetcher = new PageMetadataFetcher( $store );
		$this->expectException( FixtureMissingException::class );
		$fetcher->fetch( 'https://example.org/' );
	}

	public function testFetchHtmlRethrowsFixtureMiss(): void {
		$store = static function ( string $url, float $timeout ): string {
			throw new FixtureMissingException( 'No HTTP fixture for GET https://example.org/' );
		};
		$fetcher = new PageMetadataFetcher( $store );
		$this->expectException( FixtureMissingException::class );
		$fetcher->fetchHtml( 'https://example.org/' );
	}
}
