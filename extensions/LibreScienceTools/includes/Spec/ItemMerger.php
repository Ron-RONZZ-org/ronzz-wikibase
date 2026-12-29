<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Spec;

use LogicException;
use Wikibase\DataModel\Entity\Item;
use Wikibase\DataModel\Services\Statement\GuidGenerator;
use Wikibase\DataModel\Statement\Statement;

/**
 * Merges one Wikibase item into another (in place) after a page move
 * overwrites an existing page: the destination page keeps its own item, the
 * source page's item is folded into it and then deleted.
 *
 * Rules (the destination item always wins on conflicts):
 *  - statements are copied with FRESH GUIDs of the target item (the source
 *    statement's guid carries the source entity id); exact duplicates — rank,
 *    main snak, qualifiers and references all equal — are skipped;
 *  - labels and descriptions are copied only for languages the target lacks;
 *  - aliases are unioned per language (target order first);
 *  - sitelinks are copied for sites the target lacks, except the local page
 *    sitelink (the page identity is handled by the caller).
 *
 * Pure data-model code (no MediaWiki/Wikibase services), unit-tested.
 *
 * @license GPL-2.0-or-later
 */
final class ItemMerger {

	/** Sitelink site id of the local wiki. */
	public const LOCAL_SITE_ID = 'wikibase';

	/**
	 * @return array{statements:int,labels:int,descriptions:int,aliases:int,sitelinks:int}
	 *  how many entries of each kind were added to the target
	 */
	public static function merge(
		Item $target,
		Item $source,
		GuidGenerator $generator,
		string $localSiteId = self::LOCAL_SITE_ID
	): array {
		$targetId = $target->getId();
		if ( $targetId === null ) {
			throw new LogicException( 'Cannot merge into an item without an id.' );
		}
		$counts = [
			'statements' => 0,
			'labels' => 0,
			'descriptions' => 0,
			'aliases' => 0,
			'sitelinks' => 0,
		];

		foreach ( $source->getStatements() as $statement ) {
			if ( self::hasEquivalentStatement( $target, $statement ) ) {
				continue;
			}
			$copy = clone $statement;
			$copy->setGuid( $generator->newGuid( $targetId ) );
			$target->getStatements()->addStatement( $copy );
			$counts['statements']++;
		}

		foreach ( $source->getLabels()->toTextArray() as $language => $text ) {
			if ( $target->getLabels()->hasTermForLanguage( $language ) ) {
				continue;
			}
			$target->setLabel( $language, $text );
			$counts['labels']++;
		}

		foreach ( $source->getDescriptions()->toTextArray() as $language => $text ) {
			if ( $target->getDescriptions()->hasTermForLanguage( $language ) ) {
				continue;
			}
			$target->setDescription( $language, $text );
			$counts['descriptions']++;
		}

		foreach ( $source->getAliasGroups()->toTextArray() as $language => $aliases ) {
			$existing = $target->getAliasGroups()->hasGroupForLanguage( $language )
				? $target->getAliasGroups()->getByLanguage( $language )->getAliases()
				: [];
			$merged = $existing;
			foreach ( $aliases as $alias ) {
				if ( !in_array( $alias, $merged, true ) ) {
					$merged[] = $alias;
					$counts['aliases']++;
				}
			}
			if ( $merged !== $existing ) {
				$target->setAliases( $language, $merged );
			}
		}

		foreach ( $source->getSiteLinkList() as $siteLink ) {
			$siteId = $siteLink->getSiteId();
			if ( $siteId === $localSiteId
				|| $target->getSiteLinkList()->hasLinkWithSiteId( $siteId )
			) {
				continue;
			}
			$target->getSiteLinkList()->addSiteLink( $siteLink );
			$counts['sitelinks']++;
		}

		return $counts;
	}

	private static function hasEquivalentStatement( Item $target, Statement $candidate ): bool {
		foreach ( $target->getStatements() as $statement ) {
			if ( $statement->getRank() === $candidate->getRank()
				&& $statement->getMainSnak()->equals( $candidate->getMainSnak() )
				&& $statement->getQualifiers()->equals( $candidate->getQualifiers() )
				&& $statement->getReferences()->equals( $candidate->getReferences() )
			) {
				return true;
			}
		}
		return false;
	}

}
