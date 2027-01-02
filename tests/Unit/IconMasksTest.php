<?php

declare( strict_types = 1 );

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Guards the generated Codex icon masks (tools/build_icon_masks.py) and the
 * core page-action icon mapping (resources/pageactions.{css,js}):
 *
 *   - every mapped icon variable / class exists and its data URI carries the
 *     vendored SVG path markup;
 *   - each mapped core link id points at the right icon variable;
 *   - the stylesheet is scoped to the JS-added root class + Vector 2022 and
 *     never touches the core Watch star;
 *   - pageactions.js fills missing tooltips from the label text and adds the
 *     root class; the Hooks wiring only loads on vector-2022.
 *
 * Generator freshness (icons.css == tools/build_icon_masks.py output) is
 * covered by tools/tests/test_build_icon_masks.py.
 *
 * @license GPL-2.0-or-later
 */
final class IconMasksTest extends TestCase {

	private const RESOURCES = __DIR__ . '/../../extensions/LibreScienceTools/resources';

	/** class suffix => [ vendored SVG stem, optional RTL SVG stem, flip? ] */
	private const ICONS = [
		'edit' => [ 'edit', null, false ],
		'copy' => [ 'copy', null, true ],
		'add' => [ 'add', null, false ],
		'trash' => [ 'trash', null, false ],
		'history' => [ 'history', null, false ],
		'move' => [ 'move', null, false ],
		'lock' => [ 'lock', null, false ],
		'unlock' => [ 'unLock', null, false ],
		'link' => [ 'link', null, false ],
		'recentchanges' => [ 'recentChanges-ltr', 'recentChanges-rtl', false ],
		'printer' => [ 'printer', null, false ],
		'info' => [ 'info', null, false ],
		'reference' => [ 'reference', null, true ],
	];

	/** core link id => icon class suffix (tools/build_icon_masks.py) */
	private const PAGE_ACTION_MAP = [
		'#ca-edit' => 'edit',
		'#ca-more-edit' => 'edit',
		'#ca-viewsource' => 'edit',
		'#ca-more-viewsource' => 'edit',
		'#ca-history' => 'history',
		'#ca-more-history' => 'history',
		'#ca-move' => 'move',
		'#ca-delete' => 'trash',
		'#ca-protect' => 'lock',
		'#ca-unprotect' => 'unlock',
		'#t-whatlinkshere' => 'link',
		'#t-recentchangeslinked' => 'recentchanges',
		'#t-print' => 'printer',
		'#t-info' => 'info',
		'#t-cite' => 'reference',
	];

	private function iconsCss(): string {
		$css = file_get_contents( self::RESOURCES . '/icons.css' );
		$this->assertIsString( $css );
		return $css;
	}

	private function pageActionsCss(): string {
		$css = file_get_contents( self::RESOURCES . '/pageactions.css' );
		$this->assertIsString( $css );
		return preg_replace( '#/\*.*?\*/#s', '', $css ) ?? $css;
	}

	private function pageActionsJs(): string {
		$js = file_get_contents( self::RESOURCES . '/pageactions.js' );
		$this->assertIsString( $js );
		return $js;
	}

	public function testEveryIconHasVariableAndMaskClass(): void {
		$css = $this->iconsCss();
		foreach ( self::ICONS as $suffix => $config ) {
			$this->assertMatchesRegularExpression(
				'/' . preg_quote( "--wb-icon-{$suffix}:", '/' ) . '\s*url\(\s*"data:image\/svg\+xml,/',
				$css,
				"missing --wb-icon-{$suffix} variable"
			);
			$this->assertMatchesRegularExpression(
				'/\.wb-icon-' . preg_quote( $suffix, '/' ) . '\s*\{[^}]*mask-image:\s*var\(\s*--wb-icon-'
					. preg_quote( $suffix, '/' ) . '\s*\)/s',
				$css,
				"missing .wb-icon-{$suffix} mask class"
			);
		}
	}

	public function testMaskDataUriMatchesVendoredSvgPaths(): void {
		$css = $this->iconsCss();
		foreach ( self::ICONS as $suffix => [ $stem ] ) {
			$svg = file_get_contents( self::RESOURCES . '/codex-icons/images/' . $stem . '.svg' );
			$this->assertIsString( $svg, "missing vendored SVG for {$suffix}" );
			preg_match_all( '/<path\b[^>]*\/>/', $svg, $paths );
			$this->assertNotEmpty( $paths[0], "vendored SVG for {$suffix} has no paths" );

			$matched = preg_match(
				'/' . preg_quote( "--wb-icon-{$suffix}:", '/' ) . '\s*url\(\s*"data:image\/svg\+xml,([^"]+)"\s*\)/',
				$css,
				$m
			);
			$this->assertSame( 1, $matched, "no data URI for --wb-icon-{$suffix}" );
			$decoded = rawurldecode( $m[1] );
			foreach ( $paths[0] as $tag ) {
				$normalized = trim( preg_replace( '/\s+/', ' ', $tag ) ?? $tag );
				$this->assertStringContainsString(
					$normalized,
					$decoded,
					"vendored path missing from --wb-icon-{$suffix}"
				);
			}
		}
	}

	public function testRtlVariantsAndFlips(): void {
		$css = $this->iconsCss();
		$this->assertStringContainsString( '--wb-icon-recentchanges-rtl:', $css );
		$this->assertMatchesRegularExpression(
			'/\[dir="rtl"\]\s+\.wb-icon-recentchanges\s*\{[^}]*--wb-icon-recentchanges-rtl/s',
			$css
		);
		$this->assertMatchesRegularExpression(
			'/\[dir="rtl"\]\s+\.wb-icon-copy,\s*\[dir="rtl"\]\s+\.wb-icon-reference\s*\{[^}]*scaleX/s',
			$css
		);
	}

	/**
	 * Split a CSS selector list at top-level commas (commas inside `:is(…)`
	 * belong to one selector).
	 *
	 * @return string[]
	 */
	private function splitSelectorList( string $selector ): array {
		$parts = [];
		$current = '';
		$depth = 0;
		$length = strlen( $selector );
		for ( $i = 0; $i < $length; $i++ ) {
			$char = $selector[ $i ];
			if ( $char === '(' ) {
				$depth++;
			} elseif ( $char === ')' ) {
				$depth--;
			}
			if ( $char === ',' && $depth === 0 ) {
				$parts[] = $current;
				$current = '';
				continue;
			}
			$current .= $char;
		}
		if ( trim( $current ) !== '' ) {
			$parts[] = $current;
		}
		return $parts;
	}

	public function testPageActionSelectorsMapToTheRightIcon(): void {
		$css = $this->pageActionsCss();
		preg_match_all( '/([^{}]+)\{([^{}]+)\}/s', $css, $rules, PREG_SET_ORDER );
		$this->assertNotEmpty( $rules );
		foreach ( self::PAGE_ACTION_MAP as $id => $icon ) {
			$found = false;
			foreach ( $rules as $rule ) {
				if ( str_contains( $rule[1], $id )
					&& str_contains( $rule[2], "var( --wb-icon-{$icon} )" )
				) {
					$found = true;
					break;
				}
			}
			$this->assertTrue( $found, "{$id} is not mapped to --wb-icon-{$icon}" );
		}
	}

	public function testPageActionsStylesheetIsScopedAndUntouchedIdsAreLeftAlone(): void {
		$css = $this->pageActionsCss();
		preg_match_all( '/([^{}]+)\{([^{}]+)\}/s', $css, $rules, PREG_SET_ORDER );
		foreach ( $rules as $rule ) {
			foreach ( $this->splitSelectorList( $rule[1] ) as $part ) {
				$this->assertStringStartsWith(
					'html.wb-core-action-icons body.skin-vector-2022',
					trim( $part ),
					'pageactions.css rule is not scoped to the root class + Vector 2022: ' . $part
				);
			}
		}
		$this->assertStringNotContainsString( '#ca-watch', $css );
		$this->assertStringNotContainsString( '#ca-unwatch', $css );
	}

	public function testPageActionsJsFillsTooltipsAndAddsRootClass(): void {
		$js = $this->pageActionsJs();
		$this->assertStringContainsString( "classList.add( 'wb-core-action-icons' )", $js );
		$this->assertStringContainsString( "link.setAttribute( 'title', label )", $js );
		$this->assertMatchesRegularExpression(
			'/var MAPPED_IDS = \[(.*?)\];/s',
			$js,
			'pageactions.js must declare MAPPED_IDS'
		);
		preg_match( '/var MAPPED_IDS = \[(.*?)\];/s', $js, $m );
		preg_match_all( "/'([^']+)'/", $m[1], $ids );
		$expected = array_keys( self::PAGE_ACTION_MAP );
		$this->assertSame( $expected, $ids[1] );
	}

	public function testHooksLoadPageActionsOnVector2022Only(): void {
		$hooks = file_get_contents(
			__DIR__ . '/../../extensions/LibreScienceTools/includes/Hooks.php'
		);
		$this->assertIsString( $hooks );
		$this->assertStringContainsString( 'self::wireCoreActionIcons( $out, $skin )', $hooks );
		$this->assertStringContainsString(
			"addModules( 'ext.libreScienceTools.pageactions' )",
			$hooks
		);
		$this->assertMatchesRegularExpression(
			"/if \( \\\$skinName !== 'vector-2022' \)/",
			$hooks
		);
	}

}
