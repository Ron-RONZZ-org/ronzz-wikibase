<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\MoveCategory;

use Wikimedia\Rdbms\IConnectionProvider;

/**
 * Persistence for category-move batches and their per-page items.
 *
 * Admin-only, low-volume status queries use the primary database so the
 * status page reflects jobs immediately after they finish.
 *
 * @license GPL-2.0-or-later
 */
final class BatchStore {

	private const BATCH = 'movecategory_batch';
	private const ITEM = 'movecategory_item';

	public function __construct( private readonly IConnectionProvider $connections ) {
	}

	/**
	 * @param array<string,mixed> $batch
	 * @param array<int,array<string,mixed>> $items
	 * @return int New batch id
	 */
	public function createBatch( array $batch, array $items ): int {
		$dbw = $this->connections->getPrimaryDatabase();
		$dbw->startAtomic( __METHOD__ );
		try {
			$dbw->insert( self::BATCH, $batch, __METHOD__ );
			$batchId = (int)$dbw->insertId();
			foreach ( $items as $item ) {
				$item['mci_batch_id'] = $batchId;
				$dbw->insert( self::ITEM, $item, __METHOD__ );
			}
			$dbw->endAtomic( __METHOD__ );
		} catch ( \Throwable $e ) {
			$dbw->cancelAtomic( __METHOD__ );
			throw $e;
		}
		return $batchId;
	}

	/** @return array<string,mixed>|null */
	public function getBatch( int $batchId ): ?array {
		$row = $this->connections->getPrimaryDatabase()->newSelectQueryBuilder()
			->select( '*' )
			->from( self::BATCH )
			->where( [ 'mcb_id' => $batchId ] )
			->caller( __METHOD__ )
			->fetchRow();
		return $row === false ? null : (array)$row;
	}

	/** @return array<int,array<string,mixed>> */
	public function listBatches( int $limit = 50 ): array {
		$rows = [];
		$res = $this->connections->getPrimaryDatabase()->newSelectQueryBuilder()
			->select( '*' )
			->from( self::BATCH )
			->orderBy( 'mcb_id', 'DESC' )
			->limit( $limit )
			->caller( __METHOD__ )
			->fetchResultSet();
		foreach ( $res as $row ) {
			$rows[] = (array)$row;
		}
		return $rows;
	}

	/** @return array<string,mixed>|null */
	public function getItem( int $itemId ): ?array {
		$row = $this->connections->getPrimaryDatabase()->newSelectQueryBuilder()
			->select( '*' )
			->from( self::ITEM )
			->where( [ 'mci_id' => $itemId ] )
			->caller( __METHOD__ )
			->fetchRow();
		return $row === false ? null : (array)$row;
	}

	/** @return array<int,array<string,mixed>> */
	public function getItems( int $batchId ): array {
		$rows = [];
		$res = $this->connections->getPrimaryDatabase()->newSelectQueryBuilder()
			->select( '*' )
			->from( self::ITEM )
			->where( [ 'mci_batch_id' => $batchId ] )
			->orderBy( 'mci_id', 'ASC' )
			->caller( __METHOD__ )
			->fetchResultSet();
		foreach ( $res as $row ) {
			$rows[] = (array)$row;
		}
		return $rows;
	}

	/** @return array<string,int> status => count */
	public function countItemsByStatus( int $batchId ): array {
		$counts = [];
		$res = $this->connections->getPrimaryDatabase()->newSelectQueryBuilder()
			->select( [ 'mci_status', 'COUNT(*) AS cnt' ] )
			->from( self::ITEM )
			->where( [ 'mci_batch_id' => $batchId ] )
			->groupBy( 'mci_status' )
			->caller( __METHOD__ )
			->fetchResultSet();
		foreach ( $res as $row ) {
			$counts[(string)$row->mci_status] = (int)$row->cnt;
		}
		return $counts;
	}

	/** @param array<string,mixed> $fields */
	public function updateBatch( int $batchId, array $fields ): void {
		$this->connections->getPrimaryDatabase()->update(
			self::BATCH,
			$fields,
			[ 'mcb_id' => $batchId ],
			__METHOD__
		);
	}

	/** @param array<string,mixed> $fields */
	public function updateItem( int $itemId, array $fields ): void {
		$this->connections->getPrimaryDatabase()->update(
			self::ITEM,
			$fields,
			[ 'mci_id' => $itemId ],
			__METHOD__
		);
	}

	public function markPendingItemsQueued( int $batchId, string $now ): int {
		$dbw = $this->connections->getPrimaryDatabase();
		$dbw->update(
			self::ITEM,
			[ 'mci_status' => 'queued', 'mci_updated' => $now ],
			[ 'mci_batch_id' => $batchId, 'mci_status' => 'pending' ],
			__METHOD__
		);
		return $dbw->affectedRows();
	}

	/**
	 * Recompute the batch's running/finished state from its items.
	 * Never overrides a `failed` batch (for example, a failed category move).
	 */
	public function refreshBatchState( int $batchId, string $now ): string {
		$batch = $this->getBatch( $batchId );
		if ( $batch === null ) {
			return 'failed';
		}
		$current = (string)$batch['mcb_status'];
		if ( $current === 'failed' ) {
			return $current;
		}
		$counts = $this->countItemsByStatus( $batchId );
		$active = ( $counts['pending'] ?? 0 ) + ( $counts['queued'] ?? 0 ) + ( $counts['running'] ?? 0 );
		if ( $active > 0 ) {
			$fields = [ 'mcb_status' => 'running' ];
			if ( empty( $batch['mcb_started'] ) ) {
				$fields['mcb_started'] = $now;
			}
			$this->updateBatch( $batchId, $fields );
			return 'running';
		}
		$errors = ( $counts['failed'] ?? 0 ) + ( $counts['skipped'] ?? 0 );
		$status = $errors > 0 ? 'completed_with_errors' : 'completed';
		$this->updateBatch( $batchId, [
			'mcb_status' => $status,
			'mcb_finished' => $now,
		] );
		return $status;
	}
}
