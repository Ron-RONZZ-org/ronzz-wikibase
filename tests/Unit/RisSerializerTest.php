<?php

declare( strict_types = 1 );

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use WikibaseCitation\RisSerializer;

/**
 * Unit tests for the RIS serializer (pure PHP, no MediaWiki needed).
 *
 * @license GPL-2.0-or-later
 */
class RisSerializerTest extends TestCase {

	private RisSerializer $serializer;

	protected function setUp(): void {
		$this->serializer = new RisSerializer();
	}

	public function testArticleSerialization(): void {
		$out = $this->serializer->serialize( [
			'type' => 'article',
			'title' => 'The Analytical Engine',
			'author' => [ [ 'literal' => 'Ada Lovelace' ] ],
			'container-title' => 'Notes',
			'issued' => [ 'date-parts' => [ [ 1843 ] ] ],
			'URL' => 'https://example.org/notes',
		] );
		$this->assertStringStartsWith( 'TY  - JOUR', $out );
		$this->assertStringContainsString( 'AU  - Ada Lovelace', $out );
		$this->assertStringContainsString( 'TI  - The Analytical Engine', $out );
		$this->assertStringContainsString( 'JO  - Notes', $out );
		$this->assertStringContainsString( 'PY  - 1843', $out );
		$this->assertStringContainsString( 'UR  - https://example.org/notes', $out );
		$this->assertStringEndsWith( 'ER  - ', $out );
	}

	public function testSoftwareTypeMapsToComp(): void {
		$out = $this->serializer->serialize( [ 'type' => 'software', 'title' => 'x' ] );
		$this->assertStringStartsWith( 'TY  - COMP', $out );
	}

	public function testUnknownTypeFallsBackToGen(): void {
		$out = $this->serializer->serialize( [ 'type' => 'hearing', 'title' => 'x' ] );
		$this->assertStringStartsWith( 'TY  - GEN', $out );
	}

	public function testIssuedLiteralYear(): void {
		$out = $this->serializer->serialize( [ 'type' => 'webpage', 'issued' => [ 'literal' => '1843' ] ] );
		$this->assertStringContainsString( 'PY  - 1843', $out );
	}

	public function testBibliographicFieldsAreSerialized(): void {
		$out = $this->serializer->serialize( [
			'type' => 'article-journal',
			'title' => 'On Entropy',
			'author' => [ [ 'given' => 'Ada', 'family' => 'Lovelace' ] ],
			'container-title' => 'Journal of Physics',
			'issued' => [ 'date-parts' => [ [ 1843 ] ] ],
			'publisher' => 'Taylor & Francis',
			'volume' => '12',
			'issue' => '3',
			'page' => '42–50',
			'DOI' => '10.1000/entropy',
			'ISBN' => '978-0-00-000000-0',
			'language' => 'en',
			'URL' => 'https://example.org/a',
		] );
		$this->assertStringContainsString( 'JO  - Journal of Physics', $out );
		$this->assertStringContainsString( 'PB  - Taylor & Francis', $out );
		$this->assertStringContainsString( 'VL  - 12', $out );
		$this->assertStringContainsString( 'IS  - 3', $out );
		$this->assertStringContainsString( 'SP  - 42', $out );
		$this->assertStringContainsString( 'EP  - 50', $out );
		$this->assertStringContainsString( 'DO  - 10.1000/entropy', $out );
		$this->assertStringContainsString( 'SN  - 978-0-00-000000-0', $out );
		$this->assertStringContainsString( 'LA  - en', $out );
	}

	public function testBookContainerUsesT2(): void {
		$out = $this->serializer->serialize( [
			'type' => 'book',
			'title' => 'A Chapter',
			'container-title' => 'Collected Works',
		] );
		$this->assertStringStartsWith( 'TY  - BOOK', $out );
		$this->assertStringContainsString( 'T2  - Collected Works', $out );
	}

	public function testMotionPictureAndManuscriptTypes(): void {
		$video = $this->serializer->serialize( [ 'type' => 'motion_picture', 'title' => 'X' ] );
		$this->assertStringStartsWith( 'TY  - VIDEO', $video );
		$manuscript = $this->serializer->serialize( [ 'type' => 'manuscript', 'title' => 'X' ] );
		$this->assertStringStartsWith( 'TY  - MANSCPT', $manuscript );
	}
}
