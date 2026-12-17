<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Portal;

use MediaWiki\Linker\LinkTarget;
use MediaWiki\Parser\Parser;
use MediaWiki\Parser\ParserOutputLinkTypes;
use MediaWiki\Title\Title;

/**
 * `{{#page-icon:...}}` metadata and the default first-image fallback.
 *
 * The explicit value is stored in the `wb_page_icon` page property:
 * - `File:Name.svg` for an uploaded image, or
 * - a named icon from the Module:Icon catalog (e.g. `proof`).
 *
 * When no explicit icon exists, content pages fall back to the literally
 * first `File:` image in the parsed article (ParserOutput media list order),
 * also stored in `wb_page_icon`. Categories have no automatic fallback.
 *
 * @license GPL-2.0-or-later
 */
final class PageIcon {

	public const PROP = 'wb_page_icon';

	public static function onPageIcon( Parser $parser, ...$args ): array {
		$raw = trim( (string)( $args[0] ?? '' ) );
		if ( $raw === '' ) {
			return [ 'text' => '', 'noparse' => true, 'isHTML' => false ];
		}
		$value = self::normalizeValue( $raw );
		if ( $value !== null ) {
			$parser->getOutput()->setPageProperty( self::PROP, $value );
		}
		return [ 'text' => '', 'noparse' => true, 'isHTML' => false ];
	}

	/**
	 * Normalise a user-supplied icon argument to the stored page-prop value,
	 * or null when it is neither a valid File: title nor a known icon name.
	 */
	public static function normalizeValue( string $raw ): ?string {
		$raw = trim( $raw );
		if ( $raw === '' ) {
			return null;
		}
		if ( preg_match( '/^(file|image)\s*:/i', $raw ) ) {
			$title = Title::newFromText( $raw, NS_FILE );
			if ( $title === null || $title->getNamespace() !== NS_FILE ) {
				return null;
			}
			return 'File:' . $title->getDBkey();
		}
		if ( IconCatalog::get( $raw ) !== null ) {
			return $raw;
		}
		return null;
	}

	/**
	 * ParserAfterTidy: fill the default icon from the first article image
	 * when the page did not set one explicitly.
	 */
	public static function applyDefaultImage( Parser $parser ): void {
		$title = $parser->getTitle();
		if ( $title === null || $title->getNamespace() === NS_CATEGORY || !$title->isContentPage() ) {
			return;
		}
		$output = $parser->getOutput();
		$props = $output->getPageProperties();
		if ( isset( $props[self::PROP] ) && $props[self::PROP] !== '' ) {
			return;
		}
		$media = $output->getLinkList( ParserOutputLinkTypes::MEDIA );
		foreach ( $media as $item ) {
			$link = $item['link'] ?? null;
			if ( !$link instanceof LinkTarget ) {
				continue;
			}
			$fileTitle = Title::newFromLinkTarget( $link );
			if ( $fileTitle === null || $fileTitle->getNamespace() !== NS_FILE ) {
				continue;
			}
			if ( !$fileTitle->exists() ) {
				continue;
			}
			$output->setPageProperty( self::PROP, 'File:' . $fileTitle->getDBkey() );
			return;
		}
	}
}
