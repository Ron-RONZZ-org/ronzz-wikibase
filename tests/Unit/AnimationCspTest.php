<?php

declare( strict_types = 1 );

namespace Tests\Unit;

use MediaWiki\Extension\RawHtmlSandboxRenderer\DocumentCsp;
use PHPUnit\Framework\TestCase;

/**
 * Pure-PHP tests for the animation frame's Content-Security-Policy.
 *
 * @covers \MediaWiki\Extension\RawHtmlSandboxRenderer\DocumentCsp
 * @license GPL-2.0-or-later
 */
final class AnimationCspTest extends TestCase {

	private function policy(
		array $script = [],
		array $style = [],
		array $ancestors = [],
		array $images = []
	): string {
		return DocumentCsp::build( $script, $style, $ancestors, $images );
	}

	public function testClosedDirectivesArePresent(): void {
		$csp = $this->policy();

		$this->assertStringContainsString( "default-src 'none'", $csp );
		$this->assertStringContainsString( "base-uri 'none'", $csp );
		$this->assertStringContainsString( "form-action 'none'", $csp );
		$this->assertStringContainsString( "connect-src 'none'", $csp );
		$this->assertStringContainsString( 'img-src data:', $csp );
	}

	public function testScriptSourcesCarryInlineAndEval(): void {
		$csp = $this->policy( [ 'https://librescience.org' ], [], [ 'https://librescience.org' ] );

		$this->assertStringContainsString(
			"script-src 'unsafe-inline' 'unsafe-eval' https://librescience.org",
			$csp
		);
	}

	public function testCdnOriginsAreAllowlistedForScriptsAndStyles(): void {
		$csp = $this->policy(
			[ 'https://cdn.jsdelivr.net' ],
			[ 'https://cdn.jsdelivr.net' ],
			[ 'https://librescience.org' ]
		);

		$this->assertStringContainsString(
			"script-src 'unsafe-inline' 'unsafe-eval' https://cdn.jsdelivr.net",
			$csp
		);
		$this->assertStringContainsString(
			"style-src 'unsafe-inline' https://cdn.jsdelivr.net",
			$csp
		);
	}

	public function testFrameAncestorsAreExplicitAndNeverSelf(): void {
		$csp = $this->policy( [], [], [ 'https://librescience.org' ] );

		$this->assertStringContainsString( 'frame-ancestors https://librescience.org', $csp );
		// `'self'` is unreliable in a sandboxed (opaque-origin) document.
		$this->assertStringNotContainsString( "'self'", $csp );
	}

	public function testEmptyFrameAncestorsCloseTheFrame(): void {
		$this->assertStringContainsString( "frame-ancestors 'none'", $this->policy() );
	}

	public function testDuplicateOriginsAppearOnce(): void {
		$csp = $this->policy(
			[ 'https://cdn.jsdelivr.net', 'https://cdn.jsdelivr.net' ],
			[],
			[ 'https://librescience.org' ]
		);

		$this->assertSame( 1, substr_count( $csp, 'script-src ' . "'unsafe-inline' 'unsafe-eval' https://cdn.jsdelivr.net" ) );
		$this->assertSame( 1, substr_count( $csp, 'https://cdn.jsdelivr.net' ) );
	}

	public function testInvalidOriginsAreDroppedRatherThanWideningThePolicy(): void {
		$csp = $this->policy(
			[ 'not-an-origin', 'javascript:alert(1)', 'https://cdn.jsdelivr.net/path' ],
			[],
			[ 'https://librescience.org' ]
		);

		$this->assertStringNotContainsString( 'not-an-origin', $csp );
		$this->assertStringNotContainsString( 'javascript:', $csp );
		$this->assertStringNotContainsString( '/path', $csp );
	}

	public function testNoEgressDirectiveStaysClosed(): void {
		$csp = $this->policy( [ 'https://cdn.jsdelivr.net' ], [], [ 'https://librescience.org' ] );

		// A script source must not open the network: only the CDN document may
		// be fetched, never an attacker endpoint.
		$this->assertStringContainsString( "connect-src 'none'", $csp );
	}

	/**
	 * @dataProvider originProvider
	 */
	public function testSanitizeOrigin( string $origin, ?string $expected ): void {
		$this->assertSame( $expected, DocumentCsp::sanitizeOrigin( $origin ) );
	}

	public function testForConfigValuesUsesTheWikiOriginAndAllowlists(): void {
		$csp = DocumentCsp::forConfigValues(
			'https://librescience.org',
			[ 'https://cdn.jsdelivr.net' ],
			[ 'https://cdn.jsdelivr.net' ]
		);
		$this->assertStringContainsString(
			"script-src 'unsafe-inline' 'unsafe-eval' https://librescience.org https://cdn.jsdelivr.net",
			$csp
		);
		$this->assertStringContainsString( 'frame-ancestors https://librescience.org', $csp );
	}

	public function testForConfigValuesAlwaysAllowsWikiOriginImages(): void {
		$csp = DocumentCsp::forConfigValues( 'https://librescience.org', [], [] );

		// A File: image served by the wiki is reachable from the opaque-origin frame.
		$this->assertStringContainsString( 'img-src data: https://librescience.org', $csp );
	}

	public function testFontSourcesIncludeWikiOriginAndConfiguredOrigins(): void {
		$csp = DocumentCsp::forConfigValues(
			'https://librescience.org',
			[],
			[],
			[],
			[ 'https://fonts.example.org' ]
		);

		$this->assertStringContainsString( 'font-src data: https://librescience.org https://fonts.example.org', $csp );
	}

	public function testExtraImageOriginsJoinTheImageDirectiveOnly(): void {
		$csp = DocumentCsp::forConfigValues(
			'https://librescience.org',
			[],
			[],
			[ 'https://upload.wikimedia.org' ]
		);

		$this->assertStringContainsString(
			'img-src data: https://librescience.org https://upload.wikimedia.org',
			$csp
		);
		$this->assertStringNotContainsString(
			'script-src ' . "'unsafe-inline' 'unsafe-eval' https://upload.wikimedia.org",
			$csp
		);
		$this->assertStringContainsString( "connect-src 'none'", $csp );
	}

	public function testImageOriginsAreSanitizedAndDeduplicated(): void {
		$csp = $this->policy(
			[],
			[],
			[ 'https://librescience.org' ],
			[ 'https://librescience.org', 'https://librescience.org', 'javascript:alert(1)' ]
		);

		$this->assertStringContainsString( 'img-src data: https://librescience.org;', $csp );
		$this->assertStringNotContainsString( 'javascript:', $csp );
	}

	public function testNoEgressStaysClosedWhenImagesAreAllowed(): void {
		$csp = $this->policy( [], [], [], [ 'https://librescience.org' ] );

		// Image loads are not a network escape hatch for scripts: fetch/XHR
		// stay blocked, so nothing can POST a reader's input anywhere.
		$this->assertStringContainsString( "connect-src 'none'", $csp );
		$this->assertStringContainsString( "form-action 'none'", $csp );
	}

	/** @return array<string,array{0:string,1:?string}> */
	public static function originProvider(): array {
		return [
			'plain https' => [ 'https://cdn.jsdelivr.net', 'https://cdn.jsdelivr.net' ],
			'trailing slash' => [ 'https://cdn.jsdelivr.net/', 'https://cdn.jsdelivr.net' ],
			'uppercase host and scheme' => [ 'HTTPS://CDN.JSDELIVR.NET', 'https://cdn.jsdelivr.net' ],
			'port kept' => [ 'http://wikibase:8080', 'http://wikibase:8080' ],
			'surrounding whitespace' => [ '  https://cdnjs.cloudflare.com  ', 'https://cdnjs.cloudflare.com' ],
			'empty' => [ '', null ],
			'no scheme' => [ 'cdn.jsdelivr.net', null ],
			'non http scheme' => [ 'ftp://cdn.jsdelivr.net', null ],
			'javascript url' => [ 'javascript:alert(1)', null ],
			'with path' => [ 'https://cdn.jsdelivr.net/npm/', null ],
			'with query' => [ 'https://cdn.jsdelivr.net?x=1', null ],
			'with credentials' => [ 'https://user:pass@cdn.jsdelivr.net', null ],
			'csp keyword' => [ "'unsafe-inline'", null ],
		];
	}
}
