<?php

declare( strict_types = 1 );

namespace Tests\Unit\Spec;

use LibreScienceTools\Spec\SourceMediaPrune;
use PHPUnit\Framework\TestCase;

/**
 * @covers \LibreScienceTools\Spec\SourceMediaPrune
 * @license GPL-2.0-or-later
 */
final class SourceMediaPruneTest extends TestCase {

	public function testReferencedIdsExtractsCanonicalMediaTokens(): void {
		$text = "Intro\n\n"
			. "![Figure 1.1 caption](media/fig-1-1)\n"
			. "![Table 2.1: results](media/tab-2-1)\n"
			. "Repeated ![Figure 1.1 caption](media/fig-1-1)\n"
			. "Not a token: `media/fig-9-9` and [link](media/fig-8-8)\n"
			. "Invalid id: ![x](media/Bad_Id)\n";
		$this->assertSame(
			[ 'fig-1-1' => true, 'tab-2-1' => true ],
			SourceMediaPrune::referencedIds( $text )
		);
	}

	public function testReferencedIdsReturnsEmptyWhenThereIsNoToken(): void {
		$this->assertSame( [], SourceMediaPrune::referencedIds( 'plain text only' ) );
		$this->assertSame( [], SourceMediaPrune::referencedIds( '' ) );
	}

	public function testSelectDeletesUnreferencedEntriesAndKeepsReferencedOnes(): void {
		$entries = [
			$this->entry( 'tab-1', 'png', 1, 10 ),
			$this->entry( 'fig-1', 'png', 2, 20 ),
			$this->entry( 'fig-2', 'png', 3, 30 ),
		];
		$selection = SourceMediaPrune::select( $entries, [ 'fig-2' => true ] );
		$this->assertSame(
			[ 'File:Some Work media fig-2.png' ],
			array_column( $selection['keep'], 'titleText' )
		);
		$this->assertSame(
			[ 'File:Some Work media fig-1.png', 'File:Some Work media tab-1.png' ],
			array_column( $selection['delete'], 'titleText' )
		);
	}

	public function testSelectKeepsTheNewestUploadOfADuplicateId(): void {
		$stale = $this->entry( 'fig-1-1', 'png', 20261229220606, 100 );
		$current = $this->entry( 'fig-1-1', 'jpeg', 20261230094157, 200 );
		$selection = SourceMediaPrune::select(
			[ $stale, $current ],
			[ 'fig-1-1' => true ]
		);
		$this->assertSame( [ $current ], $selection['keep'] );
		$this->assertSame( [ $stale ], $selection['delete'] );
	}

	public function testSelectTieBreaksOnExtensionThenTitle(): void {
		$png = $this->entry( 'fig-1-1', 'png', 500, 1 );
		$jpeg = $this->entry( 'fig-1-1', 'jpeg', 500, 1 );
		$selection = SourceMediaPrune::select(
			[ $png, $jpeg ],
			[ 'fig-1-1' => true ]
		);
		$this->assertSame( [ $jpeg ], $selection['keep'] );
		$this->assertSame( [ $png ], $selection['delete'] );
	}

	public function testSelectTreatsEveryEntryAsStaleWithoutReferences(): void {
		$entries = [
			$this->entry( 'fig-1', 'png', 1, 10 ),
			$this->entry( 'fig-1', 'jpeg', 2, 20 ),
		];
		$selection = SourceMediaPrune::select( $entries, [] );
		$this->assertSame( [], $selection['keep'] );
		$this->assertCount( 2, $selection['delete'] );
	}

	/** @return array{id:string,extension:string,timestamp:int,bytes:int,titleText:string} */
	private function entry( string $id, string $extension, int $timestamp, int $bytes ): array {
		return [
			'id' => $id,
			'extension' => $extension,
			'timestamp' => $timestamp,
			'bytes' => $bytes,
			'titleText' => 'File:Some Work media ' . $id . '.' . $extension,
		];
	}
}
