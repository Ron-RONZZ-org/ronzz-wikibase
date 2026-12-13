<?php

declare( strict_types = 1 );

namespace Tests\Unit;

use DataValues\MonolingualTextValue;
use DataValues\StringValue;
use DataValues\TimeValue;
use EmbeddableContent\EmbeddableContentConfig;
use EmbeddableContent\Flow\SpecialContentFlowService;
use PHPUnit\Framework\TestCase;
use Wikibase\DataModel\Entity\EntityIdValue;
use Wikibase\DataModel\Entity\ItemId;

/**
 * Unit tests for the entity-mode special-content pipeline.
 *
 * @license GPL-2.0-or-later
 */
class SpecialContentFlowServiceTest extends TestCase {

	private const CONFIG = [
		'instanceOf' => 'P1',
		'classes' => [ 'quotation' => 'Q2', 'code' => 'Q3', 'math' => 'Q4' ],
		'payloadProperties' => [ 'quotation' => 'P2', 'code' => 'P3', 'math' => 'P4' ],
		'programmingLanguage' => 'P5',
		'fallbackLanguages' => [ 'en' ],
		'provenance' => [ 'attributedTo' => 'P6', 'sourceUrl' => 'P7', 'date' => 'P8', 'source' => 'P28' ],
		'describes' => 'P29',
		'implementationOf' => 'P30',
		'note' => 'P31',
		'translation' => 'P32',
		'preNote' => 'P33',
		'contentIsWikitext' => 'P34',
	];

	private function makeService(): SpecialContentFlowService {
		return new SpecialContentFlowService(
			new EmbeddableContentConfig( self::CONFIG ),
			static fn ( string $key, array $params ) => $key
		);
	}

	public function testQuotationRequiresLabelContentAndAuthorOrSource(): void {
		$service = $this->makeService();
		$noLabel = [ 'content' => 'hi' ];
		$this->assertSame( SpecialContentFlowService::ERROR_TITLE_REQUIRED, $service->prepare( 'quotation', $noLabel, true ) );
		$noPayload = [ 'label' => 'x' ];
		$this->assertSame( SpecialContentFlowService::ERROR_PAYLOAD_REQUIRED, $service->prepare( 'quotation', $noPayload, true ) );
		$neither = [ 'label' => 'x', 'content' => 'hi' ];
		$this->assertSame( SpecialContentFlowService::ERROR_ATTRIBUTION_REQUIRED, $service->prepare( 'quotation', $neither, true ) );

		$authorOnly = [ 'label' => 'x', 'content' => 'hi', 'attributedTo' => 'Q6' ];
		$this->assertNull( $service->prepare( 'quotation', $authorOnly, true ) );
		$sourceOnly = [ 'label' => 'x', 'content' => 'hi', 'source' => 'Q10' ];
		$this->assertNull(
			$service->prepare( 'quotation', $sourceOnly, true ),
			'a quotation with a source but no author must be accepted'
		);
		$both = [ 'label' => 'x', 'content' => 'hi', 'attributedTo' => 'Q6', 'source' => 'Q10' ];
		$this->assertNull( $service->prepare( 'quotation', $both, true ) );
	}

	public function testQuotationSourceOnlyHasNoAuthorStatement(): void {
		$service = $this->makeService();
		$record = [ 'label' => 'x', 'content' => 'hi', 'source' => 'Q10' ];
		$specs = $service->statementSpecs( 'quotation', $record );
		$this->assertArrayNotHasKey( 'P6', $specs );
		$this->assertArrayHasKey( 'P28', $specs );
	}

	public function testMathStripsDelimitersAndEscapesPayload(): void {
		$service = $this->makeService();
		// A real trailing newline (pasted from an editor) is trimmed before
		// the delimiter strip, exactly like the form.
		$record = [ 'label' => 'E = mc²', 'content' => "\$\$E=mc^2\$\$\n", 'describes' => 'Q5' ];

		$this->assertNull( $service->prepare( 'math', $record, true ) );
		$this->assertSame( 'E=mc^2', $record['content'] );
	}

	public function testEscapesNewlinesAndBackslashes(): void {
		$service = $this->makeService();
		$record = [ 'label' => 'snippet', 'content' => "a\nb\\c\td" ];

		$this->assertNull( $service->prepare( 'code-snippet', $record, true ) );
		$this->assertSame( 'a\\nb\\\\c\\td', $record['content'] );
	}

	public function testRejectsBadLanguageAndBadField(): void {
		$service = $this->makeService();
		$record = [ 'label' => 'x', 'content' => 'hi', 'attributedTo' => 'Q6', 'language' => 'not a code!' ];
		$this->assertIsString( $service->prepare( 'quotation', $record, true ) );

		$record2 = [ 'label' => 'x', 'content' => 'hi', 'attributedTo' => 'Q6', 'describes' => 'Q5' ];
		$error = $service->prepare( 'quotation', $record2, true );
		$this->assertIsString( $error );
		$this->assertStringContainsString( 'does not accept the field(s) describes', $error );
	}

	public function testStatementSpecsForQuotation(): void {
		$service = $this->makeService();
		$record = [ 'label' => 'First words', 'content' => 'Hello world', 'language' => 'fr', 'attributedTo' => 'Q6' ];

		$specs = $service->statementSpecs( 'quotation', $record );

		$this->assertSame( 'Q2', $specs['P1']->getEntityId()->getSerialization() );
		$payload = $specs['P2'];
		$this->assertInstanceOf( MonolingualTextValue::class, $payload );
		$this->assertSame( 'fr', $payload->getLanguageCode() );
		$this->assertSame( [ 'Q6' ], array_map(
			static fn ( $v ) => $v->getEntityId()->getSerialization(),
			$specs['P6']
		) );
	}

	public function testStatementSpecsForMultipleAuthors(): void {
		$service = $this->makeService();
		$record = [
			'label' => 'Joint work', 'content' => 'Hello', 'language' => 'en',
			'attributedTo' => 'Q6, Q7;q8',
		];

		$specs = $service->statementSpecs( 'quotation', $record );

		// One `attributed to` statement per author, in the submitted order,
		// normalized to upper-case item ids.
		$this->assertSame( [ 'Q6', 'Q7', 'Q8' ], array_map(
			static fn ( $v ) => $v->getEntityId()->getSerialization(),
			$specs['P6']
		) );
	}

	public function testStatementSpecsForMultipleSources(): void {
		$service = $this->makeService();
		$record = [
			'label' => 'Joint work', 'content' => 'Hello', 'language' => 'en',
			'attributedTo' => 'Q6',
			'source' => 'Q10, Q11;q12',
		];

		$specs = $service->statementSpecs( 'quotation', $record );

		// One `source` statement per selected work, in the submitted order,
		// normalized to upper-case item ids.
		$this->assertSame( [ 'Q10', 'Q11', 'Q12' ], array_map(
			static fn ( $v ) => $v->getEntityId()->getSerialization(),
			$specs['P28']
		) );
	}

	public function testMultipleAuthorsValidateEachItemId(): void {
		$service = $this->makeService();
		$record = [ 'label' => 'x', 'content' => 'hi', 'attributedTo' => 'Q6, not-an-id' ];
		$error = $service->prepare( 'quotation', $record, true );
		$this->assertIsString( $error );
		$this->assertStringContainsString( 'attributedTo contains "not-an-id"', $error );

		$duplicate = [ 'label' => 'x', 'content' => 'hi', 'attributedTo' => 'Q6, Q6' ];
		$this->assertNull( $service->prepare( 'quotation', $duplicate, true ) );
		$specs = $service->statementSpecs( 'quotation', $duplicate );
		$this->assertCount( 1, $specs['P6'] );
	}

	public function testStatementSpecsForCodeSnippetWithSubjects(): void {
		$service = $this->makeService();
		$record = [
			'label' => 'loop', 'content' => 'for i in x', 'programmingLanguage' => 'q57',
			'implementationOf' => 'Q5, Q8', 'sourceUrl' => 'https://example.org/x', 'date' => '1843-01-01',
		];

		$specs = $service->statementSpecs( 'code-snippet', $record );

		$this->assertSame( 'Q57', $specs['P5']->getEntityId()->getSerialization() );
		$this->assertSame( [ 'Q5', 'Q8' ], array_map(
			static fn ( $v ) => $v->getEntityId()->getSerialization(),
			$specs['P30']
		) );
		$this->assertSame( 'https://example.org/x', $specs['P7']->getValue() );
		$this->assertInstanceOf( TimeValue::class, $specs['P8'] );
	}

	public function testMathNoteIsEscapedAndWritten(): void {
		$service = $this->makeService();
		$record = [ 'label' => 'E', 'content' => 'E=mc^2', 'note' => "see [[File:x.png]]\nand \$x\$" ];

		$this->assertNull( $service->prepare( 'math', $record, true ) );
		// Stored escaped-at-rest (real newline → \n sequence).
		$this->assertSame( 'see [[File:x.png]]\\nand $x$', $record['note'] );

		$specs = $service->statementSpecs( 'math', $record );
		$this->assertInstanceOf( StringValue::class, $specs['P31'] );
		$this->assertSame( 'see [[File:x.png]]\\nand $x$', $specs['P31']->getValue() );
	}

	public function testNoteIsRejectedForQuotationAndCode(): void {
		$service = $this->makeService();
		$quotation = [ 'label' => 'x', 'content' => 'hi', 'attributedTo' => 'Q6', 'note' => 'n' ];
		$error = $service->prepare( 'quotation', $quotation, true );
		$this->assertIsString( $error );
		$this->assertStringContainsString( 'does not accept the field(s) note', $error );

		$code = [ 'label' => 'x', 'content' => 'print(1)', 'note' => 'n' ];
		$this->assertIsString( $service->prepare( 'code-snippet', $code, true ) );

		$quotationPre = [ 'label' => 'x', 'content' => 'hi', 'attributedTo' => 'Q6', 'preNote' => 'n' ];
		$this->assertIsString( $service->prepare( 'quotation', $quotationPre, true ) );
	}

	public function testMathPreNoteIsEscapedAndWritten(): void {
		$service = $this->makeService();
		$record = [ 'label' => 'E', 'content' => 'E=mc^2', 'preNote' => "see [[File:x.png]]\nand \$x\$" ];

		$this->assertNull( $service->prepare( 'math', $record, true ) );
		// Stored escaped-at-rest (real newline → \n sequence).
		$this->assertSame( 'see [[File:x.png]]\\nand $x$', $record['preNote'] );

		$specs = $service->statementSpecs( 'math', $record );
		$this->assertInstanceOf( StringValue::class, $specs['P33'] );
		$this->assertSame( 'see [[File:x.png]]\\nand $x$', $specs['P33']->getValue() );
	}

	public function testMathFreeWikitextKeepsPayloadAndWritesMarker(): void {
		$service = $this->makeService();
		$table = "{| class=\"wikitable\"\n|-\n! x !! y\n|-\n| 1 || 2\n|}";
		$record = [ 'label' => 'case table', 'content' => $table, 'contentIsWikitext' => '1' ];

		$this->assertNull( $service->prepare( 'math', $record, true ) );
		// No delimiter stripping; the wikitext is stored escaped-at-rest.
		$this->assertSame( str_replace( "\n", '\n', $table ), $record['content'] );

		$specs = $service->statementSpecs( 'math', $record );
		$this->assertInstanceOf( StringValue::class, $specs['P34'] );
		$this->assertSame( 'yes', $specs['P34']->getValue() );
	}

	public function testMathFreeWikitextDoesNotStripMathDelimiters(): void {
		$service = $this->makeService();
		$record = [ 'label' => 'inline', 'content' => '$x^2$', 'contentIsWikitext' => '1' ];

		$this->assertNull( $service->prepare( 'math', $record, true ) );
		// A free-wikitext payload keeps its $…$ (it renders on a wiki page).
		$this->assertSame( '$x^2$', $record['content'] );
	}

	public function testMathUncheckedClearsTheWikitextMarker(): void {
		$service = $this->makeService();
		$record = [ 'label' => 'E', 'content' => 'E=mc^2', 'contentIsWikitext' => '1' ];
		$this->assertNull( $service->prepare( 'math', $record, true ) );
		$item = $service->buildItem( 'math', $record );
		$item->setId( new ItemId( 'Q42' ) );

		// Present-empty manages the marker: the snapshot clear list removes it.
		$service->applyUpdate(
			'math',
			$item,
			[ 'content' => 'E=mc^3', 'contentIsWikitext' => '' ],
			[ 'P34' ]
		);

		$markers = $item->getStatements()->getByPropertyId(
			\EmbeddableContent\PropertyIdFactory::create( 'P34' )
		);
		$this->assertCount( 0, $markers );
	}

	public function testWikitextMarkerRejectedForQuotationAndCode(): void {
		$service = $this->makeService();
		$quotation = [ 'label' => 'x', 'content' => 'hi', 'attributedTo' => 'Q6', 'contentIsWikitext' => '1' ];
		$this->assertStringContainsString(
			'does not accept the field(s) contentIsWikitext',
			(string)$service->prepare( 'quotation', $quotation, true )
		);
		$code = [ 'label' => 'x', 'content' => 'print(1)', 'contentIsWikitext' => '1' ];
		$this->assertIsString( $service->prepare( 'code-snippet', $code, true ) );
	}

	public function testBlankNoteKeepsTheExistingStatementOnUpdate(): void {
		$service = $this->makeService();
		$record = [ 'label' => 'E', 'content' => 'E=mc^2', 'note' => 'first note' ];
		$this->assertNull( $service->prepare( 'math', $record, true ) );
		$item = $service->buildItem( 'math', $record );
		$item->setId( new ItemId( 'Q42' ) );

		// A blank note is NOT provided: the update must not manage (remove)
		// the note property — the stored note survives (no-clobber).
		$service->applyUpdate( 'math', $item, [ 'content' => 'E=mc^3' ] );

		$notes = [];
		foreach ( $item->getStatements() as $statement ) {
			if ( $statement->getPropertyId()->getSerialization() === 'P31' ) {
				$notes[] = $statement->getMainSnak()->getDataValue()->getValue();
			}
		}
		$this->assertSame( [ 'first note' ], $notes );
	}

	public function testExplicitClearRemovesTheNoteStatement(): void {
		$service = $this->makeService();
		$record = [ 'label' => 'E', 'content' => 'E=mc^2', 'note' => 'first note' ];
		$this->assertNull( $service->prepare( 'math', $record, true ) );
		$item = $service->buildItem( 'math', $record );
		$item->setId( new ItemId( 'Q42' ) );

		// The Update form's snapshot decided the note field was blanked after
		// the item was unchanged: the statement is removed.
		$service->applyUpdate( 'math', $item, [ 'content' => 'E=mc^3' ], [ 'P31' ] );

		$notes = $item->getStatements()->getByPropertyId(
			\EmbeddableContent\PropertyIdFactory::create( 'P31' )
		);
		$this->assertCount( 0, $notes );
	}

	public function testApplyUpdateIsNoClobber(): void {
		$service = $this->makeService();
		$record = [ 'label' => 'q', 'content' => 'hello', 'attributedTo' => 'Q6' ];
		$item = $service->buildItem( 'quotation', $record );
		// applyUpdate runs on a LOADED item (the caller fetched it from the
		// store) — it needs the id to assign statement GUIDs.
		$item->setId( new ItemId( 'Q42' ) );

		$service->applyUpdate( 'quotation', $item, [ 'content' => 'goodbye' ] );

		$properties = [];
		foreach ( $item->getStatements() as $statement ) {
			$properties[] = $statement->getPropertyId()->getSerialization();
		}
		// Payload replaced once; attribution kept.
		$this->assertSame( 1, count( array_keys( $properties, 'P2', true ) ) );
		$this->assertContains( 'P6', $properties );
		$this->assertContains( 'P1', $properties );
		$payload = null;
		foreach ( $item->getStatements() as $statement ) {
			if ( $statement->getPropertyId()->getSerialization() === 'P2' ) {
				$payload = $statement->getMainSnak()->getDataValue();
				// The replaced statement carries a GUID (the entity-page
				// client matches statements to the DOM by GUID — a
				// GUID-less statement renders as an empty edit-mode row).
				$this->assertNotNull( $statement->getGuid() );
			}
		}
		$this->assertSame( 'goodbye', $payload->getText() );
	}

	// ------------------------------------------------------ translations

	public function testQuotationTranslationsAreEscapedAndWritten(): void {
		$service = $this->makeService();
		$record = [
			'label' => 'q', 'content' => 'Hello', 'language' => 'en', 'attributedTo' => 'Q6',
			'translations' => [ [ 'language' => 'fr', 'content' => "Bonjour\nmonde" ] ],
		];

		$this->assertNull( $service->prepare( 'quotation', $record, true ) );
		// Stored escaped-at-rest (real newline → \n sequence).
		$this->assertSame( 'Bonjour\\nmonde', $record['translations'][0]['content'] );

		$specs = $service->statementSpecs( 'quotation', $record );
		$this->assertInstanceOf( MonolingualTextValue::class, $specs['P2'] );
		$this->assertSame( 'en', $specs['P2']->getLanguageCode() );
		$this->assertIsArray( $specs['P32'] );
		$this->assertInstanceOf( MonolingualTextValue::class, $specs['P32'][0] );
		$this->assertSame( 'fr', $specs['P32'][0]->getLanguageCode() );
		$this->assertSame( 'Bonjour\\nmonde', $specs['P32'][0]->getText() );
	}

	public function testTranslationValidationRejectsBadRows(): void {
		$service = $this->makeService();
		$base = [ 'label' => 'q', 'content' => 'Hello', 'language' => 'en', 'attributedTo' => 'Q6' ];

		$badLanguage = $base + [ 'translations' => [ [ 'language' => 'xx!', 'content' => 'x' ] ] ];
		$this->assertStringContainsString(
			'not a valid language code',
			(string)$service->prepare( 'quotation', $badLanguage, true )
		);

		$sameAsOriginal = $base + [ 'translations' => [ [ 'language' => 'en', 'content' => 'x' ] ] ];
		$this->assertStringContainsString(
			'same as the original',
			(string)$service->prepare( 'quotation', $sameAsOriginal, true )
		);

		$duplicate = $base + [ 'translations' => [
			[ 'language' => 'fr', 'content' => 'a' ],
			[ 'language' => 'FR', 'content' => 'b' ],
		] ];
		$this->assertStringContainsString(
			'duplicate',
			(string)$service->prepare( 'quotation', $duplicate, true )
		);

		$blankText = $base + [ 'translations' => [ [ 'language' => 'fr', 'content' => '   ' ] ] ];
		$this->assertStringContainsString(
			'has no text',
			(string)$service->prepare( 'quotation', $blankText, true )
		);
	}

	public function testBlankTranslationRowsAreDropped(): void {
		$service = $this->makeService();
		$record = [
			'label' => 'q', 'content' => 'Hello', 'language' => 'en', 'attributedTo' => 'Q6',
			'translations' => [
				[ 'language' => '', 'content' => '' ],
				[ 'language' => 'fr', 'content' => 'Bonjour' ],
			],
		];
		$this->assertNull( $service->prepare( 'quotation', $record, true ) );
		$this->assertCount( 1, $record['translations'] );
		$this->assertSame( 'fr', $record['translations'][0]['language'] );
	}

	public function testApplyUpdateClearsTranslationsWhenTheListIsPresentAndEmpty(): void {
		$service = $this->makeService();
		$record = [
			'label' => 'q', 'content' => 'Hello', 'language' => 'en', 'attributedTo' => 'Q6',
			'translations' => [ [ 'language' => 'fr', 'content' => 'Bonjour' ] ],
		];
		$service->prepare( 'quotation', $record, true );
		$item = $service->buildItem( 'quotation', $record );
		$item->setId( new ItemId( 'Q42' ) );

		// A present-but-empty list is authoritative: it clears the translations.
		$service->applyUpdate( 'quotation', $item, [
			'content' => 'Hi', 'language' => 'en', 'translations' => [],
		] );

		$this->assertSame( 0, $this->countProperty( $item, 'P32' ) );
	}

	public function testApplyUpdatePreservesTranslationsWhenAbsent(): void {
		$service = $this->makeService();
		$record = [
			'label' => 'q', 'content' => 'Hello', 'language' => 'en', 'attributedTo' => 'Q6',
			'translations' => [ [ 'language' => 'fr', 'content' => 'Bonjour' ] ],
		];
		$service->prepare( 'quotation', $record, true );
		$item = $service->buildItem( 'quotation', $record );
		$item->setId( new ItemId( 'Q42' ) );

		// No translations key → the property is not managed (no-clobber).
		$service->applyUpdate( 'quotation', $item, [ 'content' => 'Hi' ] );

		$this->assertSame( 1, $this->countProperty( $item, 'P32' ) );
	}

	public function testRefCitationsAreInferredAsSources(): void {
		$service = $this->makeService();
		$record = [
			'label' => 'formula',
			'content' => '$x$<ref>{{#cite:Q4719}}</ref>',
			'note' => '<ref name="a">{{#cite:Q4702}}</ref>',
			'preNote' => '<ref>{{#cite:q4666}}</ref>',
		];
		$this->assertNull( $service->prepare( 'math', $record, true ) );
		$this->assertSame( [ 'Q4719', 'Q4702', 'Q4666' ], $record['inferredSource'] );

		$specs = $service->statementSpecs( 'math', $record );
		$this->assertSame( [ 'Q4719', 'Q4702', 'Q4666' ], $this->entitySpecIds( $specs['P28'] ) );
	}

	public function testBareCiteIsNotInferredButRefCitationsAre(): void {
		$service = $this->makeService();
		$record = [ 'label' => 'x', 'content' => 'Bare {{#cite:Q5}} but <ref>{{#cite:Q6}}</ref>' ];
		$this->assertNull( $service->prepare( 'math', $record, true ) );
		$this->assertSame( [ 'Q6' ], $record['inferredSource'] );
	}

	public function testQuotationRefsSatisfyTheAttributionRequirement(): void {
		$service = $this->makeService();
		$record = [ 'label' => 'quote', 'content' => 'Words<ref>{{#cite:Q10}}</ref>' ];
		$this->assertNull(
			$service->prepare( 'quotation', $record, true ),
			'an inline source citation must satisfy the author-or-source rule'
		);
		$specs = $service->statementSpecs( 'quotation', $record );
		$this->assertSame( [ 'Q10' ], $this->entitySpecIds( $specs['P28'] ) );
	}

	public function testUpdateAppendsInferredSourcesToExistingOnes(): void {
		$service = $this->makeService();
		$item = $service->buildItem( 'math', [
			'label' => 'E', 'content' => 'E=mc^2', 'source' => 'Q1',
		] );
		$item->setId( new ItemId( 'Q42' ) );

		$record = [ 'content' => 'changed<ref>{{#cite:Q2}}</ref>' ];
		$this->assertNull( $service->prepare( 'math', $record, false ) );
		$service->applyUpdate( 'math', $item, $record );

		$this->assertSame( [ 'Q1', 'Q2' ], $this->itemSourceIds( $item ) );
	}

	public function testProvidedSourceStaysAuthoritativeOnUpdate(): void {
		$service = $this->makeService();
		$item = $service->buildItem( 'math', [
			'label' => 'E', 'content' => 'E=mc^2', 'source' => 'Q1',
		] );
		$item->setId( new ItemId( 'Q42' ) );

		$record = [ 'content' => 'changed<ref>{{#cite:Q2}}</ref>', 'source' => 'Q3' ];
		$this->assertNull( $service->prepare( 'math', $record, false ) );
		$service->applyUpdate( 'math', $item, $record );

		$this->assertSame( [ 'Q3', 'Q2' ], $this->itemSourceIds( $item ) );
	}

	public function testExplicitSourceClearKeepsOnlyTheInferredRefs(): void {
		$service = $this->makeService();
		$item = $service->buildItem( 'math', [
			'label' => 'E', 'content' => 'E=mc^2', 'source' => 'Q1',
		] );
		$item->setId( new ItemId( 'Q42' ) );

		$record = [ 'content' => 'changed<ref>{{#cite:Q2}}</ref>' ];
		$this->assertNull( $service->prepare( 'math', $record, false ) );
		$service->applyUpdate( 'math', $item, $record, [ 'P28' ] );

		$this->assertSame( [ 'Q2' ], $this->itemSourceIds( $item ) );
	}

	/** @param mixed $values @return string[] */
	private function entitySpecIds( $values ): array {
		return array_map(
			static fn ( $value ) => $value->getEntityId()->getSerialization(),
			is_array( $values ) ? $values : [ $values ]
		);
	}

	/** @return string[] */
	private function itemSourceIds( \Wikibase\DataModel\Entity\Item $item ): array {
		$ids = [];
		foreach ( $item->getStatements()->getByPropertyId(
			\EmbeddableContent\PropertyIdFactory::create( 'P28' )
		) as $statement ) {
			$value = $statement->getMainSnak()->getDataValue();
			if ( $value instanceof EntityIdValue ) {
				$ids[] = $value->getEntityId()->getSerialization();
			}
		}
		return $ids;
	}

	private function countProperty( \Wikibase\DataModel\Entity\Item $item, string $propertyId ): int {
		$count = 0;
		foreach ( $item->getStatements() as $statement ) {
			if ( $statement->getPropertyId()->getSerialization() === $propertyId ) {
				$count++;
			}
		}
		return $count;
	}
}
