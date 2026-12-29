<?php

declare( strict_types = 1 );

namespace LibreScienceTools\SourceText;

/**
 * A pandoc conversion failure: pandoc is missing, timed out, exited non-zero,
 * returned no text, or the source is a format that must not be guessed at
 * (an unknown XML dialect). The message carries the stderr excerpt.
 *
 * The conversion is one candidate of the Source's companion text: the caller
 * logs the failure and falls back to the next tier, never aborts the run.
 *
 * @license GPL-2.0-or-later
 */
class PandocException extends \RuntimeException {
}
