<?php

declare( strict_types = 1 );

namespace Tests\Unit\Spec;

use LibreScienceTools\Spec\ContentProvenance;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the shared content-provenance rule.
 *
 * @covers \LibreScienceTools\Spec\ContentProvenance
 * @license GPL-2.0-or-later
 */
final class ContentProvenanceTest extends TestCase {

	public function testKnownProviderKindsComposeAndSplit(): void {
		foreach ( [ 'openalex', 'crossref', 'wikipedia' ] as $kind ) {
			$this->assertSame( [ $kind, null ], ContentProvenance::compose( $kind, '' ) );
			$this->assertSame(
				[ 'kind' => $kind, 'detail' => '' ],
				ContentProvenance::split( $kind )
			);
			$this->assertSame(
				[ 'type' => 'known', 'value' => $kind ],
				ContentProvenance::describe( $kind )
			);
		}
		// The legacy `site` key is still recognised on read.
		$this->assertSame(
			[ 'type' => 'known', 'value' => 'site' ],
			ContentProvenance::describe( 'site' )
		);
		// A known kind rejects a detail.
		$this->assertIsString( ContentProvenance::compose( 'openalex', 'extra' )[1] );
	}

	public function testUrlProvenanceRequiresHttpUrl(): void {
		$url = 'https://example.org/paper';
		$this->assertSame( [ $url, null ], ContentProvenance::compose( 'url', $url ) );
		$this->assertSame(
			[ 'kind' => 'url', 'detail' => $url ],
			ContentProvenance::split( $url )
		);
		$this->assertSame(
			[ 'type' => 'url', 'value' => $url ],
			ContentProvenance::describe( $url )
		);
		$this->assertIsString( ContentProvenance::compose( 'url', 'not a url' )[1] );
		$this->assertIsString( ContentProvenance::compose( 'url', 'ftp://example.org/x' )[1] );
	}

	public function testOtherProvenanceIsOneShortLine(): void {
		$this->assertSame( [ 'publisher website', null ], ContentProvenance::compose( 'other', 'publisher website' ) );
		$this->assertSame(
			[ 'kind' => 'other', 'detail' => 'publisher website' ],
			ContentProvenance::split( 'publisher website' )
		);
		$this->assertSame(
			[ 'type' => 'text', 'value' => 'publisher website' ],
			ContentProvenance::describe( 'publisher website' )
		);
		$this->assertIsString( ContentProvenance::compose( 'other', '' )[1] );
		$this->assertIsString( ContentProvenance::compose( 'other', "two\nlines" )[1] );
		// A URL typed under `other` redirects to the url kind.
		$this->assertIsString( ContentProvenance::compose( 'other', 'https://example.org/a' )[1] );
		$this->assertIsString( ContentProvenance::compose( 'other', str_repeat( 'a', 201 ) )[1] );
	}

	public function testBlankAndUnknownKinds(): void {
		$this->assertSame( [ '', null ], ContentProvenance::compose( '', '' ) );
		$this->assertIsString( ContentProvenance::compose( '', 'orphan detail' )[1] );
		$this->assertIsString( ContentProvenance::compose( 'magic', '' )[1] );
		$this->assertSame( [ 'kind' => '', 'detail' => '' ], ContentProvenance::split( '' ) );
		$this->assertNull( ContentProvenance::describe( '' ) );
		$this->assertTrue( ContentProvenance::isValid( '' ) );
	}

	public function testApplyFormFieldsComposesAndClears(): void {
		$record = [
			'keywords' => 'alpha',
			'keywordsProvenanceKind' => 'url',
			'keywordsProvenanceDetail' => 'https://example.org/a',
			'contentSources' => [ 'summary' => 'wikipedia' ],
		];
		$this->assertNull( ContentProvenance::applyFormFields( $record, [ 'keywords', 'summary' ] ) );
		$this->assertSame( 'https://example.org/a', $record['contentSources']['keywords'] );
		$this->assertArrayNotHasKey( 'keywordsProvenanceKind', $record );
		$this->assertArrayNotHasKey( 'keywordsProvenanceDetail', $record );
		// summary had no form fields: its existing provenance is untouched.
		$this->assertSame( 'wikipedia', $record['contentSources']['summary'] );

		$cleared = [
			'keywordsProvenanceKind' => '',
			'keywordsProvenanceDetail' => '',
			'contentSources' => [ 'keywords' => 'openalex' ],
		];
		$this->assertNull( ContentProvenance::applyFormFields( $cleared, [ 'keywords' ] ) );
		$this->assertArrayNotHasKey( 'keywords', $cleared['contentSources'] );

		$bad = [
			'keywordsProvenanceKind' => 'url',
			'keywordsProvenanceDetail' => 'nope',
		];
		$this->assertIsString( ContentProvenance::applyFormFields( $bad, [ 'keywords' ] ) );
	}
}
