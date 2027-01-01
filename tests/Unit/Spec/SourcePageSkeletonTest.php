<?php

declare( strict_types = 1 );

namespace Tests\Unit\Spec;

use LibreScienceTools\Spec\SourcePageSkeleton;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the shared Source: page body (SourcePageSkeleton).
 *
 * @covers \LibreScienceTools\Spec\SourcePageSkeleton
 * @license GPL-2.0-or-later
 */
final class SourcePageSkeletonTest extends TestCase {

	private function message(): callable {
		return static fn ( string $key ): string => $key;
	}

	public function testScholarlyArticleAbstractSection(): void {
		$html = SourcePageSkeleton::render(
			'scholarlyArticle',
			[ 'abstract' => 'The abstract text.', 'keywords' => 'alpha, beta' ],
			'ScholarlyArticle',
			$this->message()
		);
		$this->assertStringContainsString( '{{ScholarlyArticle}}', $html );
		// The abstract is a statement: the section renders it through the
		// parser function, never as page prose.
		$this->assertStringContainsString( "== Abstract ==\n\n{{#source-abstract:}}", $html );
		$this->assertStringNotContainsString( 'The abstract text.', $html );
		$this->assertStringContainsString( "== Key words ==\n\nalpha, beta", $html );
	}

	public function testConferencePaperAbstractSectionFromRows(): void {
		$html = SourcePageSkeleton::render(
			'conferencePaper',
			[ 'abstract' => [ [ 'language' => 'en', 'text' => 'The abstract.' ] ] ],
			'ConferencePaper',
			$this->message()
		);
		$this->assertStringContainsString( "== Abstract ==\n\n{{#source-abstract:}}", $html );
	}

	public function testNoAbstractSectionWithoutAnAbstract(): void {
		$html = SourcePageSkeleton::render(
			'scholarlyArticle',
			[ 'abstract' => '', 'keywords' => 'alpha' ],
			'ScholarlyArticle',
			$this->message()
		);
		$this->assertStringNotContainsString( '== Abstract ==', $html );
	}

	public function testBookSummarySection(): void {
		$html = SourcePageSkeleton::render(
			'book',
			[ 'summary' => 'The summary text.' ],
			'Book',
			$this->message()
		);
		$this->assertStringContainsString( "== Summary ==\n\nThe summary text.", $html );
	}

	public function testAttributionLineUsesTheContentSource(): void {
		$html = SourcePageSkeleton::render(
			'book',
			[ 'summary' => 'Text.', 'contentSources' => [ 'summary' => 'wikipedia' ] ],
			'Book',
			$this->message()
		);
		$this->assertStringContainsString(
			"''libresciencetools-content-from-wikipedia''\n\nText.",
			$html
		);
	}

	public function testAttributionLineRendersAUrlAndFreeTextProvenance(): void {
		// Simulate the real message templates (the `$1` placeholder).
		$templates = static function ( string $key ): string {
			if ( in_array( $key, [ 'libresciencetools-content-from-url', 'libresciencetools-content-from-other' ], true ) ) {
				return 'from $1:';
			}
			return $key;
		};
		$url = SourcePageSkeleton::render(
			'book',
			[ 'summary' => 'Text.', 'contentSources' => [ 'summary' => 'https://example.org/book' ] ],
			'Book',
			$templates
		);
		$this->assertStringContainsString(
			"''from [https://example.org/book https://example.org/book]:''",
			$url
		);
		$text = SourcePageSkeleton::render(
			'book',
			[ 'summary' => 'Text.', 'contentSources' => [ 'summary' => 'publisher website' ] ],
			'Book',
			$templates
		);
		$this->assertStringContainsString( "''from <nowiki>publisher website</nowiki>:''", $text );
	}

	public function testLawUsesTheContentParserFunction(): void {
		$html = SourcePageSkeleton::render( 'law', [], '', $this->message() );
		$this->assertStringContainsString( '{{Law}}', $html );
		$this->assertStringContainsString( "== Text ==\n\n{{#content:}}", $html );
	}

	public function testWebsiteIntroHasNoHeading(): void {
		$html = SourcePageSkeleton::render(
			'website',
			[ 'intro' => 'A short intro.' ],
			'Website',
			$this->message()
		);
		$this->assertStringContainsString( '{{Website}}', $html );
		$this->assertStringContainsString( 'A short intro.', $html );
		$this->assertStringNotContainsString( '== Overview ==', $html );
	}

	public function testNoContentFallsBackToTheDescription(): void {
		$html = SourcePageSkeleton::render(
			'book',
			[ 'description' => 'A description.' ],
			'Book',
			$this->message()
		);
		$this->assertStringContainsString( "== Overview ==\n\nA description.", $html );
	}

	public function testPendingMarkerIsAppended(): void {
		$html = SourcePageSkeleton::render( 'book', [], 'Book', $this->message(), '__EXTERNAL_LINK_PENDING__' );
		$this->assertStringContainsString( '<!-- __EXTERNAL_LINK_PENDING__ -->', $html );
	}

}
