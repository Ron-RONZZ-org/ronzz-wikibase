<?php
// phpcs:disable MediaWiki.Files.ClassMatchesFilename.WrongCase -- entry point name

declare( strict_types = 1 );

namespace EmbeddableContent\Maintenance;

use EmbeddableContent\Spec\FileLabelSuffix;
use MediaWiki\Maintenance\Maintenance;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use Wikibase\DataModel\Entity\Item;
use Wikibase\DataModel\Entity\ItemId;
use Wikibase\Repo\WikibaseRepo;

/**
 * Appends the ` (File)` disambiguation suffix to the label of every item
 * sitelinked to a File: page (the image/access-file items created before the
 * suffix became the convention).
 *
 * Idempotent: an item whose label already ends with the suffix is skipped, so
 * a re-run after the fix is a no-op. Only the `en` label is written (the
 * Add* / upload flows store the item label as the English term); an item with
 * no English label keeps its first language label as the base.
 *
 * Safety: only the label changes — statements, descriptions, sitelinks and
 * the File: page itself are untouched.
 *
 * Options:
 *   --dry-run   list what would change (default when --apply is absent)
 *   --apply     write the label edits
 *   --verify    after a run, exit 1 when an eligible item still lacks the
 *               suffix
 *   --limit=N   stop after N eligible items
 *   --user=NAME save as this user (default: maintenance system user)
 *
 * Usage: sudo -u www-data php maintenance/run.php \
 *            extensions/EmbeddableContent/maintenance/backfillFileItemLabels.php --dry-run
 *
 * @license GPL-2.0-or-later
 */
class BackfillFileItemLabels extends Maintenance {

	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Append the " (File)" suffix to the labels of File: page items.' );
		$this->addOption( 'dry-run', 'List the items without saving (default).' );
		$this->addOption( 'apply', 'Write the label edits.' );
		$this->addOption( 'verify', 'Exit 1 when an eligible item still lacks the suffix.' );
		$this->addOption( 'limit', 'Maximum items to process', false, true );
		$this->addOption( 'user', 'User to save as (default: maintenance system user)', false, true );
	}

	public function execute() {
		$apply = $this->hasOption( 'apply' );
		$verify = $this->hasOption( 'verify' );
		$limit = (int)$this->getOption( 'limit', 0 );
		$user = $this->maintUser();
		$summary = 'File item label: add the " (File)" disambiguation suffix';

		$eligible = 0;
		$changed = 0;
		foreach ( $this->fileItemRows() as $row ) {
			if ( $limit > 0 && $eligible >= $limit ) {
				break;
			}
			$title = Title::makeTitle( NS_FILE, (string)$row->page_title );
			if ( $title === null ) {
				continue;
			}
			$item = $this->loadItem( (string)$row->pp_value );
			if ( $item === null ) {
				continue;
			}
			$current = $this->currentLabel( $item, $title );
			$target = FileLabelSuffix::apply( $current );
			if ( $current === $target ) {
				continue;
			}
			$eligible++;
			$this->output( ( $apply ? 'RENAME ' : 'WOULD RENAME ' )
				. $title->getPrefixedText() . ' → "' . $target . "\"\n" );
			if ( !$apply ) {
				continue;
			}
			try {
				$item->setLabel( 'en', $target );
				WikibaseRepo::getEntityStore()->saveEntity( $item, $summary, $user, EDIT_UPDATE );
			} catch ( \Throwable $e ) {
				$this->error( '  failed: ' . $e->getMessage() . "\n" );
				continue;
			}
			$changed++;
		}

		$this->output( "eligible: {$eligible}, changed: {$changed}\n" );
		if ( $verify ) {
			$missing = 0;
			foreach ( $this->fileItemRows() as $row ) {
				$title = Title::makeTitle( NS_FILE, (string)$row->page_title );
				if ( $title === null ) {
					continue;
				}
				$item = $this->loadItem( (string)$row->pp_value );
				if ( $item === null ) {
					continue;
				}
				$current = $this->currentLabel( $item, $title );
				if ( $current !== FileLabelSuffix::apply( $current ) ) {
					$missing++;
					$this->error( 'STILL BARE: ' . $title->getPrefixedText()
						. ' ("' . $current . "\")\n" );
				}
			}
			if ( $missing > 0 ) {
				$this->fatalError( "{$missing} File: item(s) still lack the \" (File)\" suffix." );
			}
			$this->output( "verify OK\n" );
		}
	}

	/**
	 * File: pages carrying a sitelinked item.
	 *
	 * @return iterable<object{page_title:string,pp_value:string}>
	 */
	private function fileItemRows(): iterable {
		$dbr = $this->getServiceContainer()->getDBLoadBalancer()->getConnection( DB_REPLICA );
		return $dbr->select(
			[ 'page', 'page_props' ],
			[ 'page_title', 'pp_value' ],
			[ 'page_namespace' => NS_FILE, 'pp_propname' => 'wikibase_item' ],
			__METHOD__,
			[ 'ORDER BY' => 'page_title' ],
			[ 'page_props' => [ 'JOIN', 'pp_page = page_id' ] ]
		);
	}

	private function loadItem( string $itemId ): ?Item {
		if ( preg_match( '/^Q[1-9]\d*$/', $itemId ) !== 1 ) {
			return null;
		}
		try {
			$entity = WikibaseRepo::getEntityLookup()->getEntity( new ItemId( $itemId ) );
		} catch ( \Throwable $e ) {
			return null;
		}
		return $entity instanceof Item ? $entity : null;
	}

	/**
	 * The label to base the suffix on: the English term, else the item's
	 * first language term, else the file name without extension.
	 */
	private function currentLabel( Item $item, Title $title ): string {
		$labels = $item->getLabels()->toTextArray();
		$current = (string)( $labels['en'] ?? ( $labels !== [] ? reset( $labels ) : '' ) );
		if ( trim( $current ) !== '' ) {
			return trim( $current );
		}
		return (string)preg_replace( '/\.[^.]+$/', '', $title->getText() );
	}

	private function maintUser(): User {
		$name = (string)$this->getOption( 'user', '' );
		if ( $name !== '' ) {
			return User::newFromName( $name ) ?? User::newSystemUser( 'Maintenance script', [ 'steal' ] );
		}
		return User::newSystemUser( 'Maintenance script', [ 'steal' ] );
	}
}

return BackfillFileItemLabels::class;
