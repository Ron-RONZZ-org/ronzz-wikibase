<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Portal;

use Wikimedia\Rdbms\IConnectionProvider;

/**
 * Read-only category graph and page-icon lookups for Special:Browse.
 *
 * All queries use the replica DB and the SelectQueryBuilder; the browse
 * surface never writes. Permission filtering of gated namespaces is done by
 * the special page (the repository returns candidate rows only).
 *
 * @license GPL-2.0-or-later
 */
final class CategoryRepository {

	public function __construct(
		private readonly IConnectionProvider $connections
	) {
	}

	/**
	 * Root categories: unparented, non-hidden, non-empty categories.
	 *
	 * @return string[] category DB keys, case-insensitively sorted
	 */
	public function roots(): array {
		$dbr = $this->connections->getReplicaDatabase();
		// Non-empty categories: derived from categorylinks (synchronous with
		// LinksUpdate) rather than the category-table counters, which are
		// maintained asynchronously by CategoryCountUpdateJob.
		$memberRows = $dbr->newSelectQueryBuilder()
			->select( [ 'lt_title' ] )
			->distinct()
			->from( 'categorylinks' )
			->join( 'linktarget', null, 'lt_id = cl_target_id' )
			->where( [ 'lt_namespace' => NS_CATEGORY ] )
			->caller( __METHOD__ )
			->fetchResultSet();

		$names = [];
		foreach ( $memberRows as $row ) {
			$names[] = (string)$row->lt_title;
		}

		$parentRows = $dbr->newSelectQueryBuilder()
			->select( [ 'child_title' => 'page_title', 'parent_title' => 'lt_title' ] )
			->from( 'categorylinks' )
			->join( 'page', null, 'page_id = cl_from' )
			->join( 'linktarget', null, 'lt_id = cl_target_id' )
			->where( [
				'page_namespace' => NS_CATEGORY,
				'lt_namespace' => NS_CATEGORY,
				'cl_type' => 'subcat',
			] )
			->caller( __METHOD__ )
			->fetchResultSet();
		$parentsByChild = [];
		foreach ( $parentRows as $row ) {
			$parentsByChild[(string)$row->child_title][] = (string)$row->parent_title;
		}

		$hiddenRows = $dbr->newSelectQueryBuilder()
			->select( [ 'page_title' ] )
			->from( 'page_props' )
			->join( 'page', null, 'page_id = pp_page' )
			->where( [ 'pp_propname' => 'hiddencat', 'page_namespace' => NS_CATEGORY ] )
			->caller( __METHOD__ )
			->fetchResultSet();
		$hidden = [];
		foreach ( $hiddenRows as $row ) {
			$hidden[] = (string)$row->page_title;
		}

		return CategoryTree::roots( $names, $parentsByChild, $hidden );
	}

	/**
	 * @param string[] $dbkeys
	 * @return array<string,int> dbkey => page id
	 */
	public function categoryPageIds( array $dbkeys ): array {
		if ( $dbkeys === [] ) {
			return [];
		}
		$dbr = $this->connections->getReplicaDatabase();
		$rows = $dbr->newSelectQueryBuilder()
			->select( [ 'page_id', 'page_title' ] )
			->from( 'page' )
			->where( [
				'page_namespace' => NS_CATEGORY,
				'page_title' => array_values( $dbkeys ),
			] )
			->caller( __METHOD__ )
			->fetchResultSet();
		$ids = [];
		foreach ( $rows as $row ) {
			$ids[(string)$row->page_title] = (int)$row->page_id;
		}
		return $ids;
	}

	/**
	 * @param int[] $pageIds
	 * @return array<int,string> page id => wb_page_icon value
	 */
	public function iconValues( array $pageIds ): array {
		$pageIds = array_values( array_unique( array_map( 'intval', $pageIds ) ) );
		if ( $pageIds === [] ) {
			return [];
		}
		$dbr = $this->connections->getReplicaDatabase();
		$rows = $dbr->newSelectQueryBuilder()
			->select( [ 'pp_page', 'pp_value' ] )
			->from( 'page_props' )
			->where( [
				'pp_propname' => PageIcon::PROP,
				'pp_page' => $pageIds,
			] )
			->caller( __METHOD__ )
			->fetchResultSet();
		$values = [];
		foreach ( $rows as $row ) {
			$values[(int)$row->pp_page] = (string)$row->pp_value;
		}
		return $values;
	}

	/** @return string[] parent category DB keys */
	public function parentsOf( string $dbkey ): array {
		$dbr = $this->connections->getReplicaDatabase();
		$rows = $dbr->newSelectQueryBuilder()
			->select( [ 'lt_title' ] )
			->from( 'categorylinks' )
			->join( 'page', null, 'page_id = cl_from' )
			->join( 'linktarget', null, 'lt_id = cl_target_id' )
			->where( [
				'page_namespace' => NS_CATEGORY,
				'page_title' => $dbkey,
				'lt_namespace' => NS_CATEGORY,
				'cl_type' => 'subcat',
			] )
			->orderBy( 'lt_title' )
			->caller( __METHOD__ )
			->fetchResultSet();
		$parents = [];
		foreach ( $rows as $row ) {
			$parents[] = (string)$row->lt_title;
		}
		return $parents;
	}

	/**
	 * @return array<int,array{id:int,title:string}>
	 */
	public function subcategories( string $dbkey, int $limit = 500 ): array {
		$dbr = $this->connections->getReplicaDatabase();
		$rows = $dbr->newSelectQueryBuilder()
			->select( [ 'page_id', 'page_title' ] )
			->from( 'categorylinks' )
			->join( 'page', null, 'page_id = cl_from' )
			->join( 'linktarget', null, 'lt_id = cl_target_id' )
			->where( [
				'lt_title' => $dbkey,
				'lt_namespace' => NS_CATEGORY,
				'cl_type' => 'subcat',
			] )
			->orderBy( 'cl_sortkey' )
			->limit( $limit )
			->caller( __METHOD__ )
			->fetchResultSet();
		$subcats = [];
		foreach ( $rows as $row ) {
			$subcats[] = [
				'id' => (int)$row->page_id,
				'title' => (string)$row->page_title,
			];
		}
		return $subcats;
	}

	/**
	 * @return array<int,array{id:int,ns:int,title:string}>
	 */
	public function pagesChunk( string $dbkey, int $limit, int $offset ): array {
		$dbr = $this->connections->getReplicaDatabase();
		$rows = $dbr->newSelectQueryBuilder()
			->select( [ 'page_id', 'page_namespace', 'page_title' ] )
			->from( 'categorylinks' )
			->join( 'page', null, 'page_id = cl_from' )
			->join( 'linktarget', null, 'lt_id = cl_target_id' )
			->where( [
				'lt_title' => $dbkey,
				'lt_namespace' => NS_CATEGORY,
				'cl_type' => [ 'page', 'file' ],
			] )
			->orderBy( 'cl_sortkey' )
			->limit( $limit )
			->offset( $offset )
			->caller( __METHOD__ )
			->fetchResultSet();
		$pages = [];
		foreach ( $rows as $row ) {
			$pages[] = [
				'id' => (int)$row->page_id,
				'ns' => (int)$row->page_namespace,
				'title' => (string)$row->page_title,
			];
		}
		return $pages;
	}
}
