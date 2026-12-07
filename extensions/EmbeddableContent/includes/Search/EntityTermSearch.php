<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Search;

use EmbeddableContent\EmbeddableContentConfig;
use EmbeddableContent\EntityClassFilter;
use EmbeddableContent\Media\FileEntity;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use Wikibase\DataModel\Entity\Item;
use Wikibase\DataModel\Entity\ItemId;
use Wikibase\Repo\WikibaseRepo;

/**
 * Case-insensitive CONTAINS search over the Wikibase term store
 * (`wbt_*` labels + aliases), shared by:
 *
 *  - `action=entitysearch` (the Add* pages / Special:Upload comboboxes —
 *    the wbsearchentities replacement);
 *  - the `Special:Search` "Items" section (`Hooks::onSpecialSearchResultsAppend`),
 *    which surfaces entity labels that core SearchMySQL cannot index (item
 *    pages carry no page text).
 *
 * Why not wbsearchentities: this instance's term store (no CirrusSearch)
 * matches labels/aliases EXACT-then-PREFIX — searching "AGPL" never finds
 * "GNU AGPL-3.0" and "Einstein" never finds "Albert Einstein", while
 * "Ring" never finds "2.2: Rings" (the numeric prefix defeats prefix
 * matching). This service runs a case-INSENSITIVE CONTAINS match
 * (`LIKE %term%` over `CONVERT(wbx_text USING utf8mb4)`) over the same
 * `wbt_*` term tables Wikibase's own DatabaseMatchingTermsLookup reads,
 * in-process and read-only. The term store stores `wbx_text` as VARBINARY
 * (case-sensitive, upstream T242644); the CONVERT to utf8mb4 gives a
 * case-insensitive collation.
 *
 * The `wbt_*` schema is Wikibase-internal (stable across 1.4x; upstream
 * ADR 0027 dropped the `wbt_type` table, so the label/alias type ids are
 * hardcoded from `Wikibase\Lib\Store\Sql\Terms\TermTypeIds` rather than
 * joined). Single-source local instance assumed — the tables live in the
 * wiki database (`repoDatabase=false`).
 *
 * Class scoping (the combobox scope) runs the term match first, then
 * over-fetches candidates and filters them in PHP by `instance of` (the
 * claim value is a blob, not a queryable column). The over-fetch is bounded
 * by CLASS_FILTER_FACTOR / MAX_SCAN.
 *
 * @license GPL-2.0-or-later
 */
class EntityTermSearch {

	/**
	 * Candidate over-fetch multiplier for a class-scoped search: the term
	 * match runs first, then the class filter drops non-members, so more
	 * candidates are fetched to still fill the caller's limit.
	 */
	private const CLASS_FILTER_FACTOR = 5;

	/** Hard cap on candidate rows scanned for a class-scoped search. */
	private const MAX_SCAN = 200;

	/**
	 * Hard cap on the fuzzy fallback's candidate scan (typo tolerance). The
	 * candidates are the terms starting with the search's first character —
	 * cheap and bounded on this instance's small term store.
	 */
	private const FUZZY_SCAN = 500;

	private EmbeddableContentConfig $config;

	public function __construct( EmbeddableContentConfig $config ) {
		$this->config = $config;
	}

	/**
	 * Search item labels/aliases (and optionally descriptions) for `$term`.
	 *
	 * Results are RANKED by match quality: an exact label beats a label
	 * prefix, which beats a label CONTAINS, alias matches, and description
	 * matches; shorter labels break ties. When `$fuzzy` is set and the direct
	 * CONTAINS match returns nothing, a bounded typo-tolerant fallback runs
	 * (terms sharing the first character, Levenshtein-scored).
	 *
	 * @param string $term the typed text (CONTAINS, case-insensitive)
	 * @param string $language display-label language
	 * @param int $limit maximum entries returned
	 * @param string[] $classIds restrict to items `instance of` one of these; [] = no filter
	 * @param bool $excludeFileItems drop File: page items (image/access-file
	 *  entities) from the result — a file is never a valid content subject
	 * @param bool $includeDescriptions also match item descriptions (the
	 *  global-search Items section); the comboboxes keep labels + aliases only
	 * @param bool $fuzzy fall back to typo-tolerant matching when the direct
	 *  match finds nothing
	 * @return array<int,array{id:string,label?:string,description?:string}>
	 *         wbsearchentities-shaped entries (id + optional label/description)
	 */
	public function search(
		string $term,
		string $language,
		int $limit,
		array $classIds = [],
		bool $excludeFileItems = false,
		array $namespaceIds = [],
		bool $includeDescriptions = false,
		bool $fuzzy = false
	): array {
		if ( trim( $term ) === '' || $limit <= 0 ) {
			return [];
		}
		$scoped = $classIds !== [] || $excludeFileItems || $namespaceIds !== [];
		$fetchLimit = $scoped
			? min( $limit * self::CLASS_FILTER_FACTOR, self::MAX_SCAN ) + 1
			: $limit * 2 + 1;

		$rows = $this->containsRows( $term, $fetchLimit, $includeDescriptions );
		$entries = $this->displayEntries(
			$rows,
			$term,
			$language,
			$limit,
			$classIds,
			$excludeFileItems,
			$namespaceIds
		);
		if ( $entries === [] && $fuzzy ) {
			$rows = $this->fuzzyRows( $term, $fetchLimit );
			$entries = $this->displayEntries(
				$rows,
				$term,
				$language,
				$limit,
				$classIds,
				$excludeFileItems,
				$namespaceIds
			);
		}
		return $entries;
	}

	/**
	 * Contains-match rows for `$search`, deduped by (item, term type).
	 *
	 * Label/alias rows are fetched FIRST and description rows only fill the
	 * remaining slots, so a broad description match cannot crowd out a label
	 * match. (Two simple queries instead of one query with a raw ORDER BY
	 * expression — the per-type ordering is data, not SQL.)
	 *
	 * Raw SQL is used (not IExpression::LIKE/LikeValue) because the
	 * expression builder escapes a plain string as a literal and cannot
	 * express the CONVERT; MySQL/MariaDB is assumed (the instance + the
	 * dev/CI stack). The typed term is escaped (!% / !_ / !!) so a literal
	 * '%' or '_' does not become a wildcard.
	 *
	 * @return array<int,array{itemId:int,text:string,typeId:int,distance?:int}>
	 */
	private function containsRows( string $search, int $fetchLimit, bool $includeDescriptions ): array {
		$rows = $this->termRows(
			$search,
			$fetchLimit,
			[ SearchRank::TYPE_LABEL, SearchRank::TYPE_ALIAS ]
		);
		$remaining = $fetchLimit - count( $rows );
		if ( $includeDescriptions && $remaining > 0 ) {
			$rows = array_merge(
				$rows,
				$this->termRows( $search, $remaining, [ SearchRank::TYPE_DESCRIPTION ] )
			);
		}
		return $rows;
	}

	/**
	 * @param int[] $types term-type ids to match
	 * @return array<int,array{itemId:int,text:string,typeId:int,distance?:int}>
	 */
	private function termRows( string $search, int $fetchLimit, array $types ): array {
		$dbr = $this->connection();
		$pattern = '%' . $this->escapeLike( $search ) . '%';
		$queryBuilder = $dbr->newSelectQueryBuilder()
			->select( [ 'wbit_item_id', 'wbx_text', 'wbtl_type_id' ] )
			->from( 'wbt_item_terms' )
			->join( 'wbt_term_in_lang', null, 'wbit_term_in_lang_id=wbtl_id' )
			->join( 'wbt_text_in_lang', null, 'wbtl_text_in_lang_id=wbxl_id' )
			->join( 'wbt_text', null, 'wbxl_text_id=wbx_id' )
			->where( 'CONVERT(wbx_text USING utf8mb4) LIKE '
				. $dbr->addQuotes( $pattern ) . " ESCAPE '!'" )
			->where( [ 'wbtl_type_id' => $types ] )
			->limit( max( $fetchLimit, 1 ) );

		$rows = [];
		$seen = [];
		foreach ( $queryBuilder->caller( __METHOD__ )->fetchResultSet() as $row ) {
			$itemId = (int)$row->wbit_item_id;
			$typeId = (int)$row->wbtl_type_id;
			$key = $itemId . ':' . $typeId;
			if ( isset( $seen[$key] ) ) {
				continue;
			}
			$seen[$key] = true;
			$rows[] = [
				'itemId' => $itemId,
				'text' => (string)$row->wbx_text,
				'typeId' => $typeId,
			];
			if ( count( $rows ) >= $fetchLimit ) {
				break;
			}
		}
		return $rows;
	}

	/**
	 * Typo-tolerant fallback candidates: label/alias terms sharing the
	 * search's FIRST character, scored by Levenshtein distance against the
	 * whole search term. Bounded by FUZZY_SCAN; returns closest first.
	 *
	 * @return array<int,array{itemId:int,text:string,typeId:int,distance?:int}>
	 */
	private function fuzzyRows( string $search, int $fetchLimit ): array {
		$term = trim( $search );
		$first = $term === '' ? '' : mb_substr( $term, 0, 1 );
		if ( $first === '' ) {
			return [];
		}
		$dbr = $this->connection();
		$pattern = $this->escapeLike( $first ) . '%';
		$queryBuilder = $dbr->newSelectQueryBuilder()
			->select( [ 'wbit_item_id', 'wbx_text', 'wbtl_type_id' ] )
			->from( 'wbt_item_terms' )
			->join( 'wbt_term_in_lang', null, 'wbit_term_in_lang_id=wbtl_id' )
			->join( 'wbt_text_in_lang', null, 'wbtl_text_in_lang_id=wbxl_id' )
			->join( 'wbt_text', null, 'wbxl_text_id=wbx_id' )
			->where( 'CONVERT(wbx_text USING utf8mb4) LIKE '
				. $dbr->addQuotes( $pattern ) . " ESCAPE '!'" )
			->where( [ 'wbtl_type_id' => [ SearchRank::TYPE_LABEL, SearchRank::TYPE_ALIAS ] ] )
			->limit( self::FUZZY_SCAN );

		// Short terms tolerate one edit; longer ones two — enough for a
		// mistyped letter/transposition without pulling in unrelated labels.
		$threshold = mb_strlen( $term ) <= 4 ? 1 : 2;
		$needle = mb_strtolower( $term );
		$rows = [];
		$seen = [];
		foreach ( $queryBuilder->caller( __METHOD__ )->fetchResultSet() as $row ) {
			$text = (string)$row->wbx_text;
			$distance = levenshtein( $needle, mb_strtolower( $text ) );
			if ( $distance > $threshold ) {
				continue;
			}
			$itemId = (int)$row->wbit_item_id;
			$typeId = (int)$row->wbtl_type_id;
			$key = $itemId . ':' . $typeId;
			if ( isset( $seen[$key] ) ) {
				continue;
			}
			$seen[$key] = true;
			$rows[] = [
				'itemId' => $itemId,
				'text' => $text,
				'typeId' => $typeId,
				'distance' => $distance,
			];
		}
		usort( $rows, static fn ( array $a, array $b ): int =>
			( $a['distance'] ?? 0 ) <=> ( $b['distance'] ?? 0 ) );
		return array_slice( $rows, 0, $fetchLimit );
	}

	/** The read connection to the local Wikibase repo database. */
	private function connection(): \Wikimedia\Rdbms\IReadableDatabase {
		$services = MediaWikiServices::getInstance();
		$source = WikibaseRepo::getLocalEntitySource();
		// getDatabaseName() is string|false — false = the wiki database
		// (repoDatabase=false for the local source); getConnection() takes
		// the same string|false domain, so pass it through unchanged.
		return $services->getDBLoadBalancer()->getConnection(
			DB_REPLICA,
			[],
			$source->getDatabaseName()
		);
	}

	/** Escape a LIKE pattern fragment (escape char '!'). */
	private function escapeLike( string $term ): string {
		return strtr( $term, [ '!' => '!!', '%' => '!%', '_' => '!_' ] );
	}

	/**
	 * Builds the wbsearchentities-shaped entries for the matched items:
	 * label/description resolved in the requested language with the
	 * instance's fallback order (a matched ALIAS still displays the item's
	 * label). Missing items (deleted between query and load) are skipped.
	 * The entries are RANKED by match quality, then shorter labels, then
	 * alphabetically (see SearchRank::score()).
	 *
	 * @param array<int,array{itemId:int,text:string,typeId:int,distance?:int}> $rows
	 * @param string $term the typed search term (for exact/prefix scoring)
	 * @param string[] $classIds restrict to items instance-of one of these; [] = no filter
	 * @param bool $excludeFileItems drop items sitelinked to a File: page (or
	 *  carrying the image class, for a legacy link-less item)
	 * @return array<int,array{id:string,label?:string,description?:string}>
	 */
	private function displayEntries(
		array $rows,
		string $term,
		string $language,
		int $limit,
		array $classIds = [],
		bool $excludeFileItems = false,
		array $namespaceIds = []
	): array {
		$lookup = WikibaseRepo::getEntityLookup();
		$fallback = $this->config->fallbackLanguages();
		$byItem = [];
		foreach ( $rows as $row ) {
			$byItem[$row['itemId']][] = $row;
		}
		$candidates = [];
		foreach ( $byItem as $numericId => $itemRows ) {
			$item = $lookup->getEntity( new ItemId( 'Q' . $numericId ) );
			if ( !$item instanceof Item ) {
				continue;
			}
			if ( $classIds !== []
				&& !EntityClassFilter::hasAnyClass( $item, $classIds, $this->config->instanceOfPropertyId() )
			) {
				continue;
			}
			if ( $excludeFileItems && $this->isFileItem( $item ) ) {
				continue;
			}
			if ( $namespaceIds !== [] && !$this->isInNamespaces( $item, $namespaceIds ) ) {
				continue;
			}
			$label = $this->termIn( $item->getLabels()->toTextArray(), $language, $fallback );
			$description = $this->termIn( $item->getDescriptions()->toTextArray(), $language, $fallback );
			$candidates[] = [
				'id' => $item->getId()->getSerialization(),
				'label' => $label,
				'description' => $description,
				'score' => SearchRank::score( $term, $label, $itemRows ),
				'matchDistance' => SearchRank::distance( $itemRows ),
				'sortLabel' => $label !== '' ? $label : $item->getId()->getSerialization(),
			];
		}
		usort( $candidates, static function ( array $a, array $b ): int {
			// The fuzzy fallback orders by edit distance first.
			if ( $a['matchDistance'] !== $b['matchDistance'] ) {
				return $a['matchDistance'] <=> $b['matchDistance'];
			}
			if ( $a['score'] !== $b['score'] ) {
				return $b['score'] <=> $a['score'];
			}
			$lengthA = mb_strlen( $a['sortLabel'] );
			$lengthB = mb_strlen( $b['sortLabel'] );
			if ( $lengthA !== $lengthB ) {
				return $lengthA <=> $lengthB;
			}
			return strcmp( $a['sortLabel'], $b['sortLabel'] );
		} );

		$entries = [];
		foreach ( array_slice( $candidates, 0, $limit ) as $candidate ) {
			$entry = [ 'id' => $candidate['id'] ];
			if ( $candidate['label'] !== '' ) {
				$entry['label'] = $candidate['label'];
			}
			if ( $candidate['description'] !== '' ) {
				$entry['description'] = $candidate['description'];
			}
			$entries[] = $entry;
		}
		return $entries;
	}

	/**
	 * Whether the item is a File entity: sitelinked to a File: page, or (for
	 * a legacy item created before the sitelink was written) `instance of`
	 * the configured image class.
	 */
	private function isFileItem( Item $item ): bool {
		if ( FileEntity::isFileItem( $item ) ) {
			return true;
		}
		$imageClass = $this->config->imageClasses()['image'] ?? null;
		return $imageClass !== null
			&& EntityClassFilter::hasClass( $item, $imageClass, $this->config->instanceOfPropertyId() );
	}

	/**
	 * Whether the item's `wikibase` sitelink points at a page in one of the
	 * namespaces. An item with no sitelink is not in any namespace, so a
	 * namespace filter excludes it (the filter's contract is "pages in
	 * these namespaces").
	 *
	 * @param int[] $namespaceIds
	 */
	private function isInNamespaces( Item $item, array $namespaceIds ): bool {
		$pageName = FileEntity::sitelinkPage( $item );
		if ( $pageName === null ) {
			return false;
		}
		$title = Title::newFromText( $pageName );
		return $title !== null && in_array( $title->getNamespace(), $namespaceIds, true );
	}

	/**
	 * Term text in the requested language, then the instance's fallback
	 * order, then any remaining language; '' when the item has none.
	 *
	 * @param array<string,string> $terms language code => text
	 * @param string[] $fallback ordered fallback language codes
	 */
	private function termIn( array $terms, string $language, array $fallback ): string {
		if ( isset( $terms[$language] ) ) {
			return $terms[$language];
		}
		foreach ( $fallback as $code ) {
			if ( $code === $language ) {
				continue;
			}
			if ( isset( $terms[$code] ) ) {
				return $terms[$code];
			}
		}
		return $terms === [] ? '' : reset( $terms );
	}

}
