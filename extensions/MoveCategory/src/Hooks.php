<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\MoveCategory;

use MediaWiki\ChangeTags\Hook\ChangeTagsListActiveHook;
use MediaWiki\ChangeTags\Hook\ListDefinedTagsHook;

/**
 * Registers the `movecategory` change tag for edits made by the batch job.
 *
 * @license GPL-2.0-or-later
 */
final class Hooks implements ChangeTagsListActiveHook, ListDefinedTagsHook {

	public const TAG_NAME = 'movecategory';

	/** @inheritDoc */
	public function onChangeTagsListActive( &$tags ) {
		$tags[] = self::TAG_NAME;
	}

	/** @inheritDoc */
	public function onListDefinedTags( &$tags ) {
		$tags[] = self::TAG_NAME;
	}
}
