<?php

declare( strict_types = 1 );

namespace EmbeddableContent\PageEntity;

use MediaWiki\Title\Title;

/**
 * Registry of semantic page kinds (service EmbeddableContent.PageEntityRegistry).
 * Extensions register descriptors through the
 * `EmbeddableContentRegisterPageEntityKinds` hook.
 *
 * @license GPL-2.0-or-later
 */
final class PageEntityRegistry {

	/** @var array<string,PageEntityKind> */
	private array $byKey = [];

	public function add( PageEntityKind $kind ): void {
		$this->byKey[$kind->key()] = $kind;
	}

	public function forKey( string $key ): ?PageEntityKind {
		return $this->byKey[$key] ?? null;
	}

	public function forTitle( Title $title ): ?PageEntityKind {
		foreach ( $this->byKey as $kind ) {
			if ( $kind->matches( $title ) ) {
				return $kind;
			}
		}
		return null;
	}

	/** @return PageEntityKind[] */
	public function all(): array {
		return array_values( $this->byKey );
	}

}
