<?php

declare( strict_types = 1 );

namespace EmbeddableContent\PageEntity;

use MediaWiki\Title\Title;

/**
 * Descriptor of one semantic page kind (Animation:, GeoGebra:, Lego:, …):
 * which titles it covers, the item class, the field/statement vocabulary and
 * the credit roles. Generic lifecycle/writer/flow/credit primitives read it;
 * extensions only supply the descriptor.
 *
 * @license GPL-2.0-or-later
 */
final class PageEntityKind {

	/**
	 * @param string $key kind key (animation, geogebra, lego-set, …)
	 * @param string $classId item class id ('' = none configured)
	 * @param callable(Title):bool $matches
	 * @param callable(Title):string $labelFor
	 * @param array<string,array<string,mixed>> $fields field name => spec:
	 *   property (string|null), type (nonstatement|description|string|url|
	 *   item|items|quantity|year|html|access), clearable (bool), required
	 *   (bool), maxLength (int)
	 * @param array<string,string> $credit semantic role => field name
	 * @param string $creditPrefix credit-line prefix (e.g. Animation)
	 * @param bool $autoCreateOnSave create the sitelinked item on page save
	 * @param bool $syncSitelinkOnMove keep the sitelink on in-namespace moves
	 * @param callable(string):bool|null $contentItemizes
	 * @param callable(string):?string|null $descriptionFromContent
	 * @param string $pageLinkLabel label of the document info/page link
	 */
	public function __construct(
		private readonly string $key,
		private readonly string $classId,
		private $matches,
		private $labelFor,
		private readonly array $fields = [],
		private readonly array $credit = [],
		private readonly string $creditPrefix = '',
		private readonly bool $autoCreateOnSave = false,
		private readonly bool $syncSitelinkOnMove = false,
		private $contentItemizes = null,
		private $descriptionFromContent = null,
		private readonly string $pageLinkLabel = ''
	) {
	}

	public function key(): string { return $this->key; }
	public function classId(): string { return $this->classId; }

	public function matches( Title $title ): bool {
		return (bool)( $this->matches )( $title );
	}

	public function labelFor( Title $title ): string {
		return (string)( $this->labelFor )( $title );
	}

	/** @return array<string,array<string,mixed>> */
	public function fields(): array { return $this->fields; }

	/** @return array<string,string> */
	public function credit(): array { return $this->credit; }

	public function creditPrefix(): string { return $this->creditPrefix; }
	public function autoCreateOnSave(): bool { return $this->autoCreateOnSave; }
	public function syncSitelinkOnMove(): bool { return $this->syncSitelinkOnMove; }
	public function pageLinkLabel(): string { return $this->pageLinkLabel; }

	public function itemizesContent( string $text ): bool {
		if ( $this->contentItemizes !== null ) {
			return (bool)( $this->contentItemizes )( $text );
		}
		return trim( $text ) !== '';
	}

	public function descriptionFromContent( string $text ): ?string {
		if ( $this->descriptionFromContent !== null ) {
			return ( $this->descriptionFromContent )( $text );
		}
		return null;
	}

	/** @return string[] */
	public function requiredOnCreate(): array {
		$out = [];
		foreach ( $this->fields as $name => $spec ) {
			if ( !empty( $spec['required'] ) ) {
				$out[] = $name;
			}
		}
		return $out;
	}

	/** @return string[] */
	public function clearableFields(): array {
		$out = [];
		foreach ( $this->fields as $name => $spec ) {
			if ( array_key_exists( 'clearable', $spec ) ? (bool)$spec['clearable'] : true ) {
				$out[] = $name;
			}
		}
		return $out;
	}

}
