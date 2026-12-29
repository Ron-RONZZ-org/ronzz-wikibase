<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Tests\Unit\Spec;

use EmbeddableContent\Spec\SourceTextSuffix;
use PHPUnit\Framework\TestCase;

/**
 * @covers \EmbeddableContent\Spec\SourceTextSuffix
 * @license GPL-2.0-or-later
 */
final class SourceTextSuffixTest extends TestCase {

	public function testPlainFileHasNoSuffix(): void {
		$parsed = SourceTextSuffix::parse( 'File:X.pdf' );
		$this->assertSame( 'File:X.pdf', $parsed['file'] );
		$this->assertNull( $parsed['kind'] );
		$this->assertNull( $parsed['from'] );
		$this->assertNull( $parsed['to'] );
		$this->assertNull( $parsed['error'] );
	}

	public function testPageAndSectionSuffixesParseSingleAndRange(): void {
		$page = SourceTextSuffix::parse( 'File:X.pdf/page/3' );
		$this->assertSame( 'File:X.pdf', $page['file'] );
		$this->assertSame( 'page', $page['kind'] );
		$this->assertSame( 3, $page['from'] );
		$this->assertSame( 3, $page['to'] );
		$this->assertNull( $page['error'] );

		$range = SourceTextSuffix::parse( 'File:X.pdf/page/3-5' );
		$this->assertSame( 3, $range['from'] );
		$this->assertSame( 5, $range['to'] );

		$section = SourceTextSuffix::parse( 'File:X.pdf/section/2-4' );
		$this->assertSame( 'File:X.pdf', $section['file'] );
		$this->assertSame( 'section', $section['kind'] );
		$this->assertSame( 2, $section['from'] );
		$this->assertSame( 4, $section['to'] );
	}

	public function testBothKindsInOneUrlIsTheBothError(): void {
		foreach ( [ 'File:X.pdf/page/3/section/2', 'File:X.pdf/section/2/page/3' ] as $param ) {
			$parsed = SourceTextSuffix::parse( $param );
			$this->assertSame( 'both', $parsed['error'], $param );
			$this->assertSame( 'File:X.pdf', $parsed['file'], $param );
		}
	}

	public function testNonNumericSuffixIsTheNumberErrorAndNamesTheKind(): void {
		foreach ( [ 'File:X.pdf/page/abc' => 'page', 'File:X.pdf/section/' => 'section' ] as $param => $kind ) {
			$parsed = SourceTextSuffix::parse( $param );
			$this->assertSame( 'number', $parsed['error'], $param );
			$this->assertSame( $kind, $parsed['failedKind'], $param );
			$this->assertSame( 'File:X.pdf', $parsed['file'], $param );
		}
	}

	public function testDuplicateSuffixOfOneKindIsTheNumberError(): void {
		$parsed = SourceTextSuffix::parse( 'File:X.pdf/page/2/page/3' );
		$this->assertSame( 'number', $parsed['error'] );
		$this->assertSame( 'page', $parsed['failedKind'] );
	}

	public function testUnrelatedTrailingComponentIsPartOfTheFile(): void {
		$parsed = SourceTextSuffix::parse( 'File:X.pdf/extra' );
		$this->assertSame( 'File:X.pdf/extra', $parsed['file'] );
		$this->assertNull( $parsed['error'] );
		$this->assertNull( $parsed['kind'] );
	}
}
