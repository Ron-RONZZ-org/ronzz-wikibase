<?php

declare( strict_types = 1 );

namespace Tests\Unit\Spec;

use EmbeddableContent\Spec\SourceMedia;
use PHPUnit\Framework\TestCase;

/**
 * @covers \EmbeddableContent\Spec\SourceMedia
 * @license GPL-2.0-or-later
 */
final class SourceMediaTest extends TestCase {

	public function testTitleIsDeterministicFromLabelIdAndExtension(): void {
		$this->assertSame(
			'File:Planck 2018 results media fig-3-2.png',
			SourceMedia::titleFor( 'Planck 2018 results', 'fig-3-2', 'png' )
		);
		$this->assertSame(
			'File:A/B report media tab-p4-1.jpg',
			SourceMedia::titleFor( 'A/B report', 'tab-p4-1', 'jpg' )
		);
	}

	public function testEmptyLabelStillYieldsAUsableTitle(): void {
		$this->assertSame(
			'File:media fig-1-1.png',
			SourceMedia::titleFor( '', 'fig-1-1', 'png' )
		);
		$this->assertSame( 'File:media fig-1-1.png', SourceMedia::titleFor( '   ', 'fig-1-1', 'png' ) );
	}

	public function testTitleSanitizesATitleUnsafeLabel(): void {
		$this->assertSame(
			'File:C- sharp-lang media fig-1-1.png',
			SourceMedia::titleFor( 'C# sharp|lang', 'fig-1-1', 'png' )
		);
	}

	public function testIsMediaTitleRoundTripsATitle(): void {
		$title = SourceMedia::titleFor( 'Some Work', 'fig-3-2', 'png' );
		$this->assertTrue( SourceMedia::isMediaTitle( $title ) );
		$this->assertSame( 'fig-3-2', SourceMedia::mediaIdFromTitle( $title ) );
		$this->assertSame( 'png', SourceMedia::mediaExtensionFromTitle( $title ) );

		$text = SourceMedia::titleFor( 'Some Work', 'sec-notes', 'txt' );
		$this->assertTrue( SourceMedia::isMediaTitle( $text ) );
		$this->assertSame( 'txt', SourceMedia::mediaExtensionFromTitle( $text ) );
	}

	public function testIsMediaTitleRejectsNonMediaTitles(): void {
		$this->assertFalse( SourceMedia::isMediaTitle( 'File:Some Work.pdf' ) );
		$this->assertFalse( SourceMedia::isMediaTitle( 'File:media .png' ) );
		$this->assertFalse( SourceMedia::isMediaTitle( 'File:media BadId.png' ) );
		$this->assertFalse( SourceMedia::isMediaTitle( 'File:media fig-1.svg' ) );
		$this->assertFalse( SourceMedia::isMediaTitle( 'Some Work media fig-1.png' ) );
		$this->assertFalse( SourceMedia::isMediaTitle( '' ) );
	}

	public function testIdValidation(): void {
		$this->assertTrue( SourceMedia::isValidId( 'fig-3-2' ) );
		$this->assertTrue( SourceMedia::isValidId( 'tab-p12-1' ) );
		$this->assertTrue( SourceMedia::isValidId( 'a.b_c-1' ) );
		$this->assertFalse( SourceMedia::isValidId( '' ) );
		$this->assertFalse( SourceMedia::isValidId( 'Fig-3' ) );
		$this->assertFalse( SourceMedia::isValidId( '../etc' ) );
		$this->assertFalse( SourceMedia::isValidId( '-bad' ) );
		$this->assertFalse( SourceMedia::isValidId( str_repeat( 'a', 81 ) ) );
	}

	public function testAutoIds(): void {
		$this->assertSame( 'fig-p7-1', SourceMedia::autoId( 'figure', 7, 1 ) );
		$this->assertSame( 'fig-p7-3', SourceMedia::autoId( 'chart', 7, 3 ) );
		$this->assertSame( 'tab-p2-2', SourceMedia::autoId( 'table', 2, 2 ) );
		$this->assertSame( 'fig-p1-1', SourceMedia::autoId( 'figure', 0, 0 ) );
	}

	public function testCaptionDerivedIds(): void {
		$this->assertSame( 'fig-3-2', SourceMedia::idFromCaption( 'Figure 3.2: Overview', 'figure' ) );
		$this->assertSame( 'tab-2-1', SourceMedia::idFromCaption( 'Table 2.1 — Results', 'table' ) );
		$this->assertSame( 'fig-4', SourceMedia::idFromCaption( 'Fig. 4) A plot', 'figure' ) );
		$this->assertSame( 'fig-s3-2', SourceMedia::idFromCaption( 'Figure S3.2: Supplement', 'figure' ) );
		$this->assertSame( 'fig-iii', SourceMedia::idFromCaption( 'Figure III. Plate', 'figure' ) );
		$this->assertSame( 'fig-1-5', SourceMedia::idFromCaption( 'FIGURE 1.5 John B. Watson is known as the father of behaviorism.', 'figure' ) );
		$this->assertSame( 'fig-1-6', SourceMedia::idFromCaption( 'FIGURE 1.6 (a) B. F. Skinner is famous.', 'figure' ) );
		$this->assertSame( 'fig-1-2', SourceMedia::idFromCaption( 'Figure 1.2 Space separated caption', 'figure' ) );
		$this->assertNull( SourceMedia::idFromCaption( 'Table 2 summarizes our results.', 'table' ) );
		$this->assertSame( 'fig-1', SourceMedia::idFromCaption( 'Scheme 1: Pathway', 'scheme' ) );
		$this->assertNull( SourceMedia::idFromCaption( '', 'figure' ) );
		$this->assertNull( SourceMedia::idFromCaption( 'A photo of a bridge', 'figure' ) );
		$this->assertNull( SourceMedia::idFromCaption( 'Figure xyz', 'figure' ) );
	}

	public function testUniqueIdSuffixesDuplicates(): void {
		$seen = [];
		$this->assertSame( 'fig-3-2', SourceMedia::uniqueId( 'fig-3-2', $seen ) );
		$this->assertSame( 'fig-3-2-2', SourceMedia::uniqueId( 'fig-3-2', $seen ) );
		$this->assertSame( 'fig-3-2-3', SourceMedia::uniqueId( 'fig-3-2', $seen ) );
		$this->assertSame( 'tab-1', SourceMedia::uniqueId( 'tab-1', $seen ) );
	}

	public function testExtensionsAndContentTypes(): void {
		$this->assertSame( 'png', SourceMedia::extensionForKind( 'figure' ) );
		$this->assertSame( 'png', SourceMedia::extensionForKind( 'table' ) );
		$this->assertSame( 'txt', SourceMedia::extensionForKind( 'text' ) );
		$this->assertSame( 'image/png', SourceMedia::contentTypeForExtension( 'png' ) );
		$this->assertSame( 'image/jpeg', SourceMedia::contentTypeForExtension( 'jpg' ) );
		$this->assertSame( 'text/plain; charset=utf-8', SourceMedia::contentTypeForExtension( 'txt' ) );
		$this->assertSame( 'application/octet-stream', SourceMedia::contentTypeForExtension( 'bin' ) );
		$this->assertSame( 'png', SourceMedia::extensionForContentType( 'image/png' ) );
		$this->assertSame( 'txt', SourceMedia::extensionForContentType( 'text/plain; charset=utf-8' ) );
		$this->assertNull( SourceMedia::extensionForContentType( 'application/pdf' ) );
		$this->assertTrue( SourceMedia::isImageExtension( 'webp' ) );
		$this->assertFalse( SourceMedia::isImageExtension( 'txt' ) );
		$this->assertTrue( SourceMedia::isValidExtension( 'md' ) );
		$this->assertFalse( SourceMedia::isValidExtension( 'svg' ) );
	}

	public function testPageTextRoundTripsThroughParse(): void {
		$text = SourceMedia::pageText(
			'Q42',
			'fig-3-2',
			'figure',
			"Figure 3.2:\nA  two-line caption",
			12,
			'image/png',
			'Rendered from the attached PDF by the pdf-media service'
		);
		$this->assertStringContainsString( '[[Item:Q42]]', $text );
		$this->assertStringContainsString( 'Rendered from the attached PDF', $text );
		$parsed = SourceMedia::parsePageText( $text );
		$this->assertSame( 'fig-3-2', $parsed['id'] );
		$this->assertSame( 'figure', $parsed['kind'] );
		$this->assertSame( 12, $parsed['page'] );
		$this->assertSame( 'Figure 3.2: A two-line caption', $parsed['caption'] );
		$this->assertSame( 'image/png', $parsed['contentType'] );
	}

	public function testParsePageTextToleratesMissingFields(): void {
		$parsed = SourceMedia::parsePageText( "Some unrelated page text.\n" );
		$this->assertSame( '', $parsed['id'] );
		$this->assertSame( 0, $parsed['page'] );
		$this->assertSame( '', $parsed['caption'] );
	}

	public function testManifestJsonKeepsTheDocumentedKeys(): void {
		$json = SourceMedia::manifestJson( [
			[
				'id' => 'fig-1',
				'kind' => 'figure',
				'caption' => 'Figure 1: A chart',
				'page' => 2,
				'contentType' => 'image/png',
				'title' => 'File:Ignored media fig-1.png',
				'extension' => 'png',
			],
			[
				'id' => 'tab-1',
				'kind' => 'table',
				'caption' => '',
				'page' => 3,
				'contentType' => 'image/png',
			],
		] );
		$this->assertSame( [
			[
				'id' => 'fig-1',
				'kind' => 'figure',
				'caption' => 'Figure 1: A chart',
				'page' => 2,
				'contentType' => 'image/png',
			],
			[
				'id' => 'tab-1',
				'kind' => 'table',
				'caption' => '',
				'page' => 3,
				'contentType' => 'image/png',
			],
		], json_decode( $json, true ) );
	}
}
