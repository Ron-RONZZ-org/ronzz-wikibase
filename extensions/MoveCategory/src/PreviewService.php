<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\MoveCategory;

use MediaWiki\Config\Config;
use MediaWiki\Extension\ReplaceText\Search;
use MediaWiki\Language\Language;
use MediaWiki\Page\MovePageFactory;
use MediaWiki\Permissions\Authority;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IConnectionProvider;

/**
 * Read-only validation, member counts and wikitext search for the
 * Special:MoveCategory preview. The actual edits happen in MoveCategoryJob.
 *
 * @license GPL-2.0-or-later
 */
final class PreviewService {

	public function __construct(
		private readonly IConnectionProvider $connections,
		private readonly Config $config,
		private readonly MovePageFactory $movePageFactory,
		private readonly Language $contentLanguage
	) {
	}

	public function parseCategory( string $raw ): ?Title {
		$raw = trim( $raw );
		if ( $raw === '' ) {
			return null;
		}
		$title = Title::newFromText( $raw, NS_CATEGORY );
		if ( $title === null || $title->getNamespace() !== NS_CATEGORY || $title->getText() === '' ) {
			return null;
		}
		return $title;
	}

	/**
	 * @param int[] $namespaceIds
	 * @return array<string,mixed>
	 */
	public function build(
		Title $from,
		Title $to,
		array $namespaceIds,
		string $reason,
		Authority $user
	): array {
		$errors = [];
		$warnings = [];
		$fromKey = $from->getDBkey();
		$toKey = $to->getDBkey();

		if ( $from->equals( $to ) ) {
			$errors[] = [ 'key' => 'movecategory-error-same' ];
		}
		if ( $namespaceIds === [] ) {
			$errors[] = [ 'key' => 'movecategory-error-no-namespaces' ];
		}

		$sourcePageExists = $from->exists();
		$memberCounts = $this->memberCounts( $fromKey );
		$memberTotal = array_sum( $memberCounts );
		$targetMembers = array_sum( $this->memberCounts( $toKey ) );

		if ( !$sourcePageExists && $memberTotal === 0 ) {
			$errors[] = [ 'key' => 'movecategory-error-source-missing', 'params' => [ $from->getPrefixedText() ] ];
		}
		if ( $to->exists() ) {
			$errors[] = [ 'key' => 'movecategory-error-target-exists', 'params' => [ $to->getPrefixedText() ] ];
		} elseif ( $targetMembers > 0 ) {
			$errors[] = [ 'key' => 'movecategory-error-target-members', 'params' => [ $to->getPrefixedText() ] ];
		}
		if ( $sourcePageExists ) {
			$movePage = $this->movePageFactory->newMovePage( $from, $to );
			$status = $movePage->isValidMove();
			$status->merge( $movePage->authorizeMove( $user, $reason ) );
			if ( !$status->isOK() ) {
				$errors[] = [
					'key' => 'movecategory-error-move-invalid',
					'params' => [ self::statusText( $status ) ],
				];
			}
		}
		if ( !$sourcePageExists ) {
			$warnings[] = [ 'key' => 'movecategory-warning-no-source-page', 'params' => [ $from->getPrefixedText() ] ];
		}

		$pattern = CategoryLinkPattern::build( $from->getText(), $this->categoryNamespaceNames() );
		$matches = [];
		$truncated = false;
		$limit = max( 1, (int)$this->config->get( 'MoveCategoryPageLimit' ) );
		if ( $errors === [] ) {
			try {
				$search = new Search( $this->config, $this->connections );
				$res = $search->doSearchQuery( $pattern, $namespaceIds, null, null, $limit + 1, true );
				foreach ( $res as $row ) {
					if ( count( $matches ) >= $limit ) {
						$truncated = true;
						break;
					}
					$title = Title::makeTitleSafe( (int)$row->page_namespace, (string)$row->page_title );
					if ( $title === null ) {
						continue;
					}
					$matches[] = [
						'page_id' => (int)$row->page_id,
						'namespace' => $title->getNamespace(),
						'title' => $title->getDBkey(),
						'prefixed' => $title->getPrefixedText(),
						'snippet' => CategoryLinkPattern::snippet( (string)$row->old_text, $pattern ),
						'editable' => $user->probablyCan( 'edit', $title ),
					];
				}
			} catch ( \Throwable $e ) {
				$errors[] = [
					'key' => 'movecategory-error-search',
					'params' => [ $e->getMessage() ],
				];
			}
		}
		if ( $truncated ) {
			$errors[] = [ 'key' => 'movecategory-error-limit', 'params' => [ $limit ] ];
		}

		$matchedIds = [];
		foreach ( $matches as $match ) {
			$matchedIds[$match['page_id']] = true;
		}
		$memberSample = $this->memberSample( $fromKey );
		$unmatchedMembers = [];
		foreach ( $memberSample as $member ) {
			if ( !isset( $matchedIds[$member['page_id']] ) ) {
				$unmatchedMembers[] = $member;
				if ( count( $unmatchedMembers ) >= 20 ) {
					break;
				}
			}
		}
		if ( $memberTotal > count( $matches ) || $unmatchedMembers !== [] ) {
			$warnings[] = [
				'key' => 'movecategory-warning-unmatched-members',
				'params' => [ $memberTotal, count( $matches ) ],
			];
		}

		$ids = array_keys( $matchedIds );
		sort( $ids );
		$hash = hash( 'sha256', (string)json_encode( [
			$fromKey,
			$toKey,
			$namespaceIds,
			$ids,
			$memberTotal,
		] ) );

		return [
			'errors' => $errors,
			'warnings' => $warnings,
			'from' => $from,
			'to' => $to,
			'pattern' => $pattern,
			'matches' => $matches,
			'memberCounts' => $memberCounts,
			'memberTotal' => $memberTotal,
			'unmatchedMembers' => $unmatchedMembers,
			'sourcePageExists' => $sourcePageExists,
			'truncated' => $truncated,
			'hash' => $hash,
		];
	}

	/** @return array<string,int> */
	public function memberCounts( string $categoryDbKey ): array {
		$counts = [];
		$res = $this->connections->getReplicaDatabase()->newSelectQueryBuilder()
			->select( [ 'cl_type', 'COUNT(*) AS cnt' ] )
			->from( 'categorylinks' )
			->join( 'linktarget', null, 'cl_target_id = lt_id' )
			->where( [ 'lt_namespace' => NS_CATEGORY, 'lt_title' => $categoryDbKey ] )
			->groupBy( 'cl_type' )
			->caller( __METHOD__ )
			->fetchResultSet();
		foreach ( $res as $row ) {
			$counts[(string)$row->cl_type] = (int)$row->cnt;
		}
		return $counts;
	}

	/** @return array<int,array{page_id:int,namespace:int,title:string}> */
	private function memberSample( string $categoryDbKey ): array {
		$rows = [];
		$res = $this->connections->getReplicaDatabase()->newSelectQueryBuilder()
			->select( [ 'page_id', 'page_namespace', 'page_title' ] )
			->from( 'categorylinks' )
			->join( 'linktarget', null, 'cl_target_id = lt_id' )
			->join( 'page', null, 'cl_from = page_id' )
			->where( [ 'lt_namespace' => NS_CATEGORY, 'lt_title' => $categoryDbKey ] )
			->orderBy( [ 'page_namespace', 'page_title' ] )
			->limit( 500 )
			->caller( __METHOD__ )
			->fetchResultSet();
		foreach ( $res as $row ) {
			$rows[] = [
				'page_id' => (int)$row->page_id,
				'namespace' => (int)$row->page_namespace,
				'title' => (string)$row->page_title,
			];
		}
		return $rows;
	}

	/** @return string[] */
	public function categoryNamespaceNames(): array {
		$names = [ 'Category' ];
		$nsText = $this->contentLanguage->getNsText( NS_CATEGORY );
		if ( is_string( $nsText ) && $nsText !== '' ) {
			$names[] = $nsText;
		}
		foreach ( $this->contentLanguage->getNamespaceAliases() as $alias => $id ) {
			if ( (int)$id === NS_CATEGORY ) {
				$names[] = (string)$alias;
			}
		}
		return array_values( array_unique( $names ) ) ?: [ 'Category' ];
	}

	public static function statusText( \StatusValue $status ): string {
		$parts = [];
		foreach ( $status->getMessages() as $specifier ) {
			$msg = \MediaWiki\Message\Message::newFromSpecifier( $specifier );
			$parts[] = trim( $msg->inLanguage( 'en' )->plain() );
		}
		$parts = array_values( array_filter( array_unique( $parts ) ) );
		return $parts === [] ? 'invalid category move' : implode( '; ', $parts );
	}
}
