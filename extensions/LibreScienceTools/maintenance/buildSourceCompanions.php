<?php
// phpcs:disable MediaWiki.Files.ClassMatchesFilename.WrongCase -- maintenance entry point

declare( strict_types = 1 );

use LibreScienceTools\LibreScienceToolsConfig;
use LibreScienceTools\Pdf\PdfTextExtractor;
use LibreScienceTools\SourceText\CompanionStore;
use LibreScienceTools\SourceText\SourceTextBuilder;
use LibreScienceTools\Spec\SourceTextFormat;
use MediaWiki\Maintenance\Maintenance;
use MediaWiki\MediaWikiServices;
use MediaWiki\User\User;
use Wikibase\DataModel\Entity\Item;
use Wikibase\DataModel\Entity\ItemId;
use Wikibase\Repo\WikibaseRepo;

$IP = getenv( 'MW_INSTALL_PATH' );
if ( $IP === false || $IP === '' ) {
	$IP = dirname( __DIR__, 3 );
}
require_once "$IP/maintenance/Maintenance.php";

/**
 * Write the canonical Source-level LLM-context companion File
 * (`Spec\SourceCompanion`: `File:<Source item en label> (LLM context).txt`)
 * from each Source's BEST text source, in `Spec\SourceTextFormat` tier order:
 *
 *   1. native text  — `.md`/`.markdown`/`.txt` read as-is, `.tex` with
 *                     section comments added;
 *   2. convertible  — `.html`/`.htm`/`.xhtml`/`.epub`/JATS `.xml` converted
 *                     with pandoc, section markers from the Markdown headings;
 *   3. PDF          — the access file's Apache Tika extraction.
 *
 * One companion per Source item: the first candidate (statement order) of
 * the best tier wins (`SourceText\SourceTextBuilder`). A candidate that
 * fails to read or convert is logged and the next tier is tried — a single
 * bad file never aborts the run. The companion is internal-use iff the
 * deriving access entry is NOT public AND neither the work's licence nor the
 * access-file entry's licence is an `instance of open licence`
 * (`SourceText\OpenLicenceCheck` — the open-licence gate).
 *
 * A PDF-tier companion is enriched by the pdf-media service
 * (`SourceText\PdfCompanionEnricher`): outline section markers and rendered
 * figure/table media companions + tokens. An unreachable service only logs a
 * warning and the text-only companion is written.
 *
 * Manual:
 *   --source=Q42    one Source item
 *   --scan=N        inspect the newest N file pages per tier (default 200,
 *                   newest first) and resolve the Source items linking each
 *                   through the WDQS `has access file` reverse lookup — re-run
 *                   with a larger N to backfill the rest of the instance
 *   --dry-run       print what would be written, no uploads
 *   --no-media      skip the PDF figure/table media enrichment (diagnostics)
 *   --no-outline    skip the PDF outline section markers (diagnostics)
 *
 * A Source item with no English label has no companion (the naming rule is
 * the item's English label) — the script reports it and moves on.
 */
class BuildSourceCompanions extends Maintenance {

	public function __construct() {
		parent::__construct();
		$this->addDescription(
			'Write the canonical Source LLM-context companion File from each Source\'s'
			. ' native text, converted HTML/EPUB/JATS, or PDF Tika extraction.'
		);
		$this->addOption( 'source', 'A single Source item id (Q…)', false, true );
		$this->addOption( 'scan', 'File pages per tier to inspect in the scan (default 200)', false, true );
		$this->addOption( 'dry-run', 'Print what would be written, no uploads' );
		$this->addOption( 'no-media', 'Skip the PDF figure/table media enrichment' );
		$this->addOption( 'no-outline', 'Skip the PDF outline section markers' );
	}

	public function execute() {
		$user = User::newSystemUser( User::MAINTENANCE_SCRIPT_USER, [ 'steal' => true ] );
		if ( !$user instanceof User ) {
			$this->fatalError( 'No usable maintenance user.' );
		}
		$config = MediaWikiServices::getInstance()->get( 'LibreScienceTools.Config' );
		if ( !$config instanceof LibreScienceToolsConfig ) {
			$this->fatalError( 'The LibreScienceTools config service is unavailable.' );
		}
		$dryRun = (bool)$this->hasOption( 'dry-run' );
		$options = [
			'dryRun' => $dryRun,
			'noMedia' => (bool)$this->hasOption( 'no-media' ),
			'noOutline' => (bool)$this->hasOption( 'no-outline' ),
			'user' => $user,
		];
		$source = strtoupper( trim( (string)( $this->getOption( 'source' ) ?? '' ) ) );
		if ( $source !== '' ) {
			if ( preg_match( '/^Q[1-9]\d*$/', $source ) !== 1 ) {
				$this->fatalError( "Invalid Source item id: {$source}" );
			}
			$sourceIds = [ $source ];
		} else {
			$sourceIds = self::scanSourceIds( max( 1, (int)( $this->getOption( 'scan' ) ?? 200 ) ) );
		}
		if ( $sourceIds === [] ) {
			$this->output( "no Source item links a text-bearing file\n" );
			return true;
		}

		$written = 0;
		$failed = 0;
		foreach ( $sourceIds as $sourceId ) {
			$item = self::loadItem( $sourceId );
			if ( $item === null ) {
				$this->output( "{$sourceId}: not an existing item\n" );
				$failed++;
				continue;
			}
			$built = SourceTextBuilder::build( $item, $config, $options );
			if ( $built === null ) {
				$this->output( "{$sourceId}: no convertible or extracted text source\n" );
				$failed++;
				continue;
			}
			$text = $built['text'];
			$provenance = $built['provenance'];
			$companionTitle = CompanionStore::titleForItem( $item );
			if ( $dryRun ) {
				$this->output( sprintf(
					"would write %s for %s (%d chars, tier %d from %s, %s, %d media, %d outline sections, %s)\n",
					$companionTitle !== null ? $companionTitle->getPrefixedText() : '(no English label)',
					$sourceId,
					strlen( $text ),
					$built['tier'],
					$built['fileTitle']->getPrefixedText(),
					$built['internal'] ? 'internal' : 'public',
					$built['mediaCount'],
					$built['outlineCount'],
					$provenance
				) );
				continue;
			}
			try {
				$writtenTitle = CompanionStore::write(
					$item,
					$text,
					$built['internal'],
					$user,
					$provenance
				);
			} catch ( \Throwable $e ) {
				$this->output( "{$sourceId}: {$e->getMessage()}\n" );
				$failed++;
				continue;
			}
			if ( $writtenTitle === null ) {
				$this->output( "{$sourceId}: no English label, so no companion title could be derived\n" );
				$failed++;
				continue;
			}
			$this->output( sprintf(
				"wrote %s for %s (%d chars, tier %d from %s, %s, %d media, %d outline sections, %s)\n",
				$writtenTitle,
				$sourceId,
				strlen( $text ),
				$built['tier'],
				$built['fileTitle']->getPrefixedText(),
				$built['internal'] ? 'internal' : 'public',
				$built['mediaCount'],
				$built['outlineCount'],
				$provenance
			) );
			$written++;
		}
		if ( !$dryRun ) {
			$this->output( "wrote {$written} companion(s), {$failed} skipped\n" );
		}
		return true;
	}

	/**
	 * The Source item ids linking a text-bearing file, discovered through the
	 * newest $scan PDFs that have an extraction plus the newest $scan file
	 * pages of the native and convertible tiers, and the WDQS `has access
	 * file` reverse lookup for each.
	 *
	 * @return string[]
	 */
	private static function scanSourceIds( int $scan ): array {
		$titles = [];
		foreach ( PdfTextExtractor::pdfTitles( $scan ) as $pdfTitle ) {
			if ( PdfTextExtractor::isPdf( $pdfTitle )
				&& PdfTextExtractor::hasExtraction( $pdfTitle )
			) {
				$titles[] = $pdfTitle;
			}
		}
		foreach ( SourceTextBuilder::textFileTitles(
			array_merge(
				SourceTextFormat::NATIVE_EXTENSIONS,
				SourceTextFormat::CONVERTIBLE_EXTENSIONS
			),
			$scan
		) as $title ) {
			$titles[] = $title;
		}
		$ids = [];
		foreach ( $titles as $title ) {
			foreach ( SourceTextBuilder::sourceItemIdsForFile( $title ) as $sourceId ) {
				$sourceId = strtoupper( trim( $sourceId ) );
				if ( preg_match( '/^Q[1-9]\d*$/', $sourceId ) === 1 ) {
					$ids[$sourceId] = $sourceId;
				}
			}
		}
		return array_values( $ids );
	}

	private static function loadItem( string $sourceId ): ?Item {
		try {
			$entity = WikibaseRepo::getEntityLookup()->getEntity( new ItemId( $sourceId ) );
		} catch ( \Throwable $e ) {
			return null;
		}
		return $entity instanceof Item ? $entity : null;
	}
}

$maintClass = BuildSourceCompanions::class;
require_once RUN_MAINTENANCE_IF_MAIN;
