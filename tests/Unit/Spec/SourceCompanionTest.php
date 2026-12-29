<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Tests\Unit\Spec;

use EmbeddableContent\Spec\SourceCompanion;
use PHPUnit\Framework\TestCase;

/**
 * @covers \EmbeddableContent\Spec\SourceCompanion
 * @license GPL-2.0-or-later
 */
final class SourceCompanionTest extends TestCase {

	public function testTitleForLabelAppendsTheCanonicalSuffix(): void {
		$this->assertSame(
			'File:Beloved (LLM context).txt',
			SourceCompanion::titleForLabel( 'Beloved' )
		);
		$this->assertSame(
			'File:Méditations poétiques (Book) (LLM context).txt',
			SourceCompanion::titleForLabel( 'Méditations poétiques (Book)' )
		);
	}

	public function testTitleForLabelSanitizesTitleForbiddenCharacters(): void {
		$this->assertSame(
			'File:C- programming language (LLM context).txt',
			SourceCompanion::titleForLabel( 'C# programming language' )
		);
		$this->assertSame(
			'File:A-B (LLM context).txt',
			SourceCompanion::titleForLabel( 'A|B' )
		);
		// Markup harvested from authorities never reaches the title.
		$this->assertSame(
			'File:Planck 2018 results (LLM context).txt',
			SourceCompanion::titleForLabel( '<i>Planck</i> 2018 results' )
		);
	}

	public function testTitleForLabelNeverDoubleSuffixes(): void {
		$this->assertSame(
			'File:Beloved (LLM context).txt',
			SourceCompanion::titleForLabel( 'Beloved (LLM context)' )
		);
	}

	public function testTitleForLabelIsEmptyWhenTheLabelCannotBeATitle(): void {
		foreach ( [ '', '   ', '<i></i>', '#', '  ' ] as $label ) {
			$this->assertSame( '', SourceCompanion::titleForLabel( $label ), $label );
		}
	}

	public function testIsCompanionTitle(): void {
		$this->assertTrue( SourceCompanion::isCompanionTitle( 'File:Beloved (LLM context).txt' ) );
		$this->assertTrue( SourceCompanion::isCompanionTitle( 'file:Beloved (LLM context).txt' ) );
		// The namespace is part of the canonical name.
		$this->assertFalse( SourceCompanion::isCompanionTitle( 'Beloved (LLM context).txt' ) );
		// The Tika extraction companion is NOT the Source LLM context.
		$this->assertFalse( SourceCompanion::isCompanionTitle( 'File:Beloved.extracted.txt' ) );
		$this->assertFalse( SourceCompanion::isCompanionTitle( 'File:Beloved (LLM context).md' ) );
		$this->assertFalse( SourceCompanion::isCompanionTitle( 'File: (LLM context).txt' ) );
		$this->assertFalse( SourceCompanion::isCompanionTitle( 'Source:Beloved (LLM context).txt' ) );
	}

	public function testPageTextStatesTheItemAndTheProvenanceVerbatim(): void {
		$pageText = SourceCompanion::pageText(
			'Q5228',
			'Markdown extracted from the attached PDF (Apache Tika).'
		);
		$this->assertStringContainsString( '[[Item:Q5228]]', $pageText );
		$this->assertStringContainsString(
			'Markdown extracted from the attached PDF (Apache Tika).',
			$pageText
		);
		// The provenance is embedded verbatim: no inherited "OCR" claim.
		$this->assertStringNotContainsStringIgnoringCase( 'ocr', $pageText );
	}

	public function testPageTextKeepsAnOcrProvenanceWhenTheCallerSaysSo(): void {
		$pageText = SourceCompanion::pageText( 'Q7', 'OCR text of the scanned PDF.' );
		$this->assertStringContainsString( 'OCR text of the scanned PDF.', $pageText );
		$this->assertStringContainsString( '[[Item:Q7]]', $pageText );
	}

	public function testPageTextWorksWithoutAnItemIdOrProvenance(): void {
		$this->assertSame(
			"LLM context text of a source item.\n",
			SourceCompanion::pageText( '', '' )
		);
	}
}
