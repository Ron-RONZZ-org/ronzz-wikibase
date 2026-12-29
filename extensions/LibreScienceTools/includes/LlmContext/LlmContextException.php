<?php

declare( strict_types = 1 );

namespace LibreScienceTools\LlmContext;

/**
 * A typed LLM-context failure: the machine-readable reason plus the context
 * the delivery adapter needs to build its response (target title, maximum
 * page/section count, HTTP status hint).
 *
 * @license GPL-2.0-or-later
 */
class LlmContextException extends \RuntimeException {

	/**
	 * @param string $reason one of the LlmContextError constants
	 * @param array<string,mixed> $context adapter context (target, max, innerReason, status, ...)
	 */
	public function __construct(
		public readonly string $reason,
		public readonly array $context = []
	) {
		parent::__construct( $reason );
	}
}
