<?php

declare( strict_types = 1 );

namespace LibreScienceTools\LlmContext;

/**
 * The content an LLM context request resolves to. Delivery adapters present
 * this DTO as plain text (web) or JSON (API/MCP); no adapter recomputes it.
 *
 * Pure PHP (no MediaWiki runtime).
 *
 * @license GPL-2.0-or-later
 */
final class LlmContextResult {

	public const KIND_PAGE = 'page';
	public const KIND_FILE = 'file';
	public const KIND_SOURCE = 'source';
	public const KIND_SOURCE_FILE = 'source-file';

	public function __construct(
		public readonly string $kind,
		public readonly string $title,
		public readonly string $text,
		public readonly string $contentType,
		public readonly string $url,
		public readonly ?string $citation = null,
		public readonly ?int $pageCount = null,
		public readonly ?int $sectionCount = null,
		public readonly ?array $media = null
	) {
	}

	/**
	 * The JSON payload surfaced under `llmcontext` by action=llmcontext.
	 *
	 * @return array<string,mixed>
	 */
	public function toApiPayload(): array {
		$payload = [
			'kind' => $this->kind,
			'title' => $this->title,
			'text' => $this->text,
			'contentType' => $this->contentType,
			'url' => $this->url,
		];
		if ( $this->citation !== null && $this->citation !== '' ) {
			$payload['citation'] = $this->citation;
		}
		if ( $this->pageCount !== null ) {
			$payload['pageCount'] = $this->pageCount;
		}
		if ( $this->sectionCount !== null ) {
			$payload['sectionCount'] = $this->sectionCount;
		}
		if ( $this->media !== null ) {
			$payload['media'] = $this->media;
		}
		return $payload;
	}
}
