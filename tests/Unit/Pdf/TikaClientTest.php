<?php

declare( strict_types = 1 );

namespace Tests\Unit\Pdf;

use EmbeddableContent\Pdf\TikaClient;
use EmbeddableContent\Pdf\TikaException;
use PHPUnit\Framework\TestCase;

/**
 * @covers \EmbeddableContent\Pdf\TikaClient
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

}
