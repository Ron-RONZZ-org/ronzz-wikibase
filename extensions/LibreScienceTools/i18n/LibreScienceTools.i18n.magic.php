<?php
/**
 * Internationalisation file for the LibreScienceTools extension's parser
 * functions (ADR docs/decisions/source-access-rendering.md).
 *
 * `{{#source-access:}}` is registered via `Parser::setFunctionHook`, which
 * resolves the function name through the language's magic-word list —
 * without a synonym here, MediaWiki throws "Error: invalid magic word
 * 'sourceaccess'" at registration time. The magic-word id is the internal
 * key, the synonym is the wikitext spelling.
 *
 * @file
 * @ingroup Extensions
 * @license GPL-2.0-or-later
 */

$magicWords = [];

/** English (English) */
$magicWords['en'] = [
	'sourceaccess' => [ 0, 'source-access' ],
	'sourcearchive' => [ 0, 'source-archive' ],
	'sourcetoc' => [ 0, 'source-toc' ],
	'sourceabstract' => [ 0, 'source-abstract' ],
	'itemimage' => [ 0, 'item-image' ],
	'imagefacts' => [ 0, 'image-facts' ],
	'content' => [ 0, 'content' ],
	'quotationsof' => [ 0, 'quotations-of' ],
	'childitemsof' => [ 0, 'child-items-of' ],
	'osmplace' => [ 0, 'osm-place' ],
	'statementrow' => [ 0, 'statement-row' ],
	'quotationsby' => [ 0, 'quotations-by' ],
	'datasettable' => [ 0, 'dataset-table' ],
	'datasetfootnotes' => [ 0, 'dataset-footnotes' ],
	'datasetprovenance' => [ 0, 'dataset-provenance' ],
	'datasetcite' => [ 0, 'dataset-cite' ],
	'datasettable' => [ 0, 'dataset-table' ],
	'datasetfootnotes' => [ 0, 'dataset-footnotes' ],
	'datasetprovenance' => [ 0, 'dataset-provenance' ],
	'datasetcite' => [ 0, 'dataset-cite' ],
	'datasettable' => [ 0, 'dataset-table' ],
	'datasetfootnotes' => [ 0, 'dataset-footnotes' ],
	'datasetprovenance' => [ 0, 'dataset-provenance' ],
	'datasetcite' => [ 0, 'dataset-cite' ],
];

/** French (français) */
$magicWords['fr'] = [
	'sourceaccess' => [ 0, 'source-access' ],
	'sourcearchive' => [ 0, 'source-archive' ],
	'sourcetoc' => [ 0, 'source-toc' ],
	'sourceabstract' => [ 0, 'source-abstract' ],
	'itemimage' => [ 0, 'item-image' ],
	'imagefacts' => [ 0, 'image-facts' ],
	'content' => [ 0, 'contenu' ],
	'quotationsof' => [ 0, 'quotations-of' ],
	'childitemsof' => [ 0, 'child-items-of' ],
	'osmplace' => [ 0, 'osm-place' ],
	'statementrow' => [ 0, 'statement-row' ],
	'quotationsby' => [ 0, 'quotations-by' ],
];

/** Esperanto (Esperanto) */
$magicWords['eo'] = [
	'sourceaccess' => [ 0, 'source-access' ],
	'sourcearchive' => [ 0, 'source-archive' ],
	'sourcetoc' => [ 0, 'source-toc' ],
	'sourceabstract' => [ 0, 'source-abstract' ],
	'itemimage' => [ 0, 'item-image' ],
	'imagefacts' => [ 0, 'image-facts' ],
	'content' => [ 0, 'enhavo' ],
	'quotationsof' => [ 0, 'quotations-of' ],
	'childitemsof' => [ 0, 'child-items-of' ],
	'osmplace' => [ 0, 'osm-place' ],
	'statementrow' => [ 0, 'statement-row' ],
	'quotationsby' => [ 0, 'quotations-by' ],
];
