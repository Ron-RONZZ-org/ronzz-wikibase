<?php

declare( strict_types = 1 );

namespace Tests\Unit\Spec;

use DataValues\StringValue;
use EmbeddableContent\EmbeddableContentConfig;
use EmbeddableContent\PropertyIdFactory;
use EmbeddableContent\Spec\AccessEntries;
use PHPUnit\Framework\TestCase;
use Wikibase\DataModel\Entity\EntityIdValue;
use Wikibase\DataModel\Entity\Item;
use Wikibase\DataModel\Entity\ItemId;
use Wikibase\DataModel\Snak\PropertyValueSnak;
use Wikibase\DataModel\Snak\SnakList;
use Wikibase\DataModel\Statement\Statement;

/** Normalization of the multi-access record (pure). */
final class AccessEntriesTest extends TestCase {

	public function testNormalizeDecodesJsonAndDropsEmptyRows(): void {
		$entries = AccessEntries::normalize( json_encode( [
			[ 'type' => 'url', 'url' => ' https://example.org ', 'public' => '1', 'archive' => '1' ],
			[ 'type' => 'url', 'url' => '' ],
			[ 'type' => 'file', 'fileTitle' => 'File:A.pdf', 'public' => '', 'license' => 'Q1' ],
			[ 'type' => 'nope' ],
		] ) );
		$this->assertCount( 2, $entries );
		$this->assertSame( 'https://example.org', $entries[0]['url'] );
		$this->assertSame( '1', $entries[0]['archive'] );
		$this->assertSame( 'File:A.pdf', $entries[1]['fileTitle'] );
		$this->assertSame( '', $entries[1]['public'] );
	}

	public function testNormalizeKeepsLanguageAndFileId(): void {
		$entries = AccessEntries::normalize( [
			[ 'type' => 'file', 'fileTitle' => 'File:A.pdf', 'public' => '1', 'license' => 'Q1',
				'language' => ' EN ', 'fileId' => 'q42' ],
		] );
		$this->assertSame( 'EN', $entries[0]['language'] );
		$this->assertSame( 'Q42', $entries[0]['fileId'] );
	}

	public function testNormalizeDropsInvalidFileId(): void {
		$entries = AccessEntries::normalize( [
			[ 'type' => 'file', 'fileTitle' => 'File:A.pdf', 'fileId' => 'not-a-qid' ],
		] );
		$this->assertArrayNotHasKey( 'fileId', $entries[0] );
	}

	public function testNormalizeAcceptsArray(): void {
		$entries = AccessEntries::normalize( [
			[ 'type' => 'url', 'url' => 'https://example.org/x', 'public' => '1' ],
		] );
		$this->assertSame( 'https://example.org/x', $entries[0]['url'] );
	}

	public function testNormalizeDropsEmptyAndInvalidTypes(): void {
		$this->assertSame( [], AccessEntries::normalize( [] ) );
		$this->assertSame( [], AccessEntries::normalize( 'not json' ) );
		$this->assertSame( [], AccessEntries::normalize( null ) );
	}

	public function testAttachExtractedTextAddsAndReplacesTheQualifier(): void {
		$config = new EmbeddableContentConfig( [
			'instanceOf' => 'P1',
			'classes' => [ 'quotation' => 'Q1', 'code' => 'Q2', 'math' => 'Q3' ],
			'payloadProperties' => [ 'quotation' => 'P2', 'code' => 'P3', 'math' => 'P4' ],
			'programmingLanguage' => 'P5',
			'provenance' => [ 'attributedTo' => 'P6', 'sourceUrl' => 'P7', 'date' => 'P8', 'source' => 'P9' ],
			'fallbackLanguages' => [ 'en' ],
			'sourceProperties' => [ 'hasAccessFile' => 'P20', 'extractedText' => 'P21', 'file' => 'P22' ],
		] );
		$source = new Item( new ItemId( 'Q100' ) );
		$source->getStatements()->addNewStatement( new PropertyValueSnak(
			PropertyIdFactory::create( 'P20' ),
			new EntityIdValue( new ItemId( 'Q200' ) )
		) );

		$this->assertTrue( AccessEntries::attachExtractedText( $source, $config, 'Q200', 'Q300' ) );
		$this->assertFalse( AccessEntries::attachExtractedText( $source, $config, 'Q999', 'Q301' ) );

		$statement = null;
		foreach ( $source->getStatements()->getByPropertyId( PropertyIdFactory::create( 'P20' ) ) as $candidate ) {
			$statement = $candidate;
			break;
		}
		$this->assertNotNull( $statement );
		$values = [];
		foreach ( $statement->getQualifiers() as $qualifier ) {
			if ( $qualifier->getPropertyId()->getSerialization() === 'P21' ) {
				$values[] = $qualifier->getDataValue()->getEntityId()->getSerialization();
			}
		}
		$this->assertSame( [ 'Q300' ], $values );
	}


	private function accessConfig(): EmbeddableContentConfig {
		return new EmbeddableContentConfig( [
			'instanceOf' => 'P1',
			'classes' => [ 'quotation' => 'Q1', 'code' => 'Q2', 'math' => 'Q3' ],
			'payloadProperties' => [ 'quotation' => 'P2', 'code' => 'P3', 'math' => 'P4' ],
			'programmingLanguage' => 'P5',
			'provenance' => [ 'attributedTo' => 'P6', 'sourceUrl' => 'P7', 'date' => 'P8', 'source' => 'P9' ],
			'fallbackLanguages' => [ 'en' ],
			'sourceProperties' => [
				'hasAccessFile' => 'P20',
				'extractedText' => 'P21',
				'file' => 'P22',
				'accessStatus' => 'P23',
				'archivedText' => 'P24',
				'language' => 'P25',
				'license' => 'P26',
				'accessUrl' => 'P30',
			],
		] );
	}

	/** @param array<int,array{0:string,1:mixed}> $qualifiers */
	private function accessStatement( string $mainProp, $value, array $qualifiers = [] ): Statement {
		$statement = new Statement(
			new PropertyValueSnak( PropertyIdFactory::create( $mainProp ), $value ),
			null,
			null,
			'Q100$aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee'
		);
		if ( $qualifiers !== [] ) {
			$list = new SnakList();
			foreach ( $qualifiers as [ $prop, $qValue ] ) {
				$list->addSnak( new PropertyValueSnak(
					PropertyIdFactory::create( $prop ),
					$qValue
				) );
			}
			$statement->setQualifiers( $list );
		}
		return $statement;
	}

	/** The qualifier entity id for $prop on the item's first $mainProp statement. */
	private function qualifierId( Item $item, string $mainProp, string $prop ): string {
		foreach ( $item->getStatements()->getByPropertyId( PropertyIdFactory::create( $mainProp ) ) as $statement ) {
			foreach ( $statement->getQualifiers() as $qualifier ) {
				if ( $qualifier->getPropertyId()->getSerialization() === $prop ) {
					return $qualifier->getDataValue()->getEntityId()->getSerialization();
				}
			}
		}
		return '';
	}

	private function fileEntry( string $fileId, array $overrides = [] ): array {
		return $overrides + [
			'type' => 'file',
			'fileTitle' => 'File:A.pdf',
			'fileId' => $fileId,
			'public' => '1',
			'language' => 'en',
		];
	}

	public function testApplyUpdateKeepsUnchangedStatementObject(): void {
		$config = $this->accessConfig();
		$old = $this->accessStatement( 'P20', new EntityIdValue( new ItemId( 'Q200' ) ), [
			[ 'P23', new StringValue( 'public' ) ],
			[ 'P25', new StringValue( 'en' ) ],
			[ 'P21', new EntityIdValue( new ItemId( 'Q300' ) ) ],
		] );
		$item = new Item( new ItemId( 'Q100' ) );
		AccessEntries::applyUpdateStatements(
			$item,
			[ $this->fileEntry( 'Q200' ) ],
			$config,
			[ $old ]
		);
		$statements = [];
		foreach ( $item->getStatements() as $statement ) {
			$statements[] = $statement;
		}
		$this->assertCount( 1, $statements );
		$this->assertSame( $old, $statements[0] );
		$this->assertSame( 'Q300', $this->qualifierId( $item, 'P20', 'P21' ) );
	}

	public function testApplyUpdatePreservesExtractedTextWhenMetadataChangesOnSameFile(): void {
		$config = $this->accessConfig();
		$old = $this->accessStatement( 'P20', new EntityIdValue( new ItemId( 'Q200' ) ), [
			[ 'P23', new StringValue( 'login' ) ],
			[ 'P25', new StringValue( 'en' ) ],
			[ 'P21', new EntityIdValue( new ItemId( 'Q300' ) ) ],
		] );
		$item = new Item( new ItemId( 'Q100' ) );
		AccessEntries::applyUpdateStatements(
			$item,
			[ $this->fileEntry( 'Q200', [ 'public' => '1' ] ) ],
			$config,
			[ $old ]
		);
		$this->assertSame( 'Q300', $this->qualifierId( $item, 'P20', 'P21' ) );
		$statement = null;
		foreach ( $item->getStatements()->getByPropertyId( PropertyIdFactory::create( 'P20' ) ) as $candidate ) {
			$statement = $candidate;
			break;
		}
		$this->assertNotNull( $statement );
		$this->assertNotSame( $old, $statement );
		$this->assertSame( 'public', $this->qualifierString( $statement, 'P23' ) );
	}

	public function testApplyUpdateDropsExtractedTextWhenFileChanges(): void {
		$config = $this->accessConfig();
		$old = $this->accessStatement( 'P20', new EntityIdValue( new ItemId( 'Q200' ) ), [
			[ 'P23', new StringValue( 'public' ) ],
			[ 'P25', new StringValue( 'en' ) ],
			[ 'P21', new EntityIdValue( new ItemId( 'Q300' ) ) ],
		] );
		$item = new Item( new ItemId( 'Q100' ) );
		AccessEntries::applyUpdateStatements(
			$item,
			[ $this->fileEntry( 'Q201' ) ],
			$config,
			[ $old ]
		);
		$mainIds = [];
		foreach ( $item->getStatements()->getByPropertyId( PropertyIdFactory::create( 'P20' ) ) as $statement ) {
			$mainIds[] = $statement->getMainSnak()->getDataValue()->getEntityId()->getSerialization();
		}
		$this->assertSame( [ 'Q201' ], $mainIds );
		$this->assertSame( '', $this->qualifierId( $item, 'P20', 'P21' ) );
	}

	public function testApplyUpdateDropsRemovedEntry(): void {
		$config = $this->accessConfig();
		$old = $this->accessStatement( 'P20', new EntityIdValue( new ItemId( 'Q200' ) ), [
			[ 'P23', new StringValue( 'public' ) ],
			[ 'P25', new StringValue( 'en' ) ],
			[ 'P21', new EntityIdValue( new ItemId( 'Q300' ) ) ],
		] );
		$item = new Item( new ItemId( 'Q100' ) );
		AccessEntries::applyUpdateStatements( $item, [], $config, [ $old ] );
		$this->assertSame( 0, $item->getStatements()->count() );
	}

	public function testApplyUpdateKeepsUnchangedUrlStatementObject(): void {
		$config = $this->accessConfig();
		$old = $this->accessStatement( 'P30', new StringValue( 'https://example.org/x' ), [
			[ 'P23', new StringValue( 'public' ) ],
			[ 'P24', new StringValue( 'Source:A/archivedText' ) ],
		] );
		$item = new Item( new ItemId( 'Q100' ) );
		AccessEntries::applyUpdateStatements(
			$item,
			[ [
				'type' => 'url',
				'url' => 'https://example.org/x',
				'public' => '1',
				'archive' => '1',
				'archivedTitle' => 'Source:A/archivedText',
			] ],
			$config,
			[ $old ]
		);
		$statements = [];
		foreach ( $item->getStatements() as $statement ) {
			$statements[] = $statement;
		}
		$this->assertCount( 1, $statements );
		$this->assertSame( $old, $statements[0] );
	}

	private function qualifierString( Statement $statement, string $prop ): string {
		foreach ( $statement->getQualifiers() as $qualifier ) {
			if ( $qualifier->getPropertyId()->getSerialization() === $prop
				&& $qualifier->getDataValue() instanceof StringValue
			) {
				return (string)$qualifier->getDataValue()->getValue();
			}
		}
		return '';
	}

	public function testExtractedTextQualifierReadsTheServerManagedQualifier(): void {
		$config = $this->accessConfig();
		$source = new Item( new ItemId( 'Q100' ) );
		$source->getStatements()->addStatement( $this->accessStatement(
			'P20',
			new EntityIdValue( new ItemId( 'Q200' ) ),
			[
				[ 'P23', new StringValue( 'public' ) ],
				[ 'P21', new EntityIdValue( new ItemId( 'Q300' ) ) ],
			]
		) );
		$this->assertSame( 'Q300', AccessEntries::extractedTextQualifier( $source, $config, 'Q200' ) );
		$this->assertSame( '', AccessEntries::extractedTextQualifier( $source, $config, 'Q999' ) );
		$this->assertSame( '', AccessEntries::extractedTextQualifier( $source, $config, 'not-a-qid' ) );
	}

	public function testHttpUrlValidation(): void {
		$this->assertTrue( AccessEntries::isHttpUrl( 'https://example.org' ) );
		$this->assertTrue( AccessEntries::isHttpUrl( 'http://example.org' ) );
		$this->assertFalse( AccessEntries::isHttpUrl( 'ftp://example.org' ) );
		$this->assertFalse( AccessEntries::isHttpUrl( '' ) );
	}
}
