<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Media;

use MediaWiki\Parser\Parser;
use MediaWiki\Title\Title;
use Wikibase\DataModel\Entity\Item;

/**
 * Backwards-compatible facade for the animation credit.
 *
 * The implementation is `MediaCredit`, driven by the `animation` descriptor
 * in `MediaNamespaceRegistry`; this class preserves the API the Animations
 * extension and older callers use.
 *
 * @license GPL-2.0-or-later
 */
final class AnimationCredit {

	public static function itemIdForTitle( Title $title ): ?string {
		return MediaCredit::itemIdForTitle( $title );
	}

	public static function itemForTitle( Title $title ): ?Item {
		return MediaCredit::itemForTitle( $title );
	}

	public static function missingAuthorship( Title $title ): bool {
		return MediaCredit::missingAuthorship( $title );
	}

	public static function creditHtml( Title $title, ?Parser $parser = null ): string {
		return MediaCredit::creditHtml( $title, $parser );
	}

	/** @return array{html:string,version:string}|null */
	public static function frameCredit( Title $title, ?Parser $parser = null ): ?array {
		return MediaCredit::frameCredit( $title, $parser );
	}

	public static function metadataHtml( Title $title ): string {
		return MediaCredit::metadataHtml( $title );
	}

	public static function commentForTitle( Title $title ): string {
		return MediaCredit::commentForTitle( $title );
	}

	public static function prependComment( string $content, string $comment ): string {
		return MediaCredit::prependComment( $content, $comment );
	}

}
