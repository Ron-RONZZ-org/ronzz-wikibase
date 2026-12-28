<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Search;

use MediaWiki\MediaWikiServices;
use MediaWiki\Permissions\Authority;
use MediaWiki\Title\Title;
use Wikibase\DataModel\Entity\Item;
use Wikibase\DataModel\Entity\Property;
use Wikibase\Repo\WikibaseRepo;

/**
 * Case-insensitive CONTAINS search over classic page titles, used by the
 * Vector 2022 / Minerva typeahead (`ext.embeddableContent.searchclient`)
 * and the Portal home search box.
 *
 * Core `action=opensearch` / `list=prefixsearch` only match PREFIXES, so
 * typing "entropy" never suggests "Thermodynamic entropy" or "Shannon
 * information entropy". This search queries the `page` table with a
 * `LIKE '%term%'` over the reader's selected namespaces, filters by read
 * permission (gated namespaces never leak), and ranks exact > prefix >
 * contains (see TitleSuggestionRanker).
 *
 * Like EntityTermSearch this runs raw SQL for the CONVERT to utf8mb4
 * (page_title is binary; the conversion gives a case-insensitive match);
 * MySQL/MariaDB is assumed.
 *
 * @license GPL-2.0-or-later
 */
class TitleSuggestionSearch {

	/** Hard cap on candidate rows scanned per query. */
	private const MAX_SCAN = 300;

	/** Fetch factor so permission filtering still leaves enough results. */
	private const OVERFETCH_FACTOR = 8;

	/**
	 * @param string $term the typed text
	 * @param int[] $namespaceIds namespaces to search; [] defaults to main
	 * @param int $limit maximum number of suggestions
	 * @return array<int,array{title:string,namespace:int,url:string}>
	 */
	public function search(
		string $term,
		array $namespaceIds,
		int $limit,
		Authority $authority
	): array {
		$term = trim( $term );
		if ( $term === '' || $limit <= 0 ) {
			return [];
		}
		$namespaces = $this->normalizeNamespaces( $namespaceIds );
		if ( $namespaces === [] ) {
			return [];
		}
		$needle = str_replace( ' ', '_', $term );
		$services = MediaWikiServices::getInstance();
		$dbr = $services->getDBLoadBalancer()->getConnection( DB_REPLICA );
		$pattern = '%' . $this->escapeLike( $needle ) . '%';
		$fetchLimit = min( self::MAX_SCAN, max( $limit * self::OVERFETCH_FACTOR, 50 ) );
		$rows = $dbr->newSelectQueryBuilder()
			->select( [ 'page_namespace', 'page_title', 'page_is_redirect' ] )
			->from( 'page' )
			->where( [ 'page_namespace' => $namespaces ] )
			->where( 'CONVERT(page_title USING utf8mb4) LIKE '
				. $dbr->addQuotes( $pattern ) . " ESCAPE '!'" )
			->limit( $fetchLimit )
			->caller( __METHOD__ )
			->fetchResultSet();

		$permissionManager = $services->getPermissionManager();
		$candidates = [];
		foreach ( $rows as $row ) {
			$title = Title::makeTitleSafe(
				(int)$row->page_namespace,
				(string)$row->page_title
			);
			if ( $title === null ) {
				continue;
			}
			if ( !$permissionManager->userCan( 'read', $authority, $title ) ) {
				continue;
			}
			$candidates[] = [
				'title' => $title->getPrefixedText(),
				'namespace' => $title->getNamespace(),
				'url' => $title->getFullURL(),
			];
		}
		return TitleSuggestionRanker::rank( $candidates, $term, $limit );
	}

	/**
	 * Normalize and de-duplicate namespace ids; entity namespaces
	 * (Item:/Property:) are never suggested (their titles are opaque ids).
	 *
	 * @param int[] $namespaceIds
	 * @return int[]
	 */
	private function normalizeNamespaces( array $namespaceIds ): array {
		$ids = [];
		foreach ( $namespaceIds as $id ) {
			if ( is_int( $id ) || ctype_digit( (string)$id ) ) {
				$ids[(int)$id] = (int)$id;
			}
		}
		if ( $ids === [] ) {
			$ids[NS_MAIN] = NS_MAIN;
		}
		try {
			$lookup = WikibaseRepo::getEntityNamespaceLookup();
			foreach ( [ Item::ENTITY_TYPE, Property::ENTITY_TYPE ] as $type ) {
				$ns = $lookup->getEntityNamespace( $type );
				if ( $ns !== false ) {
					unset( $ids[$ns] );
				}
			}
		} catch ( \Throwable $e ) {
			// Non-Wikibase fallback: no entity namespaces to exclude.
		}
		return array_values( $ids );
	}

	/** Escape a LIKE pattern fragment (escape char '!'). */
	private function escapeLike( string $term ): string {
		return strtr( $term, [ '!' => '!!', '%' => '!%', '_' => '!_' ] );
	}
}
