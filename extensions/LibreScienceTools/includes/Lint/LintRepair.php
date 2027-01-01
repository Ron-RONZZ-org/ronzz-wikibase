<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Lint;

use LibreScienceTools\Spec\ContentLintRepair;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;

/**
 * MediaWiki glue for the content lint's "Repair" link: resolves the edit
 * scope and builds the section-edit URL.
 *
 * Scope rules (Option A — core section editing, no new write path):
 *  - every problem lies in ONE core section (Parser::getFlatSectionInfo, the
 *    same definition section editing uses) → `action=edit&section=N`;
 *  - problems span several sections (or the parser cannot provide sections)
 *    → full-page `action=edit`.
 * The link carries `wblint=1`, `wblintline`/`wblintend` (page-global line
 * span to select on the edit page), `wblintrules` (for the summary) and the
 * prefilled `summary` parameter (`Repair content lint: <rules>`).
 *
 * @license GPL-2.0-or-later
 */
final class LintRepair {

	/**
	 * @param Title $title
	 * @param string $text the page wikitext the report was computed from
	 * @param array<string,mixed> $report Spec\ContentLint::lint() result
	 * @return array{
	 *   url:string, section:?string, sectionStartLine:int,
	 *   firstLine:int, lastLine:int, rules:string[]
	 * }|null null when there is nothing to repair
	 */
	public static function build( Title $title, string $text, array $report ): ?array {
		$problems = $report['problems'] ?? [];
		$span = ContentLintRepair::lines( $problems );
		if ( $span === null ) {
			return null;
		}
		[ $firstLine, $lastLine ] = $span;
		$rules = ContentLintRepair::rules( $problems );

		$section = null;
		$sectionStartLine = 1;
		$single = ContentLintRepair::singleSection( self::sections( $text ), $problems );
		if ( $single !== null ) {
			$section = (string)$single['index'];
			$sectionStartLine = ContentLintRepair::lineAtOffset( $text, (int)$single['offset'] );
		}

		$params = [
			'action' => 'edit',
			'wblint' => '1',
			'wblintline' => (string)$firstLine,
			'wblintend' => (string)$lastLine,
			'wblintrules' => implode( ',', $rules ),
			'summary' => wfMessage(
				'libresciencetools-contentlint-repair-summary',
				implode( ', ', $rules )
			)->inContentLanguage()->text(),
		];
		if ( $section !== null ) {
			$params['section'] = $section;
		}

		return [
			'url' => $title->getLocalURL( $params ),
			'section' => $section,
			'sectionStartLine' => $sectionStartLine,
			'firstLine' => $firstLine,
			'lastLine' => $lastLine,
			'rules' => $rules,
		];
	}

	/**
	 * Core sections in section-editing terms (Parser::getFlatSectionInfo):
	 * `index`, `level`, `offset` (byte offset), `heading`, `text`.
	 * Empty on failure — the repair then opens the full-page edit.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function sections( string $text ): array {
		try {
			$parser = MediaWikiServices::getInstance()->getParserFactory()->getInstance();
			$sections = $parser->getFlatSectionInfo( $text );
		} catch ( \Throwable $e ) {
			return [];
		}
		return is_array( $sections ) ? $sections : [];
	}

	/**
	 * Page line number where the edited scope starts (1 for the full page or
	 * an unresolvable section).
	 */
	public static function sectionStartLine( string $text, string $section ): int {
		if ( $section === '' || $section === 'new' ) {
			return 1;
		}
		foreach ( self::sections( $text ) as $info ) {
			if ( (string)$info['index'] === $section ) {
				return ContentLintRepair::lineAtOffset( $text, (int)$info['offset'] );
			}
		}
		return 1;
	}
}
