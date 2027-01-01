<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Spec;

/**
 * The page-prose content fields each AddSource / AddPerson form class
 * carries on its MAIN form step (the former content review step).
 *
 * Page prose stays page prose (SourcePageSkeleton / the Person page render
 * it, nothing is written as a statement); the map exists so the form
 * builder, the provenance application and the tests share ONE list.
 *
 * Pure PHP — no MediaWiki runtime.
 *
 * @license GPL-2.0-or-later
 */
final class ContentFieldMap {

	/** The form class key used for the person biography prose fields. */
	public const PERSON_KEY = 'person';

	/** Form class key => ordered content field keys. */
	private const KEYS = [
		// `abstract` is NOT here: it is a monolingual-text statement built by
		// the language+text cloner (Spec\AbstractValue), not page prose.
		'scholarlyArticle' => [ 'keywords' ],
		'book' => [ 'summary', 'keywords' ],
		'song' => [ 'intro', 'lyrics' ],
		'film' => [ 'intro', 'plot' ],
		'webpage' => [ 'summary', 'keywords' ],
		'website' => [ 'intro' ],
		'youtubeChannel' => [ 'intro' ],
		'video' => [ 'keywords' ],
		'youtubeVideo' => [ 'keywords' ],
		self::PERSON_KEY => [ 'biography' ],
	];

	/** @return string[] ordered content field keys for a form class key */
	public static function keysFor( string $classKey ): array {
		return self::KEYS[$classKey] ?? [];
	}

	/** @return string[] every content field key in use */
	public static function allKeys(): array {
		$all = [];
		foreach ( self::KEYS as $keys ) {
			foreach ( $keys as $key ) {
				$all[$key] = true;
			}
		}
		return array_keys( $all );
	}

	/** The field label message key for a content field key. */
	public static function labelKey( string $key ): string {
		return 'libresciencetools-content-field-' . $key;
	}
}
