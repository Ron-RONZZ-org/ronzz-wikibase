<?php
/**
 * Special page alias: keep the historical AnimationFrame URL resolving to the
 * generic RawHtmlFrame endpoint.
 *
 * @file
 * @license GPL-2.0-or-later
 */
$specialPageAliases = [];
$specialPageAliases['en'] = [
	'RawHtmlFrame' => [ 'RawHtmlFrame', 'AnimationFrame' ],
];
