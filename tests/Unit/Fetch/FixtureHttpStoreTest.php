<?php

declare( strict_types = 1 );

namespace Tests\Unit\Fetch;

use InvalidArgumentException;
use LibreScienceTools\Fetch\FixtureHttpStore;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @covers \LibreScienceTools\Fetch\FixtureHttpStore
 * @license GPL-2.0-or-later
 */
final class FixtureHttpStoreTest extends TestCase {

	private string $dir;

	protected function setUp(): void {
		$this->dir = sys_get_temp_dir() . '/http-fixture-store-' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->dir, 0775, true );
	}

	protected function tearDown(): void {
		foreach ( glob( $this->dir . '/*' ) ?: [] as $file ) {
			unlink( $file );
		}
		if ( is_dir( $this->dir ) ) {
			rmdir( $this->dir );
		}
	}

	public function testRequestKeyNormalizesTimestampsAndParameterOrder(): void {
		$key = FixtureHttpStore::requestKey(
			'get',
			'https://scifa1798830287.example.org/e2e-subdomain-page'
		);
		$this->assertSame(
			'GET https://scifa<timestamp>.example.org/e2e-subdomain-page',
			$key
		);
		$a = FixtureHttpStore::requestKey( 'POST', 'https://example.org/x', [ 'b' => 1, 'a' => 2 ] );
		$b = FixtureHttpStore::requestKey( 'POST', 'https://example.org/x', [ 'a' => 2, 'b' => 1 ] );
		$this->assertSame( $a, $b );
		$this->assertSame( 'POST https://example.org/x?a=2&b=1', $a );
		$this->assertSame(
			'GET https://example.org/',
			FixtureHttpStore::requestKey( 'GET', 'https://example.org/' )
		);
	}

	public function testStoreThenFindRoundTrips(): void {
		$store = new FixtureHttpStore( $this->dir, FixtureHttpStore::MODE_RECORD );
		$this->assertTrue( $store->isRecord() );
		$key = FixtureHttpStore::requestKey( 'GET', 'https://example.org/' );
		$this->assertNull( $store->find( $key ) );

		$store->store( $key, [
			'status' => 200,
			'headers' => [ 'content-type' => [ 'text/html' ] ],
		] + FixtureHttpStore::encodeBody( '<html>Example Domain</html>' ) );

		$replay = new FixtureHttpStore( $this->dir, FixtureHttpStore::MODE_REPLAY );
		$entry = $replay->find( $key );
		$this->assertNotNull( $entry );
		$this->assertSame( 200, $entry['status'] );
		$this->assertSame( '<html>Example Domain</html>', FixtureHttpStore::decodeBody( $entry ) );
		$this->assertFileExists( $replay->fixtureFile() );
	}

	public function testBinaryBodiesUseBase64AndRoundTrip(): void {
		$binary = "\x89PNG\r\n\x1a\n" . random_bytes( 32 );
		$encoded = FixtureHttpStore::encodeBody( $binary );
		$this->assertArrayHasKey( 'body_base64', $encoded );
		$this->assertArrayNotHasKey( 'body', $encoded );
		$this->assertSame( $binary, FixtureHttpStore::decodeBody( $encoded ) );
	}

	public function testTextBodiesStayReadable(): void {
		$encoded = FixtureHttpStore::encodeBody( "line1\nline2\n" );
		$this->assertSame( [ 'body' => "line1\nline2\n" ], $encoded );
	}

	public function testRecordedErrorEntryIsReturnedAsStored(): void {
		$store = new FixtureHttpStore( $this->dir );
		$key = FixtureHttpStore::requestKey( 'GET', 'https://no-such-host.invalid/page' );
		$store->store( $key, [ 'error' => 'Failed to connect' ] );
		$entry = ( new FixtureHttpStore( $this->dir ) )->find( $key );
		$this->assertSame( [ 'error' => 'Failed to connect' ], $entry );
	}

	public function testUnknownModeIsRejected(): void {
		$this->expectException( InvalidArgumentException::class );
		new FixtureHttpStore( $this->dir, 'live' );
	}

	public function testEmptyDirectoryIsRejected(): void {
		$this->expectException( InvalidArgumentException::class );
		new FixtureHttpStore( '   ' );
	}

	public function testMalformedFixtureFileFailsLoudly(): void {
		file_put_contents( $this->dir . '/http-fixtures.json', '{not json' );
		$store = new FixtureHttpStore( $this->dir );
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'Malformed HTTP fixture file' );
		$store->find( 'GET https://example.org/' );
	}
}
