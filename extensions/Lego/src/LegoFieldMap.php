<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Lego;

/** The LEGO set publication field vocabulary (action=addlego and MCP tools). */
final class LegoFieldMap {

	public const ALL_FIELDS = [
		'page', 'manual', 'description', 'designer', 'pieces', 'brickSystem',
		'intendedAge', 'setNumber', 'modelFile', 'designPackage', 'image',
		'license', 'licenseInfo', 'year', 'sourceUrl', 'manualPdf', 'language',
	];

	public const CLEARABLE_FIELDS = [
		'designer', 'pieces', 'brickSystem', 'intendedAge', 'setNumber',
		'modelFile', 'designPackage', 'image', 'license', 'licenseInfo', 'year',
		'sourceUrl', 'manualPdf', 'language',
	];

	public static function requiredOnCreate(): array {
		return [ 'page', 'manual' ];
	}

}
