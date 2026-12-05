<?php
// phpcs:disable MediaWiki.Files.ClassMatchesFilename.WrongCase -- entry point name

declare( strict_types = 1 );

namespace EmbeddableContent\Maintenance;

use EmbeddableContent\Spec\SandboxPagePolicy;
use MediaWiki\Maintenance\Maintenance;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use Wikimedia\Rdbms\IDatabase;
use Wikibase\DataModel\Entity\Item;
use Wikibase\DataModel\Entity\ItemId;
use Wikibase\Repo\WikibaseRepo;

/**
 * Purges the house sandbox: stale scratch pages and the items sitelinked to
 * them.
 *
 * The sandbox is where the Veramiko models (and a human) put throwaway
 * validation pages: `User:RonzzWikiCowriterAI/Sandbox/<Model>`,
 * `GeoGebra:Sandbox/<Name>` and `Animation:Sandbox/<Name>`. Nothing there is a
 * deliverable, so the daily job deletes a page whose last revision is older
 * than the age window, then deletes its item only when the item's sole
 * sitelink is that page (never a real item that happens to be linked
 * elsewhere).
 *
 * Options:
 *   --dry-run            report the plan without deleting (default)
 *   --apply              delete the stale pages and their items
 *   --age-days=N         delete pages whose last revision is older than N
 *                        days (default 7)
 *   --verify             exit 1 when a stale page was not deleted
 *
 * Usage: sudo -u www-data php maintenance/run.php \
 *   extensions/EmbeddableContent/maintenance/purgeSandboxPages.php --apply
 *
 * @license GPL-2.0-or-later
 */
class PurgeSandboxPages extends Maintenance {

	/** The local sitelink site id (the same value OrphanItemDeleter uses). */
	private const SITE_ID = 'wikibase';

	private bool $apply;

	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Purge stale sandbox pages and their sitelinked items.' );
		$this->addOption( 'dry-run', 'Report without deleting (default).' );
		$this->addOption( 'apply', 'Delete the stale pages and items.' );
		$this->addOption(
			'age-days',
			'Delete pages whose last revision is older than this many days (default 7).',
			false,
			true
		);
		$this->addOption( 'verify', 'Exit 1 when a stale page was not deleted.' );
	}

	/**
	 * The sandbox prefixes, as namespace id => title prefix.
	 *
	 * @return array<int,string>
	 */
	private function prefixes(): array {
		$geogebra = defined( 'NS_GEOGEBRA' ) ? (int)NS_GEOGEBRA : 2022;
		$animation = defined( 'NS_ANIMATION' ) ? (int)NS_ANIMATION : 2020;
		return [
			NS_USER => 'RonzzWikiCowriterAI/Sandbox',
			$geogebra => 'Sandbox',
			$animation => 'Sandbox',
		];
	}

	public function execute() {
		$this->apply = $this->hasOption( 'apply' );
		$ageDays = (int)$this->getOption( 'age-days', '7' );
		if ( $ageDays <= 0 ) {
			$this->error( "--age-days must be a positive integer.\n" );
			$this->setExitStatus( 1 );
			return;
		}
		$ageSeconds = $ageDays * 24 * 60 * 60;
		$now = (int)wfTimestamp( TS_UNIX );
		$user = User::newSystemUser( 'Maintenance script', [ 'steal' => true ] );
		$services = MediaWikiServices::getInstance();
		$deletePageFactory = $services->getDeletePageFactory();
		$wikiPageFactory = $services->getWikiPageFactory();
		$entityLookup = WikibaseRepo::getEntityLookup();
		$entityStore = WikibaseRepo::getEntityStore();
		$siteLinkStore = WikibaseRepo::getStore()->newSiteLinkStore();
		$dbr = $this->getDB( DB_REPLICA );

		$scanned = 0;
		$stale = 0;
		$deleted = 0;
		$recent = 0;
		$failed = 0;

		foreach ( $this->prefixes() as $namespace => $prefix ) {
			$dbPrefix = str_replace( ' ', '_', $prefix );
			$res = $dbr->newSelectQueryBuilder()
				->select( [ 'page_namespace', 'page_title', 'rev_timestamp' ] )
				->from( 'page' )
				->join( 'revision', null, 'page_latest = rev_id' )
				->where( [ 'page_namespace' => $namespace ] )
				->andWhere( $dbr->makeList( [
					'page_title = ' . $dbr->addQuotes( $dbPrefix ),
					'page_title ' . $dbr->buildLike( $dbPrefix . '/', $dbr->anyString() ),
				], IDatabase::LIST_OR ) )
				->caller( __METHOD__ )
				->fetchResultSet();

			foreach ( $res as $row ) {
				$title = Title::makeTitleSafe( (int)$row->page_namespace, (string)$row->page_title );
				if ( $title === null ) {
					continue;
				}
				$scanned++;
				$lastWrite = wfTimestamp( TS_UNIX, (string)$row->rev_timestamp );
				if ( $lastWrite === false
					|| !SandboxPagePolicy::isExpired( (int)$lastWrite, $now, $ageSeconds )
				) {
					$recent++;
					continue;
				}
				$stale++;
				$prefixed = $title->getPrefixedText();
				$itemId = $siteLinkStore->getItemIdForLink( self::SITE_ID, $prefixed );
				$itemLabel = $itemId !== null ? ' + ' . $itemId->getSerialization() : '';
				if ( !$this->apply ) {
					$this->output( 'WOULD DELETE ' . $prefixed . $itemLabel . "\n" );
					continue;
				}
				if ( $this->deletePage( $wikiPageFactory, $deletePageFactory, $title, $user ) ) {
					$deleted++;
					if ( $itemId !== null ) {
						$this->deleteItemIfOurs( $entityLookup, $entityStore, $user, $itemId, $prefixed );
					}
					$this->output( 'DELETED ' . $prefixed . $itemLabel . "\n" );
				} else {
					$failed++;
				}
			}
		}

		$this->output( sprintf(
			"%s: scanned %d, stale %d, deleted %d, recent %d, failed %d\n",
			$this->apply ? 'applied' : 'dry-run',
			$scanned,
			$stale,
			$deleted,
			$recent,
			$failed
		) );

		if ( $this->hasOption( 'verify' ) && ( $failed > 0 || ( $this->apply && $deleted !== $stale ) ) ) {
			$this->error( "VERIFY FAILED: {$stale} stale, {$deleted} deleted, {$failed} failed\n" );
			$this->setExitStatus( 1 );
		}
	}

	private function deletePage(
		$wikiPageFactory,
		$deletePageFactory,
		Title $title,
		User $user
	): bool {
		$reason = 'Sandbox housekeeping: stale scratch page';
		try {
			$status = $deletePageFactory
				->newDeletePage( $wikiPageFactory->newFromTitle( $title ), $user )
				->setReason( $reason )
				->deleteUnsafe( 'delete' );
			if ( $status->isGood() ) {
				return true;
			}
			$this->error( 'FAILED page ' . $title->getPrefixedText() . ': '
				. $status->getMessage()->plain() . "\n" );
			return false;
		} catch ( \Throwable $e ) {
			$this->error( 'FAILED page ' . $title->getPrefixedText() . ': ' . $e->getMessage() . "\n" );
			return false;
		}
	}

	private function deleteItemIfOurs(
		$entityLookup,
		$entityStore,
		User $user,
		ItemId $itemId,
		string $pageName
	): void {
		$reason = 'Sandbox housekeeping: item of a stale scratch page';
		try {
			$entity = $entityLookup->getEntity( $itemId );
			if ( !$entity instanceof Item ) {
				return;
			}
			if ( !SandboxPagePolicy::itemBelongsToPage( $entity, $pageName ) ) {
				$this->output( '  KEEP ITEM ' . $itemId->getSerialization()
					. " (sitelinked elsewhere)\n" );
				return;
			}
			$entityStore->deleteEntity( $itemId, $reason, $user );
		} catch ( \Throwable $e ) {
			$this->error( '  item delete failed for ' . $itemId->getSerialization()
				. ': ' . $e->getMessage() . "\n" );
		}
	}

}

return PurgeSandboxPages::class;
