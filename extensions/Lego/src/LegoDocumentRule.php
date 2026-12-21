<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Lego;

use MediaWiki\Extension\RawHtmlSandboxRenderer\DocumentRule;
use MediaWiki\Title\Title;

/** Registers Lego:<page>/manual pages with RawHtmlSandboxRenderer. */
final class LegoDocumentRule implements DocumentRule {

	private const SUFFIX = '/manual';

	public function namespaceId(): int {
		return defined( 'NS_LEGO' ) ? (int)NS_LEGO : 2026;
	}

	public function matches( Title $title ): bool {
		return $title->getNamespace() === $this->namespaceId()
			&& str_ends_with( strtolower( $title->getText() ), self::SUFFIX );
	}

	public function mimeFor( Title $title ): string {
		return 'text/html; charset=utf-8';
	}

	public function infoTitle( Title $title ): Title {
		$text = $title->getText();
		$base = substr( $text, 0, -strlen( self::SUFFIX ) );
		$parent = Title::newFromText( $base, $this->namespaceId() );
		return $parent ?? $title;
	}

	public function pageLinkLabel(): string {
		return wfMessage( 'lego-page-link' )->inContentLanguage()->text();
	}

}
