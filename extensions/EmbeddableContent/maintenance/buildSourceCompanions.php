<?php
// phpcs:disable MediaWiki.Files.ClassMatchesFilename.WrongCase -- maintenance entry point

declare( strict_types = 1 );

use EmbeddableContent\EmbeddableContentConfig;
use EmbeddableContent\Pdf\PdfTextExtractor;
use EmbeddableContent\SourceText\CompanionStore;
use EmbeddableContent\Spec\AccessEntries;
use MediaWiki\Maintenance\Maintenance;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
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
 * from the PDF access file's Tika extraction.
 *
 * One companion per Source item: the FIRST file access entry that is a PDF
 * with a current `.extracted.txt` extraction wins (statement order), matching
 * the Source-level raw route (`SourceText\SourceTextResolver`). The companion
 * text is that extraction verbatim (page and section markers included); the
 * companion is marked internal-use exactly when the entry is NOT public.
 *
 * Manual:
 *   --source=Q42    one Source item
 *   --scan=N        inspect the newest N PDFs (default 200, newest first) and
 *                   resolve the Source items linking each through the WDQS
 *                   `has access file` reverse lookup — re-run with a larger N
 *                   to backfill the rest of the instance
 *   --dry-run       print what would be written, no uploads
 *
 * A Source item with no English label has no companion (the naming rule is
 * the item's English label) — the script reports it and moves on.
 */
class BuildSourceCompanions extends Maintenance {

	public function __construct() {
		parent::__construct();
		$this->addDescription(
			"Write the canonical Source LLM-context companion File from each Source's PDF Tika extraction."
		);
		$this->addOption( 'source', 'A single Source item id (Q…)', false, true );
		$this->addOption( 'scan', 'PDFs to inspect in the scan (default 200)', false, true );
		$this->addOption( 'dry-run', 'Print what would be written, no uploads' );
	}

	public function execute() {
		$user = User::newSystemUser( User::MAINTENANCE_SCRIPT_USER, [ 'steal' => true ] );
		if ( !$user instanceof User ) {
			$this->fatalError( 'No usable maintenance user.' );
		}
		$config = MediaWikiServices::getInstance()->get( 'EmbeddableContent.Config' );
		if ( !$config instanceof EmbeddableContentConfig ) {
			$this->fatalError( 'The EmbeddableContent config service is unavailable.' );
		}
		$dryRun = (bool)$this->hasOption( 'dry-run' );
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
			$this->output( "no Source item links a PDF with an extraction\n" );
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
			$origin = self::pdfOrigin( $item, $config );
			if ( $origin === null ) {
				$this->output( "{$sourceId}: no PDF access file with an extraction\n" );
				$failed++;
				continue;
			}
			$extracted = PdfTextExtractor::read( $origin['title'] );
			if ( $extracted === null ) {
				$this->output( sprintf(
					"%s: the extraction of %s is unreadable\n",
					$sourceId,
					$origin['title']->getPrefixedText()
				) );
				$failed++;
				continue;
			}
			$text = (string)$extracted['text'];
			$provenance = 'Markdown extracted from the attached PDF (Apache Tika)'
				. ( $extracted['partial'] ? ' — partial extraction' : '' );
			$companionTitle = CompanionStore::titleForItem( $item );
			if ( $dryRun ) {
				$this->output( sprintf(
					"would write %s for %s (%d chars%s, %s)\n",
					$companionTitle !== null ? $companionTitle->getPrefixedText() : '(no English label)',
					$sourceId,
					strlen( $text ),
					$extracted['partial'] ? ', partial' : '',
					$origin['internal'] ? 'internal' : 'public'
				) );
				continue;
			}
			try {
				$writtenTitle = CompanionStore::write(
					$item,
					$text,
					$origin['internal'],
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
				"wrote %s for %s (%d chars%s, %s)\n",
				$writtenTitle,
				$sourceId,
				strlen( $text ),
				$extracted['partial'] ? ', partial' : '',
				$origin['internal'] ? 'internal' : 'public'
			) );
			$written++;
		}
		if ( !$dryRun ) {
			$this->output( "wrote {$written} companion(s), {$failed} skipped\n" );
		}
		return true;
	}

	/**
	 * The Source item ids linking a PDF that has an extraction, discovered
	 * through the newest $scan PDFs and the WDQS `has access file` reverse
	 * lookup (the `PdfTextExtractor::sourceItemIdsForPdf` query).
	 *
	 * @return string[]
	 */
	private static function scanSourceIds( int $scan ): array {
		$ids = [];
		foreach ( PdfTextExtractor::pdfTitles( $scan ) as $pdfTitle ) {
			if ( !PdfTextExtractor::isPdf( $pdfTitle )
				|| !PdfTextExtractor::hasExtraction( $pdfTitle )
			) {
				continue;
			}
			foreach ( PdfTextExtractor::sourceItemIdsForPdf( $pdfTitle ) as $sourceId ) {
				$sourceId = strtoupper( trim( $sourceId ) );
				if ( preg_match( '/^Q[1-9]\d*$/', $sourceId ) === 1 ) {
					$ids[$sourceId] = $sourceId;
				}
			}
		}
		return array_values( $ids );
	}

	/**
	 * The first PDF access entry of the Source item that has a current Tika
	 * extraction, with the internal-use flag derived from the entry's public
	 * state (an entry without a public licence is internal).
	 *
	 * @return array{title:Title,internal:bool}|null
	 */
	private static function pdfOrigin( Item $item, EmbeddableContentConfig $config ): ?array {
		foreach ( AccessEntries::fromItem( $item, $config ) as $entry ) {
			if ( ( $entry['type'] ?? '' ) !== AccessEntries::TYPE_FILE ) {
				continue;
			}
			$title = AccessEntries::fileTitle( (string)( $entry['fileTitle'] ?? '' ) );
			if ( $title === null
				|| !PdfTextExtractor::isPdf( $title )
				|| !PdfTextExtractor::hasExtraction( $title )
			) {
				continue;
			}
			return [ 'title' => $title, 'internal' => empty( $entry['public'] ) ];
		}
		return null;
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
