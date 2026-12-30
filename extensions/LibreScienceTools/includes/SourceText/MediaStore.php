<?php

declare( strict_types = 1 );

namespace LibreScienceTools\SourceText;

use LibreScienceTools\Spec\InternalFile;
use LibreScienceTools\Spec\SourceMedia;
use MediaWiki\Content\TextContent;
use MediaWiki\FileRepo\FileRepo;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use Wikimedia\Rdbms\IExpression;
use Wikimedia\Rdbms\LikeValue;
use Wikibase\DataModel\Entity\Item;

/**
 * Reads and writes a Source's LLM-context MEDIA companion Files
 * (`Spec\SourceMedia` names them: `File:<Source en label> media <id>.<ext>`).
 *
 * A media companion is derived by its deterministic name and mirrored by
 * the `Spec\InternalFile` marker/category exactly like the source companion
 * (`CompanionStore`) — it is internal whenever the source companion is.
 * The File page prose IS the manifest record (`SourceMedia::pageText`), so
 * `listMedia()` reads the id, kind, page, caption and content type back
 * without extra storage.
 *
 * MediaWiki-bound (Title / FileRepo / InternalFile).
 *
 * @license GPL-2.0-or-later
 */
final class MediaStore {

	/** Attempts at finding a free upload token are not needed: OVERWRITE. */
	public const UPLOAD_COMMENT_KEY = 'libresciencetools-source-media-upload-summary';

	/** Rows per query while listing a Source's media (the list is paged, not capped). */
	private const LIST_BATCH = 2000;

	/**
	 * The media File title of a Source item, media id and extension, or null
	 * when the item has no usable English label / the id is invalid.
	 */
	public static function titleFor( Item $source, string $id, string $extension ): ?Title {
		if ( !SourceMedia::isValidId( $id ) || !SourceMedia::isValidExtension( $extension ) ) {
			return null;
		}
		$label = self::englishLabel( $source );
		if ( $label === null ) {
			return null;
		}
		$prefixed = SourceMedia::titleFor( $label, $id, $extension );
		$title = Title::newFromText( $prefixed, NS_FILE );
		return ( $title !== null && $title->getNamespace() === NS_FILE ) ? $title : null;
	}

	/**
	 * Upload/overwrite one media companion File.
	 *
	 * @param array{kind?:string,caption?:string,page?:int,contentType?:string} $meta
	 * @return string|null the prefixed File title, or null when the Source
	 *   has no usable English label (nothing was written)
	 * @throws \RuntimeException when the upload or the marker update fails
	 */
	public static function write(
		Item $source,
		string $id,
		string $extension,
		string $bytes,
		bool $internal,
		User $user,
		string $provenance,
		array $meta = []
	): ?string {
		$title = self::titleFor( $source, $id, $extension );
		if ( $title === null ) {
			return null;
		}
		// Unchanged bytes are a no-op: MediaWiki refuses an upload that is an
		// exact duplicate of the current version, and a failed write used to
		// drop the media token from the rebuilt companion on every re-run.
		$existingFile = MediaWikiServices::getInstance()->getRepoGroup()->findFile( $title );
		if ( $existingFile !== false && $existingFile->exists() ) {
			$existingPath = $existingFile->getLocalRefPath();
			if ( $existingPath !== false && is_file( $existingPath )
				&& file_get_contents( $existingPath ) === $bytes
			) {
				try {
					InternalFile::setInternal( $title, $internal, $user );
				} catch ( \Throwable $e ) {
					throw new \RuntimeException(
						'The internal-use marker could not be updated: ' . $e->getMessage()
					);
				}
				return $title->getPrefixedText();
			}
		}
		$itemId = $source->getId() !== null ? $source->getId()->getSerialization() : '';
		$contentType = trim( (string)( $meta['contentType'] ?? '' ) );
		if ( $contentType === '' ) {
			$contentType = SourceMedia::contentTypeForExtension( $extension );
		}
		$pageText = SourceMedia::pageText(
			$itemId,
			$id,
			(string)( $meta['kind'] ?? SourceMedia::KIND_FIGURE ),
			(string)( $meta['caption'] ?? '' ),
			(int)( $meta['page'] ?? 0 ),
			$contentType,
			$provenance
		);
		$tmp = tempnam( wfTempDir(), 'wbsrcmedia' );
		if ( $tmp === false ) {
			throw new \RuntimeException( 'Could not create a temporary media file.' );
		}
		if ( file_put_contents( $tmp, $bytes ) === false ) {
			@unlink( $tmp );
			throw new \RuntimeException( 'Could not write the temporary media file.' );
		}
		try {
			$repo = MediaWikiServices::getInstance()->getRepoGroup()->getLocalRepo();
			$file = $repo->newFile( $title );
			if ( $file === null ) {
				throw new \RuntimeException( 'Could not create the media File object.' );
			}
			$status = $file->upload(
				$tmp,
				wfMessage( self::UPLOAD_COMMENT_KEY )->inContentLanguage()->text(),
				$pageText,
				FileRepo::OVERWRITE,
				false,
				false,
				$user
			);
			if ( !$status->isOK() ) {
				throw new \RuntimeException(
					'The media upload failed: ' . $status->getMessage()->text()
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

	/**
	 * The bytes and File title of one media companion, or null when it does
	 * not exist (or its bytes are not locally readable).
	 *
	 * @return array{bytes:string,title:Title,contentType:string}|null
	 */
	public static function read( Item $source, string $id, string $extension ): ?array {
		$title = self::titleFor( $source, $id, $extension );
		return $title !== null ? self::readTitle( $title, $extension ) : null;
	}

	/**
	 * Every media companion of a Source: its manifest entries plus the File
	 * title and extension needed to serve it, the upload timestamp and the
	 * byte size (for the stale-media prune).
	 *
	 * $dbIndex selects the connection — `DB_PRIMARY` when the caller must see
	 * media uploaded moments ago (the prune right after a build).
	 *
	 * The listing is PAGED over `img_name` (batches of `LIST_BATCH`), never
	 * capped: a large book carries thousands of media Files (Organic
	 * Chemistry ~4,500), and a fixed `LIMIT` silently truncated the manifest
	 * and 404'd every id past the cap on the `/media/<id>` route.
	 *
	 * @return list<array{id:string,kind:string,caption:string,page:int,contentType:string,title:Title,extension:string,titleText:string,timestamp:int,bytes:int}>
	 */
	public static function listMedia( Item $source, int $dbIndex = DB_REPLICA ): array {
		$label = self::englishLabel( $source );
		if ( $label === null ) {
			return [];
		}
		$base = SourceMedia::titleBase( $label );
		$titlePrefix = $base !== '' ? $base . ' media ' : 'media ';
		$prefixKey = str_replace( ' ', '_', $titlePrefix );
		$dbr = MediaWikiServices::getInstance()->getDBLoadBalancer()->getConnection( $dbIndex );
		$entries = [];
		$lastName = null;
		while ( true ) {
			$conds = [ $dbr->expr(
				'img_name',
				IExpression::LIKE,
				new LikeValue( $prefixKey, $dbr->anyString() )
			) ];
			if ( $lastName !== null ) {
				$conds[] = $dbr->expr( 'img_name', '>', $lastName );
			}
			$res = $dbr->select(
				'image',
				[ 'img_name', 'img_timestamp', 'img_size' ],
				$conds,
				__METHOD__,
				[ 'ORDER BY' => 'img_name ASC', 'LIMIT' => self::LIST_BATCH ]
			);
			$batch = 0;
			foreach ( $res as $row ) {
				$batch++;
				$lastName = (string)$row->img_name;
				$title = Title::makeTitleSafe( NS_FILE, $lastName );
				if ( $title === null ) {
					continue;
				}
				$titleText = $title->getPrefixedText();
				// Guard against a LIKE prefix matching another source's media
				// (or an unrelated File) — the title must belong to this label.
				if ( !str_starts_with( strtolower( $title->getText() ), strtolower( $titlePrefix ) ) ) {
					continue;
				}
				$id = SourceMedia::mediaIdFromTitle( $titleText );
				$extension = SourceMedia::mediaExtensionFromTitle( $titleText );
				if ( $id === null || $extension === null ) {
					continue;
				}
				$entry = self::manifestEntry(
					$title,
					$id,
					$extension,
					(int)( $row->img_timestamp ?? 0 ),
					(int)( $row->img_size ?? 0 )
				);
				if ( $entry !== null ) {
					$entries[] = $entry;
				}
			}
			if ( $batch < self::LIST_BATCH ) {
				break;
			}
		}
		usort(
			$entries,
			static fn ( array $a, array $b ): int => strcmp( $a['id'], $b['id'] )
		);
		return $entries;
	}

	/**
	 * One media companion by id (any valid extension), or null when absent.
	 *
	 * @return array{id:string,kind:string,caption:string,page:int,contentType:string,title:Title,extension:string,titleText:string,timestamp:int,bytes:int}|null
	 */
	public static function findMedia( Item $source, string $id ): ?array {
		if ( !SourceMedia::isValidId( $id ) ) {
			return null;
		}
		foreach ( self::listMedia( $source ) as $entry ) {
			if ( $entry['id'] === $id ) {
				return $entry;
			}
		}
		return null;
	}

	/**
	 * The manifest rows of a Source's media (documented keys only), ready
	 * for `SourceMedia::manifestJson`.
	 *
	 * @return list<array{id:string,kind:string,caption:string,page:int,contentType:string}>
	 */
	public static function manifest( Item $source ): array {
		$rows = [];
		foreach ( self::listMedia( $source ) as $entry ) {
			$rows[] = [
				'id' => $entry['id'],
				'kind' => $entry['kind'],
				'caption' => $entry['caption'],
				'page' => $entry['page'],
				'contentType' => $entry['contentType'],
			];
		}
		return $rows;
	}

	/**
	 * @return array{bytes:string,title:Title,contentType:string}|null
	 */
	private static function readTitle( Title $title, string $extension ): ?array {
		if ( !$title->exists() ) {
			return null;
		}
		try {
			$file = MediaWikiServices::getInstance()->getRepoGroup()->findFile( $title );
		} catch ( \Throwable $e ) {
			wfLogWarning( 'MediaStore: file lookup failed: ' . $e->getMessage() );
			return null;
		}
		if ( $file === false || !$file->exists() ) {
			return null;
		}
		$path = $file->getLocalRefPath();
		if ( $path === false || !is_file( $path ) || !is_readable( $path ) ) {
			return null;
		}
		$bytes = file_get_contents( $path );
		if ( $bytes === false ) {
			return null;
		}
		return [
			'bytes' => $bytes,
			'title' => $title,
			'contentType' => SourceMedia::contentTypeForExtension( $extension ),
		];
	}

	/**
	 * @return array{id:string,kind:string,caption:string,page:int,contentType:string,title:Title,extension:string,titleText:string,timestamp:int,bytes:int}|null
	 */
	private static function manifestEntry(
		Title $title,
		string $id,
		string $extension,
		int $timestamp = 0,
		int $bytes = 0
	): ?array {
		$existing = $title->exists();
		$parsed = $existing
			? SourceMedia::parsePageText( self::pageText( $title ) )
			: [ 'id' => $id, 'kind' => '', 'page' => 0, 'caption' => '', 'contentType' => '' ];
		$kind = $parsed['kind'] !== ''
			? $parsed['kind']
			: ( SourceMedia::isImageExtension( $extension )
				? SourceMedia::KIND_FIGURE
				: SourceMedia::KIND_TEXT );
		$contentType = $parsed['contentType'] !== ''
			? $parsed['contentType']
			: SourceMedia::contentTypeForExtension( $extension );
		return [
			'id' => $id,
			'kind' => $kind,
			'caption' => $parsed['caption'],
			'page' => $parsed['page'],
			'contentType' => $contentType,
			'title' => $title,
			'extension' => $extension,
			'titleText' => $title->getPrefixedText(),
			'timestamp' => $timestamp,
			'bytes' => $bytes,
		];
	}

	/** The File page prose, or '' when unreadable. */
	private static function pageText( Title $title ): string {
		try {
			$wikiPage = MediaWikiServices::getInstance()->getWikiPageFactory()
				->newFromTitle( $title );
			$content = $wikiPage->getContent();
		} catch ( \Throwable $e ) {
			wfLogWarning(
				'MediaStore: could not read the page text of ' . $title->getPrefixedText()
				. ': ' . $e->getMessage()
			);
			return '';
		}
		return $content instanceof TextContent ? $content->getText() : '';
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
