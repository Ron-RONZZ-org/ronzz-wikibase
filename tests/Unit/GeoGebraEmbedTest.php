<?php

declare( strict_types = 1 );

namespace Tests\Unit;

use MediaWiki\Extension\GeoGebra\GeoGebraEmbed;
use PHPUnit\Framework\TestCase;

/**
 * Pure-PHP tests for the GeoGebra embed URL/attribute builders.
 *
 * The MediaWiki-bound paths (the media handler, MIME registration, the
 * rendered iframe) are covered by tests/e2e/run_geogebra_e2e.py — this suite
 * has no MediaWiki runtime.
 *
 * @covers \MediaWiki\Extension\GeoGebra\GeoGebraEmbed
 * @license GPL-2.0-or-later
 */
final class GeoGebraEmbedTest extends TestCase {

	private const PLAYER = 'https://ggb.librescience.org/player.html';
	private const FILE = 'https://librescience.org/images/a/ab/Parabola.ggb';

	public function testPlayerSrcCarriesTheFileAndSizes(): void {
		$src = GeoGebraEmbed::playerSrc( self::PLAYER, self::FILE, 640, 480, 'classic' );

		$this->assertStringStartsWith( self::PLAYER . '?', $src );
		parse_str( (string)parse_url( $src, PHP_URL_QUERY ), $query );
		$this->assertSame( self::FILE, $query['file'] );
		$this->assertSame( '640', $query['w'] );
		$this->assertSame( '480', $query['h'] );
		$this->assertSame( 'classic', $query['app'] );
	}

	public function testPlayerSrcUsesAmpersandWhenThePlayerUrlAlreadyHasAQuery(): void {
		$src = GeoGebraEmbed::playerSrc( self::PLAYER . '?x=1', self::FILE, 800, 600, 'graphing' );

		$this->assertStringContainsString( '?x=1&file=', $src );
		$this->assertStringNotContainsString( '?x=1?file=', $src );
	}

	public function testIframeAttributesCarryTheIsolationContract(): void {
		$attribs = GeoGebraEmbed::iframeAttributes(
			self::PLAYER,
			self::FILE,
			800,
			600,
			'allow-scripts allow-same-origin',
			'classic'
		);

		$this->assertSame( 'ggb-embed', $attribs['class'] );
		$this->assertSame( '800', $attribs['width'] );
		$this->assertSame( '600', $attribs['height'] );
		$this->assertSame( 'allow-scripts allow-same-origin', $attribs['sandbox'] );
		$this->assertSame( 'fullscreen', $attribs['allow'] );
		$this->assertSame( 'lazy', $attribs['loading'] );
		$this->assertSame( 'no-referrer', $attribs['referrerpolicy'] );
		$this->assertStringContainsString( self::PLAYER, $attribs['src'] );
	}

	public function testConstantsMatchTheMimeContract(): void {
		$this->assertSame( 'application/geogebra', GeoGebraEmbed::MIME );
		$this->assertSame( 'ggb', GeoGebraEmbed::EXTENSION );
	}

	public function testCommandPlayerSrcCarriesTheCommands(): void {
		$commands = "A = (1, 2)\nf(x) = x^2";
		$src = GeoGebraEmbed::commandPlayerSrc( self::PLAYER, $commands, 640, 480, 'classic' );

		$this->assertStringStartsWith( self::PLAYER . '?', $src );
		parse_str( (string)parse_url( $src, PHP_URL_QUERY ), $query );
		$this->assertSame( $commands, $query['commands'] );
		$this->assertSame( '640', $query['w'] );
		$this->assertSame( '480', $query['h'] );
		$this->assertSame( 'classic', $query['app'] );
		$this->assertArrayNotHasKey( 'file', $query );
	}

	public function testCommandUrlPlayerSrcCarriesTheSourceAndExtras(): void {
		$commandsUrl = 'https://librescience.org/wiki/Special:GeoGebraCommands/ActivationFunctions/Sigmoid?rev=42';
		$src = GeoGebraEmbed::commandUrlPlayerSrc( self::PLAYER, $commandsUrl, 'ShowLabel(S, false)', 640, 480, 'graphing' );

		parse_str( (string)parse_url( $src, PHP_URL_QUERY ), $query );
		$this->assertSame( $commandsUrl, $query['commandsUrl'] );
		$this->assertSame( 'ShowLabel(S, false)', $query['commands'] );
		$this->assertSame( '640', $query['w'] );
		$this->assertSame( '480', $query['h'] );
		$this->assertSame( 'graphing', $query['app'] );
	}

	public function testCommandPlayerSrcCarriesTheViewWhenGiven(): void {
		$src = GeoGebraEmbed::commandPlayerSrc( self::PLAYER, 'Sigmoid(x)=1/(1+exp(-x))', 720, 480, 'graphing', '-5,5,-1.5,4' );
		parse_str( (string)parse_url( $src, PHP_URL_QUERY ), $query );
		$this->assertSame( '-5,5,-1.5,4', $query['view'] );
	}

	public function testCommandUrlPlayerSrcOmitsEmptyExtras(): void {
		$src = GeoGebraEmbed::commandUrlPlayerSrc( self::PLAYER, 'https://example.org/x', '', 800, 600, 'classic' );
		parse_str( (string)parse_url( $src, PHP_URL_QUERY ), $query );
		$this->assertArrayHasKey( 'commandsUrl', $query );
		$this->assertArrayNotHasKey( 'commands', $query );
	}

	public function testSafeSrcLengthBoundsTheUrl(): void {
		$this->assertTrue( GeoGebraEmbed::isSafeSrcLength( str_repeat( 'a', 7500 ), 7500 ) );
		$this->assertFalse( GeoGebraEmbed::isSafeSrcLength( str_repeat( 'a', 7501 ), 7500 ) );
		$this->assertTrue( GeoGebraEmbed::isSafeSrcLength( str_repeat( 'a', 9000 ), 0 ) );
	}

	public function testCommandIframeAttributesCarryTheIsolationContract(): void {
		$attribs = GeoGebraEmbed::commandIframeAttributes(
			self::PLAYER,
			"A = (1, 2)\nf(x) = x^2",
			800,
			600,
			'allow-scripts allow-same-origin',
			'graphing'
		);

		$this->assertSame( 'ggb-embed', $attribs['class'] );
		$this->assertSame( 'allow-scripts allow-same-origin', $attribs['sandbox'] );
		$this->assertStringContainsString( 'commands=', $attribs['src'] );
		$this->assertStringNotContainsString( 'file=', $attribs['src'] );
	}
}
