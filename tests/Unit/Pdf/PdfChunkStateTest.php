<?php

declare( strict_types = 1 );

namespace Tests\Unit\Pdf;

use EmbeddableContent\Pdf\PdfChunkState;
use PHPUnit\Framework\TestCase;

/**
 * @covers \EmbeddableContent\Pdf\PdfChunkState
 * @license GPL-2.0-or-later
 */
final class PdfChunkStateTest extends TestCase {

	public function testRangesCoverEveryPageOnce(): void {
		$state = PdfChunkState::initial( 536, 25 );
		$ranges = [];
		while ( ( $range = PdfChunkState::nextRange( $state ) ) !== null ) {
			$ranges[] = [ $range['from'], $range['to'] ];
			$state = PdfChunkState::advance( $state, $range['to'], false );
		}
		$this->assertSame( [ 1, 25 ], $ranges[0] );
		$this->assertSame( [ 526, 536 ], $ranges[ count( $ranges ) - 1 ] );
		$this->assertCount( 22, $ranges );
		$this->assertTrue( PdfChunkState::isComplete( $state ) );
	}

	public function testPartialFlagFoldsAcrossBatches(): void {
		$state = PdfChunkState::initial( 60, 25 );
		$state = PdfChunkState::advance( $state, 25, false );
		$this->assertFalse( $state['partial'] );
		$state = PdfChunkState::advance( $state, 50, true );
		$this->assertTrue( $state['partial'] );
		$this->assertSame( 51, $state['nextPage'] );
	}

	public function testValidationRejectsMismatchedState(): void {
		$state = PdfChunkState::initial( 10, 5 );
		$this->assertTrue( PdfChunkState::isValid( $state, 10 ) );
		$this->assertFalse( PdfChunkState::isValid( $state, 11 ) );
		$this->assertFalse( PdfChunkState::isValid( null, 10 ) );
		$this->assertFalse( PdfChunkState::isValid( [ 'version' => 99 ], 10 ) );
	}
}
