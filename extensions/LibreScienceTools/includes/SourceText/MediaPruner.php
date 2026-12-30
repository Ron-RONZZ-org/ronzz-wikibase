<?php

declare( strict_types = 1 );

namespace LibreScienceTools\SourceText;

use LibreScienceTools\Spec\SourceMediaPrune;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use Wikibase\DataModel\Entity\Item;

/**
 * Deletes a Source's stale LLM-context media companion Files: media whose id
 * the current companion text no longer references, and duplicate-extension
 * files of a referenced id superseded by a newer upload (e.g. an old
 * PDF-tier `.png` shadowed by the converted-tier `.jpeg` of the same id).
 *
 * The selection rules are the pure `Spec\SourceMediaPrune`; this class is
 * the MediaWiki-bound half. It reads the media list from the PRIMARY
 * database connection so files uploaded by the same maintenance run are seen,
 * and deletes each stale File through the normal MediaWiki deletion path
 * (`LocalFile::deleteFile()` + `DeletePage::deleteUnsafe()`, as
 * `maintenance/deleteBatch.php` does) so the binary, the File page and the
 * delete log stay consistent.
 *
 * A Source with no readable companion is skipped untouched (never prune
 * without knowing what the current text references); failures are logged at
 * WARNING and counted, never fatal to a batch run.
 *
 * MediaWiki-bound (CompanionStore / MediaStore / Title / User).
 *
 * @license GPL-2.0-or-later
 */
final class MediaPruner {

	/** The delete reason recorded on the File page and the file log. */
	public const DELETE_REASON = 'Stale Source media companion: not referenced by the current companion';

	/**
	 * Prune one Source's stale media companions.
	 *
	 * Options: `dryRun` (report only, delete nothing), `user` (the deleting
	 * user; defaults to the maintenance user), `text` (use this companion
	 * text instead of reading the stored companion File — the caller just
	 * built it).
	 *
	 * @param array{dryRun?:bool,user?:User,text?:string} $options
	 * @return array{kept:int,stale:int,deleted:int,failed:int,bytes:int,titles:list<string>,dryRun:bool,skipped:bool,reason:string}
	 */
	public static function prune( Item $source, array $options = [] ): array {
		$dryRun = !empty( $options['dryRun'] );
		$result = [
			'kept' => 0,
			'stale' => 0,
			'deleted' => 0,
			'failed' => 0,
			'bytes' => 0,
			'titles' => [],
			'dryRun' => $dryRun,
			'skipped' => true,
			'reason' => '',
		];
		$text = $options['text'] ?? null;
		if ( !is_string( $text ) ) {
			$companion = CompanionStore::read( $source );
			if ( $companion === null ) {
				$result['reason'] = 'no readable companion';
				wfLogWarning(
					'MediaPruner: source has no readable companion; media left untouched'
				);
				return $result;
			}
			$text = $companion['text'];
		}
		$user = $options['user'] ?? null;
		if ( !$user instanceof User ) {
			$user = User::newSystemUser( User::MAINTENANCE_SCRIPT_USER, [ 'steal' => true ] );
		}
		if ( !$user instanceof User ) {
			$result['reason'] = 'no usable maintenance user';
			wfLogWarning( 'MediaPruner: no usable user; media left untouched' );
			return $result;
		}
		$referenced = SourceMediaPrune::referencedIds( $text );
		$entries = MediaStore::listMedia( $source, DB_PRIMARY );
		$selection = SourceMediaPrune::select( $entries, $referenced );
		$result['skipped'] = false;
		$result['kept'] = count( $selection['keep'] );
		$result['stale'] = count( $selection['delete'] );
		foreach ( $selection['delete'] as $entry ) {
			$result['titles'][] = (string)$entry['titleText'];
			$result['bytes'] += (int)( $entry['bytes'] ?? 0 );
		}
		if ( $dryRun ) {
			return $result;
		}
		foreach ( $selection['delete'] as $entry ) {
			$titleText = (string)$entry['titleText'];
			$title = Title::newFromText( $titleText );
			if ( $title === null || $title->getNamespace() !== NS_FILE ) {
				wfLogWarning( 'MediaPruner: invalid media File title "' . $titleText . '"; skipped' );
				$result['failed']++;
				continue;
			}
			try {
				$ok = self::deleteEntry( $title, $user );
			} catch ( \Throwable $e ) {
				wfLogWarning(
					'MediaPruner: deleting ' . $title->getPrefixedText() . ' failed: ' . $e->getMessage()
				);
				$ok = false;
			}
			if ( $ok ) {
				$result['deleted']++;
			} else {
				$result['failed']++;
			}
		}
		return $result;
	}

	/**
	 * Delete one stale media File: the binary (all versions) first, then the
	 * File page (which removes the manifest record and the page row).
	 */
	private static function deleteEntry( Title $title, User $user ): bool {
		$services = MediaWikiServices::getInstance();
		$img = $services->getRepoGroup()->findFile( $title, [ 'ignoreRedirect' => true ] );
		if ( $img && $img->isLocal() && !$img->deleteFile( self::DELETE_REASON, $user ) ) {
			wfLogWarning(
				'MediaPruner: could not delete the file bytes of ' . $title->getPrefixedText()
			);
			return false;
		}
		$page = $services->getWikiPageFactory()->newFromTitle( $title );
		$status = $services->getDeletePageFactory()->newDeletePage( $page, $user )
			->forceImmediate( true )
			->deleteUnsafe( self::DELETE_REASON );
		if ( !$status->isGood() ) {
			wfLogWarning(
				'MediaPruner: could not delete the File page ' . $title->getPrefixedText()
				. ': ' . $status->getMessage()->plain()
			);
			return false;
		}
		return true;
	}
}
