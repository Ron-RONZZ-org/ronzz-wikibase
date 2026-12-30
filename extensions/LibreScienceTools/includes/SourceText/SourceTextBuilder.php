<?php

declare( strict_types = 1 );

namespace LibreScienceTools\SourceText;

use LibreScienceTools\LibreScienceToolsConfig;
use LibreScienceTools\Pdf\PdfTextExtractor;
use LibreScienceTools\Spec\AccessEntries;
use LibreScienceTools\Spec\PandocCommand;
use LibreScienceTools\Spec\SourceSectionMarkers;
use LibreScienceTools\Spec\SourceTextFormat;
use LibreScienceTools\Spec\TexSectionMarkers;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use Wikimedia\Rdbms\IExpression;
use Wikimedia\Rdbms\LikeValue;
use Wikibase\DataModel\Entity\Item;

/**
 * Builds the canonical page-delimited Markdown text of a Source item from
 * the BEST of its file access entries, in `Spec\SourceTextFormat` tier
 * order:
 *
 *   1. native text   — `.md`/`.markdown` read as-is, `.txt` as-is,
 *                      `.tex` with section comments added (`TexSectionMarkers`);
 *   2. convertible   — `.html`/`.htm`/`.xhtml`/`.epub`/JATS `.xml` converted
 *                      with pandoc (`PandocConverter`), then section markers
 *                      derived from the Markdown headings;
 *   3. PDF           — the existing Apache Tika extraction.
 *
 * The first candidate (statement order) of the best tier wins; a candidate
 * that cannot be read or converted is logged and the builder falls through
 * to the next candidate and then the next tier — a single bad file never
 * aborts the run.
 *
 * The returned `internal` flag is the open-licence gate
 * (`SourceText\OpenLicenceCheck`): the companion is internal iff the deriving
 * access entry is NOT public AND neither the work's own `license` statement
 * nor the access-file entry's licence is an `instance of open licence`. The
 * `provenance` sentence says how the text was made — never which acquisition
 * route the file came through.
 *
 * A PDF-tier companion is further enriched by `PdfCompanionEnricher` (outline
 * section markers + rendered figure/table media companions and their tokens)
 * unless the caller passes `noOutline`/`noMedia` options.
 *
 * MediaWiki-bound (FileRepo / Title / config / PDF extraction).
 *
 * @license GPL-2.0-or-later
 */
final class SourceTextBuilder {

	/** The provenance of a native Markdown/text companion. */
	public const PROVENANCE_MARKDOWN = 'native Markdown';

	/** The provenance of a native plain-text companion. */
	public const PROVENANCE_TEXT = 'native plain text';

	/** The provenance of a native TeX companion (section comments only). */
	public const PROVENANCE_TEX = 'native TeX source (section comments added) — no conversion';

	/** The provenance of a Tika PDF extraction. */
	public const PROVENANCE_PDF = 'Markdown extracted from the attached PDF (Apache Tika)';

	/** The human label of a pandoc input format in the provenance sentence. */
	private const INPUT_FORMAT_LABELS = [
		PandocCommand::INPUT_HTML => 'HTML',
		PandocCommand::INPUT_EPUB => 'EPUB',
		PandocCommand::INPUT_JATS => 'JATS XML',
	];

	/**
	 * The Source's canonical companion text and where it came from, or null
	 * when no file access entry yields any text.
	 *
	 * Options (diagnostics, all optional): `noMedia` / `noOutline` skip the
	 * PDF media enrichment phases, `dryRun` counts extracted media without
	 * writing them, `user` overrides the upload user.
	 *
	 * `mediaComplete` is true when the winning candidate's media handling ran
	 * to completion — a native-text companion (no media by design), a
	 * convertible conversion whose media extraction ran, or a PDF enrichment
	 * that finished without a service failure/truncation. It is false when
	 * `noMedia` skipped media, a convertible conversion fell back to
	 * text-only, or the pdf-media service was unreachable/failed/truncated;
	 * the caller must not prune media companions unless it is true (a
	 * transient failure would otherwise delete the media it failed to
	 * re-extract).
	 *
	 * @param array{noMedia?:bool,noOutline?:bool,dryRun?:bool,user?:User} $options
	 * @return array{text:string,internal:bool,provenance:string,tier:int,fileTitle:Title,mediaCount:int,outlineCount:int,mediaComplete:bool}|null
	 */
	public static function build(
		Item $source,
		LibreScienceToolsConfig $config,
		array $options = []
	): ?array {
		$remaining = self::candidates( $source, $config );
		while ( $remaining !== [] ) {
			$index = SourceTextFormat::choose( array_column( $remaining, 'fileName' ) );
			if ( $index === null ) {
				return null;
			}
			$candidate = $remaining[$index];
			$internal = OpenLicenceCheck::companionInternal(
				$source,
				$candidate['entry'],
				$config
			);
			$mediaCount = 0;
			$outlineCount = 0;
			$mediaComplete = false;
			if ( $candidate['tier'] === SourceTextFormat::TIER_CONVERTIBLE
				&& empty( $options['noMedia'] )
			) {
				$produced = self::fromConvertibleWithMedia(
					$candidate['title'],
					$config,
					$source,
					$internal,
					$options,
					$mediaCount,
					$mediaComplete
				);
			} else {
				$produced = self::fromTier( $candidate['title'], $candidate['tier'], $config );
				// Native text never carries media: a complete no-media build.
				$mediaComplete = $candidate['tier'] === SourceTextFormat::TIER_NATIVE;
			}
			if ( $produced !== null ) {
				$text = $produced['text'];
				if ( $candidate['tier'] === SourceTextFormat::TIER_PDF ) {
					$enriched = PdfCompanionEnricher::enrich(
						$source,
						$candidate['title'],
						$text,
						$internal,
						$config,
						$options
					);
					$text = $enriched['text'];
					$mediaCount = $enriched['media'];
					$outlineCount = $enriched['outline'];
					$mediaComplete = !empty( $enriched['complete'] );
				}
				return [
					'text' => $text,
					'internal' => $internal,
					'provenance' => $produced['provenance'],
					'tier' => $candidate['tier'],
					'fileTitle' => $candidate['title'],
					'mediaCount' => $mediaCount,
					'outlineCount' => $outlineCount,
					'mediaComplete' => $mediaComplete,
				];
			}
			// This candidate yielded nothing: fall through to the next best.
			array_splice( $remaining, $index, 1 );
		}
		return null;
	}

	/**
	 * The Source's file access entries that can yield text, in statement
	 * order, each classified by tier.
	 *
	 * @return list<array{fileName:string,title:Title,entry:array<string,string>,tier:int}>
	 */
	private static function candidates( Item $source, LibreScienceToolsConfig $config ): array {
		$candidates = [];
		foreach ( AccessEntries::fromItem( $source, $config ) as $entry ) {
			if ( ( $entry['type'] ?? '' ) !== AccessEntries::TYPE_FILE ) {
				continue;
			}
			$title = AccessEntries::fileTitle( (string)( $entry['fileTitle'] ?? '' ) );
			if ( $title === null ) {
				continue;
			}
			$tier = SourceTextFormat::tier( $title->getText() );
			if ( $tier === null ) {
				continue;
			}
			$candidates[] = [
				'fileName' => $title->getText(),
				'title' => $title,
				'entry' => $entry,
				'tier' => $tier,
			];
		}
		return $candidates;
	}

	/**
	 * Produce the text of one candidate in its tier, or null when this
	 * candidate yields nothing (already logged).
	 *
	 * @return array{text:string,provenance:string}|null
	 */
	private static function fromTier(
		Title $title,
		int $tier,
		LibreScienceToolsConfig $config
	): ?array {
		if ( $tier === SourceTextFormat::TIER_NATIVE ) {
			return self::fromNative( $title );
		}
		if ( $tier === SourceTextFormat::TIER_CONVERTIBLE ) {
			return self::fromConvertible( $title, $config );
		}
		return self::fromPdf( $title );
	}

	/**
	 * Native text: the file's own bytes. A `.tex` source keeps its TeX and
	 * gains section comments (`TexSectionMarkers::injectComments`).
	 *
	 * @return array{text:string,provenance:string}|null
	 */
	private static function fromNative( Title $title ): ?array {
		$text = self::readFileText( $title );
		if ( $text === null ) {
			wfLogWarning(
				'SourceTextBuilder: the bytes of ' . $title->getPrefixedText() . ' are unreadable'
			);
			return null;
		}
		$extension = SourceTextFormat::extension( $title->getText() );
		if ( $extension === 'tex' ) {
			$text = TexSectionMarkers::injectComments( $text );
			$provenance = self::PROVENANCE_TEX;
		} elseif ( $extension === 'txt' ) {
			$provenance = self::PROVENANCE_TEXT;
		} else {
			$provenance = self::PROVENANCE_MARKDOWN;
		}
		if ( trim( $text ) === '' ) {
			wfLogWarning(
				'SourceTextBuilder: ' . $title->getPrefixedText() . ' is empty'
			);
			return null;
		}
		return [ 'text' => $text, 'provenance' => $provenance ];
	}

	/**
	 * Convertible text: pandoc converts the file to Markdown, then section
	 * markers are derived from its headings.
	 *
	 * @return array{text:string,provenance:string}|null
	 */
	private static function fromConvertible( Title $title, LibreScienceToolsConfig $config ): ?array {
		try {
			$converted = PandocConverter::convert( $title, $config );
		} catch ( PandocException $e ) {
			wfLogWarning(
				'SourceTextBuilder: converting ' . $title->getPrefixedText()
				. ' failed: ' . $e->getMessage()
			);
			return null;
		}
		$text = SourceSectionMarkers::insertFromMarkdownHeadings( $converted['markdown'] );
		if ( trim( $text ) === '' ) {
			wfLogWarning(
				'SourceTextBuilder: ' . $title->getPrefixedText() . ' converted to no text'
			);
			return null;
		}
		return [
			'text' => $text,
			'provenance' => self::convertedProvenance(
				$converted['input_format'],
				$converted['converter_version']
			),
		];
	}

	/**
	 * Convertible tier with media extraction: pandoc extracts embedded media
	 * into a temporary directory, `ConvertedMediaEnricher` writes the media
	 * companions and rewrites the references to canonical tokens, then the
	 * temporary directory is removed.
	 *
	 * @param array{noMedia?:bool,noOutline?:bool,dryRun?:bool,user?:User} $options
	 * @param bool &$mediaComplete set true only when media extraction ran to completion
	 * @return array{text:string,provenance:string}|null
	 */
	private static function fromConvertibleWithMedia(
		Title $title,
		LibreScienceToolsConfig $config,
		Item $source,
		bool $internal,
		array $options,
		int &$mediaCount,
		bool &$mediaComplete
	): ?array {
		$mediaDir = wfTempDir() . '/wbsrcmedia-' . bin2hex( random_bytes( 8 ) );
		if ( !@mkdir( $mediaDir, 0700 ) ) {
			wfLogWarning(
				'SourceTextBuilder: could not create the media extraction directory; '
				. 'converting ' . $title->getPrefixedText() . ' without media'
			);
			return self::fromTier( $title, SourceTextFormat::TIER_CONVERTIBLE, $config );
		}
		try {
			try {
				$converted = PandocConverter::convert(
					$title,
					$config,
					[ 'mediaDir' => $mediaDir ]
				);
			} catch ( PandocException $e ) {
				wfLogWarning(
					'SourceTextBuilder: converting ' . $title->getPrefixedText()
					. ' failed: ' . $e->getMessage()
				);
				return null;
			}
			$text = SourceSectionMarkers::insertFromMarkdownHeadings( $converted['markdown'] );
			if ( trim( $text ) === '' ) {
				wfLogWarning(
					'SourceTextBuilder: ' . $title->getPrefixedText() . ' converted to no text'
				);
				return null;
			}
			$enriched = ConvertedMediaEnricher::enrich(
				$source,
				$title,
				$text,
				$internal,
				$config,
				$mediaDir,
				$options
			);
			$mediaCount = $enriched['media'];
			// pandoc converted the document and the media pass ran: the
			// companion's token set is the complete reference set.
			$mediaComplete = true;
			return [
				'text' => $enriched['text'],
				'provenance' => self::convertedProvenance(
					$converted['input_format'],
					$converted['converter_version']
				),
			];
		} finally {
			self::removeDirectory( $mediaDir );
		}
	}

	/** Remove the temporary media extraction directory recursively. */
	private static function removeDirectory( string $directory ): void {
		if ( $directory === '' || !is_dir( $directory ) ) {
			return;
		}
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $directory, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $iterator as $item ) {
			if ( !$item instanceof \SplFileInfo ) {
				continue;
			}
			if ( $item->isDir() ) {
				@rmdir( $item->getPathname() );
			} else {
				@unlink( $item->getPathname() );
			}
		}
		@rmdir( $directory );
	}

	/**
	 * Tier 3: the PDF's Tika extraction (the `.extracted.txt` companion).
	 *
	 * @return array{text:string,provenance:string}|null
	 */
	private static function fromPdf( Title $title ): ?array {
		$extracted = PdfTextExtractor::read( $title );
		if ( $extracted === null ) {
			wfLogWarning(
				'SourceTextBuilder: no PDF extraction exists for ' . $title->getPrefixedText()
			);
			return null;
		}
		$text = (string)$extracted['text'];
		if ( trim( $text ) === '' ) {
			wfLogWarning(
				'SourceTextBuilder: the PDF extraction of ' . $title->getPrefixedText() . ' is empty'
			);
			return null;
		}
		return [
			'text' => $text,
			'provenance' => self::PROVENANCE_PDF
				. ( $extracted['partial'] ? ' — partial extraction' : '' ),
		];
	}

	/**
	 * The provenance sentence of a pandoc conversion:
	 * `Markdown converted from HTML with pandoc 3.1.3`.
	 */
	public static function convertedProvenance( string $inputFormat, string $version ): string {
		$label = self::INPUT_FORMAT_LABELS[$inputFormat] ?? strtoupper( $inputFormat );
		return 'Markdown converted from ' . $label . ' with pandoc'
			. ( trim( $version ) !== '' ? ' ' . trim( $version ) : '' );
	}

	/** The local bytes of a File page, or null when unreadable. */
	private static function readFileText( Title $title ): ?string {
		if ( $title->getNamespace() !== NS_FILE ) {
			return null;
		}
		$file = MediaWikiServices::getInstance()->getRepoGroup()->findFile( $title );
		if ( $file === false || !$file->exists() ) {
			return null;
		}
		$path = $file->getLocalRefPath();
		if ( $path === false || !is_file( $path ) || !is_readable( $path ) ) {
			return null;
		}
		$text = file_get_contents( $path );
		return $text === false ? null : $text;
	}

	/**
	 * File pages whose name ends with one of $extensions, newest first — the
	 * backfill scan of the native/convertible tiers (`File:` pages only).
	 *
	 * @param string[] $extensions lower-case extensions without a dot
	 * @return Title[]
	 */
	public static function textFileTitles( array $extensions, int $limit = 50 ): array {
		$limit = max( 1, $limit );
		$dbr = MediaWikiServices::getInstance()->getDBLoadBalancer()->getConnection( DB_REPLICA );
		$rows = [];
		foreach ( array_unique( $extensions ) as $extension ) {
			$extension = strtolower( trim( (string)$extension ) );
			if ( $extension === '' ) {
				continue;
			}
			$res = $dbr->select(
				'image',
				[ 'img_name', 'img_timestamp' ],
				[ $dbr->expr(
					'img_name',
					IExpression::LIKE,
					new LikeValue( $dbr->anyString(), '.' . $extension )
				) ],
				__METHOD__,
				[ 'ORDER BY' => 'img_timestamp DESC', 'LIMIT' => $limit ]
			);
			foreach ( $res as $row ) {
				$name = (string)$row->img_name;
				if ( !isset( $rows[$name] ) ) {
					$rows[$name] = (string)$row->img_timestamp;
				}
			}
		}
		arsort( $rows );
		$titles = [];
		foreach ( array_keys( $rows ) as $name ) {
			$title = Title::makeTitleSafe( NS_FILE, (string)$name );
			if ( $title === null ) {
				continue;
			}
			$titles[] = $title;
			if ( count( $titles ) >= $limit ) {
				break;
			}
		}
		return $titles;
	}

	/**
	 * The Source item ids whose `has access file` points at this file's
	 * sitelinked access-file item (the generic form of the PDF-keyed WDQS
	 * reverse lookup: any access file has an item).
	 *
	 * @return string[]
	 */
	public static function sourceItemIdsForFile( Title $fileTitle ): array {
		return PdfTextExtractor::sourceItemIdsForPdf( $fileTitle );
	}
}
