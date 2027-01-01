<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Animations;

use LibreScienceTools\Media\MediaCredit;
use MediaWiki\Parser\Parser;
use MediaWiki\Title\Title;

/**
 * The wikitext caption of an Animation: page, read from the sitelinked item
 * (`caption` monolingual text, one claim per language) and parsed in the
 * caller's parser context.
 *
 * Language selection follows the label fallback convention: the parser's
 * target language, the content language, then `en`, then the first claim.
 *
 * @license GPL-2.0-or-later
 */
final class AnimationCaption {

	public static function html( Title $title, Parser $parser ): ?string {
		if ( !class_exists( MediaCredit::class ) ) {
			return null;
		}
		$languages = [];
		try {
			$languages[] = $parser->getTargetLanguage()->getCode();
		} catch ( \Throwable $e ) {
			// older parser API: fall through to the content language
		}
		try {
			$languages[] = $parser->getContentLanguage()->getCode();
		} catch ( \Throwable $e ) {
			// fall through to en
		}
		$languages[] = 'en';
		$text = MediaCredit::captionWikitext(
			$title,
			array_values( array_unique( $languages ) ),
			$parser
		);
		if ( $text === null || trim( $text ) === '' ) {
			return null;
		}
		$html = trim( (string)$parser->recursiveTagParse( $text ) );
		return $html === '' ? null : $html;
	}

}
