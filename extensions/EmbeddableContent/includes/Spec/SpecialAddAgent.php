<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Spec;

use EmbeddableContent\Fetch\ProviderResult;

/**
 * Special:AddAgent — create a non-human, non-fictional agentic personality
 * (an AI model, chatbot, bot) from Wikidata, with a search → select → review →
 * create flow and a manual fallback.
 *
 * Mirrors Special:AddPerson's classic-page machinery (an `Agent:` page +
 * Template:Agent + sitelink) but the item is label-driven: no given/family
 * name, birth/death or human authority ids. The review form carries the
 * label, description, label language, aliases, the developer (an entity),
 * the official website, the image(s) and the Wikidata ID. The item class is
 * fixed to the `agent` class, which is also an accepted author class for the
 * bibliography flows.
 *
 * @license GPL-2.0-or-later
 */
class SpecialAddAgent extends SpecialAddExternalEntity {

	public function __construct(
		\EmbeddableContent\EmbeddableContentConfig $config,
		\EmbeddableContent\Fetch\ProviderClient $client,
		string $pageName = 'AddAgent'
	) {
		parent::__construct( $pageName, $config, $client );
	}

	protected function kindKey(): string {
		return 'agent';
	}

	/** The create path delegates to the shared semantic flow service. */
	protected function semanticFlowKindKey(): ?string {
		return 'agent';
	}

	/**
	 * The form record → the shared service vocabulary: the form's `website`
	 * field is `officialWebsite`, and the image editor entries become file
	 * URLs.
	 */
	protected function semanticFlowRecord( string $kind, array $record ): array {
		$out = $this->pickServiceFields(
			$record,
			\EmbeddableContent\Flow\SemanticEntityFieldMap::fieldsForKind( 'agent' )
		);
		if ( !empty( $record['website'] ) ) {
			$out['officialWebsite'] = (string)$record['website'];
		}
		$imageEntries = \EmbeddableContent\Spec\MediaEntries::normalize( $record['imageEntries'] ?? [] );
		if ( array_key_exists( 'imageEntries', $record ) && $imageEntries !== [] ) {
			$out['imageFileUrls'] = \EmbeddableContent\Spec\MediaEntries::fileUrls( $imageEntries );
		}
		return $out;
	}

	protected function buildSearchFields(): array {
		return [
			'name' => [
				'type' => 'text',
				'label-message' => 'embeddablecontent-extsearch-name',
				'required' => true,
				'maxlength' => 250,
			],
		];
	}

	protected function search( array $data ): ProviderResult {
		$name = trim( (string)( $data['name'] ?? '' ) );
		if ( $name === '' ) {
			return new ProviderResult( [], [ 'No name given' ] );
		}
		return $this->client->searchEntities( $name );
	}

	/** Manual-form autofill: the search `name` box becomes the `label` field. */
	protected function autofillRecord( array $search ): array {
		$name = trim( (string)( $search['name'] ?? '' ) );
		return $name === '' ? parent::autofillRecord( $search ) : [ 'label' => $name ];
	}

	protected function candidateOptions( array $records ): array {
		return $this->candidateOptionLabels( $records );
	}

	protected function primaryLabel( array $record ): string {
		return trim( (string)( $record['label'] ?? '' ) );
	}

	/** @return array<string,string> authority identifiers relevant to agents */
	protected function externalIdRecordMap(): array {
		return [ 'wikidata' => 'wikidataId' ];
	}

	protected function harvest( string $qid ): ProviderResult {
		return $this->client->harvestEntity( $qid );
	}

	protected function reviewFieldSpecs( array $record ): array {
		$fields = $this->labelFieldSpec(
			'label',
			'embeddablecontent-add-label',
			(string)( $record['label'] ?? '' )
		);
		$fields += $this->descriptionFieldSpec( (string)( $record['description'] ?? '' ) );
		$fields += $this->labelLanguageFieldSpec( $record );
		$fields['alias'] = [
			'type' => 'text',
			'label-message' => 'embeddablecontent-agent-field-alias',
			'default' => $this->aliasesDefault( $record ),
			'maxlength' => 2000,
			'help' => $this->msg( 'embeddablecontent-agent-field-alias-help' )->parse(),
		];
		$fields += $this->entityComboboxField(
			'developer',
			'embeddablecontent-field-developer',
			$this->agentClassIds(),
			true,
			[
				'default' => (string)( $record['developer'] ?? '' ),
				'help-message' => 'embeddablecontent-field-developer-help',
			]
		);
		$fields += $this->websiteFieldSpec( $record );
		$fields += $this->imageEntriesFieldSpec( $record );
		return $fields + $this->externalIdFieldSpecs( $record );
	}

	/** @return array<string,string> the fixed agent class, when seeded */
	protected function classOptions(): array {
		$id = $this->config->agentClasses()['agent'] ?? null;
		return $id === null ? [] : [ 'agent' => $id ];
	}

	protected function defaultClassItemId( array $record ): ?string {
		return $this->config->agentClasses()['agent'] ?? null;
	}

	// ------------------------------------------------------------- classic page
	// The base afterCreate() writes a sitelinked Agent:<label> page.

	protected function pageNamespace(): ?int {
		return defined( 'NS_AGENT' ) ? NS_AGENT : null;
	}

	protected function pageTemplate(): string {
		return 'Agent';
	}

	protected function pageSkeleton( array $record, bool $withMarker = false ): string {
		$marker = $withMarker ? "\n<!-- " . $this->pagePendingMarker() . " -->\n" : "";
		$body = "{{Agent}}\n\n";
		$overview = trim( (string)( $record['description'] ?? '' ) );
		if ( $overview !== '' ) {
			$body .= "== Overview ==\n\n{$overview}\n\n";
		}
		return $body . $marker;
	}

	/** @param array<string,mixed> $record */
	private function aliasesDefault( array $record ): string {
		$aliases = $record['aliases'] ?? $record['alias'] ?? '';
		if ( is_array( $aliases ) ) {
			return implode( ', ', $aliases );
		}
		return (string)$aliases;
	}
}
