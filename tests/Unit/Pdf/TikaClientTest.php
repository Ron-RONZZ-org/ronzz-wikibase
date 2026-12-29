<?php

declare( strict_types = 1 );

namespace Tests\Unit\Pdf;

use LibreScienceTools\Pdf\TikaClient;
use LibreScienceTools\Pdf\TikaException;
use PHPUnit\Framework\TestCase;

/**
 * @covers \LibreScienceTools\Pdf\TikaClient
 * @license GPL-2.0-or-later
 */
final class TikaClientTest extends TestCase {

	private string $pdf;

	protected function setUp(): void {
		$this->pdf = tempnam( sys_get_temp_dir(), 'tika-test' );
		file_put_contents( $this->pdf, '%PDF-1.4 test' );
	}

	protected function tearDown(): void {
		@unlink( $this->pdf );
	}

	public function testParsesTheTikaFourEnvelope(): void {
		$client = new TikaClient( 'http://tika:9998/tika/json/md', 10.0, static function (): array {
			return [ 200, json_encode( [ 'tk:content' => "# Heading\n\nText." ] ), '' ];
		} );
		$result = $client->extractMarkdown( $this->pdf );
		$this->assertSame( "# Heading\n\nText.", $result['markdown'] );
		$this->assertFalse( $result['partial'] );
	}

	public function testAcceptsTheTikaThreeContentField(): void {
		$client = new TikaClient( 'http://tika', 10.0, static function (): array {
			return [ 200, json_encode( [ 'X-TIKA:content' => 'Legacy.' ] ), '' ];
		} );
		$this->assertSame( 'Legacy.', $client->extractMarkdown( $this->pdf )['markdown'] );
	}

	public function testMarksAPartialContainerException(): void {
		$client = new TikaClient( 'http://tika', 10.0, static function (): array {
			return [ 200, json_encode( [
				'tk:content' => 'Partial text',
				'status' => 'PARTIAL_TIMEOUT',
				'tk:exception:container-exception' => 'timed out',
			] ), '' ];
		} );
		$result = $client->extractMarkdown( $this->pdf );
		$this->assertTrue( $result['partial'] );
	}

	public function testHttpFailureThrows(): void {
		$client = new TikaClient( 'http://tika', 10.0, static function (): array {
			return [ 503, json_encode( [ 'status' => 'TIMEOUT' ] ), '' ];
		} );
		$this->expectException( TikaException::class );
		$client->extractMarkdown( $this->pdf );
	}

	public function testNonJsonThrows(): void {
		$client = new TikaClient( 'http://tika', 10.0, static function (): array {
			return [ 200, '<html>', '' ];
		} );
		$this->expectException( TikaException::class );
		$client->extractMarkdown( $this->pdf );
	}

	public function testEndpointsDeriveHtmlAndMarkdownFromTheConfiguredEndpoint(): void {
		$this->assertSame(
			[ 'http://127.0.0.1:9998/tika/json/md', 'http://127.0.0.1:9998/tika/html' ],
			TikaClient::endpoints( 'http://127.0.0.1:9998/tika/json/md' )
		);
		$this->assertSame(
			[ 'http://tika:9998/tika/json/md', 'http://tika:9998/tika/html' ],
			TikaClient::endpoints( 'http://tika:9998' )
		);
	}

	public function testPaginatedExtractionRequestsHtmlThenMarkdownWithPageMarkers(): void {
		$calls = [];
		$pdfTransport = static function ( string $endpoint, string $path, float $timeout, string $accept ) use ( &$calls ): array {
			$calls[] = [ 'pdf', $endpoint, $accept ];
			return [
				200,
				'<body><div class="page"><p>First</p></div><div class="page"><p>Second</p></div></body>',
				'',
			];
		};
		$bodyTransport = static function ( string $endpoint, string $body, string $contentType, float $timeout, string $accept ) use ( &$calls ): array {
			$calls[] = [ 'body', $endpoint, $contentType, $accept ];
			if ( !str_contains( $body, 'WBPAGEMARK1END' ) || !str_contains( $body, 'WBPAGEMARK2END' ) ) {
				return [ 500, '', 'markers were not injected' ];
			}
			return [
				200,
				json_encode( [
					'tk:content' => "Title

WBPAGEMARK1END

First

WBPAGEMARK2END

Second
",
				] ),
				'',
			];
		};
		$client = new TikaClient(
			'http://tika:9998/tika/json/md',
			10.0,
			$pdfTransport,
			$bodyTransport
		);
		$result = $client->extractPaginatedMarkdown( $this->pdf );
		$this->assertSame( 2, $result['pageCount'] );
		$this->assertFalse( $result['partial'] );
		$this->assertSame(
			"<!-- wb-page:1 -->\nTitle\n\nFirst\n\n<!-- wb-page:2 -->\nSecond",
			trim( $result['markdown'] )
		);
		$this->assertSame(
			[
				[ 'pdf', 'http://tika:9998/tika/html', 'text/html' ],
				[ 'body', 'http://tika:9998/tika/json/md', 'text/html', 'application/json' ],
			],
			$calls
		);
	}

	public function testPaginatedExtractionFallsBackToSinglePageWhenNoPageDivs(): void {
		$bodyTransport = static function (): array {
			return [ 200, json_encode( [ 'tk:content' => 'unused' ] ), '' ];
		};
		// The fallback calls the Markdown endpoint through the PDF transport;
		// the HTML endpoint answers without page divs.
		$transport = static function ( string $endpoint ) {
			if ( str_ends_with( $endpoint, '/tika/html' ) ) {
				return [ 200, '<p>No page divs</p>', '' ];
			}
			return [ 200, json_encode( [ 'tk:content' => 'Flat text' ] ), '' ];
		};
		$client = new TikaClient( 'http://tika', 10.0, $transport, $bodyTransport );
		$result = $client->extractPaginatedMarkdown( $this->pdf );
		$this->assertSame( 1, $result['pageCount'] );
		$this->assertSame( "<!-- wb-page:1 -->\nFlat text", $result['markdown'] );
	}

	public function testNoOcrStrategyUsesThePresetRouteForTheHtmlRequest(): void {
		$htmlEndpoint = null;
		$pdfTransport = static function ( string $endpoint ) use ( &$htmlEndpoint ): array {
			$htmlEndpoint = $endpoint;
			return [
				200,
				'<body><div class="page"><p>First</p></div><div class="page"><p>Second</p></div></body>',
				'',
			];
		};
		$bodyTransport = static function (): array {
			return [
				200,
				json_encode( [
					'tk:content' => "WBPAGEMARK1END\nFirst\n\nWBPAGEMARK2END\nSecond",
				] ),
				'',
			];
		};
		$client = new TikaClient(
			'http://tika:9998/tika/json/md',
			10.0,
			$pdfTransport,
			$bodyTransport
		);
		$result = $client->extractPaginatedMarkdown( $this->pdf, TikaClient::OCR_NO );
		$this->assertSame( 'http://tika:9998/tika/preset/no-ocr/html', $htmlEndpoint );
		$this->assertSame( 2, $result['pageCount'] );
		$this->assertTrue( $client->supportsNoOcr() );
		$this->assertNull( $client->noOcrFailure() );
	}

	public function testPresetEndpointBuildsTikaFourPresetRoutesAndRejectsBadNames(): void {
		$this->assertSame(
			'http://127.0.0.1:9998/tika/preset/no-ocr/html',
			TikaClient::presetEndpoint( 'http://127.0.0.1:9998/tika/json/md', 'no-ocr' )
		);
		$this->assertSame(
			'http://tika:9998/tika/preset/no_ocr.v2/html',
			TikaClient::presetEndpoint( 'http://tika:9998', 'no_ocr.v2' )
		);
		$this->assertNull( TikaClient::presetEndpoint( 'http://tika', '' ) );
		$this->assertNull( TikaClient::presetEndpoint( 'http://tika', 'bad name' ) );
		$this->assertNull( TikaClient::presetEndpoint( 'http://tika', '../etc' ) );
		// Tika reserves the `config` path prefix.
		$this->assertNull( TikaClient::presetEndpoint( 'http://tika', 'config-anything' ) );
	}

	public function testHasTextLayerThresholdIsPerPageNonWhitespaceCharacters(): void {
		$chars = TikaClient::MIN_TEXT_CHARS_PER_PAGE;
		$this->assertTrue(
			TikaClient::hasTextLayer( str_repeat( 'a', $chars ), 1 )
		);
		$this->assertFalse(
			TikaClient::hasTextLayer( str_repeat( 'a', $chars - 1 ), 1 )
		);
		$this->assertFalse(
			TikaClient::hasTextLayer( str_repeat( 'a', $chars * 2 - 1 ), 2 )
		);
		// Whitespace and the wb-page comments are not text-layer content.
		$this->assertFalse(
			TikaClient::hasTextLayer( "<!-- wb-page:1 -->\n" . str_repeat( "a \n", $chars - 1 ), 1 )
		);
		$this->assertTrue(
			TikaClient::hasTextLayer(
				"<!-- wb-page:1 -->\n" . str_repeat( 'a', $chars )
				. "\n\n<!-- wb-page:2 -->\n" . str_repeat( 'b', $chars ),
				2
			)
		);
		$this->assertFalse( TikaClient::hasTextLayer( str_repeat( 'a', $chars ), 0 ) );
	}

	public function testFailedNoOcrRequestIsRememberedAndTheClientFallsBackToAuto(): void {
		$endpoints = [];
		$pdfTransport = static function ( string $endpoint ) use ( &$endpoints ): array {
			$endpoints[] = $endpoint;
			if ( str_contains( $endpoint, '/preset/' ) ) {
				return [ 404, 'Unknown preset', '' ];
			}
			return [ 200, '<div class="page"><p>Text</p></div>', '' ];
		};
		$bodyTransport = static function (): array {
			return [ 200, json_encode( [ 'tk:content' => "WBPAGEMARK1END\nText" ] ), '' ];
		};
		$client = new TikaClient( 'http://tika:9998', 10.0, $pdfTransport, $bodyTransport );
		try {
			$client->extractPaginatedMarkdown( $this->pdf, TikaClient::OCR_NO );
			$this->fail( 'a failed no-OCR request must throw' );
		} catch ( TikaException $e ) {
			$this->assertStringContainsString( '404', $e->getMessage() );
		}
		$this->assertFalse( $client->supportsNoOcr() );
		$this->assertSame( 'HTTP 404', $client->noOcrFailure() );
		// The OCR-auto path still uses the regular HTML endpoint.
		$result = $client->extractPaginatedMarkdown( $this->pdf, TikaClient::OCR_AUTO );
		$this->assertSame( 'http://tika:9998/tika/html', $endpoints[ count( $endpoints ) - 1 ] );
		$this->assertSame( 1, $result['pageCount'] );
	}

	public function testPerRequestTimeoutShortensButNeverLengthensTheConfiguredTimeout(): void {
		$timeouts = [];
		$pdfTransport = static function (
			string $endpoint,
			string $path,
			float $timeout
		) use ( &$timeouts ): array {
			$timeouts[] = $timeout;
			return [ 200, '<div class="page"><p>Text</p></div>', '' ];
		};
		$bodyTransport = static function (
			string $endpoint,
			string $body,
			string $contentType,
			float $timeout
		) use ( &$timeouts ): array {
			$timeouts[] = $timeout;
			return [ 200, json_encode( [ 'tk:content' => "WBPAGEMARK1END\nText" ] ), '' ];
		};
		$client = new TikaClient( 'http://tika', 10.0, $pdfTransport, $bodyTransport );
		$this->assertSame( 10.0, $client->timeout() );
		$client->extractPaginatedMarkdown( $this->pdf, TikaClient::OCR_AUTO, 3.0 );
		$this->assertSame( [ 3.0, 3.0 ], $timeouts );
		$timeouts = [];
		$client->extractPaginatedMarkdown( $this->pdf, TikaClient::OCR_AUTO, 99.0 );
		$this->assertSame( [ 10.0, 10.0 ], $timeouts );
	}

}
