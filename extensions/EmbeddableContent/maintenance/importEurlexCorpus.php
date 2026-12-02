<?php
// phpcs:disable MediaWiki.Files.ClassMatchesFilename.WrongCase -- maintenance entry point

declare( strict_types = 1 );

use EmbeddableContent\Law\EurlexImporter;
use MediaWiki\Maintenance\Maintenance;

$IP = getenv( 'MW_INSTALL_PATH' );
if ( $IP === false || $IP === '' ) {
	$IP = dirname( __DIR__, 3 );
}
require_once "$IP/maintenance/Maintenance.php";

/**
 * Import an EUR-Lex Formex dump zip into the law corpus.
 *
 *   php maintenance/run.php .../importEurlexCorpus.php \
 *     --zip=/srv/law-corpus/eu/incoming/<date>/LEG_EN_FMX_<date>.zip \
 *     --metadata=/srv/law-corpus/eu/metadata/<date>.json [--limit=500] [--dry-run]
 */
class ImportEurlexCorpus extends Maintenance {

	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Import the EUR-Lex in-force Formex dump (English) into wb_law_*.' );
		$this->addOption( 'zip', 'Path to the dump zip', true, true );
		$this->addOption( 'metadata', 'Path to the Cellar metadata JSON', true, true );
		$this->addOption( 'mode', 'Import mode (baseline)', false, true );
		$this->addOption( 'limit', 'Import at most N works (pilot)', false, true );
		$this->addOption( 'dry-run', 'Parse without writing' );
	}

	public function execute() {
		ini_set( 'memory_limit', '1024M' );
		$store = \MediaWiki\MediaWikiServices::getInstance()->get( 'EmbeddableContent.LawStore' );
		$importer = new EurlexImporter( $store );
		$stats = $importer->run(
			(string)$this->getOption( 'zip' ),
			(string)$this->getOption( 'metadata' ),
			(string)( $this->getOption( 'mode' ) ?: 'baseline' ),
			[
				'limit' => (int)$this->getOption( 'limit' ),
				'dry_run' => (bool)$this->getOption( 'dry-run' ),
			],
			function ( string $message ) {
				$this->output( $message . "\n" );
			}
		);
		$this->output( json_encode( $stats, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n" );
	}
}

$maintClass = ImportEurlexCorpus::class;
require_once RUN_MAINTENANCE_IF_MAIN;
