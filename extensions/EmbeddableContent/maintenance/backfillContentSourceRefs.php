<?php
// phpcs:disable MediaWiki.Files.ClassMatchesFilename.WrongCase -- entry point name

declare( strict_types = 1 );

namespace EmbeddableContent\Maintenance;

use DataValues\MonolingualTextValue;
use DataValues\StringValue;
use EmbeddableContent\EmbeddableContentConfig;
use EmbeddableContent\Flow\SpecialContentFieldMap;
use EmbeddableContent\Flow\StatementGuidAssigner;
use EmbeddableContent\PropertyIdFactory;
use EmbeddableContent\Spec\ContentSourceRefs;
use MediaWiki\Maintenance\Maintenance;
use MediaWiki\User\User;
use Wikibase\DataModel\Entity\EntityIdValue;
use Wikibase\DataModel\Entity\Item;
use Wikibase\DataModel\Entity\ItemId;
use Wikibase\DataModel\Services\Statement\GuidGenerator;
use Wikibase\DataModel\Snak\PropertyValueSnak;
use Wikibase\Repo\WikibaseRepo;

/**
 * Backfills the `source` statements of math/quotation items from the
 * `<ref>{{#cite:Q…}}</ref>` citations inside their content and notes — the
 * same inference the Add and Update flows now run on save.
 *
 * Idempotent: an item whose source statements already carry every cited item
 * is untouched. Only the source property is written; content, notes, labels,
 * authors and the other statements are never changed.
 *
 * Options:
 *   --qid=Q1,Q2     the item(s) to backfill (required; e.g. --qid=Q4747)
 *   --apply         write the statement edits (default: dry run)
 *   --verify        after a run, exit 1 when a cited item still lacks its
 *                   source statement
 *   --user=NAME     save as this user (default: maintenance system user)
 *
 * Usage: sudo -u ronzz php maintenance/run.php \
 *            extensions/EmbeddableContent/maintenance/backfillContentSourceRefs.php \
 *            --qid=Q4747 --dry-run
 *
 * @license GPL-2.0-or-later
 */
class BackfillContentSourceRefs extends Maintenance {

	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Add source statements from <ref>{{#cite:Q…}}</ref> citations in content items.' );
		$this->addOption( 'qid', 'Item id(s) to process, comma-separated', true, true );
		$this->addOption( 'apply', 'Write the statement edits (default: dry run).' );
		$this->addOption( 'verify', 'Exit 1 when a cited item still lacks its source statement.' );
		$this->addOption( 'user', 'User to save as (default: maintenance system user)', false, true );
	}

	public function execute() {
		$apply = $this->hasOption( 'apply' );
		$verify = $this->hasOption( 'verify' );
		$config = $this->getServiceContainer()->get( 'EmbeddableContent.Config' );
		if ( !$config instanceof EmbeddableContentConfig ) {
			$this->fatalError( 'EmbeddableContent config service is not available.' );
		}
		$sourceProperty = $config->provenancePropertyIds()['source'] ?? null;
		if ( $sourceProperty === null ) {
			$this->fatalError( 'The instance config has no source property.' );
		}
		$qids = array_values( array_filter( array_map(
			static fn ( string $id ): string => strtoupper( trim( $id ) ),
			explode( ',', (string)$this->getOption( 'qid', '' ) )
		) ) );
		if ( $qids === [] ) {
			$this->fatalError( 'Pass at least one item id with --qid.' );
		}

		$user = $this->maintUser();
		$summary = 'Backfill content sources from inline <ref>{{#cite:…}}</ref> citations';
		$failed = 0;
		foreach ( $qids as $qid ) {
			if ( preg_match( '/^Q[1-9]\d*$/', $qid ) !== 1 ) {
				$this->error( "Skipping invalid item id \"{$qid}\".\n" );
				$failed++;
				continue;
			}
			try {
				$item = $this->loadItem( $qid );
			} catch ( \Throwable $e ) {
				$this->error( "Could not load {$qid}: {$e->getMessage()}\n" );
				$failed++;
				continue;
			}
			if ( !$item instanceof Item ) {
				$this->error( "Entity {$qid} is not an item.\n" );
				$failed++;
				continue;
			}
			$kind = $this->kindOf( $item, $config );
			if ( $kind === null ) {
				$this->error( "{$qid} is not a math or quotation item (no shared class).\n" );
				$failed++;
				continue;
			}
			$refs = ContentSourceRefs::extract( ...$this->contentTexts( $item, $kind, $config ) );
			if ( $refs === [] ) {
				$this->output( "{$qid} ({$kind}): no <ref>{{#cite:…}}</ref> citations.\n" );
				continue;
			}
			$existing = $this->entityIds( $item, $sourceProperty );
			$missing = array_values( array_diff( $refs, $existing ) );
			$this->output(
				"{$qid} ({$kind}): cited " . implode( ', ', $refs )
				. '; adding ' . ( $missing === [] ? '(nothing)' : implode( ', ', $missing ) ) . ".\n"
			);
			if ( $verify && $missing !== [] ) {
				$this->error( "VERIFY FAILED: {$qid} still lacks " . implode( ', ', $missing ) . ".\n" );
				$failed++;
				continue;
			}
			if ( !$apply ) {
				continue;
			}
			try {
				foreach ( $missing as $id ) {
					$item->getStatements()->addNewStatement(
						new PropertyValueSnak(
							PropertyIdFactory::create( $sourceProperty ),
							new EntityIdValue( new ItemId( $id ) )
						)
					);
				}
				StatementGuidAssigner::ensureGuids( $item, new GuidGenerator() );
				WikibaseRepo::getEntityStore()->saveEntity( $item, $summary, $user, EDIT_UPDATE );
			} catch ( \Throwable $e ) {
				$this->error( "Saving {$qid} failed: {$e->getMessage()}\n" );
				$failed++;
			}
		}

		if ( $verify && $failed > 0 ) {
			$this->fatalError( "{$failed} item(s) failed verification." );
		}
		if ( $failed > 0 ) {
			$this->fatalError( "{$failed} item(s) failed." );
		}
		$this->output( $apply ? "Backfill applied.\n" : "Dry run only; re-run with --apply to write.\n" );
	}

	/** @return string[] */
	private function contentTexts( Item $item, string $kind, EmbeddableContentConfig $config ): array {
		$payloadProperty = $config->payloadPropertyIds()[SpecialContentFieldMap::formKey( $kind )] ?? null;
		$texts = [];
		if ( $payloadProperty !== null ) {
			$texts = array_merge( $texts, $this->stringValues( $item, $payloadProperty ) );
		}
		if ( $kind === 'math' ) {
			foreach ( [ $config->notePropertyId(), $config->preNotePropertyId() ] as $propertyId ) {
				if ( $propertyId !== null ) {
					$texts = array_merge( $texts, $this->stringValues( $item, $propertyId ) );
				}
			}
		}
		if ( $kind === 'quotation' ) {
			$translationProperty = $config->translationPropertyId();
			if ( $translationProperty !== null ) {
				$texts = array_merge( $texts, $this->stringValues( $item, $translationProperty ) );
			}
		}
		return $texts;
	}

	/** @return string[] */
	private function stringValues( Item $item, string $propertyId ): array {
		$values = [];
		foreach ( $item->getStatements()->getByPropertyId( PropertyIdFactory::create( $propertyId ) ) as $statement ) {
			$value = $statement->getMainSnak()->getDataValue();
			if ( $value instanceof StringValue ) {
				$values[] = (string)$value->getValue();
			} elseif ( $value instanceof MonolingualTextValue ) {
				$values[] = (string)$value->getText();
			}
		}
		return $values;
	}

	/** @return string[] */
	private function entityIds( Item $item, string $propertyId ): array {
		$ids = [];
		foreach ( $item->getStatements()->getByPropertyId( PropertyIdFactory::create( $propertyId ) ) as $statement ) {
			$value = $statement->getMainSnak()->getDataValue();
			if ( $value instanceof EntityIdValue ) {
				$id = $value->getEntityId()->getSerialization();
				if ( !in_array( $id, $ids, true ) ) {
					$ids[] = $id;
				}
			}
		}
		return $ids;
	}

	private function kindOf( Item $item, EmbeddableContentConfig $config ): ?string {
		$classes = $config->classIds();
		$byClass = [];
		foreach ( [ 'math', 'quotation' ] as $kind ) {
			if ( isset( $classes[$kind] ) ) {
				$byClass[$classes[$kind]] = $kind;
			}
		}
		foreach ( $item->getStatements()->getByPropertyId(
			PropertyIdFactory::create( $config->instanceOfPropertyId() )
		) as $statement ) {
			$value = $statement->getMainSnak()->getDataValue();
			if ( !$value instanceof EntityIdValue ) {
				continue;
			}
			$id = $value->getEntityId()->getSerialization();
			if ( isset( $byClass[$id] ) ) {
				return $byClass[$id];
			}
		}
		return null;
	}

	private function loadItem( string $qid ): ?Item {
		$entity = WikibaseRepo::getEntityLookup()->getEntity( new ItemId( $qid ) );
		return $entity instanceof Item ? $entity : null;
	}

	private function maintUser(): User {
		$name = (string)$this->getOption( 'user', '' );
		if ( $name !== '' ) {
			$user = User::newFromName( $name );
			if ( $user === null || $user->getId() === 0 ) {
				$this->fatalError( "Unknown user \"{$name}\"." );
			}
			return $user;
		}
		return User::newSystemUser( User::MAINTENANCE_SCRIPT_USER, [ 'steal' => true ] );
	}
}

return BackfillContentSourceRefs::class;
