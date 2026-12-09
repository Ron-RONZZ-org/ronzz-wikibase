<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\FindReplace;

use MediaWiki\SpecialPage\SpecialPage;
use SkinTemplate;

/**
 * Adds the "Find and replace" action to the page's More menu, directly below
 * the built-in Move action, for editors who can use the single-page mode.
 * Bulk (multi-page) is gated inside Special:FindReplace by findreplace-bulk.
 *
 * @license GPL-2.0-or-later
 */
class Hooks implements \MediaWiki\Hook\SkinTemplateNavigation__UniversalHook {

	/**
	 * @param SkinTemplate $sktemplate
	 * @param array[][] &$links
	 */
	public function onSkinTemplateNavigation__Universal( $sktemplate, &$links ): void {
		$title = $sktemplate->getTitle();
		$user = $sktemplate->getUser();
		if ( $title === null || $title->isSpecialPage() || !$user->isAllowed( 'findreplace-page' ) ) {
			return;
		}
		$entry = [
			'class' => false,
			'text' => wfMessage( 'findreplace-toolbar' )->text(),
			'href' => SpecialPage::getTitleFor( 'FindReplace' )->getLocalURL( [
				'wpPage' => $title->getPrefixedText(),
			] ),
			'context' => 'main',
		];
		$actions = $links['actions'] ?? [];
		$ordered = [];
		foreach ( $actions as $key => $value ) {
			$ordered[$key] = $value;
			if ( $key === 'move' ) {
				$ordered['findreplace'] = $entry;
			}
		}
		if ( !isset( $ordered['findreplace'] ) ) {
			$ordered['findreplace'] = $entry;
		}
		$links['actions'] = $ordered;
	}
}
