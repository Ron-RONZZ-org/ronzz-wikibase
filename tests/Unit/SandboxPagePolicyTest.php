<?php

declare( strict_types = 1 );

namespace Tests\Unit;

use EmbeddableContent\Spec\SandboxPagePolicy;
use PHPUnit\Framework\TestCase;
use Wikibase\DataModel\Entity\Item;
use Wikibase\DataModel\Entity\ItemId;

/**
 * The sandbox housekeeping rules: the prefix match, the age test, and the
 * item-belongs-to-page guard.
 *
 * @license GPL-2.0-or-later
 */
class SandboxPagePolicyTest extends TestCase {

	private const PREFIXES = [
		2 => 'RonzzWikiCowriterAI/Sandbox',
		2022 => 'Sandbox',
		2020 => 'Sandbox',
	];

	private function itemWithSitelink( string $pageName ): Item {
		$item = new Item( new ItemId( 'Q1' ) );
		$item->getSiteLinkList()->setNewSiteLink( 'wikibase', $pageName );
		return $item;
	}

	public function testPrefixAndSubpagesMatch(): void {
		$this->assertTrue( SandboxPagePolicy::inSandbox( 2022, 'Sandbox', self::PREFIXES ) );
		$this->assertTrue( SandboxPagePolicy::inSandbox( 2022, 'Sandbox/LayoutTest', self::PREFIXES ) );
		$this->assertTrue(
			SandboxPagePolicy::inSandbox( 2, 'RonzzWikiCowriterAI/Sandbox/GeoGebra', self::PREFIXES )
		);
	}

	public function testUnderscoreSpellingIsEquivalent(): void {
		// The DB stores a title with underscores; a sitelink uses spaces.
		$item = $this->itemWithSitelink( 'GeoGebra:Sandbox/Layout Test' );
		$this->assertTrue(
			SandboxPagePolicy::itemBelongsToPage( $item, 'GeoGebra:Sandbox/Layout_Test' )
		);
	}

	public function testLookalikeTitleAndOtherNamespaceDoNotMatch(): void {
		$this->assertFalse( SandboxPagePolicy::inSandbox( 2022, 'SandboxFoo', self::PREFIXES ) );
		$this->assertFalse( SandboxPagePolicy::inSandbox( 2022, 'Other', self::PREFIXES ) );
		$this->assertFalse( SandboxPagePolicy::inSandbox( 0, 'Sandbox', self::PREFIXES ) );
	}

	public function testAgeBoundary(): void {
		$now = 1_000_000;
		$week = 7 * 24 * 60 * 60;
		$this->assertTrue( SandboxPagePolicy::isExpired( $now - $week, $now, $week ) );
		$this->assertFalse( SandboxPagePolicy::isExpired( $now - $week + 1, $now, $week ) );
	}

	public function testItemBelongsToTheSitelinkedPage(): void {
		$item = $this->itemWithSitelink( 'GeoGebra:Sandbox/LayoutTest' );
		$this->assertTrue(
			SandboxPagePolicy::itemBelongsToPage( $item, 'GeoGebra:Sandbox/LayoutTest' )
		);
		$this->assertFalse(
			SandboxPagePolicy::itemBelongsToPage( $item, 'GeoGebra:TaylorExpansion' )
		);
	}

	public function testAnItemWithoutTheLocalSitelinkIsNotOurs(): void {
		$item = new Item( new ItemId( 'Q1' ) );
		$this->assertFalse(
			SandboxPagePolicy::itemBelongsToPage( $item, 'GeoGebra:Sandbox/LayoutTest' )
		);
		$item->getSiteLinkList()->setNewSiteLink( 'other', 'GeoGebra:Sandbox/LayoutTest' );
		$this->assertFalse(
			SandboxPagePolicy::itemBelongsToPage( $item, 'GeoGebra:Sandbox/LayoutTest' )
		);
	}

	public function testAnItemWithAnotherSitelinkIsNotOurs(): void {
		$item = $this->itemWithSitelink( 'GeoGebra:Sandbox/LayoutTest' );
		$item->getSiteLinkList()->setNewSiteLink( 'other', 'Elsewhere' );
		$this->assertFalse(
			SandboxPagePolicy::itemBelongsToPage( $item, 'GeoGebra:Sandbox/LayoutTest' )
		);
	}

}
