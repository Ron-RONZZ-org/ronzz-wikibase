<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Pdf;

use RuntimeException;

/**
 * Internal signal: the extraction deadline ran out (or too little budget
 * remained for another split). `PdfTextExtractor` catches it and returns
 * `status: progress` with the chunk state unchanged, so the job acks and
 * the next run resumes — it is never surfaced as a job error.
 *
 * @license GPL-2.0-or-later
 */
final class ExtractionBudgetException extends RuntimeException {
}
