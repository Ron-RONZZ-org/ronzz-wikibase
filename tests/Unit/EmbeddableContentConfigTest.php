<?php

declare( strict_types = 1 );

namespace Tests\Unit;

use EmbeddableContent\EmbeddableContentConfig;
use PHPUnit\Framework\TestCase;

/**
 * @license GPL-2.0-or-later
 */
final class EmbeddableContentConfigTest extends TestCase {

	private const BASE = [
		'instanceOf' => 'P1',
		'classes' => [ 'quotation' => 'Q2', 'code' => 'Q3', 'math' => 'Q4' ],
		'payloadProperties' => [ 'quotation' => 'P2', 'code' => 'P3', 'math' => 'P4' ],
		'programmingLanguage' => 'P5',
		'fallbackLanguages' => [ 'en' ],
		'provenance' => [ 'attributedTo' => 'P6', 'sourceUrl' => 'P7', 'date' => 'P8' ],
	];

	public function testSourceClassSearchClassesReadsEmittedScope(): void {
		$config = new EmbeddableContentConfig( self::BASE + [
			'sourceClassSearchClasses' => [
				'book' => [ 'Q571', 'Q7725634' ],
				'scholarlyArticle' => [ 'Q13442814' ],
			],
		] );

		$this->assertSame(
			[
				'book' => [ 'Q571', 'Q7725634' ],
				'scholarlyArticle' => [ 'Q13442814' ],
			],
			$config->sourceClassSearchClasses()
		);
	}

	public function testSourceClassSearchClassesDropsMalformedIds(): void {
		$config = new EmbeddableContentConfig( self::BASE + [
			'sourceClassSearchClasses' => [
				'book' => [ 'Q571', 'not-an-id', 'Q0', 'Q7725634' ],
				'empty' => [ 'nope' ],
			],
		] );

		$this->assertSame(
			[ 'book' => [ 'Q571', 'Q7725634' ] ],
			$config->sourceClassSearchClasses()
		);
	}

	public function testSourceClassesIncludeTheTranscriptKey(): void {
		$config = new EmbeddableContentConfig( self::BASE + [
			'sourceClasses' => [ 'transcript' => 'Q59', 'book' => 'Q9' ],
		] );

		$this->assertSame(
			[ 'book' => 'Q9', 'transcript' => 'Q59' ],
			$config->sourceClasses()
		);
	}

	public function testSourceClassSearchClassesFallsBackToAlignedSingleClass(): void {
		$config = new EmbeddableContentConfig( self::BASE + [
			'sourceClassByWikidata' => [
				'Q571' => 'book',
				'Q13442814' => 'scholarlyArticle',
			],
		] );

		$this->assertSame(
			[
				'book' => [ 'Q571' ],
				'scholarlyArticle' => [ 'Q13442814' ],
			],
			$config->sourceClassSearchClasses()
		);
	}

	public function testPandocSettingsDefaultAndOverride(): void {
		$default = new EmbeddableContentConfig( self::BASE );
		$this->assertSame( '/usr/bin/pandoc', $default->pandocBinary() );
		$this->assertSame( 120.0, $default->pandocTimeout() );

		$configured = new EmbeddableContentConfig( self::BASE + [
			'pandocBinary' => '/opt/pandoc/bin/pandoc',
			'pandocTimeout' => 30,
		] );
		$this->assertSame( '/opt/pandoc/bin/pandoc', $configured->pandocBinary() );
		$this->assertSame( 30.0, $configured->pandocTimeout() );
	}

	public function testPandocSettingsIgnoreUnusableValues(): void {
		$config = new EmbeddableContentConfig( self::BASE + [
			'pandocBinary' => '',
			'pandocTimeout' => -5,
		] );
		$this->assertSame( '/usr/bin/pandoc', $config->pandocBinary() );
		$this->assertSame( 120.0, $config->pandocTimeout() );
	}

	public function testPdfExtractionSettingsDefaultAndOverride(): void {
		$default = new EmbeddableContentConfig( self::BASE );
		$this->assertSame( 'gs', $default->pdfSplitTool() );
		$this->assertSame( 0, $default->pdfExtractMaxPages() );

		$configured = new EmbeddableContentConfig( self::BASE + [
			'pdfSplitTool' => 'qpdf',
			'pdfExtractMaxPages' => 500,
		] );
		$this->assertSame( 'qpdf', $configured->pdfSplitTool() );
		$this->assertSame( 500, $configured->pdfExtractMaxPages() );
	}

	public function testPdfExtractionSettingsIgnoreUnusableValues(): void {
		$config = new EmbeddableContentConfig( self::BASE + [
			'pdfSplitTool' => 'mutool',
			'pdfExtractMaxPages' => -5,
		] );
		$this->assertSame( 'gs', $config->pdfSplitTool() );
		$this->assertSame( 0, $config->pdfExtractMaxPages() );

		$nonNumeric = new EmbeddableContentConfig( self::BASE + [
			'pdfSplitTool' => '',
			'pdfExtractMaxPages' => 'nope',
		] );
		$this->assertSame( 'gs', $nonNumeric->pdfSplitTool() );
		$this->assertSame( 0, $nonNumeric->pdfExtractMaxPages() );
	}

	public function testPdfMediaSettingsDefaultAndOverride(): void {
		$default = new EmbeddableContentConfig( self::BASE );
		$this->assertSame( 'http://127.0.0.1:8094', $default->pdfMediaUrl() );
		$this->assertSame( '', $default->pdfMediaToken() );
		$this->assertSame( 300.0, $default->pdfMediaMaxSeconds() );
		$this->assertSame( 250, $default->pdfMediaMaxFigures() );
		$this->assertSame( 20, $default->pdfMediaPageWindow() );
		$this->assertSame( 120.0, $default->pdfMediaRequestTimeout() );

		$configured = new EmbeddableContentConfig( self::BASE + [
			'pdfMediaUrl' => 'http://pdf-media:8094',
			'pdfMediaToken' => 'secret-token',
			'pdfMediaMaxSeconds' => 60,
			'pdfMediaMaxFigures' => 40,
			'pdfMediaPageWindow' => 10,
			'pdfMediaRequestTimeout' => 45,
		] );
		$this->assertSame( 'http://pdf-media:8094', $configured->pdfMediaUrl() );
		$this->assertSame( 'secret-token', $configured->pdfMediaToken() );
		$this->assertSame( 60.0, $configured->pdfMediaMaxSeconds() );
		$this->assertSame( 40, $configured->pdfMediaMaxFigures() );
		$this->assertSame( 10, $configured->pdfMediaPageWindow() );
		$this->assertSame( 45.0, $configured->pdfMediaRequestTimeout() );
	}

	public function testPdfMediaSettingsIgnoreUnusableValues(): void {
		$config = new EmbeddableContentConfig( self::BASE + [
			'pdfMediaUrl' => '',
			'pdfMediaMaxSeconds' => -1,
			'pdfMediaMaxFigures' => 'nope',
			'pdfMediaPageWindow' => 0,
			'pdfMediaRequestTimeout' => -3,
		] );
		$this->assertSame( 'http://127.0.0.1:8094', $config->pdfMediaUrl() );
		$this->assertSame( 300.0, $config->pdfMediaMaxSeconds() );
		$this->assertSame( 250, $config->pdfMediaMaxFigures() );
		$this->assertSame( 20, $config->pdfMediaPageWindow() );
		$this->assertSame( 120.0, $config->pdfMediaRequestTimeout() );
	}

	public function testOpenLicenceClassDefaultsToTheResolvedItem(): void {
		$default = new EmbeddableContentConfig( self::BASE );
		$this->assertSame( 'Q5265', $default->openLicenceClass() );
		$configured = new EmbeddableContentConfig( self::BASE + [
			'openLicenceClass' => 'Q900',
		] );
		$this->assertSame( 'Q900', $configured->openLicenceClass() );
	}
}
