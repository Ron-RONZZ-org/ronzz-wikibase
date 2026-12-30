<?php

declare( strict_types = 1 );

namespace LibreScienceTools\LlmContext;

/**
 * Error reasons of the LLM-context service. The reason vocabulary is shared
 * by every delivery surface: the `action=llmcontext` API turns a reason into
 * an `llmcontext-<reason>` error code, while `Special:SourceText` and the
 * `action=raw` hook map it back to their localized plain-text responses.
 *
 * @license GPL-2.0-or-later
 */
final class LlmContextError {

	/** Neither a single `title` nor a single `item` was supplied, or both were. */
	public const INVALID_TARGET = 'invalid-target';

	/** A wiki page title that does not exist (or cannot be resolved). */
	public const NOT_FOUND = 'not-found';

	/** A Source item id that is invalid or not an Item. */
	public const INVALID_ITEM = 'invalid-item';

	/** A Source item with no canonical LLM-context companion text. */
	public const NO_COMPANION = 'no-companion';

	/** A File: title that is invalid, missing, or not a supported access PDF. */
	public const INVALID_FILE = 'invalid-file';

	/** A source text with no extracted pages (empty/missing extraction). */
	public const MISSING_TEXT = 'missing-text';

	/** Internal-use content requested without a logged-in session. */
	public const LOGIN_REQUIRED = 'login-required';

	/** The reader lacks the `read` right on the resolved page. */
	public const FORBIDDEN = 'forbidden';

	/** A page range and a section range were requested together. */
	public const BOTH_RANGES = 'both-ranges';

	/** A range bound was not a positive integer (or was malformed). */
	public const INVALID_RANGE = 'invalid-range';

	/** A page bound is outside the document's physical pages. */
	public const PAGE_OUT_OF_RANGE = 'page-out-of-range';

	/** A section bound is outside the document's sections. */
	public const SECTION_OUT_OF_RANGE = 'section-out-of-range';

	/** A page range end precedes its start. */
	public const PAGE_ORDER = 'page-order';

	/** A section range end precedes its start. */
	public const SECTION_ORDER = 'section-order';

	/** A range was supplied for a target that has no page/section ranges. */
	public const RANGE_NOT_APPLICABLE = 'range-not-applicable';

	/** The page cannot be served as wikitext LLM context (entity or non-text model). */
	public const UNSUPPORTED = 'unsupported';

	private function __construct() {
	}
}
