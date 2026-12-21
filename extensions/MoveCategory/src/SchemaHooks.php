<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\MoveCategory;

use MediaWiki\Installer\Hook\LoadExtensionSchemaUpdatesHook;

/**
 * Registers the two MoveCategory tables with MediaWiki's schema updater.
 *
 * @license GPL-2.0-or-later
 */
final class SchemaHooks implements LoadExtensionSchemaUpdatesHook {

	/** @inheritDoc */
	public function onLoadExtensionSchemaUpdates( $updater ) {
		$dir = dirname( __DIR__ ) . '/sql';
		$dbType = $updater->getDB()->getType();
		if ( $dbType === 'mysql' ) {
			$updater->addExtensionTable(
				'movecategory_batch',
				"$dir/mysql/movecategory_batch.sql"
			);
			$updater->addExtensionTable(
				'movecategory_item',
				"$dir/mysql/movecategory_item.sql"
			);
		}
	}
}
