<?php

declare( strict_types = 1 );

namespace Tests\Unit;

use EmbeddableContent\Spec\SubpagesSection;
use PHPUnit\Framework\TestCase;

/**
 * The auto-appended == Subpages == section: Practice-only grouping, leaf
 * labels, translation/archive exclusions, and insertion before References.
 *
 * @license GPL-2.0-or-later
 */
class SubpagesSectionTest extends TestCase {

	public static function urlFor( string $prefixed ): string {
		return '/wiki/' . str_replace( ' ', '_', $prefixed );
	}

	public function testPracticeDescendantsGetTheirOwnSubsectionWithLeafLabels(): void {
		$html = SubpagesSection::build(
			'Ordinary derivative',
			[
				'Ordinary derivative/Practice/Calculation and plotting with Python',
				'Ordinary derivative/Practice/Another exercise',
			],
			'Subpages',
			[ 'fr', 'eo', 'archivedText' ],
			[ self::class, 'urlFor' ]
		);
		$this->assertStringContainsString( '<h2 id="Subpages">Subpages</h2>', $html );
		$this->assertStringContainsString( '<h3 id="Practice">Practice</h3>', $html );
		$this->assertStringContainsString(
			'>Calculation and plotting with Python</a>',
			$html
		);
		$this->assertStringContainsString(
			'href="/wiki/Ordinary_derivative/Practice/Another_exercise"',
			$html
		);
	}

	public function testOtherSubpagesKeepTheirRelativePath(): void {
		$html = SubpagesSection::build(
			'Cheatsheets:LinuxCLI',
			[ 'Cheatsheets:LinuxCLI/FileOps', 'Cheatsheets:LinuxCLI/ssh' ],
			'Subpages',
			[],
			[ self::class, 'urlFor' ]
		);
		$this->assertStringContainsString( '>FileOps</a>', $html );
		$this->assertStringContainsString( '>ssh</a>', $html );
		$this->assertStringNotContainsString( '<h3', $html );
	}

	public function testDirectSubpagesPrecedeThePracticeGroup(): void {
		$html = SubpagesSection::build(
			'X',
			[ 'X/Practice/A', 'X/Zeta' ],
			'Subpages',
			[],
			[ self::class, 'urlFor' ]
		);
		$this->assertLessThan( strpos( $html, '<h3' ), strpos( $html, '>Zeta</a>' ) );
	}

	public function testAnExistingPracticePageIsListedDirectly(): void {
		$html = SubpagesSection::build(
			'X',
			[ 'X/Practice', 'X/Practice/A' ],
			'Subpages',
			[],
			[ self::class, 'urlFor' ]
		);
		$this->assertStringContainsString( 'href="/wiki/X/Practice">Practice</a>', $html );
		$this->assertStringContainsString( '>A</a>', $html );
	}

	public function testTranslationsAndArchivesAreExcluded(): void {
		$html = SubpagesSection::build(
			'X',
			[ 'X/fr', 'X/eo', 'X/archivedText', 'X/Real' ],
			'Subpages',
			[ 'fr', 'eo', 'archivedText' ],
			[ self::class, 'urlFor' ]
		);
		$this->assertStringContainsString( '>Real</a>', $html );
		$this->assertStringNotContainsString( '>fr</a>', $html );
		$this->assertStringNotContainsString( '>eo</a>', $html );
		$this->assertStringNotContainsString( 'archivedText', $html );
	}

	public function testNoSubpagesMeansNoSection(): void {
		$this->assertSame( '', SubpagesSection::build( 'X', [ 'Y/Z' ], 'Subpages', [], [ self::class, 'urlFor' ] ) );
	}

	public function testInjectionGoesBeforeTheReferencesWrapper(): void {
		$html = '<div class="mw-heading mw-heading2"><h2 id="Body">Body</h2></div>'
			. '<p>text</p>'
			. '<div class="mw-heading mw-heading2"><h2 id="References">References</h2>'
			. '<span class="mw-editsection">…</span></div><ol class="references"></ol>';
		$out = SubpagesSection::inject(
			$html,
			'X',
			[ 'X/Child' ],
			'Subpages',
			'References',
			[],
			[ self::class, 'urlFor' ]
		);
		$this->assertLessThan( strpos( $out, 'id="References"' ), strpos( $out, 'id="Subpages"' ) );
		$this->assertStringContainsString( '>Child</a>', $out );
	}

	public function testInjectionAppendsWhenThereIsNoReferencesHeading(): void {
		$html = '<div class="mw-heading mw-heading2"><h2 id="Body">Body</h2></div>';
		$out = SubpagesSection::inject(
			$html,
			'X',
			[ 'X/Child' ],
			'Subpages',
			'References',
			[],
			[ self::class, 'urlFor' ]
		);
		$this->assertStringStartsWith( $html, $out );
		$this->assertStringContainsString( 'id="Subpages"', $out );
	}

	public function testHeadingIdsAreMadeUnique(): void {
		$html = '<div class="mw-heading mw-heading2"><h2 id="Subpages">Subpages</h2></div>';
		$out = SubpagesSection::inject(
			$html,
			'X',
			[ 'X/Child' ],
			'Subpages',
			'References',
			[],
			[ self::class, 'urlFor' ]
		);
		$this->assertStringContainsString( 'id="Subpages_2"', $out );
	}

	public function testTheReferencesLabelIsMatchedNotItsId(): void {
		$html = '<div class="mw-heading mw-heading2"><h2 id="Notes">References</h2></div>';
		$this->assertSame(
			0,
			SubpagesSection::referencesPosition( $html, 'References' )
		);
	}

}
