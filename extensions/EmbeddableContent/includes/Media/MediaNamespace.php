<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Media;

use EmbeddableContent\Spec\AnimationContent;

/**
 * Descriptor of a content namespace whose pages are media items: a page in
 * the namespace carries a semantic item (author/licence/source) and is
 * embedded by a parser function.
 *
 * The descriptor is the single place where the per-namespace differences
 * live, so the item/credit/banner/raw-source machinery is shared by
 * `Animation:`, `GeoGebra:` and any future similar namespace.
 *
 * @license GPL-2.0-or-later
 */
final class MediaNamespace {

	public const CONTENT_HTML = 'html';
	public const CONTENT_COMMANDS = 'commands';

	public const DESCRIPTION_META = 'meta';
	public const DESCRIPTION_NONE = 'none';

	public const RAW_COMMENT_HTML = 'html';
	public const RAW_COMMENT_NONE = 'none';

	public function __construct(
		private readonly string $type,
		private readonly int $namespaceId,
		private readonly string $namespaceName,
		private readonly ?string $classId,
		private readonly string $labelSuffix,
		private readonly string $prefix,
		private readonly string $contentKind,
		private readonly string $descriptionSource,
		private readonly string $rawComment
	) {
	}

	public function type(): string {
		return $this->type;
	}

	public function namespaceId(): int {
		return $this->namespaceId;
	}

	public function namespaceName(): string {
		return $this->namespaceName;
	}

	public function classId(): ?string {
		return $this->classId;
	}

	public function labelSuffix(): string {
		return $this->labelSuffix;
	}

	public function prefix(): string {
		return $this->prefix;
	}

	public function contentKind(): string {
		return $this->contentKind;
	}

	public function descriptionSource(): string {
		return $this->descriptionSource;
	}

	public function rawComment(): string {
		return $this->rawComment;
	}

	/**
	 * The item label for a page leaf title, e.g. "Triangle centroid (GeoGebra)".
	 * Idempotent and empty-safe.
	 */
	public function labelFor( string $leaf ): string {
		$leaf = trim( $leaf );
		if ( $leaf === '' ) {
			return '';
		}
		if ( str_ends_with( strtolower( $leaf ), strtolower( $this->labelSuffix ) ) ) {
			return $leaf;
		}
		return rtrim( $leaf ) . $this->labelSuffix;
	}

	/** Whether the page content should get an item. */
	public function itemizes( string $content ): bool {
		if ( $this->contentKind === self::CONTENT_COMMANDS ) {
			return trim( $content ) !== '';
		}
		return AnimationContent::looksLikeHtml( $content );
	}

	/** The item description derived from the content, or null. */
	public function descriptionFor( string $content ): ?string {
		if ( $this->descriptionSource === self::DESCRIPTION_META ) {
			return AnimationContent::description( $content );
		}
		return null;
	}

	public function prependsRawComment(): bool {
		return $this->rawComment === self::RAW_COMMENT_HTML;
	}

}
