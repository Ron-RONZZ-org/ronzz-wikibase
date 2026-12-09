<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\FindReplace;

use MediaWiki\Config\Config;
use Wikimedia\Rdbms\IConnectionProvider;

/**
 * Finds the current-revision text of pages whose content matches a term.
 *
 * Reuses the vendored ReplaceText `Search` engine for a case-sensitive
 * exact/regex search (the mature, tested path). Ignore-case needs both sides
 * lowered, which ReplaceText's blob `LIKE` does not do, so that path uses the
 * same query shape with explicit `LOWER(...)` conditions.
 *
 * @license GPL-2.0-or-later
 */
final class PageFinder {

	public function __construct(
		private readonly IConnectionProvider $dbProvider,
		private readonly Config $config
	) {
	}

	/**
	 * @param string $term
	 * @param int[] $namespaces
	 * @param int $limit
	 * @param bool $regex
	 * @param bool $ignoreCase
	 * @return list<array{page_id:int,page_namespace:int,page_title:string,old_text:string,slot_role_id:int}>
	 */
	public function find(
		string $term,
		array $namespaces,
		int $limit,
		bool $regex,
		bool $ignoreCase
	): array {
		if ( $term === '' || $namespaces === [] ) {
			return [];
		}
		if ( !$ignoreCase && class_exists( '\\MediaWiki\\Extension\\ReplaceText\\Search' ) ) {
			$search = new \MediaWiki\Extension\ReplaceText\Search( $this->config, $this->dbProvider );
			$res = $search->doSearchQuery( $term, $namespaces, null, null, $limit, $regex );
			$rows = [];
			foreach ( $res as $row ) {
				$rows[] = [
					'page_id' => (int)$row->page_id,
					'page_namespace' => (int)$row->page_namespace,
					'page_title' => (string)$row->page_title,
					'old_text' => (string)$row->old_text,
					'slot_role_id' => (int)$row->slot_role_id,
				];
			}
			return $rows;
		}
		return $this->findIgnoringCase( $term, $namespaces, $limit, $regex );
	}

	/**
	 * @param int[] $namespaces
	 * @return list<array{page_id:int,page_namespace:int,page_title:string,old_text:string,slot_role_id:int}>
	 */
	private function findIgnoringCase( string $term, array $namespaces, int $limit, bool $regex ): array {
		$dbr = $this->dbProvider->getReplicaDatabase();
		$query = $dbr->newSelectQueryBuilder()
			->select( [ 'page_id', 'page_namespace', 'page_title', 'old_text', 'slot_role_id' ] )
			->from( 'page' )
			->join( 'revision', null, 'rev_id = page_latest' )
			->join( 'slots', null, 'rev_id = slot_revision_id' )
			->join( 'content', null, 'slot_content_id = content_id' )
			->join( 'text', null, $dbr->buildIntegerCast( 'SUBSTR(content_address, 4)' ) . ' = old_id' )
			->where( [ 'page_namespace' => $namespaces ] )
			->orderBy( [ 'page_namespace', 'page_title' ] )
			->limit( $limit )
			->caller( __METHOD__ );
		// The Text table stores old_text as a blob, so a plain LIKE is
		// byte-case-sensitive; lower both sides.
		$quoted = $dbr->addQuotes( $dbr->escapeLike( $term ) );
		$query->where( $regex
			? "LOWER(CONVERT(old_text USING utf8mb4)) REGEXP LOWER($quoted)"
			: "LOWER(CONVERT(old_text USING utf8mb4)) LIKE LOWER(CONCAT('%', $quoted, '%'))" );
		$rows = [];
		foreach ( $query->fetchResultSet() as $row ) {
			$rows[] = [
				'page_id' => (int)$row->page_id,
				'page_namespace' => (int)$row->page_namespace,
				'page_title' => (string)$row->page_title,
				'old_text' => (string)$row->old_text,
				'slot_role_id' => (int)$row->slot_role_id,
			];
		}
		return $rows;
	}
}
