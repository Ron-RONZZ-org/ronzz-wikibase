<?php

declare( strict_types = 1 );

namespace LibreScienceTools\SourceText;

use LibreScienceTools\Spec\InternalFile;
use LibreScienceTools\Spec\SourceCompanion;
use MediaWiki\FileRepo\FileRepo;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use Wikibase\DataModel\Entity\Item;

/**
 * Reads and writes the canonical Source-level LLM-context companion File
 * (`Spec\SourceCompanion` names it after the Source item's English label).
 *
 * The companion is derived by its deterministic name: no Wikibase item, no
 * sitelink, no statement — the File page IS the record. Its internal-use
 * state is the `Spec\InternalFile` marker/category (the same gate the access
 * file itself uses).
 *
 * MediaWiki-bound (Title / FileRepo / InternalFile).
 *
 * @license GPL-2.0-or-later
 */
final class CompanionStore {

	/**
	 * The companion File title of a Source item, or null when the item has no
	 * usable English label.
	 */
	public static function titleForItem( Item $source ): ?Title {
		$label = self::englishLabel( $source );
		if ( $label === null ) {
			return null;
		}
		$prefixed = SourceCompanion::titleForLabel( $label );
		if ( $prefixed === '' ) {
			return null;
		}
		$title = Title::newFromText( $prefixed, NS_FILE );
		return ( $title !== null && $title->getNamespace() === NS_FILE ) ? $title : null;
	}

	/**
	 * The companion's text and File title, or null when the companion does
	 * not exist (or its bytes are not locally readable).
	 *
	 * @return array{text:string,title:Title}|null
	 */
	public static function read( Item $source ): ?array {
		$title = self::titleForItem( $source );
		if ( $title === null || !$title->exists() ) {
			return null;
		}
		$file = MediaWikiServices::getInstance()->getRepoGroup()->findFile( $title );
		if ( $file === false || !$file->exists() ) {
			return null;
		}
		$path = $file->getLocalRefPath();
		if ( $path === false || !is_file( $path ) ) {
			return null;
		}
		$text = file_get_contents( $path );
		if ( $text === false ) {
			return null;
		}
		return [ 'text' => $text, 'title' => $title ];
	}

	/**
	 * Upload/overwrite the companion File page with $text.
	 *
	 * The File page prose states the provenance (`$provenance`, verbatim) and
	 * the internal-use marker mirrors $internal (`Spec\InternalFile`), so an
	 * internal companion is gated to logged-in readers exactly like the access
	 * file it derives from.
	 *
	 * @return string|null the companion's prefixed title, or null when the
	 *   Source item has no usable English label (nothing was written)
	 * @throws \RuntimeException when the upload or the internal-use marker
	 *   update fails
	 */
	public static function write(
		Item $source,
		string $text,
		bool $internal,
		User $user,
		string $provenance
	): ?string {
		$title = self::titleForItem( $source );
		if ( $title === null ) {
			return null;
		}
		$itemId = $source->getId() !== null ? $source->getId()->getSerialization() : '';
		// An unchanged text is a no-op: MediaWiki refuses an upload that is an
		// exact duplicate of the current version, so skip the upload and only
		// make sure the internal-use marker is right.
		$existing = self::read( $source );
		if ( $existing !== null && $existing['text'] === $text ) {
			try {
				InternalFile::setInternal( $title, $internal, $user );
			} catch ( \Throwable $e ) {
				throw new \RuntimeException(
					'The internal-use marker could not be updated: ' . $e->getMessage()
				);
			}
			return $title->getPrefixedText();
		}
		$tmp = tempnam( wfTempDir(), 'wbsrccompanion' );
		if ( $tmp === false ) {
			throw new \RuntimeException( 'Could not create a temporary companion file.' );
		}
		if ( file_put_contents( $tmp, $text ) === false ) {
			@unlink( $tmp );
			throw new \RuntimeException( 'Could not write the temporary companion file.' );
		}
		try {
			$repo = MediaWikiServices::getInstance()->getRepoGroup()->getLocalRepo();
			$file = $repo->newFile( $title );
			if ( $file === null ) {
				throw new \RuntimeException( 'Could not create the companion File object.' );
			}
			$status = $file->upload(
				$tmp,
				wfMessage( 'libresciencetools-source-companion-upload-summary' )
					->inContentLanguage()->text(),
				SourceCompanion::pageText( $itemId, $provenance ),
				FileRepo::OVERWRITE,
				false,
				false,
				$user
			);
			if ( !$status->isOK() ) {
				throw new \RuntimeException(
					'The companion upload failed: ' . $status->getMessage()->text()
				);
			}
		} finally {
			@unlink( $tmp );
		}
		try {
			InternalFile::setInternal( $title, $internal, $user );
		} catch ( \Throwable $e ) {
			throw new \RuntimeException(
				'The internal-use marker could not be updated: ' . $e->getMessage()
			);
		}
		return $title->getPrefixedText();
	}

	/** The Source item's English label, or null when it has none. */
	private static function englishLabel( Item $source ): ?string {
		$labels = $source->getLabels();
		if ( !$labels->hasTermForLanguage( 'en' ) ) {
			return null;
		}
		$label = trim( $labels->getByLanguage( 'en' )->getText() );
		return $label !== '' ? $label : null;
	}
}
