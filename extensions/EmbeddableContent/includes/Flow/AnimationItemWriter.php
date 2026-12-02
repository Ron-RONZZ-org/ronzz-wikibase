<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Flow;

use EmbeddableContent\EmbeddableContentConfig;
use EmbeddableContent\Media\MediaNamespaceRegistry;

/**
 * Backwards-compatible animation writer. The implementation is
 * `MediaItemWriter`, driven by the `animation` descriptor in the media
 * namespace registry.
 *
 * @license GPL-2.0-or-later
 */
final class AnimationItemWriter extends MediaItemWriter {

	public function __construct( EmbeddableContentConfig $config, MediaNamespaceRegistry $registry ) {
		parent::__construct( $config, $registry );
	}

}
