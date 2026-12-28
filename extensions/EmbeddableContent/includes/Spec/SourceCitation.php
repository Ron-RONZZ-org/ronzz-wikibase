<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Spec;

use EmbeddableContent\Pdf\PdfTextExtractor;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use Wikibase\Repo\WikibaseRepo;

/**
 * APA citation text for a Source item, used at the top of the Source LLM
 * context (the raw source-text endpoint and the Source: page wikitext
 * fallback) and in the "Prompt snippet" copy.
 *
 * The actual rendering is WikibaseCitation's CitationEngine (the single
 * citation path); this helper only resolves the item id and fails soft
 * (missing service / unknown item / render error → null + warning) so the
 * LLM-context surfaces never break on a citation problem.
 *
 * @license GPL-2.0-or-later
 */
final class SourceCitation {

	/** Thin wrapper so tests can keep pure code paths free of MediaWiki. */
	public static function apaForItem( string $itemId, ?string $language = null ): ?string {
		$services = MediaWikiServices::getInstance();
		if ( !$services->hasService( 'WikibaseCitation.CitationEngine' ) ) {
			return null;
		}
		try {
			$engine = $services->get( 'WikibaseCitation.CitationEngine' );
			if ( !method_exists( $engine, 'render' ) ) {
				return null;
			}
			$text = trim( (string)$engine->render( $itemId, 'apa', 'text', $language ) );
			return $text !== '' ? $text : null;
		} catch ( \Throwable $e ) {
			wfLogWarning(
				'SourceCitation: APA render failed for ' . $itemId . ': ' . $e->getMessage()
			);
			return null;
		}
	}

	/** The item id sitelinked to a wiki page, or null. */
	public static function sitelinkedItemId( Title $title ): ?string {
		try {
			$itemId = WikibaseRepo::getStore()->newSiteLinkStore()
				->getItemIdForLink( 'wikibase', $title->getPrefixedText() );
		} catch ( \Throwable $e ) {
			wfLogWarning( 'SourceCitation: sitelink lookup failed: ' . $e->getMessage() );
			return null;
		}
		return $itemId?->getSerialization();
	}

	/** APA citation of the item sitelinked to a Source: page, or null. */
	public static function apaForSourcePage( Title $title, ?string $language = null ): ?string {
		$itemId = self::sitelinkedItemId( $title );
		return $itemId !== null ? self::apaForItem( $itemId, $language ) : null;
	}

	/**
	 * APA citation of the first Source item linking a PDF (WDQS reverse
	 * lookup of `has access file`), or null.
	 */
	public static function apaForPdf( Title $pdfTitle, ?string $language = null ): ?string {
		foreach ( PdfTextExtractor::sourceItemIdsForPdf( $pdfTitle ) as $itemId ) {
			$citation = self::apaForItem( $itemId, $language );
			if ( $citation !== null ) {
				return $citation;
			}
		}
		return null;
	}
}
