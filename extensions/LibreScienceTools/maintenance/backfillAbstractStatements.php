<?php
// phpcs:disable MediaWiki.Files.ClassMatchesFilename.WrongCase -- entry point name

declare( strict_types = 1 );

namespace LibreScienceTools\Maintenance;

use LibreScienceTools\LibreScienceToolsConfig;
use LibreScienceTools\Spec\AbstractSection;
use LibreScienceTools\Spec\AbstractValue;
use MediaWiki\Maintenance\Maintenance;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use Wikibase\DataModel\Entity\Item;
use Wikibase\Repo\WikibaseRepo;

/**
 * Migrates the abstract of Source: pages from page prose to a
 * monolingual-text statement.
 *
 * The abstract used to be written as the `== Abstract ==` section of the
 * classic Source: page. It is now an item statement (one claim per
 * language) and the section renders it through `{{#source-abstract:}}`.
 * This script, for every Source: page whose `== Abstract ==` body is still
 * prose:
 *
 *   1. finds the page's sitelinked item,
 *   2. when the item carries NO abstract statement yet, creates one from the
 *      prose (language = the item's label language, else the page content
 *      language),
 *   3. rewrites the section body to `{{#source-abstract:}}`.
 *
 * Idempotent: an item that already has abstract statements is never
 * re-created (its page section is still normalised to the parser call), and
 * a page already rendering the call is skipped. Run on the wiki host (the
 * loopback is fine).
 *
 * Options:
 *   --execute       write the changes (default: dry run)
 *   --page=TITLE    process one Source: page (e.g. --page="Source:Beloved")
 *   --limit=N       stop after N pages (0 = no limit)
 *   --verify        exit 1 when a page still needs migration after the run
 *   --user=NAME     save as this user (default: maintenance system user)
 *
 * Usage (host): php maintenance/run.php \
 *   extensions/LibreScienceTools/maintenance/backfillAbstractStatements.php \
 *   --execute
 *
 * @license GPL-2.0-or-later
 */
class BackfillAbstractStatements extends Maintenance {

	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Migrate Source: == Abstract == page prose to abstract statements.' );
		$this->addOption( 'execute', 'Write the statement and page changes (default: dry run).' );
		$this->addOption( 'page', 'Process only this Source: page title', false, true );
		$this->addOption( 'limit', 'Stop after N pages (0 = no limit)', false, true );
		$this->addOption( 'verify', 'Exit 1 when a page still needs migration after the run.' );
		$this->addOption( 'user', 'User to save as (default: maintenance system user)', false, true );
	}

	public function execute() {
		$execute = $this->hasOption( 'execute' );
		$verify = $this->hasOption( 'verify' );
		$limit = (int)$this->getOption( 'limit', '0' );
		/** @var LibreScienceToolsConfig $config */
		$config = $this->getServiceContainer()->get( 'LibreScienceTools.Config' );
		if ( !$config instanceof LibreScienceToolsConfig ) {
			$this->fatalError( 'LibreScienceTools config service is not available.' );
		}
		$abstractProperty = $config->sourcePropertyIds()['abstract'] ?? null;
		if ( $abstractProperty === null ) {
			$this->fatalError( 'The instance config has no abstract property — run the seed first.' );
		}
		$sourceProperty = $config->sourcePropertyIds()['contentSource'] ?? null;
		$user = $this->maintUser();
		$summary = 'Migrate the abstract to a statement (backfill)';
		$processed = 0;
		$migrated = 0;
		$rewritten = 0;
		$skipped = 0;
		$failed = 0;

		$titles = $this->sourcePages();
		foreach ( $titles as $title ) {
			if ( $limit > 0 && $processed >= $limit ) {
				break;
			}
			$processed++;
			try {
				$result = $this->processPage(
					$title,
					$user,
					$summary,
					$config,
					$abstractProperty,
					$sourceProperty,
					$execute
				);
			} catch ( \Throwable $e ) {
				$this->error( "{$title->getPrefixedText()}: {$e->getMessage()}\n" );
				$failed++;
				continue;
			}
			switch ( $result ) {
				case 'migrated':
					$migrated++;
					break;
				case 'rewritten':
					$rewritten++;
					break;
				case 'needs-migration':
					$skipped++;
					if ( $verify ) {
						$this->error( "VERIFY FAILED: {$title->getPrefixedText()} still has abstract prose.\n" );
						$failed++;
					}
					break;
				default:
					$skipped++;
			}
		}

		$this->output(
			"Scanned {$processed} page(s): {$migrated} migrated, {$rewritten} section rewritten, "
			. "{$skipped} skipped, {$failed} failed.\n"
		);
		if ( $verify && $failed > 0 ) {
			$this->fatalError( "{$failed} page(s) failed verification." );
		}
		if ( $failed > 0 ) {
			$this->fatalError( "{$failed} page(s) failed." );
		}
		$this->output( $execute ? "Backfill applied.\n" : "Dry run only; re-run with --execute to write.\n" );
	}

	/** @return Title[] */
	private function sourcePages(): array {
		$page = trim( (string)$this->getOption( 'page', '' ) );
		if ( $page !== '' ) {
			$title = Title::newFromText( $page );
			return $title !== null && $title->getNamespace() === NS_SOURCE ? [ $title ] : [];
		}
		$dbr = $this->getServiceContainer()->getConnectionProvider()->getReplicaDatabase();
		$res = $dbr->newSelectQueryBuilder()
			->select( [ 'page_title' ] )
			->from( 'page' )
			->where( [
				'page_namespace' => NS_SOURCE,
				'page_is_redirect' => 0,
			] )
			->orderBy( 'page_title' )
			->caller( __METHOD__ )
			->fetchResult();
		$titles = [];
		foreach ( $res as $row ) {
			$title = Title::makeTitleSafe( NS_SOURCE, (string)$row->page_title );
			if ( $title !== null ) {
				$titles[] = $title;
			}
		}
		return $titles;
	}

	/**
	 * @return string 'migrated'|'rewritten'|'needs-migration'|'skip'
	 */
	private function processPage(
		Title $title,
		User $user,
		string $summary,
		LibreScienceToolsConfig $config,
		string $abstractProperty,
		?string $sourceProperty,
		bool $execute
	): string {
		$wikiPage = $this->getServiceContainer()->getWikiPageFactory()->newFromTitle( $title );
		$content = $wikiPage->getContent();
		if ( !$content instanceof \MediaWiki\Content\WikitextContent ) {
			return 'skip';
		}
		$wikitext = $content->getText();
		$prose = AbstractSection::extract( $wikitext );
		if ( $prose === null || AbstractSection::isParserCall( $prose ) ) {
			return 'skip';
		}
		$itemId = WikibaseRepo::getStore()->newSiteLinkStore()
			->getItemIdForLink( 'wikibase', $title->getPrefixedText() );
		if ( $itemId === null ) {
			$this->output( "{$title->getPrefixedText()}: no sitelinked item — skipped.\n" );
			return 'skip';
		}
		$entity = WikibaseRepo::getEntityLookup()->getEntity( $itemId );
		if ( !$entity instanceof Item ) {
			return 'skip';
		}
		$existing = AbstractValue::rowsFromItem( $entity, $abstractProperty, $sourceProperty );
		$hasStatement = false;
		foreach ( $existing as $row ) {
			if ( trim( $row['text'] ) !== '' ) {
				$hasStatement = true;
				break;
			}
		}
		$newWikitext = AbstractSection::replaceBody( $wikitext );
		if ( $newWikitext === null ) {
			return 'skip';
		}
		$label = $title->getPrefixedText();
		if ( $hasStatement ) {
			$this->output( "{$label} ({$itemId->getSerialization()}): statements exist; rewriting the section only.\n" );
			if ( $execute ) {
				$status = $wikiPage->doUserEditContent(
					new \MediaWiki\Content\WikitextContent( $newWikitext ),
					$user,
					$summary,
					EDIT_UPDATE
				);
				if ( !$status->isGood() ) {
					throw new \RuntimeException( 'page save failed: ' . $status->getMessage() );
				}
			} elseif ( $this->hasOption( 'verify' ) ) {
				return 'needs-migration';
			}
			return 'rewritten';
		}
		$language = $this->statementLanguage( $entity, $title );
		$this->output(
			"{$label} ({$itemId->getSerialization()}): creating abstract statement "
			. "(language {$language}, " . strlen( $prose ) . " bytes).\n"
		);
		if ( !$execute ) {
			return $this->hasOption( 'verify' ) ? 'needs-migration' : 'migrated';
		}
		AbstractValue::addStatements(
			$entity,
			[ [ 'language' => $language, 'text' => $prose, 'source' => '' ] ],
			$abstractProperty,
			$sourceProperty
		);
		\LibreScienceTools\Flow\StatementGuidAssigner::ensureGuids(
			$entity,
			new \Wikibase\DataModel\Services\Statement\GuidGenerator()
		);
		WikibaseRepo::getEntityStore()->saveEntity(
			$entity,
			$summary,
			$user,
			$entity->getId() !== null ? EDIT_UPDATE : EDIT_NEW
		);
		$status = $wikiPage->doUserEditContent(
			new \MediaWiki\Content\WikitextContent( $newWikitext ),
			$user,
			$summary,
			EDIT_UPDATE
		);
		if ( !$status->isGood() ) {
			throw new \RuntimeException( 'page save failed: ' . $status->getMessage() );
		}
		return 'migrated';
	}

	/**
	 * The statement language: the item's label language (the first label),
	 * else the page content language.
	 */
	private function statementLanguage( Item $item, Title $title ): string {
		$labels = $item->getLabels()->toArray();
		foreach ( $labels as $language => $_ ) {
			if ( is_string( $language ) && $language !== '' ) {
				return $language;
			}
		}
		return $title->getPageLanguage()->getCode();
	}

	private function maintUser(): User {
		$name = (string)$this->getOption( 'user', '' );
		if ( $name !== '' ) {
			return User::newFromName( $name ) ?? User::newSystemUser( 'Maintenance script', [ 'steal' ] );
		}
		return User::newSystemUser( 'Maintenance script', [ 'steal' ] );
	}
}

return BackfillAbstractStatements::class;
