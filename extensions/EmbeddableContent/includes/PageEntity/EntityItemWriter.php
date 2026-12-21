<?php

declare( strict_types = 1 );

namespace EmbeddableContent\PageEntity;

use DataValues\QuantityValue;
use DataValues\StringValue;
use DataValues\TimeValue;
use EmbeddableContent\EmbeddableContentConfig;
use EmbeddableContent\Flow\StatementGuidAssigner;
use EmbeddableContent\PropertyIdFactory;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use Wikibase\DataModel\Entity\EntityIdValue;
use Wikibase\DataModel\Entity\Item;
use Wikibase\DataModel\Entity\ItemId;
use Wikibase\DataModel\Entity\NumericPropertyId;
use Wikibase\DataModel\Services\Statement\GuidGenerator;
use Wikibase\DataModel\Snak\PropertyValueSnak;
use Wikibase\DataModel\Statement\Statement;
use Wikibase\Repo\WikibaseRepo;

/**
 * Generic sitelinked-item writer for a PageEntityKind: identity (label,
 * description, sitelink, instance of), statement application from field
 * specs, GUIDs and persistence. Shared by the Animation, GeoGebra and LEGO
 * flows.
 *
 * @license GPL-2.0-or-later
 */
final class EntityItemWriter {

	private const SITE_ID = 'wikibase';

	public function __construct( private readonly EmbeddableContentConfig $config ) {
	}

	public function itemIdForTitle( Title $title ): ?string {
		try {
			$id = WikibaseRepo::getStore()->newSiteLinkStore()
				->getItemIdForLink( self::SITE_ID, $title->getPrefixedText() );
		} catch ( \Throwable $e ) {
			return null;
		}
		return $id?->getSerialization();
	}

	public function loadItem( string $itemId ): ?Item {
		if ( preg_match( '/^Q[1-9]\d*$/', $itemId ) !== 1 ) {
			return null;
		}
		try {
			$entity = WikibaseRepo::getEntityLookup()->getEntity( new ItemId( $itemId ) );
		} catch ( \Throwable $e ) {
			return null;
		}
		return $entity instanceof Item ? $entity : null;
	}

	/**
	 * @param array<string,mixed> $record
	 * @param callable|null $mutate optional fn(Item $item, bool $creating): void
	 * @return string|null the item id, or null when the kind has no class
	 */
	public function createOrReuse(
		PageEntityKind $kind,
		Title $title,
		array $record,
		string $summary,
		User $user,
		?callable $mutate = null,
		?string $labelOverride = null
	): ?string {
		if ( $kind->classId() === '' ) {
			return null;
		}
		$existing = $this->itemIdForTitle( $title );
		if ( $existing !== null ) {
			if ( $record !== [] || $labelOverride !== null || $mutate !== null ) {
				$this->updateFacts( $kind, $existing, $record, $summary, $user, [], $mutate, $labelOverride );
			}
			return $existing;
		}
		$item = new Item();
		$label = $labelOverride !== null ? trim( $labelOverride ) : $kind->labelFor( $title );
		if ( $label !== '' ) {
			$item->setLabel( 'en', mb_substr( $label, 0, 250 ) );
		}
		$description = trim( (string)( $record['description'] ?? '' ) );
		if ( $description === '' ) {
			$description = (string)( $kind->descriptionFromContent( (string)( $record['content'] ?? '' ) ) ?? '' );
		}
		if ( $description !== '' ) {
			$item->setDescription( 'en', mb_substr( $description, 0, 2000 ) );
		}
		$item->getSiteLinkList()->setNewSiteLink( self::SITE_ID, $title->getPrefixedText() );
		WikibaseRepo::getEntityStore()->saveEntity( $item, $summary, $user, EDIT_NEW );

		$this->addValue( $item, $this->config->instanceOfPropertyId(), new EntityIdValue( new ItemId( $kind->classId() ) ) );
		$this->applyFields( $item, $kind, $record, false, [] );
		if ( $mutate !== null ) {
			$mutate( $item, true );
		}
		StatementGuidAssigner::ensureGuids( $item, new GuidGenerator() );
		WikibaseRepo::getEntityStore()->saveEntity( $item, $summary, $user, EDIT_UPDATE );
		WikibaseRepo::getStore()->newSiteLinkStore()->saveLinksOfItem( $item );
		return $item->getId()?->getSerialization();
	}

	/**
	 * @param array<string,mixed> $record
	 * @param string[] $clearFields
	 * @param callable|null $mutate
	 */
	public function updateFacts(
		PageEntityKind $kind,
		string $itemId,
		array $record,
		string $summary,
		User $user,
		array $clearFields = [],
		?callable $mutate = null,
		?string $labelOverride = null
	): void {
		$item = $this->loadItem( $itemId );
		if ( $item === null ) {
			throw new \RuntimeException( "item {$itemId} not found" );
		}
		if ( $labelOverride !== null && trim( $labelOverride ) !== '' ) {
			$item->setLabel( 'en', mb_substr( trim( $labelOverride ), 0, 250 ) );
		}
		$description = trim( (string)( $record['description'] ?? '' ) );
		if ( $description !== '' ) {
			$item->setDescription( 'en', mb_substr( $description, 0, 2000 ) );
		}
		$this->applyFields( $item, $kind, $record, true, $clearFields );
		if ( $mutate !== null ) {
			$mutate( $item, false );
		}
		StatementGuidAssigner::ensureGuids( $item, new GuidGenerator() );
		WikibaseRepo::getEntityStore()->saveEntity( $item, $summary, $user, EDIT_UPDATE );
	}

	/**
	 * Item facts as API/form values (the prefill contract).
	 *
	 * @return array<string,string>
	 */
	public function recordForItem( PageEntityKind $kind, Item $item ): array {
		$out = [
			'description' => (string)( $item->getDescriptions()->toTextArray()['en'] ?? '' ),
		];
		foreach ( $kind->fields() as $field => $spec ) {
			$prop = $spec['property'] ?? null;
			if ( $prop === null || $prop === '' ) {
				continue;
			}
			$type = (string)( $spec['type'] ?? 'string' );
			if ( $type === 'item' ) {
				$out[$field] = $this->firstEntityId( $item, $prop );
			} elseif ( $type === 'items' ) {
				$out[$field] = implode( ', ', $this->entityIds( $item, $prop ) );
			} elseif ( $type === 'quantity' ) {
				$q = $this->firstDataValue( $item, $prop );
				$out[$field] = $q instanceof QuantityValue ? (string)(int)$q->getAmount()->getValue() : '';
			} elseif ( $type === 'year' ) {
				$t = $this->firstDataValue( $item, $prop );
				$out[$field] = $t instanceof TimeValue ? (string)(int)substr( $t->getTime(), 1, 4 ) : '';
			} else {
				$s = $this->firstDataValue( $item, $prop );
				$out[$field] = $s instanceof StringValue ? (string)$s->getValue() : '';
			}
		}
		return $out;
	}

	/** @param array<string,mixed> $record @param string[] $clearFields */
	private function applyFields( Item $item, PageEntityKind $kind, array $record, bool $replace, array $clearFields ): void {
		$clear = array_fill_keys( $clearFields, true );
		foreach ( $kind->fields() as $field => $spec ) {
			$prop = $spec['property'] ?? null;
			$type = (string)( $spec['type'] ?? 'string' );
			if ( $prop === null || $prop === '' ) {
				continue;
			}
			if ( isset( $clear[$field] ) ) {
				$this->removeStatements( $item, $prop );
				continue;
			}
			if ( !array_key_exists( $field, $record ) ) {
				continue;
			}
			$raw = is_scalar( $record[$field] ) ? trim( (string)$record[$field] ) : '';
			if ( $raw === '' || $type === 'nonstatement' || $type === 'description' || $type === 'html' || $type === 'access' ) {
				continue;
			}
			$values = $this->buildValues( $spec, $raw );
			if ( $values === [] ) {
				continue;
			}
			if ( $replace ) {
				$this->removeStatements( $item, $prop );
			}
			foreach ( $values as $value ) {
				$this->addValue( $item, $prop, $value );
			}
		}
	}

	/** @param array<string,mixed> $spec @return array<int,mixed> */
	private function buildValues( array $spec, string $raw ): array {
		$type = (string)( $spec['type'] ?? 'string' );
		$limit = (int)( $spec['maxLength'] ?? 500 );
		switch ( $type ) {
			case 'item':
				$id = strtoupper( $raw );
				return preg_match( '/^Q[1-9]\d*$/', $id ) === 1 ? [ new EntityIdValue( new ItemId( $id ) ) ] : [];
			case 'items':
				$out = [];
				foreach ( preg_split( '/[,;]/', $raw ) ?: [] as $token ) {
					$id = strtoupper( trim( $token ) );
					if ( preg_match( '/^Q[1-9]\d*$/', $id ) === 1 ) {
						$out[] = new EntityIdValue( new ItemId( $id ) );
					}
				}
				return $out;
			case 'quantity':
				return ctype_digit( $raw ) ? [ QuantityValue::newFromNumber( (int)$raw ) ] : [];
			case 'year':
				if ( preg_match( '/^\d{4}$/', $raw ) !== 1 ) {
					return [];
				}
				return [ new TimeValue(
					sprintf( '+%04d-00-00T00:00:00Z', (int)$raw ),
					0, 0, 0, TimeValue::PRECISION_YEAR,
					'http://www.wikidata.org/entity/Q1985727'
				) ];
			default:
				return [ new StringValue( mb_substr( $raw, 0, $limit ) ) ];
		}
	}

	private function addValue( Item $item, string $propertyId, $value ): void {
		$item->getStatements()->addStatement( new Statement(
			new PropertyValueSnak( new NumericPropertyId( $propertyId ), $value ),
			null,
			null,
			null
		) );
	}

	private function removeStatements( Item $item, string $propertyId ): void {
		try {
			$id = PropertyIdFactory::create( $propertyId );
		} catch ( \Throwable $e ) {
			return;
		}
		foreach ( $item->getStatements()->getByPropertyId( $id ) as $statement ) {
			$guid = $statement->getGuid();
			if ( $guid !== null ) {
				$item->getStatements()->removeStatementsWithGuid( $guid );
			}
		}
	}

	private function firstDataValue( Item $item, string $propertyId ) {
		try {
			$id = PropertyIdFactory::create( $propertyId );
		} catch ( \Throwable $e ) {
			return null;
		}
		foreach ( $item->getStatements()->getByPropertyId( $id ) as $statement ) {
			$snak = $statement->getMainSnak();
			if ( $snak instanceof PropertyValueSnak ) {
				return $snak->getDataValue();
			}
		}
		return null;
	}

	/** @return string[] */
	private function entityIds( Item $item, string $propertyId ): array {
		try {
			$id = PropertyIdFactory::create( $propertyId );
		} catch ( \Throwable $e ) {
			return [];
		}
		$ids = [];
		foreach ( $item->getStatements()->getByPropertyId( $id ) as $statement ) {
			$snak = $statement->getMainSnak();
			$value = $snak instanceof PropertyValueSnak ? $snak->getDataValue() : null;
			if ( $value instanceof EntityIdValue ) {
				$ids[] = $value->getEntityId()->getSerialization();
			}
		}
		return array_values( array_unique( $ids ) );
	}

	private function firstEntityId( Item $item, string $propertyId ): string {
		return $this->entityIds( $item, $propertyId )[0] ?? '';
	}

}
