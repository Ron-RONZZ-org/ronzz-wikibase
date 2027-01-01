<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Fetch;

use RuntimeException;

/**
 * A dev/CI HTTP replay miss: the fixture store has no recorded response for
 * a request the wiki made through MediaWiki's HttpRequestFactory (the
 * UploadFromUrl download, the Special:AddSource webpage metadata fetch, …).
 *
 * Raised LOUDLY on purpose — never a silent live fallback (the same contract
 * as the fetch-fixture client). A missing recording is a TEST BUG: record it
 * with the CI `record_http_fixtures` workflow_dispatch input (or local
 * record mode) and commit the updated `http-fixtures.json` — do NOT rerun
 * the job to clear it.
 *
 * Production never raises this: no fixture directory is configured there and
 * the live HttpRequestFactory stays in place.
 *
 * @license GPL-2.0-or-later
 */
final class FixtureMissingException extends RuntimeException {
}
