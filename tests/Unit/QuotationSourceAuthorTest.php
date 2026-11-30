<?php

declare( strict_types = 1 );

namespace Tests\Unit;

use EmbeddableContent\Spec\QuotationSourceAuthor;
use PHPUnit\Framework\TestCase;
use Wikibase\DataModel\Entity\EntityDocument;
use Wikibase\DataModel\Entity\EntityId;
use Wikibase\DataModel\Entity\EntityIdValue;
use Wikibase\DataModel\Entity\Item;
use Wikibase\DataModel\Entity\ItemId;
use Wikibase\DataModel\Entity\PropertyId;
use Wikibase\DataModel\Services\Lookup\EntityLookup;
use Wikibase\DataModel\Snak\PropertyValueSnak;

/**
 * AddQuotation author inheritance: the union of every selected source's
 * authors is inherited (one `attributed to` statement per author).
 *
 * @license GPL-2.0-or-later
 */
class QuotationSourceAuthorTest extends TestCase {

	private const AUTHOR_PROPERTY = 'P6';

	private function sourceItem( string $sourceId, array $authorIds ): Item {
		$item = new Item( new ItemId( $sourceId ) );
		foreach ( $authorIds as $authorId ) {
			$item->getStatements()->addNewStatement(
				new PropertyValueSnak(
					new PropertyId( self::AUTHOR_PROPERTY ),
					new EntityIdValue( new ItemId( $authorId ) )
				)
			);
		}
		return $item;
	}

	/** @param Item[] $items */
	private function lookupFor( array $items ): EntityLookup {
		$byId = [];
		foreach ( $items as $item ) {
			$byId[$item->getId()->getSerialization()] = $item;
		}
		return new class( $byId ) implements EntityLookup {
			/** @param array<string,EntityDocument> $byId */
			public function __construct( private array $byId ) {
			}

			public function getEntity( EntityId $entityId ): ?EntityDocument {
				return $this->byId[$entityId->getSerialization()] ?? null;
			}

			public function hasEntity( EntityId $entityId ): bool {
				return isset( $this->byId[$entityId->getSerialization()] );
			}
		};
	}

	private function record( array $overrides = [] ): array {
		return $overrides + [ 'source' => 'Q10' ];
	}

	public function testEveryAuthorOfOneSourceIsInherited(): void {
		$record = $this->record();
		$error = QuotationSourceAuthor::inherit(
			$record,
			$this->lookupFor( [ $this->sourceItem( 'Q10', [ 'Q6', 'Q7' ] ) ] ),
			self::AUTHOR_PROPERTY
		);
		$this->assertNull( $error );
		$this->assertSame( 'Q6, Q7', $record['attributedTo'] );
	}

	public function testAuthorsOfEverySourceAreUnioned(): void {
		$record = $this->record( [ 'source' => 'Q10, Q11;q12' ] );
		$error = QuotationSourceAuthor::inherit(
			$record,
			$this->lookupFor( [
				$this->sourceItem( 'Q10', [ 'Q6', 'Q7' ] ),
				$this->sourceItem( 'Q11', [ 'Q7', 'Q8' ] ),
				$this->sourceItem( 'Q12', [ 'Q9' ] ),
			] ),
			self::AUTHOR_PROPERTY
		);
		$this->assertNull( $error );
		// Deduplicated, order-preserving.
		$this->assertSame( 'Q6, Q7, Q8, Q9', $record['attributedTo'] );
	}

	public function testSourceWithoutAuthorLeavesTheAuthorBlank(): void {
		$record = $this->record();
		$error = QuotationSourceAuthor::inherit(
			$record,
			$this->lookupFor( [ $this->sourceItem( 'Q10', [] ) ] ),
			self::AUTHOR_PROPERTY
		);
		$this->assertNull( $error );
		$this->assertArrayNotHasKey( 'attributedTo', $record );
	}

	public function testExplicitAuthorWins(): void {
		$record = [ 'source' => 'Q10', 'attributedTo' => 'Q7' ];
		$error = QuotationSourceAuthor::inherit(
			$record,
			$this->lookupFor( [ $this->sourceItem( 'Q10', [ 'Q6' ] ) ] ),
			self::AUTHOR_PROPERTY
		);
		$this->assertNull( $error );
		$this->assertSame( 'Q7', $record['attributedTo'] );
	}

	public function testMissingSourceIsNonFatalAndTheOthersStillContribute(): void {
		$record = $this->record( [ 'source' => 'Q99, Q10' ] );
		$warnings = [];
		$error = QuotationSourceAuthor::inherit(
			$record,
			$this->lookupFor( [ $this->sourceItem( 'Q10', [ 'Q6' ] ) ] ),
			self::AUTHOR_PROPERTY,
			static function ( string $source, string $warning ) use ( &$warnings ): void {
				$warnings[] = [ $source, $warning ];
			}
		);
		$this->assertNull( $error );
		$this->assertSame( 'Q6', $record['attributedTo'] );
	}

}
