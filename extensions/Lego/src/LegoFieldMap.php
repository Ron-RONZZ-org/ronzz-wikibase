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

	/**
	 * The machine-readable field schemas (JSON Schema draft 2020-12, emitted
	 * into the contract's `$defs`).
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function fieldSchemas(): array {
		return [
			'page' => [
				'type' => 'string',
				'minLength' => 1,
				'maxLength' => 255,
				'description' => 'The Lego: page name (namespace implied), e.g. "Christmas market stall".',
			],
			'manual' => [
				'type' => 'string',
				'minLength' => 1,
				'description' => 'The complete HTML build manual document for Lego:<page>/manual.',
			],
			'description' => [
				'type' => 'string',
				'maxLength' => 2000,
				'description' => 'The LEGO set item description.',
			],
			'designer' => [
				'type' => 'string',
				'description' => 'Comma/semicolon-separated designer item IDs.',
			],
			'pieces' => [
				'type' => 'string',
				'pattern' => '^\d+$',
				'description' => 'Number of pieces.',
			],
			'brickSystem' => [
				'type' => 'string',
				'description' => 'Brick/construction system text.',
			],
			'intendedAge' => [
				'type' => 'string',
				'description' => 'Intended age for building the set, e.g. "8+" (lego-set).',
			],
			'setNumber' => [
				'type' => 'string',
				'description' => 'The set number, e.g. "10300" (lego-set).',
			],
			'modelFile' => [
				'type' => 'string',
				'pattern' => '^[Qq][1-9]\d*$',
				'description' => 'The .mpd File item ID.',
			],
			'designPackage' => [
				'type' => 'string',
				'pattern' => '^[Qq][1-9]\d*$',
				'description' => 'The .zip File item ID.',
			],
			'image' => [
				'type' => 'string',
				'description' => 'Render image URL.',
			],
			'license' => [
				'type' => 'string',
				'pattern' => '^[Qq][1-9]\d*$',
				'description' => 'Licence item ID.',
			],
			'licenseInfo' => [
				'type' => 'string',
				'maxLength' => 250,
				'description' => 'Additional licence information.',
			],
			'year' => [
				'type' => 'string',
				'pattern' => '^\d{4}$',
				'description' => 'Year.',
			],
			'sourceUrl' => [
				'type' => 'string',
				'format' => 'uri',
				'description' => 'Source page URL.',
			],
			'manualPdf' => [
				'type' => 'string',
				'description' => 'PDF manual File: title or File item ID.',
			],
			'language' => [
				'type' => 'string',
				'maxLength' => 20,
				'description' => 'Manual language code (default en).',
			],
		];
	}

	public static function requiredOnCreate(): array {
		return [ 'page', 'manual' ];
	}

}
