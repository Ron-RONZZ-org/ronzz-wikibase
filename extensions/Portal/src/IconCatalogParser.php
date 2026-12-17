<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Portal;

/**
 * Pure parsers for the on-wiki icon catalog (Module:Icon).
 *
 * The catalog can live in `Module:Icon/data` (JSON content model) or in the
 * original `Module:Icon` Lua module (`PATHS`/`ALT` tables). Keeping the
 * parsing here makes it testable without a MediaWiki runtime and keeps the
 * module the single, wiki-editable source of truth: adding an icon is still a
 * wiki edit, not a code change.
 *
 * @license GPL-2.0-or-later
 */
final class IconCatalogParser {

	/** Icon names are simple identifiers (the module's table keys). */
	private const NAME_PATTERN = '/^[A-Za-z][A-Za-z0-9_]*$/';

	/**
	 * Path data allowed inside the SVG we render: coordinate/drawing
	 * commands only. Anything that could break out of the attribute is
	 * rejected, so this is the security boundary for catalog-supplied paths.
	 */
	private const PATH_PATTERN = '/^[0-9A-Za-z.,+\-\s]+$/';

	/**
	 * Parse the JSON data page: either
	 * `{"icons": {"proof": {"path": "...", "alt": "Proof"}}}` or a plain map
	 * `{"proof": {"path": "...", "alt": "Proof"}}` / `{"proof": "M..."}`.
	 *
	 * @return array<string,array{path:string,alt:string}>
	 */
	public static function parseJson( string $json ): array {
		$data = json_decode( $json, true );
		if ( !is_array( $data ) ) {
			return [];
		}
		if ( isset( $data['icons'] ) && is_array( $data['icons'] ) ) {
			$data = $data['icons'];
		}
		$icons = [];
		foreach ( $data as $name => $entry ) {
			if ( !is_string( $name ) || !preg_match( self::NAME_PATTERN, $name ) ) {
				continue;
			}
			if ( is_string( $entry ) ) {
				$path = $entry;
				$alt = $name;
			} elseif ( is_array( $entry ) ) {
				$path = $entry['path'] ?? '';
				$alt = $entry['alt'] ?? $name;
			} else {
				continue;
			}
			if ( !is_string( $path ) || $path === '' || !self::validPath( $path ) ) {
				continue;
			}
			if ( !is_string( $alt ) || $alt === '' ) {
				$alt = $name;
			}
			$icons[$name] = [ 'path' => $path, 'alt' => $alt ];
		}
		return $icons;
	}

	/**
	 * Parse the legacy Lua module: `local PATHS = { name = '...' }` and
	 * `local ALT = { name = '...' }` (or `local PATHS = {}` / `PATHS.name = '...'`).
	 *
	 * @return array<string,array{path:string,alt:string}>
	 */
	public static function parseLua( string $source ): array {
		$paths = self::parseLuaAssignments( $source, 'PATHS' );
		$alts = self::parseLuaAssignments( $source, 'ALT' );
		$icons = [];
		foreach ( $paths as $name => $path ) {
			if ( !preg_match( self::NAME_PATTERN, $name ) ) {
				continue;
			}
			if ( !self::validPath( $path ) ) {
				continue;
			}
			$alt = $alts[$name] ?? $name;
			$icons[$name] = [ 'path' => $path, 'alt' => $alt !== '' ? $alt : $name ];
		}
		return $icons;
	}

	/**
	 * Read key = 'value' assignments from a Lua table or direct assignments.
	 *
	 * @return array<string,string>
	 */
	private static function parseLuaAssignments( string $source, string $tableName ): array {
		$values = [];
		$pattern = '/\b' . preg_quote( $tableName, '/' )
			. '\s*=\s*\{(.*?)\n\s*\}/s';
		if ( preg_match( $pattern, $source, $block ) ) {
			$body = $block[1];
			$entryPattern = '/([A-Za-z_][A-Za-z0-9_]*)\s*=\s*([\'"])((?:\\\\.|(?!\2).)*)\2/s';
		} else {
			// No table literal: accept only direct `TABLE.key = '...'` assignments.
			$body = $source;
			$entryPattern = '/\b' . preg_quote( $tableName, '/' )
				. '\s*\.\s*([A-Za-z_][A-Za-z0-9_]*)\s*=\s*([\'"])((?:\\\\.|(?!\2).)*)\2/s';
		}
		if ( preg_match_all( $entryPattern, $body, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $match ) {
				$name = $match[1];
				$value = stripcslashes( $match[3] );
				// A direct `PATHS.name = '...'` assignment may appear outside
				// the table literal; keep the table form authoritative.
				if ( isset( $values[$name] ) ) {
					continue;
				}
				$values[$name] = $value;
			}
		}
		return $values;
	}

	private static function validPath( string $path ): bool {
		return preg_match( self::PATH_PATTERN, $path ) === 1;
	}
}
