<?php

declare( strict_types = 1 );

namespace Tests\Unit\Pdf;

use EmbeddableContent\Pdf\SourceRawTextView;
use PHPUnit\Framework\TestCase;

/**
 * @covers \EmbeddableContent\Pdf\SourceRawTextView
 * @license GPL-2.0-or-later
 */
final class SourceRawTextViewTest extends TestCase {

	private const TEXT = "<!-- wb-page:1 -->\nPage one\n\n"
		. "<!-- wb-page:2 -->\nPage two\n\n"
		. "<!-- wb-page:3 -->\nPage three\n";

	/** @return array{status:int,body:string} */
	private function build( ?int $from, ?int $to, ?string $toc, int $threshold = 10, ?string $citation = null ): array {
		$messages = [
			'embeddablecontent-source-raw-header-pages' => 'PAGES:$1',
			'embeddablecontent-source-raw-header-physical' => 'PHYSICAL',
			'embeddablecontent-source-raw-header-instruction' => 'INSTRUCTION',
			'embeddablecontent-source-raw-toc' => 'TOC:',
			'embeddablecontent-source-raw-showing' => 'SHOWING:$1-$2',
			'embeddablecontent-source-raw-invalidpage' => 'INVALID:$1',
			'embeddablecontent-source-raw-outofrange' => 'OUT:$1/$2',
			'embeddablecontent-source-raw-missing' => 'MISSING:$1',
		];
		return SourceRawTextView::build(
			self::TEXT,
			$from,
			$to,
			$toc,
			$threshold,
			static function ( string $key, ...$args ) use ( $messages ): string {
				$text = $messages[$key] ?? $key;
				foreach ( $args as $i => $arg ) {
					$text = str_replace( '$' . ( $i + 1 ), (string)$arg, $text );
				}
				return $text;
			},
			$citation
		);
	}

	public function testSmallDocumentWithoutSuffixReturnsFullTextAndPhysicalWarning(): void {
		$result = $this->build( null, null, 'Chapter 1 .... 1' );
		$this->assertSame( 200, $result['status'] );
		$this->assertStringContainsString( 'PAGES:3', $result['body'] );
		$this->assertStringContainsString( 'PHYSICAL', $result['body'] );
		$this->assertStringContainsString( 'Page three', $result['body'] );
		$this->assertStringNotContainsString( 'INSTRUCTION', $result['body'] );
	}

	public function testLargeDocumentWithoutSuffixReturnsTocWithInstruction(): void {
		$result = $this->build( null, null, "Chapter 1 .... 1\nChapter 2 .... 12", 2 );
		$this->assertSame( 200, $result['status'] );
		$this->assertStringContainsString( 'PAGES:3', $result['body'] );
		$this->assertStringContainsString( 'PHYSICAL', $result['body'] );
		$this->assertStringContainsString( 'INSTRUCTION', $result['body'] );
		$this->assertStringContainsString( "TOC:\n\nChapter 1 .... 1\nChapter 2 .... 12", $result['body'] );
		$this->assertStringNotContainsString( 'Page one', $result['body'] );
	}

	public function testLargeDocumentWithoutTocReturnsFullText(): void {
		$result = $this->build( null, null, null, 2 );
		$this->assertSame( 200, $result['status'] );
		$this->assertStringContainsString( 'Page one', $result['body'] );
		$this->assertStringNotContainsString( 'INSTRUCTION', $result['body'] );
	}

	public function testPageRangeSlicesPhysicalPagesAndClampsEnd(): void {
		$single = $this->build( 2, null, null );
		$this->assertSame( 200, $single['status'] );
		$this->assertStringContainsString( 'SHOWING:2-2', $single['body'] );
		$this->assertStringContainsString( 'Page two', $single['body'] );
		$this->assertStringNotContainsString( 'Page one', $single['body'] );

		$clamped = $this->build( 2, 9, null );
		$this->assertSame( 200, $clamped['status'] );
		$this->assertStringContainsString( 'SHOWING:2-3', $clamped['body'] );
		$this->assertStringContainsString( 'Page three', $clamped['body'] );
	}

	public function testInvalidRangesAre400(): void {
		$invalid = $this->build( 0, 2, null );
		$this->assertSame( 400, $invalid['status'] );
		$this->assertStringContainsString( 'INVALID:0-2', $invalid['body'] );

		$out = $this->build( 4, null, null );
		$this->assertSame( 400, $out['status'] );
		$this->assertStringContainsString( 'OUT:4/3', $out['body'] );
	}

	public function testCitationIsPrependedAboveTheHeader(): void {
		$citation = 'Tritton, D. J. (1988). Physical Fluid Dynamics. Oxford University Press.';
		$full = $this->build( null, null, null, 10, $citation );
		$this->assertStringStartsWith( $citation . "\n\nPAGES:3\nPHYSICAL", $full['body'] );

		$toc = $this->build( null, null, 'Chapter 1', 2, $citation );
		$this->assertStringStartsWith( $citation . "\n\nPAGES:3", $toc['body'] );

		$range = $this->build( 2, null, null, 10, $citation );
		$this->assertStringStartsWith( $citation . "\n\nPAGES:3", $range['body'] );
	}

	public function testNoCitationKeepsHeaderFirst(): void {
		$result = $this->build( null, null, null, 10, null );
		$this->assertStringStartsWith( "PAGES:3\nPHYSICAL", $result['body'] );
	}
}
