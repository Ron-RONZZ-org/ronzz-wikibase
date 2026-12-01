<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Spec;

/**
 * The auto-appended `== Subpages ==` section of a classic article page.
 *
 * A page's child pages are part of its content (the `/Practice/` exercise
 * trees, `Cheatsheets:LinuxCLI/ssh`, …) but MediaWiki only links them through
 * the small breadcrumb of the CHILD. This section lists them on the parent:
 *
 *   == Subpages ==
 *   * Foo/Bar
 *   * Practice            (when a page of that name exists)
 *
 *   === Practice ===
 *   * Calculation and plotting with Python
 *
 * Only the `Practice` segment gets its own subsection (the exercise tree is
 * the one hierarchy that needs it); every other subpage is listed with its
 * path relative to the parent. Translation copies (`/fr`, `/eo`, …) and the
 * Source access archive (`/archivedText`) are not content children and are
 * skipped.
 *
 * The section is inserted immediately BEFORE the page's References heading
 * (the auto-appended bibliography), or at the end when the page has none.
 *
 * Pure (the caller supplies the link URL builder), unit-tested.
 *
 * @license GPL-2.0-or-later
 */
final class SubpagesSection {

	/** The one path segment that gets its own `=== … ===` subsection. */
	public const PRACTICE_SEGMENT = 'Practice';

	/**
	 * Build the section HTML for a parent page, or '' when it has no
	 * (non-excluded) subpages.
	 *
	 * @param string $parentPrefixedText the parent's prefixed title text
	 * @param string[] $subpagePrefixedTexts every existing subpage title
	 * @param string $subpagesLabel the localized "Subpages" heading
	 * @param string[] $excludedFirstSegments path segments that are not
	 *  content children (translation codes, `archivedText`, …)
	 * @param callable(string):string $urlFor prefixed title → local URL
	 * @param string[] $usedIds lowercased ids already on the page
	 */
	public static function build(
		string $parentPrefixedText,
		array $subpagePrefixedTexts,
		string $subpagesLabel,
		array $excludedFirstSegments,
		callable $urlFor,
		array $usedIds = []
	): string {
		$prefix = rtrim( $parentPrefixedText, '/' ) . '/';
		$excluded = array_map( 'strtolower', $excludedFirstSegments );

		$direct = [];
		$practice = [];
		$seen = [];
		foreach ( $subpagePrefixedTexts as $subpage ) {
			$subpage = trim( $subpage );
			if ( $subpage === '' || !str_starts_with( $subpage, $prefix ) ) {
				continue;
			}
			$relative = substr( $subpage, strlen( $prefix ) );
			if ( $relative === '' || isset( $seen[$relative] ) ) {
				continue;
			}
			$segments = explode( '/', $relative );
			$first = strtolower( $segments[0] );
			if ( in_array( $first, $excluded, true ) ) {
				continue;
			}
			$seen[$relative] = true;
			if ( $segments[0] === self::PRACTICE_SEGMENT && count( $segments ) > 1 ) {
				$practice[] = [
					'title' => $subpage,
					'label' => implode( '/', array_slice( $segments, 1 ) ),
				];
				continue;
			}
			$direct[] = [ 'title' => $subpage, 'label' => $relative ];
		}
		if ( $direct === [] && $practice === [] ) {
			return '';
		}
		usort( $direct, static fn ( array $a, array $b ): int => strnatcasecmp( $a['label'], $b['label'] ) );
		usort( $practice, static fn ( array $a, array $b ): int => strnatcasecmp( $a['label'], $b['label'] ) );

		$used = array_fill_keys( array_map( 'strtolower', $usedIds ), true );
		$subpagesId = self::uniqueId( 'Subpages', $used );
		$practiceId = self::uniqueId( self::PRACTICE_SEGMENT, $used );

		$html = self::heading( 2, $subpagesId, $subpagesLabel );
		$html .= self::list( $direct, $urlFor );
		if ( $practice !== [] ) {
			$html .= self::heading( 3, $practiceId, self::PRACTICE_SEGMENT );
			$html .= self::list( $practice, $urlFor );
		}
		return $html;
	}

	/**
	 * Insert the section before the page's References heading (or append it
	 * when there is none).
	 *
	 * @param string[] $usedIds
	 * @param string[] $excludedFirstSegments
	 * @param callable(string):string $urlFor
	 */
	public static function inject(
		string $html,
		string $parentPrefixedText,
		array $subpagePrefixedTexts,
		string $subpagesLabel,
		string $referencesLabel,
		array $excludedFirstSegments,
		callable $urlFor
	): string {
		$usedIds = [];
		if ( preg_match_all( '/\bid="([^"]+)"/i', $html, $matches ) > 0 ) {
			$usedIds = $matches[1];
		}
		$section = self::build(
			$parentPrefixedText,
			$subpagePrefixedTexts,
			$subpagesLabel,
			$excludedFirstSegments,
			$urlFor,
			$usedIds
		);
		if ( $section === '' ) {
			return $html;
		}
		$position = self::referencesPosition( $html, $referencesLabel );
		if ( $position === null ) {
			return $html . $section;
		}
		return substr( $html, 0, $position ) . $section . substr( $html, $position );
	}

	/**
	 * The offset where the References heading's block starts, or null.
	 * Prefers the `.mw-heading` wrapper so the whole heading moves down.
	 */
	public static function referencesPosition( string $html, string $referencesLabel ): ?int {
		$wanted = strtolower( trim( $referencesLabel ) );
		if ( $wanted === '' || preg_match_all(
			'~<h([2-6])\b[^>]*>(.*?)</h\1>~is',
			$html,
			$matches,
			PREG_OFFSET_CAPTURE
		) === 0 ) {
			return null;
		}
		$position = null;
		foreach ( $matches[1] as $index => $level ) {
			$text = strtolower( trim( preg_replace( '/\s+/u', ' ', strip_tags( $matches[2][$index][0] ) ) ?? '' ) );
			if ( $text === $wanted ) {
				$position = $matches[0][$index][1];
			}
		}
		if ( $position === null ) {
			return null;
		}
		$wrapper = strrpos( substr( $html, 0, $position ), '<div class="mw-heading' );
		if ( $wrapper !== false && $position - $wrapper < 500
			&& stripos( substr( $html, $wrapper, $position - $wrapper ), '</div>' ) === false
		) {
			return $wrapper;
		}
		return $position;
	}

	/** @param array<int,array{title:string,label:string}> $entries */
	private static function list( array $entries, callable $urlFor ): string {
		if ( $entries === [] ) {
			return '';
		}
		$html = '<ul class="wb-subpages">';
		foreach ( $entries as $entry ) {
			$label = htmlspecialchars( $entry['label'], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$url = htmlspecialchars( (string)$urlFor( $entry['title'] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$html .= '<li><a href="' . $url . '">' . $label . '</a></li>';
		}
		return $html . '</ul>';
	}

	private static function heading( int $level, string $id, string $text ): string {
		$safeId = htmlspecialchars( $id, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$safeText = htmlspecialchars( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return '<div class="mw-heading mw-heading' . $level . '"><h' . $level . ' id="' . $safeId
			. '">' . $safeText . '</h' . $level . '></div>';
	}

	/** @param array<string,bool> $used lowercased ids */
	private static function uniqueId( string $base, array &$used ): string {
		$candidate = $base;
		$suffix = 2;
		while ( isset( $used[strtolower( $candidate )] ) ) {
			$candidate = $base . '_' . $suffix;
			$suffix++;
		}
		$used[strtolower( $candidate )] = true;
		return $candidate;
	}

}
