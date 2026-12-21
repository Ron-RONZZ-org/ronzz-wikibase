<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\MoveCategory\Special;

use MediaWiki\Extension\MoveCategory\BatchStore;
use MediaWiki\Extension\MoveCategory\PreviewService;
use MediaWiki\Extension\MoveCategory\PreviewView;
use MediaWiki\Extension\MoveCategory\StatusView;
use MediaWiki\Html\Html;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\Logging\ManualLogEntry;
use MediaWiki\MediaWikiServices;
use MediaWiki\Page\MovePageFactory;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Title\Title;

/**
 * Special:MoveCategory — sysop category rename with dry-run preview,
 * ReplaceText-compatible wikitext rewriting, and a batch status page.
 *
 * @license GPL-2.0-or-later
 */
final class SpecialMoveCategory extends SpecialPage {

	private BatchStore $store;
	private PreviewService $preview;
	private MovePageFactory $movePageFactory;

	public function __construct() {
		parent::__construct( 'MoveCategory' );
	}

	/** @inheritDoc */
	public function getRestriction(): string {
		return 'movecategory';
	}

	/** @inheritDoc */
	public function doesWrites(): bool {
		return true;
	}

	public function getDescription() {
		return $this->msg( 'movecategory-title' );
	}

	protected function getGroupName(): string {
		return 'maintenance';
	}

	/** @inheritDoc */
	public function execute( $par ) {
		$this->checkPermissions();
		$this->setHeaders();
		$out = $this->getOutput();
		$out->addModules( 'ext.movecategory' );
		$out->addModuleStyles( 'ext.movecategory' );

		$services = MediaWikiServices::getInstance();
		$connections = $services->getConnectionProvider();
		$this->movePageFactory = $services->getMovePageFactory();
		$this->store = new BatchStore( $connections );
		$this->preview = new PreviewService(
			$connections,
			$services->getMainConfig(),
			$this->movePageFactory,
			$services->getContentLanguage()
		);

		$par = trim( (string)$par );
		if ( $par !== '' ) {
			if ( ctype_digit( $par ) ) {
				( new StatusView( $this, $this->store ) )->renderStatus( (int)$par );
			} else {
				$out->addWikiMsg( 'movecategory-error-bad-batch' );
			}
			return;
		}

		switch ( $this->getRequest()->getVal( 'wpAction', '' ) ) {
			case 'preview':
				$this->handlePreview();
				break;
			case 'confirm':
				$this->handleConfirm();
				break;
			default:
				$this->renderMain();
		}
	}

	private function handlePreview(): void {
		$request = $this->getRequest();
		if ( !$this->tokenOk() ) {
			$this->renderMain( null, 'movecategory-error-session' );
			return;
		}
		$from = $this->preview->parseCategory( (string)$request->getVal( 'wpFrom', '' ) );
		$to = $this->preview->parseCategory( (string)$request->getVal( 'wpTo', '' ) );
		if ( $from === null || $to === null ) {
			$this->renderMain(
				$this->prefillFromRequest(),
				$from === null ? 'movecategory-error-bad-source' : 'movecategory-error-bad-target'
			);
			return;
		}
		$namespaceIds = $this->selectedNamespaceIds();
		$reason = $this->reasonFor( $from, $to );
		$preview = $this->preview->build( $from, $to, $namespaceIds, $reason, $this->getAuthority() );
		( new PreviewView( $this ) )->render( $preview, $namespaceIds, $reason );
	}

	private function handleConfirm(): void {
		if ( !$this->tokenOk() ) {
			$this->renderMain( $this->prefillFromRequest(), 'movecategory-error-session' );
			return;
		}
		if ( !$this->getRequest()->getBool( 'wpConfirm' ) ) {
			$this->renderMain( $this->prefillFromRequest(), 'movecategory-error-confirm' );
			return;
		}
		$from = $this->preview->parseCategory( (string)$this->getRequest()->getVal( 'wpFrom', '' ) );
		$to = $this->preview->parseCategory( (string)$this->getRequest()->getVal( 'wpTo', '' ) );
		if ( $from === null || $to === null ) {
			$this->renderMain( $this->prefillFromRequest(), 'movecategory-error-bad-titles' );
			return;
		}
		$namespaceIds = $this->selectedNamespaceIds();
		$reason = $this->reasonFor( $from, $to );
		$preview = $this->preview->build( $from, $to, $namespaceIds, $reason, $this->getAuthority() );
		if ( $preview['errors'] !== [] ) {
			( new PreviewView( $this ) )->render( $preview, $namespaceIds, $reason );
			return;
		}
		$postedHash = (string)$this->getRequest()->getVal( 'wpPreviewHash', '' );
		if ( !hash_equals( (string)$preview['hash'], $postedHash ) ) {
			( new PreviewView( $this ) )->render(
				$preview,
				$namespaceIds,
				$reason,
				'movecategory-error-preview-changed'
			);
			return;
		}
		$this->startBatch( $preview, $namespaceIds, $reason );
	}

	/** @param array<string,mixed> $preview */
	private function startBatch( array $preview, array $namespaceIds, string $reason ): void {
		$user = $this->getUser();
		$from = $preview['from'];
		$to = $preview['to'];
		$now = wfTimestamp( TS_MW );
		$items = [];
		foreach ( $preview['matches'] as $match ) {
			$editable = (bool)$match['editable'];
			$items[] = [
				'mci_page_id' => (int)$match['page_id'],
				'mci_namespace' => (int)$match['namespace'],
				'mci_title' => (string)$match['title'],
				'mci_status' => $editable ? 'pending' : 'skipped',
				'mci_attempts' => 0,
				'mci_error' => $editable ? null : 'user may not edit this page',
				'mci_updated' => $now,
			];
		}
		$hasSourcePage = (bool)$preview['sourcePageExists'];
		$batchRow = [
			'mcb_from_title' => $from->getDBkey(),
			'mcb_to_title' => $to->getDBkey(),
			'mcb_user_id' => $user->getId(),
			'mcb_reason' => mb_strcut( $reason, 0, 500, 'UTF-8' ),
			'mcb_status' => $hasSourcePage ? 'moving' : 'queued',
			'mcb_move_status' => $hasSourcePage ? 'pending' : 'no_source_page',
			'mcb_move_error' => null,
			'mcb_error' => null,
			'mcb_options' => (string)json_encode( [
				'namespaces' => $namespaceIds,
				'pattern' => $preview['pattern'],
			] ),
			'mcb_created' => $now,
			'mcb_started' => null,
			'mcb_finished' => null,
		];
		try {
			$batchId = $this->store->createBatch( $batchRow, $items );
		} catch ( \Throwable $e ) {
			$this->getOutput()->addHTML( Html::errorBox( htmlspecialchars( $e->getMessage() ) ) );
			return;
		}

		$moveError = null;
		if ( $hasSourcePage ) {
			try {
				$movePage = $this->movePageFactory->newMovePage( $from, $to );
				$status = $movePage->isValidMove();
				$status->merge( $movePage->authorizeMove( $user, $reason ) );
				if ( $status->isOK() ) {
					$status = $movePage->move( $user, $reason, false );
				}
				if ( !$status->isOK() ) {
					$moveError = PreviewService::statusText( $status );
				}
			} catch ( \Throwable $e ) {
				$moveError = $e->getMessage();
			}
		}
		if ( $moveError !== null ) {
			$finished = wfTimestamp( TS_MW );
			$this->store->updateBatch( $batchId, [
				'mcb_status' => 'failed',
				'mcb_move_status' => 'move_failed',
				'mcb_move_error' => mb_substr( $moveError, 0, 1000 ),
				'mcb_error' => mb_substr( $moveError, 0, 1000 ),
				'mcb_finished' => $finished,
			] );
			foreach ( $this->store->getItems( $batchId ) as $item ) {
				if ( $item['mci_status'] === 'pending' ) {
					$this->store->updateItem( (int)$item['mci_id'], [
						'mci_status' => 'skipped',
						'mci_error' => 'category page move failed',
						'mci_updated' => $finished,
					] );
				}
			}
			$this->redirectToBatch( $batchId );
			return;
		}
		if ( $hasSourcePage ) {
			$this->store->updateBatch( $batchId, [
				'mcb_status' => 'queued',
				'mcb_move_status' => 'moved',
			] );
		}

		$items = $this->store->getItems( $batchId );
		$pending = array_values( array_filter(
			$items,
			static fn ( array $item ): bool => $item['mci_status'] === 'pending'
		) );
		if ( $pending !== [] ) {
			$this->store->markPendingItemsQueued( $batchId, wfTimestamp( TS_MW ) );
			$jobFactory = MediaWikiServices::getInstance()->getJobFactory();
			$jobQueueGroup = MediaWikiServices::getInstance()->getJobQueueGroup();
			$jobs = [];
			foreach ( $pending as $item ) {
				$jobs[] = $jobFactory->newJob( 'moveCategory', [
					'batch_id' => $batchId,
					'item_id' => (int)$item['mci_id'],
					'user_id' => $user->getId(),
					'namespace' => (int)$item['mci_namespace'],
					'title' => (string)$item['mci_title'],
					'pattern' => $preview['pattern'],
					'to_title' => $to->getText(),
					'edit_summary' => $reason,
				] );
			}
			try {
				$jobQueueGroup->push( $jobs );
			} catch ( \Throwable $e ) {
				$failedAt = wfTimestamp( TS_MW );
				$this->store->updateBatch( $batchId, [
					'mcb_status' => 'failed',
					'mcb_error' => mb_substr( $e->getMessage(), 0, 1000 ),
					'mcb_finished' => $failedAt,
				] );
				foreach ( $pending as $item ) {
					$this->store->updateItem( (int)$item['mci_id'], [
						'mci_status' => 'failed',
						'mci_error' => mb_substr( $e->getMessage(), 0, 1000 ),
						'mci_updated' => $failedAt,
					] );
				}
				LoggerFactory::getInstance( 'MoveCategory' )->error(
					'Failed to enqueue MoveCategory batch {batch}: {error}',
					[ 'batch' => $batchId, 'error' => $e->getMessage(), 'exception' => $e ]
				);
				$this->redirectToBatch( $batchId );
				return;
			}
		}
		$this->store->refreshBatchState( $batchId, wfTimestamp( TS_MW ) );
		$this->logMove( $batchId, $from, $to, $reason, count( $items ), $hasSourcePage );
		$this->redirectToBatch( $batchId );
	}

	private function logMove(
		int $batchId,
		Title $from,
		Title $to,
		string $reason,
		int $pageCount,
		bool $movedPage
	): void {
		try {
			$entry = new ManualLogEntry( 'movecategory', 'move' );
			$entry->setPerformer( $this->getUser() );
			$entry->setTarget( $to );
			$entry->setTimestamp( wfTimestampNow() );
			$entry->setComment( $reason );
			$entry->setParameters( [
				'4::from' => $from->getPrefixedText(),
				'5::to' => $to->getPrefixedText(),
				'6:number:pages' => $pageCount,
				'7:batch' => $batchId,
				'8:page' => $movedPage ? 'moved' : 'no-source-page',
			] );
			$logId = $entry->insert();
			$entry->publish( $logId );
		} catch ( \Throwable $e ) {
			LoggerFactory::getInstance( 'MoveCategory' )->warning(
				'Failed to add MoveCategory log entry for batch {batch}: {error}',
				[ 'batch' => $batchId, 'error' => $e->getMessage() ]
			);
		}
	}

	/** @param array<string,mixed>|null $prefill */
	private function renderMain( ?array $prefill = null, ?string $noticeKey = null ): void {
		$out = $this->getOutput();
		if ( $noticeKey !== null ) {
			$out->addHTML( Html::errorBox( $this->msg( $noticeKey )->escaped() ) );
		}
		$request = $this->getRequest();
		$from = $prefill['from'] ?? $request->getText( 'wpFrom', '' );
		$to = $prefill['to'] ?? $request->getText( 'wpTo', '' );
		$reason = $prefill['reason'] ?? $request->getText( 'wpReason', '' );
		$selected = $prefill['namespaces'] ?? $this->defaultNamespaceIds();
		$selectedMap = array_fill_keys( array_map( 'intval', $selected ), true );

		$out->addWikiMsg( 'movecategory-intro' );
		$out->addHTML( Html::openElement( 'form', [
			'method' => 'post',
			'action' => $this->getPageTitle()->getLocalURL(),
			'class' => 'movecategory-form',
		] ) );
		$out->addHTML( Html::hidden( 'title', $this->getPageTitle()->getPrefixedText() ) );
		$out->addHTML( Html::hidden( 'wpAction', 'preview' ) );
		$out->addHTML( Html::hidden( 'wpEditToken', $this->getUser()->getEditToken() ) );
		$out->addHTML( Html::rawElement( 'p', [], Html::rawElement( 'label', [],
			$this->msg( 'movecategory-from-label' )->escaped() . ' ' .
			Html::element( 'input', [
				'type' => 'text', 'name' => 'wpFrom', 'value' => (string)$from, 'size' => 50,
				'placeholder' => 'Category:Old',
			] )
		) ) );
		$out->addHTML( Html::rawElement( 'p', [], Html::rawElement( 'label', [],
			$this->msg( 'movecategory-to-label' )->escaped() . ' ' .
			Html::element( 'input', [
				'type' => 'text', 'name' => 'wpTo', 'value' => (string)$to, 'size' => 50,
				'placeholder' => 'Category:New',
			] )
		) ) );
		$out->addHTML( Html::rawElement( 'p', [], Html::rawElement( 'label', [],
			$this->msg( 'movecategory-reason-label' )->escaped() . ' ' .
			Html::element( 'input', [
				'type' => 'text', 'name' => 'wpReason', 'value' => (string)$reason, 'size' => 60,
			] )
		) ) );
		$out->addHTML( Html::element( 'p', [ 'class' => 'movecategory-note' ],
			$this->msg( 'movecategory-note-no-redirect' )->text() ) );
		$out->addHTML( Html::element( 'p', [], $this->msg( 'movecategory-namespaces-label' )->text() ) );
		$nsHtml = Html::openElement( 'div', [ 'class' => 'movecategory-namespaces' ] );
		foreach ( $this->availableNamespaces() as $nsId => $nsName ) {
			$label = $nsName === '' ? 'Main' : str_replace( '_', ' ', (string)$nsName );
			$nsHtml .= Html::rawElement( 'label', [ 'class' => 'movecategory-ns' ],
				Html::element( 'input', [
					'type' => 'checkbox',
					'name' => 'wpNamespaces[]',
					'value' => (string)$nsId,
					'checked' => isset( $selectedMap[(int)$nsId] ) ? 'checked' : null,
				] ) . ' ' . htmlspecialchars( $label )
			) . ' ';
		}
		$nsHtml .= Html::closeElement( 'div' );
		$out->addHTML( $nsHtml );
		$out->addHTML( Html::element( 'button', [ 'type' => 'submit' ],
			$this->msg( 'movecategory-submit-preview' )->text() ) );
		$out->addHTML( Html::closeElement( 'form' ) );
		( new StatusView( $this, $this->store ) )->renderRecent();
	}

	/** @param array<string,mixed> $preview */

	private function tokenOk(): bool {
		return $this->getUser()->matchEditToken(
			(string)$this->getRequest()->getVal( 'wpEditToken' )
		);
	}

	/** @return int[] */
	private function defaultNamespaceIds(): array {
		$services = MediaWikiServices::getInstance();
		$ids = $services->getNamespaceInfo()->getContentNamespaces();
		$ids[] = NS_TEMPLATE;
		$ids[] = NS_CATEGORY;
		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
		sort( $ids );
		return $ids;
	}

	/** @return array<int,string> */
	private function availableNamespaces(): array {
		$services = MediaWikiServices::getInstance();
		$namespaces = $services->getSearchEngineConfig()->searchableNamespaces();
		foreach ( [ NS_TEMPLATE, NS_CATEGORY ] as $ns ) {
			if ( !isset( $namespaces[$ns] ) ) {
				$namespaces[$ns] = $services->getContentLanguage()->getNsText( $ns ) ?: '';
			}
		}
		ksort( $namespaces );
		return $namespaces;
	}

	/** @return int[] */
	private function selectedNamespaceIds(): array {
		$available = $this->availableNamespaces();
		$ids = [];
		foreach ( $this->getRequest()->getArray( 'wpNamespaces', [] ) as $value ) {
			$id = (int)$value;
			if ( isset( $available[$id] ) ) {
				$ids[] = $id;
			}
		}
		$ids = array_values( array_unique( $ids ) );
		sort( $ids );
		return $ids;
	}

	private function reasonFor( Title $from, Title $to ): string {
		$reason = trim( (string)$this->getRequest()->getVal( 'wpReason', '' ) );
		if ( $reason !== '' ) {
			return $reason;
		}
		return $this->msg(
			'movecategory-default-reason',
			$from->getPrefixedText(),
			$to->getPrefixedText()
		)->inContentLanguage()->text();
	}

	/** @return array{from:string,to:string,reason:string,namespaces:int[]} */
	private function prefillFromRequest(): array {
		$request = $this->getRequest();
		return [
			'from' => (string)$request->getVal( 'wpFrom', '' ),
			'to' => (string)$request->getVal( 'wpTo', '' ),
			'reason' => (string)$request->getVal( 'wpReason', '' ),
			'namespaces' => $this->selectedNamespaceIds() ?: $this->defaultNamespaceIds(),
		];
	}

	/** @param array{key:string,params?:array} $definition */
	private function redirectToBatch( int $batchId ): void {
		$title = SpecialPage::getTitleFor( 'MoveCategory', (string)$batchId );
		$this->getOutput()->redirect( $title->getFullURL() );
	}
}
