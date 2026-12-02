<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Flow;

use MediaWiki\Page\WikiPage;
use MediaWiki\User\UserIdentity;

/**
 * Backwards-compatible animation item creator; delegates to
 * `MediaItemCreator`, which itemizes every registered media namespace.
 *
 * @license GPL-2.0-or-later
 */
final class AnimationItemCreator {

	public static function handle( WikiPage $wikiPage, UserIdentity $user, int $flags ): void {
		MediaItemCreator::handle( $wikiPage, $user, $flags );
	}

}
