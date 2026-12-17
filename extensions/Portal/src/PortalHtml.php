<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Portal;

/**
 * Pure HTML fragments for the public home/browse surfaces.
 *
 * Every string that comes from a page title, category name, URL or icon value
 * is escaped here; callers pass only the deliberately trusted icon HTML
 * (rendered by IconResolver from validated data).
 *
 * @license GPL-2.0-or-later
 */
final class PortalHtml {

	public static function escape( string $value ): string {
		return htmlspecialchars( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	public static function searchForm(
		string $action,
		string $placeholder,
		string $buttonLabel,
		bool $home = false
	): string {
		$class = 'wb-portal-search' . ( $home ? ' wb-portal-search--home' : '' );
		$escapedPlaceholder = self::escape( $placeholder );
		return '<form class="' . $class . '" action="' . self::escape( $action ) . '"'
			. ' method="get" role="search">'
			. '<input class="wb-portal-search-input" type="search" name="search"'
			. ' placeholder="' . $escapedPlaceholder . '"'
			. ' aria-label="' . $escapedPlaceholder . '" autocomplete="off">'
			. '<button class="wb-portal-search-button" type="submit">'
			. self::escape( $buttonLabel ) . '</button>'
			. '</form>';
	}

	/**
	 * A square category tile (icon + name).
	 */
	public static function tile( string $href, string $label, string $iconHtml ): string {
		return '<a class="wb-portal-tile" href="' . self::escape( $href ) . '">'
			. '<span class="wb-portal-tile-icon">' . $iconHtml . '</span>'
			. '<span class="wb-portal-tile-label">' . self::escape( $label ) . '</span>'
			. '</a>';
	}

	/**
	 * A page card (small icon + title).
	 */
	public static function card( string $href, string $label, string $iconHtml ): string {
		return '<a class="wb-portal-card" href="' . self::escape( $href ) . '">'
			. '<span class="wb-portal-card-icon">' . $iconHtml . '</span>'
			. '<span class="wb-portal-card-label">' . self::escape( $label ) . '</span>'
			. '</a>';
	}

	/** @param string[] $items */
	public static function grid( array $items, string $class = 'wb-portal-tile-grid' ): string {
		if ( $items === [] ) {
			return '';
		}
		return '<div class="' . self::escape( $class ) . '">' . implode( '', $items ) . '</div>';
	}
}
