<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Lint;

use LibreScienceTools\Spec\ContentLint;
use MediaWiki\Html\Html;
use MediaWiki\Language\Language;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Title\Title;

/**
 * MediaWiki-facing glue around the pure Spec\ContentLint engine: reads the
 * instance math delimiter configuration, fetches page text, renders problem
 * messages in a language and builds the HTML widgets (banner/list).
 *
 * Every surface (API, Special:ContentLint, the edit-form banner, the
 * read-view banner + toolbar badge, the maintenance sweep and the repo guard
 * test) calls the SAME ContentLint::lint() rules — no second implementation.
 *
 * @license GPL-2.0-or-later
 */
class ContentLintService {

	/**
	 * Math delimiter configuration, matching SimpleMathJax's renderer
	 * contract (dev/config/Extensions.php: $wgSmjExtraInlineMath = $…$,
	 * $wgSmjDisplayMath = $$…$$, $wgSmjDirectMathJax = full).
	 *
	 * @return array{inlineDelims: array, displayDelims: array, processEscapes: bool, environments: bool}
	 */
	public static function mathOptions(): array {
		global $wgSmjExtraInlineMath, $wgSmjDisplayMath, $wgSmjDirectMathJax;
		$inline = is_array( $wgSmjExtraInlineMath ?? null ) && $wgSmjExtraInlineMath !== []
			? $wgSmjExtraInlineMath
			: [ [ '$', '$' ] ];
		$display = is_array( $wgSmjDisplayMath ?? null ) && $wgSmjDisplayMath !== []
			? $wgSmjDisplayMath
			: [ [ '$$', '$$' ] ];
		$mode = is_string( $wgSmjDirectMathJax ?? null ) ? $wgSmjDirectMathJax : 'full';
		return [
			'inlineDelims' => $inline,
			'displayDelims' => $display,
			'processEscapes' => $mode === 'full',
			'environments' => $mode !== 'none',
		];
	}

	/**
	 * Lint wikitext with the instance's math configuration.
	 *
	 * @param string $text
	 * @return array{clean:bool,optedOut:bool,rulesSkipped:string[],problems:array<int,array<string,mixed>>}
	 */
	public static function lintText( string $text ): array {
		return ContentLint::lint( $text, self::mathOptions() );
	}

	/**
	 * Whether a title is in the lint's scope: an existing page whose content
	 * model is wikitext (`text`) and whose namespace is not excluded by
	 * `LibreScienceToolsContentLintNamespaces` (empty = every namespace).
	 */
	public static function isEligibleTitle( Title $title ): bool {
		if ( $title->isSpecialPage() || $title->isExternal() || !$title->canExist() ) {
			return false;
		}
		if ( $title->getContentModel() !== 'wikitext' ) {
			return false;
		}
		$namespaces = MediaWikiServices::getInstance()->getMainConfig()
			->get( 'LibreScienceToolsContentLintNamespaces' );
		if ( is_array( $namespaces ) && $namespaces !== [] ) {
			$allowed = array_map( 'intval', $namespaces );
			if ( !in_array( $title->getNamespace(), $allowed, true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Lint the current text of a page. Returns null when the title is not
	 * lint-eligible, does not exist, or its content is not wikitext.
	 *
	 * @param Title $title
	 * @return array<string,mixed>|null
	 */
	public static function lintTitle( Title $title ): ?array {
		if ( !self::isEligibleTitle( $title ) || !$title->isKnown() ) {
			return null;
		}
		$services = MediaWikiServices::getInstance();
		try {
			$page = $services->getWikiPageFactory()->newFromTitle( $title );
			$content = $page->getContent( RevisionRecord::FOR_PUBLIC );
		} catch ( \Throwable $e ) {
			return null;
		}
		if ( !$content instanceof \MediaWiki\Content\TextContent ) {
			return null;
		}
		return self::lintText( $content->getText() );
	}

	/**
	 * Render one problem's message and hint in the given language.
	 *
	 * @param array<string,mixed> $problem
	 * @param Language $language
	 * @return string
	 */
	public static function messageText( array $problem, Language $language ): string {
		return wfMessage( $problem['messageKey'], ...$problem['messageParams'] )
			->inLanguage( $language )->text();
	}

	/**
	 * @param array<string,mixed> $problem
	 * @param Language $language
	 * @return string
	 */
	public static function hintText( array $problem, Language $language ): string {
		if ( $problem['hintKey'] === null || $problem['hintKey'] === '' ) {
			return '';
		}
		return wfMessage( $problem['hintKey'], ...$problem['hintParams'] )
			->inLanguage( $language )->text();
	}

	/**
	 * The public (API / JS config) representation of a problem.
	 *
	 * @param array<string,mixed> $problem
	 * @param Language $language
	 * @return array<string,mixed>
	 */
	public static function publicProblem( array $problem, Language $language ): array {
		return [
			'rule' => $problem['rule'],
			'severity' => $problem['severity'],
			'line' => $problem['line'],
			'column' => $problem['column'],
			'excerpt' => $problem['excerpt'],
			'message' => self::messageText( $problem, $language ),
			'hint' => self::hintText( $problem, $language ),
		];
	}

	/**
	 * @param array<string,mixed> $report
	 * @param Language $language
	 * @return array<int,array<string,mixed>>
	 */
	public static function publicProblems( array $report, Language $language ): array {
		return array_map(
			static fn ( array $problem ): array => self::publicProblem( $problem, $language ),
			$report['problems']
		);
	}

	/**
	 * HTML list of a report's problems (escaped excerpt, message, hint).
	 *
	 * @param array<string,mixed> $report
	 * @param Language $language
	 * @return string
	 */
	public static function problemsHtml( array $report, Language $language ): string {
		$items = '';
		foreach ( $report['problems'] as $problem ) {
			$hint = self::hintText( $problem, $language );
			$items .= Html::rawElement( 'li', [],
				Html::element( 'span', [ 'class' => 'wb-contentlint-loc' ],
					'L' . $problem['line'] . ':' . $problem['column'] . ' (' . $problem['rule'] . ')' )
				. ' '
				. Html::element( 'span', [ 'class' => 'wb-contentlint-msg' ],
					self::messageText( $problem, $language ) )
				. ( $hint !== ''
					? ' ' . Html::element( 'span', [ 'class' => 'wb-contentlint-hint' ], $hint )
					: '' )
				. Html::rawElement( 'div', [ 'class' => 'wb-contentlint-excerpt' ],
					Html::element( 'code', [], $problem['excerpt'] ) )
			);
		}
		return Html::rawElement( 'ul', [ 'class' => 'wb-contentlint-list' ], $items );
	}

	/**
	 * The warning banner shown above the content (editors only) and in the
	 * edit form. Collapsible: the summary states the count, the body lists
	 * the problems.
	 *
	 * @param array<string,mixed> $report
	 * @param Language $language
	 * @param string $specialUrl URL of Special:ContentLint/<page> (may be '')
	 * @param bool $open
	 * @return string
	 */
	public static function bannerHtml(
		array $report,
		Language $language,
		string $specialUrl = '',
		bool $open = false
	): string {
		$count = count( $report['problems'] );
		$summary = wfMessage( 'libresciencetools-contentlint-banner', (string)$count )
			->inLanguage( $language )->escaped();
		$body = self::problemsHtml( $report, $language );
		if ( $specialUrl !== '' ) {
			$body .= Html::rawElement( 'p', [],
				Html::element( 'a', [ 'href' => $specialUrl ],
					wfMessage( 'libresciencetools-contentlint-special-link' )
						->inLanguage( $language )->text() )
			);
		}
		$details = Html::rawElement(
			'details',
			$open ? [ 'open' => '' ] : [],
			Html::rawElement( 'summary', [], $summary ) . $body
		);
		return Html::rawElement(
			'div',
			[ 'class' => 'wb-contentlint-banner' ],
			Html::warningBox( $details, 'wb-contentlint-warning' )
		);
	}
}
