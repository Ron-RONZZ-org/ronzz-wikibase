<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Portal;

use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;

/**
 * Renders a page/category icon value (a `File:` title or a named icon from
 * the Module:Icon catalog) as HTML, with a built-in folder fallback.
 *
 * @license GPL-2.0-or-later
 */
final class IconResolver {

	/** Generic folder icon used when no explicit/auto icon exists. */
	public const FALLBACK_PATH = 'M1.5 3.5A1.5 1.5 0 0 1 3 2h3.1l1.4 1.5H13A1.5 1.5 0 0 1 14.5 5v7A1.5 1.5 0 0 1 13 13.5H3A1.5 1.5 0 0 1 1.5 12V3.5Z';

	public static function render( ?string $value, int $size = 48, string $alt = '' ): string {
		$value = trim( (string)$value );
		$size = max( 16, min( 256, $size ) );
		if ( $value !== '' && preg_match( '/^file\s*:/i', $value ) ) {
			$title = Title::newFromText( $value, NS_FILE );
			if ( $title !== null && $title->getNamespace() === NS_FILE && $title->exists() ) {
				$file = MediaWikiServices::getInstance()->getRepoGroup()->findFile( $title );
				if ( $file !== false ) {
					$url = '';
					try {
						$thumb = $file->createThumb( $size );
						if ( is_string( $thumb ) && $thumb !== '' ) {
							$url = $thumb;
						} elseif ( is_object( $thumb ) && method_exists( $thumb, 'getUrl' ) ) {
							$url = (string)$thumb->getUrl();
						}
					} catch ( \Throwable $e ) {
						LoggerFactory::getInstance( 'Portal' )->warning(
							'Icon thumbnail failed for {title}: {error}',
							[ 'title' => $title->getPrefixedText(), 'error' => $e->getMessage() ]
						);
					}
					if ( $url === '' ) {
						$url = $file->getUrl();
					}
					if ( $url !== '' ) {
						return '<img class="wb-portal-icon wb-portal-icon--file"'
							. ' src="' . PortalHtml::escape( $url ) . '"'
							. ' width="' . $size . '" height="' . $size . '"'
							. ' alt="' . PortalHtml::escape( $alt ) . '" loading="lazy">';
					}
				}
			}
		}
		if ( $value !== '' ) {
			$icon = IconCatalog::get( $value );
			if ( $icon !== null ) {
				return self::symbolic( $icon['path'], $alt !== '' ? $alt : $icon['alt'], $size );
			}
		}
		return self::symbolic( self::FALLBACK_PATH, $alt, $size );
	}

	public static function symbolic( string $path, string $alt, int $size = 48 ): string {
		$label = $alt !== ''
			? ' role="img" aria-label="' . PortalHtml::escape( $alt ) . '"'
			: ' aria-hidden="true"';
		return '<svg class="wb-portal-icon wb-portal-icon--symbolic"'
			. ' xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16"'
			. ' width="' . $size . '" height="' . $size . '"' . $label . '>'
			. '<path fill="currentColor" d="' . PortalHtml::escape( $path ) . '"/></svg>';
	}
}
