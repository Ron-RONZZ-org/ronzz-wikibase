<?php

declare( strict_types = 1 );

namespace WikibaseCitation;

/**
 * Serializes CSL-JSON into a RIS entry. Pure PHP — no dependencies, so it is
 * unit-testable standalone. Deterministic (issue #6 §7: RIS is one of the five
 * citation styles).
 *
 * Covers the bibliographic fields the converter produces: authors, title,
 * container, publisher, year, volume, issue, start/end pages, DOI, ISBN,
 * language, URL, number and the legal fields (authority → A2, jurisdiction
 * note, section → M2).
 *
 * @license GPL-2.0-or-later
 */
class RisSerializer {

	private const TYPE_MAP = [
		'article' => 'JOUR',
		'article-journal' => 'JOUR',
		'article-magazine' => 'MGZN',
		'article-newspaper' => 'NEWS',
		'book' => 'BOOK',
		'chapter' => 'CHAP',
		'paper-conference' => 'CONF',
		'webpage' => 'ELEC',
		'software' => 'COMP',
		'thesis' => 'THES',
		'report' => 'RPRT',
		'motion_picture' => 'VIDEO',
		'song' => 'MUSIC',
		'speech' => 'SLIDE',
		'interview' => 'GEN',
		'map' => 'MAP',
		'dataset' => 'DATA',
		'document' => 'GEN',
		'manuscript' => 'MANSCPT',
		'patent' => 'PAT',
		'legal_case' => 'CASE',
		'legislation' => 'LEGAL',
		'bill' => 'BILL',
		'treaty' => 'LEGAL',
		'legal provision' => 'LEGAL',
	];

	/** CSL types whose `container-title` is the serial (JO) title. */
	private const SERIAL_TYPES = [
		'article', 'article-journal', 'article-magazine', 'article-newspaper',
	];

	public function serialize( array $csl ): string {
		$type = (string)( $csl['type'] ?? 'article' );
		$lines = [ 'TY  - ' . $this->entryType( $type ) ];

		if ( isset( $csl['author'] ) && is_array( $csl['author'] ) ) {
			foreach ( $csl['author'] as $author ) {
				$lines[] = 'AU  - ' . $this->formatName( $author );
			}
		}
		if ( isset( $csl['editor'] ) && is_array( $csl['editor'] ) ) {
			foreach ( $csl['editor'] as $editor ) {
				$lines[] = 'A2  - ' . $this->formatName( $editor );
			}
		}
		if ( isset( $csl['title'] ) && $csl['title'] !== '' ) {
			$lines[] = 'TI  - ' . (string)$csl['title'];
		}
		$container = $csl['container-title'] ?? null;
		if ( is_string( $container ) && $container !== '' ) {
			$containerTag = in_array( $type, self::SERIAL_TYPES, true ) ? 'JO' : 'T2';
			$lines[] = $containerTag . '  - ' . $container;
		}
		if ( isset( $csl['issued']['date-parts'][0][0] ) ) {
			$lines[] = 'PY  - ' . (string)$csl['issued']['date-parts'][0][0];
		} elseif ( isset( $csl['issued']['literal'] ) ) {
			$lines[] = 'PY  - ' . (string)$csl['issued']['literal'];
		}
		$this->addLine( $lines, 'PB', $csl['publisher'] ?? null );
		$this->addLine( $lines, 'VL', $csl['volume'] ?? null );
		$this->addLine( $lines, 'IS', $csl['issue'] ?? null );
		$this->addPages( $lines, $csl['page'] ?? null );
		$this->addLine( $lines, 'DO', $csl['DOI'] ?? null );
		$this->addLine( $lines, 'SN', $csl['ISBN'] ?? null );
		$this->addLine( $lines, 'LA', $csl['language'] ?? null );
		$this->addLine( $lines, 'UR', $csl['URL'] ?? null );
		$this->addLine( $lines, 'M1', $csl['number'] ?? null );
		$this->addLine( $lines, 'M2', $csl['section'] ?? null );
		$this->addLine( $lines, 'A2', $csl['authority'] ?? null );
		if ( isset( $csl['jurisdiction'] ) && is_string( $csl['jurisdiction'] ) && $csl['jurisdiction'] !== '' ) {
			$lines[] = 'N1  - Jurisdiction: ' . $csl['jurisdiction'];
		}

		$lines[] = 'ER  - ';
		return implode( "\n", $lines );
	}

	/**
	 * @param string[] $lines
	 */
	private function addLine( array &$lines, string $tag, $value ): void {
		if ( is_string( $value ) && $value !== '' ) {
			$lines[] = $tag . '  - ' . $value;
		}
	}

	/**
	 * Pages become RIS SP (start) / EP (end) when a range is given, else SP.
	 *
	 * @param string[] $lines
	 */
	private function addPages( array &$lines, $page ): void {
		if ( !is_string( $page ) || trim( $page ) === '' ) {
			return;
		}
		$page = trim( $page );
		if ( preg_match( '/^(.*?)\s*[-–—]\s*(.*)$/u', $page, $m ) === 1
			&& $m[1] !== '' && $m[2] !== ''
		) {
			$lines[] = 'SP  - ' . $m[1];
			$lines[] = 'EP  - ' . $m[2];
			return;
		}
		$lines[] = 'SP  - ' . $page;
	}

	private function entryType( string $cslType ): string {
		return self::TYPE_MAP[$cslType] ?? 'GEN';
	}

	private function formatName( array $author ): string {
		if ( isset( $author['literal'] ) ) {
			return (string)$author['literal'];
		}
		$family = (string)( $author['family'] ?? '' );
		$given = (string)( $author['given'] ?? '' );
		if ( $family !== '' && $given !== '' ) {
			return "$family, $given";
		}
		return $family ?: $given;
	}
}
