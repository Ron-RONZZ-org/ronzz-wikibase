<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Animations;

use MediaWiki\Extension\RawHtmlSandboxRenderer\DocumentMetadata;
use MediaWiki\Extension\RawHtmlSandboxRenderer\DocumentRule;
use MediaWiki\Title\Title;

/** Registers the Animation: namespace with RawHtmlSandboxRenderer. */
final class AnimationDocumentRule implements DocumentRule {

	public function namespaceId(): int {
		return defined( 'NS_ANIMATION' ) ? (int)NS_ANIMATION : 2020;
	}

	public function matches( Title $title ): bool {
		return $title->getNamespace() === $this->namespaceId();
	}

	public function mimeFor( Title $title ): string {
		return DocumentMetadata::mimeFor( $title->getDBkey() );
	}

	public function infoTitle( Title $title ): Title {
		return $title;
	}

	public function pageLinkLabel(): string {
		return wfMessage( 'animations-page-link' )->inContentLanguage()->text();
	}

}
