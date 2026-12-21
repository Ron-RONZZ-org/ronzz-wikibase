<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\MoveCategory\Job;

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\ContentHandler;
use MediaWiki\Content\TextContent;
use MediaWiki\Extension\MoveCategory\BatchStore;
use MediaWiki\Extension\MoveCategory\CategoryLinkPattern;
use MediaWiki\Extension\MoveCategory\PreviewService;
use MediaWiki\JobQueue\Job as JobParent;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\Page\WikiPageFactory;
use MediaWiki\Permissions\PermissionManager;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\User\UserFactory;
use Wikimedia\Rdbms\IConnectionProvider;

/**
 * Rewrites one page for a MoveCategory batch and updates its item row so the
 * status page shows progress and exact failures.
 *
 * @license GPL-2.0-or-later
 */
class MoveCategoryJob extends JobParent {

	public function __construct(
		$command,
		$params,
		private readonly IConnectionProvider $connections,
		private readonly WikiPageFactory $wikiPageFactory,
		private readonly UserFactory $userFactory,
		private readonly PermissionManager $permissionManager,
	) {
		parent::__construct( 'moveCategory', $params );
	}

	public function run(): bool {
		$batchId = (int)( $this->params['batch_id'] ?? 0 );
		$itemId = (int)( $this->params['item_id'] ?? 0 );
		$store = new BatchStore( $this->connections );
		$item = $store->getItem( $itemId );
		$now = wfTimestamp( TS_MW );
		if ( $item === null || (int)$item['mci_batch_id'] !== $batchId ) {
			$this->error = 'moveCategory: batch item not found';
			return false;
		}
		if ( in_array( (string)$item['mci_status'], [ 'done', 'failed', 'skipped' ], true ) ) {
			return true;
		}
		$store->updateItem( $itemId, [
			'mci_status' => 'running',
			'mci_attempts' => (int)$item['mci_attempts'] + 1,
			'mci_updated' => $now,
		] );
		$store->refreshBatchState( $batchId, $now );

		try {
			$user = $this->userFactory->newFromId( (int)( $this->params['user_id'] ?? 0 ) );
			if ( !$user->isRegistered() ) {
				return $this->fail( $store, $batchId, $itemId, 'initiating user is no longer registered' );
			}
			if ( !$this->permissionManager->userCan( 'movecategory', $user, $this->title ) ) {
				return $this->fail( $store, $batchId, $itemId, 'movecategory permission is no longer valid' );
			}
			if ( !$this->permissionManager->userCan( 'edit', $user, $this->title ) ) {
				return $this->fail( $store, $batchId, $itemId, 'user may not edit this page' );
			}
			if ( $this->title === null || !$this->title->exists() ) {
				return $this->fail( $store, $batchId, $itemId, 'page no longer exists' );
			}
			$wikiPage = $this->wikiPageFactory->newFromTitle( $this->title );
			$revision = $wikiPage->getRevisionRecord();
			if ( $revision === null ) {
				return $this->fail( $store, $batchId, $itemId, 'page has no revision' );
			}
			$content = $revision->getContent( SlotRecord::MAIN );
			if ( !$content instanceof TextContent ) {
				return $this->fail( $store, $batchId, $itemId, 'page main slot is not text content' );
			}
			$result = CategoryLinkPattern::replace(
				$content->getText(),
				(string)( $this->params['pattern'] ?? '' ),
				(string)( $this->params['to_title'] ?? '' )
			);
			if ( $result['count'] === 0 ) {
				return $this->markDone( $store, $batchId, $itemId );
			}
			$updater = $wikiPage->newPageUpdater( $user );
			$updater->setContent(
				SlotRecord::MAIN,
				ContentHandler::makeContent( $result['text'], $this->title, $content->getModel() )
			);
			$updater->addTag( 'movecategory' );
			$summary = CommentStoreComment::newUnsavedComment(
				(string)( $this->params['edit_summary'] ?? 'Category move' )
			);
			$saveStatus = $updater->saveRevision( $summary, EDIT_MINOR );
			if ( !$saveStatus->isOK() ) {
				return $this->fail(
					$store,
					$batchId,
					$itemId,
					'save failed: ' . PreviewService::statusText( $saveStatus )
				);
			}
			return $this->markDone( $store, $batchId, $itemId );
		} catch ( \Throwable $e ) {
			LoggerFactory::getInstance( 'MoveCategory' )->error(
				'MoveCategory job failed for batch {batch} item {item}: {error}',
				[
					'batch' => $batchId,
					'item' => $itemId,
					'error' => $e->getMessage(),
					'exception' => $e,
				]
			);
			return $this->fail( $store, $batchId, $itemId, $e->getMessage() );
		}
	}

	private function markDone( BatchStore $store, int $batchId, int $itemId ): bool {
		$now = wfTimestamp( TS_MW );
		$store->updateItem( $itemId, [
			'mci_status' => 'done',
			'mci_error' => null,
			'mci_updated' => $now,
		] );
		$store->refreshBatchState( $batchId, $now );
		return true;
	}

	private function fail( BatchStore $store, int $batchId, int $itemId, string $error ): bool {
		$now = wfTimestamp( TS_MW );
		$error = mb_substr( trim( $error ), 0, 1000 );
		$store->updateItem( $itemId, [
			'mci_status' => 'failed',
			'mci_error' => $error,
			'mci_updated' => $now,
		] );
		$store->refreshBatchState( $batchId, $now );
		$this->error = 'moveCategory: ' . $error;
		// The failure is recorded on the status page; do not retry endlessly.
		return true;
	}
}
