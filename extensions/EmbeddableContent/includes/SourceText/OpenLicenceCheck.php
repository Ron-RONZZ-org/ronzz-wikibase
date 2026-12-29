<?php

declare( strict_types = 1 );

namespace EmbeddableContent\SourceText;

use EmbeddableContent\EmbeddableContentConfig;
use EmbeddableContent\PropertyIdFactory;
use EmbeddableContent\Spec\OpenLicence;
use Wikibase\DataModel\Entity\EntityIdValue;
use Wikibase\DataModel\Entity\Item;
use Wikibase\DataModel\Entity\ItemId;
use Wikibase\DataModel\Statement\Statement;
use Wikibase\Repo\WikibaseRepo;

/**
 * MediaWiki-bound half of the open-licence gate: loads the licence item and
 * its `instance of` targets, reads the English labels of those targets and
 * delegates the decision to `Spec\OpenLicence` (pure).
 *
 * Item loads and label lookups are cached per request, so a companion build
 * touching the same licence across sources costs one entity lookup.
 *
 * The open-licence class item is `Q5265` on librescience.org (the class the
 * seed's `open` preseed flag classifies licences under), overridable with
 * the config key `openLicenceClass`; the class id is honoured as a cheap
 * match beside the English-label check.
 *
 * @license GPL-2.0-or-later
 */
final class OpenLicenceCheck {

	/** @var array<string,bool> licence item id => open */
	private static $openCache = [];

	/** @var array<string,string|null> item id => English label (null = none) */
	private static $labelCache = [];

	/**
	 * The companion's internal flag for one derivation access entry:
	 * internal iff the entry is NOT public and neither the work's own licence
	 * nor the access-file entry's licence is an open licence.
	 *
	 * @param array<string,string> $entry a normalized `Spec\AccessEntries` entry
	 */
	public static function companionInternal(
		Item $source,
		array $entry,
		EmbeddableContentConfig $config
	): bool {
		if ( !empty( $entry['public'] ) ) {
			return false;
		}
		$sourceLicenceOpen = false;
		foreach ( self::licenceIds( $source, $config ) as $licenceId ) {
			if ( self::isOpen( $licenceId, $config ) ) {
				$sourceLicenceOpen = true;
				break;
			}
		}
		$entryLicenceId = trim( (string)( $entry['license'] ?? '' ) );
		$entryLicenceOpen = $entryLicenceId !== ''
			&& self::isOpen( $entryLicenceId, $config );
		return OpenLicence::companionInternal( false, $sourceLicenceOpen, $entryLicenceOpen );
	}

	/** Whether a licence item is classified `instance of open licence`. */
	public static function isOpen( string $licenceId, EmbeddableContentConfig $config ): bool {
		$licenceId = strtoupper( trim( $licenceId ) );
		if ( preg_match( '/^Q[1-9]\d*$/', $licenceId ) !== 1 ) {
			return false;
		}
		$classId = strtoupper( trim( $config->openLicenceClass() ) );
		$key = $licenceId . '|' . $classId;
		if ( isset( self::$openCache[$key] ) ) {
			return self::$openCache[$key];
		}
		$item = self::loadItem( $licenceId );
		if ( $item === null ) {
			self::$openCache[$key] = false;
			return false;
		}
		$targets = self::instanceOfIds( $item, $config );
		$labels = [];
		foreach ( $targets as $targetId ) {
			$label = self::englishLabel( $targetId );
			if ( $label !== null ) {
				$labels[$targetId] = $label;
			}
		}
		$open = OpenLicence::isOpenLicenceStatement( $targets, $labels, $classId );
		self::$openCache[$key] = $open;
		return $open;
	}

	/** Clears the per-request caches (tests / long maintenance runs). */
	public static function clearCache(): void {
		self::$openCache = [];
		self::$labelCache = [];
	}

	/**
	 * The item ids the Source's top-level `license` statements point at (the
	 * main snak, mirroring `AccessEntries::topLevelLicense`).
	 *
	 * @return string[]
	 */
	private static function licenceIds( Item $source, EmbeddableContentConfig $config ): array {
		$propertyId = $config->sourcePropertyIds()['license'] ?? null;
		if ( $propertyId === null ) {
			return [];
		}
		$ids = [];
		foreach ( self::statementsFor( $source, $propertyId ) as $statement ) {
			$id = self::entityIdValue( $statement );
			if ( $id !== '' ) {
				$ids[] = $id;
			}
		}
		return $ids;
	}

	/** @return string[] the item's `instance of` target ids */
	private static function instanceOfIds( Item $item, EmbeddableContentConfig $config ): array {
		$ids = [];
		foreach ( self::statementsFor( $item, $config->instanceOfPropertyId() ) as $statement ) {
			$id = self::entityIdValue( $statement );
			if ( $id !== '' ) {
				$ids[] = $id;
			}
		}
		return $ids;
	}

	/** @return Statement[] */
	private static function statementsFor( Item $item, string $propertyId ): array {
		try {
			$id = PropertyIdFactory::create( $propertyId );
		} catch ( \Throwable $e ) {
			wfLogWarning(
				'OpenLicenceCheck: invalid property id ' . $propertyId . ': ' . $e->getMessage()
			);
			return [];
		}
		$out = [];
		foreach ( $item->getStatements()->getByPropertyId( $id ) as $statement ) {
			$out[] = $statement;
		}
		return $out;
	}

	private static function entityIdValue( Statement $statement ): string {
		$snak = $statement->getMainSnak();
		$value = $snak instanceof \Wikibase\DataModel\Snak\PropertyValueSnak
			? $snak->getDataValue()
			: null;
		return $value instanceof EntityIdValue
			? $value->getEntityId()->getSerialization()
			: '';
	}

	/** The English label of an item, or null when it has none / is unreadable. */
	private static function englishLabel( string $itemId ): ?string {
		$itemId = strtoupper( trim( $itemId ) );
		if ( array_key_exists( $itemId, self::$labelCache ) ) {
			return self::$labelCache[$itemId];
		}
		$item = self::loadItem( $itemId );
		$label = null;
		if ( $item !== null ) {
			$labels = $item->getLabels();
			if ( $labels->hasTermForLanguage( 'en' ) ) {
				$text = trim( $labels->getByLanguage( 'en' )->getText() );
				$label = $text !== '' ? $text : null;
			}
		}
		self::$labelCache[$itemId] = $label;
		return $label;
	}

	private static function loadItem( string $itemId ): ?Item {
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
}
