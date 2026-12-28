<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Pdf;

/**
 * Pure response composition for the raw source-text endpoint
 * (`Special:SourceText/raw/File:X.pdf[/page/N[-M]]`).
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
	 * @return array{status:int,body:string}
	 */
	public static function build(
		string $extractedText,
		?int $from,
		?int $to,
		?string $toc,
		int $threshold,
		callable $message,
		?string $citation = null
	): array {
		$pages = PageDelimitedMarkdown::splitPages( $extractedText );
		$pageCount = count( $pages );
		if ( $pageCount === 0 ) {
			return [
				'status' => 404,
				'body' => (string)$message( 'embeddablecontent-source-raw-missing', '' ),
			];
		}
		$prefix = $citation !== null && trim( $citation ) !== ''
			? trim( $citation ) . "\n\n"
			: '';
		$header = $prefix
			. (string)$message( 'embeddablecontent-source-raw-header-pages', $pageCount )
			. "\n" . (string)$message( 'embeddablecontent-source-raw-header-physical' );

		if ( $from !== null ) {
			$to = $to ?? $from;
			if ( $from < 1 || $to < $from ) {
				return [
					'status' => 400,
					'body' => (string)$message(
						'embeddablecontent-source-raw-invalidpage',
						$from . '-' . $to
					),
				];
			}
			if ( $from > $pageCount ) {
				return [
					'status' => 400,
					'body' => (string)$message(
						'embeddablecontent-source-raw-outofrange',
						$from,
						$pageCount
					),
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

		if ( $pageCount > $threshold && $toc !== null && trim( $toc ) !== '' ) {
			$header .= "\n" . (string)$message( 'embeddablecontent-source-raw-header-instruction' )
				. "\n" . (string)$message( 'embeddablecontent-source-raw-toc' );
			return [
				'status' => 200,
				'body' => $header . "\n\n" . trim( $toc ) . "\n",
			];
		}
		return [
			'status' => 200,
			'body' => $header . "\n\n" . trim( $extractedText ) . "\n",
		];
	}
}
