<?php

declare( strict_types = 1 );

namespace Tests\Unit;

use MediaWiki\Extension\GeoGebra\GeoGebraContent;
use PHPUnit\Framework\TestCase;

/**
 * Pure-PHP tests for the GeoGebra: command source helpers.
 *
 * @covers \MediaWiki\Extension\GeoGebra\GeoGebraContent
 * @license GPL-2.0-or-later
 */
final class GeoGebraContentTest extends TestCase {

	public function testSplitCommandsHandlesEveryNewlineAndBlanks(): void {
		$text = "A = (1, 2)\r\n\r\nf(x) = x^2\n   \ng(x) = x + 1\r";
		$this->assertSame(
			[ 'A = (1, 2)', 'f(x) = x^2', 'g(x) = x + 1' ],
			GeoGebraContent::splitCommands( $text )
		);
	}

	public function testJoinCommandsRoundTrips(): void {
		$commands = [ 'A = (1, 2)', 'f(x) = x^2' ];
		$this->assertSame( "A = (1, 2)\nf(x) = x^2", GeoGebraContent::joinCommands( $commands ) );
		$this->assertSame( $commands, GeoGebraContent::splitCommands( GeoGebraContent::joinCommands( $commands ) ) );
	}

	public function testLooksLikeCommandsRejectsBlank(): void {
		$this->assertTrue( GeoGebraContent::looksLikeCommands( "A = (1, 2)" ) );
		$this->assertFalse( GeoGebraContent::looksLikeCommands( " \n\t " ) );
	}

}
