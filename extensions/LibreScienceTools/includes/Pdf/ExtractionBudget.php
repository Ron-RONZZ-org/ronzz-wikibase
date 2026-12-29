<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Pdf;

/**
 * Pure wall-clock budget arithmetic for a PDF extraction run.
 *
 * A deadline (`microtime( true )` based) is threaded through the chunked
 * extraction path so that no single job run can exceed the worker budget
 * (the outer worker timeout killed PHP mid-job, leaving the job claimed).
 * A null deadline means "unlimited" (the maintenance script, tests).
 *
 * @license GPL-2.0-or-later
 */
final class ExtractionBudget {

	/**
	 * Minimum remaining seconds worth starting a halving split for: a
	 * Ghostscript/qpdf split plus one Tika call. Below this a failed chunk
	 * is treated as budget expiry instead of split again.
	 */
	public const MIN_SPLIT_SECONDS = 30.0;

	/**
	 * Seconds left before `$deadline`, or null when no deadline is set.
	 */
	public static function remaining( ?float $deadline, ?float $now = null ): ?float {
		if ( $deadline === null ) {
			return null;
		}
		return $deadline - ( $now ?? microtime( true ) );
	}

	/** Whether the deadline has passed (always false without a deadline). */
	public static function expired( ?float $deadline, ?float $now = null ): bool {
		$remaining = self::remaining( $deadline, $now );
		return $remaining !== null && $remaining <= 0.0;
	}

	/**
	 * Whether at least `$seconds` remain before the deadline. Always true
	 * without a deadline.
	 */
	public static function hasTimeFor(
		?float $deadline,
		float $seconds = self::MIN_SPLIT_SECONDS,
		?float $now = null
	): bool {
		$remaining = self::remaining( $deadline, $now );
		return $remaining === null || $remaining >= $seconds;
	}

	/**
	 * Clamp a request timeout to the remaining budget. Without a deadline
	 * the timeout is returned unchanged; with one, at least 1.0 s (a
	 * sub-second cURL timeout means "no timeout").
	 */
	public static function clampTimeout(
		float $timeout,
		?float $deadline,
		?float $now = null
	): float {
		$remaining = self::remaining( $deadline, $now );
		if ( $remaining === null ) {
			return $timeout;
		}
		return max( 1.0, min( $timeout, $remaining ) );
	}
}
