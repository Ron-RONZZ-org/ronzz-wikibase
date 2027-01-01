<?php
// phpcs:disable MediaWiki.Files.ClassMatchesFilename.WrongCase -- entry point name

declare( strict_types = 1 );

namespace LibreScienceTools\Maintenance;

use LibreScienceTools\Lint\ContentLintService;
use MediaWiki\Maintenance\Maintenance;
use MediaWiki\Title\Title;

/**
 * Sweep the wiki with the content lint (same rules as action=wbcontentlint
 * and the edit-form banner): unbalanced math delimiters, colour literals in
 * inline styles and `!important`.
 *
 * Options:
 *   --namespace=N   restrict to one namespace id (default: all wikitext pages)
 *   --limit=N       stop after N pages (default: all)
 *   --json=PATH     write the machine-readable report to PATH
 *   --quiet-clean   only print pages that have problems (default: same)
 *
 * Returns false (exit status 1) when at least one page has problems (so it
 * can gate a workflow), true (0) when clean — Maintenance::execute()'s
 * contract in MediaWiki 1.46 (there is no setExitStatus()).
 *
 * Usage: php maintenance/run.php \
 *   extensions/LibreScienceTools/maintenance/lintContent.php
 *
 * @license GPL-2.0-or-later
 */
class LintContent extends Maintenance {

	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Report content lint problems across wikitext pages.' );
		$this->addOption( 'namespace', 'Restrict to one namespace id.', false, true );
		$this->addOption( 'limit', 'Stop after N pages.', false, true );
		$this->addOption( 'json', 'Write a JSON report to this path.', false, true );
	}

	public function execute() {
		$namespace = $this->getOption( 'namespace' );
		$limit = (int)$this->getOption( 'limit', '0' );
		$jsonPath = $this->getOption( 'json' );

		$dbr = $this->getDB( DB_REPLICA );
		$query = $dbr->newSelectQueryBuilder()
			->select( [ 'page_namespace', 'page_title' ] )
			->from( 'page' )
			->where( [ 'page_content_model' => 'wikitext' ] )
			->orderBy( [ 'page_namespace', 'page_title' ] )
			->caller( __METHOD__ );
		if ( $namespace !== null ) {
			$query->andWhere( [ 'page_namespace' => (int)$namespace ] );
		}
		if ( $limit > 0 ) {
			$query->limit( $limit );
		}
		$res = $query->fetchResultSet();

		$scanned = 0;
		$affected = 0;
		$optedOut = 0;
		$problems = 0;
		$report = [];
		foreach ( $res as $row ) {
			$title = Title::makeTitleSafe( (int)$row->page_namespace, (string)$row->page_title );
			if ( $title === null || !ContentLintService::isEligibleTitle( $title ) ) {
				continue;
			}
			$scanned++;
			$result = ContentLintService::lintTitle( $title );
			if ( $result === null || $result['problems'] === [] ) {
				continue;
			}
			if ( $result['optedOut'] ) {
				$optedOut++;
				continue;
			}
			$affected++;
			$problems += count( $result['problems'] );
			$this->output( $title->getPrefixedText() . "\n" );
			foreach ( $result['problems'] as $problem ) {
				$this->output( sprintf(
					"  L%d:%d %s — %s\n",
					$problem['line'],
					$problem['column'],
					$problem['rule'],
					$problem['excerpt']
				) );
			}
			$report[] = [
				'title' => $title->getPrefixedText(),
				'problems' => $result['problems'],
			];
		}

		if ( is_string( $jsonPath ) && $jsonPath !== '' ) {
			file_put_contents( $jsonPath, json_encode( $report,
				JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n" );
		}

		$this->output( sprintf(
			"content lint: scanned %d pages, %d with problems, %d problems, %d opted out\n",
			$scanned, $affected, $problems, $optedOut
		) );
		if ( $affected > 0 ) {
			return false;
		}
		return true;
	}
}

return LintContent::class;
