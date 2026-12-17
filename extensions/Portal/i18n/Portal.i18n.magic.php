<?php
/**
 * Magic-word aliases for the Portal parser functions.
 *
 * `Parser::setFunctionHook` resolves the function name through the language's
 * magic-word list; without a synonym here MediaWiki throws
 * "invalid magic word 'pageicon'" / "'portalhome'" at registration time.
 *
 * @file
 * @ingroup Extensions
 * @license GPL-2.0-or-later
 */

$magicWords = [];

/** English (English) */
$magicWords['en'] = [
	'pageicon' => [ 0, 'page-icon', 'pageicon' ],
	'portalhome' => [ 0, 'portal-home', 'portalhome' ],
];

/** French (français) */
$magicWords['fr'] = [
	'pageicon' => [ 0, 'page-icon', 'pageicon' ],
	'portalhome' => [ 0, 'portal-home', 'portalhome' ],
];

/** Esperanto (Esperanto) */
$magicWords['eo'] = [
	'pageicon' => [ 0, 'page-icon', 'pageicon' ],
	'portalhome' => [ 0, 'portal-home', 'portalhome' ],
];
