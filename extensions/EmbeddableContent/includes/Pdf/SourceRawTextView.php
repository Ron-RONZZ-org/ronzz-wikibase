<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Pdf;

use EmbeddableContent\Spec\SourceSectionMarkers;

/**
 * Pure response composition for the raw source-text endpoint
 * (`Special:SourceText/raw/File:X.pdf[/page/N[-M] | /section/N[-M]]`).
 *
 * A text with section markers (`Spec\SourceSectionMarkers`) also gets a
 * numbered section outline in every unsuffixed response; a `/section/`
 * request returns the requested sequential section blocks.
 *
 * Every successful (200) response starts with the Source item's APA citation
 * when one is given, followed by the physical-page header. A `/page/`
 * request returns the requested physical pages (inclusive, end clamped); a
 * large document (more than $threshold pages) without a page suffix returns
 * the Source's table of contents with the `/page/<start>-<end>` instruction
 * when a TOC is recorded, else the full text.
 *
 * Messages are injected (callable key + args → string) so this is
 * unit-testable without MediaWiki.
 *
 * @license GPL-2.0-or-later
 */
final class SourceRawTextView {

	/**
	 * @param string $extractedText canonical page-delimited text
	 * @param int|null $from requested physical page (null = no suffix)
	 * @param int|null $to requested end page (null = same as $from)
	 * @param string|null $toc the Source item's recorded table of contents
	 * @param int $threshold page count above which the TOC is returned
	 * @param callable(string, mixed...):string $message
	 * @param string|null $citation APA citation prepended above the header
	 * @param int|null $sectionFrom requested sequential section (null = no suffix)
	 * @param int|null $sectionTo requested end section (null = same as $sectionFrom)
	 * @param string|null $accessBlock token/usage block for a token-authenticated
	 *   request (placed after the citation, above the page-count header)
	 * @return array{status:int,body:string}
	 */
	public static function build(
		string $extractedText,
		?int $from,
		?int $to,
		?string $toc,
		int $threshold,
		callable $message,
		?string $citation = null,
		?int $sectionFrom = null,
		?int $sectionTo = null,
		?string $accessBlock = null
	): array {
		$pages = PageDelimitedMarkdown::splitPages( $extractedText );
		$pageCount = count( $pages );
		if ( $pageCount === 0 ) {
			return [
				'status' => 404,
				'body' => (string)$message( 'embeddablecontent-source-raw-missing', '' ),
			];
		}
		$sections = SourceSectionMarkers::parse( $extractedText );
		$sectionMax = SourceSectionMarkers::max( $sections );
		$hasSections = $sectionMax > 0;
		$prefixParts = [];
		if ( $citation !== null && trim( $citation ) !== '' ) {
			$prefixParts[] = trim( $citation );
		}
		if ( $accessBlock !== null && trim( $accessBlock ) !== '' ) {
			$prefixParts[] = trim( $accessBlock );
		}
		$prefix = $prefixParts !== [] ? implode( "\n\n", $prefixParts ) . "\n\n" : '';

		if ( $from !== null && $sectionFrom !== null ) {
			return [
				'status' => 400,
				'body' => (string)$message( 'embeddablecontent-source-raw-bothranges' ),
			];
		}

		if ( $sectionFrom !== null ) {
			$sectionTo = $sectionTo ?? $sectionFrom;
			if ( $sectionFrom < 1 || $sectionFrom > $sectionMax ) {
				return [
					'status' => 400,
					'body' => (string)$message(
						'embeddablecontent-source-raw-sectionrange-outofrange',
						$sectionMax
					),
				];
			}
			if ( $sectionTo < $sectionFrom ) {
				return [
					'status' => 400,
					'body' => (string)$message( 'embeddablecontent-source-raw-sectionrange-order' ),
				];
			}
			if ( $sectionTo > $sectionMax ) {
				$sectionTo = $sectionMax;
			}
			$header = $prefix . (string)$message(
				'embeddablecontent-source-raw-showing-sections',
				$sectionFrom,
				$sectionTo,
				$sectionMax
			);
			return [
				'status' => 200,
				'body' => $header . "\n\n"
					. SourceSectionMarkers::slice( $extractedText, $sectionFrom, $sectionTo ) . "\n",
			];
		}

		$header = $prefix
			. (string)$message( 'embeddablecontent-source-raw-header-pages', $pageCount )
			. "\n" . (string)$message( 'embeddablecontent-source-raw-header-physical' );

		if ( $from !== null ) {
			$to = $to ?? $from;
			if ( $from < 1 || $from > $pageCount ) {
				return [
					'status' => 400,
					'body' => (string)$message(
						'embeddablecontent-source-raw-pagerange-outofrange',
						$pageCount
					),
				];
			}
			if ( $to < $from ) {
				return [
					'status' => 400,
					'body' => (string)$message( 'embeddablecontent-source-raw-pagerange-order' ),
				];
			}
			if ( $to > $pageCount ) {
				$to = $pageCount;
			}
			$header .= "\n" . (string)$message(
				'embeddablecontent-source-raw-showing',
				$from,
				$to
			);
			return [
				'status' => 200,
				'body' => $header . "\n\n"
					. PageDelimitedMarkdown::slice( $extractedText, $from, $to ) . "\n",
			];
		}

		$outline = '';
		if ( $hasSections ) {
			$lines = [];
			foreach ( SourceSectionMarkers::outline( $sections ) as $row ) {
				$lines[] = (string)$message(
					'embeddablecontent-source-raw-section-line',
					$row['n'],
					$row['title']
				);
			}
			$outline = (string)$message( 'embeddablecontent-source-raw-header-sections', $sectionMax )
				. "\n" . (string)$message( 'embeddablecontent-source-raw-sections-instruction' )
				. "\n" . implode( "\n", $lines );
		}

		if ( $pageCount > $threshold ) {
			if ( $hasSections ) {
				return [
					'status' => 200,
					'body' => $header . "\n\n" . $outline . "\n",
				];
			}
			if ( $toc !== null && trim( $toc ) !== '' ) {
				$header .= "\n" . (string)$message( 'embeddablecontent-source-raw-header-instruction' )
					. "\n" . (string)$message( 'embeddablecontent-source-raw-toc' );
				return [
					'status' => 200,
					'body' => $header . "\n\n" . trim( $toc ) . "\n",
				];
			}
		}
		return [
			'status' => 200,
			'body' => $header . ( $hasSections ? "\n\n" . $outline : '' )
				. "\n\n" . trim( $extractedText ) . "\n",
		];
	}
}
