<?php

declare( strict_types = 1 );

use MediaWiki\Extension\Animations\Flow\AnimationFlowService;
use MediaWiki\Extension\Animations\Flow\AnimationItemWriter;
use MediaWiki\MediaWikiServices;

/** @license GPL-2.0-or-later */
return [
	'Animations.AnimationFlowService' => static function (): AnimationFlowService {
		return new AnimationFlowService();
	},
	'Animations.AnimationItemWriter' => static function ( MediaWikiServices $services ): AnimationItemWriter {
		return new AnimationItemWriter(
			$services->get( 'EmbeddableContent.Config' ),
			$services->get( 'EmbeddableContent.MediaNamespaceRegistry' )
		);
	},
];
