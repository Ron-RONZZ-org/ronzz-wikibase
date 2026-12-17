<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Portal;

use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;

/**
 * Loads the on-wiki icon catalog.
 *
 * Prefers `Module:Icon/data` (JSON content model, read by Scribunto with
 * `mw.loadJsonData`) and falls back to the legacy `Module:Icon` Lua source's
 * `PATHS` / `ALT` tables. The catalog is loaded at most once per request.
 *
 * @license GPL-2.0-or-later
 */
final class IconCatalog {

	/** @var array<string,array{path:string,alt:string}>|null */
	private static ?array $cache = null;

	/** @return array<string,array{path:string,alt:string}> */
	public static function load(): array {
		if ( self::$cache !== null ) {
			return self::$cache;
		}
		$icons = [];
		$dataTitle = Title::newFromText( 'Module:Icon/data' );
		if ( $dataTitle !== null && $dataTitle->exists() ) {
			$json = self::readContent( $dataTitle );
			if ( $json !== null ) {
				$icons = IconCatalogParser::parseJson( $json );
			}
		}
		if ( $icons === [] ) {
			$moduleTitle = Title::newFromText( 'Module:Icon' );
			if ( $moduleTitle !== null && $moduleTitle->exists() ) {
				$source = self::readContent( $moduleTitle );
				if ( $source !== null ) {
					$icons = IconCatalogParser::parseLua( $source );
				}
			}
		}
		self::$cache = $icons;
		return $icons;
	}

	/** @return array{path:string,alt:string}|null */
	public static function get( string $name ): ?array {
		$icons = self::load();
		return $icons[$name] ?? null;
	}

	/** @return string[] */
	public static function names(): array {
		return array_keys( self::load() );
	}

	private static function readContent( Title $title ): ?string {
		$page = MediaWikiServices::getInstance()->getWikiPageFactory()->newFromTitle( $title );
		$content = $page->getContent();
		if ( $content === null || !method_exists( $content, 'getText' ) ) {
			return null;
		}
		$text = $content->getText();
		return is_string( $text ) ? $text : null;
	}
}
