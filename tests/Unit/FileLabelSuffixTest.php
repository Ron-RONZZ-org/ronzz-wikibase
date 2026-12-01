<?php

declare( strict_types = 1 );

namespace Tests\Unit;

use EmbeddableContent\Spec\FileLabelSuffix;
use PHPUnit\Framework\TestCase;

/**
 * The " (File)" item-label suffix: appended once, idempotent, empty-safe.
 *
 * @license GPL-2.0-or-later
 */
class FileLabelSuffixTest extends TestCase {

	public function testAppendsTheSuffix(): void {
		$this->assertSame( 'Logic (File)', FileLabelSuffix::apply( 'Logic' ) );
	}

	public function testTrimsTheBaseLabel(): void {
		$this->assertSame( 'Logic (File)', FileLabelSuffix::apply( '  Logic  ' ) );
	}

	public function testAlreadySuffixedLabelIsUnchanged(): void {
		$this->assertSame( 'Logic (File)', FileLabelSuffix::apply( 'Logic (File)' ) );
	}

	public function testSuffixCheckIsCaseInsensitive(): void {
		$this->assertSame( 'Logic (file)', FileLabelSuffix::apply( 'Logic (file)' ) );
	}

	public function testEmptyLabelStaysEmpty(): void {
		$this->assertSame( '', FileLabelSuffix::apply( '   ' ) );
	}

	public function testFileExtensionIsPartOfTheBaseWhenGiven(): void {
		$this->assertSame( 'report.pdf (File)', FileLabelSuffix::apply( 'report.pdf' ) );
	}

}
