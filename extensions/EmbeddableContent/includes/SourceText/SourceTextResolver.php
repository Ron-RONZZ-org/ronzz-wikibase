<?php

declare( strict_types = 1 );

namespace EmbeddableContent\SourceText;

use EmbeddableContent\EmbeddableContentConfig;
use EmbeddableContent\Pdf\PdfTextExtractor;
use EmbeddableContent\Spec\InternalFile;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use Wikibase\DataModel\Entity\Item;

/**
 * Resolves the canonical LLM-context text of a Source item — the plain text an
 * LLM receives from `Special:SourceText/raw/item/<Qid>` (and the Source: page
 * "Copy LLM context" URL).
 *
 * Today there is exactly ONE form: the Source-level companion File
 * (`Spec\SourceCompanion` → `CompanionStore`), written by
 * `maintenance/buildSourceCompanions.php` through
 * `SourceText\SourceTextBuilder` — from the Source's best text source in
 * `Spec\SourceTextFormat` tier order (native `.md`/`.txt`/`.tex`, pandoc-
 * converted HTML/EPUB/JATS, or the access file's Tika PDF extraction).
 * Future sources (media extraction, a live conversion without a companion)
 * add alternatives HERE, keeping the same return shape so the route, the
 * toolbar and the tests do not change.
 *
 * MediaWiki-bound (FileRepo / InternalFile / config).
 *
 * @license GPL-2.0-or-later
 */
final class SourceTextResolver {

	/**
	 * The Source item's canonical LLM context, or null when none exists yet.
	 *
	 * `internal` mirrors the companion's `Spec\InternalFile` marker: the raw
	 * route gates an internal companion to a logged-in session.
	 *
	 * @return array{text:string,title:Title,internal:bool}|null
	 */
	public static function forItem( Item $source ): ?array {
		$companion = CompanionStore::read( $source );
		if ( $companion === null ) {
			return null;
		}
		return [
			'text' => $companion['text'],
			'title' => $companion['title'],
			'internal' => InternalFile::isInternal( $companion['title'] ),
		];
	}

	/**
	 * The Source item's recorded `table of contents` (first non-empty
	 * statement, decoded), or null when it records none. The raw endpoint
	 * returns it for a large document without a range suffix.
	 */
	public static function tableOfContents( Item $source ): ?string {
		$config = MediaWikiServices::getInstance()->get( 'EmbeddableContent.Config' );
		if ( !$config instanceof EmbeddableContentConfig ) {
			return null;
		}
		return PdfTextExtractor::tableOfContentsOfItem( $source, $config );
	}
}
