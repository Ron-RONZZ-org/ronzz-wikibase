<?php

declare( strict_types = 1 );

namespace Tests\Unit;

use DataValues\MonolingualTextValue;
use DataValues\StringValue;
use DataValues\TimeValue;
use LibreScienceTools\LibreScienceToolsConfig;
use LibreScienceTools\Flow\SourceFieldMap;
use LibreScienceTools\Flow\SourceFlowService;
use PHPUnit\Framework\TestCase;
use Wikibase\DataModel\Entity\EntityId;
use Wikibase\DataModel\Entity\EntityIdValue;
use Wikibase\DataModel\Entity\Item;
use Wikibase\DataModel\Entity\ItemId;
use Wikibase\DataModel\Services\Lookup\EntityLookup;
use Wikibase\DataModel\Entity\PropertyId;
use Wikibase\DataModel\Snak\PropertyValueSnak;

/**
 * Unit tests for the entity-mode AddSource pipeline (SourceFlowService).
 *
 * @license GPL-2.0-or-later
 */
class SourceFlowServiceTest extends TestCase {

	private const CONFIG = [
		'instanceOf' => 'P1',
		'classIds' => [ 'quotation' => 'Q2', 'code' => 'Q3', 'math' => 'Q4' ],
		'payloadProperties' => [ 'quotation' => 'P2', 'code' => 'P3', 'math' => 'P4' ],
		'programmingLanguage' => 'P5',
		'fallbackLanguages' => [ 'en' ],
		'sourceClasses' => [
			'book' => 'Q8', 'scholarlyArticle' => 'Q9', 'website' => 'Q10',
			'song' => 'Q11', 'film' => 'Q12', 'video' => 'Q13',
			'youtubeChannel' => 'Q18', 'youtubeVideo' => 'Q19',
			'webpage' => 'Q20', 'bookExcerpt' => 'Q21',
			'legislation' => 'Q31', 'law' => 'Q30',
		],
		'sourceParents' => [ 'bookExcerpt' => 'book', 'youtubeVideo' => 'youtubeChannel', 'webpage' => 'website', 'law' => 'legislation' ],
		'sourceProperties' => [
			'partOf' => 'P45', 'duration' => 'P46', 'url' => 'P49',
			'youtubeChannelId' => 'P47', 'youtubeVideoId' => 'P48',
			'chapters' => 'P50', 'accessUrl' => 'P57',
			'court' => 'P60', 'territorialJurisdictionOsm' => 'P61',
			'territorialJurisdictionLabel' => 'P62', 'caseNumber' => 'P63',
			'patentNumber' => 'P64', 'reportNumber' => 'P65', 'legislationNumber' => 'P66',
			'international' => 'P67',
			'language' => 'P68',
			'referenceCode' => 'P69',
			'tableOfContents' => 'P71',
			'abstract' => 'P72',
			'contentSource' => 'P73',
			'editors' => 'P74',
		],
		'translation' => 'P70',
		'provenance' => [ 'attributedTo' => 'P6', 'date' => 'P8' ],
		'citationMetadata' => [
			'publisher' => 'P54', 'journal' => 'P55', 'pages' => 'P24',
			'volume' => 'P25', 'issue' => 'P26',
		],
		'externalIds' => [ 'wikidata' => 'P12', 'isbn' => 'P17', 'doi' => 'P16', 'openalex' => 'P18', 'pubmed' => 'P19' ],
		'agentClasses' => [ 'person' => 'Q6', 'organization' => 'Q7' ],
	];

	private function makeConfig(): LibreScienceToolsConfig {
		return new LibreScienceToolsConfig( self::CONFIG );
	}

	private function makeLookup(): EntityLookup {
		return new class implements EntityLookup {
			public function getEntity( EntityId $entityId ) {
				$id = $entityId->getSerialization();
				$item = new Item( new ItemId( $id ) );
				$add = static function ( string $prop, $value ) use ( $item ): void {
					$item->getStatements()->addNewStatement( new PropertyValueSnak( new PropertyId( $prop ), $value ) );
				};
				switch ( $id ) {
					case 'Q42':
						$item->setLabel( 'en', 'Example Site' );
						$add( 'P1', new EntityIdValue( new ItemId( 'Q10' ) ) ); // website
						return $item;
					case 'Q6':
						$item->setLabel( 'en', 'Ada Lovelace' );
						$add( 'P1', new EntityIdValue( new ItemId( 'Q6' ) ) ); // person
						return $item;
					case 'Q61':
						$item->setLabel( 'en', 'Grace Hopper' );
						$add( 'P1', new EntityIdValue( new ItemId( 'Q6' ) ) ); // person
						return $item;
					case 'Q8':
						$item->setLabel( 'en', 'The Hobbit' );
						$add( 'P1', new EntityIdValue( new ItemId( 'Q8' ) ) ); // book
						$add( 'P8', new TimeValue( '+1937-00-00T00:00:00Z', 0, 0, 0, 9, 'http://www.wikidata.org/entity/Q1985727' ) );
						$add( 'P6', new EntityIdValue( new ItemId( 'Q6' ) ) );
						return $item;
					case 'Q50':
						// A legislation item: class Q31, language fr.
						$item->setLabel( 'fr', 'Constitution' );
						$add( 'P1', new EntityIdValue( new ItemId( 'Q31' ) ) );
						$add( 'P68', new StringValue( 'fr' ) );
						return $item;
					default:
						return null;
				}
			}

			public function hasEntity( EntityId $entityId ) {
				return in_array( $entityId->getSerialization(), [ 'Q42', 'Q6', 'Q8' ], true );
			}
		};
	}

	private function makeService(): SourceFlowService {
		$classLabels = [
			'book' => 'Book', 'scholarlyArticle' => 'Scholarly article', 'website' => 'Website',
			'webpage' => 'Web page', 'song' => 'Song', 'film' => 'Film', 'video' => 'Video',
			'youtubeChannel' => 'YouTube channel', 'youtubeVideo' => 'YouTube video',
			'bookExcerpt' => 'Book excerpt',
			'text' => 'Text', 'legalCase' => 'Legal case', 'treaty' => 'Treaty',
			'legislation' => 'Legislation', 'bill' => 'Bill',
		];
		$message = static function ( string $key, array $params ) use ( $classLabels ): string {
			if ( str_starts_with( $key, 'libresciencetools-source-class-' ) ) {
				$formKey = substr( $key, strlen( 'libresciencetools-source-class-' ) );
				return $classLabels[$formKey] ?? $key;
			}
			if ( $key === 'libresciencetools-source-bookexcerpt-desc' ) {
				return implode( ' ', $params );
			}
			if ( str_ends_with( $key, '-desc-pages' ) || str_ends_with( $key, '-desc-volume' ) ) {
				return $params[0] ?? $key;
			}
			return $key;
		};
		return new SourceFlowService( $this->makeConfig(), $this->makeLookup(), $message );
	}

	// ------------------------------------------------------------- classic page

	public function testEverySourceClassGetsAClassicPage(): void {
		if ( !defined( 'NS_SOURCE' ) ) {
			define( 'NS_SOURCE', 2012 );
		}
		$service = $this->makeService();
		// book-excerpt is a part of a book, yet it gets its own Source: page
		// so the excerpt can be mentioned in prose with the author-year marker.
		$excerpt = $service->pageSpecFor( 'book-excerpt' );
		$this->assertNotNull( $excerpt );
		$this->assertSame( 'BookExcerpt', $excerpt->template );
		$this->assertSame( 2012, $excerpt->namespace );

		$classFields = ( new \ReflectionClass( SourceFieldMap::class ) )->getConstant( 'CLASS_FIELDS' );
		foreach ( array_keys( $classFields ) as $classKey ) {
			$this->assertNotNull(
				$service->pageSpecFor( $classKey ),
				$classKey . ' has no Source: page template'
			);
		}
	}

	// ------------------------------------------------------------- validation

	public function testAbstractIsAStatementAndBookSummaryStaysPageProse(): void {
		$service = $this->makeService();
		$scholarly = [ 'title' => 'A Paper', 'authors' => 'Q6', 'abstract' => 'The abstract.' ];
		$this->assertNull( $service->prepare( 'scholarly-article', $scholarly, true ) );
		$book = [ 'title' => 'A Book', 'authors' => 'Q6', 'bookSummary' => 'The summary.' ];
		$this->assertNull( $service->prepare( 'book', $book, true ) );

		// The abstract is a monolingual-text statement — one claim per
		// language, in the source language when given as a flat string.
		$item = $service->buildItem( 'scholarly-article', $scholarly );
		$abstractProp = new PropertyId( 'P72' );
		$statements = iterator_to_array( $item->getStatements()->getByPropertyId( $abstractProp ) );
		$this->assertCount( 1, $statements );
		$value = $statements[0]->getMainSnak()->getDataValue();
		$this->assertInstanceOf( MonolingualTextValue::class, $value );
		$this->assertSame( 'en', $value->getLanguageCode() );
		$this->assertSame( 'The abstract.', $value->getText() );

		// bookSummary is still page prose: no statement for it (the book
		// class does not expose abstract either).
		$bookSpecs = $service->statementSpecs( 'book', $book );
		$this->assertArrayNotHasKey( 'P72', $bookSpecs );
	}

	public function testAbstractShorthandUsesTheSourceLanguage(): void {
		$service = $this->makeService();
		$record = [
			'title' => 'Un article',
			'authors' => 'Q6',
			'language' => 'fr',
			'abstract' => 'Le résumé.',
		];
		$this->assertNull( $service->prepare( 'scholarly-article', $record, true ) );
		$this->assertSame( [ [ 'language' => 'fr', 'text' => 'Le résumé.', 'provenance' => '' ] ], $record['abstract'] );
	}

	public function testAbstractAcceptsMultipleLanguagesAndRejectsDuplicates(): void {
		$service = $this->makeService();
		$record = [
			'title' => 'A Paper',
			'authors' => 'Q6',
			'abstract' => [
				[ 'language' => 'en', 'text' => 'The abstract.' ],
				[ 'language' => 'fr', 'text' => 'Le résumé.' ],
			],
		];
		$this->assertNull( $service->prepare( 'scholarly-article', $record, true ) );

		$item = $service->buildItem( 'scholarly-article', $record );
		$this->assertCount(
			2,
			iterator_to_array( $item->getStatements()->getByPropertyId( new PropertyId( 'P72' ) ) )
		);

		$duplicate = [
			'title' => 'A Paper',
			'authors' => 'Q6',
			'abstract' => [
				[ 'language' => 'en', 'text' => 'One.' ],
				[ 'language' => 'EN', 'text' => 'Two.' ],
			],
		];
		$error = $service->prepare( 'scholarly-article', $duplicate, true );
		$this->assertIsString( $error );
		$this->assertStringContainsString( 'duplicate abstract language', $error );
	}

	public function testAbstractUpdateReplacesOnlyTheListedLanguage(): void {
		$service = $this->makeService();
		$created = [
			'title' => 'A Paper',
			'authors' => 'Q6',
			'abstract' => [
				[ 'language' => 'en', 'text' => 'The abstract.' ],
				[ 'language' => 'fr', 'text' => 'Le résumé.' ],
			],
		];
		$this->assertNull( $service->prepare( 'scholarly-article', $created, true ) );
		$item = $service->buildItem( 'scholarly-article', $created );
		$item->setId( new ItemId( 'Q100' ) );

		// Update only the English row: French must survive, a blank text
		// clears its language.
		$update = [ 'abstract' => [ [ 'language' => 'en', 'text' => 'New abstract.' ] ] ];
		$this->assertNull( $service->prepare( 'scholarly-article', $update, false ) );
		$service->applyUpdate( 'scholarly-article', $item, $update );

		$rows = \LibreScienceTools\Spec\AbstractValue::rowsFromItem( $item, 'P72', 'P73' );
		$byLanguage = [];
		foreach ( $rows as $row ) {
			$byLanguage[$row['language']] = $row['text'];
		}
		$this->assertSame( 'New abstract.', $byLanguage['en'] );
		$this->assertSame( 'Le résumé.', $byLanguage['fr'] );

		$clear = [ 'abstract' => [ [ 'language' => 'fr', 'text' => '' ] ] ];
		$this->assertNull( $service->prepare( 'scholarly-article', $clear, false ) );
		$service->applyUpdate( 'scholarly-article', $item, $clear );
		$rows = \LibreScienceTools\Spec\AbstractValue::rowsFromItem( $item, 'P72', 'P73' );
		$this->assertSame( [ 'en' ], array_column( $rows, 'language' ) );
	}

	public function testAbstractEmptyListClearsEveryLanguage(): void {
		$service = $this->makeService();
		$created = [
			'title' => 'A Paper',
			'authors' => 'Q6',
			'abstract' => [
				[ 'language' => 'en', 'text' => 'The abstract.' ],
				[ 'language' => 'fr', 'text' => 'Le résumé.' ],
			],
		];
		$this->assertNull( $service->prepare( 'scholarly-article', $created, true ) );
		$item = $service->buildItem( 'scholarly-article', $created );
		$item->setId( new ItemId( 'Q100' ) );

		$clearAll = [ 'abstract' => [] ];
		$this->assertNull( $service->prepare( 'scholarly-article', $clearAll, false ) );
		$service->applyUpdate( 'scholarly-article', $item, $clearAll );

		$this->assertSame(
			[],
			\LibreScienceTools\Spec\AbstractValue::rowsFromItem( $item, 'P72', 'P73' )
		);
	}

	public function testAbstractCarriesTheContentSourceQualifier(): void {
		$service = $this->makeService();
		$record = [
			'title' => 'A Paper',
			'authors' => 'Q6',
			'abstract' => [ [ 'language' => 'en', 'text' => 'Fetched.', 'provenance' => 'openalex' ] ],
		];
		$this->assertNull( $service->prepare( 'scholarly-article', $record, true ) );
		$item = $service->buildItem( 'scholarly-article', $record );
		$statement = iterator_to_array(
			$item->getStatements()->getByPropertyId( new PropertyId( 'P72' ) )
		)[0];
		$qualifiers = iterator_to_array( $statement->getQualifiers() );
		$this->assertCount( 1, $qualifiers );
		$this->assertSame( 'P73', $qualifiers[0]->getPropertyId()->getSerialization() );
		$this->assertSame( 'openalex', $qualifiers[0]->getDataValue()->getValue() );
	}

	public function testAbstractRowKindDetailIsComposed(): void {
		$service = $this->makeService();
		$record = [
			'title' => 'A Paper',
			'authors' => 'Q6',
			'abstract' => [ [
				'language' => 'en',
				'text' => 'From a page.',
				'provenanceKind' => 'url',
				'provenanceDetail' => 'https://example.org/paper',
			] ],
		];
		$this->assertNull( $service->prepare( 'scholarly-article', $record, true ) );
		$this->assertSame(
			'https://example.org/paper',
			$record['abstract'][0]['provenance']
		);
		$item = $service->buildItem( 'scholarly-article', $record );
		$statement = iterator_to_array(
			$item->getStatements()->getByPropertyId( new PropertyId( 'P72' ) )
		)[0];
		$qualifier = iterator_to_array( $statement->getQualifiers() )[0];
		$this->assertSame( 'https://example.org/paper', $qualifier->getDataValue()->getValue() );
	}

	public function testAbstractUpdateBlankProvenanceRemovesTheQualifier(): void {
		$service = $this->makeService();
		$created = [
			'title' => 'A Paper',
			'authors' => 'Q6',
			'abstract' => [ [ 'language' => 'en', 'text' => 'Fetched.', 'provenance' => 'openalex' ] ],
		];
		$this->assertNull( $service->prepare( 'scholarly-article', $created, true ) );
		$item = $service->buildItem( 'scholarly-article', $created );
		$item->setId( new ItemId( 'Q100' ) );

		$update = [ 'abstract' => [ [ 'language' => 'en', 'text' => 'Fetched.', 'provenance' => '' ] ] ];
		$this->assertNull( $service->prepare( 'scholarly-article', $update, false ) );
		$service->applyUpdate( 'scholarly-article', $item, $update );
		$statement = iterator_to_array(
			$item->getStatements()->getByPropertyId( new PropertyId( 'P72' ) )
		)[0];
		$this->assertCount( 0, iterator_to_array( $statement->getQualifiers() ) );
	}

	public function testKeywordsProvenanceIsAcceptedAndValidated(): void {
		$service = $this->makeService();
		$record = [
			'title' => 'A Paper',
			'authors' => 'Q6',
			'keywords' => 'alpha, beta',
			'keywordsProvenance' => 'openalex',
		];
		$this->assertNull( $service->prepare( 'scholarly-article', $record, true ) );
		// keywords is page prose, not a statement.
		$this->assertArrayNotHasKey( 'P72', $service->statementSpecs( 'scholarly-article', $record ) );
		$bad = [
			'title' => 'A Paper',
			'authors' => 'Q6',
			'keywords' => 'alpha',
			'keywordsProvenance' => "bad\nprovenance",
		];
		$error = $service->prepare( 'scholarly-article', $bad, true );
		$this->assertIsString( $error );
		$this->assertStringContainsString( 'keywordsProvenance', $error );
	}

	public function testEditorsAreWrittenOneStatementPerEditor(): void {
		$service = $this->makeService();
		$record = [ 'title' => 'A Book', 'editors' => 'Q6, Q61' ];
		$this->assertNull( $service->prepare( 'book', $record, true ) );
		$item = $service->buildItem( 'book', $record );
		$statements = iterator_to_array(
			$item->getStatements()->getByPropertyId( new PropertyId( 'P74' ) )
		);
		$this->assertCount( 2, $statements );
		$value = $statements[0]->getMainSnak()->getDataValue();
		$this->assertInstanceOf( EntityIdValue::class, $value );
		$this->assertSame( 'Q6', $value->getEntityId()->getSerialization() );
		$this->assertSame(
			'Q61',
			$statements[1]->getMainSnak()->getDataValue()->getEntityId()->getSerialization()
		);
	}

	public function testEditorsRejectNonAgentItemsAndAreOptional(): void {
		$service = $this->makeService();
		// Blank editors are fine (the field is optional).
		$record = [ 'title' => 'A Book' ];
		$this->assertNull( $service->prepare( 'book', $record, true ) );
		// Q8 is a book item, not an agent-class item.
		$bad = [ 'title' => 'A Book', 'editors' => 'Q8' ];
		$error = $service->prepare( 'book', $bad, true );
		$this->assertIsString( $error );
		$this->assertStringContainsString( 'editor "Q8" is not an agent-class item', $error );
	}

	public function testEditorsExposureIsBookAndBookExcerptOnly(): void {
		$this->assertTrue( SourceFieldMap::acceptsField( 'book', 'editors' ) );
		$this->assertTrue( SourceFieldMap::acceptsField( 'book-excerpt', 'editors' ) );
		$this->assertFalse( SourceFieldMap::acceptsField( 'scholarly-article', 'editors' ) );
	}

	public function testAbstractIsExposedOnTheNewClasses(): void {
		foreach ( [ 'scholarly-article', 'conference-paper', 'book-excerpt' ] as $classKey ) {
			$this->assertTrue(
				SourceFieldMap::acceptsField( $classKey, 'abstract' ),
				"{$classKey} should expose abstract"
			);
		}
		$this->assertFalse( SourceFieldMap::acceptsField( 'song', 'abstract' ) );
	}

	public function testWebpageRequiresParentButNotAuthors(): void {
		$service = $this->makeService();
		// Title + parent only: authors are OPTIONAL on create (a text of
		// unknown authorship is legitimate). The parent error fires.
		$record = [ 'title' => 'A Page', 'url' => 'https://example.org/page' ];
		$error = $service->prepare( 'webpage', $record, true );
		$this->assertIsString( $error );
		$this->assertStringContainsString( 'requires parent', $error );
	}

	public function testAuthorsAreOptionalOnCreate(): void {
		$service = $this->makeService();
		$record = [ 'title' => 'The Hobbit' ];
		$this->assertNull( $service->prepare( 'book', $record, true ) );
	}

	public function testWebpageAcceptsAuthorsAndValidWebsiteParent(): void {
		$service = $this->makeService();
		$record = [ 'title' => 'A Page', 'authors' => 'Q6', 'url' => 'https://example.org/page', 'parent' => 'Q42' ];

		$this->assertNull( $service->prepare( 'webpage', $record, true ) );
		$this->assertSame( 'A Page (Web page)', $service->labelFor( 'webpage', $record ) );
	}

	public function testWebpageRejectsParentOfWrongClass(): void {
		$service = $this->makeService();
		$record = [ 'title' => 'A Page', 'authors' => 'Q6', 'parent' => 'Q6' ]; // Q6 is a person

		$error = $service->prepare( 'webpage', $record, true );
		$this->assertIsString( $error );
		$this->assertStringContainsString( 'is not an item of class Website', $error );
	}

	public function testRejectsFieldTheClassDoesNotExpose(): void {
		$service = $this->makeService();
		$record = [ 'title' => 'The Hobbit', 'authors' => 'Q6', 'isbn' => '9780547928227', 'journal' => 'Q8' ];

		$error = $service->prepare( 'book', $record, true );
		$this->assertIsString( $error );
		$this->assertStringContainsString( 'does not expose the field(s) journal', $error );
	}

	public function testRejectsUnknownClassAndBadDuration(): void {
		$service = $this->makeService();
		$empty = [];
		$this->assertIsString( $service->prepare( 'unicorn', $empty, true ) );

		$record = [ 'title' => 'A Song', 'authors' => 'Q6', 'duration' => 'not-a-duration' ];
		$this->assertIsString( $service->prepare( 'song', $record, true ) );
	}

	public function testBookExcerptFillsYearAndAuthorsFromParentBook(): void {
		$service = $this->makeService();
		$record = [ 'title' => 'Chapter 5', 'pages' => '100-120', 'volume' => '2', 'parent' => 'Q8' ];

		$this->assertNull( $service->prepare( 'book-excerpt', $record, true ) );
		$this->assertSame( '1937', $record['year'] );
		$this->assertSame( 'Q6', $record['authors'] );
		$this->assertNotEmpty( $record['description'] );
	}

	public function testTitleRequiredOnCreateOnly(): void {
		$service = $this->makeService();
		$record = [ 'authors' => 'Q6' ];
		$this->assertSame( SourceFlowService::ERROR_TITLE_REQUIRED, $service->prepare( 'book', $record, true ) );
		// Update with no title is fine (no-clobber).
		$this->assertNull( $service->prepare( 'book', $record, false ) );
	}

	// ------------------------------------------------------------- building

	public function testTableOfContentsIsAcceptedAndWrittenAsAStringStatement(): void {
		$service = $this->makeService();
		$record = [
			'title' => 'A Book',
			'authors' => 'Q6',
			'tableOfContents' => "Chapter 1 .... 1\nChapter 2 .... 15",
		];
		$this->assertNull( $service->prepare( 'book', $record, true ) );
		$specs = $service->statementSpecs( 'book', $record );
		$this->assertArrayHasKey( 'P71', $specs );
		$this->assertInstanceOf( StringValue::class, $specs['P71'] );
		$this->assertSame( "Chapter 1 .... 1\\nChapter 2 .... 15", $specs['P71']->getValue() );
		$this->assertSame(
			"Chapter 1 .... 1\nChapter 2 .... 15",
			\LibreScienceTools\Content\PayloadCodec::decode( $specs['P71']->getValue() )
		);

		// Not exposed for short/structured classes.
		$website = [ 'title' => 'A Site', 'url' => 'https://example.org/', 'tableOfContents' => 'x' ];
		$this->assertStringContainsString( 'does not expose', (string)$service->prepare( 'website', $website, true ) );

		// A blank field writes nothing (management/clearing follows the
		// shared no-clobber + snapshot contract).
		$blank = [ 'title' => 'A Book', 'authors' => 'Q6', 'tableOfContents' => '' ];
		$this->assertArrayNotHasKey( 'P71', $service->statementSpecs( 'book', $blank ) );
	}

	public function testStatementSpecsForBook(): void {
		$service = $this->makeService();
		$record = [
			'title' => 'The Hobbit', 'authors' => 'Q6', 'publisher' => 'Q42',
			'pages' => '1-300', 'year' => '1937', 'isbn' => '9780547928227',
		];

		$specs = $service->statementSpecs( 'book', $record );

		$this->assertArrayHasKey( 'P6', $specs );
		$this->assertSame( [ 'Q6' ], array_map(
			static fn ( $v ) => $v->getEntityId()->getSerialization(),
			$specs['P6']
		) );
		$this->assertSame( 'Q42', $specs['P54']->getEntityId()->getSerialization() );
		$this->assertSame( '+1937-00-00T00:00:00Z', $specs['P8']->getTime() );
		$this->assertInstanceOf( StringValue::class, $specs['P24'] );
		$this->assertInstanceOf( StringValue::class, $specs['P17'] );
	}

	public function testStatementSpecsForLegalCase(): void {
		$service = $this->makeService();
		$record = [
			'title' => 'Roe v. Wade',
			'court' => 'Q42',
			'territorialJurisdiction' => 'relation/12345',
			'territorialJurisdictionLabel' => 'United States',
			'caseNumber' => '410 U.S. 113',
			'year' => '1973',
		];

		$specs = $service->statementSpecs( 'legal-case', $record );

		$this->assertSame( 'Q42', $specs['P60']->getEntityId()->getSerialization() );
		// Multi-value: one external-id statement per jurisdiction.
		$this->assertSame(
			[ 'relation/12345' ],
			array_map( static fn ( $v ) => $v->getValue(), $specs['P61'] )
		);
		// The parallel label map is JSON (id => display name); the legacy
		// plain label attaches to the single id.
		$this->assertSame(
			[ 'relation/12345' => 'United States' ],
			json_decode( $specs['P62']->getValue(), true )
		);
		$this->assertSame( '410 U.S. 113', $specs['P63']->getValue() );
		$this->assertSame( '+1973-00-00T00:00:00Z', $specs['P8']->getTime() );
	}

	public function testMultiJurisdictionWritesOneStatementPerIdAndPrunesLabels(): void {
		$service = $this->makeService();
		$record = [
			'title' => 'A Treaty',
			'territorialJurisdiction' => 'relation/123, relation/456',
			'territorialJurisdictionLabel' => '{"relation/123":"France","relation/456":"Germany","relation/999":"Stale"}',
		];

		$specs = $service->statementSpecs( 'treaty', $record );

		$this->assertSame(
			[ 'relation/123', 'relation/456' ],
			array_map( static fn ( $v ) => $v->getValue(), $specs['P61'] )
		);
		$this->assertSame(
			[ 'relation/123' => 'France', 'relation/456' => 'Germany' ],
			json_decode( $specs['P62']->getValue(), true )
		);
	}

	public function testInternationalMarkerReplacesJurisdiction(): void {
		$service = $this->makeService();
		$record = [
			'title' => 'A Treaty',
			'international' => '1',
			'territorialJurisdiction' => 'relation/123',
			'territorialJurisdictionLabel' => '{"relation/123":"France"}',
		];

		$specs = $service->statementSpecs( 'treaty', $record );

		$this->assertSame( 'yes', $specs['P67']->getValue() );
		// The jurisdiction properties are present but EMPTY: an update
		// removes their stale statements; a create adds nothing.
		$this->assertSame( [], $specs['P61'] );
		$this->assertSame( [], $specs['P62'] );
	}

	public function testUncheckedInternationalClearsMarker(): void {
		$service = $this->makeService();
		$record = [ 'title' => 'A Treaty', 'international' => '' ];

		$specs = $service->statementSpecs( 'treaty', $record );

		// An unchecked submit emits an EMPTY spec: an update removes the
		// stale marker, a create adds nothing.
		$this->assertArrayHasKey( 'P67', $specs );
		$this->assertSame( [], $specs['P67'] );
	}

	public function testTextCatchAllClassBuilds(): void {
		$service = $this->makeService();
		$record = [ 'title' => 'Codex Sinaiticus' ];

		$this->assertNull( $service->prepare( 'text', $record, true ) );
		$this->assertSame( [ 'title' ], SourceFieldMap::requiredOnCreate( 'text' ) );
		$this->assertSame( 'Codex Sinaiticus (Text)', $service->labelFor( 'text', $record ) );
	}

	public function testLegalCaseDoesNotRequireAuthors(): void {
		$service = $this->makeService();
		$record = [ 'title' => 'Roe v. Wade' ];
		$this->assertNull( $service->prepare( 'legal-case', $record, true ) );
	}

	public function testBuildItemCarriesSuffixedLabelClassAndStatements(): void {
		$service = $this->makeService();
		$record = [ 'title' => 'The Hobbit', 'authors' => 'Q6', 'year' => '1937' ];

		$item = $service->buildItem( 'book', $record );

		$this->assertSame( 'The Hobbit (Book)', $item->getLabels()->getByLanguage( 'en' )->getText() );
		$this->assertTrue( $this->hasStatement( $item, 'P1', 'Q8' ) );
		$this->assertTrue( $this->hasStatement( $item, 'P6', 'Q6' ) );
		$this->assertTrue( $this->hasStatement( $item, 'P8', null ) );
	}

	public function testLanguageWritesStatementAndLabelLanguageSetsTerm(): void {
		$service = $this->makeService();
		$record = [
			'title' => 'Le Hobbit',
			'language' => 'fr',
			'labelLanguage' => 'fr',
			'authors' => 'Q6',
		];

		$this->assertNull( $service->prepare( 'book', $record, true ) );
		$item = $service->buildItem( 'book', $record );

		// The label lives in the chosen label language, not en.
		$this->assertTrue( $item->getLabels()->hasTermForLanguage( 'fr' ) );
		$this->assertFalse( $item->getLabels()->hasTermForLanguage( 'en' ) );
		$this->assertSame( 'Le Hobbit (Book)', $item->getLabels()->getByLanguage( 'fr' )->getText() );
		// The source language code is written as a string statement.
		$this->assertSame( 'fr', $this->statementValue( $item, 'P68' ) );
	}

	public function testSourceLanguageDoesNotMoveTheTermLanguage(): void {
		$service = $this->makeService();
		// A French-language source with the default (English) label language:
		// the statement is fr but the label stays en.
		$record = [ 'title' => 'Le Hobbit', 'language' => 'fr', 'authors' => 'Q6' ];

		$this->assertNull( $service->prepare( 'book', $record, true ) );
		$item = $service->buildItem( 'book', $record );

		$this->assertTrue( $item->getLabels()->hasTermForLanguage( 'en' ) );
		$this->assertFalse( $item->getLabels()->hasTermForLanguage( 'fr' ) );
		$this->assertSame( 'fr', $this->statementValue( $item, 'P68' ) );
	}

	public function testMultiLanguageWritesOneStatementPerCode(): void {
		$service = $this->makeService();
		$record = [
			'title' => 'Multilingual text',
			'language' => 'en',
			'additionalLanguages' => 'fr, eo',
		];

		$this->assertNull( $service->prepare( 'book', $record, true ) );
		$item = $service->buildItem( 'book', $record );

		$codes = [];
		foreach ( $item->getStatements()->getByPropertyId( new PropertyId( 'P68' ) ) as $statement ) {
			$value = $statement->getMainSnak()->getDataValue();
			$this->assertInstanceOf( StringValue::class, $value );
			$codes[] = $value->getValue();
		}
		$this->assertSame( [ 'en', 'fr', 'eo' ], $codes );
	}

	public function testOtherLanguageFreeTextWritesStatement(): void {
		$service = $this->makeService();
		$record = [
			'title' => 'Old text',
			'language' => SourceFlowService::OTHER_LANGUAGE,
			'otherLanguage' => 'Old Norse',
		];

		$this->assertNull( $service->prepare( 'book', $record, true ) );
		$item = $service->buildItem( 'book', $record );

		$this->assertSame( 'Old Norse', $this->statementValue( $item, 'P68' ) );
	}

	public function testOtherLanguageWithoutValueRejected(): void {
		$service = $this->makeService();
		$record = [
			'title' => 'Old text',
			'language' => SourceFlowService::OTHER_LANGUAGE,
		];

		$error = $service->prepare( 'book', $record, true );
		$this->assertIsString( $error );
		$this->assertStringContainsString( 'Other', $error );
	}

	public function testLanguageDefaultsToEnglishWhenBlank(): void {
		$service = $this->makeService();
		$item = $service->buildItem( 'book', [ 'title' => 'The Hobbit' ] );

		$this->assertSame( 'The Hobbit (Book)', $item->getLabels()->getByLanguage( 'en' )->getText() );
		// No language statement without a language value.
		$this->assertNull( $this->statementValue( $item, 'P68' ) );
	}

	public function testInvalidLanguageRejected(): void {
		$service = $this->makeService();
		$record = [ 'title' => 'The Hobbit', 'language' => 'not a code!' ];

		$error = $service->prepare( 'book', $record, true );
		$this->assertIsString( $error );
		$this->assertStringContainsString( 'not a valid language code', $error );
	}

	public function testApplyUpdateMovesLabelAndDescriptionLanguage(): void {
		$service = $this->makeService();
		$item = new Item( new ItemId( 'Q777' ) );
		$item->setLabel( 'en', 'Old Title' );
		$item->setDescription( 'en', 'Old description' );

		$service->applyUpdate( 'book', $item, [
			'title' => 'Le Hobbit',
			'language' => 'fr',
			'labelLanguage' => 'fr',
			'description' => 'Un roman',
		] );

		// Terms MOVED to fr: the old en label/description are gone.
		$this->assertSame( 'Le Hobbit', $item->getLabels()->getByLanguage( 'fr' )->getText() );
		$this->assertFalse( $item->getLabels()->hasTermForLanguage( 'en' ) );
		$this->assertSame( 'Un roman', $item->getDescriptions()->getByLanguage( 'fr' )->getText() );
		$this->assertFalse( $item->getDescriptions()->hasTermForLanguage( 'en' ) );
		$this->assertSame( 'fr', $this->statementValue( $item, 'P68' ) );
	}

	public function testApplyUpdateIsNoClobber(): void {
		$service = $this->makeService();
		$item = new Item( new ItemId( 'Q777' ) );
		$item->setLabel( 'en', 'Old Title (Book)' );
		$item->getStatements()->addNewStatement( new PropertyValueSnak( new PropertyId( 'P17' ), new StringValue( 'old-isbn' ) ) );
		$item->getStatements()->addNewStatement( new PropertyValueSnak( new PropertyId( 'P24' ), new StringValue( '1-300' ) ) );

		$service->applyUpdate( 'book', $item, [ 'isbn' => '9780547928227' ] );

		$properties = [];
		foreach ( $item->getStatements() as $statement ) {
			$properties[] = $statement->getPropertyId()->getSerialization();
		}
		// ISBN replaced once, pages kept, instance-of untouched (none here).
		$this->assertSame( 1, count( array_keys( $properties, 'P17', true ) ) );
		$this->assertContains( 'P24', $properties );
		$isbn = $this->statementValue( $item, 'P17' );
		$this->assertSame( '9780547928227', $isbn );
		// Label replaced verbatim (no suffix re-added on update).
		$service->applyUpdate( 'book', $item, [ 'title' => 'New Title' ] );
		$this->assertSame( 'New Title', $item->getLabels()->getByLanguage( 'en' )->getText() );
	}

	public function testManagedPropertyIdsCoverOnlyProvidedFields(): void {
		$service = $this->makeService();
		$ids = $service->managedPropertyIds( 'book', [ 'isbn' => 'x', 'year' => '1937' ] );
		$this->assertSame( [ 'P17', 'P8' ], $ids );
	}

	// ------------------------------------------------------------- law

	public function testLawPreparesLabelContentLanguageAndStatements(): void {
		$service = $this->makeService();
		$record = [
			'referenceCode' => 'Article 5',
			'content' => "La loi est la même pour tous.\nSeconde ligne.",
			'parent' => 'Q50',
			'translations' => [
				[ 'language' => 'en', 'content' => 'The law is the same for all.' ],
			],
		];
		$this->assertNull( $service->prepare( 'law', $record, true ) );

		// The language is INHERITED from the parent legislation.
		$this->assertSame( 'fr', $record['language'] );
		// The clause text is escaped at rest (newlines as \n).
		$this->assertStringContainsString( '\\n', $record['content'] );
		// The label is derived: "{reference code} of {parent label}".
		$this->assertSame( 'Article 5 of Constitution', $service->labelFor( 'law', $record ) );

		$specs = $service->statementSpecs( 'law', $record );
		// reference code (string) + part-of parent.
		$this->assertArrayHasKey( 'P69', $specs );
		$this->assertArrayHasKey( 'P45', $specs );
		// The clause payload is a monolingual claim under the quotation
		// payload property, in the inherited language.
		$this->assertArrayHasKey( 'P2', $specs );
		$this->assertInstanceOf( MonolingualTextValue::class, $specs['P2'] );
		$this->assertSame( 'fr', $specs['P2']->getLanguageCode() );
		// The added translation is a monolingual claim under `translation`.
		$this->assertArrayHasKey( 'P70', $specs );
		$this->assertSame( 'en', $specs['P70'][0]->getLanguageCode() );
		// A legal provision writes NO `language` statement (inherited only).
		$this->assertArrayNotHasKey( 'P68', $specs );
	}

	public function testLawBuildItemCarriesClassAndInheritedLabelLanguage(): void {
		$service = $this->makeService();
		$record = [
			'referenceCode' => 'Article 5',
			'content' => 'Le texte.',
			'parent' => 'Q50',
		];
		$service->prepare( 'law', $record, true );
		$item = $service->buildItem( 'law', $record );
		$this->assertSame( 'Article 5 of Constitution', $item->getLabels()->getByLanguage( 'fr' )->getText() );
		$this->assertTrue( $this->hasStatement( $item, 'P1', 'Q30' ) );
	}

	public function testLawRequiredFields(): void {
		$service = $this->makeService();
		$empty = [];
		$this->assertSame( SourceFlowService::ERROR_REFERENCE_REQUIRED, $service->prepare( 'law', $empty, true ) );

		$noContent = [ 'referenceCode' => 'Article 5' ];
		$this->assertSame( SourceFlowService::ERROR_CONTENT_REQUIRED, $service->prepare( 'law', $noContent, true ) );

		$noParent = [ 'referenceCode' => 'Article 5', 'content' => 'Texte.' ];
		$this->assertSame( SourceFlowService::ERROR_PARENT_REQUIRED, $service->prepare( 'law', $noParent, true ) );
	}

	public function testLawTranslationInTheOriginalLanguageIsRejected(): void {
		$service = $this->makeService();
		$record = [
			'referenceCode' => 'Article 5',
			'content' => 'Le texte.',
			'parent' => 'Q50',
			'translations' => [ [ 'language' => 'fr', 'content' => 'Doublon.' ] ],
		];
		$this->assertIsString( $service->prepare( 'law', $record, true ) );
	}

	// ------------------------------------------------------- access file

	public function testAccessFileIsNormalizedForACitableClass(): void {
		$service = $this->makeService();
		$record = [
			'title' => 'A Book',
			'accessFile' => json_encode( [
				'fileTitle' => 'Foo.pdf',
				'internal' => true,
				'language' => 'en',
			] ),
		];
		$this->assertNull( $service->prepare( 'book', $record, true ) );
		$this->assertSame(
			[ 'type' => 'file', 'fileTitle' => 'Foo.pdf', 'public' => '', 'language' => 'en' ],
			$record['accessFile']
		);
	}

	public function testAccessFileIsAcceptedOnUpdate(): void {
		$service = $this->makeService();
		$record = [ 'accessFile' => [ 'fileTitle' => 'Foo.pdf', 'internal' => true ] ];
		$this->assertNull( $service->prepare( 'scholarly-article', $record, false ) );
		$this->assertSame( '', $record['accessFile']['public'] );
	}

	public function testAccessFileIsRejectedForALegalProvision(): void {
		$service = $this->makeService();
		$record = [ 'accessFile' => [ 'fileTitle' => 'Act.pdf', 'internal' => true ] ];
		$error = $service->prepare( 'law', $record, false );
		$this->assertIsString( $error );
		$this->assertStringContainsString( 'does not expose', $error );
	}

	public function testAccessFileRejectsAPublicFileWithoutALicense(): void {
		$service = $this->makeService();
		$record = [ 'accessFile' => [ 'fileTitle' => 'Foo.pdf' ] ];
		$this->assertSame(
			'a public accessFile needs a license item id (Q…).',
			$service->prepare( 'book', $record, false )
		);
	}

	public function testAccessFileIsUniversalExceptLaw(): void {
		foreach ( SourceFieldMap::CLASS_KEYS as $classKey ) {
			$expected = $classKey !== 'law';
			$this->assertSame(
				$expected,
				SourceFieldMap::acceptsField( $classKey, 'accessFile' ),
				"accessFile exposure for {$classKey}"
			);
		}
	}

	// ------------------------------------------------------------- helpers

	private function hasStatement( Item $item, string $property, ?string $entityId ): bool {
		foreach ( $item->getStatements() as $statement ) {
			if ( $statement->getPropertyId()->getSerialization() !== $property ) {
				continue;
			}
			$value = $statement->getMainSnak()->getDataValue();
			if ( $value instanceof EntityIdValue && $entityId !== null
				&& $value->getEntityId()->getSerialization() === $entityId
			) {
				return true;
			}
			if ( $entityId === null ) {
				return true;
			}
		}
		return false;
	}

	private function statementValue( Item $item, string $property ): ?string {
		foreach ( $item->getStatements() as $statement ) {
			if ( $statement->getPropertyId()->getSerialization() === $property ) {
				$value = $statement->getMainSnak()->getDataValue();
				return $value instanceof StringValue ? $value->getValue() : null;
			}
		}
		return null;
	}
}
