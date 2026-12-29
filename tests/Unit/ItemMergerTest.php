<?php

declare( strict_types = 1 );

namespace Tests\Unit;

use DataValues\StringValue;
use EmbeddableContent\Spec\ItemMerger;
use PHPUnit\Framework\TestCase;
use Wikibase\DataModel\Entity\Item;
use Wikibase\DataModel\Entity\ItemId;
use Wikibase\DataModel\Entity\PropertyId;
use Wikibase\DataModel\Reference;
use Wikibase\DataModel\ReferenceList;
use Wikibase\DataModel\Services\Statement\GuidGenerator;
use Wikibase\DataModel\Snak\PropertyValueSnak;
use Wikibase\DataModel\Snak\SnakList;
use Wikibase\DataModel\Statement\Statement;

/**
 * The item merge used by the main-namespace move-over sync: target wins on
 * conflicts, source statements are copied with fresh target GUIDs, terms and
 * sitelinks only fill gaps.
 *
 * @license GPL-2.0-or-later
 */
class ItemMergerTest extends TestCase {

	private function item( string $id ): Item {
		return new Item( new ItemId( $id ) );
	}

	private function snak( string $property, string $value ): PropertyValueSnak {
		return new PropertyValueSnak( new PropertyId( $property ), new StringValue( $value ) );
	}

	public function testCopiesStatementsWithFreshTargetGuidsPreservingQualifiersReferencesAndRank(): void {
		$target = $this->item( 'Q1' );
		$source = $this->item( 'Q2' );

		$statement = new Statement(
			$this->snak( 'P1', 'value' ),
			new SnakList( [ $this->snak( 'P2', 'qualifier' ) ] ),
			new ReferenceList( [ new Reference( new SnakList( [ $this->snak( 'P3', 'ref' ) ] ) ) ] ),
			'Q2$SOURCE-GUID'
		);
		$statement->setRank( Statement::RANK_PREFERRED );
		$source->getStatements()->addStatement( $statement );

		$counts = ItemMerger::merge( $target, $source, new GuidGenerator() );

		$this->assertSame( 1, $counts['statements'] );
		$this->assertCount( 1, $target->getStatements() );
		$copied = iterator_to_array( $target->getStatements() )[0];
		$this->assertNotSame( 'Q2$SOURCE-GUID', $copied->getGuid() );
		$this->assertStringStartsWith( 'Q1$', $copied->getGuid() );
		$this->assertSame( Statement::RANK_PREFERRED, $copied->getRank() );
		$this->assertTrue( $copied->getMainSnak()->equals( $statement->getMainSnak() ) );
		$this->assertTrue( $copied->getQualifiers()->equals( $statement->getQualifiers() ) );
		$this->assertTrue( $copied->getReferences()->equals( $statement->getReferences() ) );
	}

	public function testSkipsExactDuplicateStatement(): void {
		$target = $this->item( 'Q1' );
		$source = $this->item( 'Q2' );
		$target->getStatements()->addStatement(
			new Statement( $this->snak( 'P1', 'same' ), null, null, 'Q1$TARGET-GUID' )
		);
		$source->getStatements()->addStatement(
			new Statement( $this->snak( 'P1', 'same' ), null, null, 'Q2$SOURCE-GUID' )
		);

		$counts = ItemMerger::merge( $target, $source, new GuidGenerator() );

		$this->assertSame( 0, $counts['statements'] );
		$this->assertCount( 1, $target->getStatements() );
		$kept = iterator_to_array( $target->getStatements() )[0];
		$this->assertSame( 'Q1$TARGET-GUID', $kept->getGuid() );
	}

	public function testCopiesOnlyMissingLabelsDescriptionsAndUnionsAliases(): void {
		$target = $this->item( 'Q1' );
		$target->setLabel( 'en', 'Fluid' );
		$target->setDescription( 'en', 'target description' );
		$target->setAliases( 'en', [ 'Target alias' ] );
		$source = $this->item( 'Q2' );
		$source->setLabel( 'en', 'Fluid mechanics' );
		$source->setLabel( 'fr', 'Mécanique des fluides' );
		$source->setDescription( 'en', 'source description' );
		$source->setDescription( 'eo', 'fonto' );
		$source->setAliases( 'en', [ 'Fluid mechanics', 'Target alias' ] );
		$source->setAliases( 'fr', [ 'Mécanique' ] );

		$counts = ItemMerger::merge( $target, $source, new GuidGenerator() );

		$this->assertSame( 'Fluid', $target->getLabels()->getByLanguage( 'en' )->getText() );
		$this->assertSame( 'Mécanique des fluides', $target->getLabels()->getByLanguage( 'fr' )->getText() );
		$this->assertSame( 'target description', $target->getDescriptions()->getByLanguage( 'en' )->getText() );
		$this->assertSame( 'fonto', $target->getDescriptions()->getByLanguage( 'eo' )->getText() );
		$this->assertSame(
			[ 'Target alias', 'Fluid mechanics' ],
			$target->getAliasGroups()->getByLanguage( 'en' )->getAliases()
		);
		$this->assertSame(
			[ 'Mécanique' ],
			$target->getAliasGroups()->getByLanguage( 'fr' )->getAliases()
		);
		$this->assertSame( 1, $counts['labels'] );
		$this->assertSame( 1, $counts['descriptions'] );
		$this->assertSame( 2, $counts['aliases'] );
	}

	public function testCopiesNonLocalSitelinksOnlyWhenTargetLacksTheSite(): void {
		$target = $this->item( 'Q1' );
		$target->getSiteLinkList()->setNewSiteLink( 'wikibase', 'Fluid' );
		$target->getSiteLinkList()->setNewSiteLink( 'commons', 'Target item' );
		$source = $this->item( 'Q2' );
		$source->getSiteLinkList()->setNewSiteLink( 'wikibase', 'Fluid mechanics' );
		$source->getSiteLinkList()->setNewSiteLink( 'commons', 'Source item' );
		$source->getSiteLinkList()->setNewSiteLink( 'other', 'Elsewhere' );

		$counts = ItemMerger::merge( $target, $source, new GuidGenerator() );

		$this->assertSame( 'Fluid', $target->getSiteLinkList()->getBySiteId( 'wikibase' )->getPageName() );
		$this->assertSame( 'Target item', $target->getSiteLinkList()->getBySiteId( 'commons' )->getPageName() );
		$this->assertSame( 'Elsewhere', $target->getSiteLinkList()->getBySiteId( 'other' )->getPageName() );
		$this->assertFalse( $target->getSiteLinkList()->hasLinkWithSiteId( 'wikibase' )
			&& $target->getSiteLinkList()->getBySiteId( 'wikibase' )->getPageName() === 'Fluid mechanics' );
		$this->assertSame( 1, $counts['sitelinks'] );
	}

	public function testThrowsWhenTargetHasNoId(): void {
		$target = new Item();
		$source = $this->item( 'Q2' );

		$this->expectException( \LogicException::class );
		ItemMerger::merge( $target, $source, new GuidGenerator() );
	}

}
