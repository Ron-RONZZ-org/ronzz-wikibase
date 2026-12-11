<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Media;

use MediaWiki\FileRepo\File\File;

/**
 * Version wiki-generated media URLs with the file's timestamp.
 *
 * MediaWiki only appends a cache-busting `?_=<timestamp>` to thumbnails on
 * FILE DESCRIPTION pages (File::modifyClientThumbUrl with isFilePageThumb).
 * Content-page embeds, the fullscreen viewer map (wbEmbeddedFiles), the File
 * page toolbar's wbFileUrl and the item-image gallery therefore used stable
 * URLs. Because /images/ is served with `Cache-Control: public, immutable`
 * (nginx + Cloudflare), a re-uploaded file kept the old bytes at those URLs
 * for the full two-week TTL.
 *
 * Appending the file timestamp changes the URL on every upload, so the edge
 * and the browser see a new object instead of the stale one. The query
 * parameter matches core's `_` parameter, so the two are interchangeable.
 *
 * @license GPL-2.0-or-later
 */
final class MediaUrl {

	/** Core's cache-busting query parameter. */
	public const VERSION_PARAM = '_';

	/**
	 * Version a media URL for a local file.
	 *
	 * @param File $file
	 * @param string $url
	 * @return string the URL with `?_=<timestamp>` (or `&_=…` when it already
	 *  has a query string); unchanged for foreign repos and empty values
	 */
	public static function version( File $file, string $url ): string {
		if ( !$file->getRepo()->isLocal() ) {
			return $url;
		}
		return self::versionRaw( $url, (string)$file->getTimestamp(), true );
	}

	/**
	 * Version every candidate URL in an HTML `srcset` value, keeping its
	 * density/width descriptors.
	 */
	public static function versionSrcSet( File $file, string $srcset ): string {
		if ( !$file->getRepo()->isLocal() ) {
			return $srcset;
		}
		return self::versionSrcSetRaw( $srcset, (string)$file->getTimestamp(), true );
	}

	/**
	 * Pure helper (unit-testable without a MediaWiki File).
	 *
	 * @param string $url
	 * @param string $timestamp
	 * @param bool $local
	 */
	public static function versionRaw( string $url, string $timestamp, bool $local ): string {
		if ( !$local || $url === '' || $timestamp === '' ) {
			return $url;
		}
		if ( self::isVersioned( $url ) ) {
			return $url;
		}

		// Insert before a fragment, if any, so `#frag` stays last.
		$fragment = '';
		$hash = strpos( $url, '#' );
		if ( $hash !== false ) {
			$fragment = substr( $url, $hash );
			$url = substr( $url, 0, $hash );
		}

		$separator = strpos( $url, '?' ) === false ? '?' : '&';
		return $url . $separator . self::VERSION_PARAM . '=' . rawurlencode( $timestamp ) . $fragment;
	}

	/**
	 * Pure helper for `srcset` versioning.
	 *
	 * `srcset` is a comma-separated list of `URL [descriptor]` candidates
	 * (`/images/…/250px-Foo.png 1.5x, /images/…/500px-Foo.png 2x`).
	 */
	public static function versionSrcSetRaw( string $srcset, string $timestamp, bool $local ): string {
		if ( !$local || $srcset === '' || $timestamp === '' ) {
			return $srcset;
		}

		$out = [];
		foreach ( preg_split( '/\s*,\s*/', trim( $srcset ) ) as $candidate ) {
			if ( $candidate === '' ) {
				continue;
			}
			$bits = preg_split( '/\s+/', $candidate, 2 );
			$bits[0] = self::versionRaw( $bits[0], $timestamp, true );
			$out[] = implode( ' ', $bits );
		}
		return implode( ', ', $out );
	}

	/** Whether the URL already carries the `_=<timestamp>` parameter. */
	public static function isVersioned( string $url ): bool {
		return (bool)preg_match( '/(?:^|[?&])' . preg_quote( self::VERSION_PARAM, '/' ) . '=/', $url );
	}
}
