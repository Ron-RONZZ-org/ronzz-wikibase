<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Tests\Unit\Spec;

use EmbeddableContent\Spec\SourceTextRoute;
use PHPUnit\Framework\TestCase;

/**
 * @covers \EmbeddableContent\Spec\SourceTextRoute
 * @license GPL-2.0-or-later
 */
final class SourceTextRouteTest extends TestCase {

	public function testFileRouteKeepsItsTargetAndSuffix(): void {
		$plain = SourceTextRoute::parse( 'File:X.pdf' );
		$this->assertSame( SourceTextRoute::KIND_FILE, $plain['kind'] );
		$this->assertSame( 'File:X.pdf', $plain['target'] );
		$this->assertNull( $plain['suffix']['kind'] );
		$this->assertNull( $plain['suffix']['error'] );

		$ranged = SourceTextRoute::parse( 'File:X.pdf/page/3-5' );
		$this->assertSame( SourceTextRoute::KIND_FILE, $ranged['kind'] );
		$this->assertSame( 'File:X.pdf', $ranged['target'] );
		$this->assertSame( 'page', $ranged['suffix']['kind'] );
		$this->assertSame( 3, $ranged['suffix']['from'] );
		$this->assertSame( 5, $ranged['suffix']['to'] );
	}

	public function testItemRouteAddressesTheItemIdAndKeepsTheRangeSuffix(): void {
		$plain = SourceTextRoute::parse( 'item/Q5228' );
		$this->assertSame( SourceTextRoute::KIND_ITEM, $plain['kind'] );
		$this->assertSame( 'Q5228', $plain['target'] );
		$this->assertNull( $plain['suffix']['kind'] );
		$this->assertNull( $plain['suffix']['error'] );

		$page = SourceTextRoute::parse( 'item/Q5228/page/2' );
		$this->assertSame( 'Q5228', $page['target'] );
		$this->assertSame( 'page', $page['suffix']['kind'] );
		$this->assertSame( 2, $page['suffix']['from'] );

		$section = SourceTextRoute::parse( 'item/Q5228/section/3-4' );
		$this->assertSame( 'Q5228', $section['target'] );
		$this->assertSame( 'section', $section['suffix']['kind'] );
		$this->assertSame( 3, $section['suffix']['from'] );
		$this->assertSame( 4, $section['suffix']['to'] );
	}

	public function testItemRouteSurfacesTheSuffixErrors(): void {
		$both = SourceTextRoute::parse( 'item/Q5228/page/2/section/3' );
		$this->assertSame( SourceTextRoute::KIND_ITEM, $both['kind'] );
		$this->assertSame( 'Q5228', $both['target'] );
		$this->assertSame( 'both', $both['suffix']['error'] );

		$number = SourceTextRoute::parse( 'item/Q5228/section/abc' );
		$this->assertSame( 'Q5228', $number['target'] );
		$this->assertSame( 'number', $number['suffix']['error'] );
		$this->assertSame( 'section', $number['suffix']['failedKind'] );
	}

	public function testItemRouteWithAnEmptyTargetKeepsTheEmptyTargetForTheCaller(): void {
		$empty = SourceTextRoute::parse( 'item/' );
		$this->assertSame( SourceTextRoute::KIND_ITEM, $empty['kind'] );
		$this->assertSame( '', $empty['target'] );
	}

	public function testIsItemRouteOnlyMatchesTheItemPrefix(): void {
		$this->assertTrue( SourceTextRoute::isItemRoute( 'item/Q5228' ) );
		$this->assertTrue( SourceTextRoute::isItemRoute( 'ITEM/Q5228/page/2' ) );
		$this->assertFalse( SourceTextRoute::isItemRoute( 'File:X.pdf' ) );
		$this->assertFalse( SourceTextRoute::isItemRoute( 'item' ) );
		$this->assertFalse( SourceTextRoute::isItemRoute( '' ) );
	}

	public function testItemMediaRoutesAddressTheManifestAndOneMediaId(): void {
		$manifest = SourceTextRoute::parseItemMedia( 'item/Q5228/media' );
		$this->assertSame( SourceTextRoute::KIND_ITEM_MEDIA_MANIFEST, $manifest['kind'] );
		$this->assertSame( 'Q5228', $manifest['target'] );
		$this->assertSame( '', $manifest['mediaId'] );

		$slash = SourceTextRoute::parseItemMedia( 'item/Q5228/media/' );
		$this->assertSame( SourceTextRoute::KIND_ITEM_MEDIA_MANIFEST, $slash['kind'] );

		$file = SourceTextRoute::parseItemMedia( 'item/Q5228/media/fig-3-2' );
		$this->assertSame( SourceTextRoute::KIND_ITEM_MEDIA_FILE, $file['kind'] );
		$this->assertSame( 'Q5228', $file['target'] );
		$this->assertSame( 'fig-3-2', $file['mediaId'] );

		$trailing = SourceTextRoute::parseItemMedia( 'item/Q5228/media/fig-3-2/' );
		$this->assertSame( 'fig-3-2', $trailing['mediaId'] );
	}

	public function testFileMediaRouteAddressesTheOriginalFileBytes(): void {
		$plain = SourceTextRoute::parseFileMedia( 'File:X.jpg/media' );
		$this->assertSame( SourceTextRoute::KIND_FILE_MEDIA, $plain['kind'] );
		$this->assertSame( 'File:X.jpg', $plain['target'] );

		$slash = SourceTextRoute::parseFileMedia( 'File:X.jpg/media/' );
		$this->assertSame( 'File:X.jpg', $slash['target'] );

		$nested = SourceTextRoute::parseFileMedia( 'File:A (Book)/media' );
		$this->assertSame( 'File:A (Book)', $nested['target'] );

		$this->assertNull( SourceTextRoute::parseFileMedia( 'File:X.jpg' ) );
		$this->assertNull( SourceTextRoute::parseFileMedia( 'File:X.jpg/page/2' ) );
		$this->assertNull( SourceTextRoute::parseFileMedia( 'item/Q5228/media' ) );
		$this->assertNull( SourceTextRoute::parseFileMedia( 'File:/media' ) );
		$this->assertNull( SourceTextRoute::parseFileMedia( '' ) );
	}

	public function testNonMediaRoutesAreLeftToTheTextParser(): void {
		$this->assertNull( SourceTextRoute::parseItemMedia( 'item/Q5228' ) );
		$this->assertNull( SourceTextRoute::parseItemMedia( 'item/Q5228/page/2' ) );
		$this->assertNull( SourceTextRoute::parseItemMedia( 'item/Q5228/section/2' ) );
		$this->assertNull( SourceTextRoute::parseItemMedia( 'item/Q5228/mediax/1' ) );
		$this->assertNull( SourceTextRoute::parseItemMedia( 'File:X.pdf' ) );
		$this->assertNull( SourceTextRoute::parseItemMedia( 'item//media/' ) );
		$this->assertNull( SourceTextRoute::parseItemMedia( '' ) );
	}
}
