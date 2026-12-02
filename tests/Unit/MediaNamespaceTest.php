<?php

declare( strict_types = 1 );

namespace Tests\Unit;

use EmbeddableContent\Media\MediaNamespace;
use PHPUnit\Framework\TestCase;

/**
 * Pure-PHP tests for the media namespace descriptor.
 *
 * @covers \EmbeddableContent\Media\MediaNamespace
 * @license GPL-2.0-or-later
 */
final class MediaNamespaceTest extends TestCase {

	private function commandsNamespace(): MediaNamespace {
		return new MediaNamespace(
			'geogebra',
			2022,
			'GeoGebra',
			'Q1',
			' (GeoGebra)',
			'GeoGebra:',
			MediaNamespace::CONTENT_COMMANDS,
			MediaNamespace::DESCRIPTION_NONE,
			MediaNamespace::RAW_COMMENT_NONE
		);
	}

	public function testLabelForAppendsTheSuffixIdempotently(): void {
		$namespace = $this->commandsNamespace();
		$this->assertSame( 'Triangle (GeoGebra)', $namespace->labelFor( 'Triangle' ) );
		$this->assertSame( 'Triangle (GeoGebra)', $namespace->labelFor( 'Triangle (GeoGebra)' ) );
		$this->assertSame( '', $namespace->labelFor( '' ) );
	}

	public function testItemizesCommandsAndNotBlank(): void {
		$namespace = $this->commandsNamespace();
		$this->assertTrue( $namespace->itemizes( "A = (1, 2)" ) );
		$this->assertFalse( $namespace->itemizes( " \n " ) );
	}

	public function testDescriptionIsNoneForCommands(): void {
		$namespace = $this->commandsNamespace();
		$this->assertNull( $namespace->descriptionFor( "A = (1, 2)" ) );
		$this->assertFalse( $namespace->prependsRawComment() );
	}

}
