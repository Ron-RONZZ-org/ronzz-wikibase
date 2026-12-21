<?php

declare( strict_types = 1 );

use MediaWiki\Extension\RawHtmlSandboxRenderer\DocumentRuleRegistry;
use MediaWiki\MediaWikiServices;

/** @license GPL-2.0-or-later */
return [
	'RawHtmlSandboxRenderer.Rules' => static function ( MediaWikiServices $services ): DocumentRuleRegistry {
		$registry = new DocumentRuleRegistry();
		$services->getHookContainer()->run( 'RawHtmlSandboxRendererRegisterRules', [ $registry ] );
		return $registry;
	},
];
