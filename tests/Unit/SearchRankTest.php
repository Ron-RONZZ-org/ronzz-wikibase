<?php

declare( strict_types = 1 );

namespace Tests\Unit;

use EmbeddableContent\Search\SearchRank;
use PHPUnit\Framework\TestCase;

/**
 * The entity-search relevance ranking (Plan C): tiered match quality and the
 * fuzzy edit-distance tie-break. Pure PHP — no database.
 *
 * @covers \EmbeddableContent\Search\SearchRank
 * @license GPL-2.0-or-later
 */
final class SearchRankTest extends TestCase {

	public function testExactLabelOutranksPrefixAndContains(): void {
		$this->assertSame( 100, SearchRank::score( 'ring', 'ring', [
			[ 'text' => 'ring', 'typeId' => SearchRank::TYPE_LABEL ],
		] ) );
		$this->assertSame( 80, SearchRank::score( 'ring', 'ringing', [
			[ 'text' => 'ringing', 'typeId' => SearchRank::TYPE_LABEL ],
		] ) );
		$this->assertSame( 60, SearchRank::score( 'ring', '2.2 rings', [
			[ 'text' => '2.2 rings', 'typeId' => SearchRank::TYPE_LABEL ],
		] ) );
	}

	public function testAliasAndDescriptionTiers(): void {
		$this->assertSame( 50, SearchRank::score( 'ring', 'other', [
			[ 'text' => 'ring', 'typeId' => SearchRank::TYPE_ALIAS ],
		] ) );
		$this->assertSame( 40, SearchRank::score( 'ring', 'other', [
			[ 'text' => 'ringing', 'typeId' => SearchRank::TYPE_ALIAS ],
		] ) );
		$this->assertSame( 30, SearchRank::score( 'ring', 'other', [
			[ 'text' => '2.2 rings', 'typeId' => SearchRank::TYPE_ALIAS ],
		] ) );
		$this->assertSame( 10, SearchRank::score( 'ring', 'other', [
			[ 'text' => 'a ring', 'typeId' => SearchRank::TYPE_DESCRIPTION ],
		] ) );
	}

	public function testBestRowWinsAcrossTypes(): void {
		$this->assertSame( 80, SearchRank::score( 'ring', 'ringing', [
			[ 'text' => 'ringing', 'typeId' => SearchRank::TYPE_ALIAS ],
			[ 'text' => 'ringing', 'typeId' => SearchRank::TYPE_LABEL ],
		] ) );
	}

	public function testExactLabelViaAliasStillScoresTop(): void {
		// The match arrived through an alias row, but the resolved label is
		// the term itself — the strongest signal.
		$this->assertSame( 100, SearchRank::score( 'ring', 'ring', [
			[ 'text' => 'ringing', 'typeId' => SearchRank::TYPE_ALIAS ],
		] ) );
	}

	public function testCaseInsensitiveAndTrimmed(): void {
		$this->assertSame( 100, SearchRank::score( '  RING ', ' ring ', [
			[ 'text' => 'Ring', 'typeId' => SearchRank::TYPE_LABEL ],
		] ) );
	}

	public function testDistancePrefersClosest(): void {
		$this->assertSame( 1, SearchRank::distance( [ [ 'distance' => 2 ], [ 'distance' => 1 ] ] ) );
		// A direct CONTAINS row carries no distance: 0 (the best).
		$this->assertSame( 0, SearchRank::distance( [ [ 'itemId' => 1 ] ] ) );
	}

}
