<?php

declare( strict_types = 1 );

namespace Tests\Unit\Law;

use EmbeddableContent\Store\LawStore;
use PHPUnit\Framework\TestCase;

/**
 * Pure helpers behind the law-corpus search.
 *
 * @license GPL-2.0-or-later
 */
class LawSearchTest extends TestCase {

	public function testNormalizeReferenceStripsTheHumanPrefix(): void {
		$this->assertSame( '24', LawStore::normalizeReference( 'Article 24' ) );
		$this->assertSame( '24', LawStore::normalizeReference( 'Art. 24' ) );
		$this->assertSame( 'L111-1', LawStore::normalizeReference( 'L 111-1' ) );
		$this->assertSame( 'L111-1', LawStore::normalizeReference( 'L_111-1' ) );
		$this->assertSame( '17', LawStore::normalizeReference( '17' ) );
	}

	public function testBuildLawSearchTextJoinsTheSearchableFields(): void {
		$text = LawStore::buildLawSearchText( [
			'law_key' => '32016R0679',
			'title' => 'Regulation (EU) 2016/679',
			'short_title' => 'General Data Protection Regulation',
			'number' => '32016R0679',
			'nor' => null,
		] );
		$this->assertSame(
			'Regulation (EU) 2016/679 General Data Protection Regulation 32016R0679 32016R0679',
			$text
		);
	}

	public function testBuildLawSearchTextIgnoresEmptyFields(): void {
		$this->assertSame( 'Code civil LEGITEXT000006070721', LawStore::buildLawSearchText( [
			'title' => 'Code civil',
			'short_title' => '',
			'law_key' => 'LEGITEXT000006070721',
			'number' => null,
			'nor' => '',
		] ) );
	}
}
