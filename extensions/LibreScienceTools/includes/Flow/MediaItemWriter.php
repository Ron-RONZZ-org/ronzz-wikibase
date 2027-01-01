<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Flow;

use DataValues\MonolingualTextValue;
use DataValues\StringValue;
use DataValues\TimeValue;
use LibreScienceTools\LibreScienceToolsConfig;
use LibreScienceTools\PropertyIdFactory;
use LibreScienceTools\Media\MediaNamespace;
use LibreScienceTools\Media\MediaNamespaceRegistry;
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
 * The semantic item of an Animation: page: label, description, animation
 * class, sitelink and the authorship/licence/topic facts.
 *
 * One item per page (the sitelink is the identity, like the image items).
 * The page content lives on the Animation: page; the item holds the
 * queryable facts the credit line, the raw-source comment and the banner
 * read.
 *
 * Create: the item is saved once to obtain its id, then the statements (whose
 * GUIDs need the id) are added and the item is saved again. The writer never
 * touches the page content — the API module / form does that.
 *
 * @license GPL-2.0-or-later
 */
class MediaItemWriter {

	/** Sitelink site id of the local wiki. */
	private const SITE_ID = 'wikibase';

	private LibreScienceToolsConfig $config;

	private MediaNamespaceRegistry $registry;

	public function __construct( LibreScienceToolsConfig $config, MediaNamespaceRegistry $registry ) {
		$this->config = $config;
		$this->registry = $registry;
	}

	/** The sitelinked item of an Animation: page, or null. */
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
	 * Create the sitelinked item (or reuse it) and apply the record's facts.
	 *
	 * @param array<string,mixed> $record AnimationFieldMap fields
	 * @return string|null the item id, or null when the animation class is
	 *  not configured (the page still works; never fatal)
	 */
	public function createOrReuse( Title $title, array $record, string $summary, User $user ): ?string {
		$namespace = $this->registry->forTitle( $title );
		$classId = $namespace?->classId();
		if ( $namespace === null || $classId === null ) {
			return null;
		}
		$existing = $this->itemIdForTitle( $title );
		if ( $existing !== null ) {
			$this->updateFacts( $existing, $record, $summary, $user, [] );
			return $existing;
		}

		$item = new Item();
		$item->setLabel( 'en', $namespace->labelFor( $title->getSubpageText() ) );
		$description = $this->descriptionFor( $namespace, $record );
		if ( $description !== '' ) {
			$item->setDescription( 'en', mb_substr( $description, 0, 2000 ) );
		}
		$item->getSiteLinkList()->setNewSiteLink( self::SITE_ID, $title->getPrefixedText() );
		WikibaseRepo::getEntityStore()->saveEntity( $item, $summary, $user, EDIT_NEW );

		$this->addStatement( $item, $this->config->instanceOfPropertyId(), new EntityIdValue( new ItemId( $classId ) ) );
		$this->applyFacts( $item, $record, false, [] );
		StatementGuidAssigner::ensureGuids( $item, new GuidGenerator() );
		WikibaseRepo::getEntityStore()->saveEntity( $item, $summary, $user, EDIT_UPDATE );
		WikibaseRepo::getStore()->newSiteLinkStore()->saveLinksOfItem( $item );
		return $item->getId()?->getSerialization();
	}

	/**
	 * Replace the provided fact fields and remove the `clear`ed ones.
	 *
	 * @param array<string,mixed> $record
	 * @param string[] $clearFields
	 */
	public function updateFacts(
		string $itemId,
		array $record,
		string $summary,
		User $user,
		array $clearFields = []
	): void {
		$item = $this->loadItem( $itemId );
		if ( $item === null ) {
			throw new \RuntimeException( "animation item {$itemId} not found" );
		}
		// On update only an explicit description replaces the term (a content
		// replace must not silently rewrite it from the document's meta tag).
		$description = trim( (string)( $record['description'] ?? '' ) );
		if ( $description !== '' ) {
			$item->setDescription( 'en', mb_substr( $description, 0, 2000 ) );
		}
		$this->applyFacts( $item, $record, true, $clearFields );
		StatementGuidAssigner::ensureGuids( $item, new GuidGenerator() );
		WikibaseRepo::getEntityStore()->saveEntity( $item, $summary, $user, EDIT_UPDATE );
	}

	/**
	 * The item's facts as form/API values (the prefill contract).
	 *
	 * @return array<string,string>
	 */
	public function recordForItem( Item $item ): array {
		$props = $this->config->imagePropertyIds();
		$provenance = $this->config->provenancePropertyIds();
		return [
			'description' => (string)( $item->getDescriptions()->toTextArray()['en'] ?? '' ),
			'author' => $this->firstString( $item, $this->config->authorNamePropertyId() ),
			'authorEntity' => implode( ', ', $this->entityIds( $item, $provenance['attributedTo'] ?? null ) ),
			'source' => implode( ', ', $this->entityIds( $item, $provenance['source'] ?? null ) ),
			'sourceUrl' => $this->firstString( $item, $provenance['sourceUrl'] ?? null ),
			'year' => (string)( $this->yearOf( $item, $provenance['date'] ?? null ) ?? '' ),
			'license' => (string)( $this->entityIds( $item, $props['license'] ?? null )[0] ?? '' ),
			'licenseInfo' => $this->firstString( $item, $props['imageLicenseInfo'] ?? null ),
			'topic' => implode( ', ', $this->entityIds( $item, $this->config->topicPropertyId() ) ),
			'caption' => (string)( $this->captionsForItem( $item )['en'] ?? ( array_values( $this->captionsForItem( $item ) )[0] ?? '' ) ),
			'captionLang' => array_key_exists( 'en', $this->captionsForItem( $item ) ) ? 'en' : (string)( array_key_first( $this->captionsForItem( $item ) ) ?? '' ),
		];
	}

	/**
	 * The item's caption claims as language => wikitext.
	 *
	 * @return array<string,string>
	 */
	public function captionsForItem( Item $item ): array {
		$propertyId = $this->config->captionPropertyId();
		if ( $propertyId === null ) {
			return [];
		}
		$out = [];
		foreach ( $item->getStatements()->getByPropertyId( PropertyIdFactory::create( $propertyId ) ) as $statement ) {
			$snak = $statement->getMainSnak();
			if ( !$snak instanceof PropertyValueSnak ) {
				continue;
			}
			$value = $snak->getDataValue();
			if ( $value instanceof MonolingualTextValue ) {
				$out[$value->getLanguageCode()] = $value->getText();
			}
		}
		return $out;
	}

	private function removeCaptionLanguage( Item $item, string $propertyId, string $lang ): void {
		foreach ( $item->getStatements()->getByPropertyId( PropertyIdFactory::create( $propertyId ) ) as $statement ) {
			$snak = $statement->getMainSnak();
			$value = $snak instanceof PropertyValueSnak ? $snak->getDataValue() : null;
			if ( $value instanceof MonolingualTextValue && $value->getLanguageCode() === $lang ) {
				$guid = $statement->getGuid();
				if ( $guid !== null ) {
					$item->getStatements()->removeStatementsWithGuid( $guid );
				}
			}
		}
	}

	/**
	 * Whether the item lacks an author or a licence (the banner condition;
	 * source is optional for one's own work).
	 */
	public function missingAuthorship( Item $item ): bool {
		$provenance = $this->config->provenancePropertyIds();
		$hasAuthor = $this->entityIds( $item, $provenance['attributedTo'] ?? null ) !== []
			|| $this->firstString( $item, $this->config->authorNamePropertyId() ) !== '';
		$hasLicense = $this->entityIds( $item, $this->config->imagePropertyIds()['license'] ?? null ) !== [];
		return !$hasAuthor || !$hasLicense;
	}

	/** @param array<string,mixed> $record */
	private function descriptionFor( MediaNamespace $namespace, array $record ): string {
		$description = trim( (string)( $record['description'] ?? '' ) );
		if ( $description !== '' ) {
			return $description;
		}
		return (string)( $namespace->descriptionFor( (string)( $record['content'] ?? '' ) ) ?? '' );
	}

	/**
	 * @param array<string,mixed> $record
	 * @param string[] $clearFields
	 */
	private function applyFacts( Item $item, array $record, bool $replace, array $clearFields ): void {
		$props = $this->config->imagePropertyIds();
		$provenance = $this->config->provenancePropertyIds();
		$captionProp = $this->config->captionPropertyId();
		if ( $captionProp !== null ) {
			foreach ( $clearFields as $clearField ) {
				if ( $clearField === 'caption' ) {
					$this->removeStatements( $item, $captionProp );
				} elseif ( str_starts_with( $clearField, 'caption:' ) ) {
					$this->removeCaptionLanguage( $item, $captionProp, substr( $clearField, 8 ) );
				}
			}
			$caption = (string)( $record['caption'] ?? '' );
			if ( trim( $caption ) !== '' ) {
				$lang = trim( (string)( $record['captionLang'] ?? '' ) ) ?: 'en';
				$this->removeCaptionLanguage( $item, $captionProp, $lang );
				$this->addStatement( $item, $captionProp, new MonolingualTextValue( $lang, $caption ) );
			}
		}
		$facts = [
			'attributedTo' => [
				$provenance['attributedTo'] ?? null,
				array_map(
					static fn ( string $id ): EntityIdValue => new EntityIdValue( new ItemId( $id ) ),
					$this->splitItemIds( (string)( $record['attributedTo'] ?? '' ) )
				),
			],
			'author' => [
				$this->config->authorNamePropertyId(),
				$this->stringValue( (string)( $record['author'] ?? '' ), 250 ),
			],
			'source' => [
				$provenance['source'] ?? null,
				array_map(
					static fn ( string $id ): EntityIdValue => new EntityIdValue( new ItemId( $id ) ),
					$this->splitItemIds( (string)( $record['source'] ?? '' ) )
				),
			],
			'sourceUrl' => [
				$provenance['sourceUrl'] ?? null,
				$this->stringValue( (string)( $record['sourceUrl'] ?? '' ), 500 ),
			],
			'year' => [
				$provenance['date'] ?? null,
				$this->yearValue( (string)( $record['year'] ?? '' ) ),
			],
			'license' => [
				$props['license'] ?? null,
				$this->entityValue( (string)( $record['license'] ?? '' ) ),
			],
			'licenseInfo' => [
				$props['imageLicenseInfo'] ?? null,
				$this->stringValue( (string)( $record['licenseInfo'] ?? '' ), 250 ),
			],
			'topic' => [
				$this->config->topicPropertyId(),
				array_map(
					static fn ( string $id ): EntityIdValue => new EntityIdValue( new ItemId( $id ) ),
					$this->splitItemIds( (string)( $record['topic'] ?? '' ) )
				),
			],
		];
		$clear = array_fill_keys( $clearFields, true );
		foreach ( $facts as $field => [ $propertyId, $values ] ) {
			if ( $propertyId === null ) {
				continue;
			}
			if ( isset( $clear[$field] ) ) {
				$this->removeStatements( $item, $propertyId );
				continue;
			}
			if ( $values === [] ) {
				continue;
			}
			if ( $replace ) {
				$this->removeStatements( $item, $propertyId );
			}
			foreach ( $values as $value ) {
				$this->addStatement( $item, $propertyId, $value );
			}
		}
	}

	private function addStatement( Item $item, string $propertyId, $value ): void {
		$item->getStatements()->addStatement( new Statement(
			new PropertyValueSnak( new NumericPropertyId( $propertyId ), $value ),
			null,
			null,
			null
		) );
	}

	private function removeStatements( Item $item, string $propertyId ): void {
		foreach ( $item->getStatements()->getByPropertyId( PropertyIdFactory::create( $propertyId ) ) as $statement ) {
			$guid = $statement->getGuid();
			if ( $guid !== null ) {
				$item->getStatements()->removeStatementsWithGuid( $guid );
			}
		}
	}

	/** @return string[] */
	private function splitItemIds( string $value ): array {
		$ids = [];
		foreach ( preg_split( '/[,;]/', $value ) ?: [] as $token ) {
			$id = strtoupper( trim( $token ) );
			if ( preg_match( '/^Q[1-9]\d*$/', $id ) === 1 && !in_array( $id, $ids, true ) ) {
				$ids[] = $id;
			}
		}
		return $ids;
	}

	private function entityValue( string $value ): array {
		$value = strtoupper( trim( $value ) );
		return preg_match( '/^Q[1-9]\d*$/', $value ) === 1
			? [ new EntityIdValue( new ItemId( $value ) ) ]
			: [];
	}

	/** @return array<int,StringValue> */
	private function stringValue( string $value, int $limit ): array {
		$value = trim( $value );
		return $value === '' ? [] : [ new StringValue( mb_substr( $value, 0, $limit ) ) ];
	}

	/** @return array<int,TimeValue> */
	private function yearValue( string $value ): array {
		$value = trim( $value );
		if ( preg_match( '/^\d{4}$/', $value ) !== 1 ) {
			return [];
		}
		return [ new TimeValue(
			sprintf( '+%04d-00-00T00:00:00Z', (int)$value ),
			0,
			0,
			0,
			TimeValue::PRECISION_YEAR,
			'http://www.wikidata.org/entity/Q1985727'
		) ];
	}

	private function firstString( Item $item, ?string $propertyId ): string {
		if ( $propertyId === null ) {
			return '';
		}
		foreach ( $item->getStatements()->getByPropertyId( PropertyIdFactory::create( $propertyId ) ) as $statement ) {
			$value = $statement->getMainSnak()->getDataValue();
			if ( $value instanceof StringValue ) {
				return (string)$value->getValue();
			}
		}
		return '';
	}

	/** @return string[] */
	private function entityIds( Item $item, ?string $propertyId ): array {
		if ( $propertyId === null ) {
			return [];
		}
		$ids = [];
		foreach ( $item->getStatements()->getByPropertyId( PropertyIdFactory::create( $propertyId ) ) as $statement ) {
			$value = $statement->getMainSnak()->getDataValue();
			if ( $value instanceof EntityIdValue ) {
				$id = $value->getEntityId()->getSerialization();
				if ( !in_array( $id, $ids, true ) ) {
					$ids[] = $id;
				}
			}
		}
		return $ids;
	}

	private function yearOf( Item $item, ?string $propertyId ): ?int {
		if ( $propertyId === null ) {
			return null;
		}
		foreach ( $item->getStatements()->getByPropertyId( PropertyIdFactory::create( $propertyId ) ) as $statement ) {
			$value = $statement->getMainSnak()->getDataValue();
			if ( $value instanceof TimeValue ) {
				return (int)substr( $value->getTime(), 1, 4 );
			}
		}
		return null;
	}

}
