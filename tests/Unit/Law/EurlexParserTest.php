<?php

declare( strict_types = 1 );

namespace Tests\Unit\Law;

use EmbeddableContent\Law\EurlexParser;
use PHPUnit\Framework\TestCase;

/**
 * @license GPL-2.0-or-later
 */
class EurlexParserTest extends TestCase {

	private function parsed(): array {
		$parser = new EurlexParser();
		$parsed = $parser->parseWork( [
			[ 'path' => 'act.xml', 'xml' => (string)file_get_contents( __DIR__ . '/../../fixtures/eurlex/act.xml' ) ],
			[ 'path' => 'annex.xml', 'xml' => (string)file_get_contents( __DIR__ . '/../../fixtures/eurlex/annex.xml' ) ],
		], [
			'celex' => '32016R0679',
			'eli' => 'http://data.europa.eu/eli/reg/2016/679/oj',
			'in_force' => true,
		] );
		$this->assertNotNull( $parsed );
		return $parsed;
	}

	public function testLawRow(): void {
		$law = $this->parsed()['law'];
		$this->assertSame( '32016R0679', $law['law_key'] );
		$this->assertSame( 'EU', $law['jurisdiction'] );
		$this->assertSame( 'en', $law['language'] );
		$this->assertSame( 'eurlex', $law['source'] );
		$this->assertSame( 'REGULATION', $law['nature'] );
		$this->assertSame( '2016-04-27', $law['version_start'] );
		$this->assertSame( 'General Data Protection Regulation (GDPR)', $law['short_title'] );
		$this->assertSame( 'in_force', $law['status'] );
	}

	public function testArticlesAnnexAndRecitals(): void {
		$articles = $this->parsed()['articles'];
		$byReference = [];
		foreach ( $articles as $article ) {
			$byReference[$article['reference_code']] = $article;
		}
		$this->assertArrayHasKey( '1', $byReference );
		$this->assertArrayHasKey( '2', $byReference );
		$this->assertArrayHasKey( 'preamble', $byReference );
		$this->assertArrayHasKey( 'annex I', $byReference );
		$this->assertStringContainsString( '1. This Regulation lays down rules.', $byReference['1']['text'] );
		$this->assertStringContainsString( '(a) first item;', $byReference['1']['text'] );
		$this->assertStringContainsString( 'Recital 1. Recital text one.', $byReference['preamble']['text'] );
		$this->assertSame( '32016R0679#preamble', $byReference['preamble']['article_id'] );
		$this->assertStringContainsString( 'First entry.', $byReference['annex I']['text'] );
		$this->assertSame( '32016R0679#art-001', $byReference['1']['article_id'] );
	}

	public function testDecisionWithoutArticles(): void {
		$parser = new EurlexParser();
		$parsed = $parser->parseWork( [
			[ 'path' => 'decision.xml', 'xml' => (string)file_get_contents( __DIR__ . '/../../fixtures/eurlex/decision.xml' ) ],
		], [ 'celex' => '32020D1234', 'in_force' => true ] );
		$this->assertNotNull( $parsed );
		$byReference = [];
		foreach ( $parsed['articles'] as $article ) {
			$byReference[$article['reference_code']] = $article;
		}
		$this->assertArrayHasKey( 'decision', $byReference );
		$this->assertStringContainsString( 'Mr Example is hereby appointed', $byReference['decision']['text'] );
		$this->assertSame( 'DECISION', $parsed['law']['nature'] );
	}
}
