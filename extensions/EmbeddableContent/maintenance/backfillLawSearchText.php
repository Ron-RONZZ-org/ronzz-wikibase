<?php
// phpcs:disable MediaWiki.Files.ClassMatchesFilename.WrongCase -- maintenance entry point

declare( strict_types = 1 );

use EmbeddableContent\Spec\LawSchema;
use MediaWiki\Maintenance\Maintenance;

$IP = getenv( 'MW_INSTALL_PATH' );
if ( $IP === false || $IP === '' ) {
	$IP = dirname( __DIR__, 3 );
}
require_once "$IP/maintenance/Maintenance.php";

/**
 * Fill `wb_law_laws.search_text` for rows imported before schema 1.2.
 *
 *   php maintenance/run.php .../backfillLawSearchText.php [--all] [--dry-run]
 *
 * The importer writes the column for new rows; this backfill makes the
 * existing corpus searchable through the FULLTEXT index.
 */
class BackfillLawSearchText extends Maintenance {

	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Backfill the law-corpus search_text column.' );
		$this->addOption( 'all', 'Rewrite every row, not only the empty ones.' );
		$this->addOption( 'dry-run', 'Print the statement without executing it.' );
	}

	public function execute() {
		$dbw = $this->getDB( DB_PRIMARY );
		$table = $dbw->tablePrefix() . LawSchema::TABLE_PREFIX . 'laws';
		$sql = 'UPDATE ' . $dbw->addIdentifierQuotes( $table )
			. " SET search_text = TRIM(CONCAT_WS(' ', title, short_title, law_key, number, nor))";
		if ( !$this->getOption( 'all' ) ) {
			$sql .= ' WHERE search_text IS NULL OR search_text = \'\'';
		}
		if ( $this->getOption( 'dry-run' ) ) {
			$this->output( $sql . ";\n" );
			return;
		}
		$dbw->query( $sql, __METHOD__ );
		$this->output( 'updated rows: ' . $dbw->affectedRows() . "\n" );
	}
}

$maintClass = BackfillLawSearchText::class;
require_once RUN_MAINTENANCE_IF_MAIN;
