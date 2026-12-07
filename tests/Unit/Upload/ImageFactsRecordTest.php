<?php

declare( strict_types = 1 );

namespace Tests\Unit\Upload;

use EmbeddableContent\EmbeddableContentConfig;
use EmbeddableContent\Upload\ImageFactsRecord;
use PHPUnit\Framework\TestCase;
use Wikibase\DataModel\Entity\EntityIdValue;
use Wikibase\DataModel\Entity\Item;
use Wikibase\DataModel\Entity\ItemId;
use Wikibase\DataModel\Entity\NumericPropertyId;
use Wikibase\DataModel\Snak\PropertyValueSnak;
use Wikibase\DataModel\Statement\Statement;

// The composer data-model release predates NumericPropertyId (the MediaWiki
// 1.46 Wikibase extension has it); alias it for the pure-PHP unit run.
if ( !class_exists( \Wikibase\DataModel\Entity\NumericPropertyId::class ) ) {
	class_alias( \Wikibase\DataModel\Entity\PropertyId::class, \Wikibase\DataModel\Entity\NumericPropertyId::class );
}

/**
 * @covers \EmbeddableContent\Upload\ImageFactsRecord
 * @license GPL-2.0-or-later
 */
final class ImageFactsRecordTest extends TestCase {

	private function config( bool $withDescribes = true ): EmbeddableContentConfig {
		$data = [
			'instanceOf' => 'P1',
			'classes' => [ 'quotation' => 'Q2', 'code' => 'Q3', 'math' => 'Q4' ],
			'payloadProperties' => [ 'quotation' => 'P2', 'code' => 'P3', 'math' => 'P4' ],
			'programmingLanguage' => 'P5',
			'fallbackLanguages' => [ 'en' ],
			'provenance' => [
				'attributedTo' => 'P31',
				'source' => 'P32',
				'sourceUrl' => 'P33',
				'date' => 'P34',
			],
			'imageProperties' => [
				'image' => 'P10',
				'license' => 'P11',
				'imageAuthor' => 'P12',
				'imageSource' => 'P13',
				'imageLicenseInfo' => 'P14',
			],
		];
		if ( $withDescribes ) {
			$data['describes'] = 'P921';
		}
		return new EmbeddableContentConfig( $data );
	}

	private function itemWithDescribes( string ...$ids ): Item {
		$item = new Item( new ItemId( 'Q1' ) );
		foreach ( $ids as $id ) {
			$item->getStatements()->addStatement( new Statement(
				new PropertyValueSnak(
					new NumericPropertyId( 'P921' ),
					new EntityIdValue( new ItemId( $id ) )
				)
			) );
		}
		return $item;
	}

	public function testDescribesIsReadFromTheItem(): void {
		$record = ImageFactsRecord::fromItem( $this->config(), $this->itemWithDescribes( 'Q42' ) );
		$this->assertSame( 'Q42', $record['describes'] );
	}

	public function testDescribesIsMultiValue(): void {
		$record = ImageFactsRecord::fromItem(
			$this->config(),
			$this->itemWithDescribes( 'Q42', 'Q43' )
		);
		$this->assertSame( 'Q42, Q43', $record['describes'] );
	}

	public function testMissingDescribesConfigYieldsAnEmptyString(): void {
		$record = ImageFactsRecord::fromItem(
			$this->config( false ),
			$this->itemWithDescribes( 'Q42' )
		);
		$this->assertSame( '', $record['describes'] );
	}
}
