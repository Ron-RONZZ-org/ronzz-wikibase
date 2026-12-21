<?php
// phpcs:disable MediaWiki.Files.ClassMatchesFilename.WrongCase -- entry point name

declare( strict_types = 1 );

namespace EmbeddableContent\Maintenance;

use EmbeddableContent\EmbeddableContentConfig;
use MediaWiki\Extension\Animations\Flow\AnimationItemWriter;
use MediaWiki\Extension\Animations\Spec\AnimationContent;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Maintenance\Maintenance;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use Wikibase\DataModel\Entity\Item;
use Wikibase\DataModel\Entity\ItemId;
use Wikibase\Lib\Store\MatchingTermsLookup;
use Wikibase\Lib\TermIndexEntry;
use Wikibase\Repo\WikibaseRepo;

/**
 * Creates the semantic item (and its authorship/licence/topic facts) for the
 * Animation: pages that predate the item.
 *
 * The facts of the initial batch are the ported DoITPoMS animations and the
 * two house-made teaching animations; the values live in FACTS below. A page
 * without an entry still gets an item (label + class + description), so the
 * missing-authorship banner appears on it and Special:UpdateAnimationInfo
 * can complete it.
 *
 * The `Brittle fracture` Main page does not exist yet; `--apply` creates it
 * empty (its item is created by the new-page PageItemCreator hook) and uses
 * that item as the topic of the plane-crack animation.
 *
 * Options:
 *   --dry-run   report the plan without writing (default)
 *   --apply     create the items/pages and write the facts
 *   --verify    exit 1 when an HTML Animation: page still has no item
 *   --limit=N   stop after N pages
 *   --user=NAME save as this user (default: maintenance system user)
 *
 * Usage: sudo -u www-data php maintenance/run.php \
 *            extensions/EmbeddableContent/maintenance/backfillAnimationItems.php --dry-run
 *
 * @license GPL-2.0-or-later
 */
class BackfillAnimationItems extends Maintenance {

	/** The ported DoITPoMS author line (provenance comments in the pages). */
	private const DOITPOMS_AUTHOR = 'DoITPoMS, University of Cambridge; adapted for Libre Science by Rong Martin-Siebler ZHOU.';

	private const YEAR = '2026';

	/** Page title (without the Animation: prefix) => facts. */
	private const FACTS = [
		'BrittleFracture/Lennard-Jones potential' => [
			'author' => self::DOITPOMS_AUTHOR,
			'sourceUrl' => 'https://www.doitpoms.ac.uk/tlplib/brittle_fracture/bond_break.php',
			'topic' => 'Lennard-Jones potential',
		],
		'BrittleFracture/Plane crack' => [
			'author' => self::DOITPOMS_AUTHOR,
			'sourceUrl' => 'https://www.doitpoms.ac.uk/tlplib/brittle_fracture/bond_break.php',
			'topic' => 'Brittle fracture',
			'createPage' => 'Brittle fracture',
		],
		'PolymerBasics/Butane Newman projection' => [
			'author' => self::DOITPOMS_AUTHOR,
			'sourceUrl' => 'https://www.doitpoms.ac.uk/tlplib/polymerbasics/flexibility.php',
			'topic' => 'Polymer',
		],
		'PolymerBasics/Polyethene chain conformation' => [
			'author' => self::DOITPOMS_AUTHOR,
			'sourceUrl' => 'https://www.doitpoms.ac.uk/tlplib/polymerbasics/flexibility.php',
			'topic' => 'Polymer',
		],
		'PolymerBasics/Polymer identification' => [
			'author' => self::DOITPOMS_AUTHOR,
			'sourceUrl' => 'https://www.doitpoms.ac.uk/tlplib/polymerbasics/identification.php',
			'topic' => 'Polymer',
		],
		'PolymerBasics/Synthesis' => [
			'author' => self::DOITPOMS_AUTHOR,
			'sourceUrl' => 'https://www.doitpoms.ac.uk/tlplib/polymerbasics/synthesis.php',
			'topic' => 'Polymer',
		],
		'LinearAlgebra/Eigenfaces' => [
			'authorEntity' => 'Rong Martin-Siebler ZHOU',
			'topic' => 'Eigenvector and eigenvalue',
		],
		'Statistics/CorrelationCoefficient' => [
			'authorEntity' => 'Rong Martin-Siebler ZHOU',
			'topic' => 'Correlation',
		],
	];

	private EmbeddableContentConfig $config;

	private AnimationItemWriter $writer;

	private MatchingTermsLookup $termLookup;

	private bool $apply;

	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Create the semantic items of the existing Animation: pages.' );
		$this->addOption( 'dry-run', 'Report without writing (default).' );
		$this->addOption( 'apply', 'Write the items/pages/facts.' );
		$this->addOption( 'verify', 'Exit 1 when an HTML Animation: page has no item.' );
		$this->addOption( 'limit', 'Maximum pages to process', false, true );
		$this->addOption( 'user', 'User to save as (default: maintenance system user)', false, true );
	}

	public function execute() {
		$this->apply = $this->hasOption( 'apply' );
		$services = MediaWikiServices::getInstance();
		$this->config = $services->get( 'EmbeddableContent.Config' );
		$this->writer = $services->get( 'Animations.AnimationItemWriter' );
		$this->termLookup = WikibaseRepo::getMatchingTermsLookupFactory()
			->getLookupForSource( WikibaseRepo::getLocalEntitySource() );
		$user = $this->maintUser();

		$license = $this->config->licenseItems()['CC BY-NC-SA 4.0'] ?? null;
		if ( $license === null ) {
			$this->error( "The license item \"CC BY-NC-SA 4.0\" is not in the config's license list.\n" );
		}

		$pages = $this->animationPages();
		$limit = (int)$this->getOption( 'limit', 0 );
		$processed = 0;
		foreach ( $pages as $title ) {
			if ( $limit > 0 && $processed >= $limit ) {
				break;
			}
			$processed++;
			if ( !$this->apply && $this->writer->itemIdForTitle( $title ) !== null ) {
				$this->output( 'SKIP ' . $title->getPrefixedText() . " (item exists)\n" );
				continue;
			}
			$facts = self::FACTS[$title->getText()] ?? [];
			$record = [ 'year' => self::YEAR ];
			$content = $services->getWikiPageFactory()->newFromTitle( $title )->getContent();
			if ( $content instanceof \MediaWiki\Content\TextContent ) {
				// The item description derives from the document's meta tag.
				$record['content'] = $content->getText();
			}
			if ( $license !== null ) {
				$record['license'] = $license;
			}
			if ( isset( $facts['author'] ) ) {
				$record['author'] = $facts['author'];
			}
			if ( isset( $facts['authorEntity'] ) ) {
				$author = $this->findItemId( $facts['authorEntity'] );
				if ( $author === null ) {
					$this->error( '  author item not found: ' . $facts['authorEntity'] . "\n" );
				} else {
					$record['attributedTo'] = $author;
				}
			}
			if ( isset( $facts['sourceUrl'] ) ) {
				$record['sourceUrl'] = $facts['sourceUrl'];
			}
			if ( isset( $facts['topic'] ) ) {
				$topic = $this->resolveTopic( $facts, $user );
				if ( $topic === null ) {
					$this->error( '  topic item not found: ' . $facts['topic'] . "\n" );
				} else {
					$record['topic'] = $topic;
				}
			}
			$this->output( ( $this->apply ? 'ITEM ' : 'WOULD ITEM ' ) . $title->getPrefixedText()
				. ' — ' . $this->describe( $record ) . "\n" );
			if ( !$this->apply ) {
				continue;
			}
			try {
				$itemId = $this->writer->createOrReuse(
					$title,
					$record,
					'Create the animation metadata item',
					$user
				);
				if ( $itemId === null ) {
					$this->error( '  no animation class configured; item skipped' . "\n" );
				}
			} catch ( \Throwable $e ) {
				$this->error( '  failed: ' . $e->getMessage() . "\n" );
			}
		}

		if ( $this->hasOption( 'verify' ) ) {
			$missing = 0;
			foreach ( $this->animationPages() as $title ) {
				if ( $this->writer->itemIdForTitle( $title ) === null ) {
					$missing++;
					$this->error( 'NO ITEM: ' . $title->getPrefixedText() . "\n" );
				}
			}
			if ( $missing > 0 ) {
				$this->fatalError( "{$missing} Animation: page(s) have no item." );
			}
			$this->output( "verify OK\n" );
		}
	}

	/** @return Title[] the HTML Animation: pages (`.js` libraries excluded) */
	private function animationPages(): array {
		$namespace = defined( 'NS_ANIMATION' ) ? (int)NS_ANIMATION : 2020;
		$dbr = $this->getServiceContainer()->getDBLoadBalancer()->getConnection( DB_REPLICA );
		$rows = $dbr->select(
			'page',
			[ 'page_title' ],
			[ 'page_namespace' => $namespace ],
			__METHOD__,
			[ 'ORDER BY' => 'page_title' ]
		);
		$factory = $this->getServiceContainer()->getWikiPageFactory();
		$pages = [];
		foreach ( $rows as $row ) {
			$title = Title::makeTitle( $namespace, (string)$row->page_title );
			if ( $title === null || str_ends_with( strtolower( $title->getText() ), '.js' ) ) {
				continue;
			}
			$content = $factory->newFromTitle( $title )->getContent();
			if ( !$content instanceof \MediaWiki\Content\TextContent ) {
				continue;
			}
			if ( AnimationContent::looksLikeHtml( $content->getText() ) ) {
				$pages[] = $title;
			}
		}
		return $pages;
	}

	/**
	 * Resolve the topic label; on --apply, create the `Brittle fracture` Main
	 * page first so its item (and the topic id) exists.
	 *
	 * @param array<string,string> $facts
	 */
	private function resolveTopic( array $facts, User $user ): ?string {
		$label = $facts['topic'] ?? '';
		$id = $this->findItemId( $label );
		if ( $id !== null ) {
			return $id;
		}
		$page = $facts['createPage'] ?? null;
		if ( $page === null || !$this->apply ) {
			return $this->findItemId( $label );
		}
		$title = Title::newFromText( $page, NS_MAIN );
		if ( $title === null ) {
			return null;
		}
		if ( !$title->exists() ) {
			$status = $this->getServiceContainer()->getWikiPageFactory()
				->newFromTitle( $title )
				->doUserEditContent(
					new WikitextContent( '' ),
					$user,
					'Create the topic page for the brittle-fracture animations',
					EDIT_NEW
				);
			if ( !$status->isOK() ) {
				$this->error( '  could not create the topic page: '
					. $status->getMessage()->plain() . "\n" );
				return null;
			}
		}
		return $this->findItemId( $label );
	}

	private function findItemId( string $label ): ?string {
		try {
			$entries = $this->termLookup->getMatchingTerms(
				$label,
				Item::ENTITY_TYPE,
				'en',
				TermIndexEntry::TYPE_LABEL,
				[ 'caseSensitive' => false ]
			);
		} catch ( \Throwable $e ) {
			return null;
		}
		foreach ( $entries as $entry ) {
			$id = $entry->getEntityId();
			if ( $id instanceof ItemId ) {
				return $id->getSerialization();
			}
		}
		return null;
	}

	/** @param array<string,string> $record */
	private function describe( array $record ): string {
		$parts = [];
		foreach ( [ 'attributedTo', 'author', 'sourceUrl', 'license', 'topic', 'year' ] as $field ) {
			if ( isset( $record[$field] ) && $record[$field] !== '' ) {
				$parts[] = $field . '=' . $record[$field];
			}
		}
		return implode( ', ', $parts );
	}

	private function maintUser(): User {
		$name = (string)$this->getOption( 'user', '' );
		if ( $name !== '' ) {
			return User::newFromName( $name ) ?? User::newSystemUser( 'Maintenance script', [ 'steal' ] );
		}
		return User::newSystemUser( 'Maintenance script', [ 'steal' ] );
	}
}

return BackfillAnimationItems::class;
