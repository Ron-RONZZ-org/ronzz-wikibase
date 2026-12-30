<?php

declare( strict_types = 1 );

namespace LibreScienceTools\SourceText;

use LibreScienceTools\LibreScienceToolsConfig;
use LibreScienceTools\Spec\ConvertedMediaMarkdown;
use LibreScienceTools\Spec\SourceMedia;
use LibreScienceTools\Spec\SourcePageMedia;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use Wikibase\DataModel\Entity\Item;

/**
 * Enriches a CONVERTIBLE-tier companion (HTML/EPUB converted by pandoc)
 * with the document's own images.
 *
 * `PandocConverter` is run with `--extract-media=<dir>`, so the converted
 * Markdown references the extracted image files. This class scans those
 * references (`ConvertedMediaMarkdown`), writes each image as a media
 * companion File through `MediaStore::write()` and replaces the reference
 * with the canonical `![<caption>](media/<id>)` token — the same contract
 * the PDF-tier `PdfCompanionEnricher` produces, but without OCR or the
 * pdf-media service.
 *
 * A failed write logs a warning and keeps the original Markdown reference;
 * the text companion is still written. Media entries carry page 0 (a
 * converted document has no physical page concept) and the caption/alt
 * text from the figure or image.
 *
 * MediaWiki-bound (MediaStore / Title / User).
 *
 * @license GPL-2.0-or-later
 */
final class ConvertedMediaEnricher {

	/** The provenance sentence written on every extracted media File page. */
	public const PROVENANCE = 'Extracted from the converted source document by pandoc';

	/** Maximum bytes of one extracted image accepted. */
	private const MAX_IMAGE_BYTES = 32 * 1024 * 1024;

	/**
	 * @param array{dryRun?:bool,user?:User} $options
	 * @return array{text:string,media:int,entries:list<array<string,mixed>>}
	 */
	public static function enrich(
		Item $source,
		Title $sourceFileTitle,
		string $text,
		bool $internal,
		LibreScienceToolsConfig $config,
		string $mediaDir,
		array $options = []
	): array {
		$result = [ 'text' => $text, 'media' => 0, 'entries' => [] ];
		$matches = ConvertedMediaMarkdown::scan( $text );
		if ( $matches === [] || $mediaDir === '' || !is_dir( $mediaDir ) ) {
			return $result;
		}
		$dryRun = !empty( $options['dryRun'] );
		$user = $options['user'] ?? null;
		if ( !$user instanceof User ) {
			$user = User::newSystemUser( User::MAINTENANCE_SCRIPT_USER, [ 'steal' => true ] );
		}
		if ( !$user instanceof User ) {
			wfLogWarning( 'ConvertedMediaEnricher: no usable upload user; media extraction skipped' );
			return $result;
		}
		$realDir = realpath( $mediaDir );
		if ( $realDir === false ) {
			return $result;
		}
		$files = self::indexFiles( $realDir );
		$seenIds = [];
		$byPath = [];
		$ordinal = 0;
		$written = 0;
		$tokens = [];
		$entries = [];
		foreach ( $matches as $index => $match ) {
			$resolved = self::resolveSource( (string)$match['src'], $realDir, $files );
			if ( $resolved === null ) {
				continue;
			}
			[ $path, $extension ] = $resolved;
			if ( isset( $byPath[$path] ) ) {
				$tokens[$index] = $byPath[$path]['token'];
				continue;
			}
			$caption = trim( (string)$match['caption'] );
			$alt = trim( (string)$match['alt'] );
			$kind = (string)$match['kind'];
			$id = SourceMedia::idFromCaption( $caption, $kind );
			if ( $id === null ) {
				$id = SourceMedia::autoId( $kind, 0, ++$ordinal );
			}
			$id = SourceMedia::uniqueId( $id, $seenIds );
			$tokenAlt = $caption !== ''
				? $caption
				: ( $alt !== ''
					? $alt
					: ( $kind === SourceMedia::KIND_TABLE ? 'Table' : 'Figure' ) );
			$token = SourcePageMedia::imageToken( $id, $tokenAlt );
			$entry = [
				'id' => $id,
				'kind' => $kind,
				'caption' => $caption,
				'page' => 0,
				'contentType' => SourceMedia::contentTypeForExtension( $extension ),
			];
			if ( $dryRun ) {
				$byPath[$path] = [ 'id' => $id, 'token' => $token ];
				$tokens[$index] = $token;
				$written++;
				$entries[] = $entry;
				continue;
			}
			$bytes = @file_get_contents( $path );
			if ( !is_string( $bytes ) || $bytes === '' ) {
				wfLogWarning( sprintf(
					'ConvertedMediaEnricher: could not read extracted media %s of %s',
					$path,
					$sourceFileTitle->getPrefixedText()
				) );
				continue;
			}
			try {
				$title = MediaStore::write(
					$source,
					$id,
					$extension,
					$bytes,
					$internal,
					$user,
					self::PROVENANCE,
					$entry
				);
			} catch ( \Throwable $e ) {
				wfLogWarning( sprintf(
					'ConvertedMediaEnricher: could not write media %s of %s: %s',
					$id,
					$sourceFileTitle->getPrefixedText(),
					$e->getMessage()
				) );
				continue;
			}
			if ( $title === null ) {
				wfLogWarning( sprintf(
					'ConvertedMediaEnricher: %s has no usable English label; media %s skipped',
					$sourceFileTitle->getPrefixedText(),
					$id
				) );
				continue;
			}
			$entry['title'] = $title;
			$byPath[$path] = [ 'id' => $id, 'token' => $token ];
			$tokens[$index] = $token;
			$written++;
			$entries[] = $entry;
		}
		if ( $dryRun || $written === 0 ) {
			return [ 'text' => $text, 'media' => $written, 'entries' => $entries ];
		}
		return [
			'text' => ConvertedMediaMarkdown::rewrite( $text, $matches, $tokens ),
			'media' => $written,
			'entries' => $entries,
		];
	}

	/**
	 * Resolve one Markdown/HTML image source to a real file inside $realDir
	 * with a supported media extension.
	 *
	 * @param array<string,string> $files realpath => relative path
	 * @return array{0:string,1:string}|null [realpath, extension]
	 */
	private static function resolveSource( string $src, string $realDir, array $files ): ?array {
		$src = trim( html_entity_decode( $src, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		$src = preg_replace( '/[?#].*$/', '', $src ) ?? $src;
		if ( $src === '' ) {
			return null;
		}
		$candidates = [ $src ];
		if ( str_starts_with( $src, '/' ) ) {
			$candidates[] = $realDir . $src;
		}
		$candidates[] = $realDir . '/' . ltrim( $src, '/' );
		foreach ( $candidates as $candidate ) {
			$real = realpath( $candidate );
			if ( $real !== false && isset( $files[$real] ) ) {
				$extension = self::supportedExtension( $real );
				return $extension !== null ? [ $real, $extension ] : null;
			}
		}
		// Fallback: match a unique extracted file by its relative path suffix
		// or basename (pandoc may rewrite the source prefix).
		$needle = self::normalizeRelative( $src );
		$base = basename( $src );
		foreach ( $files as $real => $relative ) {
			if ( $needle !== ''
				&& ( $relative === $needle || str_ends_with( $relative, '/' . $needle ) )
			) {
				$extension = self::supportedExtension( $real );
				return $extension !== null ? [ $real, $extension ] : null;
			}
			if ( $base !== '' && basename( $relative ) === $base ) {
				$extension = self::supportedExtension( $real );
				return $extension !== null ? [ $real, $extension ] : null;
			}
		}
		return null;
	}

	/** The lower-case supported media extension of a file, or null. */
	private static function supportedExtension( string $path ): ?string {
		$extension = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
		if ( $extension === '' || !SourceMedia::isImageExtension( $extension ) ) {
			return null;
		}
		$size = @filesize( $path );
		if ( is_int( $size ) && $size > self::MAX_IMAGE_BYTES ) {
			wfLogWarning( sprintf(
				'ConvertedMediaEnricher: extracted image %s exceeds the size cap; skipped',
				$path
			) );
			return null;
		}
		return $extension;
	}

	/**
	 * The files under $realDir as realpath => path relative to $realDir.
	 *
	 * @return array<string,string>
	 */
	private static function indexFiles( string $realDir ): array {
		$files = [];
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $realDir, \FilesystemIterator::SKIP_DOTS )
		);
		foreach ( $iterator as $file ) {
			if ( !$file instanceof \SplFileInfo || !$file->isFile() ) {
				continue;
			}
			$real = $file->getRealPath();
			if ( $real === false ) {
				continue;
			}
			$relative = substr( $real, strlen( $realDir ) );
			$files[$real] = ltrim( str_replace( '\\', '/', $relative ), '/' );
		}
		return $files;
	}

	/** Normalise a path-like source for suffix matching. */
	private static function normalizeRelative( string $src ): string {
		$src = str_replace( '\\', '/', $src );
		$src = preg_replace( '#^[A-Za-z]:/#', '', $src ) ?? $src;
		return ltrim( $src, '/' );
	}
}
