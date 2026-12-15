<?php

declare( strict_types = 1 );

namespace Tests\Unit\Content;

use DataValues\StringValue;
use EmbeddableContent\Content\Attribution;
use EmbeddableContent\EmbeddableContentConfig;
use PHPUnit\Framework\TestCase;
use Wikibase\DataModel\Entity\PropertyId;
use Wikibase\DataModel\Entity\EntityId;
use Wikibase\DataModel\Entity\EntityIdValue;
use Wikibase\DataModel\Entity\Item;
use Wikibase\DataModel\Entity\ItemId;
use Wikibase\DataModel\Services\Lookup\EntityLookup;
use Wikibase\DataModel\SiteLink;
use Wikibase\DataModel\Snak\PropertyValueSnak;

/**
 * @covers \EmbeddableContent\Content\Attribution
 * @license GPL-2.0-or-later
 */
final class AttributionTest extends TestCase {

	private const CONFIG = [
		'instanceOf' => 'P1',
		'classes' => [ 'quotation' => 'Q2', 'code' => 'Q3', 'math' => 'Q4' ],
		'payloadProperties' => [ 'quotation' => 'P2', 'code' => 'P3', 'math' => 'P4' ],
		'programmingLanguage' => 'P5',
		'fallbackLanguages' => [ 'en' ],
		'provenance' => [ 'attributedTo' => 'P6', 'sourceUrl' => 'P7', 'source' => 'P8', 'date' => 'P9' ],
		'sourceProperties' => [
			'partOf' => 'P44',
			'legalIdentifier' => 'P104',
			'legislationNumber' => 'P73',
			'referenceCode' => 'P78',
		],
	];

	private function lookup(): EntityLookup {
		return new class implements EntityLookup {
			public function getEntity( EntityId $entityId ) {
				switch ( $entityId->getSerialization() ) {
					case 'Q10':
						$item = new Item( new ItemId( 'Q10' ) );
						$item->setLabel( 'en', 'Ada Lovelace' );
						return $item;
					case 'Q20':
						$item = new Item( new ItemId( 'Q20' ) );
						$item->setLabel( 'en', 'Notes by the Translator' );
						$item->getSiteLinkList()->addSiteLink(
							new SiteLink( 'wikibase', 'Source:Notes by the Translator' )
						);
						return $item;
					case 'Q100':
						$item = new Item( new ItemId( 'Q100' ) );
						$item->setLabel( 'en', 'General Data Protection Regulation (GDPR)' );
						$item->getStatements()->addNewStatement(
							new PropertyValueSnak( new PropertyId( 'P104' ), new StringValue( '32016R0679' ) )
						);
						return $item;
					case 'Q101':
						$item = new Item( new ItemId( 'Q101' ) );
						$item->setLabel( 'en', 'Code civil' );
						return $item;
				}
				return null;
			}

			public function hasEntity( EntityId $entityId ) {
				return in_array( $entityId->getSerialization(), [ 'Q10', 'Q20', 'Q100', 'Q101' ], true );
			}
		};
	}

	/** @return callable(string, mixed...):string */
	private function messages(): callable {
		return static function ( string $key, ...$args ): string {
			return match ( $key ) {
				'embeddablecontent-law-article-label' => 'Article ' . ( $args[0] ?? '' ),
				'embeddablecontent-law-preamble' => 'Preamble',
				'embeddablecontent-law-annex-label' => 'Annex ' . ( $args[0] ?? '' ),
				default => $key,
			};
		};
	}

	public function testQuotationWikitextAndDependenciesUseTheSharedHelper(): void {
		$item = new Item();
		$item->getStatements()->addNewStatement(
			new PropertyValueSnak( new PropertyId( 'P6' ), new EntityIdValue( new ItemId( 'Q10' ) ) )
		);
		$item->getStatements()->addNewStatement(
			new PropertyValueSnak( new PropertyId( 'P8' ), new EntityIdValue( new ItemId( 'Q20' ) ) )
		);
		$config = new EmbeddableContentConfig( self::CONFIG );
		$this->assertSame(
			"-Ada Lovelace, ''[[Source:Notes by the Translator|Notes by the Translator]]''",
			Attribution::quotationWikitext( $item, $config, $this->lookup() )
		);
		$this->assertSame(
			[ 'Q10', 'Q20' ],
			Attribution::quotationDependencyIds( $item, $config )
		);
	}

	public function testQuotationAttributionEmptyWhenNoProvenance(): void {
		$config = new EmbeddableContentConfig( self::CONFIG );
		$this->assertSame(
			'',
			Attribution::quotationWikitext( new Item(), $config, $this->lookup() )
		);
	}

	public function testLawResolvesArticleParentAndSpecialLawLink(): void {
		$provision = new Item( new ItemId( 'Q200' ) );
		$provision->getStatements()->addNewStatement(
			new PropertyValueSnak( new PropertyId( 'P44' ), new EntityIdValue( new ItemId( 'Q100' ) ) )
		);
		$provision->getStatements()->addNewStatement(
			new PropertyValueSnak( new PropertyId( 'P78' ), new StringValue( '4' ) )
		);
		$config = new EmbeddableContentConfig( self::CONFIG );
		$law = Attribution::law( $provision, $config, $this->lookup(), $this->messages() );

		$this->assertSame( 'Article 4', $law['article'] );
		$this->assertSame( 'General Data Protection Regulation (GDPR)', $law['law'] );
		$this->assertSame( '32016R0679', $law['lawKey'] );
		$this->assertSame( '4', $law['reference'] );
		$this->assertSame( 'Q100', $law['parentId'] );
		$this->assertSame(
			"-Article 4, ''[[Special:Law/32016R0679/4|General Data Protection Regulation (GDPR)]]''",
			Attribution::lawWikitext( $law )
		);
		$this->assertSame( 'Special:Law/32016R0679/4', Attribution::lawTarget( $law ) );
	}

	public function testLawFallsBackToPlainItalicLabelWithoutParentKey(): void {
		$provision = new Item( new ItemId( 'Q201' ) );
		$provision->getStatements()->addNewStatement(
			new PropertyValueSnak( new PropertyId( 'P44' ), new EntityIdValue( new ItemId( 'Q101' ) ) )
		);
		// The manual AddSource form accepts the "Article N" form directly.
		$provision->getStatements()->addNewStatement(
			new PropertyValueSnak( new PropertyId( 'P78' ), new StringValue( 'Article 5' ) )
		);
		$config = new EmbeddableContentConfig( self::CONFIG );
		$law = Attribution::law( $provision, $config, $this->lookup(), $this->messages() );

		$this->assertSame( 'Article 5', $law['article'] );
		$this->assertNull( $law['lawKey'] );
		$this->assertSame(
			"-Article 5, ''Code civil''",
			Attribution::lawWikitext( $law )
		);
		$this->assertNull( Attribution::lawTarget( $law ) );
	}

	public function testLawNormalizesPreambleAndAnnexReferences(): void {
		$config = new EmbeddableContentConfig( self::CONFIG );
		$lookup = $this->lookup();

		$preamble = new Item();
		$preamble->getStatements()->addNewStatement(
			new PropertyValueSnak( new PropertyId( 'P78' ), new StringValue( 'preamble' ) )
		);
		$this->assertSame(
			'Preamble',
			Attribution::law( $preamble, $config, $lookup, $this->messages() )['article']
		);

		$annex = new Item();
		$annex->getStatements()->addNewStatement(
			new PropertyValueSnak( new PropertyId( 'P78' ), new StringValue( 'annex III' ) )
		);
		$law = Attribution::law( $annex, $config, $lookup, $this->messages() );
		$this->assertSame( 'Annex III', $law['article'] );
	}

	public function testLawWithoutParentKeepsTheArticleOnly(): void {
		$provision = new Item();
		$provision->getStatements()->addNewStatement(
			new PropertyValueSnak( new PropertyId( 'P78' ), new StringValue( '4' ) )
		);
		$config = new EmbeddableContentConfig( self::CONFIG );
		$law = Attribution::law( $provision, $config, $this->lookup(), $this->messages() );
		$this->assertSame( '-Article 4', Attribution::lawWikitext( $law ) );
	}

}
