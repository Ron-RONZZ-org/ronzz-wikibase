<?php

declare( strict_types = 1 );

namespace LibreScienceTools\LlmContext;

/**
 * One LLM-context request: either a wiki page title or a Source item id, an
 * optional Source page/section range, an optional wiki-page wikitext section
 * number, and whether to include a Source's media manifest.
 *
 * Pure PHP (no MediaWiki runtime).
 *
 * @license GPL-2.0-or-later
 */
final class LlmContextRequest {

	public const TARGET_TITLE = 'title';
	public const TARGET_ITEM = 'item';

	private function __construct(
		public readonly string $targetKind,
		public readonly string $target,
		public readonly LlmContextRange $range,
		public readonly ?int $pageSection,
		public readonly bool $includeMedia
	) {
	}

	public static function forTitle(
		string $title,
		?LlmContextRange $range = null,
		?int $pageSection = null,
		bool $includeMedia = false
	): self {
		return new self(
			self::TARGET_TITLE,
			trim( $title ),
			$range ?? LlmContextRange::none(),
			$pageSection,
			$includeMedia
		);
	}

	public static function forItem(
		string $item,
		?LlmContextRange $range = null,
		bool $includeMedia = false
	): self {
		return new self(
			self::TARGET_ITEM,
			strtoupper( trim( $item ) ),
			$range ?? LlmContextRange::none(),
			null,
			$includeMedia
		);
	}
}
