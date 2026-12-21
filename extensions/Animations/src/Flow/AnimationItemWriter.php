<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Animations\Flow;

use EmbeddableContent\EmbeddableContentConfig;
use EmbeddableContent\Flow\MediaItemWriter;
use EmbeddableContent\Media\MediaNamespaceRegistry;

/** The Animation item writer (shared MediaItemWriter for the animation descriptor). */
final class AnimationItemWriter extends MediaItemWriter {
	public function __construct( EmbeddableContentConfig $config, MediaNamespaceRegistry $registry ) {
		parent::__construct( $config, $registry );
	}
}
