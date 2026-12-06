<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Spec;

use Wikibase\DataModel\Entity\Item;

/**
 * Special:UpdateAgent — re-edit an existing agent item with the same review
 * fields as Special:AddAgent, prefilled from its statements; submit updates
 * the item instead of creating one.
 *
 * URL: Special:UpdateAgent/Q42. The label is the item's own label; the
 * images are preserved unless a NEW image list is submitted.
 *
 * @license GPL-2.0-or-later
 */
class SpecialUpdateAgent extends SpecialAddAgent {

	use UpdateExternalEntityFlow;

	public function __construct(
		\EmbeddableContent\EmbeddableContentConfig $config,
		\EmbeddableContent\Fetch\ProviderClient $client
	) {
		parent::__construct( $config, $client, 'UpdateAgent' );
	}

	protected function updateKindKey(): string {
		return 'agent';
	}

	protected function updateStatementSpecs( array $record ): array {
		return $this->semanticFlow()->statementSpecs(
			'agent',
			$this->semanticFlowRecord( 'agent', $record )
		);
	}

	protected function updateClassItemId( Item $item ): ?string {
		return $this->config->agentClasses()['agent'] ?? null;
	}

	protected function recordFromItem( Item $item ): array {
		$record = [
			'label' => $this->itemLabel( $item ),
			'description' => $this->itemDescription( $item ),
			'labelLanguage' => $this->itemTermLanguage( $item ),
		];
		$aliases = [];
		foreach ( $item->getAliases()->toTextArray() as $terms ) {
			foreach ( $terms as $term ) {
				$aliases[] = $term;
			}
		}
		$record['alias'] = implode( ', ', $aliases );

		$props = $this->config->agentPropertyIds();
		$record['developer'] = implode(
			', ',
			$this->entityIdsForProperty( $item, $props['developer'] ?? null )
		);
		$record['website'] = $this->firstStringForProperty( $item, $props['officialWebsite'] ?? null );
		$record['wikidataId'] = $this->firstStringForProperty(
			$item,
			$this->config->externalIdPropertyIds()['wikidata'] ?? null
		);
		$record['imageEntries'] = \EmbeddableContent\Spec\MediaEntries::fromItem(
			$item,
			$props['image'] ?? ''
		);
		return $record;
	}
}
