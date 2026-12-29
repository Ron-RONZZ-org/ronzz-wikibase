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

	public function testNextWindowStartAdvancesWhenTheServiceReturnsNull(): void {
		// next_page advances inside the requested window.
		$this->assertSame( 15, PdfMediaClient::nextWindowStart( 1, 20, 15, 100 ) );
		// null next_page with pages remaining still advances by one window.
		$this->assertSame( 21, PdfMediaClient::nextWindowStart( 1, 20, null, 100 ) );
		// the last window ends the document.
		$this->assertNull( PdfMediaClient::nextWindowStart( 81, 20, null, 100 ) );
		// next_page past the total is ignored, the window still advances.
		$this->assertSame( 21, PdfMediaClient::nextWindowStart( 1, 20, 120, 100 ) );
		// an unknown total with no next_page stops (cannot know there is more).
		$this->assertNull( PdfMediaClient::nextWindowStart( 1, 20, null, 0 ) );
	}
}
