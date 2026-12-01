<?php

declare( strict_types = 1 );

namespace Tests\Unit;

use EmbeddableContent\Media\FileEntity;
use PHPUnit\Framework\TestCase;
use Wikibase\DataModel\Entity\Item;

/**
 * File-entity detection: the `wikibase` sitelink's File: namespace is the
 * authoritative one-item-per-file identity.
 *
 * @license GPL-2.0-or-later
 */
class FileEntityTest extends TestCase {

	public function testFileSitelinkIsRecognized(): void {
		$this->assertTrue( FileEntity::isFileSitelink( 'File:Logic.png' ) );
		$this->assertTrue( FileEntity::isFileSitelink( 'file:Logic.png' ) );
	}

	public function testMainNamespaceSitelinkIsNotAFile(): void {
		$this->assertFalse( FileEntity::isFileSitelink( 'Logic' ) );
		$this->assertFalse( FileEntity::isFileSitelink( 'Person:Q42' ) );
	}

	public function testNullSitelinkIsNotAFile(): void {
		$this->assertFalse( FileEntity::isFileSitelink( null ) );
	}

	public function testItemSitelinkedToAFilePageIsAFileItem(): void {
		$item = new Item();
		$item->setLabel( 'en', 'Logic (File)' );
		$item->getSiteLinkList()->setNewSiteLink( 'wikibase', 'File:Logic.png' );
		$this->assertTrue( FileEntity::isFileItem( $item ) );
	}

	public function testItemSitelinkedToAnArticleIsNotAFileItem(): void {
		$item = new Item();
		$item->setLabel( 'en', 'Logic' );
		$item->getSiteLinkList()->setNewSiteLink( 'wikibase', 'Logic' );
		$this->assertFalse( FileEntity::isFileItem( $item ) );
	}

	public function testUnsitelinkedItemIsNotAFileItem(): void {
		$this->assertFalse( FileEntity::isFileItem( new Item() ) );
	}

}
