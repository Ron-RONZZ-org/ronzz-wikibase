<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Store;

use EmbeddableContent\Spec\LawSchema;
use MediaWiki\MediaWikiServices;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\IExpression;
use Wikimedia\Rdbms\LikeValue;
use Wikimedia\Rdbms\RawSQLExpression;
use Wikimedia\Rdbms\RawSQLValue;

/**
 * The law-corpus store (`wb_law_*`). Laws, sections and articles are written
 * by the offline importer; readers are Special:Law and the law-* API modules.
 *
 * The citable item ids live on the rows (`item_id`) and are written by
 * LawCiteService on first citation. An import never clears them.
 *
 * @license GPL-2.0-or-later
 */
final class LawStore {

	public const PREFIX = LawSchema::TABLE_PREFIX;

	private IConnectionProvider $connections;

	public function __construct( IConnectionProvider $connections ) {
		$this->connections = $connections;
	}

	public function schemaExists(): bool {
		return $this->connections->getPrimaryDatabase()
			->tableExists( self::PREFIX . 'laws', __METHOD__ );
	}

	/**
	 * @param array<string,mixed> $row
	 */
	public function upsertLaw( array $row ): void {
		$row = $this->withTimestamps( $row, true );
		$this->connections->getPrimaryDatabase()->upsert(
			self::PREFIX . 'laws',
			$row,
			[ 'law_key' ],
			$this->valueSet( $row, [ 'law_key', 'item_id', 'created_at' ] ),
			__METHOD__
		);
	}

	/**
	 * Batched law upsert (the jurisprudence sources have one law row per
	 * decision — 145k individual upserts would dominate the import).
	 *
	 * @param array<int,array<string,mixed>> $rows
	 */
	public function upsertLaws( array $rows ): void {
		if ( $rows === [] ) {
			return;
		}
		$rows = array_values( $rows );
		foreach ( $rows as &$row ) {
			$row = $this->withTimestamps( $row, true );
		}
		unset( $row );
		$this->connections->getPrimaryDatabase()->upsert(
			self::PREFIX . 'laws',
			$rows,
			[ 'law_key' ],
			$this->valueSet( $rows[0], [ 'law_key', 'item_id', 'created_at' ] ),
			__METHOD__
		);
	}

	/**
	 * @param array<int,array<string,mixed>> $rows
	 */
	public function upsertSections( array $rows ): void {
		if ( $rows === [] ) {
			return;
		}
		$rows = array_values( $rows );
		$this->connections->getPrimaryDatabase()->upsert(
			self::PREFIX . 'sections',
			$rows,
			[ 'section_id' ],
			$this->valueSet( $rows[0], [ 'section_id' ] ),
			__METHOD__
		);
	}

	/**
	 * @param array<int,array<string,mixed>> $rows
	 */
	public function upsertArticles( array $rows ): void {
		if ( $rows === [] ) {
			return;
		}
		$now = wfTimestamp( TS_MW );
		foreach ( $rows as &$row ) {
			$row['created_at'] = $row['created_at'] ?? $now;
			$row['updated_at'] = $now;
		}
		unset( $row );
		$rows = array_values( $rows );
		$this->connections->getPrimaryDatabase()->upsert(
			self::PREFIX . 'articles',
			$rows,
			[ [ 'law_key', 'reference_code', 'language' ] ],
			$this->valueSet(
				$rows[0],
				[ 'law_key', 'reference_code', 'language', 'item_id', 'created_at' ]
			),
			__METHOD__
		);
	}

	public function deleteLaw( string $lawKey ): void {
		$dbw = $this->connections->getPrimaryDatabase();
		$dbw->delete( self::PREFIX . 'articles', [ 'law_key' => $lawKey ], __METHOD__ );
		$dbw->delete( self::PREFIX . 'sections', [ 'law_key' => $lawKey ], __METHOD__ );
		$dbw->delete( self::PREFIX . 'laws', [ 'law_key' => $lawKey ], __METHOD__ );
	}

	public function deleteArticle( string $lawKey, string $articleId ): void {
		$this->connections->getPrimaryDatabase()->delete(
			self::PREFIX . 'articles',
			[ 'law_key' => $lawKey, 'article_id' => $articleId ],
			__METHOD__
		);
	}

	public function deleteArticleById( string $articleId ): void {
		$this->connections->getPrimaryDatabase()->delete(
			self::PREFIX . 'articles',
			[ 'article_id' => $articleId ],
			__METHOD__
		);
	}

	public function deleteSection( string $sectionId ): void {
		$this->connections->getPrimaryDatabase()->delete(
			self::PREFIX . 'sections',
			[ 'section_id' => $sectionId ],
			__METHOD__
		);
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public function getLaw( string $lawKey ): ?array {
		$row = $this->connections->getReplicaDatabase()->newSelectQueryBuilder()
			->select( '*' )
			->from( self::PREFIX . 'laws' )
			->where( [ 'law_key' => $lawKey ] )
			->caller( __METHOD__ )
			->fetchRow();
		return $row === false ? null : (array)$row;
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public function getArticle( string $lawKey, string $reference, string $language = '' ): ?array {
		if ( $language === '' ) {
			$law = $this->getLaw( $lawKey );
			$language = trim( (string)( $law['language'] ?? '' ) ) ?: 'fr';
		}
		$row = $this->fetchArticle( $lawKey, $reference, $language );
		// Accept the human form ("Article 24", "L 111-1", "L_111-1") as well
		// as the stored reference code ("24", "L111-1").
		$stripped = preg_replace( '/^\s*(?:Article|Art\.)\s*/iu', '', $reference ) ?? $reference;
		if ( $row === false && $stripped !== $reference && $stripped !== '' ) {
			$row = $this->fetchArticle( $lawKey, $stripped, $language );
		}
		if ( $row === false ) {
			$normalized = self::normalizeReference( $stripped );
			if ( $normalized !== $reference && $normalized !== '' ) {
				$row = $this->fetchArticle( $lawKey, $normalized, $language );
			}
		}
		return $row === false ? null : (array)$row;
	}

	/**
	 * The languages a law is stored in (the Special:Law language switch).
	 *
	 * @return string[]
	 */
	public function listLanguages( string $lawKey ): array {
		return $this->connections->getReplicaDatabase()->newSelectQueryBuilder()
			->select( 'language' )
			->distinct()
			->from( self::PREFIX . 'articles' )
			->where( [ 'law_key' => $lawKey ] )
			->orderBy( 'language', 'ASC' )
			->caller( __METHOD__ )
			->fetchFieldValues();
	}

	/**
	 * Every language present in the corpus (the Special:Law filter).
	 *
	 * @return string[]
	 */
	public function listAllLanguages(): array {
		$cacheKey = $this->cacheKey( 'languages', [] );
		$cached = $this->cache()->get( $cacheKey );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$languages = $this->connections->getReplicaDatabase()->newSelectQueryBuilder()
			->select( 'language' )
			->distinct()
			->from( self::PREFIX . 'laws' )
			->orderBy( 'language', 'ASC' )
			->caller( __METHOD__ )
			->fetchFieldValues();
		$languages = array_values( array_map( 'strval', $languages ) );
		$this->cache()->set( $cacheKey, $languages, 300 );
		return $languages;
	}

	/**
	 * The normalised reference code used for search and lookup: the
	 * "Article "/"Art. " prefix, spaces and underscores are removed.
	 */
	public static function normalizeReference( string $reference ): string {
		$ref = preg_replace( '/^\s*(?:Article|Art\.)\s*/iu', '', $reference ) ?? $reference;
		return preg_replace( '/[\s_]+/u', '', trim( $ref ) ) ?? $ref;
	}

	/**
	 * The searchable text of a law row (title, short title, official ids).
	 * The importer writes it; the FULLTEXT index reads it.
	 *
	 * @param array<string,mixed> $law
	 */
	public static function buildLawSearchText( array $law ): string {
		$parts = [];
		foreach ( [ 'title', 'short_title', 'law_key', 'number', 'nor' ] as $column ) {
			$value = trim( (string)( $law[$column] ?? '' ) );
			if ( $value !== '' ) {
				$parts[] = $value;
			}
		}
		return trim( preg_replace( '/\s+/u', ' ', implode( ' ', $parts ) ) ?? implode( ' ', $parts ) );
	}

	/**
	 * @return array<string,mixed>|false
	 */
	private function fetchArticle( string $lawKey, string $reference, string $language ) {
		return $this->connections->getReplicaDatabase()->newSelectQueryBuilder()
			->select( 'a.*, l.title AS law_title, l.nature AS law_nature, l.jurisdiction' )
			->from( self::PREFIX . 'articles', 'a' )
			->join( self::PREFIX . 'laws', 'l', 'l.law_key = a.law_key' )
			->where( [ 'a.law_key' => $lawKey, 'a.reference_code' => $reference, 'a.language' => $language ] )
			->caller( __METHOD__ )
			->fetchRow();
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public function listSections( string $lawKey ): array {
		return $this->rows( $this->connections->getReplicaDatabase()->newSelectQueryBuilder()
			->select( '*' )
			->from( self::PREFIX . 'sections' )
			->where( [ 'law_key' => $lawKey ] )
			->orderBy( 'sort_order', 'ASC' )
			->orderBy( 'section_id', 'ASC' )
			->caller( __METHOD__ ) );
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public function listArticles( string $lawKey, int $limit = 500, ?string $language = null ): array {
		$dbr = $this->connections->getReplicaDatabase();
		$qb = $dbr->newSelectQueryBuilder()
			->select( [
				'law_key', 'reference_code', 'language', 'article_id', 'section_id',
				'section_path', 'status', 'version_start', 'version_end', 'item_id',
				$dbr->buildSubstring( 'text', 1, 300 ) . ' AS snippet',
			] )
			->from( self::PREFIX . 'articles' )
			->where( [ 'law_key' => $lawKey ] )
			->orderBy( 'section_path', 'ASC' )
			->orderBy( 'reference_code', 'ASC' )
			->limit( $limit )
			->caller( __METHOD__ );
		if ( $language !== null && $language !== '' ) {
			$qb->where( [ 'language' => $language ] );
		}
		return $this->rows( $qb );
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public function listLaws( ?string $jurisdiction = null, int $limit = 200, int $offset = 0, ?string $source = null, ?string $language = null ): array {
		$qb = $this->connections->getReplicaDatabase()->newSelectQueryBuilder()
			->select( 'law_key, jurisdiction, language, title, short_title, nature, number, status, version_start, item_id, source' )
			->from( self::PREFIX . 'laws' )
			->orderBy( 'title', 'ASC' )
			->limit( $limit )
			->offset( $offset )
			->caller( __METHOD__ );
		if ( $jurisdiction !== null && $jurisdiction !== '' ) {
			$qb->where( [ 'jurisdiction' => $jurisdiction ] );
		}
		if ( $source !== null && $source !== '' ) {
			$qb->where( [ 'source' => $source ] );
		}
		if ( $language !== null && $language !== '' ) {
			$qb->where( [ 'language' => $language ] );
		}
		return $this->rows( $qb );
	}

	/**
	 * Law search over the official ids, the title prefix and the FULLTEXT
	 * search text. No leading-wildcard scan: the index is the fast path.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function searchLaws( string $query, ?string $jurisdiction = null, int $limit = 50, ?string $language = null ): array {
		$query = trim( $query );
		if ( $query === '' ) {
			return $this->listLaws( $jurisdiction, $limit, 0, null, $language );
		}
		$cacheKey = $this->cacheKey( 'laws', [ $query, $jurisdiction, $language, $limit ] );
		$cached = $this->cache()->get( $cacheKey );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$dbr = $this->connections->getReplicaDatabase();
		$exact = $dbr->expr( 'law_key', '=', $query )
			->or( 'number', '=', $query )
			->or( 'eli', '=', $query );
		$rows = $this->queryLaws( $dbr, $exact, $jurisdiction, $language, $limit );
		if ( $rows === [] ) {
			// Short names such as "AI Act" or "GDPR" are not words the token
			// index can always see ("AI" is below the minimum token length).
			// A bounded substring match on the short title is the reliable
			// path; it stays on the laws table.
			$substring = new LikeValue( $dbr->anyString(), $query, $dbr->anyString() );
			$rows = $this->queryLaws(
				$dbr,
				$dbr->expr( 'short_title', IExpression::LIKE, $substring ),
				$jurisdiction,
				$language,
				$limit
			);
		}
		if ( $rows === [] ) {
			$boolean = $this->booleanSearchQuery( $query );
			if ( $boolean !== '' ) {
				$rows = $this->queryLaws(
					$dbr,
					new RawSQLExpression(
						'MATCH(' . $dbr->addIdentifierQuotes( 'search_text' ) . ') AGAINST ('
						. $dbr->addQuotes( $boolean ) . ' IN BOOLEAN MODE)'
					),
					$jurisdiction,
					$language,
					$limit
				);
			}
		}
		if ( $rows === [] ) {
			$prefix = new LikeValue( $query, $dbr->anyString() );
			$rows = $this->queryLaws(
				$dbr,
				$dbr->expr( 'title', IExpression::LIKE, $prefix ),
				$jurisdiction,
				$language,
				$limit
			);
		}
		if ( $rows === [] ) {
			// Last resort for a substring the token index cannot see (a short
			// token or a piece of a word). Bounded to the laws table.
			$like = new LikeValue( $dbr->anyString(), $query, $dbr->anyString() );
			$match = $dbr->expr( 'title', IExpression::LIKE, $like )
				->or( 'short_title', IExpression::LIKE, $like )
				->or( 'number', IExpression::LIKE, $like )
				->or( 'nor', IExpression::LIKE, $like );
			$rows = $this->queryLaws( $dbr, $match, $jurisdiction, $language, $limit );
		}
		$this->cache()->set( $cacheKey, $rows, 300 );
		return $rows;
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	private function queryLaws( IDatabase $dbr, IExpression $match, ?string $jurisdiction, ?string $language, int $limit ): array {
		$qb = $dbr->newSelectQueryBuilder()
			->select( 'law_key, jurisdiction, language, title, short_title, nature, number, status, version_start, item_id, source' )
			->from( self::PREFIX . 'laws' )
			->where( $match )
			->orderBy( 'title', 'ASC' )
			->limit( $limit )
			->caller( __METHOD__ );
		if ( $jurisdiction !== null && $jurisdiction !== '' ) {
			$qb->where( [ 'jurisdiction' => $jurisdiction ] );
		}
		if ( $language !== null && $language !== '' ) {
			$qb->where( [ 'language' => $language ] );
		}
		return $this->rows( $qb );
	}

	/**
	 * A MySQL FULLTEXT boolean query: every token of 3+ characters is a
	 * required prefix. Operators are stripped so user input cannot inject
	 * boolean syntax.
	 */
	private function booleanSearchQuery( string $query ): string {
		$clean = preg_replace( '/[+\-><()~*"@]+/u', ' ', $query ) ?? $query;
		$terms = preg_split( '/\s+/u', trim( $clean ) ) ?: [];
		$parts = [];
		foreach ( $terms as $term ) {
			if ( mb_strlen( $term ) >= 3 ) {
				$parts[] = '+' . $term . '*';
			}
		}
		return implode( ' ', array_slice( $parts, 0, 8 ) );
	}

	private function cache() {
		return MediaWikiServices::getInstance()->getMainObjectStash();
	}

	/**
	 * @param array<int,mixed> $params
	 */
	private function cacheKey( string $kind, array $params ): string {
		return $this->cache()->makeKey(
			'EmbeddableContent',
			'law-search',
			$kind,
			sha1( (string)json_encode( $params ) )
		);
	}

	/**
	 * The cited provisions (articles with an item id), with their law's
	 * source. Used by the v1 text-repair script after a re-import.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function listCitedArticles( int $limit = 5000 ): array {
		$dbr = $this->connections->getReplicaDatabase();
		return $this->rows( $dbr->newSelectQueryBuilder()
			->select( 'a.law_key, a.reference_code, a.language, a.item_id, l.source, l.title AS law_title' )
			->from( self::PREFIX . 'articles', 'a' )
			->join( self::PREFIX . 'laws', 'l', 'l.law_key = a.law_key' )
			->where( $dbr->expr( 'a.item_id', '!=', null ) )
			->andWhere( $dbr->expr( 'a.item_id', '!=', '' ) )
			->limit( $limit )
			->caller( __METHOD__ ) );
	}

	/**
	 * Removes the historical rows a v1 LEGI import left behind (the LEGI
	 * tree carries every article version, and the old importer kept one row
	 * per reference without an in-force rule). Cited rows that now have a
	 * current version were upserted to VIGUEUR by the repair import, so this
	 * only drops references that no longer exist in force.
	 */
	public function pruneNonInForce( string $source ): int {
		$dbw = $this->connections->getPrimaryDatabase();
		$lawKeys = $dbw->newSelectQueryBuilder()
			->select( 'law_key' )
			->from( self::PREFIX . 'laws' )
			->where( [ 'source' => $source ] )
			->caller( __METHOD__ )
			->fetchFieldValues();
		$deleted = 0;
		foreach ( array_chunk( $lawKeys, 500 ) as $chunk ) {
			$dbw->newDeleteQueryBuilder()
				->delete( self::PREFIX . 'articles' )
				->where( [ 'law_key' => $chunk ] )
				->andWhere( $dbw->expr( 'status', '!=', 'VIGUEUR' ) )
				->andWhere( $dbw->expr( 'item_id', '=', null )->or( 'item_id', '=', '' ) )
				->caller( __METHOD__ )
				->execute();
			$deleted += $dbw->affectedRows();
		}
		return $deleted;
	}

	/**
	 * Article search. The reference code is searched as an index prefix
	 * (never as a leading-wildcard scan), then the law titles and snippets
	 * are fetched for the matches only.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function searchArticles( string $query, ?string $lawKey = null, int $limit = 50, ?string $language = null ): array {
		$query = trim( $query );
		if ( $query === '' ) {
			return [];
		}
		$cacheKey = $this->cacheKey( 'articles', [ $query, $lawKey, $language, $limit ] );
		$cached = $this->cache()->get( $cacheKey );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$dbr = $this->connections->getReplicaDatabase();
		$makeBase = static function () use ( $dbr, $lawKey, $language, $limit ) {
			$base = $dbr->newSelectQueryBuilder()
				->select( [
					'a.law_key', 'a.reference_code', 'a.language', 'a.article_id',
					'a.section_id', 'a.section_path', 'a.status', 'a.item_id',
				] )
				->from( self::PREFIX . 'articles', 'a' )
				->orderBy( 'a.reference_code', 'ASC' )
				->limit( $limit )
				->caller( __METHOD__ );
			if ( $lawKey !== null && $lawKey !== '' ) {
				$base->where( [ 'a.law_key' => $lawKey ] );
			}
			if ( $language !== null && $language !== '' ) {
				$base->where( [ 'a.language' => $language ] );
			}
			return $base;
		};
		$rows = [];
		foreach ( $this->referenceCandidates( $query ) as $candidate ) {
			$rows = $this->rows( $makeBase()->where( [ 'a.reference_code' => $candidate ] ) );
			if ( $rows === [] ) {
				$rows = $this->rows( $makeBase()->where( [
					$dbr->expr( 'a.reference_code', IExpression::LIKE, new LikeValue( $candidate, $dbr->anyString() ) ),
				] ) );
			}
			if ( $rows !== [] ) {
				break;
			}
		}
		$rows = $this->enrichArticles( $dbr, $rows );
		$this->cache()->set( $cacheKey, $rows, 300 );
		return $rows;
	}

	/**
	 * The reference forms a human may type, in priority order.
	 *
	 * @return string[]
	 */
	private function referenceCandidates( string $query ): array {
		$stripped = preg_replace( '/^\s*(?:Article|Art\.)\s*/iu', '', $query ) ?? $query;
		$stripped = trim( $stripped );
		$compact = self::normalizeReference( $stripped );
		$out = [];
		foreach ( [ $stripped, $compact ] as $candidate ) {
			if ( $candidate !== '' && !in_array( $candidate, $out, true ) ) {
				$out[] = $candidate;
			}
		}
		return $out;
	}

	/**
	 * Adds the law title/jurisdiction and the text snippet to article
	 * search rows without joining the text table in the search query.
	 *
	 * @param array<int,array<string,mixed>> $rows
	 * @return array<int,array<string,mixed>>
	 */
	private function enrichArticles( IDatabase $dbr, array $rows ): array {
		if ( $rows === [] ) {
			return $rows;
		}
		$lawKeys = array_values( array_unique( array_filter( array_column( $rows, 'law_key' ) ) ) );
		$laws = [];
		if ( $lawKeys !== [] ) {
			foreach ( $dbr->newSelectQueryBuilder()
				->select( [ 'law_key', 'title', 'jurisdiction' ] )
				->from( self::PREFIX . 'laws' )
				->where( [ 'law_key' => $lawKeys ] )
				->caller( __METHOD__ )
				->fetchResultSet() as $law ) {
				$laws[(string)$law->law_key] = (array)$law;
			}
		}
		$articleIds = array_values( array_unique( array_filter( array_column( $rows, 'article_id' ) ) ) );
		$snippets = [];
		if ( $articleIds !== [] ) {
			foreach ( $dbr->newSelectQueryBuilder()
				->select( [ 'article_id', $dbr->buildSubstring( 'text', 1, 300 ) . ' AS snippet' ] )
				->from( self::PREFIX . 'articles' )
				->where( [ 'article_id' => $articleIds ] )
				->caller( __METHOD__ )
				->fetchResultSet() as $article ) {
				$snippets[(string)$article->article_id] = (string)$article->snippet;
			}
		}
		foreach ( $rows as &$row ) {
			$law = $laws[(string)$row['law_key']] ?? [];
			$row['law_title'] = (string)( $law['title'] ?? '' );
			$row['jurisdiction'] = (string)( $law['jurisdiction'] ?? '' );
			$row['snippet'] = $snippets[(string)$row['article_id']] ?? '';
		}
		unset( $row );
		return $rows;
	}

	public function setLawItemId( string $lawKey, string $itemId ): void {
		$this->connections->getPrimaryDatabase()->update(
			self::PREFIX . 'laws',
			[ 'item_id' => $itemId, 'updated_at' => wfTimestamp( TS_MW ) ],
			[ 'law_key' => $lawKey ],
			__METHOD__
		);
	}

	public function setArticleItemId( string $lawKey, string $reference, string $language, string $itemId ): void {
		$this->connections->getPrimaryDatabase()->update(
			self::PREFIX . 'articles',
			[ 'item_id' => $itemId, 'updated_at' => wfTimestamp( TS_MW ) ],
			[ 'law_key' => $lawKey, 'reference_code' => $reference, 'language' => $language ],
			__METHOD__
		);
	}

	/**
	 * @param array<string,mixed> $stats
	 */
	public function createRun( string $runId, string $source, string $mode ): void {
		$this->connections->getPrimaryDatabase()->insert(
			self::PREFIX . 'runs',
			[
				'run_id' => $runId,
				'source' => $source,
				'mode' => $mode,
				'started_at' => wfTimestamp( TS_MW ),
				'status' => 'running',
			],
			__METHOD__
		);
	}

	/**
	 * @param array<string,mixed> $stats
	 */
	public function finishRun( string $runId, string $status, array $stats, ?string $error = null ): void {
		$this->connections->getPrimaryDatabase()->update(
			self::PREFIX . 'runs',
			[
				'finished_at' => wfTimestamp( TS_MW ),
				'status' => $status,
				'stats_json' => json_encode( $stats, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
				'error' => $error,
			],
			[ 'run_id' => $runId ],
			__METHOD__
		);
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	private function rows( $queryBuilder ): array {
		$out = [];
		foreach ( $queryBuilder->fetchResultSet() as $row ) {
			$out[] = (array)$row;
		}
		return $out;
	}

	/**
	 * @param array<string,mixed> $row
	 * @return array<string,mixed>
	 */
	private function withTimestamps( array $row, bool $inserting ): array {
		$now = wfTimestamp( TS_MW );
		$row['updated_at'] = $now;
		if ( $inserting && !isset( $row['created_at'] ) ) {
			$row['created_at'] = $now;
		}
		return $row;
	}

	/**
	 * The mutable column => VALUES(column) set for a multi-row upsert,
	 * excluding the row key and the columns an import must never clobber
	 * (item_id, created_at). MySQL/MariaDB's VALUES() references the row
	 * being inserted, so one statement carries every row's own values.
	 *
	 * @param array<string,mixed> $row
	 * @param string[] $exclude
	 * @return array<string,\Wikimedia\Rdbms\RawSQLValue>
	 */
	private function valueSet( array $row, array $exclude ): array {
		$dbw = $this->connections->getPrimaryDatabase();
		$out = [];
		foreach ( array_keys( $row ) as $column ) {
			if ( in_array( $column, $exclude, true ) ) {
				continue;
			}
			$out[$column] = new RawSQLValue(
				'VALUES(' . $dbw->addIdentifierQuotes( $column ) . ')'
			);
		}
		return $out;
	}
}
