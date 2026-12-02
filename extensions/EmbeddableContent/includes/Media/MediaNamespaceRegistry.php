<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Media;

use EmbeddableContent\EmbeddableContentConfig;
use MediaWiki\Title\Title;

/**
 * The registered media-content namespaces (Animation:, GeoGebra:, …).
 *
 * A namespace is described once in `MediaNamespace`; the item writer,
 * creator, mover, credit line, banner and raw-source handling all read this
 * registry. Adding a similar namespace is a descriptor entry plus its class
 * in the seed config, not a new item/credit implementation.
 *
 * @license GPL-2.0-or-later
 */
final class MediaNamespaceRegistry {

	/** @var array<string,MediaNamespace> */
	private array $byType = [];

	/** @var array<int,MediaNamespace> */
	private array $byNamespace = [];

	public function __construct( EmbeddableContentConfig $config ) {
		$mediaClasses = $config->mediaClasses();
		$animationClass = $mediaClasses['animation'] ?? null;
		if ( $animationClass === null ) {
			$animationClass = $config->animationClasses()['animation'] ?? null;
		}
		$geogebraClass = $mediaClasses['geogebra'] ?? null;
		if ( $geogebraClass === null ) {
			$geogebraClass = $config->geogebraClasses()['geogebraWorksheet'] ?? null;
		}

		$this->add( new MediaNamespace(
			'animation',
			defined( 'NS_ANIMATION' ) ? (int)NS_ANIMATION : 2020,
			'Animation',
			$animationClass,
			' (Animation)',
			'Animation:',
			MediaNamespace::CONTENT_HTML,
			MediaNamespace::DESCRIPTION_META,
			MediaNamespace::RAW_COMMENT_HTML
		) );

		$this->add( new MediaNamespace(
			'geogebra',
			defined( 'NS_GEOGEBRA' ) ? (int)NS_GEOGEBRA : 2022,
			'GeoGebra',
			$geogebraClass,
			' (GeoGebra)',
			'GeoGebra:',
			MediaNamespace::CONTENT_COMMANDS,
			MediaNamespace::DESCRIPTION_NONE,
			MediaNamespace::RAW_COMMENT_NONE
		) );
	}

	public function add( MediaNamespace $namespace ): void {
		$this->byType[$namespace->type()] = $namespace;
		$this->byNamespace[$namespace->namespaceId()] = $namespace;
	}

	/** The registered type slugs, for an error message. */
	public function types(): string {
		return implode( ', ', array_keys( $this->byType ) );
	}

	/** @return MediaNamespace[] */
	public function all(): array {
		return array_values( $this->byType );
	}

	public function forType( string $type ): ?MediaNamespace {
		return $this->byType[$type] ?? null;
	}

	public function forNamespace( int $namespaceId ): ?MediaNamespace {
		return $this->byNamespace[$namespaceId] ?? null;
	}

	public function forTitle( Title $title ): ?MediaNamespace {
		return $this->forNamespace( $title->getNamespace() );
	}

}
