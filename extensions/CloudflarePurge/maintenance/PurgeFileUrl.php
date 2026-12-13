<?php
// phpcs:disable MediaWiki.Files.ClassMatchesFilename.WrongCase -- maintenance entry point

declare( strict_types = 1 );

namespace MediaWiki\Extension\CloudflarePurge\Maintenance;

use MediaWiki\Extension\CloudflarePurge\Purger;
use MediaWiki\Maintenance\Maintenance;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;

/**
 * Purge Cloudflare's cached copies of one file's URLs (original + thumbnails).
 *
 * For the one-off invalidation the Cloudflare runbook previously did by hand in
 * the dashboard. Normal uploads are purged automatically by the Hooks.
 *
 * Usage:
 *   php maintenance/run.php extensions/CloudflarePurge/maintenance/PurgeFileUrl.php \
 *       --title="File:Cantons-experimental-setup.svg" [--dry-run]
 */
class PurgeFileUrl extends Maintenance {

	public function __construct() {
		parent::__construct();
		$this->addDescription( "Purge Cloudflare's cached copies of a file's public URLs." );
		$this->addOption( 'title', 'File title (with or without the File: prefix)', true, true );
		$this->addOption( 'dry-run', 'Print the URLs without calling Cloudflare' );
		$this->requireExtension( 'CloudflarePurge' );
	}

	/** @inheritDoc */
	public function execute() {
		$title = Title::newFromText( (string)$this->getOption( 'title' ), NS_FILE );
		if ( $title === null || !$title->inNamespace( NS_FILE ) ) {
			$this->fatalError( 'Not a File: title' );
		}

		$file = MediaWikiServices::getInstance()->getRepoGroup()->getLocalRepo()->newFile( $title );
		if ( !$file->exists() ) {
			$this->fatalError( 'File does not exist: ' . $title->getPrefixedText() );
		}

		$urls = [ $file->getUrl() ];

		// Existing renditions (the upload hook covers these on a re-upload; this
		// script is also used for a one-off invalidation).
		$repo = $file->getRepo();
		$thumbPath = $repo->getZonePath( 'thumb' );
		$thumbUrl = $repo->getZoneUrl( 'thumb' );
		if ( is_string( $thumbPath ) && is_string( $thumbUrl ) ) {
			$rel = $file->getHashPath() . $file->getName();
			foreach ( (array)glob( $thumbPath . '/' . $rel . '/*', GLOB_NOSORT ) as $thumbFile ) {
				$urls[] = $thumbUrl . '/' . $rel . '/' . basename( $thumbFile );
			}
		}

		$urls = array_values( array_unique( $urls ) );
		foreach ( $urls as $url ) {
			$this->output( $url . "\n" );
		}

		if ( $this->hasOption( 'dry-run' ) ) {
			return;
		}
		$result = Purger::purge( $urls );
		$this->output( sprintf(
			"Purged %d of %d URL(s); %d failed.\n",
			$result['ok'],
			$result['requested'],
			$result['failed']
		) );
		foreach ( $result['errors'] as $error ) {
			$this->output( "  error: $error\n" );
		}
	}
}

return PurgeFileUrl::class;
