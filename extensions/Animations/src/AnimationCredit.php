<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Animations;

use LibreScienceTools\PageEntity\EntityCredit;
use MediaWiki\Parser\Parser;
use MediaWiki\Title\Title;

/** Animation credit facade over the generic LibreScienceTools EntityCredit. */
final class AnimationCredit {

	public static function creditHtml( Title $title, ?Parser $parser = null ): string {
		return EntityCredit::creditHtml( $title, $parser );
	}

	/** @return array{html:string,version:string}|null */
	public static function frameCredit( Title $title, ?Parser $parser = null ): ?array {
		return EntityCredit::frameCredit( $title );
	}

	public static function metadataHtml( Title $title ): string {
		return EntityCredit::pageInfoHtml( $title );
	}

}
