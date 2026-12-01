<?php
// phpcs:disable MediaWiki.Files.ClassMatchesFilename.WrongCase -- entry point name

declare( strict_types = 1 );

namespace EmbeddableContent\Maintenance;

use MediaWiki\Maintenance\Maintenance;
use MediaWiki\User\User;
use Wikibase\DataModel\Entity\Property;
use Wikibase\DataModel\Entity\NumericPropertyId;
use Wikibase\Lib\Store\MatchingTermsLookup;
use Wikibase\Lib\TermIndexEntry;
use Wikibase\Repo\WikibaseRepo;

/**
 * Renames the generalized vocabulary properties on an existing instance:
 *
 *   describes    → topic        (aliases: describes / décrit / priskribas)
 *   image author → author name  (aliases: image author / auteur de l'image /
 *                                bildaŭtoro)
 *
 * The manifest (manifests/properties.csv) carries the NEW labels; this
 * script must run BEFORE re-seeding on an instance that already has the old
 * labels, otherwise the create-only importer finds no "topic"/"author name"
 * label and creates a duplicate property.
 *
 * Idempotent: a property already carrying the new English label is skipped
 * (aliases/descriptions are still ensured). Resolution is by the OLD English
 * label through the term store — no property id is hardcoded (the id differs
 * between the dev and production instances).
 *
 * Options:
 *   --dry-run   report what would change (default when --apply is absent)
 *   --apply     write the edits
 *   --verify    exit 1 unless every new label exists and the old label is an
 *               alias
 *
 * Usage: sudo -u www-data php maintenance/run.php \
 *            extensions/EmbeddableContent/maintenance/renameVocabularyTerms.php --apply
 *
 * @license GPL-2.0-or-later
 */
class RenameVocabularyTerms extends Maintenance {

	/** Old English label => new terms. */
	private const RENAMES = [
		'describes' => [
			'labels' => [ 'en' => 'topic', 'fr' => 'sujet', 'eo' => 'temo' ],
			'aliases' => [
				'en' => [ 'describes' ],
				'fr' => [ 'décrit' ],
				'eo' => [ 'priskribas' ],
			],
			'descriptions' => [
				'en' => 'the subject this work or expression is about',
				'fr' => 'le sujet dont cette œuvre ou cette expression traite',
				'eo' => 'la subjekto, pri kiu ĉi tiu verko aŭ esprimo temas',
			],
		],
		'image author' => [
			'labels' => [ 'en' => 'author name', 'fr' => "nom de l'auteur", 'eo' => 'aŭtora nomo' ],
			'aliases' => [
				'en' => [ 'image author' ],
				'fr' => [ "auteur de l'image" ],
				'eo' => [ 'bildaŭtoro' ],
			],
			'descriptions' => [
				'en' => 'the name of the person or organization that created this work, as free text',
				'fr' => "le nom de la personne ou de l'organisation qui a créé cette œuvre, en texte libre",
				'eo' => 'la nomo de la persono aŭ organizaĵo, kiu kreis ĉi tiun verkon, kiel libera teksto',
			],
		],
	];

	private MatchingTermsLookup $termLookup;

	private bool $apply;

	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Rename the describes→topic and image author→author name properties.' );
		$this->addOption( 'dry-run', 'Report without writing (default).' );
		$this->addOption( 'apply', 'Write the edits.' );
		$this->addOption( 'verify', 'Exit 1 unless the rename is complete.' );
		$this->addOption( 'user', 'User to save as (default: maintenance system user)', false, true );
	}

	public function execute() {
		$this->apply = $this->hasOption( 'apply' );
		$this->termLookup = WikibaseRepo::getMatchingTermsLookupFactory()
			->getLookupForSource( WikibaseRepo::getLocalEntitySource() );
		$user = $this->maintUser();

		$problems = 0;
		foreach ( self::RENAMES as $oldLabel => $rename ) {
			$id = $this->findPropertyId( $oldLabel )
				?? $this->findPropertyId( $rename['labels']['en'] );
			if ( $id === null ) {
				$this->error( "Could not resolve the property \"{$oldLabel}\" or \"{$rename['labels']['en']}\".\n" );
				$problems++;
				continue;
			}
			$property = WikibaseRepo::getEntityLookup()->getEntity( new NumericPropertyId( $id ) );
			if ( !$property instanceof Property ) {
				$this->error( "Entity {$id} is not a property.\n" );
				$problems++;
				continue;
			}
			$changed = $this->applyRename( $property, $rename, $this->apply );
			$this->output( ( $this->apply ? 'RENAME ' : 'WOULD RENAME ' ) . $id
				. ' ("' . $oldLabel . '" → "' . $rename['labels']['en'] . '")'
				. ( $changed ? '' : ' — already renamed' ) . "\n" );
			if ( $this->apply && $changed ) {
				try {
					WikibaseRepo::getEntityStore()->saveEntity(
						$property,
						'Vocabulary: rename ' . $oldLabel . ' to ' . $rename['labels']['en'],
						$user,
						EDIT_UPDATE
					);
				} catch ( \Throwable $e ) {
					$this->error( '  failed: ' . $e->getMessage() . "\n" );
					$problems++;
				}
			}
			if ( $this->hasOption( 'verify' ) && !$this->isRenamed( $property, $rename ) ) {
				$this->error( "VERIFY FAILED: {$id} is not fully renamed.\n" );
				$problems++;
			}
		}
		if ( $problems > 0 ) {
			$this->fatalError( "{$problems} rename problem(s)." );
		}
	}

	/**
	 * @param array{labels:array<string,string>,aliases:array<string,string[]>,descriptions:array<string,string>} $rename
	 * @return bool whether anything had to change
	 */
	private function applyRename( Property $property, array $rename, bool $write ): bool {
		$changed = false;
		foreach ( $rename['labels'] as $language => $label ) {
			$current = $property->getLabels()->getByLanguage( $language )?->getText();
			if ( $current !== $label ) {
				$changed = true;
				if ( $write ) {
					$property->setLabel( $language, $label );
				}
			}
		}
		foreach ( $rename['descriptions'] as $language => $description ) {
			$current = $property->getDescriptions()->getByLanguage( $language )?->getText();
			if ( $current !== $description ) {
				$changed = true;
				if ( $write ) {
					$property->setDescription( $language, $description );
				}
			}
		}
		foreach ( $rename['aliases'] as $language => $newAliases ) {
			$groups = $property->getAliasGroups();
			$existing = $groups->hasGroupForLanguage( $language )
				? $groups->getByLanguage( $language )->getAliases()
				: [];
			$merged = $existing;
			$seen = array_map( 'strtolower', $existing );
			foreach ( $newAliases as $alias ) {
				if ( !in_array( strtolower( $alias ), $seen, true ) ) {
					$merged[] = $alias;
					$seen[] = strtolower( $alias );
					$changed = true;
				}
			}
			if ( $write && $merged !== $existing ) {
				$property->setAliases( $language, $merged );
			}
		}
		return $changed;
	}

	/** @param array{labels:array<string,string>,aliases:array<string,string[]>} $rename */
	private function isRenamed( Property $property, array $rename ): bool {
		$label = $property->getLabels()->getByLanguage( 'en' )?->getText();
		if ( $label !== $rename['labels']['en'] ) {
			return false;
		}
		$groups = $property->getAliasGroups();
		$aliases = array_map(
			'strtolower',
			$groups->hasGroupForLanguage( 'en' )
				? $groups->getByLanguage( 'en' )->getAliases()
				: []
		);
		foreach ( $rename['aliases']['en'] as $alias ) {
			if ( !in_array( strtolower( $alias ), $aliases, true ) ) {
				return false;
			}
		}
		return true;
	}

	private function findPropertyId( string $label ): ?string {
		try {
			$entries = $this->termLookup->getMatchingTerms(
				$label,
				Property::ENTITY_TYPE,
				'en',
				TermIndexEntry::TYPE_LABEL,
				[ 'caseSensitive' => false ]
			);
		} catch ( \Throwable $e ) {
			return null;
		}
		foreach ( $entries as $entry ) {
			$id = $entry->getEntityId();
			if ( $id !== null ) {
				return $id->getSerialization();
			}
		}
		return null;
	}

	private function maintUser(): User {
		$name = (string)$this->getOption( 'user', '' );
		if ( $name !== '' ) {
			return User::newFromName( $name ) ?? User::newSystemUser( 'Maintenance script', [ 'steal' ] );
		}
		return User::newSystemUser( 'Maintenance script', [ 'steal' ] );
	}
}

return RenameVocabularyTerms::class;
