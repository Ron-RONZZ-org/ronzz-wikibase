<?php

declare( strict_types = 1 );

namespace Tests\Unit;

use DataValues\StringValue;
use DataValues\TimeValue;
use PHPUnit\Framework\TestCase;
use Wikibase\DataModel\Entity\EntityId;
use Wikibase\DataModel\Entity\EntityIdValue;
use Wikibase\DataModel\Entity\Item;
use Wikibase\DataModel\Entity\ItemId;
use Wikibase\DataModel\Entity\PropertyId;
use Wikibase\DataModel\Services\Lookup\EntityLookup;
use Wikibase\DataModel\Snak\PropertyValueSnak;
use Wikibase\DataModel\Statement\Statement;
use WikibaseCitation\CitationMapLookup;
use WikibaseCitation\CslTypeMapper;
use WikibaseCitation\StatementToCslConverter;

/**
 * Unit tests for the statement -> CSL-JSON conversion using the real
 * wikibase/data-model classes and a fake map lookup / entity lookup.
 *
 * @license GPL-2.0-or-later
 */
class StatementToCslConverterTest extends TestCase {

	private function makeMapLookup(): CitationMapLookup {
		return new class implements CitationMapLookup {
			public function getPropertyForField( string $field ): ?string {
				return [
					'author' => 'P6',
					'editor' => 'P30',
					'container-title' => 'P8',
					'issued' => 'P9',
					'URL' => 'P7',
				][$field] ?? null;
			}

			public function getSourcePropertyForField( string $field ): ?string {
				return [
					'container-title' => 'P21',
					'publisher' => 'P22',
					'volume' => 'P32',
					'page' => 'P23',
					'DOI' => 'P24',
					'givenName' => 'P25',
					'familyName' => 'P26',
					'language' => 'P27',
					'issued' => 'P28',
					'URL' => 'P29',
				][$field] ?? null;
			}

			public function getTypeForClass( string $classId ): ?string {
				return $classId === 'Q5' ? 'article' : null;
			}

			public function getTypeForSourceClass( string $classId ): ?string {
				return [
					'Q20' => 'book',
					'Q21' => 'article-journal',
					'Q23' => 'chapter',
				][$classId] ?? null;
			}
		};
	}

	private function makeEntityLookup(): EntityLookup {
		return new class implements EntityLookup {
			public function getEntity( EntityId $entityId ) {
				if ( $entityId->getSerialization() === 'Q10' ) {
					$item = new Item( new ItemId( 'Q10' ) );
					$item->setLabel( 'en', 'Ada Lovelace' );
					return $item;
				}
				if ( $entityId->getSerialization() === 'Q11' ) {
					// A person with a harvested `given name` but no family
					// name (the "Lucian of Samosata" case).
					$item = new Item( new ItemId( 'Q11' ) );
					$item->setLabel( 'en', 'Lucian of Samosata' );
					$item->getStatements()->addNewStatement(
						new PropertyValueSnak( new PropertyId( 'P25' ), new StringValue( 'Lucian' ) )
					);
					return $item;
				}
				if ( $entityId->getSerialization() === 'Q12' ) {
					// A person with BOTH harvested names, classified as a
					// person (Q100 — the configured person class).
					$item = new Item( new ItemId( 'Q12' ) );
					$item->setLabel( 'en', 'Grace Hopper' );
					$item->getStatements()->addNewStatement(
						new PropertyValueSnak( new PropertyId( 'P25' ), new StringValue( 'Grace' ) )
					);
					$item->getStatements()->addNewStatement(
						new PropertyValueSnak( new PropertyId( 'P26' ), new StringValue( 'Hopper' ) )
					);
					$item->getStatements()->addNewStatement(
						new PropertyValueSnak( new PropertyId( 'P31' ), new EntityIdValue( new ItemId( 'Q100' ) ) )
					);
					return $item;
				}
				if ( $entityId->getSerialization() === 'Q20' ) {
					$item = new Item( new ItemId( 'Q20' ) );
					$item->setLabel( 'en', 'Notes by the Translator' );
					$item->setLabel( 'fr', 'Notes de la traductrice' );
					$item->getStatements()->addNewStatement(
						new PropertyValueSnak( new PropertyId( 'P31' ), new EntityIdValue( new ItemId( 'Q20' ) ) )
					);
					$item->getStatements()->addNewStatement(
						new PropertyValueSnak( new PropertyId( 'P21' ), new StringValue( 'Scientific Memoirs' ) )
					);
					$item->getStatements()->addNewStatement(
						new PropertyValueSnak( new PropertyId( 'P22' ), new StringValue( 'R. & J. E. Taylor' ) )
					);
					$item->getStatements()->addNewStatement(
						new PropertyValueSnak( new PropertyId( 'P24' ), new StringValue( '10.1000/notes' ) )
					);
					$item->getStatements()->addNewStatement(
						new PropertyValueSnak( new PropertyId( 'P27' ), new StringValue( 'fr' ) )
					);
					return $item;
				}				if ( $entityId->getSerialization() === 'Q30' ) {
					// A book source WITHOUT `published in`: container-title
					// must fall back to the label.
					$item = new Item( new ItemId( 'Q30' ) );
					$item->setLabel( 'en', 'The Old Man and the Sea' );
					$item->getStatements()->addNewStatement(
						new PropertyValueSnak( new PropertyId( 'P31' ), new EntityIdValue( new ItemId( 'Q20' ) ) )
					);
					return $item;
				}
				if ( $entityId->getSerialization() === 'Q40' ) {
					// A website item — the part-of target of a webpage.
					$item = new Item( new ItemId( 'Q40' ) );
					$item->setLabel( 'en', 'mediawiki.org' );
					return $item;
				}
				if ( $entityId->getSerialization() === 'Q41' ) {
					// A webpage source: class Q42, part-of (P27) → website Q40,
					// no `published in` statement.
					$item = new Item( new ItemId( 'Q41' ) );
					$item->setLabel( 'en', 'Release notes' );
					$item->getStatements()->addNewStatement(
						new PropertyValueSnak( new PropertyId( 'P31' ), new EntityIdValue( new ItemId( 'Q42' ) ) )
					);
					$item->getStatements()->addNewStatement(
						new PropertyValueSnak( new PropertyId( 'P27' ), new EntityIdValue( new ItemId( 'Q40' ) ) )
					);
					return $item;
				}
				if ( $entityId->getSerialization() === 'Q50' ) {
					// A COLLECTIVE author (Wikimedia Foundation): classified
					// `instance of` organization (Q99), NOT a person — must
					// render as a CSL literal name, never a split given/family.
					$item = new Item( new ItemId( 'Q50' ) );
					$item->setLabel( 'en', 'Wikimedia Foundation' );
					$item->getStatements()->addNewStatement(
						new PropertyValueSnak( new PropertyId( 'P31' ), new EntityIdValue( new ItemId( 'Q99' ) ) )
					);
					return $item;
				}
				if ( $entityId->getSerialization() === 'Q70' ) {
					// A self-cited book whose `page(s)` value is its total
					// pagination ("xvii, 519" — the Q5206 report).
					$item = new Item( new ItemId( 'Q70' ) );
					$item->setLabel( 'en', 'Physical Fluid Dynamics' );
					$item->getStatements()->addNewStatement(
						new PropertyValueSnak( new PropertyId( 'P31' ), new EntityIdValue( new ItemId( 'Q20' ) ) )
					);
					$item->getStatements()->addNewStatement(
						new PropertyValueSnak( new PropertyId( 'P23' ), new StringValue( 'xvii, 519' ) )
					);
					return $item;
				}
				if ( $entityId->getSerialization() === 'Q71' ) {
					// A self-cited journal article: `page(s)` is a page range.
					$item = new Item( new ItemId( 'Q71' ) );
					$item->setLabel( 'en', 'A journal article' );
					$item->getStatements()->addNewStatement(
						new PropertyValueSnak( new PropertyId( 'P31' ), new EntityIdValue( new ItemId( 'Q21' ) ) )
					);
					$item->getStatements()->addNewStatement(
						new PropertyValueSnak( new PropertyId( 'P23' ), new StringValue( '42–50' ) )
					);
					return $item;
				}
				if ( $entityId->getSerialization() === 'Q72' ) {
					// A book excerpt: class Q23 (chapter), part-of (P27) to the
					// parent book Q20, one editor (P30) and a page range.
					$item = new Item( new ItemId( 'Q72' ) );
					$item->setLabel( 'en', 'A chapter' );
					$item->getStatements()->addNewStatement(
						new PropertyValueSnak( new PropertyId( 'P31' ), new EntityIdValue( new ItemId( 'Q23' ) ) )
					);
					$item->getStatements()->addNewStatement(
						new PropertyValueSnak( new PropertyId( 'P27' ), new EntityIdValue( new ItemId( 'Q20' ) ) )
					);
					$item->getStatements()->addNewStatement(
						new PropertyValueSnak( new PropertyId( 'P30' ), new EntityIdValue( new ItemId( 'Q10' ) ) )
					);
					$item->getStatements()->addNewStatement(
						new PropertyValueSnak( new PropertyId( 'P23' ), new StringValue( '89-195' ) )
					);
					return $item;
				}
				if ( $entityId->getSerialization() === 'Q60' ) {
					// A SELF-cited book whose label carries the AddSource
					// class-disambiguation suffix: the citation must strip the
					// suffix AND must not echo the label as a duplicate
					// container-title (the Q1982 "(Book) in (Book)" report).
					$item = new Item( new ItemId( 'Q60' ) );
					$item->setLabel( 'en', 'The Old Man and the Sea (Book)' );
					$item->getStatements()->addNewStatement(
						new PropertyValueSnak( new PropertyId( 'P31' ), new EntityIdValue( new ItemId( 'Q20' ) ) )
					);
					return $item;
				}
				return null;
			}

			public function hasEntity( EntityId $entityId ) {
				return in_array( $entityId->getSerialization(), [ 'Q10', 'Q11', 'Q12', 'Q20', 'Q30', 'Q40', 'Q41', 'Q50', 'Q60', 'Q70', 'Q71', 'Q72' ], true );
			}
		};
	}

	private function makeItem(): Item {
		$item = new Item();
		$item->setLabel( 'en', 'The Analytical Engine has no pretensions whatever to originate anything' );

		$add = static function ( string $prop, $value ) use ( $item ): void {
			$item->getStatements()->addNewStatement( new PropertyValueSnak( new PropertyId( $prop ), $value ) );
		};
		$add( 'P31', new EntityIdValue( new ItemId( 'Q5' ) ) );   // instance of quotation class
		$add( 'P6', new EntityIdValue( new ItemId( 'Q10' ) ) );   // attributed to Ada
		$add( 'P7', new StringValue( 'https://example.org/notes' ) );
		$add( 'P9', new TimeValue( '+1843-01-01T00:00:00Z', 0, 0, 0, 9, 'http://www.wikidata.org/entity/Q1985727' ) );
		return $item;
	}

	public function testConversion(): void {
		$converter = new StatementToCslConverter(
			$this->makeEntityLookup(),
			$this->makeMapLookup(),
			new CslTypeMapper( $this->makeMapLookup() ),
			'P31'
		);

		$csl = $converter->toCslJson( $this->makeItem() );

		$this->assertSame( 'article', $csl['type'] );
		$this->assertSame( 'The Analytical Engine has no pretensions whatever to originate anything', $csl['title'] );
		$this->assertSame( [ [ 'given' => 'Ada', 'family' => 'Lovelace' ] ], $csl['author'] );
		$this->assertSame( [ 'date-parts' => [ [ 1843 ] ] ], $csl['issued'] );
		$this->assertSame( 'https://example.org/notes', $csl['URL'] );
	}

	public function testMissingFieldsAreOmitted(): void {
		$converter = new StatementToCslConverter(
			$this->makeEntityLookup(),
			$this->makeMapLookup(),
			new CslTypeMapper( $this->makeMapLookup() ),
			'P31'
		);
		$item = new Item();
		$item->setLabel( 'en', 'Bare item' );
		$item->getStatements()->addNewStatement( new PropertyValueSnak( new PropertyId( 'P31' ), new EntityIdValue( new ItemId( 'Q5' ) ) ) );

		$csl = $converter->toCslJson( $item );
		$this->assertArrayNotHasKey( 'author', $csl );
		$this->assertArrayNotHasKey( 'URL', $csl );
		$this->assertSame( 'article', $csl['type'] );
	}

	public function testUnknownClassFallsBackToDefaultType(): void {
		$converter = new StatementToCslConverter(
			$this->makeEntityLookup(),
			$this->makeMapLookup(),
			new CslTypeMapper( $this->makeMapLookup() ),
			'P31'
		);
		$item = new Item();
		$item->setLabel( 'en', 'Unknown class item' );
		$item->getStatements()->addNewStatement( new PropertyValueSnak( new PropertyId( 'P31' ), new EntityIdValue( new ItemId( 'Q999' ) ) ) );

		$this->assertSame( 'article', $converter->toCslJson( $item )['type'] );
	}

	public function testDeprecatedClaimsAreSkipped(): void {
		$converter = new StatementToCslConverter(
			$this->makeEntityLookup(),
			$this->makeMapLookup(),
			new CslTypeMapper( $this->makeMapLookup() ),
			'P31'
		);
		$item = new Item();
		$item->setLabel( 'en', 'Rank test' );
		$item->getStatements()->addNewStatement( new PropertyValueSnak( new PropertyId( 'P31' ), new EntityIdValue( new ItemId( 'Q5' ) ) ) );

		$deprecated = new Statement( new PropertyValueSnak( new PropertyId( 'P6' ), new EntityIdValue( new ItemId( 'Q10' ) ) ) );
		$deprecated->setRank( Statement::RANK_DEPRECATED );
		$item->getStatements()->addStatement( $deprecated );

		$csl = $converter->toCslJson( $item );
		$this->assertArrayNotHasKey( 'author', $csl );
	}

	public function testAllAuthorStatementsAreKeptInItemOrder(): void {
		// Regression (Q2937): 22 `attributed to` statements rendered as ONE
		// author because addAuthor() used bestStatement(). Every non-deprecated
		// statement must survive, in the item's stored (byline) order.
		$converter = new StatementToCslConverter(
			$this->makeEntityLookup(),
			$this->makeMapLookup(),
			new CslTypeMapper( $this->makeMapLookup() ),
			'P31'
		);
		$item = new Item();
		$item->setLabel( 'en', 'A paper with many authors' );
		$item->getStatements()->addNewStatement(
			new PropertyValueSnak( new PropertyId( 'P31' ), new EntityIdValue( new ItemId( 'Q5' ) ) )
		);
		$item->getStatements()->addNewStatement(
			new PropertyValueSnak( new PropertyId( 'P6' ), new EntityIdValue( new ItemId( 'Q12' ) ) )
		);
		$item->getStatements()->addNewStatement(
			new PropertyValueSnak( new PropertyId( 'P6' ), new EntityIdValue( new ItemId( 'Q10' ) ) )
		);
		$item->getStatements()->addNewStatement(
			new PropertyValueSnak( new PropertyId( 'P6' ), new EntityIdValue( new ItemId( 'Q11' ) ) )
		);

		$csl = $converter->toCslJson( $item, 'en' );

		$this->assertSame( [
			[ 'given' => 'Grace', 'family' => 'Hopper' ],
			[ 'given' => 'Ada', 'family' => 'Lovelace' ],
			[ 'given' => 'Lucian', 'family' => 'of Samosata' ],
		], $csl['author'] );
	}

	public function testDeprecatedAuthorBetweenLiveAuthorsIsSkipped(): void {
		$converter = new StatementToCslConverter(
			$this->makeEntityLookup(),
			$this->makeMapLookup(),
			new CslTypeMapper( $this->makeMapLookup() ),
			'P31'
		);
		$item = new Item();
		$item->setLabel( 'en', 'Author list with a deprecated entry' );
		$item->getStatements()->addNewStatement(
			new PropertyValueSnak( new PropertyId( 'P31' ), new EntityIdValue( new ItemId( 'Q5' ) ) )
		);
		$item->getStatements()->addNewStatement(
			new PropertyValueSnak( new PropertyId( 'P6' ), new EntityIdValue( new ItemId( 'Q12' ) ) )
		);
		$deprecated = new Statement(
			new PropertyValueSnak( new PropertyId( 'P6' ), new EntityIdValue( new ItemId( 'Q10' ) ) )
		);
		$deprecated->setRank( Statement::RANK_DEPRECATED );
		$item->getStatements()->addStatement( $deprecated );
		$item->getStatements()->addNewStatement(
			new PropertyValueSnak( new PropertyId( 'P6' ), new EntityIdValue( new ItemId( 'Q11' ) ) )
		);

		$csl = $converter->toCslJson( $item, 'en' );

		$this->assertSame( [
			[ 'given' => 'Grace', 'family' => 'Hopper' ],
			[ 'given' => 'Lucian', 'family' => 'of Samosata' ],
		], $csl['author'] );
	}

	public function testEditorStatementsMapToCslEditor(): void {
		$converter = new StatementToCslConverter(
			$this->makeEntityLookup(),
			$this->makeMapLookup(),
			new CslTypeMapper( $this->makeMapLookup() ),
			'P31'
		);
		$item = $this->makeItem();
		$item->getStatements()->addNewStatement(
			new PropertyValueSnak( new PropertyId( 'P30' ), new EntityIdValue( new ItemId( 'Q10' ) ) )
		);
		$csl = $converter->toCslJson( $item );
		// The editor list uses the same name objects as the authors, in the
		// item's stored statement order.
		$this->assertSame( [ [ 'given' => 'Ada', 'family' => 'Lovelace' ] ], $csl['editor'] );
		$this->assertSame( $csl['author'], $csl['editor'] );
	}

	public function testTypeFollowsSourceClassAndSourceFieldsAreResolved(): void {
		$converter = new StatementToCslConverter(
			$this->makeEntityLookup(),
			$this->makeMapLookup(),
			new CslTypeMapper( $this->makeMapLookup() ),
			'P31'
		);
		$item = new Item();
		$item->setLabel( 'en', 'A quotation from a book' );
		$item->getStatements()->addNewStatement( new PropertyValueSnak( new PropertyId( 'P31' ), new EntityIdValue( new ItemId( 'Q5' ) ) ) );
		// `source` statement (P8) pointing at the book item Q20.
		$item->getStatements()->addNewStatement( new PropertyValueSnak( new PropertyId( 'P8' ), new EntityIdValue( new ItemId( 'Q20' ) ) ) );

		$csl = $converter->toCslJson( $item );

		// Issue #7: CSL type follows the SOURCE class (Q20 -> book).
		$this->assertSame( 'book', $csl['type'] );
		$this->assertSame( 'Scientific Memoirs', $csl['container-title'] );
		$this->assertSame( 'R. & J. E. Taylor', $csl['publisher'] );
		$this->assertSame( '10.1000/notes', $csl['DOI'] );
		// Source-level volume is unmapped in the fake -> omitted, not fatal.
		$this->assertArrayNotHasKey( 'volume', $csl );
	}

	public function testContainerTitleFallsBackToSourceLabelForBooks(): void {
		$converter = new StatementToCslConverter(
			$this->makeEntityLookup(),
			$this->makeMapLookup(),
			new CslTypeMapper( $this->makeMapLookup() ),
			'P31'
		);
		$item = new Item();
		$item->setLabel( 'en', 'Another quotation' );
		$item->getStatements()->addNewStatement( new PropertyValueSnak( new PropertyId( 'P31' ), new EntityIdValue( new ItemId( 'Q5' ) ) ) );
		// Source Q30 is a book WITHOUT `published in` (P21).
		$item->getStatements()->addNewStatement( new PropertyValueSnak( new PropertyId( 'P8' ), new EntityIdValue( new ItemId( 'Q30' ) ) ) );

		$csl = $converter->toCslJson( $item );

		// Label fallback: the source item's label IS the container title.
		$this->assertSame( 'The Old Man and the Sea', $csl['container-title'] );
		$this->assertSame( 'book', $csl['type'] );
	}

	public function testSelfCitedBookOmitsDuplicateContainerAndStripsClassSuffix(): void {
		// Regression (Q1982 report): citing the book ITSELF must not echo the
		// book's own label as a container-title (APA rendered "Title. In
		// Title. Publisher.") and the AddSource class-disambiguation suffix
		// (" (Book)") is not part of the work — it is dropped from the title.
		$converter = new StatementToCslConverter(
			$this->makeEntityLookup(),
			$this->makeMapLookup(),
			new CslTypeMapper( $this->makeMapLookup() ),
			'P31',
			[ 'Q20' ]   // Q20 is the book source class
		);
		$book = $this->makeEntityLookup()->getEntity( new ItemId( 'Q60' ) );
		$this->assertInstanceOf( Item::class, $book );

		$csl = $converter->toCslJson( $book, 'en' );

		$this->assertSame( 'book', $csl['type'] );
		$this->assertSame( 'The Old Man and the Sea', $csl['title'] );
		$this->assertArrayNotHasKey( 'container-title', $csl );
	}

	public function testContainerTitleComesFromPartOfTargetForWebpages(): void {
		// Regression (issue report 2026-08-30): a self-cited webpage rendered
		// "… In Release notes (mediawiki.org)" — the item's OWN label — because
		// the unconditional fallback echoed the source title. The container is
		// the part-of target (the website): "In mediawiki.org".
		$converter = new StatementToCslConverter(
			$this->makeEntityLookup(),
			$this->makeMapLookup(),
			new CslTypeMapper( $this->makeMapLookup() ),
			'P31',
			[ 'Q42' ],   // webpage class is a source class
			'P27'        // `part of` property id
		);
		$webpage = $this->makeEntityLookup()->getEntity( new ItemId( 'Q41' ) );
		$this->assertInstanceOf( Item::class, $webpage );

		$csl = $converter->toCslJson( $webpage );

		$this->assertSame( 'article', $csl['type'] );
		$this->assertSame( 'mediawiki.org', $csl['container-title'] );
	}

	public function testBookExcerptIsAChapterOfItsParentBookWithEditors(): void {
		$converter = new StatementToCslConverter(
			$this->makeEntityLookup(),
			$this->makeMapLookup(),
			new CslTypeMapper( $this->makeMapLookup() ),
			'P31',
			[ 'Q23' ],   // book-excerpt class is a source class
			'P27'        // `part of` property id
		);
		$chapter = $this->makeEntityLookup()->getEntity( new ItemId( 'Q72' ) );
		$this->assertInstanceOf( Item::class, $chapter );

		$csl = $converter->toCslJson( $chapter, 'en' );

		$this->assertSame( 'chapter', $csl['type'] );
		// The container title comes from the parent book's label (the
		// part-of target), in the preferred language.
		$this->assertSame( 'Notes by the Translator', $csl['container-title'] );
		$this->assertSame( [ [ 'given' => 'Ada', 'family' => 'Lovelace' ] ], $csl['editor'] );
		$this->assertSame( '89-195', $csl['page'] );
	}

	public function testMissingContainerTitleIsOmittedForNonBookSources(): void {
		// Regression: a source with no container-title property statement and
		// no part-of target used to echo its own label into the "In …" clause.
		// It must be omitted entirely — no container name, no "In …" clause.
		$converter = new StatementToCslConverter(
			$this->makeEntityLookup(),
			$this->makeMapLookup(),
			new CslTypeMapper( $this->makeMapLookup() ),
			'P31',
			[ 'Q42' ],
			'P27'
		);
		$item = new Item();
		$item->setLabel( 'en', 'Release notes' );
		$item->getStatements()->addNewStatement(
			new PropertyValueSnak( new PropertyId( 'P31' ), new EntityIdValue( new ItemId( 'Q42' ) ) )
		);

		$csl = $converter->toCslJson( $item );

		$this->assertArrayNotHasKey( 'container-title', $csl );
	}

	public function testSourceClassItemCitedDirectlyIsItsOwnSource(): void {
		// Regression (issue #24): a source-class item cited directly must
		// read the source-level fields from ITSELF — publisher / DOI /
		// container must be present, not omitted.
		$converter = new StatementToCslConverter(
			$this->makeEntityLookup(),
			$this->makeMapLookup(),
			new CslTypeMapper( $this->makeMapLookup() ),
			'P31',
			[ 'Q20' ]   // Q20 is the book source class
		);
		$book = $this->makeEntityLookup()->getEntity( new ItemId( 'Q20' ) );
		$this->assertInstanceOf( Item::class, $book );

		$csl = $converter->toCslJson( $book );

		$this->assertSame( 'book', $csl['type'] );
		$this->assertSame( 'Scientific Memoirs', $csl['container-title'] );
		$this->assertSame( 'R. & J. E. Taylor', $csl['publisher'] );
		$this->assertSame( '10.1000/notes', $csl['DOI'] );
	}

	public function testSourceItemWithoutSourceClassesKeepsOldBehaviour(): void {
		// Without the source-class config the converter must NOT self-cite:
		// the source-level fields stay omitted (pre-#24 behaviour).
		$converter = new StatementToCslConverter(
			$this->makeEntityLookup(),
			$this->makeMapLookup(),
			new CslTypeMapper( $this->makeMapLookup() ),
			'P31'
		);
		$book = $this->makeEntityLookup()->getEntity( new ItemId( 'Q20' ) );

		$csl = $converter->toCslJson( $book );

		$this->assertArrayNotHasKey( 'publisher', $csl );
		$this->assertArrayNotHasKey( 'DOI', $csl );
	}

	public function testSourceLanguageBecomesCslLanguage(): void {
		// The AddSource `language` field's statement (P27) surfaces as the
		// CSL top-level `language` field on a self-cited source item.
		$converter = new StatementToCslConverter(
			$this->makeEntityLookup(),
			$this->makeMapLookup(),
			new CslTypeMapper( $this->makeMapLookup() ),
			'P31',
			[ 'Q20' ]
		);
		$book = $this->makeEntityLookup()->getEntity( new ItemId( 'Q20' ) );

		$csl = $converter->toCslJson( $book );

		$this->assertSame( 'fr', $csl['language'] );
	}

	public function testIsSourceClassMatchesConfiguredClasses(): void {
		$converter = new StatementToCslConverter(
			$this->makeEntityLookup(),
			$this->makeMapLookup(),
			new CslTypeMapper( $this->makeMapLookup() ),
			'P31',
			[ 'Q20' ]
		);
		$book = $this->makeEntityLookup()->getEntity( new ItemId( 'Q20' ) );
		$quotation = $this->makeItem();

		$this->assertTrue( $converter->isSourceClass( $book ) );
		$this->assertFalse( $converter->isSourceClass( $quotation ) );
	}

	public function testPageQualifierOnSourceStatementBecomesLocator(): void {
		// v2 (issue #25): a page(s) QUALIFIER on the content item's `source`
		// statement is the quote-level locator → CSL 'page' (overrides the
		// work-level page range read from the source item).
		$converter = new StatementToCslConverter(
			$this->makeEntityLookup(),
			$this->makeMapLookup(),
			new CslTypeMapper( $this->makeMapLookup() ),
			'P31',
			[ 'Q20' ]
		);
		$item = new Item();
		$item->setLabel( 'en', 'A quotation with a page qualifier' );
		$item->getStatements()->addNewStatement( new PropertyValueSnak( new PropertyId( 'P31' ), new EntityIdValue( new ItemId( 'Q5' ) ) ) );
		// Source statement with a page(s) qualifier (P23 → '42–44').
		$statement = new Statement( new PropertyValueSnak( new PropertyId( 'P8' ), new EntityIdValue( new ItemId( 'Q20' ) ) ) );
		$statement->getQualifiers()->addSnak( new PropertyValueSnak( new PropertyId( 'P23' ), new StringValue( '42–44' ) ) );
		$item->getStatements()->addStatement( $statement );

		$csl = $converter->toCslJson( $item );

		$this->assertSame( '42–44', $csl['page'] );
	}

	public function testMissingPageQualifierLeavesNoLocator(): void {
		$converter = new StatementToCslConverter(
			$this->makeEntityLookup(),
			$this->makeMapLookup(),
			new CslTypeMapper( $this->makeMapLookup() ),
			'P31',
			[ 'Q20' ]
		);
		$item = new Item();
		$item->setLabel( 'en', 'A quotation without a page qualifier' );
		$item->getStatements()->addNewStatement( new PropertyValueSnak( new PropertyId( 'P31' ), new EntityIdValue( new ItemId( 'Q5' ) ) ) );
		$item->getStatements()->addNewStatement( new PropertyValueSnak( new PropertyId( 'P8' ), new EntityIdValue( new ItemId( 'Q20' ) ) ) );

		$csl = $converter->toCslJson( $item );

		$this->assertArrayNotHasKey( 'page', $csl );
	}

	public function testPreferredLanguageSelectsLabel(): void {
		// The reader's language must win over the hardcoded fr-first order:
		// Q20 has en "Notes by the Translator" AND fr "Notes de la traductrice".
		$converter = new StatementToCslConverter(
			$this->makeEntityLookup(),
			$this->makeMapLookup(),
			new CslTypeMapper( $this->makeMapLookup() ),
			'P31',
			[ 'Q20' ]
		);
		$book = $this->makeEntityLookup()->getEntity( new ItemId( 'Q20' ) );

		$this->assertSame( 'Notes by the Translator', $converter->toCslJson( $book, 'en' )['title'] );
		$this->assertSame( 'Notes de la traductrice', $converter->toCslJson( $book, 'fr' )['title'] );
		// Null (no language context) keeps the legacy fr-first order.
		$this->assertSame( 'Notes de la traductrice', $converter->toCslJson( $book, null )['title'] );
	}

	public function testPreferredLanguageAppliesToAuthorLabels(): void {
		// Q10 (Ada Lovelace) has only an en label — any preference falls
		// back to the other languages, then any remaining label.
		$converter = new StatementToCslConverter(
			$this->makeEntityLookup(),
			$this->makeMapLookup(),
			new CslTypeMapper( $this->makeMapLookup() ),
			'P31',
			[ 'Q20' ]
		);
		$item = $this->makeItem();  // attributed to Q10

		$csl = $converter->toCslJson( $item, 'eo' );
		$this->assertSame( [ [ 'given' => 'Ada', 'family' => 'Lovelace' ] ], $csl['author'] );
	}

	public function testAuthorNameUsesHarvestedGivenName(): void {
		// Regression: "Lucian of Samosata" + harvested `given name → Lucian`
		// must render "of Samosata, Lucian", not the naive split's
		// "Samosata, L. of." (family derived from the label minus the given
		// prefix).
		$converter = new StatementToCslConverter(
			$this->makeEntityLookup(),
			$this->makeMapLookup(),
			new CslTypeMapper( $this->makeMapLookup() ),
			'P31',
			[ 'Q20' ]
		);
		$item = new Item();
		$item->setLabel( 'en', 'A quotation by Lucian' );
		$item->getStatements()->addNewStatement( new PropertyValueSnak( new PropertyId( 'P31' ), new EntityIdValue( new ItemId( 'Q5' ) ) ) );
		$item->getStatements()->addNewStatement( new PropertyValueSnak( new PropertyId( 'P6' ), new EntityIdValue( new ItemId( 'Q11' ) ) ) );

		$csl = $converter->toCslJson( $item, 'en' );
		$this->assertSame( [ [ 'given' => 'Lucian', 'family' => 'of Samosata' ] ], $csl['author'] );
	}

	public function testAuthorNamePrefersHarvestedFamilyStatement(): void {
		// Both given + family harvested → used as-is (Q12 Grace Hopper).
		$converter = new StatementToCslConverter(
			$this->makeEntityLookup(),
			$this->makeMapLookup(),
			new CslTypeMapper( $this->makeMapLookup() ),
			'P31',
			[ 'Q20' ]
		);
		$item = new Item();
		$item->setLabel( 'en', 'A quotation by Grace' );
		$item->getStatements()->addNewStatement( new PropertyValueSnak( new PropertyId( 'P31' ), new EntityIdValue( new ItemId( 'Q5' ) ) ) );
		$item->getStatements()->addNewStatement( new PropertyValueSnak( new PropertyId( 'P6' ), new EntityIdValue( new ItemId( 'Q12' ) ) ) );

		$csl = $converter->toCslJson( $item, 'en' );
		$this->assertSame( [ [ 'given' => 'Grace', 'family' => 'Hopper' ] ], $csl['author'] );
	}

	public function testAuthorWithoutStatementsKeepsLegacySplit(): void {
		// Q10 (Ada Lovelace) has no given/family statements → legacy split.
		$csl = $converter = ( new StatementToCslConverter(
			$this->makeEntityLookup(),
			$this->makeMapLookup(),
			new CslTypeMapper( $this->makeMapLookup() ),
			'P31',
			[ 'Q20' ]
		) )->toCslJson( $this->makeItem(), 'en' );
		$this->assertSame( [ [ 'given' => 'Ada', 'family' => 'Lovelace' ] ], $converter['author'] );
	}

	public function testSingleWordStringAuthorRendersFamilyOnly(): void {
		// A single-word STRING author must render (citeproc-php drops CSL
		// literal names, so the family-only form is the rendering-correct
		// fallback — a literal would have produced an empty author).
		$converter = new StatementToCslConverter(
			$this->makeEntityLookup(),
			$this->makeMapLookup(),
			new CslTypeMapper( $this->makeMapLookup() ),
			'P31'
		);
		$item = new Item();
		$item->setLabel( 'en', 'A quotation with a single-word string author' );
		$item->getStatements()->addNewStatement( new PropertyValueSnak( new PropertyId( 'P31' ), new EntityIdValue( new ItemId( 'Q5' ) ) ) );
		$item->getStatements()->addNewStatement( new PropertyValueSnak( new PropertyId( 'P6' ), new StringValue( 'Wikimedia' ) ) );

		$csl = $converter->toCslJson( $item, 'en' );
		$this->assertSame( [ [ 'family' => 'Wikimedia' ] ], $csl['author'] );
	}

	public function testCollectiveAuthorRendersLiteralName(): void {
		// Regression ("Foundation, W."): a collective author item (Wikimedia
		// Foundation, classified `instance of` organization — NOT a person)
		// must render as a family-only name, which APA renders verbatim.
		// (The CSL `literal` field is dropped by the in-process citeproc-php
		// processor, so the family form is the rendering-correct one.)
		$converter = new StatementToCslConverter(
			$this->makeEntityLookup(),
			$this->makeMapLookup(),
			new CslTypeMapper( $this->makeMapLookup() ),
			'P31',
			[ 'Q20' ],
			null,
			'Q100' // the person class id
		);
		$item = new Item();
		$item->setLabel( 'en', 'A quotation by the Foundation' );
		$item->getStatements()->addNewStatement( new PropertyValueSnak( new PropertyId( 'P31' ), new EntityIdValue( new ItemId( 'Q5' ) ) ) );
		$item->getStatements()->addNewStatement( new PropertyValueSnak( new PropertyId( 'P6' ), new EntityIdValue( new ItemId( 'Q50' ) ) ) );

		$csl = $converter->toCslJson( $item, 'en' );
		$this->assertSame( [ [ 'family' => 'Wikimedia Foundation' ] ], $csl['author'] );
	}

	public function testUnconfiguredPersonClassKeepsLegacyCollectiveTreatment(): void {
		// No person class configured → the collective keeps the legacy
		// person-name split (backwards compat for instances without config).
		$converter = new StatementToCslConverter(
			$this->makeEntityLookup(),
			$this->makeMapLookup(),
			new CslTypeMapper( $this->makeMapLookup() ),
			'P31',
			[ 'Q20' ]
		);
		$item = new Item();
		$item->setLabel( 'en', 'A quotation by the Foundation' );
		$item->getStatements()->addNewStatement( new PropertyValueSnak( new PropertyId( 'P31' ), new EntityIdValue( new ItemId( 'Q5' ) ) ) );
		$item->getStatements()->addNewStatement( new PropertyValueSnak( new PropertyId( 'P6' ), new EntityIdValue( new ItemId( 'Q50' ) ) ) );

		$csl = $converter->toCslJson( $item, 'en' );
		$this->assertSame( [ [ 'given' => 'Wikimedia', 'family' => 'Foundation' ] ], $csl['author'] );
	}

	public function testUnclassifiedAuthorKeepsLegacySplitWithPersonClass(): void {
		// Q10 (Ada Lovelace) has NO class statements: even with the person
		// class configured there is no signal it is NOT a person → the
		// legacy split is kept (never invent a collective).
		$converter = new StatementToCslConverter(
			$this->makeEntityLookup(),
			$this->makeMapLookup(),
			new CslTypeMapper( $this->makeMapLookup() ),
			'P31',
			[ 'Q20' ],
			null,
			'Q100'
		);
		$csl = $converter->toCslJson( $this->makeItem(), 'en' );
		$this->assertSame( [ [ 'given' => 'Ada', 'family' => 'Lovelace' ] ], $csl['author'] );
	}

	public function testPersonClassMemberKeepsPersonTreatment(): void {
		// Q12 (Grace Hopper) IS classified as a person → person treatment
		// even with the collective check active.
		$converter = new StatementToCslConverter(
			$this->makeEntityLookup(),
			$this->makeMapLookup(),
			new CslTypeMapper( $this->makeMapLookup() ),
			'P31',
			[ 'Q20' ],
			null,
			'Q100'
		);
		$item = new Item();
		$item->setLabel( 'en', 'A quotation by Grace' );
		$item->getStatements()->addNewStatement( new PropertyValueSnak( new PropertyId( 'P31' ), new EntityIdValue( new ItemId( 'Q5' ) ) ) );
		$item->getStatements()->addNewStatement( new PropertyValueSnak( new PropertyId( 'P6' ), new EntityIdValue( new ItemId( 'Q12' ) ) ) );

		$csl = $converter->toCslJson( $item, 'en' );
		$this->assertSame( [ [ 'given' => 'Grace', 'family' => 'Hopper' ] ], $csl['author'] );
	}

	public function testSourceUrlAndLastEditionYearComeFromTheSource(): void {
		// A source-class item cited directly reads its URL (`URL` property)
		// and its LAST edition year (latest `date`) from itself.
		$converter = new StatementToCslConverter(
			$this->makeEntityLookup(),
			$this->makeMapLookup(),
			new CslTypeMapper( $this->makeMapLookup() ),
			'P31',
			[ 'Q20' ]
		);
		$item = new Item();
		$item->setLabel( 'en', 'A web page source' );
		$item->getStatements()->addNewStatement( new PropertyValueSnak( new PropertyId( 'P31' ), new EntityIdValue( new ItemId( 'Q20' ) ) ) );
		$item->getStatements()->addNewStatement( new PropertyValueSnak( new PropertyId( 'P29' ), new StringValue( 'https://example.org/page' ) ) );
		$item->getStatements()->addNewStatement( new PropertyValueSnak( new PropertyId( 'P28' ), new TimeValue( '+2013-01-01T00:00:00Z', 0, 0, 0, 9, 'http://www.wikidata.org/entity/Q1985727' ) ) );
		$item->getStatements()->addNewStatement( new PropertyValueSnak( new PropertyId( 'P28' ), new TimeValue( '+2020-01-01T00:00:00Z', 0, 0, 0, 9, 'http://www.wikidata.org/entity/Q1985727' ) ) );

		$csl = $converter->toCslJson( $item );

		$this->assertSame( 'https://example.org/page', $csl['URL'] );
		$this->assertSame( [ 'date-parts' => [ [ 2020 ] ] ], $csl['issued'] );
	}

	public function testContentSourceUrlWinsOverSourceUrlProperty(): void {
		// The content item's own `source URL` (the specific page quoted) is
		// kept; the source item's `URL` property only fills a gap.
		$converter = new StatementToCslConverter(
			$this->makeEntityLookup(),
			$this->makeMapLookup(),
			new CslTypeMapper( $this->makeMapLookup() ),
			'P31',
			[ 'Q20' ]
		);
		$item = new Item();
		$item->setLabel( 'en', 'A quotation with a provenance URL' );
		$item->getStatements()->addNewStatement( new PropertyValueSnak( new PropertyId( 'P31' ), new EntityIdValue( new ItemId( 'Q5' ) ) ) );
		$item->getStatements()->addNewStatement( new PropertyValueSnak( new PropertyId( 'P7' ), new StringValue( 'https://example.org/quote-page' ) ) );
		$item->getStatements()->addNewStatement( new PropertyValueSnak( new PropertyId( 'P8' ), new EntityIdValue( new ItemId( 'Q20' ) ) ) );

		$csl = $converter->toCslJson( $item );

		$this->assertSame( 'https://example.org/quote-page', $csl['URL'] );
	}

	public function testBookPagesBecomeNumberOfPagesNotPageLocator(): void {
		// Regression (Q5206): a book's `page(s)` ("xvii, 519") is its total
		// pagination, not a page range — CSL `number-of-pages`, never `page`
		// (APA rendered it as "(p. xvii, 519)").
		$converter = new StatementToCslConverter(
			$this->makeEntityLookup(),
			$this->makeMapLookup(),
			new CslTypeMapper( $this->makeMapLookup() ),
			'P31',
			[ 'Q20', 'Q21' ]
		);
		$book = $this->makeEntityLookup()->getEntity( new ItemId( 'Q70' ) );
		$this->assertInstanceOf( Item::class, $book );
		$csl = $converter->toCslJson( $book );
		$this->assertSame( 'book', $csl['type'] );
		$this->assertSame( 'xvii, 519', $csl['number-of-pages'] );
		$this->assertArrayNotHasKey( 'page', $csl );
	}

	public function testJournalPageRangeStaysCslPage(): void {
		// Serial types keep `page` as the page range / locator.
		$converter = new StatementToCslConverter(
			$this->makeEntityLookup(),
			$this->makeMapLookup(),
			new CslTypeMapper( $this->makeMapLookup() ),
			'P31',
			[ 'Q20', 'Q21' ]
		);
		$article = $this->makeEntityLookup()->getEntity( new ItemId( 'Q71' ) );
		$this->assertInstanceOf( Item::class, $article );
		$csl = $converter->toCslJson( $article );
		$this->assertSame( 'article-journal', $csl['type'] );
		$this->assertSame( '42–50', $csl['page'] );
		$this->assertArrayNotHasKey( 'number-of-pages', $csl );
	}
}
