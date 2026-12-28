<?php

declare( strict_types = 1 );

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use WikibaseCitation\BibtexSerializer;

/**
 * Unit tests for the BibTeX serializer (pure PHP, no MediaWiki needed).
 *
 * @license GPL-2.0-or-later
 */
class BibtexSerializerTest extends TestCase {

	private BibtexSerializer $serializer;

	protected function setUp(): void {
		$this->serializer = new BibtexSerializer();
	}

	private function sampleCsl(): array {
		return [
			'type' => 'article',
			'title' => 'The Analytical Engine',
			'author' => [ [ 'literal' => 'Ada Lovelace' ] ],
			'container-title' => 'Notes',
			'issued' => [ 'date-parts' => [ [ 1843 ] ] ],
			'URL' => 'https://example.org/notes',
		];
	}

	public function testArticleSerialization(): void {
		$out = $this->serializer->serialize( $this->sampleCsl() );
		$this->assertStringStartsWith( '@article{AdaLovelace1843TheAnalyticalEngine,', $out );
		$this->assertStringContainsString( 'author = {Ada Lovelace},', $out );
		$this->assertStringContainsString( 'title = {The Analytical Engine},', $out );
		$this->assertStringContainsString( 'journal = {Notes},', $out );
		$this->assertStringContainsString( 'year = {1843},', $out );
		$this->assertStringContainsString( 'url = {https://example.org/notes},', $out );
		$this->assertStringEndsWith( '}', $out );
	}

	public function testUnknownTypeFallsBackToMisc(): void {
		$out = $this->serializer->serialize( [ 'type' => 'performance', 'title' => 'X' ] );
		$this->assertStringStartsWith( '@misc{', $out );
	}

	public function testBracesInValuesAreProtected(): void {
		$out = $this->serializer->serialize( [ 'type' => 'book', 'title' => 'A {title} with braces' ] );
		$this->assertStringContainsString( 'title = {A \{title\} with braces},', $out );
	}

	public function testEmptyCslStillYieldsEntry(): void {
		$out = $this->serializer->serialize( [] );
		$this->assertStringStartsWith( '@misc{item,', $out );
		$this->assertStringEndsWith( '}', $out );
	}

	public function testJournalFieldsAreSerialized(): void {
		$out = $this->serializer->serialize( [
			'type' => 'article-journal',
			'title' => 'On Entropy',
			'author' => [ [ 'given' => 'Ada', 'family' => 'Lovelace' ] ],
			'container-title' => 'Journal of Physics',
			'issued' => [ 'date-parts' => [ [ 1843, 1 ] ] ],
			'publisher' => 'Taylor & Francis',
			'volume' => '12',
			'issue' => '3',
			'page' => '42-50',
			'DOI' => '10.1000/entropy',
			'ISBN' => '978-0-00-000000-0',
			'URL' => 'https://example.org/a',
			'language' => 'en',
		] );
		$this->assertStringContainsString( 'journal = {Journal of Physics},', $out );
		$this->assertStringContainsString( 'publisher = {Taylor & Francis},', $out );
		$this->assertStringContainsString( 'volume = {12},', $out );
		$this->assertStringContainsString( 'number = {3},', $out );
		$this->assertStringContainsString( 'pages = {42-50},', $out );
		$this->assertStringContainsString( 'doi = {10.1000/entropy},', $out );
		$this->assertStringContainsString( 'isbn = {978-0-00-000000-0},', $out );
		$this->assertStringContainsString( 'language = {en},', $out );
	}

	public function testConferenceContainerBecomesBooktitleAndBookTotalPages(): void {
		$conference = $this->serializer->serialize( [
			'type' => 'paper-conference',
			'title' => 'A Talk',
			'container-title' => 'Proceedings of X',
		] );
		$this->assertStringStartsWith( '@inproceedings{', $conference );
		$this->assertStringContainsString( 'booktitle = {Proceedings of X},', $conference );

		$book = $this->serializer->serialize( [
			'type' => 'book',
			'title' => 'Physical Fluid Dynamics',
			'number-of-pages' => 'xvii, 519',
		] );
		$this->assertStringContainsString( 'pagetotal = {xvii, 519},', $book );
		$this->assertStringNotContainsString( 'pages =', $book );
	}
}
