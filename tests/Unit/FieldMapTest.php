<?php

declare( strict_types = 1 );

namespace Tests\Unit;

use LibreScienceTools\LibreScienceToolsConfig;
use LibreScienceTools\Flow\SemanticEntityFieldMap;
use LibreScienceTools\Flow\SourceFieldMap;
use LibreScienceTools\Flow\SpecialContentFieldMap;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the entity-mode field maps (the API-module contracts).
 *
 * @license GPL-2.0-or-later
 */
class FieldMapTest extends TestCase {

	// ------------------------------------------------------------- source

	public function testSourceEveryClassHasAFieldSet(): void {
		foreach ( SourceFieldMap::CLASS_KEYS as $classKey ) {
			$this->assertNotEmpty(
				SourceFieldMap::fieldsForClass( $classKey ),
				"class $classKey has no fields"
			);
		}
	}

	public function testSourceAuthorsExposureMatchesTheContract(): void {
		// Regression: the "webpage rejects authors yet demands one" bug of
		// 2026-08-30 was a drifted field table. The legal texts expose no
		// authors — the court / jurisdiction carry the attribution; every
		// other class exposes them. Authors are OPTIONAL on create: title is
		// the only universally required field (a text of unknown authorship
		// is legitimate).
		$legal = [ 'legal-case', 'legislation', 'bill', 'treaty', 'law' ];
		foreach ( SourceFieldMap::CLASS_KEYS as $classKey ) {
			$exposes = SourceFieldMap::acceptsField( $classKey, 'authors' );
			$this->assertSame(
				!in_array( $classKey, $legal, true ),
				$exposes,
				"class $classKey authors exposure drifted"
			);
			$this->assertNotContains(
				'authors',
				SourceFieldMap::requiredOnCreate( $classKey ),
				"class $classKey must not require authors"
			);
		}
	}

	public function testSourceEveryClassExposesLanguage(): void {
		// Every non-law source class carries the language field group: the
		// primary `language`, the `additionalLanguages` list, the
		// `otherLanguage` free text and the SEPARATE `labelLanguage` term
		// language. `law`'s language is INHERITED from the parent legislation
		// (never a statement, never a form field).
		$group = [ 'language', 'additionalLanguages', 'otherLanguage', 'labelLanguage' ];
		foreach ( SourceFieldMap::CLASS_KEYS as $classKey ) {
			if ( $classKey === 'law' ) {
				foreach ( $group as $field ) {
					$this->assertFalse(
						SourceFieldMap::acceptsField( $classKey, $field ),
						"law must NOT expose the $field field (it is inherited)"
					);
				}
				continue;
			}
			foreach ( $group as $field ) {
				$this->assertTrue(
					SourceFieldMap::acceptsField( $classKey, $field ),
					"class $classKey must expose the $field field"
				);
			}
		}
		foreach ( $group as $field ) {
			$this->assertContains( $field, SourceFieldMap::ALL_FIELDS );
		}
	}

	public function testSourceRequiredOnCreateIsTitlePlusParentOnly(): void {
		foreach ( SourceFieldMap::CLASS_KEYS as $classKey ) {
			if ( $classKey === 'law' ) {
				// A legal provision has no title: reference code + content +
				// parent are required instead.
				$this->assertSame(
					[ 'referenceCode', 'content', 'parent' ],
					SourceFieldMap::requiredOnCreate( $classKey )
				);
				continue;
			}
			$required = SourceFieldMap::requiredOnCreate( $classKey );
			$this->assertContains( 'title', $required, "class $classKey must require a title" );
			$this->assertSame(
				SourceFieldMap::isChildClass( $classKey ),
				in_array( 'parent', $required, true ),
				"class $classKey parent requirement drifted"
			);
		}
	}

	public function testSourceLawClassContract(): void {
		// The law class (a legal provision, child of legislation): a
		// monolingual clause payload + reference code + added translations,
		// no title / authors / language.
		$this->assertContains( 'law', SourceFieldMap::CLASS_KEYS );
		$fields = SourceFieldMap::fieldsForClass( 'law' );
		foreach ( [ 'referenceCode', 'content', 'translations', 'parent', 'description' ] as $field ) {
			$this->assertContains( $field, $fields, "law must expose $field" );
		}
		foreach ( [ 'title', 'authors', 'language', 'additionalLanguages', 'labelLanguage' ] as $field ) {
			$this->assertNotContains( $field, $fields, "law must NOT expose $field" );
		}
		$this->assertSame( 'legislation', SourceFieldMap::PARENT_CLASS['law'] );
		foreach ( [ 'referenceCode', 'content', 'translations' ] as $field ) {
			$this->assertContains( $field, SourceFieldMap::ALL_FIELDS );
		}
	}

	public function testSourceTranscriptClassContract(): void {
		// A transcript is metadata-only: title, description, language group,
		// author, year and access — the transcript itself is the access
		// resource. No publisher/URL/Wikidata field.
		$this->assertContains( 'transcript', SourceFieldMap::CLASS_KEYS );
		$fields = SourceFieldMap::fieldsForClass( 'transcript' );
		foreach (
			[ 'title', 'description', 'language', 'additionalLanguages', 'otherLanguage',
				'labelLanguage', 'authors', 'year', 'accessUrl' ] as $field
		) {
			$this->assertContains( $field, $fields, "transcript must expose $field" );
		}
		foreach ( [ 'publisher', 'url', 'wikidataId' ] as $field ) {
			$this->assertNotContains( $field, $fields, "transcript must NOT expose $field" );
		}
		$this->assertSame( [ 'title' ], SourceFieldMap::requiredOnCreate( 'transcript' ) );
	}

	public function testSourceTextCatchAllClass(): void {
		$this->assertContains( 'text', SourceFieldMap::CLASS_KEYS );
		$fields = SourceFieldMap::fieldsForClass( 'text' );
		$this->assertContains( 'title', $fields );
		$this->assertContains( 'authors', $fields );
		$this->assertNotContains( 'publisher', $fields );
		$this->assertSame( [ 'title' ], SourceFieldMap::requiredOnCreate( 'text' ) );
	}

	public function testKeywordsAreExposedAsAPageProseApiField(): void {
		foreach ( [ 'scholarly-article', 'book', 'webpage', 'video', 'youtube-video' ] as $classKey ) {
			$this->assertContains( 'keywords', SourceFieldMap::fieldsForClass( $classKey ), $classKey );
			$this->assertContains( 'keywordsProvenance', SourceFieldMap::fieldsForClass( $classKey ), $classKey );
		}
		$this->assertNotContains( 'keywords', SourceFieldMap::fieldsForClass( 'song' ) );
		$schemas = SourceFieldMap::fieldSchemas();
		$this->assertArrayHasKey( 'keywords', $schemas );
		$this->assertArrayHasKey( 'keywordsProvenance', $schemas );
	}

	public function testSourceBookExcerptExposesDoi(): void {
		// A book chapter carries its own DOI (the parent book keeps its ISBN):
		// the chapter record's DOI must be a field of the class, exposed by the
		// contract like on a scholarly article.
		$this->assertTrue( SourceFieldMap::acceptsField( 'book-excerpt', 'doi' ) );
		$this->assertContains( 'doi', SourceFieldMap::fieldsForClass( 'book-excerpt' ) );
		$schemas = SourceFieldMap::fieldSchemas();
		$this->assertArrayHasKey( 'doi', $schemas );
		$this->assertStringContainsString( 'book-excerpt', (string)$schemas['doi']['description'] );
		// Required fields stay untouched: the DOI is optional metadata.
		$this->assertSame( [ 'title', 'parent' ], SourceFieldMap::requiredOnCreate( 'book-excerpt' ) );
	}

	public function testSourceTableOfContentsField(): void {
		// Long-content source classes expose the optional multiline table of
		// contents field; short/structured classes do not.
		$long = [
			'book', 'book-excerpt', 'scholarly-article', 'conference-paper',
			'report', 'document', 'thesis', 'manuscript', 'transcript',
			'legislation', 'bill', 'treaty', 'video', 'film', 'youtube-video',
			'interview', 'presentation', 'text',
		];
		foreach ( $long as $classKey ) {
			$this->assertTrue(
				SourceFieldMap::acceptsField( $classKey, 'tableOfContents' ),
				"class $classKey must expose the tableOfContents field"
			);
		}
		foreach ( [ 'website', 'webpage', 'song', 'youtube-channel', 'patent', 'legal-case', 'map', 'dataset', 'law', 'newspaper-article', 'magazine-article' ] as $classKey ) {
			$this->assertFalse(
				SourceFieldMap::acceptsField( $classKey, 'tableOfContents' ),
				"class $classKey must not expose the tableOfContents field"
			);
		}
		$this->assertContains( 'tableOfContents', SourceFieldMap::ALL_FIELDS );
		$this->assertArrayHasKey( 'tableOfContents', SourceFieldMap::fieldSchemas() );
	}

	public function testSourceInternationalFieldIsLegalOnly(): void {
		foreach ( [ 'legal-case', 'legislation', 'bill', 'treaty' ] as $classKey ) {
			$this->assertTrue(
				SourceFieldMap::acceptsField( $classKey, 'international' ),
				"class $classKey must expose the international marker"
			);
		}
		foreach ( [ 'book', 'text', 'website', 'dataset' ] as $classKey ) {
			$this->assertFalse(
				SourceFieldMap::acceptsField( $classKey, 'international' ),
				"class $classKey must not expose the international marker"
			);
		}
	}

	public function testSourceClassFieldsAreFromTheVocabulary(): void {
		foreach ( SourceFieldMap::CLASS_KEYS as $classKey ) {
			foreach ( SourceFieldMap::fieldsForClass( $classKey ) as $field ) {
				$this->assertContains(
					$field,
					SourceFieldMap::ALL_FIELDS,
					"class $classKey lists unknown field $field"
				);
			}
		}
	}

	public function testSourceRequiredOnCreateIsSubsetOfExposedFields(): void {
		foreach ( SourceFieldMap::CLASS_KEYS as $classKey ) {
			foreach ( SourceFieldMap::requiredOnCreate( $classKey ) as $field ) {
				$this->assertTrue(
					SourceFieldMap::acceptsField( $classKey, $field ),
					"class $classKey requires $field but does not expose it"
				);
			}
		}
	}

	public function testSourceChildClassesRequireParent(): void {
		foreach ( SourceFieldMap::PARENT_CLASS as $child => $parent ) {
			$this->assertContains( 'parent', SourceFieldMap::requiredOnCreate( $child ) );
			$this->assertContains( $parent, SourceFieldMap::CLASS_KEYS );
		}
	}

	public function testSourceBookExcerptDoesNotRequireAuthors(): void {
		$this->assertNotContains( 'authors', SourceFieldMap::requiredOnCreate( 'book-excerpt' ) );
	}

	public function testSourceEntityTypedFieldsAreInTheVocabulary(): void {
		foreach ( [ 'authors', 'publisher', 'journal', 'parent', 'court' ] as $field ) {
			$this->assertContains( $field, SourceFieldMap::ALL_FIELDS );
			$this->assertTrue( SourceFieldMap::isEntityTyped( $field ) );
		}
	}

	// ----------------------------------------------------- special content

	public function testSpecialContentKindsAndFields(): void {
		foreach ( SpecialContentFieldMap::KINDS as $kind ) {
			$this->assertNotEmpty( SpecialContentFieldMap::fieldsForKind( $kind ) );
			foreach ( SpecialContentFieldMap::fieldsForKind( $kind ) as $field ) {
				$this->assertContains( $field, SpecialContentFieldMap::ALL_FIELDS );
			}
			foreach ( SpecialContentFieldMap::requiredOnCreate( $kind ) as $field ) {
				$this->assertTrue( SpecialContentFieldMap::acceptsField( $kind, $field ) );
			}
		}
		// A quotation needs an author OR a source; the either-or rule is the
		// separate requiredAnyOf contract (the flow service enforces it).
		$this->assertNotContains( 'attributedTo', SpecialContentFieldMap::requiredOnCreate( 'quotation' ) );
		$this->assertSame(
			[ [ 'attributedTo', 'source' ] ],
			SpecialContentFieldMap::requiredAnyOf( 'quotation' )
		);
		foreach ( SpecialContentFieldMap::requiredAnyOf( 'quotation' ) as $group ) {
			foreach ( $group as $field ) {
				$this->assertTrue( SpecialContentFieldMap::acceptsField( 'quotation', $field ) );
			}
		}
		$this->assertSame( [], SpecialContentFieldMap::requiredAnyOf( 'math' ) );
	}

	public function testSpecialContentKindsResolveToConfigKeys(): void {
		// Regression (2026-11-19): action=addspecialcontent-fields reported
		// the `code-snippet` kind with no classItemId/payloadPropertyId,
		// because the module indexed the config maps by the public kind name
		// while the config keys it `code`. Every API kind must resolve —
		// through formKey() — to a kind the config knows, or the discovery
		// endpoint silently drops its class and payload property.
		foreach ( SpecialContentFieldMap::KINDS as $kind ) {
			$configKey = SpecialContentFieldMap::formKey( $kind );
			$this->assertContains(
				$configKey,
				LibreScienceToolsConfig::KINDS,
				"kind $kind resolves to config key '$configKey' the config does not know"
			);
		}
	}

	public function testSpecialContentNoteIsMathOnly(): void {
		$this->assertTrue( SpecialContentFieldMap::acceptsField( 'math', 'note' ) );
		$this->assertUnableForNonMath( 'note' );
		$this->assertNotContains( 'note', SpecialContentFieldMap::requiredOnCreate( 'math' ) );
	}

	public function testSpecialContentPreNoteIsMathOnly(): void {
		$this->assertContains( 'preNote', SpecialContentFieldMap::ALL_FIELDS );
		$this->assertTrue( SpecialContentFieldMap::acceptsField( 'math', 'preNote' ) );
		$this->assertUnableForNonMath( 'preNote' );
		$this->assertNotContains( 'preNote', SpecialContentFieldMap::requiredOnCreate( 'math' ) );
	}

	private function assertUnableForNonMath( string $field ): void {
		$this->assertFalse( SpecialContentFieldMap::acceptsField( 'quotation', $field ) );
		$this->assertFalse( SpecialContentFieldMap::acceptsField( 'code-snippet', $field ) );
	}

	public function testSpecialContentTranslationsIsQuotationOnly(): void {
		$this->assertContains( 'translations', SpecialContentFieldMap::ALL_FIELDS );
		$this->assertTrue( SpecialContentFieldMap::acceptsField( 'quotation', 'translations' ) );
		$this->assertFalse( SpecialContentFieldMap::acceptsField( 'math', 'translations' ) );
		$this->assertFalse( SpecialContentFieldMap::acceptsField( 'code-snippet', 'translations' ) );
		$this->assertNotContains( 'translations', SpecialContentFieldMap::requiredOnCreate( 'quotation' ) );
	}

	// ----------------------------------------------------- semantic entity

	public function testSemanticEntityKindsAndFields(): void {
		foreach ( SemanticEntityFieldMap::KINDS as $kind ) {
			$this->assertNotEmpty( SemanticEntityFieldMap::fieldsForKind( $kind ) );
			foreach ( SemanticEntityFieldMap::fieldsForKind( $kind ) as $field ) {
				$this->assertContains( $field, SemanticEntityFieldMap::ALL_FIELDS );
			}
			foreach ( SemanticEntityFieldMap::requiredOnCreate( $kind ) as $field ) {
				$this->assertTrue( SemanticEntityFieldMap::acceptsField( $kind, $field ) );
			}
		}
		$this->assertContains( 'givenName', SemanticEntityFieldMap::requiredOnCreate( 'person' ) );
		$this->assertContains( 'instanceOf', SemanticEntityFieldMap::requiredOnCreate( 'other' ) );
		$this->assertContains( 'developer', SemanticEntityFieldMap::fieldsForKind( 'software' ) );
	}

	public function testSemanticEntityFictionalCharacterAliasIsKindScoped(): void {
		$this->assertTrue( SemanticEntityFieldMap::acceptsField( 'fictional-character', 'alias' ) );
		$this->assertFalse( SemanticEntityFieldMap::isEntityTyped( 'alias' ) );
		$this->assertNotContains( 'alias', SemanticEntityFieldMap::requiredOnCreate( 'fictional-character' ) );
		foreach ( [ 'person', 'software', 'collective', 'other' ] as $kind ) {
			$this->assertFalse(
				SemanticEntityFieldMap::acceptsField( $kind, 'alias' ),
				"kind $kind must not accept the alias field"
			);
		}
	}
}
