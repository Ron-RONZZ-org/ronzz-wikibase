<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Jobs;

use EmbeddableContent\EmbeddableContentConfig;
use EmbeddableContent\Pdf\PdfChunkState;
use EmbeddableContent\Pdf\PdfTextExtractor;
use MediaWiki\JobQueue\Job;
use MediaWiki\JobQueue\JobSpecification;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use MediaWiki\User\User;

/**
 * Extract one PDF File page to its Markdown companion.
 *
 * Queued on a PDF File page save (Hooks::onPageSaveComplete) and by
 * maintenance/enqueuePdfExtractions.php. The job type is excluded from the
 * default queue ($wgJobTypesExcludedFromDefaultQueue) because OCR can take
 * minutes: a dedicated worker drains it with
 * `runJobs.php --type=extractPdfText --maxjobs=1 --maxtime=...`.
 *
 * A current companion or a non-PDF title acks immediately. An extraction
 * error returns false, so the runner retries the job (maxTries, default 3)
 * instead of dropping it; after the retries the row is pruned, so one
 * unparseable PDF cannot block the queue.
 *
 * One run is bounded by `pdfChunkWorkerBudget` (default 240 s, under the
 * worker's outer timeout): the deadline is passed to the extractor, which
 * returns `status: progress` with the chunk state intact when it runs out,
 * so the job acks and the continuation job (or the next cron) resumes. A
 * worker killed mid-job leaves the job claimed in the `job` table — the job
 * queue is then empty until an operator clears the row (see
 * docs/decisions/pdf-extraction-budget.md).
 *
 * @license GPL-2.0-or-later
 */
class ExtractPdfTextJob extends Job {

	public function __construct( $title, array $params = [] ) {
		parent::__construct( 'extractPdfText', $title, $params );
	}

	/** @inheritDoc */
	public function run() {
		$title = $this->getTitle();
		if ( !$title instanceof Title || $title->getNamespace() !== NS_FILE ) {
			return true;
		}
		if ( !PdfTextExtractor::isPdf( $title ) ) {
			return true;
		}
		$force = (bool)( $this->params['force'] ?? false );
		$rawSource = $this->params['source'] ?? null;
		$source = is_string( $rawSource ) ? strtoupper( trim( $rawSource ) ) : null;
		$services = MediaWikiServices::getInstance();
		$config = $services->get( 'EmbeddableContent.Config' );
		if ( !$force && !PdfTextExtractor::needsExtraction( $title ) ) {
			// No OCR needed. A job carrying an explicit source still has a
			// postcondition to honour: the Source's `has access file`
			// statement must carry the `extracted text` qualifier. The
			// extraction that satisfied needsExtraction() may have run
			// before the Source existed (or before its statement was
			// indexed), so run the idempotent link-only step.
			if ( $source === null || $source === '' ) {
				return true;
			}
			$user = User::newSystemUser( User::MAINTENANCE_SCRIPT_USER, [ 'steal' => true ] );
			if ( !$user instanceof User ) {
				$this->setLastError( 'No usable maintenance user.' );
				return false;
			}
			if ( !$config instanceof EmbeddableContentConfig ) {
				$this->setLastError( 'EmbeddableContent config unavailable.' );
				return false;
			}
			$result = PdfTextExtractor::linkCurrentExtraction( $title, $source, $user, $config );
			if ( $result['status'] === 'error' ) {
				$this->setLastError( $result['message'] );
				return false;
			}
			if ( $result['status'] === 'skip' ) {
				wfLogWarning( 'ExtractPdfTextJob: link-only skipped for '
					. $title->getPrefixedText() . ' → ' . $source . ': ' . $result['message'] );
			}
			return true;
		}
		$user = User::newSystemUser( User::MAINTENANCE_SCRIPT_USER, [ 'steal' => true ] );
		if ( !$user instanceof User ) {
			$this->setLastError( 'No usable maintenance user.' );
			return false;
		}
		$budget = PdfChunkState::DEFAULT_WORKER_BUDGET;
		if ( $config instanceof EmbeddableContentConfig ) {
			$budget = $config->pdfChunkWorkerBudget();
		}
		$started = microtime( true );
		$deadline = $started + $budget;
		// Large PDFs are extracted in page batches: keep extracting batches
		// until the budget is used, then enqueue a continuation; a batch
		// error returns false so the runner retries with the state intact.
		// The wall-clock deadline is passed into every call so the chunked
		// extractor stops (status: progress, state intact) before the outer
		// worker timeout can kill PHP mid-job.
		do {
			$result = PdfTextExtractor::extract( $title, $user, $source, $force, $deadline );
			if ( $result['status'] === 'error' ) {
				$this->setLastError( $result['message'] );
				return false;
			}
			if ( $result['status'] !== 'progress' ) {
				return true;
			}
			$force = false;
			if ( microtime( true ) >= $deadline ) {
				break;
			}
		} while ( true );
		$params = $this->params;
		$params['force'] = false;
		$services->getJobQueueGroupFactory()->makeJobQueueGroup()->push(
			new JobSpecification(
				'extractPdfText',
				$params,
				[ 'removeDuplicates' => true ],
				$title
			)
		);
		return true;
	}
}
