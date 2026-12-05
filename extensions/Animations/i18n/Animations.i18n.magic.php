<?php
/**
 * Magic-word aliases for the Animations parser function.
 *
 * `{{#animation:}}` is registered via `Parser::setFunctionHook`, which
 * resolves the function name through the language's magic-word list —
 * without a synonym here MediaWiki throws "invalid magic word 'animation'"
 * at registration time (the installer fails with "Could not insert main
 * page" and the wiki never boots). The magic-word id is the internal key,
 * the synonym is the wikitext spelling.
 *
 * @file
 * @ingroup Extensions
 * @license GPL-2.0-or-later
 */

$magicWords = [];

/** English (English) */
$magicWords['en'] = [
	'animation' => [ 0, 'animation' ],
	'animation-preview' => [ 0, 'animation-preview' ],
];

/** French (français) */
$magicWords['fr'] = [
	'animation' => [ 0, 'animation' ],
	'animation-preview' => [ 0, 'animation-preview' ],
];

/** Esperanto (Esperanto) */
$magicWords['eo'] = [
	'animation' => [ 0, 'animation' ],
	'animation-preview' => [ 0, 'animation-preview' ],
];
