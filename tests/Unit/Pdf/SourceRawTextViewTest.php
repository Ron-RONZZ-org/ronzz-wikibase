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

	private const SECTIONED = "<!-- wb-page:1 -->\n"
		. "<!-- wb-section:intro (1) Introduction -->\nIntro text\n\n"
		. "<!-- wb-page:2 -->\n"
		. "<!-- wb-section:methods (2) Methods -->\nMethods text\n\n"
		. "<!-- wb-page:3 -->\n"
		. "<!-- wb-section:results (3) Results -->\nResults text\n";

	/** @return callable(string, mixed...):string */
	private function messages(): callable {
		$messages = [
			'embeddablecontent-source-raw-header-pages' => 'PAGES:$1',
			'embeddablecontent-source-raw-header-physical' => 'PHYSICAL',
			'embeddablecontent-source-raw-header-instruction' => 'INSTRUCTION',
			'embeddablecontent-source-raw-toc' => 'TOC:',
			'embeddablecontent-source-raw-showing' => 'SHOWING:$1-$2',
			'embeddablecontent-source-raw-pagerange-outofrange' => 'PAGEOUT:$1',
			'embeddablecontent-source-raw-pagerange-order' => 'PAGEORDER',
			'embeddablecontent-source-raw-sectionrange-outofrange' => 'SECOUT:$1',
			'embeddablecontent-source-raw-sectionrange-order' => 'SECORDER',
			'embeddablecontent-source-raw-bothranges' => 'BOTH',
			'embeddablecontent-source-raw-header-sections' => 'SECTIONS:$1',
			'embeddablecontent-source-raw-sections-instruction' => 'SECINSTR',
			'embeddablecontent-source-raw-section-line' => '($1) $2',
			'embeddablecontent-source-raw-showing-sections' => 'SHOWSEC:$1-$2/$3',
			'embeddablecontent-source-raw-missing' => 'MISSING:$1',
		];
		return static function ( string $key, ...$args ) use ( $messages ): string {
			$text = $messages[$key] ?? $key;
			foreach ( $args as $i => $arg ) {
				$text = str_replace( '$' . ( $i + 1 ), (string)$arg, $text );
			}
			return $text;
		};
	}

	/** @return array{status:int,body:string} */
	private function build(
		?int $from,
		?int $to,
		?string $toc,
		int $threshold = 10,
		?string $citation = null,
		?int $sectionFrom = null,
		?int $sectionTo = null,
		string $text = self::TEXT
	): array {
		return SourceRawTextView::build(
			$text,
			$from,
			$to,
			$toc,
			$threshold,
			$this->messages(),
			$citation,
			$sectionFrom,
			$sectionTo
		);
	}

	/** @return array{status:int,body:string} */
	private function buildWithAccessBlock(
		?string $accessBlock,
		?int $from = null,
		?int $to = null,
		?string $citation = null
	): array {
		return SourceRawTextView::build(
			self::TEXT,
			$from,
			$to,
			null,
			10,
			$this->messages(),
			$citation,
			null,
			null,
			$accessBlock
		);
	}

	/** @return array{status:int,body:string} */
	private function buildSections(
		?int $from,
		?int $to,
		int $threshold = 10,
		?string $toc = null
	): array {
		return $this->build( null, null, $toc, $threshold, null, $from, $to, self::SECTIONED );
	}

	public function testAccessBlockSitsAfterTheCitationAndBeforeTheHeader(): void {
		$result = $this->buildWithAccessBlock(
			"TOKEN-LINE\nEXAMPLE-LINE",
			null,
			null,
			'CITATION'
		);
		$this->assertSame( 200, $result['status'] );
		$this->assertStringStartsWith(
			"CITATION\n\nTOKEN-LINE\nEXAMPLE-LINE\n\nPAGES:3\n",
			$result['body']
		);

		$ranged = $this->buildWithAccessBlock( 'TOKEN-LINE', 2, null );
		$this->assertStringStartsWith(
			"TOKEN-LINE\n\nPAGES:3\nPHYSICAL\nSHOWING:2-2\n\n",
			$ranged['body']
		);

		$without = $this->buildWithAccessBlock( null );
		$this->assertStringStartsWith( "PAGES:3\n", $without['body'] );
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

	public function testInvalidPageRangesAre400WithReason(): void {
		$below = $this->build( 0, 2, null );
		$this->assertSame( 400, $below['status'] );
		$this->assertStringContainsString( 'PAGEOUT:3', $below['body'] );

		$out = $this->build( 4, null, null );
		$this->assertSame( 400, $out['status'] );
		$this->assertStringContainsString( 'PAGEOUT:3', $out['body'] );

		$order = $this->build( 2, 1, null );
		$this->assertSame( 400, $order['status'] );
		$this->assertStringContainsString( 'PAGEORDER', $order['body'] );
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

	public function testSectionOutlineIsPrependedToUnsuffixedResponse(): void {
		$result = $this->buildSections( null, null );
		$this->assertSame( 200, $result['status'] );
		$this->assertStringContainsString( 'SECTIONS:3', $result['body'] );
		$this->assertStringContainsString( 'SECINSTR', $result['body'] );
		$this->assertStringContainsString( "(1) Introduction\n(2) Methods\n(3) Results", $result['body'] );
		$this->assertStringContainsString( 'Intro text', $result['body'] );
		$this->assertLessThan(
			strpos( $result['body'], 'Intro text' ),
			strpos( $result['body'], '(1) Introduction' )
		);
	}

	public function testSectionRangeSlicesSequentialBlocksAndClampsEnd(): void {
		$single = $this->buildSections( 2, null );
		$this->assertSame( 200, $single['status'] );
		$this->assertStringContainsString( 'SHOWSEC:2-2/3', $single['body'] );
		$this->assertStringContainsString( 'Methods text', $single['body'] );
		$this->assertStringNotContainsString( 'Intro text', $single['body'] );
		$this->assertStringNotContainsString( 'Results text', $single['body'] );

		$clamped = $this->buildSections( 2, 9 );
		$this->assertSame( 200, $clamped['status'] );
		$this->assertStringContainsString( 'SHOWSEC:2-3/3', $clamped['body'] );
		$this->assertStringContainsString( 'Results text', $clamped['body'] );
	}

	public function testInvalidSectionRangesAre400WithReason(): void {
		$zero = $this->buildSections( 0, null );
		$this->assertSame( 400, $zero['status'] );
		$this->assertStringContainsString( 'SECOUT:3', $zero['body'] );

		$out = $this->buildSections( 4, null );
		$this->assertSame( 400, $out['status'] );
		$this->assertStringContainsString( 'SECOUT:3', $out['body'] );

		$order = $this->buildSections( 3, 2 );
		$this->assertSame( 400, $order['status'] );
		$this->assertStringContainsString( 'SECORDER', $order['body'] );
	}

	public function testLargeDocumentWithSectionsReturnsOutlineNotManualToc(): void {
		$result = $this->buildSections( null, null, 2, "Chapter 1 .... 1" );
		$this->assertSame( 200, $result['status'] );
		$this->assertStringContainsString( 'SECTIONS:3', $result['body'] );
		$this->assertStringContainsString( '(1) Introduction', $result['body'] );
		$this->assertStringNotContainsString( 'Methods text', $result['body'] );
		$this->assertStringNotContainsString( 'TOC:', $result['body'] );
	}

	public function testBothRangesAre400(): void {
		$result = $this->build( 1, null, null, 10, null, 1, null, self::SECTIONED );
		$this->assertSame( 400, $result['status'] );
		$this->assertStringContainsString( 'BOTH', $result['body'] );
	}
}
