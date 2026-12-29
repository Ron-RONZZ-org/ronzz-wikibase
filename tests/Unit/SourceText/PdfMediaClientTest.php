<?php

declare( strict_types = 1 );

namespace Tests\Unit\SourceText;

use LibreScienceTools\SourceText\PdfMediaClient;
use PHPUnit\Framework\TestCase;

/**
 * @covers \LibreScienceTools\SourceText\PdfMediaClient
 * @license GPL-2.0-or-later
 */
final class PdfMediaClientTest extends TestCase {

	public function testPageRangeBuildsABoundedWindow(): void {
		// Total unknown yet: the window still bounds the request.
		$this->assertSame( '1-20', PdfMediaClient::pageRange( 1, 20, 0 ) );
		// The end never passes the document's page count.
		$this->assertSame( '1-5', PdfMediaClient::pageRange( 1, 20, 5 ) );
		$this->assertSame( '21-40', PdfMediaClient::pageRange( 21, 20, 536 ) );
		// The last window is clipped to the last page.
		$this->assertSame( '521-536', PdfMediaClient::pageRange( 521, 20, 536 ) );
		// A single-page window.
		$this->assertSame( '7-7', PdfMediaClient::pageRange( 7, 1, 10 ) );
	}

	public function testPageRangeNeverProducesAnInvertedRange(): void {
		$this->assertSame( '1-1', PdfMediaClient::pageRange( 0, 0, 0 ) );
		// A start past the known total still yields a valid, non-inverted range.
		$this->assertSame( '12-12', PdfMediaClient::pageRange( 12, 5, 10 ) );
	}
}
