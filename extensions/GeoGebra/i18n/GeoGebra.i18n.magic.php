<?php
/**
 * Magic-word aliases for the GeoGebra parser function.
 *
 * `{{#geogebra:}}` is registered via `Parser::setFunctionHook`, which
 * resolves the function name through the language's magic-word list —
 * without a synonym here MediaWiki throws "invalid magic word 'geogebra'"
 * at registration time and the wiki does not boot. Both the lowercase and
 * the branded spelling are accepted.
 *
 * @file
 * @ingroup Extensions
 * @license GPL-2.0-or-later
 */

$magicWords = [];

/** English (English) */
$magicWords['en'] = [
	'geogebra' => [ 0, 'geogebra', 'GeoGebra' ],
];

/** French (français) */
$magicWords['fr'] = [
	'geogebra' => [ 0, 'geogebra', 'GeoGebra' ],
];

/** Esperanto (Esperanto) */
$magicWords['eo'] = [
	'geogebra' => [ 0, 'geogebra', 'GeoGebra' ],
];
