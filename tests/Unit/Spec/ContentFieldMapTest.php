<?php

declare( strict_types = 1 );

namespace Tests\Unit\Spec;

use LibreScienceTools\Spec\ContentFieldMap;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the page-prose content field map (one form step).
 *
 * @covers \LibreScienceTools\Spec\ContentFieldMap
 * @license GPL-2.0-or-later
 */
final class ContentFieldMapTest extends TestCase {

	public function testClassContentFields(): void {
		$this->assertSame( [ 'keywords' ], ContentFieldMap::keysFor( 'scholarlyArticle' ) );
		$this->assertSame( [ 'summary', 'keywords' ], ContentFieldMap::keysFor( 'book' ) );
		$this->assertSame( [ 'intro', 'lyrics' ], ContentFieldMap::keysFor( 'song' ) );
		$this->assertSame( [ 'intro', 'plot' ], ContentFieldMap::keysFor( 'film' ) );
		$this->assertSame( [ 'summary', 'keywords' ], ContentFieldMap::keysFor( 'webpage' ) );
		$this->assertSame( [ 'intro' ], ContentFieldMap::keysFor( 'website' ) );
		$this->assertSame( [ 'intro' ], ContentFieldMap::keysFor( 'youtubeChannel' ) );
		$this->assertSame( [ 'keywords' ], ContentFieldMap::keysFor( 'video' ) );
		$this->assertSame( [ 'keywords' ], ContentFieldMap::keysFor( 'youtubeVideo' ) );
		$this->assertSame( [ 'biography' ], ContentFieldMap::keysFor( ContentFieldMap::PERSON_KEY ) );
		// The abstract is a statement (cloner), never page prose.
		$this->assertNotContains( 'abstract', ContentFieldMap::allKeys() );
		$this->assertSame( [], ContentFieldMap::keysFor( 'law' ) );
	}
}
