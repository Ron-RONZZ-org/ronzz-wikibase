<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Lego;

use EmbeddableContent\EmbeddableContentConfig;
use EmbeddableContent\PageEntity\PageEntityKind;
use EmbeddableContent\PageEntity\PageEntityRegistry;
use MediaWiki\Extension\RawHtmlSandboxRenderer\DocumentRuleRegistry;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;

/**
 * Registers the LEGO set page-entity kind and the /manual document rule.
 * All lifecycle/writer/credit machinery is generic in EmbeddableContent/
 * RawHtmlSandboxRenderer.
 *
 * @license GPL-2.0-or-later
 */
final class Hooks {

	public static function onEmbeddableContentRegisterPageEntityKinds( PageEntityRegistry $registry ): void {
		$services = MediaWikiServices::getInstance();
		if ( !$services->hasService( 'EmbeddableContent.Config' ) ) {
			return;
		}
		$config = $services->get( 'EmbeddableContent.Config' );
		if ( !$config instanceof EmbeddableContentConfig ) {
			return;
		}
		$props = $config->legoPropertyIds();
		$provenance = $config->provenancePropertyIds();
		$nsId = defined( 'NS_LEGO' ) ? (int)NS_LEGO : 2026;
		$fields = [
			'page' => [ 'property' => null, 'type' => 'nonstatement', 'required' => true, 'clearable' => false ],
			'manual' => [ 'property' => null, 'type' => 'html', 'required' => true, 'clearable' => false ],
			'description' => [ 'property' => null, 'type' => 'description', 'clearable' => false ],
			'designer' => [ 'property' => $props['designer'] ?? null, 'type' => 'items' ],
			'pieces' => [ 'property' => $props['pieceCount'] ?? null, 'type' => 'quantity' ],
			'brickSystem' => [ 'property' => $props['brickSystem'] ?? null, 'type' => 'string' ],
			'intendedAge' => [ 'property' => $props['intendedAge'] ?? null, 'type' => 'string' ],
			'setNumber' => [ 'property' => $props['setNumber'] ?? null, 'type' => 'string' ],
			'modelFile' => [ 'property' => $props['modelFile'] ?? null, 'type' => 'item' ],
			'designPackage' => [ 'property' => $props['designPackage'] ?? null, 'type' => 'item' ],
			'image' => [ 'property' => $props['image'] ?? null, 'type' => 'url' ],
			'license' => [ 'property' => $props['license'] ?? null, 'type' => 'item' ],
			'licenseInfo' => [ 'property' => $props['licenseInfo'] ?? null, 'type' => 'string', 'maxLength' => 250 ],
			'year' => [ 'property' => $provenance['date'] ?? null, 'type' => 'year' ],
			'sourceUrl' => [ 'property' => $provenance['sourceUrl'] ?? null, 'type' => 'url' ],
			'manualPdf' => [ 'property' => null, 'type' => 'string' ],
			'language' => [ 'property' => null, 'type' => 'string', 'maxLength' => 20 ],
		];
		$classId = $config->legoClasses()['legoSet'] ?? '';
		$registry->add( new PageEntityKind(
			'lego-set',
			$classId,
			static fn ( Title $title ): bool => $title->getNamespace() === $nsId
				&& !str_contains( $title->getText(), '/' )
				&& $title->getText() !== 'Main',
			static fn ( Title $title ): string => $title->getText(),
			$fields,
			[
				'author' => 'designer',
				'license' => 'license',
				'year' => 'year',
				'licenseInfo' => 'licenseInfo',
				'sourceUrl' => 'sourceUrl',
				'description' => 'description',
			],
			'LEGO set',
			true,
			true,
			null,
			null,
			'LEGO set page'
		) );
	}

	public static function onRawHtmlSandboxRendererRegisterRules( DocumentRuleRegistry $registry ): void {
		$registry->add( new LegoDocumentRule() );
	}

}
