<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\MoveCategory;

use MediaWiki\Html\Html;
use MediaWiki\MediaWikiServices;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Title\Title;

/**
 * Renders the batch status page and the recent-batches table.
 *
 * @license GPL-2.0-or-later
 */
final class StatusView {

	public function __construct(
		private readonly SpecialPage $page,
		private readonly BatchStore $store
	) {
	}

	public function renderStatus( int $batchId ): void {
		$out = $this->page->getOutput();
		$batch = $this->store->getBatch( $batchId );
		if ( $batch === null ) {
			$out->addWikiMsg( 'movecategory-status-missing', $batchId );
			return;
		}
		$out->setPageTitle( $this->page->msg( 'movecategory-status-title', $batchId )->text() );
		$items = $this->store->getItems( $batchId );
		$counts = $this->store->countItemsByStatus( $batchId );
		$active = ( $counts['pending'] ?? 0 ) + ( $counts['queued'] ?? 0 ) +
			( $counts['running'] ?? 0 ) > 0;
		$from = Title::makeTitle( NS_CATEGORY, (string)$batch['mcb_from_title'] );
		$to = Title::makeTitle( NS_CATEGORY, (string)$batch['mcb_to_title'] );
		$fromLink = $from !== null ? $this->page->getLinkRenderer()->makeLink( $from ) : '';
		$toLink = $to !== null ? $this->page->getLinkRenderer()->makeLink( $to ) : '';
		$userFactory = MediaWikiServices::getInstance()->getUserFactory();
		$performer = $userFactory->newFromId( (int)$batch['mcb_user_id'] );

		$out->addHTML( Html::openElement( 'div', [
			'class' => 'movecategory-status',
			'data-movecategory-active' => $active ? '1' : '0',
		] ) );
		$out->addHTML( '<table class="wikitable movecategory-summary">' );
		$this->summaryRow( 'movecategory-status-from', $fromLink, true );
		$this->summaryRow( 'movecategory-status-to', $toLink, true );
		$this->summaryRow( 'movecategory-status-batch', $this->statusLabel( (string)$batch['mcb_status'] ) );
		$this->summaryRow( 'movecategory-status-move', $this->statusLabel( (string)$batch['mcb_move_status'] ) );
		if ( !empty( $batch['mcb_error'] ) ) {
			$this->summaryRow( 'movecategory-status-error', (string)$batch['mcb_error'] );
		}
		$this->summaryRow( 'movecategory-status-by', $performer->getName() );
		$this->summaryRow( 'movecategory-status-reason', (string)$batch['mcb_reason'] );
		$this->summaryRow( 'movecategory-status-created', $this->formatTimestamp( $batch['mcb_created'] ) );
		$this->summaryRow( 'movecategory-status-started', $this->formatTimestamp( $batch['mcb_started'] ) );
		$this->summaryRow( 'movecategory-status-finished', $this->formatTimestamp( $batch['mcb_finished'] ) );
		$out->addHTML( '</table>' );

		$countParts = [];
		foreach ( [ 'pending', 'queued', 'running', 'done', 'failed', 'skipped' ] as $status ) {
			if ( isset( $counts[$status] ) ) {
				$countParts[] = $this->statusLabel( $status ) . ': ' . $counts[$status];
			}
		}
		$out->addHTML( Html::element( 'p', [], implode( ', ', $countParts ) ) );
		if ( $active ) {
			$out->addHTML( Html::element( 'p', [ 'class' => 'movecategory-note' ],
				$this->page->msg( 'movecategory-status-refresh' )->text() ) );
		}
		if ( $items !== [] ) {
			$rows = '';
			foreach ( $items as $item ) {
				$title = Title::makeTitleSafe( (int)$item['mci_namespace'], (string)$item['mci_title'] );
				$link = $title !== null
					? $this->page->getLinkRenderer()->makeLink( $title )
					: htmlspecialchars( (string)$item['mci_title'] );
				$rows .= Html::rawElement( 'tr', [],
					Html::rawElement( 'td', [], $link ) .
					Html::element( 'td', [], $this->statusLabel( (string)$item['mci_status'] ) ) .
					Html::element( 'td', [], (string)$item['mci_attempts'] ) .
					Html::element( 'td', [], (string)( $item['mci_error'] ?? '' ) )
				);
			}
			$out->addHTML( Html::rawElement( 'table', [ 'class' => 'wikitable movecategory-items' ],
				Html::rawElement( 'tr', [],
					Html::element( 'th', [], $this->page->msg( 'movecategory-col-page' )->text() ) .
					Html::element( 'th', [], $this->page->msg( 'movecategory-col-status' )->text() ) .
					Html::element( 'th', [], $this->page->msg( 'movecategory-col-attempts' )->text() ) .
					Html::element( 'th', [], $this->page->msg( 'movecategory-col-error' )->text() )
				) . $rows
			) );
		} else {
			$out->addHTML( Html::element( 'p', [],
				$this->page->msg( 'movecategory-status-no-items' )->text() ) );
		}
		$out->addHTML( Html::rawElement( 'p', [], Html::element( 'a', [
			'href' => $this->page->getPageTitle()->getLocalURL(),
		], $this->page->msg( 'movecategory-back' )->text() ) ) );
		$out->addHTML( Html::closeElement( 'div' ) );
	}

	public function renderRecent(): void {
		$batches = $this->store->listBatches( 50 );
		if ( $batches === [] ) {
			return;
		}
		$out = $this->page->getOutput();
		$out->addHTML( Html::rawElement( 'h2', [],
			$this->page->msg( 'movecategory-recent-heading' )->escaped() ) );
		$rows = '';
		foreach ( $batches as $batch ) {
			$id = (int)$batch['mcb_id'];
			$statusTitle = SpecialPage::getTitleFor( 'MoveCategory', (string)$id );
			$from = Title::makeTitle( NS_CATEGORY, (string)$batch['mcb_from_title'] );
			$to = Title::makeTitle( NS_CATEGORY, (string)$batch['mcb_to_title'] );
			$counts = $this->store->countItemsByStatus( $id );
			$rows .= Html::rawElement( 'tr', [],
				Html::rawElement( 'td', [],
					$this->page->getLinkRenderer()->makeLink( $statusTitle, (string)$id ) ) .
				Html::rawElement( 'td', [],
					$from !== null ? $this->page->getLinkRenderer()->makeLink( $from ) : '' ) .
				Html::rawElement( 'td', [],
					$to !== null ? $this->page->getLinkRenderer()->makeLink( $to ) : '' ) .
				Html::element( 'td', [], $this->statusLabel( (string)$batch['mcb_status'] ) ) .
				Html::element( 'td', [], (string)array_sum( $counts ) ) .
				Html::element( 'td', [], $this->formatTimestamp( $batch['mcb_created'] ) )
			);
		}
		$out->addHTML( Html::rawElement( 'table', [ 'class' => 'wikitable movecategory-batches' ],
			Html::rawElement( 'tr', [],
				Html::element( 'th', [], $this->page->msg( 'movecategory-col-batch' )->text() ) .
				Html::element( 'th', [], $this->page->msg( 'movecategory-from-label' )->text() ) .
				Html::element( 'th', [], $this->page->msg( 'movecategory-to-label' )->text() ) .
				Html::element( 'th', [], $this->page->msg( 'movecategory-col-status' )->text() ) .
				Html::element( 'th', [], $this->page->msg( 'movecategory-col-items' )->text() ) .
				Html::element( 'th', [], $this->page->msg( 'movecategory-status-created' )->text() )
			) . $rows
		) );
	}

	private function summaryRow( string $labelKey, string $html, bool $isHtml = false ): void {
		$this->page->getOutput()->addHTML( Html::rawElement( 'tr', [],
			Html::element( 'th', [], $this->page->msg( $labelKey )->text() ) .
			Html::rawElement( 'td', [], $isHtml ? $html : htmlspecialchars( $html ) )
		) );
	}

	private function statusLabel( string $status ): string {
		$key = 'movecategory-status-' . str_replace( '_', '-', $status );
		$msg = $this->page->msg( $key );
		return $msg->isDisabled() ? $status : $msg->text();
	}

	private function formatTimestamp( $timestamp ): string {
		if ( !$timestamp ) {
			return '—';
		}
		return $this->page->getLanguage()->timeanddate( (string)$timestamp );
	}
}
