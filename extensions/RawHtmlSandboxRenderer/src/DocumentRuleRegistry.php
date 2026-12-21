<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\RawHtmlSandboxRenderer;

use MediaWiki\Title\Title;

/**
 * Registry of document rules (service RawHtmlSandboxRenderer.Rules).
 *
 * @license GPL-2.0-or-later
 */
final class DocumentRuleRegistry {

	/** @var DocumentRule[] */
	private array $rules = [];

	public function add( DocumentRule $rule ): void {
		$this->rules[] = $rule;
	}

	/** @return DocumentRule[] */
	public function all(): array {
		return $this->rules;
	}

	public function forTitle( Title $title ): ?DocumentRule {
		foreach ( $this->rules as $rule ) {
			if ( $rule->namespaceId() === $title->getNamespace() && $rule->matches( $title ) ) {
				return $rule;
			}
		}
		return null;
	}

	public function isDocument( Title $title ): bool {
		return $this->forTitle( $title ) !== null;
	}

	/**
	 * Resolve a Special:RawHtmlFrame subpage (prefixed title, or the legacy
	 * namespace-implied form for a rule's namespace).
	 */
	public function resolveTitle( string $par ): ?Title {
		$par = trim( $par );
		if ( $par === '' ) {
			return null;
		}
		$prefixed = Title::newFromText( $par );
		if ( $prefixed !== null && $this->forTitle( $prefixed ) !== null ) {
			return $prefixed;
		}
		foreach ( $this->rules as $rule ) {
			$title = Title::newFromText( $par, $rule->namespaceId() );
			if ( $title !== null && $rule->matches( $title ) ) {
				return $title;
			}
		}
		return null;
	}

}
