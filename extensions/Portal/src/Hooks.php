<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Portal;

use MediaWiki\Output\OutputPage;
use MediaWiki\Parser\Parser;

/**
 * Portal hooks: parser functions, the default page-icon page property, and
 * the anonymous public-surface marker.
 *
 * @license GPL-2.0-or-later
 */
final class Hooks {

	public function onParserFirstCallInit( Parser $parser ): void {
		$parser->setFunctionHook( 'pageicon', [ PageIcon::class, 'onPageIcon' ] );
		$parser->setFunctionHook( 'portalhome', [ HomeRenderer::class, 'onPortalHome' ] );
	}

	public function onParserAfterTidy( Parser $parser, string &$text ): void {
		PageIcon::applyDefaultImage( $parser );
	}

	public function onBeforePageDisplay( OutputPage $out, $skin ): void {
		$user = $out->getUser();
		$title = $out->getTitle();
		if ( !$user->isRegistered() ) {
			$out->addHtmlClasses( [ 'wb-anon' ] );
		}
		if ( $title !== null && $title->isMainPage() ) {
			$out->addBodyClasses( [ 'wb-portal-main-page' ] );
		}
		// The anonymous skin defaults and the home/browse styles share one
		// small stylesheet; load it on anon views and the main page, and the
		// home/browse surfaces add it themselves via their own hooks.
		if ( !$user->isRegistered() || ( $title !== null && $title->isMainPage() ) ) {
			$out->addModuleStyles( [ 'ext.portal' ] );
		}
	}
}
