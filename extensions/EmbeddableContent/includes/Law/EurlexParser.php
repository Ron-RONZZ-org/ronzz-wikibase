<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Law;

use DOMDocument;
use DOMElement;
use DOMNode;
use XMLReader;

/**
 * EUR-Lex Formex 4/5 parser for the in-force sector-3 dump.
 *
 * One work is one ACT document plus zero or more ANNEX documents (a long act
 * such as the AI Act is split this way). The unit is an article; annexes and
 * the recitals become rows too, so every citable part of the act is stored.
 *
 * The ACT is streamed with XMLReader (the largest content file is ~90 MB);
 * each ARTICLE is parsed as a small DOM. No text table is joined or copied.
 *
 * @license GPL-2.0-or-later
 */
final class EurlexParser {

	/**
	 * Common short names that are not in the official title. They are
	 * appended to the short title so the FULLTEXT index can find "GDPR"
	 * as well as "General Data Protection Regulation".
	 */
	private const SHORT_NAME_ALIASES = [
		'32016R0679' => 'GDPR',
		'32022R2065' => 'DSA',
		'32022R1925' => 'DMA',
		'32022L2555' => 'NIS2',
		'32024R1689' => 'AI Act',
	];

	/**
	 * @param array<int,array{path:string,xml:string}> $documents the work's XML files
	 * @param array<string,mixed> $meta celex/eli/in_force from the Cellar metadata
	 * @return array{law:array<string,mixed>,sections:array<int,array<string,mixed>>,articles:array<int,array<string,mixed>>}|null
	 */
	public function parseWork( array $documents, array $meta ): ?array {
		$celex = trim( (string)( $meta['celex'] ?? '' ) );
		if ( $celex === '' ) {
			return null;
		}
		$act = null;
		$annexes = [];
		foreach ( $documents as $document ) {
			$head = ltrim( substr( $document['xml'], 0, 512 ) );
			if ( str_contains( $head, '<ACT' ) ) {
				$act = $document;
			} elseif ( str_contains( $head, '<ANNEX' ) ) {
				$annexes[] = $document;
			}
		}
		if ( $act === null ) {
			return null;
		}
		$parsed = $this->parseAct( $act['xml'], $meta );
		if ( $parsed === null ) {
			return null;
		}
		$articles = $parsed['articles'];
		if ( $parsed['preamble'] !== '' ) {
			$articles[] = $this->row( $celex, 'preamble', $celex . '#preamble', $parsed['preamble'], $parsed['law'] );
		}
		$annexNumber = 0;
		foreach ( $annexes as $annex ) {
			$annexNumber++;
			$row = $this->parseAnnex( $annex['xml'], $celex, $annexNumber, $parsed['law'] );
			if ( $row !== null ) {
				$articles[] = $row;
			}
		}
		return [
			'law' => $parsed['law'],
			'sections' => [],
			'articles' => $articles,
		];
	}

	/**
	 * @param array<string,mixed> $meta
	 * @return array{law:array<string,mixed>,preamble:string,articles:array<int,array<string,mixed>>}|null
	 */
	private function parseAct( string $xml, array $meta ): ?array {
		$reader = new XMLReader();
		if ( !$reader->XML( $xml, null, LIBXML_NONET | LIBXML_NOCDATA ) ) {
			return null;
		}
		$title = '';
		$date = '';
		$preamble = [];
		$articles = [];
		while ( $reader->read() ) {
			if ( $reader->nodeType !== XMLReader::ELEMENT ) {
				continue;
			}
			$name = $reader->localName;
			if ( $name === 'TITLE' && $title === '' && $reader->depth === 1 ) {
				$title = $this->normalize( $this->flattenNode( $this->loadDom( $reader->readOuterXml() )->documentElement ) );
				continue;
			}
			if ( $name === 'DATE' && $date === '' ) {
				$iso = (string)$reader->getAttribute( 'ISO' );
				if ( preg_match( '/^\d{8}$/', $iso ) === 1 ) {
					$date = substr( $iso, 0, 4 ) . '-' . substr( $iso, 4, 2 ) . '-' . substr( $iso, 6, 2 );
				}
				continue;
			}
			if ( $name === 'CONSID' ) {
				$recital = $this->normalize( $this->flattenNode( $this->loadDom( $reader->readOuterXml() )->documentElement ) );
				$preamble[] = preg_replace( '/^\(\d+\)\s*/u', '', $recital ) ?? $recital;
				continue;
			}
			if ( $name === 'ARTICLE' ) {
				$row = $this->parseArticle( $reader->readOuterXml(), (string)$meta['celex'], $date );
				if ( $row !== null ) {
					$articles[] = $row;
				}
			}
		}
		$reader->close();
		if ( $title === '' ) {
			return null;
		}
		$celex = (string)$meta['celex'];
		$law = $this->lawRow( $celex, $meta, $title, $date );
		if ( $articles === [] ) {
			// Individual decisions have no ARTICLE elements: the operative
			// part is the citable unit.
			$doc = $this->loadDom( $xml );
			$text = $this->normalize( $this->childrenText(
				$doc->documentElement,
				[ 'BIB.INSTANCE', 'TITLE', 'PREAMBLE', 'CONTENTS' ]
			) );
			if ( $text !== '' ) {
				$articles[] = $this->row( $celex, 'decision', $celex . '#decision', $text, $law );
			}
		}
		$recitals = '';
		foreach ( $preamble as $index => $text ) {
			$recitals .= ( $index > 0 ? "\n\n" : '' ) . 'Recital ' . ( $index + 1 ) . '. ' . $text;
		}
		return [ 'law' => $law, 'preamble' => $recitals, 'articles' => $articles ];
	}

	/**
	 * @param array<string,mixed> $law
	 */
	private function parseArticle( string $xml, string $celex, string $date ): ?array {
		$doc = $this->loadDom( $xml );
		$root = $doc->documentElement;
		$identifier = trim( $root->getAttribute( 'IDENTIFIER' ) );
		$reference = $this->firstText( $root, 'TI.ART' );
		$reference = preg_replace( '/^Article\s+/iu', '', $reference ) ?? $reference;
		$reference = trim( $reference );
		if ( $reference === '' ) {
			$reference = ltrim( $identifier, '0' );
			if ( $reference === '' ) {
				$reference = $identifier;
			}
		}
		$subtitle = $this->firstText( $root, 'STI.ART' );
		$body = $this->childrenText( $root, [ 'TI.ART', 'STI.ART' ] );
		$text = $this->normalize( ( $subtitle !== '' ? $subtitle . "\n\n" : '' ) . $body );
		if ( $text === '' || $reference === '' ) {
			return null;
		}
		$articleId = $celex . '#art-' . ( $identifier !== '' ? $identifier : $reference );
		return $this->row( $celex, $reference, $articleId, $text, [
			'law_key' => $celex,
			'source_url' => $this->articleUrl( $celex, $reference ),
			'version_start' => $date !== '' ? $date : null,
		] );
	}

	/**
	 * @param array<string,mixed> $law
	 */
	private function parseAnnex( string $xml, string $celex, int $number, array $law ): ?array {
		$doc = $this->loadDom( $xml );
		$root = $doc->documentElement;
		$title = $this->firstText( $root, 'TI' );
		$subtitle = $this->firstText( $root, 'STI' );
		$reference = 'annex ' . $number;
		if ( preg_match( '/ANNEX\s+([IVXLCDM]+|\d+)/iu', $title, $matches ) === 1 ) {
			$reference = 'annex ' . $matches[1];
		}
		$body = $this->childrenText( $root, [ 'BIB.INSTANCE', 'TITLE' ] );
		$text = $this->normalize( ( $subtitle !== '' ? $subtitle . "\n\n" : '' ) . $body );
		if ( $text === '' ) {
			return null;
		}
		$articleId = $celex . '#annex-' . preg_replace( '/[^A-Za-z0-9]+/u', '-', $reference );
		return $this->row( $celex, $reference, $articleId, $text, $law );
	}

	/**
	 * @param array<string,mixed> $meta
	 * @return array<string,mixed>
	 */
	private function lawRow( string $celex, array $meta, string $title, string $date ): array {
		$shortTitle = '';
		if ( preg_match_all( '/\(([^()]{5,200})\)/u', $title, $matches ) > 0 ) {
			foreach ( array_reverse( $matches[1] ) as $candidate ) {
				$candidate = trim( $candidate );
				if ( $candidate !== '' && stripos( $candidate, 'EEA relevance' ) === false ) {
					$shortTitle = $candidate;
					break;
				}
			}
		}
		$alias = self::SHORT_NAME_ALIASES[$celex] ?? '';
		if ( $alias !== '' && stripos( $shortTitle, $alias ) === false ) {
			$shortTitle = trim( $shortTitle . ' (' . $alias . ')' );
		}
		$inForce = $meta['in_force'] ?? true;
		$inForce = !in_array( $inForce, [ false, 0, '0', 'false', '' ], true );
		return [
			'law_key' => $celex,
			'jurisdiction' => 'EU',
			'title' => mb_substr( $title, 0, 1000 ),
			'short_title' => $shortTitle !== '' ? mb_substr( $shortTitle, 0, 500 ) : null,
			'nature' => $this->nature( $celex, $title ),
			'nor' => null,
			'number' => $celex,
			'court' => null,
			'eli' => trim( (string)( $meta['eli'] ?? '' ) ) ?: null,
			'source_url' => 'https://eur-lex.europa.eu/legal-content/EN/TXT/?uri=CELEX:' . $celex,
			'source' => 'eurlex',
			'language' => 'en',
			'version_start' => $date !== '' ? $date : null,
			'version_end' => null,
			'status' => $inForce ? 'in_force' : 'repealed',
		];
	}

	private function nature( string $celex, string $title ): string {
		if ( preg_match( '/<HT[^>]*>\s*(Regulation|Directive|Decision|Recommendation|Opinion)\s*<\/HT>/iu', $title, $matches ) === 1 ) {
			return mb_strtoupper( $matches[1] );
		}
		return match ( substr( $celex, 5, 1 ) ) {
			'R' => 'REGULATION',
			'L' => 'DIRECTIVE',
			'D' => 'DECISION',
			'H' => 'RECOMMENDATION',
			default => 'ACT',
		};
	}

	/**
	 * @param array<string,mixed> $law
	 * @return array<string,mixed>
	 */
	private function row( string $celex, string $reference, string $articleId, string $text, array $law ): array {
		return [
			'law_key' => $celex,
			'reference_code' => mb_substr( $reference, 0, 191 ),
			'language' => 'en',
			'article_id' => $articleId,
			'section_id' => null,
			'section_path' => null,
			'text' => $text,
			'status' => 'in_force',
			'version_start' => $law['version_start'] ?? null,
			'version_end' => null,
			'source_url' => $law['source_url'] ?? $this->articleUrl( $celex, $reference ),
			'search_text' => mb_substr( $reference . ' ' . $text, 0, 500 ),
		];
	}

	private function articleUrl( string $celex, string $reference ): string {
		return 'https://eur-lex.europa.eu/legal-content/EN/TXT/?uri=CELEX:' . $celex
			. '#art_' . preg_replace( '/[^A-Za-z0-9]+/u', '_', $reference );
	}

	private function loadDom( string $xml ): DOMDocument {
		$doc = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$ok = $doc->loadXML( $xml, LIBXML_NONET | LIBXML_NOCDATA );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		if ( !$ok ) {
			throw new LawParseException( 'invalid Formex XML' );
		}
		return $doc;
	}

	private function firstText( DOMElement $root, string $tag ): string {
		$node = $root->getElementsByTagName( $tag )->item( 0 );
		return $node !== null ? trim( $node->textContent ) : '';
	}

	/**
	 * @param string[] $skip
	 */
	private function childrenText( DOMNode $node, array $skip ): string {
		$out = '';
		foreach ( $node->childNodes as $child ) {
			if ( $child->nodeType === XML_ELEMENT_NODE && in_array( $child->nodeName, $skip, true ) ) {
				continue;
			}
			$out .= $this->flattenNode( $child );
		}
		return $out;
	}

	private function flattenNode( DOMNode $node ): string {
		if ( $node->nodeType === XML_TEXT_NODE || $node->nodeType === XML_CDATA_SECTION_NODE ) {
			return $node->nodeValue ?? '';
		}
		if ( $node->nodeType !== XML_ELEMENT_NODE ) {
			return '';
		}
		$name = $node->nodeName;
		if ( $name === 'PARAG' ) {
			$number = $this->firstText( $node, 'NO.PARAG' );
			$body = trim( $this->childrenText( $node, [ 'NO.PARAG' ] ) );
			return "\n" . ( $number !== '' ? $number . ' ' : '' ) . $body;
		}
		if ( $name === 'ALINEA' ) {
			return $this->childrenText( $node, [] ) . "\n";
		}
		if ( $name === 'LIST' ) {
			return $this->childrenText( $node, [] );
		}
		if ( $name === 'ITEM' ) {
			return "\n- " . trim( $this->childrenText( $node, [] ) );
		}
		if ( $name === 'NP' ) {
			$number = $this->firstText( $node, 'NO.P' );
			$body = $this->childrenText( $node, [ 'NO.P' ] );
			return ( $number !== '' ? $number . ' ' : '' ) . $body;
		}
		if ( $name === 'NOTE' ) {
			return ' [note: ' . trim( $this->childrenText( $node, [] ) ) . ']';
		}
		if ( $name === 'BR' ) {
			return "\n";
		}
		if ( in_array( $name, [ 'QUOT.START', 'QUOT.END', 'PAGE' ], true ) ) {
			return '';
		}
		if ( $name === 'TABLE' ) {
			return $this->tableText( $node );
		}
		if ( in_array( $name, [ 'P', 'TITLE', 'TI', 'STI' ], true ) ) {
			return $this->childrenText( $node, [] ) . ' ';
		}
		return $this->childrenText( $node, [] );
	}

	private function tableText( DOMNode $table ): string {
		$rows = [];
		foreach ( $table->childNodes as $row ) {
			if ( $row->nodeType !== XML_ELEMENT_NODE ) {
				continue;
			}
			$cells = [];
			foreach ( $row->childNodes as $cell ) {
				if ( $cell->nodeType === XML_ELEMENT_NODE ) {
					$cells[] = trim( $this->childrenText( $cell, [] ) );
				}
			}
			if ( $cells !== [] ) {
				$rows[] = implode( ' | ', $cells );
			}
		}
		return "\n" . implode( "\n", $rows );
	}

	private function normalize( string $text ): string {
		$text = str_replace( "\r", '', $text );
		$text = preg_replace( '/[ \t]+/u', ' ', $text ) ?? $text;
		$text = preg_replace( '/ ?\n ?/u', "\n", $text ) ?? $text;
		$text = preg_replace( '/\n{3,}/u', "\n\n", $text ) ?? $text;
		return trim( $text );
	}
}
