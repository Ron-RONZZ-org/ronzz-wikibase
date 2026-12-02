<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Flow;

use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Title\Title;
use MediaWiki\User\UserIdentity;

/**
 * Backwards-compatible animation page mover; delegates to `MediaPageMover`.
 *
 * @license GPL-2.0-or-later
 */
final class AnimationPageMover {

	public static function handle(
		Title $oldTitle,
		Title $newTitle,
		UserIdentity $user,
		?RevisionRecord $revision
	): void {
		MediaPageMover::handle( $oldTitle, $newTitle, $user, $revision );
	}

}
