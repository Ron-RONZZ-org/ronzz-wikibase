<?php
// phpcs:disable MediaWiki.Files.ClassMatchesFilename.WrongCase -- maintenance entry point

declare( strict_types = 1 );

use MediaWiki\Maintenance\Maintenance;

$IP = getenv( 'MW_INSTALL_PATH' );
if ( $IP === false || $IP === '' ) {
	$IP = dirname( __DIR__, 3 );
}
require_once "$IP/maintenance/Maintenance.php";

/**
 * Create the MoveCategory tables (idempotent) when update.php is not run.
 *
 *   php maintenance/run.php .../MoveCategory/maintenance/installSchema.php
 */
class InstallMoveCategorySchema extends Maintenance {

	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Create the MoveCategory batch/item tables.' );
	}

	public function execute() {
		$dbw = $this->getDB( DB_PRIMARY );
		foreach ( [ 'movecategory_batch', 'movecategory_item' ] as $table ) {
			if ( $dbw->tableExists( $table, __METHOD__ ) ) {
				$this->output( "$table already exists\n" );
				continue;
			}
			$file = dirname( __DIR__ ) . "/sql/mysql/$table.sql";
			$result = $dbw->sourceFile( $file );
			if ( $result !== true ) {
				throw new RuntimeException( "Failed to install $table: $result" );
			}
			$this->output( "created $table\n" );
		}
		$this->output( "MoveCategory schema installed\n" );
	}
}

$maintClass = InstallMoveCategorySchema::class;
require_once RUN_MAINTENANCE_IF_MAIN;
