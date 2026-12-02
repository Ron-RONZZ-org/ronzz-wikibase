<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\GeoGebra;

/**
 * Pure helpers for the `GeoGebra:` page command source.
 *
 * A page holds raw GeoGebra commands, one per line; the parser function can
 * append per-embed commands (`command=` / `commands=`). This class owns the
 * newline handling and the extras normalisation so the player and the parser
 * agree on the command list.
 *
 * @license GPL-2.0-or-later
 */
final class GeoGebraContent {

	public static function looksLikeCommands( string $text ): bool {
		return trim( $text ) !== '';
	}

	/**
	 * Split a command block on any newline convention, dropping blank lines.
	 *
	 * @return string[]
	 */
	public static function splitCommands( string $text ): array {
		$commands = [];
		foreach ( preg_split( '/\R/u', $text ) ?: [] as $line ) {
			$line = trim( $line );
			if ( $line !== '' ) {
				$commands[] = $line;
			}
		}
		return $commands;
	}

	/** @param string[] $commands */
	public static function joinCommands( array $commands ): string {
		return implode( "\n", $commands );
	}

}
