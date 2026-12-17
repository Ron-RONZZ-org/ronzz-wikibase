<?php
// phpcs:disable MediaWiki.Files.ClassMatchesFilename.WrongCase -- entry point name

declare( strict_types = 1 );

namespace MediaWiki\Extension\Portal\Maintenance;

use MediaWiki\Deferred\LinksUpdate\LinksUpdate;
use MediaWiki\Maintenance\Maintenance;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Parser\ParserOutput;
use MediaWiki\Title\Title;
use MediaWiki\Extension\Portal\PageIcon;

/**
 * Backfill the automatic `wb_page_icon` page property (first image in the
 * article) for existing content pages.
 *
 * The property is normally written when a page is parsed/saved after the
 * Portal extension is deployed. Existing pages need a fresh parse + a
 * LinksUpdate pass so `Special:Browse` shows the default first image without
 * waiting for every page to be edited.
 *
 * Usage: sudo -u ronzz php maintenance/run.php \
 *            extensions/Portal/maintenance/backfillPageIcons.php \
 *            [--dry-run] [--namespace=0] [--limit=100]
 *
 * @license GPL-2.0-or-later
 */
class BackfillPageIcons extends Maintenance {

	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Backfill the wb_page_icon page property from the first article image.' );
		$this->addOption( 'dry-run', 'Show what would be changed; do not update links/page_props.' );
		$this->addOption( 'namespace', 'Only process this namespace id (default: content namespaces).' );
		$this->addOption( 'limit', 'Maximum number of pages to process in this run (0 = all).' );
		$this->setBatchSize( 100 );
	}

	public function execute(): void {
		$services = MediaWikiServices::getInstance();
		$dbr = $services->getConnectionProvider()->getReplicaDatabase();
		$dryRun = (bool)$this->getOption( 'dry-run' );
		$limit = max( 0, (int)$this->getOption( 'limit', 0 ) );
		$namespaceOption = $this->getOption( 'namespace' );
		if ( $namespaceOption !== null ) {
			$namespaces = [ (int)$namespaceOption ];
		} else {
			$namespaces = array_values( array_filter(
				$services->getNamespaceInfo()->getContentNamespaces(),
				static fn ( int $ns ): bool => $ns !== NS_CATEGORY
			) );
		}
		if ( $namespaces === [] ) {
			$this->output( "No content namespaces to process.\n" );
			return;
		}

		$parserOptions = ParserOptions::newFromAnon();
		$processed = 0;
		$written = 0;
		$last = 0;
		do {
			$rows = $dbr->newSelectQueryBuilder()
				->select( [ 'page_id', 'page_namespace', 'page_title' ] )
				->from( 'page' )
				->where( [
					'page_namespace' => $namespaces,
					'page_is_redirect' => 0,
					$dbr->expr( 'page_id', '>', $last ),
				] )
				->orderBy( 'page_id' )
				->limit( $this->getBatchSize() )
				->caller( __METHOD__ )
				->fetchResultSet();
			if ( $rows->numRows() === 0 ) {
				break;
			}
			foreach ( $rows as $row ) {
				$last = (int)$row->page_id;
				if ( $limit > 0 && $processed >= $limit ) {
					break 2;
				}
				$processed++;
				$title = Title::makeTitle( (int)$row->page_namespace, (string)$row->page_title );
				if ( $title === null ) {
					continue;
				}
				try {
					$page = $services->getWikiPageFactory()->newFromTitle( $title );
					$parserOutput = $page->getParserOutput( $parserOptions, null, true );
					if ( !$parserOutput instanceof ParserOutput ) {
						continue;
					}
					$desired = $parserOutput->getPageProperties()[PageIcon::PROP] ?? '';
					$currentProps = $services->getPageProps()->getProperties( $title, PageIcon::PROP );
					$current = $currentProps[$title->getArticleID()] ?? '';
					if ( $desired === '' || (string)$current === (string)$desired ) {
						continue;
					}
					$written++;
					if ( $dryRun ) {
						$this->output( "would set {$title->getPrefixedText()} => {$desired}\n" );
						continue;
					}
					$linksUpdate = new LinksUpdate( $title, $parserOutput, false );
					$linksUpdate->doUpdate();
					$this->output( "set {$title->getPrefixedText()} => {$desired}\n" );
				} catch ( \Throwable $e ) {
					$this->error( "failed {$title->getPrefixedText()}: {$e->getMessage()}\n" );
				}
			}
			if ( !$dryRun ) {
				$this->waitForReplication();
			}
		} while ( $rows->numRows() === $this->getBatchSize() );

		$this->output( "done: {$processed} scanned, {$written} "
			. ( $dryRun ? 'would be updated' : 'updated' ) . "\n" );
	}
}

$maintClass = BackfillPageIcons::class;
require_once MW_INSTALL_PATH . '/maintenance/Maintenance.php';
