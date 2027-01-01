#!/usr/bin/env php
<?php
/**
 * CLI wrapper around the shared wikitext content lint (Spec\ContentLint).
 *
 * Lints every *.wiki file under the given paths (files or directories) with
 * the SAME rules the wiki surfaces (action=wbcontentlint, Special:ContentLint,
 * the edit-form banner): unbalanced math delimiters, colour literals in
 * inline styles and !important. A page whose source contains
 * [[Category:noLint]] is reported as opted out and does not fail the run.
 *
 * Standalone (no Composer autoloader): the pure rule engine and the neutral
 * delimiter scanner are required directly, so the wiki page sync workflow can
 * run it on a plain PHP binary.
 *
 * Usage: php tools/wiki_content_lint.php wiki_pages
 * Exit status: 0 clean, 1 violations, 2 usage error.
 *
 * License: GPL-2.0-or-later
 */

declare( strict_types = 1 );

$root = dirname( __DIR__ );
require_once $root . '/extensions/SimpleMathJax/MathDelimiterScan.php';
require_once $root . '/extensions/LibreScienceTools/includes/Spec/ContentLint.php';

use LibreScienceTools\Spec\ContentLint;

$args = array_slice( $argv, 1 );
if ( $args === [] ) {
	fwrite( STDERR, "usage: php tools/wiki_content_lint.php <path>...\n" );
	exit( 2 );
}

$files = [];
foreach ( $args as $arg ) {
	if ( is_dir( $arg ) ) {
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $arg, FilesystemIterator::SKIP_DOTS )
		);
		$found = [];
		foreach ( $iterator as $file ) {
			if ( $file->isFile() && $file->getExtension() === 'wiki' ) {
				$found[] = $file->getPathname();
			}
		}
		sort( $found );
		$files = array_merge( $files, $found );
	} elseif ( is_file( $arg ) ) {
		$files[] = $arg;
	} else {
		fwrite( STDERR, "not found: $arg\n" );
		exit( 2 );
	}
}

$violations = 0;
$optedOut = 0;
foreach ( $files as $file ) {
	$text = file_get_contents( $file );
	if ( $text === false ) {
		fwrite( STDERR, "unreadable: $file\n" );
		continue;
	}
	$report = ContentLint::lint( $text );
	if ( $report['problems'] === [] ) {
		continue;
	}
	if ( $report['optedOut'] ) {
		$optedOut++;
		continue;
	}
	foreach ( $report['problems'] as $problem ) {
		$violations++;
		echo sprintf(
			"%s:%d:%d: %s: %s\n  %s\n",
			$file,
			$problem['line'],
			$problem['column'],
			$problem['rule'],
			$problem['messageKey'],
			$problem['excerpt']
		);
	}
}

echo sprintf(
	"wiki content lint: %d file(s), %d violation(s), %d opted out\n",
	count( $files ),
	$violations,
	$optedOut
);
exit( $violations > 0 ? 1 : 0 );
