<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\CloudflarePurge;

use MediaWiki\FileRepo\Hook\LocalFilePurgeThumbnailsHook;
use MediaWiki\Upload\Hook\UploadCompleteHook;

/**
 * Purge a file's public URLs from Cloudflare whenever the wiki replaces them.
 *
 *  - `UploadComplete` runs once per successful upload (including a re-upload):
 *    purge the ORIGINAL file URL, which is what a hand-typed link or an API
 *    client fetches.
 *  - `LocalFilePurgeThumbnails` runs during that upload (and on a manual
 *    thumbnail purge) with MediaWiki's own list of rendition URLs: purge those
 *    too, so raster thumbnails cannot stay stale at their unversioned URL.
 *
 * Page HTML and wiki-rendered media URLs are versioned (`?_=<timestamp>`) and
 * need no purge; this hook only covers the unversioned form.
 */
class Hooks implements UploadCompleteHook, LocalFilePurgeThumbnailsHook {

	/**
	 * @param \MediaWiki\Upload\UploadBase $uploadBase
	 */
	public function onUploadComplete( $uploadBase ) {
		$file = $uploadBase->getLocalFile();
		if ( $file !== null ) {
			Purger::purge( [ $file->getUrl() ] );
		}
	}

	/**
	 * @param \MediaWiki\FileRepo\File\File $file
	 * @param string|false $archiveName
	 * @param string[] $urls
	 */
	public function onLocalFilePurgeThumbnails( $file, $archiveName, $urls ) {
		if ( is_array( $urls ) && $urls !== [] ) {
			Purger::purge( $urls );
		}
	}
}
