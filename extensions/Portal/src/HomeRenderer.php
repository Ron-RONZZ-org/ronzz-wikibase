<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Portal;

use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\Parser;
use MediaWiki\SpecialPage\SpecialPage;

/**
 * `{{#portal-home:}}` — the Libre Science home page widget.
 *
 * Renders the search form, the "I am feeling lucky" / "Browse by category"
 * actions and the "May we suggest" container. The random suggestions are
 * fetched client-side (resources/home.js) so the page stays cacheable and the
 * suggestions vary per visit. There is deliberately no language section.
 *
 * @license GPL-2.0-or-later
 */
final class HomeRenderer {

	public static function onPortalHome( Parser $parser, ...$args ): array {
		$searchUrl = SpecialPage::getTitleFor( 'Search' )->getLinkURL();
		$randomUrl = SpecialPage::getTitleFor( 'Random' )->getLinkURL();
		$browseUrl = SpecialPage::getTitleFor( 'Browse' )->getLinkURL();

		$html = '<div class="wb-portal-home">'
			. self::logoHtml()
			. '<h1 class="wb-portal-home-title">'
			. wfMessage( 'portal-home-title' )->escaped() . '</h1>'
			. PortalHtml::searchForm(
				$searchUrl,
				wfMessage( 'portal-search-placeholder' )->text(),
				wfMessage( 'portal-search-button' )->text(),
				true
			)
			. '<div class="wb-portal-actions">'
			. '<a class="wb-portal-button" href="' . PortalHtml::escape( $randomUrl ) . '">'
			. wfMessage( 'portal-home-lucky' )->escaped() . '</a>'
			. '<a class="wb-portal-button" href="' . PortalHtml::escape( $browseUrl ) . '">'
			. wfMessage( 'portal-home-browse' )->escaped() . '</a>'
			. '</div>'
			. '<section class="wb-portal-suggestions" data-wb-portal-suggestions="6">'
			. '<h2>' . wfMessage( 'portal-home-suggestions' )->escaped() . '</h2>'
			. '<div class="wb-portal-tile-grid wb-portal-suggestion-grid"'
			. ' data-wb-portal-suggestion-grid></div>'
			. '<p class="wb-portal-suggestion-status" data-wb-portal-suggestion-status hidden>'
			. wfMessage( 'portal-home-suggestion-error' )->escaped() . '</p>'
			. '</section>'
			. '</div>';

		$parser->getOutput()->addModuleStyles( [ 'ext.portal' ] );
		$parser->getOutput()->addModules( [ 'ext.portal.home', 'ext.portal.searchsuggest' ] );
		return [ 'text' => $html, 'noparse' => false, 'isHTML' => true ];
	}

	/**
	 * The site logo ($wgLogos: svg, then icon, then 1x) shown above the home
	 * title. Decorative next to the title text, so it carries no alt text.
	 */
	private static function logoHtml(): string {
		$logos = MediaWikiServices::getInstance()->getMainConfig()->get( 'Logos' );
		$logo = $logos['svg'] ?? $logos['icon'] ?? $logos['1x'] ?? null;
		if ( !is_string( $logo ) || $logo === '' ) {
			return '';
		}
		return '<img class="wb-portal-home-logo" src="' . htmlspecialchars( $logo, ENT_QUOTES )
			. '" alt="" aria-hidden="true" width="96" height="96">';
	}
}
