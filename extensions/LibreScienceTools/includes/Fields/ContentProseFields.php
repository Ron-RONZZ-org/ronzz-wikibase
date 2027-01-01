<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Fields;

use LibreScienceTools\Spec\ContentFieldMap;
use LibreScienceTools\Spec\ContentProvenance;

/**
 * The page-prose form fields (summary, keywords, intro, lyrics, plot,
 * biography) that used to live on the Add* content step — one builder for
 * the review/manual forms of Special:AddSource and Special:AddPerson, plus
 * the abstract cloner's per-row provenance subfields.
 *
 * Each content field is a textarea + an editable provenance control (kind
 * select + single-line detail): the provenance is composed by
 * Spec\ContentProvenance::applyFormFields() before creation, and prefilled
 * from record['contentSources'][key].
 *
 * @license GPL-2.0-or-later
 */
final class ContentProseFields {

	/**
	 * Kind select options in HTMLForm's label => stored-value shape.
	 *
	 * @return array<string,string>
	 */
	public static function kindOptions(): array {
		return [
			wfMessage( 'libresciencetools-provenance-kind-none' )->text() => ContentProvenance::KIND_NONE,
			'OpenAlex' => 'openalex',
			'Crossref' => 'crossref',
			'Wikipedia' => 'wikipedia',
			wfMessage( 'libresciencetools-provenance-kind-url' )->text() => ContentProvenance::KIND_URL,
			wfMessage( 'libresciencetools-provenance-kind-other' )->text() => ContentProvenance::KIND_OTHER,
		];
	}

	/**
	 * Editable prose fields for a list of content keys, each with its
	 * provenance control (kind select + detail text; the detail is visible
	 * only for the url / other kinds via HTMLForm hide-if).
	 *
	 * @param string[] $keys content field keys
	 * @param array<string,mixed> $record
	 * @return array<string,mixed>
	 */
	public static function fieldsForKeys( array $keys, array $record ): array {
		$fields = [];
		foreach ( $keys as $key ) {
			$fields += self::fieldSpec( $key, $record );
		}
		return $fields;
	}

	/** @return array<string,mixed> */
	public static function fieldsForClass( string $classKey, array $record ): array {
		return self::fieldsForKeys( ContentFieldMap::keysFor( $classKey ), $record );
	}

	/** @return array<string,mixed> */
	public static function fieldsForPerson( array $record ): array {
		return self::fieldsForKeys( ContentFieldMap::keysFor( ContentFieldMap::PERSON_KEY ), $record );
	}

	/**
	 * The abstract cloner's per-row provenance subfields.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function clonerProvenanceFields(): array {
		return [
			'provenanceKind' => [
				'type' => 'select',
				'label-message' => 'libresciencetools-add-abstract-provenance',
				'options' => self::kindOptions(),
			],
			'provenanceDetail' => [
				'type' => 'text',
				'label-message' => 'libresciencetools-provenance-detail',
				'maxlength' => ContentProvenance::URL_MAX,
				'cssclass' => 'wb-provenance-detail wb-provenance-cloner-detail',
			],
		];
	}

	/**
	 * The "Fetch abstract" button (a RawHtmlField right after the abstract
	 * cloner): visible only while a DOI / OpenAlex id is present in the
	 * form; resources/abstractfetch.js fills the cloner row + keywords.
	 *
	 * @return array<string,mixed>
	 */
	public static function abstractFetchField(): array {
		$html = '<div class="wb-abstract-fetch" hidden>'
			. '<button type="button" class="mw-ui-button wb-abstract-fetch-button"'
			. ' data-doi="wpdoi" data-openalex="wpopenalexId"'
			. ' data-abstract="wpabstract" data-keywords="wpkeywords"'
			. ' data-keywords-kind="wpkeywordsProvenanceKind"'
			. ' data-keywords-detail="wpkeywordsProvenanceDetail"'
			. ' data-language="wplanguage" data-label-language="wplabelLanguage"'
			. '>' . htmlspecialchars(
				wfMessage( 'libresciencetools-abstractfetch-button' )->text(),
				ENT_QUOTES | ENT_HTML5,
				'UTF-8'
			) . '</button>'
			. ' <span class="wb-abstract-fetch-status" aria-live="polite"></span>'
			. '</div>';
		return [
			'abstractFetch' => [
				'type' => 'info',
				'class' => RawHtmlField::class,
				'raw' => true,
				'default' => $html,
			],
		];
	}

	/** @return array<string,mixed> */
	private static function fieldSpec( string $key, array $record ): array {
		$content = trim( (string)( $record[$key] ?? '' ) );
		$provenance = trim( (string)( $record['contentSources'][$key] ?? '' ) );
		$parts = ContentProvenance::split( $provenance );
		$kindName = $key . 'ProvenanceKind';
		$detailName = $key . 'ProvenanceDetail';
		$labelKey = ContentFieldMap::labelKey( $key );
		return [
			$key => [
				'type' => 'textarea',
				'rows' => 6,
				'label-message' => $labelKey,
				'default' => $content,
			],
			$kindName => [
				'type' => 'select',
				'label-message' => 'libresciencetools-content-provenance-' . $key,
				'options' => self::kindOptions(),
				'default' => $parts['kind'],
			],
			$detailName => [
				'type' => 'text',
				'label-message' => 'libresciencetools-provenance-detail',
				'default' => $parts['detail'],
				'maxlength' => ContentProvenance::URL_MAX,
				'cssclass' => 'wb-provenance-detail',
				'hide-if' => [ 'AND',
					[ '!==', $kindName, ContentProvenance::KIND_URL ],
					[ '!==', $kindName, ContentProvenance::KIND_OTHER ],
				],
			],
		];
	}
}
