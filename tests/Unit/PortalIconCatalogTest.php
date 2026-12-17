<?php

declare( strict_types = 1 );

namespace Tests\Unit;

use MediaWiki\Extension\Portal\IconCatalogParser;
use PHPUnit\Framework\TestCase;

/**
 * Pure-PHP tests for the wiki-editable icon catalog parsers.
 *
 * @covers \MediaWiki\Extension\Portal\IconCatalogParser
 * @license GPL-2.0-or-later
 */
final class PortalIconCatalogTest extends TestCase {

	public function testJsonCatalogAcceptsBothShapes(): void {
		$nested = IconCatalogParser::parseJson( json_encode( [
			'icons' => [
				'proof' => [ 'path' => 'M0 0h16v16H0z', 'alt' => 'Proof' ],
				'check' => 'M1 1h2v2H1z',
			],
		] ) );
		$this->assertSame( 'M0 0h16v16H0z', $nested['proof']['path'] );
		$this->assertSame( 'Proof', $nested['proof']['alt'] );
		$this->assertSame( 'check', $nested['check']['alt'] );

		$flat = IconCatalogParser::parseJson( json_encode( [
			'info' => [ 'path' => 'M0 0h1v1H0z' ],
		] ) );
		$this->assertSame( 'info', $flat['info']['alt'] );
	}

	public function testJsonCatalogRejectsUnsafePathsAndNames(): void {
		$icons = IconCatalogParser::parseJson( json_encode( [
			'bad-name' => [ 'path' => 'M0 0', 'alt' => 'Bad' ],
			'xss' => [ 'path' => '"/><script>', 'alt' => 'XSS' ],
			'ok' => [ 'path' => 'M0 0', 'alt' => 'OK' ],
		] ) );
		$this->assertArrayNotHasKey( 'bad-name', $icons );
		$this->assertArrayNotHasKey( 'xss', $icons );
		$this->assertArrayHasKey( 'ok', $icons );
	}

	public function testLegacyLuaModuleIsParsed(): void {
		$source = <<<'LUA'
local PATHS = {
	proof = 'M3 1.5h7L13 4.5v10H3v-13z',
	check = 'M6.2 11.6 3.4 8.8',
}

local ALT = {
	proof = 'Proof',
	check = 'Done',
}
LUA;
		$icons = IconCatalogParser::parseLua( $source );
		$this->assertSame( 'M3 1.5h7L13 4.5v10H3v-13z', $icons['proof']['path'] );
		$this->assertSame( 'Proof', $icons['proof']['alt'] );
		$this->assertSame( 'Done', $icons['check']['alt'] );
	}

	public function testLegacyLuaFallbackAltUsesTheName(): void {
		$source = "local PATHS = {\n\tquestion = 'M0 0h1v1H0z',\n}\n";
		$icons = IconCatalogParser::parseLua( $source );
		$this->assertSame( 'question', $icons['question']['alt'] );
	}
}
