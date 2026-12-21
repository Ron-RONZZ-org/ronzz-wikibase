<?php

declare( strict_types = 1 );

namespace Tests\Unit;

use MediaWiki\Extension\Animations\Spec\AnimationContent;
use PHPUnit\Framework\TestCase;

/**
 * @license GPL-2.0-or-later
 */
class AnimationContentTest extends TestCase {

	public function testACompleteHtmlDocumentIsKeptVerbatim(): void {
		$html = "<!DOCTYPE html>\n<html><head><title>x</title></head><body>y</body></html>";
		$this->assertSame( $html, AnimationContent::normalize( $html, 'X' ) );
	}

	public function testAnSvgIsWrappedIntoAnHtmlShell(): void {
		$wrapped = AnimationContent::normalize( '<svg viewBox="0 0 10 10"></svg>', 'My title', 'A description' );
		$this->assertNotNull( $wrapped );
		$this->assertStringContainsString( '<!DOCTYPE html>', $wrapped );
		$this->assertStringContainsString( '<title>My title</title>', $wrapped );
		$this->assertStringContainsString( 'name="description" content="A description"', $wrapped );
		$this->assertStringContainsString( 'name="animation-viewport" content="720x520"', $wrapped );
		$this->assertStringContainsString( '<svg viewBox', $wrapped );
	}

	public function testNeitherHtmlNorSvgIsRejected(): void {
		$this->assertNull( AnimationContent::normalize( 'plain text', 'X' ) );
	}

	public function testDescriptionIsReadFromTheMetaTag(): void {
		$this->assertSame(
			'A description',
			AnimationContent::description( '<html><head><meta name="description" content="A description"></head></html>' )
		);
	}

	public function testMissingDescriptionIsNull(): void {
		$this->assertNull( AnimationContent::description( '<html></html>' ) );
	}

}
