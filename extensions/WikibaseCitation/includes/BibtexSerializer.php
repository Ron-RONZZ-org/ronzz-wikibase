<?php

declare( strict_types = 1 );

namespace WikibaseCitation;

/**
 * Serializes CSL-JSON into a BibTeX entry. Pure PHP — no dependencies, so it
 * is unit-testable standalone. Deterministic; unknown CSL types map to
 * @misc (issue #6 §7: BibTeX is one of the five citation styles).
 *
 * Covers the full set of fields the converter produces: authors, title,
 * container (journal / booktitle), publisher, issued year, volume, issue /
 * number, page range, total pages (`pagetotal`), DOI, ISBN, URL, language,
 * section and the legal fields (authority → institution, jurisdiction →
 * address).
 *
 * @license GPL-2.0-or-later
 */
class BibtexSerializer {

	private const TYPE_MAP = [
		'article' => 'article',
		'article-journal' => 'article',
		'article-magazine' => 'article',
		'article-newspaper' => 'article',
		'book' => 'book',
		'chapter' => 'incollection',
		'paper-conference' => 'inproceedings',
		'webpage' => 'misc',
		'software' => 'software',
		'thesis' => 'phdthesis',
		'report' => 'techreport',
		'manuscript' => 'unpublished',
		'motion_picture' => 'misc',
		'song' => 'misc',
		'speech' => 'misc',
		'interview' => 'misc',
		'map' => 'misc',
		'dataset' => 'misc',
		'document' => 'misc',
		'patent' => 'misc',
		'legal_case' => 'misc',
		'legislation' => 'misc',
		'bill' => 'misc',
		'treaty' => 'misc',
		'legal provision' => 'misc',
	];

	public function serialize( array $csl ): string {
		$type = (string)( $csl['type'] ?? 'misc' );
		$entryType = $this->entryType( $type );
		$key = $this->entryKey( $csl );

		$fields = [];
		if ( isset( $csl['author'] ) && is_array( $csl['author'] ) ) {
			$names = [];
			foreach ( $csl['author'] as $author ) {
				$names[] = $this->formatName( $author );
			}
			if ( $names !== [] ) {
				$fields['author'] = implode( ' and ', $names );
			}
		}
		if ( isset( $csl['editor'] ) && is_array( $csl['editor'] ) ) {
			$names = [];
			foreach ( $csl['editor'] as $editor ) {
				$names[] = $this->formatName( $editor );
			}
			if ( $names !== [] ) {
				$fields['editor'] = implode( ' and ', $names );
			}
		}
		$this->addText( $fields, 'title', $csl['title'] ?? null );
		$containerField = $entryType === 'inproceedings' || $entryType === 'incollection'
			? 'booktitle'
			: 'journal';
		$this->addText( $fields, $containerField, $csl['container-title'] ?? null );
		$this->addText( $fields, 'publisher', $csl['publisher'] ?? null );
		$year = $this->year( $csl );
		if ( $year !== null ) {
			$fields['year'] = (string)$year;
		}
		$this->addText( $fields, 'volume', $csl['volume'] ?? null );
		// BibTeX `number` is the issue; a case / legislation / report number
		// fills it when no issue is present.
		if ( isset( $csl['issue'] ) && $csl['issue'] !== '' ) {
			$fields['number'] = (string)$csl['issue'];
		} elseif ( isset( $csl['number'] ) && $csl['number'] !== '' ) {
			$fields['number'] = (string)$csl['number'];
		}
		$this->addText( $fields, 'pages', $csl['page'] ?? null );
		$this->addText( $fields, 'pagetotal', $csl['number-of-pages'] ?? null );
		$this->addText( $fields, 'doi', $csl['DOI'] ?? null );
		$this->addText( $fields, 'isbn', $csl['ISBN'] ?? null );
		$this->addText( $fields, 'url', $csl['URL'] ?? null );
		$this->addText( $fields, 'language', $csl['language'] ?? null );
		$this->addText( $fields, 'section', $csl['section'] ?? null );
		$this->addText( $fields, 'institution', $csl['authority'] ?? null );
		$this->addText( $fields, 'address', $csl['jurisdiction'] ?? null );

		$lines = [ "@$entryType{" . $key . ',' ];
		foreach ( $fields as $name => $value ) {
			$lines[] = '  ' . $name . ' = {' . $this->brace( $value ) . '},';
		}
		$lines[] = '}';
		return implode( "\n", $lines );
	}

	private function addText( array &$fields, string $name, $value ): void {
		if ( is_string( $value ) && $value !== '' ) {
			$fields[$name] = $value;
		}
	}

	private function entryType( string $cslType ): string {
		return self::TYPE_MAP[$cslType] ?? 'misc';
	}

	private function entryKey( array $csl ): string {
		$parts = [];
		if ( isset( $csl['author'][0]['literal'] ) ) {
			$parts[] = preg_replace( '/[^A-Za-z]/', '', (string)$csl['author'][0]['literal'] );
		} elseif ( isset( $csl['author'][0]['family'] ) ) {
			$parts[] = preg_replace( '/[^A-Za-z]/', '', (string)$csl['author'][0]['family'] );
		}
		$year = $this->year( $csl );
		if ( $year !== null ) {
			$parts[] = (string)$year;
		}
		if ( isset( $csl['title'] ) ) {
			$parts[] = substr( preg_replace( '/[^A-Za-z0-9]/', '', (string)$csl['title'] ), 0, 20 );
		}
		$key = implode( '', $parts );
		return $key === '' ? 'item' : $key;
	}

	private function formatName( array $author ): string {
		if ( isset( $author['literal'] ) ) {
			return $this->brace( (string)$author['literal'] );
		}
		$family = (string)( $author['family'] ?? '' );
		$given = (string)( $author['given'] ?? '' );
		if ( $family !== '' && $given !== '' ) {
			return $this->brace( "$family, $given" );
		}
		return $this->brace( $family ?: $given );
	}

	private function year( array $csl ): ?int {
		if ( isset( $csl['issued']['date-parts'][0][0] ) ) {
			return (int)$csl['issued']['date-parts'][0][0];
		}
		return null;
	}

	/**
	 * Protects braces inside field values (BibTeX brace balancing).
	 */
	private function brace( string $value ): string {
		return str_replace( [ '{', '}' ], [ '\{', '\}' ], $value );
	}
}
