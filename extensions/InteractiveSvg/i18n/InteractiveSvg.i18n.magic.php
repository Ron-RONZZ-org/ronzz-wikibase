<?php
/**
 * Magic-word aliases for the InteractiveSvg parser function.
 *
 * `{{#interactive-svg:}}` is registered via `Parser::setFunctionHook`, which
 * resolves the function name through the language's magic-word list — without
 * a synonym here MediaWiki throws "invalid magic word 'interactivesvg'" at
 * registration time. The magic-word id is the internal key, the synonym is
 * the wikitext spelling.
 *
 * @file
 * @ingroup Extensions
 * @license GPL-2.0-or-later
 */

$magicWords = [];

/** English (English) */
$magicWords['en'] = [
	'interactivesvg' => [ 0, 'interactive-svg' ],
];

/** French (français) */
$magicWords['fr'] = [
	'interactivesvg' => [ 0, 'interactive-svg' ],
];

/** Esperanto (Esperanto) */
$magicWords['eo'] = [
	'interactivesvg' => [ 0, 'interactive-svg' ],
];
