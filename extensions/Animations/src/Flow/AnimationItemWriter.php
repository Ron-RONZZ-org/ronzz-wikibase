<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Animations\Flow;

use LibreScienceTools\LibreScienceToolsConfig;
use LibreScienceTools\Flow\MediaItemWriter;
use LibreScienceTools\Media\MediaNamespaceRegistry;

/** The Animation item writer (shared MediaItemWriter for the animation descriptor). */
final class AnimationItemWriter extends MediaItemWriter {
	public function __construct( LibreScienceToolsConfig $config, MediaNamespaceRegistry $registry ) {
		parent::__construct( $config, $registry );
	}
}
