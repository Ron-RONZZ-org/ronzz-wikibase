<?php

declare( strict_types = 1 );

namespace Tests\Unit\Fetch;

use InvalidArgumentException;
use LibreScienceTools\Fetch\FixtureHttpClient;
use LibreScienceTools\Fetch\ProviderException;
use PHPUnit\Framework\TestCase;

/**
 * Record/replay fixture HTTP client tests.
 *
 * @license GPL-2.0-or-later
 */
final class FixtureHttpClientTest extends TestCase {

	private string $dir;

	protected function setUp(): void {
		$this->dir = sys_get_temp_dir() . '/lst-fetch-fixtures-' . bin2hex( random_bytes( 6 ) );
	}

	protected function tearDown(): void {
		$this->removeDir( $this->dir );
	}

	private function removeDir( string $dir ): void {
		if ( is_dir( $dir ) ) {
			foreach ( scandir( $dir ) ?: [] as $entry ) {
				if ( $entry === '.' || $entry === '..' ) {
					continue;
				}
				$path = $dir . '/' . $entry;
				is_dir( $path ) ? $this->removeDir( $path ) : unlink( $path );
			}
			rmdir( $dir );
		}
	}

	public function testRequestKeySortsParamsRecursively(): void {
		$this->assertSame(
			'GET https://api.example.test/works?a=1&b=2&nested%5Bx%5D=3&nested%5By%5D=4',
			FixtureHttpClient::requestKey(
				'GET',
				'https://api.example.test/works',
				[ 'b' => 2, 'a' => 1, 'nested' => [ 'y' => 4, 'x' => 3 ] ]
			)
		);
		$this->assertSame(
			'POST https://api.example.test/works',
			FixtureHttpClient::requestKey( 'POST', 'https://api.example.test/works' )
		);
	}

	public function testRequestKeyNormalizesUnixTimestamps(): void {
		$this->assertSame(
			FixtureHttpClient::requestKey(
				'GET', 'https://api.example.test/works',
				[ 'search' => 'Page-flow E2E book autofill 1798664144' ]
			),
			FixtureHttpClient::requestKey(
				'GET', 'https://api.example.test/works',
				[ 'search' => 'Page-flow E2E book autofill 1798999999' ]
			)
		);
	}

	public function testRecordThenReplayGetJson(): void {
		$payload = [ 'results' => [ [ 'id' => 'W2741809807', 'title' => 'A work' ] ] ];
		$live = ( new FakeHttpClient() )->onJson( 'api.openalex.org/works', $payload );
		$record = new FixtureHttpClient( $this->dir, FixtureHttpClient::MODE_RECORD, $live );
		$url = 'https://api.openalex.org/works';
		$params = [ 'search' => 'A work', 'per-page' => 5 ];

		$this->assertSame( $payload, $record->getJson( $url, $params ) );
		$this->assertFileExists( $this->dir . '/fetch-fixtures.json' );
		$this->assertCount( 1, $live->calls );

		$replay = new FixtureHttpClient( $this->dir );
		// Parameter order differs: the canonical key must still hit.
		$reordered = [ 'per-page' => 5, 'search' => 'A work' ];
		$this->assertSame( $payload, $replay->getJson( $url, $reordered ) );
	}

	public function testRecordThenReplayErrorStatus(): void {
		$live = ( new FakeHttpClient() )
			->onHttpError( 'api.crossref.org/works', 404 );
		$record = new FixtureHttpClient( $this->dir, FixtureHttpClient::MODE_RECORD, $live );
		$url = 'https://api.crossref.org/works/10.9999/missing';

		try {
			$record->getJson( $url );
			$this->fail( 'expected a ProviderException from the live client' );
		} catch ( ProviderException $e ) {
			$this->assertSame( 404, $e->getStatusCode() );
		}

		$replay = new FixtureHttpClient( $this->dir );
		try {
			$replay->getJson( $url );
			$this->fail( 'expected the recorded ProviderException on replay' );
		} catch ( ProviderException $e ) {
			$this->assertSame( 404, $e->getStatusCode() );
		}
	}

	public function testReplayMissingFixtureFailsLoudly(): void {
		$replay = new FixtureHttpClient( $this->dir );
		$this->expectException( ProviderException::class );
		$this->expectExceptionMessageMatches( '/No fetch fixture for GET https:\/\/api\.openalex\.org\/authors/' );
		$replay->getJson( 'https://api.openalex.org/authors', [ 'search' => 'Ada' ] );
	}

	public function testRecordThenReplayPostForm(): void {
		$payload = [ 'access_token' => 'token', 'orcid' => '0000-0002-1825-0097' ];
		$live = ( new FakeHttpClient() )->onJson( 'pub.orcid.org/v3.0', $payload );
		$record = new FixtureHttpClient( $this->dir, FixtureHttpClient::MODE_RECORD, $live );
		$url = 'https://pub.orcid.org/v3.0/expanded-search/';
		$form = [ 'q' => 'family-name:Hopper', 'rows' => 10 ];

		$this->assertSame( $payload, $record->postForm( $url, $form ) );

		$replay = new FixtureHttpClient( $this->dir );
		$this->assertSame( $payload, $replay->postForm( $url, [ 'rows' => 10, 'q' => 'family-name:Hopper' ] ) );
	}

	public function testRejectsUnknownModeAndMissingLiveClient(): void {
		$this->expectException( InvalidArgumentException::class );
		new FixtureHttpClient( $this->dir, 'bogus' );
	}

	public function testRecordModeRequiresLiveClient(): void {
		$this->expectException( InvalidArgumentException::class );
		new FixtureHttpClient( $this->dir, FixtureHttpClient::MODE_RECORD );
	}

	public function testRejectsEmptyDirectory(): void {
		$this->expectException( InvalidArgumentException::class );
		new FixtureHttpClient( '' );
	}
}
